"""Train and compare flood-risk classifiers that predict each station's JPS level 6 hours ahead.

Random Forest is the primary model; Logistic Regression and XGBoost are the
baselines. All three are evaluated on the same chronological hold-out period
(the most recent 365 days when at least ~20 months of data exist, so the test
set contains a full monsoon cycle). Recall on Warning and Danger is reported
separately because a missed flood costs more than a false alarm.

Usage
  python train_model.py                     train all three, activate Random Forest
  python train_model.py --activate best     activate the model with the best macro F1
  python train_model.py --only rf           train one algorithm (rf, lr, xgb)
  python train_model.py --offline           use python/data/readings.csv
"""
from __future__ import annotations

import argparse
import json
import sys
import time
import warnings
from datetime import datetime

import joblib
import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestClassifier
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, confusion_matrix, f1_score, precision_recall_fscore_support
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler
from sklearn.utils.class_weight import compute_sample_weight

import appconfig
from features import FEATURES, LEVEL_NAMES, build_features

LABELS = [0, 1, 2, 3]
SHORT = {"rf": "RandomForest", "lr": "LogisticRegression", "xgb": "XGBoost"}

HYPERPARAMS = {
    "RandomForest": {"n_estimators": 200, "max_depth": 18, "min_samples_leaf": 3,
                     "class_weight": "balanced_subsample", "random_state": 42},
    "LogisticRegression": {"max_iter": 3000, "class_weight": "balanced", "C": 1.0},
    "XGBoost": {"n_estimators": 300, "max_depth": 6, "learning_rate": 0.1, "subsample": 0.8,
                "colsample_bytree": 0.8, "tree_method": "hist", "random_state": 42,
                "sample_weight": "balanced"},
}


def make_model(algorithm: str):
    hp = HYPERPARAMS[algorithm]
    if algorithm == "RandomForest":
        return RandomForestClassifier(n_jobs=-1, **hp)
    if algorithm == "LogisticRegression":
        return Pipeline([("scale", StandardScaler()), ("clf", LogisticRegression(**hp))])
    if algorithm == "XGBoost":
        from xgboost import XGBClassifier
        params = {k: v for k, v in hp.items() if k != "sample_weight"}
        return XGBClassifier(objective="multi:softprob", num_class=4, eval_metric="mlogloss", n_jobs=-1, **params)
    raise ValueError(algorithm)


def feature_importance(model, algorithm: str) -> dict[str, float]:
    if algorithm == "LogisticRegression":
        values = np.abs(model.named_steps["clf"].coef_).mean(axis=0)
    else:
        values = np.asarray(model.feature_importances_, dtype=float)
    total = values.sum() or 1.0
    return {f: float(v / total) for f, v in zip(FEATURES, values)}


def evaluate(y_true: np.ndarray, y_pred: np.ndarray) -> dict:
    p, r, f, s = precision_recall_fscore_support(y_true, y_pred, labels=LABELS, zero_division=0)
    pm, rm, fm, _ = precision_recall_fscore_support(y_true, y_pred, labels=LABELS, average="macro", zero_division=0)
    hi_true, hi_pred = y_true >= 2, y_pred >= 2
    tp = int((hi_true & hi_pred).sum())
    return {
        "accuracy": float(accuracy_score(y_true, y_pred)),
        "precision_macro": float(pm), "recall_macro": float(rm), "f1_macro": float(fm),
        "f1_weighted": float(f1_score(y_true, y_pred, labels=LABELS, average="weighted", zero_division=0)),
        "high_risk_recall": tp / max(int(hi_true.sum()), 1),
        "high_risk_precision": tp / max(int(hi_pred.sum()), 1),
        "per_class": [{"level": lvl, "precision": float(p[i]), "recall": float(r[i]), "f1": float(f[i]), "support": int(s[i])}
                      for i, lvl in enumerate(LABELS)],
        "confusion": confusion_matrix(y_true, y_pred, labels=LABELS).tolist(),
    }


# --------------------------------------------------------------------------- data

def load_readings(offline: bool, conn=None) -> pd.DataFrame:
    if offline:
        readings = pd.read_csv(appconfig.DATA_DIR / "readings.csv", parse_dates=["ReadingTime"])
        stations = pd.read_csv(appconfig.DATA_DIR / "stations.csv")
        stations.insert(0, "StationID", range(1, len(stations) + 1))
        df = readings.merge(stations[["StationID", "NormalLevel", "AlertLevel", "WarningLevel", "DangerLevel"]],
                            on="StationID")
        return df
    cur = conn.cursor()
    cur.execute("""
        SELECT r.StationID, r.ReadingTime, CAST(r.RainfallMM AS FLOAT), CAST(r.WaterLevelM AS FLOAT), r.RiskLevel,
               CAST(s.NormalLevel AS FLOAT), CAST(s.AlertLevel AS FLOAT), CAST(s.WarningLevel AS FLOAT), CAST(s.DangerLevel AS FLOAT)
        FROM dbo.Readings AS r
        INNER JOIN dbo.Stations AS s ON s.StationID = r.StationID
        WHERE s.IsActive = 1
        ORDER BY r.StationID, r.ReadingTime""")
    cols = ["StationID", "ReadingTime", "RainfallMM", "WaterLevelM", "RiskLevel",
            "NormalLevel", "AlertLevel", "WarningLevel", "DangerLevel"]
    df = pd.DataFrame.from_records(cur.fetchall(), columns=cols)
    df["ReadingTime"] = pd.to_datetime(df["ReadingTime"])
    return df


def chronological_split(feats: pd.DataFrame, horizon: int):
    t_min, t_max = feats.ReadingTime.min(), feats.ReadingTime.max()
    span_days = (t_max - t_min).days
    test_days = 365 if span_days >= 600 else max(14, int(span_days * 0.3))
    cut = t_max - pd.Timedelta(days=test_days)
    # drop the last `horizon` hours before the cut: their targets fall inside the test period
    train = feats[feats.ReadingTime <= cut - pd.Timedelta(hours=horizon)]
    test = feats[feats.ReadingTime > cut]
    return train, test


# --------------------------------------------------------------------------- persistence

def save_to_db(conn, session: str, algorithm: str, horizon: int, user_id, train, test, metrics, fi, seconds, path) -> int:
    cur = conn.cursor()
    cur.execute("""
        INSERT INTO dbo.ModelRuns (SessionTag, Algorithm, HorizonHours, TrainedBy, TrainStart, TrainEnd, TestStart, TestEnd,
                                   TrainRows, TestRows, Accuracy, PrecisionMacro, RecallMacro, F1Macro, F1Weighted,
                                   HighRiskRecall, HighRiskPrecision, TrainSeconds, Features, Hyperparameters, ModelPath, IsActive)
        OUTPUT INSERTED.ModelRunID
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)""",
                session, algorithm, horizon, user_id,
                train.ReadingTime.min().to_pydatetime(), train.ReadingTime.max().to_pydatetime(),
                test.ReadingTime.min().to_pydatetime(), test.ReadingTime.max().to_pydatetime(),
                len(train), len(test),
                round(metrics["accuracy"], 4), round(metrics["precision_macro"], 4), round(metrics["recall_macro"], 4),
                round(metrics["f1_macro"], 4), round(metrics["f1_weighted"], 4),
                round(metrics["high_risk_recall"], 4), round(metrics["high_risk_precision"], 4),
                round(seconds, 2), json.dumps(FEATURES), json.dumps(HYPERPARAMS[algorithm]), path)
    run_id = int(cur.fetchone()[0])
    cur.executemany("INSERT INTO dbo.ModelClassMetrics (ModelRunID, RiskLevel, PrecisionScore, RecallScore, F1Score, Support) "
                    "VALUES (?, ?, ?, ?, ?, ?)",
                    [(run_id, c["level"], round(c["precision"], 4), round(c["recall"], 4), round(c["f1"], 4), c["support"])
                     for c in metrics["per_class"]])
    cur.executemany("INSERT INTO dbo.ModelConfusion (ModelRunID, ActualLevel, PredictedLevel, Cnt) VALUES (?, ?, ?, ?)",
                    [(run_id, a, p, int(metrics["confusion"][a][p])) for a in LABELS for p in LABELS])
    cur.executemany("INSERT INTO dbo.ModelFeatureImportance (ModelRunID, FeatureName, Importance) VALUES (?, ?, ?)",
                    [(run_id, name, round(value, 6)) for name, value in fi.items()])
    conn.commit()
    return run_id


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description="Train 6-hour-ahead flood risk classifiers.")
    ap.add_argument("--only", choices=list(SHORT), nargs="+", help="train only these algorithms")
    ap.add_argument("--activate", choices=["rf", "best", "none"], default="rf",
                    help="which new model to use for live predictions (default rf)")
    ap.add_argument("--user-id", type=int, default=None)
    ap.add_argument("--offline", action="store_true", help="read python/data/readings.csv instead of SQL Server")
    args = ap.parse_args(argv)

    horizon = appconfig.HORIZON_HOURS
    conn = None
    if not args.offline:
        import db
        conn = db.connect()

    try:
        print("Loading readings...")
        df = load_readings(args.offline, conn)
        if len(df) < 5000:
            raise SystemExit(f"Only {len(df)} readings found - generate the synthetic dataset first.")
        print(f"  {len(df):,} readings from {df.StationID.nunique()} stations")

        feats = build_features(df, horizon=horizon).dropna(subset=FEATURES + ["target"])
        feats["target"] = feats["target"].astype(int)
        train, test = chronological_split(feats, horizon)
        print(f"  train {len(train):,} rows ({train.ReadingTime.min():%d %b %Y} - {train.ReadingTime.max():%d %b %Y})")
        print(f"  test  {len(test):,} rows ({test.ReadingTime.min():%d %b %Y} - {test.ReadingTime.max():%d %b %Y})")
        print("  test class mix: " + ", ".join(f"{LEVEL_NAMES[i]} {n}" for i, n in
                                                test.target.value_counts().sort_index().items()))

        X_train, y_train = train[FEATURES].to_numpy(float), train["target"].to_numpy(int)
        X_test, y_test = test[FEATURES].to_numpy(float), test["target"].to_numpy(int)

        algorithms = [SHORT[a] for a in args.only] if args.only else list(SHORT.values())
        session = datetime.now().strftime("%Y%m%d-%H%M%S")
        appconfig.MODEL_DIR.mkdir(exist_ok=True)
        results = []

        for algorithm in algorithms:
            if algorithm == "XGBoost":
                try:
                    import xgboost  # noqa: F401
                except ImportError:
                    print("  XGBoost is not installed - skipped (pip install xgboost)")
                    continue
            print(f"Training {algorithm}...")
            model = make_model(algorithm)
            started = time.time()
            with warnings.catch_warnings():
                warnings.simplefilter("ignore")
                if algorithm == "XGBoost":
                    model.fit(X_train, y_train, sample_weight=compute_sample_weight("balanced", y_train))
                else:
                    model.fit(X_train, y_train)
            seconds = time.time() - started
            y_pred = np.asarray(model.predict(X_test)).astype(int)
            metrics = evaluate(y_test, y_pred)
            fi = feature_importance(model, algorithm)

            rel_path = f"models/{session}_{algorithm}.joblib"
            joblib.dump({"model": model, "features": FEATURES, "algorithm": algorithm, "horizon": horizon,
                         "session": session}, appconfig.PY_DIR / rel_path, compress=3)

            run_id = 0
            if conn is not None:
                run_id = save_to_db(conn, session, algorithm, horizon, args.user_id, train, test, metrics, fi, seconds, rel_path)
            results.append({"algorithm": algorithm, "model_run_id": run_id, "path": rel_path,
                            "seconds": round(seconds, 1), **{k: v for k, v in metrics.items() if k not in ("per_class", "confusion")},
                            "per_class": metrics["per_class"], "confusion": metrics["confusion"],
                            "top_features": sorted(fi.items(), key=lambda kv: -kv[1])[:5]})

        if not results:
            raise SystemExit("No model was trained.")

        # ---- report
        print()
        print(f"{'Model':<20}{'Accuracy':>9}{'Prec.':>8}{'Recall':>8}{'F1':>8}{'HighRisk recall':>17}{'secs':>7}")
        for r in results:
            print(f"{r['algorithm']:<20}{r['accuracy']:>9.3f}{r['precision_macro']:>8.3f}{r['recall_macro']:>8.3f}"
                  f"{r['f1_macro']:>8.3f}{r['high_risk_recall']:>17.3f}{r['seconds']:>7.1f}")
        print("\nRecall per level:")
        for r in results:
            print(f"  {r['algorithm']:<20}" + "  ".join(f"{LEVEL_NAMES[c['level']]} {c['recall']:.2f}" for c in r["per_class"]))

        # ---- activation
        chosen = None
        if args.activate == "rf":
            chosen = next((r for r in results if r["algorithm"] == "RandomForest"), None)
        elif args.activate == "best":
            chosen = max(results, key=lambda r: (r["f1_macro"], r["high_risk_recall"]))
        if chosen:
            if conn is not None:
                conn.cursor().execute("EXEC dbo.sp_ActivateModel ?", chosen["model_run_id"])
                conn.commit()
            else:
                (appconfig.MODEL_DIR / "active_model.json").write_text(json.dumps(
                    {"path": chosen["path"], "algorithm": chosen["algorithm"], "model_run_id": 0}, indent=1))
            print(f"\nActive model: {chosen['algorithm']} ({chosen['path']})")

        if args.offline:
            (appconfig.MODEL_DIR / f"metrics_{session}.json").write_text(json.dumps(results, indent=1, default=str))

        summary = {"session": session, "train_rows": len(train), "test_rows": len(test),
                   "active": chosen["algorithm"] if chosen else None,
                   "models": [{k: (round(v, 4) if isinstance(v, float) else v) for k, v in r.items()
                               if k in ("algorithm", "model_run_id", "accuracy", "f1_macro", "high_risk_recall", "seconds")}
                              for r in results]}
        if conn is not None:
            import db
            db.log(conn, "INFO", "trainer", f"Trained {len(results)} model(s), session {session}", summary, args.user_id)
        print("RESULT " + json.dumps(summary, default=str))
        return 0
    except Exception as exc:
        if conn is not None:
            import db
            db.log(conn, "ERROR", "trainer", f"Training failed: {exc}", None, args.user_id)
        raise


if __name__ == "__main__":
    sys.exit(main())
