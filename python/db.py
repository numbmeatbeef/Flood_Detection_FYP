"""Microsoft SQL Server access through pyodbc."""
from __future__ import annotations

import json
from typing import Iterable, Sequence

import appconfig


def connect():
    """Open a connection using the [database] section of config/app.ini."""
    try:
        import pyodbc  # imported lazily so --offline mode works without it
    except ImportError as exc:  # pragma: no cover
        raise SystemExit("pyodbc is not installed. Run: pip install -r requirements.txt") from exc

    if not appconfig.config_exists():
        raise SystemExit(f"Config file not found: {appconfig.CONFIG_PATH}\n"
                         "Copy config/app.example.ini to config/app.ini first.")

    driver = appconfig.get("database", "odbc_driver", "ODBC Driver 18 for SQL Server")
    parts = [
        f"DRIVER={{{driver}}}",
        f"SERVER={appconfig.get('database', 'server', 'localhost')}",
        f"DATABASE={appconfig.get('database', 'name', 'FloodRiskDB')}",
    ]
    user = appconfig.get("database", "username")
    if user:
        password = appconfig.get("database", "password").replace("}", "}}")
        parts += [f"UID={user}", f"PWD={{{password}}}"]
    else:
        parts.append("Trusted_Connection=yes")
    parts.append("Encrypt=" + ("yes" if appconfig.get("database", "encrypt", "1") == "1" else "no"))
    if appconfig.get("database", "trust_server_certificate", "1") == "1":
        parts.append("TrustServerCertificate=yes")
    return pyodbc.connect(";".join(parts), autocommit=False)


def query(conn, sql: str, params: Sequence = ()) -> list[dict]:
    cur = conn.cursor()
    cur.execute(sql, *params) if params else cur.execute(sql)
    cols = [c[0] for c in cur.description]
    return [dict(zip(cols, row)) for row in cur.fetchall()]


def scalar(conn, sql: str, params: Sequence = ()):
    cur = conn.cursor()
    cur.execute(sql, *params) if params else cur.execute(sql)
    row = cur.fetchone()
    return row[0] if row else None


def bulk_insert(conn, table: str, columns: Sequence[str], rows: Iterable[Sequence], chunk: int = 5000) -> int:
    """Fast multi-row insert. Values must be plain Python types (not numpy)."""
    rows = list(rows)
    if not rows:
        return 0
    cur = conn.cursor()
    cur.fast_executemany = True
    sql = f"INSERT INTO {table} ({', '.join(columns)}) VALUES ({', '.join('?' * len(columns))})"
    for start in range(0, len(rows), chunk):
        cur.executemany(sql, rows[start:start + chunk])
    return len(rows)


def log(conn, level: str, source: str, message: str, details=None, user_id: int | None = None) -> None:
    """Write to dbo.SystemLogs; never let logging break the main task."""
    try:
        if details is not None and not isinstance(details, str):
            details = json.dumps(details, default=str)
        cur = conn.cursor()
        cur.execute("INSERT INTO dbo.SystemLogs (LogLevel, Source, UserID, Message, Details) VALUES (?, ?, ?, ?, ?)",
                    level, source, user_id, message[:1000], details)
        conn.commit()
    except Exception as exc:  # pragma: no cover
        print(f"[warn] could not write system log: {exc}")
