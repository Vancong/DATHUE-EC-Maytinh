from __future__ import annotations

from datetime import date, timedelta
from pathlib import Path
import sqlite3
import numpy as np
import pytest
from sqlalchemy import create_engine

from app.config import Settings
from app.database import _cached_engine


def _init_schema(cur: sqlite3.Cursor) -> None:
    cur.executescript(
        """
        CREATE TABLE products (
            id INTEGER PRIMARY KEY,
            category_id INTEGER,
            sku TEXT NOT NULL,
            name TEXT NOT NULL,
            price REAL NOT NULL,
            sale_price REAL,
            stock_quantity INTEGER NOT NULL DEFAULT 0,
            min_stock INTEGER NOT NULL DEFAULT 5,
            sold_quantity INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT,
            deleted_at TEXT
        );

        CREATE TABLE orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_code TEXT NOT NULL,
            subtotal REAL NOT NULL,
            discount_amount REAL NOT NULL DEFAULT 0,
            total_amount REAL NOT NULL,
            order_status TEXT NOT NULL,
            created_at TEXT NOT NULL,
            deleted_at TEXT
        );

        CREATE TABLE order_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            product_id INTEGER NOT NULL,
            quantity INTEGER NOT NULL,
            unit_price REAL NOT NULL,
            total_price REAL NOT NULL
        );
        """
    )


@pytest.fixture()
def isolated_env(tmp_path: Path, monkeypatch: pytest.MonkeyPatch):
    """
    Create an isolated SQLite database with 60 days of real `delivered` orders
    plus `pending`, `cancelled`, and `failed_delivery` orders that must be excluded.
    """
    db_file = tmp_path / "test_techstore.sqlite"
    models_dir = tmp_path / "models"
    models_dir.mkdir(parents=True, exist_ok=True)

    conn = sqlite3.connect(db_file)
    cur = conn.cursor()
    _init_schema(cur)

    today = date.today()
    start_60 = today - timedelta(days=60)

    cur.executemany(
        """
        INSERT INTO products (id, category_id, sku, name, price, sale_price, stock_quantity, min_stock, sold_quantity, is_active, created_at, deleted_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        """,
        [
            (1, 10, "MOUSE-FAST-01", "Logitech G Pro X Superlight", 3500000, 3200000, 4, 5, 180, 1, start_60.isoformat(), None),
            (2, 20, "LAPTOP-SLOW-02", "MacBook Pro 16 M3 Max", 85000000, None, 40, 3, 5, 1, start_60.isoformat(), None),
            (3, 10, "NEW-HEADSET-03", "Razer BlackShark V2 New", 2500000, 2300000, 12, 5, 0, 1, (today - timedelta(days=1)).isoformat(), None),
            (4, 10, "INACTIVE-04", "Discontinued GPU", 15000000, None, 0, 5, 0, 0, start_60.isoformat(), None),
        ],
    )

    rng = np.random.default_rng(42)
    order_id = 1
    for d in range(60):
        dt = start_60 + timedelta(days=d)
        is_wknd = dt.weekday() in (5, 6)
        qty_fast = int(max(1, round((6.0 if is_wknd else 3.5) + rng.normal(0, 0.5))))
        sub = qty_fast * 3200000.0
        disc = 200000.0 if d % 10 == 0 else 0.0

        cur.execute(
            "INSERT INTO orders (id, order_code, subtotal, discount_amount, total_amount, order_status, created_at, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            (order_id, f"ORD-DEL-{order_id}", sub, disc, sub - disc, "delivered", f"{dt.isoformat()} 10:00:00", None),
        )
        cur.execute(
            "INSERT INTO order_items (order_id, product_id, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?)",
            (order_id, 1, qty_fast, 3200000.0, sub),
        )
        order_id += 1

        if is_wknd and d % 14 == 0:
            cur.execute(
                "INSERT INTO orders (id, order_code, subtotal, discount_amount, total_amount, order_status, created_at, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                (order_id, f"ORD-DEL-{order_id}", 85000000.0, 0.0, 85000000.0, "delivered", f"{dt.isoformat()} 14:00:00", None),
            )
            cur.execute(
                "INSERT INTO order_items (order_id, product_id, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?)",
                (order_id, 2, 1, 85000000.0, 85000000.0),
            )
            order_id += 1

    # Add non-delivered orders on start_60 that MUST NOT be counted in actual sales!
    for bad_status in ("pending", "cancelled", "failed_delivery"):
        cur.execute(
            "INSERT INTO orders (id, order_code, subtotal, discount_amount, total_amount, order_status, created_at, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            (order_id, f"ORD-{bad_status.upper()}", 32000000.0, 0.0, 32000000.0, bad_status, f"{start_60.isoformat()} 18:00:00", None),
        )
        cur.execute(
            "INSERT INTO order_items (order_id, product_id, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?)",
            (order_id, 1, 99, 3200000.0, 316800000.0),
        )
        order_id += 1

    conn.commit()
    conn.close()

    sqlite_url = f"sqlite:///{db_file}"
    monkeypatch.setenv("SQLITE_TEST_URL", sqlite_url)
    monkeypatch.setenv("AI_MODELS_DIR", str(models_dir))
    monkeypatch.setenv("AI_SERVICE_TOKEN", "test-secret-token-123")
    monkeypatch.setenv("AUTO_TRAIN_ON_STARTUP", "false")
    _cached_engine.cache_clear()

    settings = Settings()
    engine = create_engine(sqlite_url)
    return {"settings": settings, "engine": engine, "models_dir": models_dir, "today": today, "start_60": start_60}


@pytest.fixture()
def sparse_env(tmp_path: Path, monkeypatch: pytest.MonkeyPatch):
    """Isolated SQLite database with only 1 delivered order (insufficient history)."""
    db_file = tmp_path / "sparse_techstore.sqlite"
    models_dir = tmp_path / "sparse_models"
    models_dir.mkdir(parents=True, exist_ok=True)

    conn = sqlite3.connect(db_file)
    cur = conn.cursor()
    _init_schema(cur)

    today = date.today()
    cur.execute(
        "INSERT INTO products (id, category_id, sku, name, price, sale_price, stock_quantity, min_stock, sold_quantity, is_active, created_at, deleted_at) VALUES (1, 10, 'P1', 'Mouse', 1000000, NULL, 5, 2, 1, 1, ?, NULL)",
        (today.isoformat(),),
    )
    cur.execute(
        "INSERT INTO orders (id, order_code, subtotal, discount_amount, total_amount, order_status, created_at, deleted_at) VALUES (1, 'ORD-1', 1000000, 0, 1000000, 'delivered', ?, NULL)",
        (f"{today.isoformat()} 10:00:00",),
    )
    cur.execute(
        "INSERT INTO order_items (order_id, product_id, quantity, unit_price, total_price) VALUES (1, 1, 1, 1000000, 1000000)"
    )
    conn.commit()
    conn.close()

    sqlite_url = f"sqlite:///{db_file}"
    monkeypatch.setenv("SQLITE_TEST_URL", sqlite_url)
    monkeypatch.setenv("AI_MODELS_DIR", str(models_dir))
    monkeypatch.setenv("AI_SERVICE_TOKEN", "test-secret-token-123")
    monkeypatch.setenv("AUTO_TRAIN_ON_STARTUP", "false")
    _cached_engine.cache_clear()

    settings = Settings()
    engine = create_engine(sqlite_url)
    return {"settings": settings, "engine": engine, "models_dir": models_dir}
