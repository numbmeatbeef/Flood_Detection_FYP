"""Feature engineering shared by train_model.py and predict.py.

Every station has different thresholds (Sg. Terengganu danger is 1.8 m, Sg.
Pahang at Temerloh is 33 m), so water-level features are normalised by each
station's range R = Danger - Normal. One model can then learn from all
stations at once.
"""
from __future__ import annotations

import numpy as np
import pandas as pd

LEVEL_NAMES = ["Normal", "Alert", "Warning", "Danger"]
MONSOON_MONTHS = (11, 12, 1, 2, 3)  # Northeast monsoon

FEATURES = [
    # where the river is now, relative to its own thresholds
    "wl_norm", "gap_warning", "gap_danger", "current_level",
    # lagged water level
    "wl_norm_lag1", "wl_norm_lag3", "wl_norm_lag6",
    # rate of rise
    "rise_1h", "rise_3h", "rise_6h",
    # cumulative rainfall (mm)
    "rain_1h", "rain_3h", "rain_6h", "rain_12h", "rain_24h", "rain_72h",
    # seasonality
    "month_sin", "month_cos", "is_monsoon",
]

# readings needed before the first complete feature row (72 h rain window)
HISTORY_HOURS = 73

REQUIRED_COLUMNS = ["StationID", "ReadingTime", "RainfallMM", "WaterLevelM", "RiskLevel",
                    "NormalLevel", "AlertLevel", "WarningLevel", "DangerLevel"]


def risk_level(level, alert, warning, danger):
    """Vectorised JPS classification: 0 Normal, 1 Alert, 2 Warning, 3 Danger."""
    level = np.asarray(level, dtype=float)
    return np.select([level >= danger, level >= warning, level >= alert], [3, 2, 1], 0).astype(int)


def build_features(df: pd.DataFrame, horizon: int = 6, with_target: bool = True) -> pd.DataFrame:
    """Return one feature row per (station, hour).

    The input needs REQUIRED_COLUMNS. With with_target=True a 'target' column
    holds the risk level `horizon` hours later (NaN when not yet observed).
    """
    missing = [c for c in REQUIRED_COLUMNS if c not in df.columns]
    if missing:
        raise ValueError(f"missing columns: {missing}")

    frames = []
    for station_id, g in df.groupby("StationID", sort=False):
        g = g.sort_values("ReadingTime").drop_duplicates("ReadingTime").set_index("ReadingTime")
        # put the series on a regular hourly grid so shift(k) always means k hours
        grid = pd.date_range(g.index.min(), g.index.max(), freq="h")
        observed = pd.Series(True, index=g.index).reindex(grid, fill_value=False)
        g = g.reindex(grid)

        normal = float(df.loc[df.StationID == station_id, "NormalLevel"].iloc[0])
        warning = float(df.loc[df.StationID == station_id, "WarningLevel"].iloc[0])
        danger = float(df.loc[df.StationID == station_id, "DangerLevel"].iloc[0])
        rng = max(danger - normal, 0.01)

        wl = g["WaterLevelM"].astype(float)
        rain = g["RainfallMM"].astype(float)

        f = pd.DataFrame(index=grid)
        f["wl_norm"] = (wl - normal) / rng
        f["gap_warning"] = (warning - wl) / rng
        f["gap_danger"] = (danger - wl) / rng
        f["current_level"] = g["RiskLevel"]
        for k in (1, 3, 6):
            f[f"wl_norm_lag{k}"] = f["wl_norm"].shift(k)
            f[f"rise_{k}h"] = (wl - wl.shift(k)) / rng
        f["rain_1h"] = rain
        for k in (3, 6, 12, 24, 72):
            f[f"rain_{k}h"] = rain.rolling(k, min_periods=k).sum()
        month = grid.month
        f["month_sin"] = np.sin(2 * np.pi * (month - 1) / 12)
        f["month_cos"] = np.cos(2 * np.pi * (month - 1) / 12)
        f["is_monsoon"] = np.isin(month, MONSOON_MONTHS).astype(int)
        if with_target:
            f["target"] = g["RiskLevel"].shift(-horizon)

        f["StationID"] = station_id
        f["ReadingTime"] = grid
        frames.append(f[observed.values])

    if not frames:
        return pd.DataFrame(columns=FEATURES + ["StationID", "ReadingTime"])
    return pd.concat(frames, ignore_index=True)
