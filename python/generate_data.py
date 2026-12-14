"""Synthetic hourly rainfall and river-level generator, calibrated to JPS thresholds.

Live JPS telemetry has no public API, so the system trains and demonstrates on
synthetic data. Every record is flagged IsSynthetic = 1.

How the data is made
  1. Rainfall: an hourly wet/dry Markov chain per climate region. Monthly
     totals follow an approximate climatology (Northeast monsoon peak on the
     east coast in Nov-Jan, inter-monsoon peaks on the west coast in Apr and
     Oct-Nov), afternoon convective storms are favoured on the west coast,
     and multi-day monsoon surges are added on the east coast and in the south.
     Stations in a region share storms but each has its own local variation.
  2. Runoff: antecedent soil moisture sets the runoff coefficient, and a
     cascade of three linear reservoirs delays and smooths the flow, so the
     river peaks several hours after the rain (which is what makes a 6-hour
     forecast possible).
  3. Water level: a seasonal base level plus a*Q^b, where a and b are
     calibrated per station so that the river spends a realistic share of
     hours at Alert / Warning / Danger against that station's official
     thresholds. Levels above Danger are damped (floodplain spreading).
  4. Validation: sensor glitches are injected, then detected and repaired
     (spikes, gaps, impossible rainfall) before loading, and the counts are
     stored with the batch.

Usage
  python generate_data.py --days 730 --seed 42 --replace     full dataset -> SQL Server
  python generate_data.py --append-hours 1                    continue the series by one hour
  python generate_data.py --append-hours 6 --storm SGR-TSM    inject a storm (demo / UAT)
  python generate_data.py --catch-up                          fill every missing hour up to now
  Add --offline to read/write CSV files in python/data instead of the database.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import sys
import time
from datetime import datetime
from zoneinfo import ZoneInfo

import numpy as np
import pandas as pd

import appconfig
from features import risk_level

GENERATOR_VERSION = "1.0"
SPIN_UP_DAYS = 60          # simulated before the requested period and discarded
WARM_UP_DAYS = 45          # history replayed to restore state in append mode
MAX_CATCH_UP_HOURS = 168

# Approximate monthly rainfall (mm) used only to shape seasonality - not official statistics.
CLIMATE = {
    "EAST":  np.array([170, 70, 100, 90, 120, 120, 130, 160, 200, 280, 620, 600], float),
    "WEST":  np.array([170, 160, 230, 260, 200, 130, 130, 150, 190, 270, 290, 230], float),
    "SOUTH": np.array([240, 150, 190, 200, 190, 150, 160, 170, 180, 220, 260, 300], float),
}
# probability that a wet hour is followed by another wet hour (monsoon rain is long and steady)
PERSISTENCE = {
    "EAST":  np.array([.80, .66, .60, .55, .55, .55, .55, .55, .60, .68, .84, .86]),
    "WEST":  np.array([.58, .55, .55, .55, .55, .52, .52, .52, .55, .58, .60, .60]),
    "SOUTH": np.array([.72, .60, .58, .56, .55, .55, .55, .55, .56, .60, .70, .76]),
}
# mean intensity of a wet hour (mm)
INTENSITY = {
    "EAST":  np.array([4.0, 3.5, 3.5, 4.0, 5.0, 5.0, 5.0, 5.0, 5.0, 5.0, 5.5, 5.5]),
    "WEST":  np.array([6.0, 6.0, 6.5, 7.0, 6.5, 6.0, 6.0, 6.0, 6.5, 7.0, 6.5, 6.0]),
    "SOUTH": np.array([5.0, 5.0, 5.5, 6.0, 6.0, 5.5, 5.5, 5.5, 6.0, 6.0, 5.5, 5.5]),
}
# strength of the afternoon (16:00) convective peak
DIURNAL = {
    "EAST":  np.array([.15, .30, .50, .70, .70, .70, .70, .70, .70, .60, .20, .15]),
    "WEST":  np.full(12, .85),
    "SOUTH": np.array([.30, .50, .70, .80, .80, .80, .80, .80, .80, .70, .50, .30]),
}
SURGES_PER_SEASON = {"EAST": 1.6, "WEST": 1.4, "SOUTH": 0.8}   # Nov-Jan monsoon surges
# share of hours at or above Danger / Alert that each station is calibrated to
TARGET_DANGER = {"EAST": (0.004, 0.009), "WEST": (0.004, 0.008), "SOUTH": (0.002, 0.005)}
TARGET_ALERT = {"EAST": (0.08, 0.13), "WEST": (0.04, 0.08), "SOUTH": (0.05, 0.09)}


# --------------------------------------------------------------------------- helpers

def now_local() -> pd.Timestamp:
    """Current hour in the configured time zone, as a naive timestamp."""
    tz = ZoneInfo(appconfig.TIMEZONE)
    return pd.Timestamp(datetime.now(tz).replace(tzinfo=None)).floor("h")


def stable_seed(text: str) -> int:
    return int(hashlib.md5(text.encode("utf-8")).hexdigest()[:8], 16)


def station_params(station: dict) -> dict:
    """Hydrological character of a station - deterministic from its code."""
    rng = np.random.default_rng(stable_seed(station["StationCode"]))
    region = station["Region"]
    return {
        "region": region,
        "k": float(rng.uniform(3.0, 7.0)),               # hours per reservoir (3 in series)
        "n_res": 3,
        "tau_moist": float(rng.uniform(72, 168)),       # soil-moisture memory (h)
        "moist_cap": float(rng.uniform(120, 220)),      # mm of rain to saturate the catchment
        "c0": float(rng.uniform(0.08, 0.15)),           # runoff coefficient when dry
        "c1": float(rng.uniform(0.55, 0.75)),           # extra runoff when saturated
        "rain_mult": float(rng.uniform(0.80, 1.10)),    # local rainfall relative to the region
        "noise_frac": 0.004,                            # sensor noise as a share of range
        "ar_phi": 0.85,
        "p_danger": float(rng.uniform(*TARGET_DANGER[region])),
        "p_alert": float(rng.uniform(*TARGET_ALERT[region])),
    }


def surge_mask(times: pd.DatetimeIndex, region: str, rng: np.random.Generator) -> np.ndarray:
    mask = np.zeros(len(times), dtype=bool)
    lam = SURGES_PER_SEASON[region]
    if lam <= 0 or len(times) == 0:
        return mask
    for year in range(times[0].year - 1, times[-1].year + 1):
        season_start = pd.Timestamp(year, 11, 1)
        season_hours = int((pd.Timestamp(year + 1, 2, 1) - season_start) / pd.Timedelta(hours=1))
        for _ in range(rng.poisson(lam)):
            start = season_start + pd.Timedelta(hours=int(rng.integers(0, season_hours)))
            end = start + pd.Timedelta(hours=int(rng.integers(24, 73)))
            mask |= (times >= start) & (times < end)
    return mask


def region_rain(times: pd.DatetimeIndex, region: str, rng: np.random.Generator, wet0: bool = False) -> np.ndarray:
    """Hourly rainfall for a climate region (two-state Markov chain + gamma intensities)."""
    n = len(times)
    m = times.month.to_numpy() - 1
    hours = times.hour.to_numpy()
    days_in_month = times.days_in_month.to_numpy()

    p11 = PERSISTENCE[region][m]
    mu = INTENSITY[region][m]
    expected_per_hour = CLIMATE[region][m] / (days_in_month * 24)
    p_wet = np.clip(expected_per_hour / mu, 0.01, 0.5)
    p01 = p_wet * (1 - p11) / (1 - p_wet)
    p01 = p01 * (1 + DIURNAL[region][m] * np.cos(2 * np.pi * (hours - 16) / 24))

    surge = surge_mask(times, region, rng)
    p01 = np.clip(np.where(surge, 0.45, p01), 0, 0.95)
    p11 = np.where(surge, 0.88, p11)
    mu = np.where(surge, mu * 1.5, mu)

    u = rng.random(n)
    amounts = rng.gamma(0.9, mu / 0.9)
    wet = np.empty(n, dtype=bool)
    state = wet0
    for i in range(n):
        state = u[i] < (p11[i] if state else p01[i])
        wet[i] = state
    return np.where(wet, amounts, 0.0)


def station_rain(regional: np.ndarray, params: dict, rng: np.random.Generator) -> np.ndarray:
    n = len(regional)
    rain = regional * params["rain_mult"] * rng.lognormal(0.0, 0.35, n)
    rain[rng.random(n) < 0.12] = 0.0                        # storm missed this gauge
    local = (rng.random(n) < 0.012) & (rain == 0)           # isolated local shower
    rain = np.where(local, rng.gamma(0.8, 3.0, n), rain)
    rain = np.round(rain, 1)
    rain[rain < 0.2] = 0.0
    return rain


def route(rain: np.ndarray, params: dict, state: dict | None = None):
    """Soil moisture + Nash cascade routing. Returns flow Q, seasonal wetness and the end state."""
    state = dict(state) if state else {"moist": 0.3, "store": [0.0] * params["n_res"], "ema": None}
    k, n_res = params["k"], params["n_res"]
    decay_m = np.exp(-1.0 / params["tau_moist"])
    alpha = 1.0 / (20 * 24)                                 # 20-day seasonal wetness memory
    clim_peak = CLIMATE[params["region"]].max() / (30 * 24)

    moist = state["moist"]
    store = list(state["store"])
    ema = state["ema"] if state["ema"] is not None else (float(np.mean(rain[: 24 * 30])) if len(rain) else 0.0)

    q = np.empty(len(rain))
    wetness = np.empty(len(rain))
    for t, p in enumerate(rain):
        moist = min(1.0, moist * decay_m + p / params["moist_cap"])
        inflow = (params["c0"] + params["c1"] * moist) * p
        out = inflow
        for i in range(n_res):
            store[i] += out
            out = store[i] / k
            store[i] -= out
        q[t] = out
        ema = ema + alpha * (p - ema)
        wetness[t] = min(ema / clim_peak, 1.2)
    return q, wetness, {"moist": moist, "store": store, "ema": ema}


def base_level(wetness: np.ndarray, st: dict) -> np.ndarray:
    gap = float(st["AlertLevel"]) - float(st["NormalLevel"])
    return float(st["NormalLevel"]) - 0.35 * gap + 0.45 * gap * np.minimum(wetness, 1.0)


def calibrate(q: np.ndarray, base: np.ndarray, st: dict, params: dict) -> tuple[float, float]:
    """Pick a, b so that P(level >= Danger) and P(level >= Alert) match the station targets."""
    danger, alert = float(st["DangerLevel"]), float(st["AlertLevel"])
    best = (1.0, 0.6, np.inf)
    for b in np.linspace(0.25, 1.2, 39):
        x = np.power(np.maximum(q, 0), b)
        ratio = x / (danger - base)
        thresh = np.quantile(ratio, 1 - params["p_danger"])
        if thresh <= 0:
            continue
        a = 1.0 / thresh
        frac_alert = float(np.mean(base + a * x >= alert))
        err = abs(frac_alert - params["p_alert"])
        if err < best[2]:
            best = (float(a), float(b), err)
    return best[0], best[1]


def damp_above_danger(level: np.ndarray, st: dict) -> np.ndarray:
    danger = float(st["DangerLevel"])
    k = 0.4 * (danger - float(st["NormalLevel"]))
    over = level - danger
    return np.where(over > 0, danger + k * np.log1p(np.maximum(over, 0) / k), level)


def ar_noise(n: int, sd: float, phi: float, rng: np.random.Generator) -> np.ndarray:
    e = rng.normal(0.0, sd * np.sqrt(1 - phi ** 2), n)
    out = np.empty(n)
    acc = 0.0
    for i in range(n):
        acc = phi * acc + e[i]
        out[i] = acc
    return out


def inject_glitches(df: pd.DataFrame, rng: np.random.Generator, rng_m: float) -> pd.DataFrame:
    """Simulate real telemetry problems so the validation step has something to fix."""
    n = len(df)
    df = df.copy()
    gap_idx = rng.choice(n, size=max(1, int(n * 0.0005)), replace=False)
    spike_idx = rng.choice(n, size=max(1, int(n * 0.0005)), replace=False)
    df.loc[df.index[gap_idx], "WaterLevelM"] = np.nan
    df.loc[df.index[spike_idx], "WaterLevelM"] += rng.choice([-1, 1], len(spike_idx)) * rng.uniform(0.3, 0.8, len(spike_idx)) * rng_m
    bad_rain = rng.choice(n, size=max(1, int(n * 0.0002)), replace=False)
    df.loc[df.index[bad_rain], "RainfallMM"] = rng.choice([-5.0, 999.0], len(bad_rain))
    return df


def validate(df: pd.DataFrame, st: dict) -> tuple[pd.DataFrame, dict]:
    """Detect and repair spikes, gaps and impossible rainfall. Returns cleaned data + counts."""
    rng_m = float(st["DangerLevel"]) - float(st["NormalLevel"])
    df = df.sort_values("ReadingTime").drop_duplicates("ReadingTime").copy()
    wl = df["WaterLevelM"]
    med = wl.rolling(5, center=True, min_periods=3).median()
    spikes = ((wl - med).abs() > 0.25 * rng_m) & ((wl - wl.shift(1)).abs() > 0.2 * rng_m) \
        & ((wl - wl.shift(-1)).abs() > 0.2 * rng_m)
    report = {
        "spikes_removed": int(spikes.sum()),
        "level_gaps_filled": int(wl.isna().sum()),
        "rain_invalid_removed": int(((df["RainfallMM"] < 0) | (df["RainfallMM"] > 150)).sum()),
    }
    df.loc[spikes, "WaterLevelM"] = np.nan
    df["WaterLevelM"] = df["WaterLevelM"].interpolate(limit_direction="both")
    # negative or > 150 mm in one hour is a gauge fault, not rain
    bad_rain = (df["RainfallMM"] < 0) | (df["RainfallMM"] > 150)
    df["RainfallMM"] = df["RainfallMM"].mask(bad_rain, 0.0).fillna(0.0)
    return df, report


# --------------------------------------------------------------------------- data access

class Store:
    """Reads stations / history and writes results, to SQL Server or to CSV (offline)."""

    def __init__(self, offline: bool):
        self.offline = offline
        self.conn = None
        if not offline:
            import db
            self.db = db
            self.conn = db.connect()

    # stations -------------------------------------------------------------
    def stations(self) -> list[dict]:
        if self.offline:
            df = pd.read_csv(appconfig.DATA_DIR / "stations.csv")
            df.insert(0, "StationID", range(1, len(df) + 1))
            return df.to_dict("records")
        return self.db.query(self.conn, """
            SELECT StationID, StationCode, StationName, Region, NormalLevel, AlertLevel, WarningLevel, DangerLevel
            FROM dbo.Stations WHERE IsActive = 1 ORDER BY StationID""")

    # generator state ------------------------------------------------------
    def load_params(self) -> dict[int, dict]:
        if self.offline:
            path = appconfig.DATA_DIR / "generator_state.json"
            return {int(k): v for k, v in json.loads(path.read_text()).items()} if path.exists() else {}
        rows = self.db.query(self.conn, "SELECT StationID, ParamsJson FROM dbo.GeneratorState")
        return {r["StationID"]: json.loads(r["ParamsJson"]) for r in rows}

    # history --------------------------------------------------------------
    def history(self, station_id: int, since: pd.Timestamp) -> pd.DataFrame:
        if self.offline:
            df = self._offline_readings()
            df = df[(df.StationID == station_id) & (df.ReadingTime >= since)]
            return df[["ReadingTime", "RainfallMM", "WaterLevelM"]].reset_index(drop=True)
        rows = self.db.query(self.conn, """
            SELECT ReadingTime, CAST(RainfallMM AS FLOAT) AS RainfallMM, CAST(WaterLevelM AS FLOAT) AS WaterLevelM
            FROM dbo.Readings WHERE StationID = ? AND ReadingTime >= ? ORDER BY ReadingTime""",
                             (station_id, since.to_pydatetime()))
        return pd.DataFrame(rows, columns=["ReadingTime", "RainfallMM", "WaterLevelM"])

    def last_time(self, station_id: int):
        if self.offline:
            df = self._offline_readings()
            s = df.loc[df.StationID == station_id, "ReadingTime"]
            return s.max() if len(s) else None
        value = self.db.scalar(self.conn, "SELECT MAX(ReadingTime) FROM dbo.Readings WHERE StationID = ?", (station_id,))
        return pd.Timestamp(value) if value is not None else None

    def reading_count(self) -> int:
        if self.offline:
            path = appconfig.DATA_DIR / "readings.csv"
            return len(self._offline_readings()) if path.exists() else 0
        return int(self.db.scalar(self.conn, "SELECT COUNT_BIG(*) FROM dbo.Readings"))

    def _offline_readings(self) -> pd.DataFrame:
        if not hasattr(self, "_cache"):
            path = appconfig.DATA_DIR / "readings.csv"
            self._cache = pd.read_csv(path, parse_dates=["ReadingTime"]) if path.exists() else pd.DataFrame(
                columns=["StationID", "StationCode", "ReadingTime", "RainfallMM", "WaterLevelM", "RiskLevel"])
        return self._cache

    # writing --------------------------------------------------------------
    def save(self, batch_type: str, data: pd.DataFrame, params: dict[int, dict] | None, meta: dict, replace: bool) -> int:
        data = data.sort_values(["StationID", "ReadingTime"])
        if self.offline:
            path = appconfig.DATA_DIR / "readings.csv"
            if replace or not path.exists():
                data.to_csv(path, index=False)
                (appconfig.DATA_DIR / "predictions.csv").unlink(missing_ok=True)   # stale after regeneration
            else:
                data[["StationID", "StationCode", "ReadingTime", "RainfallMM", "WaterLevelM", "RiskLevel"]].to_csv(
                    path, mode="a", header=False, index=False)
            if params is not None:
                (appconfig.DATA_DIR / "generator_state.json").write_text(json.dumps(params, indent=1))
            return 0

        cur = self.conn.cursor()
        if replace:
            cur.execute("EXEC dbo.sp_ClearOperationalData")
        cur.execute("""
            INSERT INTO dbo.DataBatches (BatchType, CreatedBy, PeriodStart, PeriodEnd, StationCount, RecordCount,
                                         RandomSeed, IsSynthetic, GeneratorVersion, ValidationSummary)
            OUTPUT INSERTED.BatchID
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)""",
                    batch_type, meta.get("user_id"), data.ReadingTime.min().to_pydatetime(),
                    data.ReadingTime.max().to_pydatetime(), int(data.StationID.nunique()), len(data),
                    meta.get("seed"), GENERATOR_VERSION, json.dumps(meta.get("validation", {})))
        batch_id = int(cur.fetchone()[0])

        rows = [(int(r.StationID), r.ReadingTime.to_pydatetime(), float(r.RainfallMM), float(r.WaterLevelM),
                 int(r.RiskLevel), 1, batch_id) for r in data.itertuples(index=False)]
        self.db.bulk_insert(self.conn, "dbo.Readings",
                            ["StationID", "ReadingTime", "RainfallMM", "WaterLevelM", "RiskLevel", "IsSynthetic", "BatchID"],
                            rows)
        if params is not None:
            cur.execute("DELETE FROM dbo.GeneratorState")
            for sid, p in params.items():
                cur.execute("INSERT INTO dbo.GeneratorState (StationID, ParamsJson) VALUES (?, ?)", sid, json.dumps(p))
        self.conn.commit()
        return batch_id

    def log(self, level: str, message: str, details=None, user_id=None):
        if not self.offline:
            self.db.log(self.conn, level, "generator", message, details, user_id)


# --------------------------------------------------------------------------- modes

def generate_full(store: Store, days: int, seed: int, replace: bool, user_id: int | None) -> dict:
    stations = store.stations()
    if not stations:
        raise SystemExit("No active stations found.")
    if store.reading_count() > 0 and not replace:
        raise SystemExit("Readings already exist. Re-run with --replace to wipe readings, predictions and alerts first.")

    rng = np.random.default_rng(seed)
    end = now_local()
    times = pd.date_range(end - pd.Timedelta(hours=days * 24 - 1), end, freq="h")
    sim_times = pd.date_range(times[0] - pd.Timedelta(days=SPIN_UP_DAYS), end, freq="h")
    keep = len(sim_times) - len(times)

    regions = {st["Region"] for st in stations}
    regional = {r: region_rain(sim_times, r, rng) for r in sorted(regions)}

    frames, all_params, validation = [], {}, {}
    for st in stations:
        params = station_params(st)
        rain = station_rain(regional[st["Region"]], params, rng)
        q, wetness, _ = route(rain, params)
        rain, q, wetness = rain[keep:], q[keep:], wetness[keep:]
        base = base_level(wetness, st)
        a, b = calibrate(q, base, st, params)
        params.update({"a": a, "b": b})

        rng_m = float(st["DangerLevel"]) - float(st["NormalLevel"])
        level = base + a * np.power(q, b) + ar_noise(len(q), params["noise_frac"] * rng_m, params["ar_phi"], rng)
        level = damp_above_danger(level, st)

        df = pd.DataFrame({"ReadingTime": times, "RainfallMM": rain, "WaterLevelM": level})
        df = inject_glitches(df, rng, rng_m)
        df, report = validate(df, st)
        df["WaterLevelM"] = df["WaterLevelM"].round(2)
        df["RiskLevel"] = risk_level(df["WaterLevelM"], float(st["AlertLevel"]), float(st["WarningLevel"]), float(st["DangerLevel"]))
        df.insert(0, "StationCode", st["StationCode"])
        df.insert(0, "StationID", int(st["StationID"]))
        frames.append(df)
        all_params[int(st["StationID"])] = params
        validation[st["StationCode"]] = report

        dist = df["RiskLevel"].value_counts(normalize=True).reindex(range(4), fill_value=0)
        print(f"  {st['StationCode']:<8} rows={len(df):>6}  Normal {dist[0]:6.1%}  Alert {dist[1]:6.1%}  "
              f"Warning {dist[2]:6.1%}  Danger {dist[3]:6.1%}  rain/yr {df.RainfallMM.sum() / days * 365:7.0f} mm")

    data = pd.concat(frames, ignore_index=True)
    batch_id = store.save("FULL", data, all_params,
                          {"user_id": user_id, "seed": seed, "validation": validation}, replace=True)
    return {"mode": "full", "batch_id": batch_id, "records": len(data), "stations": len(stations),
            "period_start": str(times[0]), "period_end": str(times[-1]),
            "level_share": {name: round(float((data.RiskLevel == i).mean()), 4)
                            for i, name in enumerate(["Normal", "Alert", "Warning", "Danger"])},
            "validation_totals": {k: sum(v[k] for v in validation.values()) for k in next(iter(validation.values()))}}


def generate_append(store: Store, hours: int | None, catch_up: bool, storm: str | None,
                    storm_hours: int, seed: int | None, user_id: int | None) -> dict:
    stations = store.stations()
    params_by_id = store.load_params()
    rng = np.random.default_rng(seed)

    if storm and storm not in {s["StationCode"] for s in stations}:
        raise SystemExit(f"Unknown or inactive station code for --storm: {storm}")

    # figure out the hours to add (all stations move forward together)
    last_times = {s["StationID"]: store.last_time(s["StationID"]) for s in stations}
    known = [t for t in last_times.values() if t is not None]
    if not known:
        raise SystemExit("No readings yet. Run a full generation first (--days 730 --replace).")
    start = min(known) + pd.Timedelta(hours=1)
    if catch_up:
        end = now_local()
        if end < start:
            return {"mode": "append", "records": 0, "message": "Already up to date."}
        if (end - start) / pd.Timedelta(hours=1) + 1 > MAX_CATCH_UP_HOURS:
            start = end - pd.Timedelta(hours=MAX_CATCH_UP_HOURS - 1)
    else:
        end = start + pd.Timedelta(hours=hours - 1)
    new_times = pd.date_range(start, end, freq="h")

    frames, skipped = [], []
    regional_cache: dict[str, np.ndarray] = {}
    for st in stations:
        sid = int(st["StationID"])
        params = params_by_id.get(sid)
        if params is None or last_times[sid] is None:
            skipped.append(st["StationCode"])
            continue
        times = new_times[new_times > last_times[sid]]
        if len(times) == 0:
            continue

        # replay recent history to restore soil moisture and river storage
        hist = store.history(sid, last_times[sid] - pd.Timedelta(days=WARM_UP_DAYS))
        q_hist, wet_hist, state = route(hist["RainfallMM"].to_numpy(float), params)
        sim_last = base_level(wet_hist[-1:], st)[0] + params["a"] * q_hist[-1] ** params["b"]
        offset = float(hist["WaterLevelM"].iloc[-1]) - float(damp_above_danger(np.array([sim_last]), st)[0])

        region = st["Region"]
        if region not in regional_cache:
            wet0 = bool(hist["RainfallMM"].iloc[-1] > 0)
            regional_cache[region] = region_rain(new_times, region, rng, wet0=wet0)
        regional = regional_cache[region][len(new_times) - len(times):]
        rain = station_rain(regional, params, rng)
        if storm == st["StationCode"]:
            n_storm = min(storm_hours, len(rain))
            rain[:n_storm] = np.round(rng.uniform(25, 50, n_storm), 1)

        q, wetness, _ = route(rain, params, state)
        rng_m = float(st["DangerLevel"]) - float(st["NormalLevel"])
        decay = 0.9 ** np.arange(1, len(times) + 1)
        level = base_level(wetness, st) + params["a"] * np.power(q, params["b"]) + offset * decay \
            + ar_noise(len(q), params["noise_frac"] * rng_m, params["ar_phi"], rng) * 0.5
        level = np.round(damp_above_danger(level, st), 2)

        frames.append(pd.DataFrame({
            "StationID": sid, "StationCode": st["StationCode"], "ReadingTime": times,
            "RainfallMM": rain, "WaterLevelM": level,
            "RiskLevel": risk_level(level, float(st["AlertLevel"]), float(st["WarningLevel"]), float(st["DangerLevel"])),
        }))

    if not frames:
        return {"mode": "append", "records": 0, "skipped": skipped, "message": "Nothing to append."}
    data = pd.concat(frames, ignore_index=True)
    batch_type = "STORM" if storm else "APPEND"
    batch_id = store.save(batch_type, data, None, {"user_id": user_id, "seed": seed,
                                                   "validation": {"storm_station": storm}}, replace=False)
    latest = data.sort_values("ReadingTime").groupby("StationCode").tail(1)
    for r in latest.itertuples(index=False):
        print(f"  {r.StationCode:<8} {r.ReadingTime}  level {r.WaterLevelM:7.2f} m  level class {r.RiskLevel}  rain {r.RainfallMM} mm")
    return {"mode": batch_type.lower(), "batch_id": batch_id, "records": len(data),
            "period_start": str(new_times[0]), "period_end": str(new_times[-1]),
            "storm_station": storm, "skipped": skipped}


# --------------------------------------------------------------------------- CLI

def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description="Generate synthetic flood monitoring data calibrated to JPS thresholds.")
    mode = ap.add_mutually_exclusive_group()
    mode.add_argument("--days", type=int, help="full generation: number of days ending at the current hour (default 730)")
    mode.add_argument("--append-hours", type=int, help="continue the existing series by N hours")
    mode.add_argument("--catch-up", action="store_true", help="append every missing hour up to now (max 168)")
    ap.add_argument("--seed", type=int, default=None, help="random seed (full generation defaults to 42)")
    ap.add_argument("--replace", action="store_true", help="full generation: wipe readings, predictions and alerts first")
    ap.add_argument("--storm", metavar="STATION_CODE", help="append mode: inject an intense storm at this station")
    ap.add_argument("--storm-hours", type=int, default=6, help="hours of intense rain for --storm (default 6)")
    ap.add_argument("--user-id", type=int, default=None, help="UserID recorded as the batch creator")
    ap.add_argument("--offline", action="store_true", help="use CSV files in python/data instead of SQL Server")
    args = ap.parse_args(argv)

    started = time.time()
    store = Store(offline=args.offline)
    try:
        if args.append_hours or args.catch_up:
            if args.append_hours is not None and not 1 <= args.append_hours <= MAX_CATCH_UP_HOURS:
                ap.error(f"--append-hours must be between 1 and {MAX_CATCH_UP_HOURS}")
            print("Appending synthetic readings...")
            result = generate_append(store, args.append_hours, args.catch_up, args.storm, args.storm_hours,
                                     args.seed, args.user_id)
        else:
            days = args.days or 730
            if days < 30:
                ap.error("--days must be at least 30")
            seed = 42 if args.seed is None else args.seed
            print(f"Generating {days} days of hourly data (seed {seed})...")
            result = generate_full(store, days, seed, args.replace, args.user_id)
        result["seconds"] = round(time.time() - started, 1)
        store.log("INFO", f"Synthetic data {result['mode']}: {result['records']} records", result, args.user_id)
        print("Done.")
        print("RESULT " + json.dumps(result, default=str))
        return 0
    except SystemExit:
        raise
    except Exception as exc:
        store.log("ERROR", f"Data generation failed: {exc}", None, args.user_id)
        print(f"ERROR: {exc}", file=sys.stderr)
        raise


if __name__ == "__main__":
    sys.exit(main())
