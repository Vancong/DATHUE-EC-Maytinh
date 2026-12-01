from __future__ import annotations

from datetime import date, timedelta
import numpy as np
import pandas as pd
import pytest
from fastapi.testclient import TestClient

from app.main import create_app
from app.services.data_processor import (
    InsufficientHistoricalDataError,
    _query_real_delivered_sales,
    build_complete_daily_panel,
    load_active_products,
    load_training_dataset,
)
from app.services.evaluation_service import compute_regression_metrics
from app.services.feature_engineering import (
    FEATURE_COLUMNS,
    create_supervised_features,
    fit_training_stats,
)
from app.services.forecast_service import (
    predict_batch_demand,
    predict_product_demand,
)
from app.services.inventory_recommender import compute_product_recommendation
from app.services.model_trainer import load_trained_bundle, train_xgboost_model


def test_data_preprocessing_and_order_status_filtering(isolated_env):
    """Only 'delivered' orders are counted; pending, cancelled, failed_delivery, and inactive products are excluded."""
    engine = isolated_env["engine"]
    products = load_active_products(engine)
    assert set(products["product_id"].tolist()) == {1, 2, 3}
    assert 4 not in set(products["product_id"].tolist())

    real_sales = _query_real_delivered_sales(engine)
    start_60 = pd.Timestamp(isolated_env["start_60"])
    first_day_fast = real_sales[(real_sales["product_id"] == 1) & (real_sales["sale_date"] == start_60)]
    assert len(first_day_fast) == 1
    # The three 99-unit orders in pending/cancelled/failed_delivery on start_60 MUST NOT be counted!
    assert float(first_day_fast.iloc[0]["quantity_sold"]) < 20.0


def test_zero_sales_days_and_missing_values_no_future_leakage():
    """Days without orders become quantity_sold=0; missing prices forward-fill causally; future rows are excluded."""
    today = pd.Timestamp(date.today())
    d1 = today - pd.Timedelta(days=4)
    d2 = today - pd.Timedelta(days=3)
    d3 = today - pd.Timedelta(days=2)
    d_future = today + pd.Timedelta(days=3)

    products_df = pd.DataFrame(
        [
            {
                "product_id": 10,
                "sku": "SKU-10",
                "product_name": "Test GPU",
                "category_id": 1,
                "regular_price": 10000000.0,
                "sale_price": 9500000.0,
                "effective_price": 9500000.0,
                "stock_quantity": 8,
                "min_stock": 3,
                "sold_quantity": 5,
                "created_at": d1.isoformat(),
            }
        ]
    )

    raw_sales = pd.DataFrame(
        [
            {"product_id": 10, "sale_date": d1, "quantity_sold": 3.0, "selling_price": 9000000.0, "discount_rate": 0.10, "is_promotion": 1},
            {"product_id": 10, "sale_date": d3, "quantity_sold": 2.0, "selling_price": np.nan, "discount_rate": np.nan, "is_promotion": np.nan},
            # Future sale that MUST be filtered out
            {"product_id": 10, "sale_date": d_future, "quantity_sold": 99.0, "selling_price": 5000000.0, "discount_rate": 0.50, "is_promotion": 1},
        ]
    )

    panel = build_complete_daily_panel(products_df, raw_sales, lookback_days=30, reference_today=today)
    # Should cover d1, d2, d3 (3 days), NOT d_future
    assert panel["sale_date"].max() == d3
    assert len(panel) == 3

    # Middle day d2 had no transaction -> quantity_sold == 0.0, price forward-filled from d1 (9,000,000)
    row_d2 = panel[panel["sale_date"] == d2].iloc[0]
    assert float(row_d2["quantity_sold"]) == 0.0
    assert float(row_d2["selling_price"]) == 9000000.0
    assert not panel.isna().any().any()


def test_feature_engineering_is_strictly_causal(isolated_env):
    """Lag and rolling features on day t must only depend on days <= t-1."""
    ds = load_training_dataset(isolated_env["engine"], isolated_env["settings"], data_source="real_orders", lookback_days=60)
    panel = ds.daily_df
    train_end = pd.Timestamp(panel["sale_date"].min()) + pd.Timedelta(days=40)

    stats = fit_training_stats(panel, train_end_date=train_end)
    sup_a = create_supervised_features(panel, stats)

    # Mutate quantity_sold on the final date heavily and verify features for the final date do NOT change!
    last_date = panel["sale_date"].max()
    mutated_panel = panel.copy()
    mutated_panel.loc[mutated_panel["sale_date"] == last_date, "quantity_sold"] = 9999.0
    sup_b = create_supervised_features(mutated_panel, stats)

    last_a = sup_a[sup_a["sale_date"] == last_date][FEATURE_COLUMNS].reset_index(drop=True)
    last_b = sup_b[sup_b["sale_date"] == last_date][FEATURE_COLUMNS].reset_index(drop=True)
    pd.testing.assert_frame_equal(last_a, last_b)


def test_insufficient_historical_data_raises_clean_error(sparse_env):
    """Training when real delivered orders have < 21 days raises InsufficientHistoricalDataError."""
    with pytest.raises(InsufficientHistoricalDataError):
        load_training_dataset(
            engine=sparse_env["engine"],
            settings=sparse_env["settings"],
            data_source="real_orders",
            lookback_days=60,
        )


def test_safe_mape_handles_all_zeros_and_partial_zeros():
    """Safe MAPE never divides by zero even when actuals contain zeros or all zeros."""
    m_all_zero = compute_regression_metrics(np.array([0.0, 0.0, 0.0]), np.array([0.2, 0.0, 0.5]))
    assert m_all_zero["mape_nonzero"] is None
    assert m_all_zero["zero_actual_count"] == 3

    m_mixed = compute_regression_metrics(np.array([0.0, 4.0, 2.0]), np.array([1.0, 3.0, 2.0]))
    # Non-zero errors: |4-3|/4 = 0.25, |2-2|/2 = 0.0 -> mean = 12.5%
    assert m_mixed["mape_nonzero"] == 12.5
    assert m_mixed["nonzero_actual_count"] == 2
    assert m_mixed["zero_actual_count"] == 1


def test_model_training_reloading_and_forecasting_boundaries(isolated_env):
    """Train real XGBoost model, reload artifact from disk, forecast 7 & 30 days, and verify cold-start & non-negative bounds."""
    engine = isolated_env["engine"]
    settings = isolated_env["settings"]

    res = train_xgboost_model(engine=engine, settings=settings, data_source="real_orders", lookback_days=60)
    assert res["status"] == "ready"
    assert res["training_data_source"] == "real_orders"
    assert res["test_metrics"]["mae"] >= 0.0
    assert res["test_metrics"]["rmse"] >= 0.0

    # Reload model from disk
    reloaded = load_trained_bundle(settings.models_dir)
    assert reloaded is not None
    assert reloaded["metadata"]["model_version"] == res["model_version"]

    # 7-day forecast on established product (#1)
    fc7 = predict_product_demand(engine=engine, settings=settings, product_id=1, horizon_days=7)
    assert len(fc7["forecast"]["forecast_series"]) == 7
    assert fc7["forecast"]["used_cold_start_fallback"] is False
    for pt in fc7["forecast"]["forecast_series"]:
        assert pt["predicted_quantity"] >= 0.0
        assert pt["lower_bound"] >= 0.0
        assert pt["lower_bound"] <= pt["predicted_quantity"] <= pt["upper_bound"]

    # 30-day forecast on brand-new cold-start product (#3, < 7 days history)
    fc30_new = predict_product_demand(engine=engine, settings=settings, product_id=3, horizon_days=30)
    assert len(fc30_new["forecast"]["forecast_series"]) == 30
    assert fc30_new["forecast"]["used_cold_start_fallback"] is True
    assert fc30_new["forecast"]["forecast_series"][0]["confidence_note"] == "cold_start_fallback"

    # Batch forecast
    batch = predict_batch_demand(engine=engine, settings=settings, horizon_days=7)
    assert batch["total_products"] == 3


def test_inventory_recommendation_levels_and_no_double_safety_stock():
    """Verify CRITICAL, WARNING, NORMAL, OVERSTOCK classifications and exact single safety-stock formula."""
    # 1. CRITICAL: stock=2, 7-day demand=14 (2/day), lead_time=5 -> lead_time_demand=10 > stock=2
    crit = compute_product_recommendation(
        product_id=1,
        sku="CRIT-01",
        product_name="Fast Mouse",
        current_stock=2,
        min_stock=5,
        horizon_days=7,
        forecast_demand=14.0,
        demand_std_daily=0.5,
        lead_time_days=5,
        safety_stock_days=2,
    )
    assert crit["alert_level"] == "CRITICAL"
    # safety_stock = ceil(max(1.65*0.5*sqrt(5)=1.84, 2.0*2=4.0)) = 4
    # target_stock = ceil(14.0 + 4) = 18 (NOT 14 + ROP!)
    assert crit["safety_stock"] == 4
    assert crit["target_stock"] == 18
    assert crit["recommended_import_quantity"] == 16

    # 2. OVERSTOCK: stock=50, 30-day demand=3.0 (0.1/day -> DOS=500 days > 75)
    over = compute_product_recommendation(
        product_id=2,
        sku="OVER-02",
        product_name="Slow Flagship",
        current_stock=50,
        min_stock=5,
        horizon_days=30,
        forecast_demand=3.0,
        demand_std_daily=0.2,
    )
    assert over["alert_level"] == "OVERSTOCK"
    assert over["recommended_import_quantity"] == 0

    # 3. NORMAL: stock=25, 7-day demand=14.0 (2/day -> DOS=12.5 days, target=18)
    norm = compute_product_recommendation(
        product_id=3,
        sku="NORM-03",
        product_name="Balanced SSD",
        current_stock=25,
        min_stock=5,
        horizon_days=7,
        forecast_demand=14.0,
        demand_std_daily=0.5,
        lead_time_days=5,
        safety_stock_days=2,
    )
    assert norm["alert_level"] == "NORMAL"
    assert norm["recommended_import_quantity"] == 0


def test_api_authentication_and_endpoints(isolated_env):
    """Protected endpoints reject unauthenticated/invalid tokens; valid token trains & serves forecasts."""
    app = create_app()
    client = TestClient(app)

    # Public health endpoint works without token
    r_health = client.get("/health")
    assert r_health.status_code == 200
    assert r_health.json()["database_connected"] is True

    # Missing token -> 401
    r_no_auth = client.get("/api/v1/training/status")
    assert r_no_auth.status_code == 401

    # Invalid token -> 403
    r_bad_auth = client.get("/api/v1/training/status", headers={"X-AI-Service-Token": "wrong-token"})
    assert r_bad_auth.status_code == 403

    headers = {"X-AI-Service-Token": "test-secret-token-123"}

    # Untrained forecast -> 409 Conflict
    r_untrained = client.post("/api/v1/forecast/predict", json={"product_id": 1, "horizon_days": 7}, headers=headers)
    assert r_untrained.status_code == 409

    # Train via API
    r_train = client.post("/api/v1/training/train", json={"data_source": "auto", "lookback_days": 60}, headers=headers)
    assert r_train.status_code == 200
    assert r_train.json()["status"] == "ready"

    # Evaluation metrics
    r_eval = client.get("/api/v1/evaluation/metrics", headers=headers)
    assert r_eval.status_code == 200
    assert len(r_eval.json()["comparison_table"]) > 0

    # Inventory recommendations
    r_rec = client.get("/api/v1/inventory/recommendations?horizon_days=7", headers=headers)
    assert r_rec.status_code == 200
    assert len(r_rec.json()["items"]) == 3
