"""Insert or update monitoring stations from a CSV file (default: data/stations.csv).

Use this to load the official JPS thresholds: copy the values from the dataset
"Aras-aras amaran di stesen aras air seluruh Malaysia" (archive.data.gov.my)
into data/stations.csv - same columns - and run:

    python import_stations.py                 # upsert by StationCode
    python import_stations.py --file my.csv --dry-run

Existing readings are re-labelled against the new thresholds afterwards.
After changing thresholds, retrain the models (python train_model.py).
"""
from __future__ import annotations

import argparse
import sys

import pandas as pd

import appconfig

REQUIRED = ["StationCode", "StationName", "RiverName", "District", "State", "Region",
            "NormalLevel", "AlertLevel", "WarningLevel", "DangerLevel"]


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--file", default=str(appconfig.DATA_DIR / "stations.csv"))
    ap.add_argument("--dry-run", action="store_true", help="validate only, do not write")
    args = ap.parse_args(argv)

    df = pd.read_csv(args.file)
    missing = [c for c in REQUIRED if c not in df.columns]
    if missing:
        raise SystemExit(f"Missing columns: {missing}")
    for col in ("Latitude", "Longitude", "ThresholdSource"):
        if col not in df.columns:
            df[col] = None

    errors = []
    for i, r in df.iterrows():
        if not (r.NormalLevel < r.AlertLevel < r.WarningLevel < r.DangerLevel):
            errors.append(f"row {i + 2} {r.StationCode}: thresholds must rise Normal < Alert < Warning < Danger")
        if r.Region not in ("EAST", "WEST", "SOUTH"):
            errors.append(f"row {i + 2} {r.StationCode}: Region must be EAST, WEST or SOUTH")
    if df.StationCode.duplicated().any():
        errors.append("duplicate StationCode values")
    if errors:
        print("\n".join(errors))
        return 1
    print(f"{len(df)} stations validated.")
    if args.dry_run:
        return 0

    import db
    conn = db.connect()
    cur = conn.cursor()
    for r in df.itertuples(index=False):
        lat = None if pd.isna(r.Latitude) else float(r.Latitude)
        lon = None if pd.isna(r.Longitude) else float(r.Longitude)
        src = None if pd.isna(r.ThresholdSource) else str(r.ThresholdSource)
        cur.execute("""
            MERGE dbo.Stations AS t
            USING (SELECT ? AS StationCode) AS s ON t.StationCode = s.StationCode
            WHEN MATCHED THEN UPDATE SET StationName = ?, RiverName = ?, District = ?, State = ?, Region = ?,
                 Latitude = ?, Longitude = ?, NormalLevel = ?, AlertLevel = ?, WarningLevel = ?, DangerLevel = ?,
                 ThresholdSource = ?, UpdatedAt = SYSDATETIME()
            WHEN NOT MATCHED THEN INSERT (StationCode, StationName, RiverName, District, State, Region, Latitude, Longitude,
                 NormalLevel, AlertLevel, WarningLevel, DangerLevel, ThresholdSource)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?);""",
                    r.StationCode,
                    r.StationName, r.RiverName, r.District, r.State, r.Region, lat, lon,
                    float(r.NormalLevel), float(r.AlertLevel), float(r.WarningLevel), float(r.DangerLevel), src,
                    r.StationCode, r.StationName, r.RiverName, r.District, r.State, r.Region, lat, lon,
                    float(r.NormalLevel), float(r.AlertLevel), float(r.WarningLevel), float(r.DangerLevel), src)
    cur.execute("EXEC dbo.sp_RecomputeRiskLevels")
    conn.commit()
    db.log(conn, "AUDIT", "generator", f"Imported {len(df)} stations from {args.file}")
    print("Stations imported and readings re-labelled. New stations need a full regeneration "
          "(generate_data.py --replace) before they have readings.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
