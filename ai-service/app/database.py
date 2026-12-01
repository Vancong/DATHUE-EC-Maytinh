from __future__ import annotations

from functools import lru_cache
from sqlalchemy import create_engine, text
from sqlalchemy.engine import Engine
from app.config import Settings, get_settings


@lru_cache(maxsize=4)
def _cached_engine(db_url: str) -> Engine:
    connect_args = {}
    if db_url.startswith("mysql"):
        connect_args = {"connect_timeout": 5, "read_timeout": 20}
    return create_engine(
        db_url,
        pool_pre_ping=True,
        pool_recycle=1800,
        connect_args=connect_args,
    )


def get_engine(settings: Settings | None = None) -> Engine:
    cfg = settings or get_settings()
    return _cached_engine(cfg.build_database_url())


def check_database_connection(engine: Engine) -> bool:
    try:
        with engine.connect() as conn:
            conn.execute(text("SELECT 1"))
        return True
    except Exception:
        return False
