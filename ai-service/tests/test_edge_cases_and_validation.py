from __future__ import annotations

import pandas as pd
from fastapi.testclient import TestClient

from app.main import create_app
from app.services.feature_engineering import apply_outlier_clipping, fit_training_stats
from app.services.inventory_recommender import compute_product_recommendation


def test_outlier_clipping_fitted_only_on_train_period():
    """Outlier threshold must be learned strictly from training dates and never inflated by test anomalies."""
    dates = pd.date_range("2026-06-01", periods=25, freq="D")
    qtys = [2.0] * 20 + [500.0] * 5  # Extreme spike in test period (days 21..25)
    df = pd.DataFrame(
        {
            "product_id": [1] * 25,
            "category_id": [1] * 25,
            "sale_date": dates,
            "quantity_sold": qtys,
        }
    )
    train_end = dates[19]
    stats = fit_training_stats(df, train_end_date=train_end)
    assert stats.outlier_caps[1] < 20.0

    clipped = apply_outlier_clipping(df, stats)
    assert float(clipped["quantity_clean"].max()) == stats.outlier_caps[1]


def test_zero_forecast_demand_yields_zero_safety_stock():
    rec = compute_product_recommendation(
        product_id=99,
        sku="ZERO-99",
        product_name="Zero Demand Item",
        current_stock=5,
        min_stock=5,
        horizon_days=7,
        forecast_demand=0.0,
    )
    assert rec["safety_stock"] == 0
    assert rec["recommended_import_quantity"] == 0


def test_warning_alert_when_stock_below_reorder_point_but_above_lead_time_demand():
    # avg_daily = 1.0, lead_time = 5 -> lead_time_demand = 5.0
    # current_stock = 6 >= 5.0 (not CRITICAL), safety_stock = 2 -> ROP = 7 -> 6 <= 7 -> WARNING
    rec = compute_product_recommendation(
        product_id=55,
        sku="WARN-55",
        product_name="Monitor 27",
        current_stock=6,
        min_stock=4,
        horizon_days=7,
        forecast_demand=7.0,
        demand_std_daily=0.2,
        lead_time_days=5,
        safety_stock_days=2,
    )
    assert rec["alert_level"] == "WARNING"
    assert rec["recommended_import_quantity"] == 3  # target = 7 + 2 = 9; 9 - 6 = 3


def test_pydantic_validation_and_404_product(isolated_env):
    app = create_app()
    client = TestClient(app)
    headers = {"X-AI-Service-Token": "test-secret-token-123"}

    # Invalid horizon_days (must be 7 or 30)
    r_bad_horizon = client.post(
        "/api/v1/forecast/predict",
        json={"product_id": 1, "horizon_days": 15},
        headers=headers,
    )
    assert r_bad_horizon.status_code == 422

    # Train first, then query non-existent product -> 404, then check forecast history
    client.post("/api/v1/training/train", json={"data_source": "real_orders", "lookback_days": 60}, headers=headers)

    r_missing = client.post(
        "/api/v1/forecast/predict",
        json={"product_id": 9999, "horizon_days": 7},
        headers=headers,
    )
    assert r_missing.status_code == 404

    client.post("/api/v1/forecast/predict", json={"product_id": 1, "horizon_days": 7}, headers=headers)
    r_hist = client.get("/api/v1/forecast/history", headers=headers)
    assert r_hist.status_code == 200
    assert len(r_hist.json()["items"]) >= 1


def test_real_orders_insufficient_returns_422_via_api(sparse_env):
    app = create_app()
    client = TestClient(app)
    headers = {"X-AI-Service-Token": "test-secret-token-123"}

    r = client.post(
        "/api/v1/training/train",
        json={"data_source": "real_orders", "lookback_days": 60},
        headers=headers,
    )
    assert r.status_code == 422
    assert r.json()["detail"]["code"] == "insufficient_data"
