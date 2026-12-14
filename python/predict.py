"""Predict each station's JPS risk level `horizon` hours ahead with the ACTIVE model.

Usage
  python predict.py                     one prediction per station from its latest reading
  python predict.py --backfill-days 30  predict every hour of the last 30 days, so the dashboard
                                        can compare predicted vs actual levels
  python predict.py --offline           use the CSV files in python/data
"""
from __future__ import annotations

import argparse
import json
import sys

import joblib
import numpy as np
import pandas as pd

import appconfig
from features import FEATURES, HISTORY_HOURS, LEVEL_NAMES, build_features

COLUMNS = ["StationID", "ModelRunID", "IssuedAt", "TargetTime", "PredictedLevel",
           "ProbNormal", "ProbAlert", "ProbWarning", "ProbDanger", "CurrentLevel", "IsBackfill"]


def load_active_model(conn, offline: bool) -> dict:
    if offline:
        path = appconfig.MODEL_DIR / "active_model.json"
        if not path.exists():
            raise SystemExit("No active model. Run train_model.py first.")
        info = json.loads(path.read_text())
        run_id = info.get("model_run_id", 0)
    else:
        import db
        rows = db.query(conn, "SELECT TOP (1) ModelRunID, ModelPath FROM dbo.ModelRuns WHERE IsActive = 1")
        if not rows:
            raise SystemExit("No active model. Train one first (python train_model.py).")
        info = {"path": rows[0]["ModelPath"]}
        run_id = rows[0]["ModelRunID"]
    bundle = joblib.load(appconfig.PY_DIR / info["path"])
    bundle["model_run_id"] = run_id
    return bundle


def load_recent(conn, offline: bool, hours: int) -> pd.DataFrame:
    """Readings from the last `hours` hours before each station's latest reading, with thresholds."""
    if offline:
        readings = pd.read_csv(appconfig.DATA_DIR / "readings.csv", parse_dates=["ReadingTime"])
        stations = pd.read_csv(appconfig.DATA_DIR / "stations.csv")
        stations.insert(0, "StationID", range(1, len(stations) + 1))
        last = readings.groupby("StationID").ReadingTime.transform("max")
        readings = readings[readings.ReadingTime > last - pd.Timedelta(hours=hours)]
        return readings.merge(stations[["StationID", "NormalLevel", "AlertLevel", "WarningLevel", "DangerLevel"]],
                              on="StationID")
    cur = conn.cursor()
    cur.execute("""
        WITH LastReading AS (
            SELECT StationID, MAX(ReadingTime) AS LastTime FROM dbo.Readings GROUP BY StationID
        )
        SELECT r.StationID, r.ReadingTime, CAST(r.RainfallMM AS FLOAT), CAST(r.WaterLevelM AS FLOAT), r.RiskLevel,
               CAST(s.NormalLevel AS FLOAT), CAST(s.AlertLevel AS FLOAT), CAST(s.WarningLevel AS FLOAT), CAST(s.DangerLevel AS FLOAT)
        FROM dbo.Readings AS r
        INNER JOIN LastReading AS l ON l.StationID = r.StationID AND r.ReadingTime > DATEADD(HOUR, ?, l.LastTime)
        INNER JOIN dbo.Stations AS s ON s.StationID = r.StationID AND s.IsActive = 1
        ORDER BY r.StationID, r.ReadingTime""", -hours)
    cols = ["StationID", "ReadingTime", "RainfallMM", "WaterLevelM", "RiskLevel",
            "NormalLevel", "AlertLevel", "WarningLevel", "DangerLevel"]
    df = pd.DataFrame.from_records(cur.fetchall(), columns=cols)
    df["ReadingTime"] = pd.to_datetime(df["ReadingTime"])
    return df


def predict_rows(bundle: dict, feats: pd.DataFrame, backfill: bool) -> pd.DataFrame:
    model = bundle["model"]
    proba = model.predict_proba(feats[FEATURES].to_numpy(float))
    classes = list(getattr(model, "classes_", range(proba.shape[1])))
    full = np.zeros((len(feats), 4))
    for j, cls in enumerate(classes):
        full[:, int(cls)] = proba[:, j]
    horizon = int(bundle.get("horizon", appconfig.HORIZON_HOURS))
    out = pd.DataFrame({
        "StationID": feats["StationID"].astype(int).to_numpy(),
        "ModelRunID": bundle["model_run_id"],
        "IssuedAt": feats["ReadingTime"].to_numpy(),
        "TargetTime": (feats["ReadingTime"] + pd.Timedelta(hours=horizon)).to_numpy(),
        "PredictedLevel": full.argmax(axis=1),
        "ProbNormal": full[:, 0].round(4), "ProbAlert": full[:, 1].round(4),
        "ProbWarning": full[:, 2].round(4), "ProbDanger": full[:, 3].round(4),
        "CurrentLevel": feats["current_level"].astype(int).to_numpy(),
        "IsBackfill": int(backfill),
    })
    return out


def save(conn, offline: bool, preds: pd.DataFrame) -> int:
    if offline:
        path = appconfig.DATA_DIR / "predictions.csv"
        preds = preds.assign(IssuedAt=pd.to_datetime(preds["IssuedAt"]), TargetTime=pd.to_datetime(preds["TargetTime"]))
        if path.exists():
            old = pd.read_csv(path)
            old["IssuedAt"] = pd.to_datetime(old["IssuedAt"], format="mixed")
            preds = preds.merge(old[["StationID", "ModelRunID", "IssuedAt"]], how="left", indicator=True,
                                on=["StationID", "ModelRunID", "IssuedAt"])
            preds = preds[preds["_merge"] == "left_only"].drop(columns="_merge")
        preds.to_csv(path, mode="a", header=not path.exists(), index=False, date_format="%Y-%m-%d %H:%M:%S")
        return len(preds)

    import db
    run_id = int(preds["ModelRunID"].iloc[0])
    since = pd.Timestamp(preds["IssuedAt"].min()).to_pydatetime()
    existing = db.query(conn, "SELECT StationID, IssuedAt FROM dbo.Predictions WHERE ModelRunID = ? AND IssuedAt >= ?",
                        (run_id, since))
    seen = {(r["StationID"], pd.Timestamp(r["IssuedAt"])) for r in existing}
    rows = []
    for r in preds.itertuples(index=False):
        if (int(r.StationID), pd.Timestamp(r.IssuedAt)) in seen:
            continue
        rows.append((int(r.StationID), run_id, pd.Timestamp(r.IssuedAt).to_pydatetime(),
                     pd.Timestamp(r.TargetTime).to_pydatetime(), int(r.PredictedLevel),
                     float(r.ProbNormal), float(r.ProbAlert), float(r.ProbWarning), float(r.ProbDanger),
                     int(r.CurrentLevel), int(r.IsBackfill)))
    db.bulk_insert(conn, "dbo.Predictions", COLUMNS, rows)
    conn.cursor().execute("EXEC dbo.sp_BackfillPredictionActuals")
    conn.commit()
    return len(rows)


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description="Run 6-hour-ahead flood risk predictions with the active model.")
    ap.add_argument("--backfill-days", type=int, default=0, help="predict every hour of the last N days")
    ap.add_argument("--user-id", type=int, default=None)
    ap.add_argument("--offline", action="store_true", help="use CSV files in python/data")
    args = ap.parse_args(argv)

    conn = None
    if not args.offline:
        import db
        conn = db.connect()
    try:
        bundle = load_active_model(conn, args.offline)
        backfill = args.backfill_days > 0
        hours = HISTORY_HOURS + 2 + (args.backfill_days * 24 if backfill else 0)
        recent = load_recent(conn, args.offline, hours)
        if recent.empty:
            raise SystemExit("No readings found.")

        feats = build_features(recent, horizon=int(bundle.get("horizon", 6)), with_target=False).dropna(subset=FEATURES)
        if feats.empty:
            raise SystemExit(f"Not enough history: each station needs at least {HISTORY_HOURS} hourly readings.")
        if backfill:
            latest = feats.groupby("StationID").ReadingTime.transform("max")
            feats = feats[feats.ReadingTime > latest - pd.Timedelta(days=args.backfill_days)]
        else:
            feats = feats.sort_values("ReadingTime").groupby("StationID").tail(1)

        preds = predict_rows(bundle, feats, backfill)
        inserted = save(conn, args.offline, preds)

        print(f"Model: {bundle['algorithm']} (run {bundle['model_run_id']}), horizon {bundle.get('horizon', 6)} h")
        if not backfill:
            for r in preds.sort_values("PredictedLevel", ascending=False).itertuples(index=False):
                print(f"  station {r.StationID:>3}  now {LEVEL_NAMES[r.CurrentLevel]:<7} -> "
                      f"{LEVEL_NAMES[r.PredictedLevel]:<7} at {pd.Timestamp(r.TargetTime):%d %b %H:%M}  "
                      f"P(warning+) {r.ProbWarning + r.ProbDanger:.0%}")
        summary = {"mode": "backfill" if backfill else "latest", "model": bundle["algorithm"],
                   "model_run_id": bundle["model_run_id"], "rows": len(preds), "inserted": inserted,
                   "high_risk_stations": int((preds.groupby("StationID").PredictedLevel.last() >= 2).sum())}
        if conn is not None:
            import db
            db.log(conn, "INFO", "predictor", f"Predictions ({summary['mode']}): {inserted} new", summary, args.user_id)
        print("RESULT " + json.dumps(summary))
        return 0
    except Exception as exc:
        if conn is not None:
            import db
            db.log(conn, "ERROR", "predictor", f"Prediction failed: {exc}", None, args.user_id)
        raise


if __name__ == "__main__":
    sys.exit(main())
