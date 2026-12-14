"""Shared configuration: reads ../config/app.ini (the same file the PHP portal uses)."""
from __future__ import annotations

import configparser
import os
from pathlib import Path

PY_DIR = Path(__file__).resolve().parent
ROOT_DIR = PY_DIR.parent
DATA_DIR = PY_DIR / "data"
MODEL_DIR = PY_DIR / "models"
CONFIG_PATH = Path(os.environ.get("FLOOD_CONFIG", ROOT_DIR / "config" / "app.ini"))

_parser: configparser.ConfigParser | None = None


def _load() -> configparser.ConfigParser:
    global _parser
    if _parser is None:
        parser = configparser.ConfigParser(interpolation=None)
        if CONFIG_PATH.exists():
            parser.read(CONFIG_PATH, encoding="utf-8")
        _parser = parser
    return _parser


def get(section: str, key: str, default: str = "") -> str:
    """Return a setting with surrounding double quotes removed (PHP-style ini values)."""
    parser = _load()
    if not parser.has_option(section, key):
        return default
    value = parser.get(section, key).strip()
    if len(value) >= 2 and value[0] == value[-1] == '"':
        value = value[1:-1]
    return value


def get_int(section: str, key: str, default: int) -> int:
    try:
        return int(get(section, key, str(default)))
    except ValueError:
        return default


def config_exists() -> bool:
    return CONFIG_PATH.exists()


TIMEZONE = get("app", "timezone", "Asia/Kuala_Lumpur")
HORIZON_HOURS = get_int("app", "horizon_hours", 6)
