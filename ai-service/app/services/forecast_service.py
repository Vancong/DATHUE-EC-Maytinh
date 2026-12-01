from __future__ import annotations

from datetime import date, datetime, timezone
import json
import math
from pathlib import Path
from typing import Any

import numpy as np
import pandas as pd
from sqlalchemy.engine import Engine

from app.config import Settings
from app.services.data_processor import (
    InsufficientHistoricalDataError,
    build_complete_daily_panel,
    load_active_products,
    load_training_dataset,
)
from app.services.feature_engineering import (
    FEATURE_COLUMNS,
    TrainingStats,
    apply_outlier_clipping,
    build_single_step_feature_row,
)
from app.services.inventory_recommender import compute_product_recommendation
from app.services.model_trainer import load_trained_bundle


class ModelNotTrainedError(RuntimeError):
    """Raised when prediction is requested before any trained model exists."""


def _append_forecast_history(models_dir: Path, entry: dict[str, Any]) -> None:
    history_file = models_dir / "forecast_history.json"
    items: list[dict[str, Any]] = []
    if history_file.exists():
        try:
            with open(history_file, "r", encoding="utf-8") as f:
                items = json.load(f)
        except Exception:
            items = []
    items.insert(0, entry)
    items = items[:100]
    with open(history_file, "w", encoding="utf-8") as f:
        json.dump(items, f, ensure_ascii=False, indent=2)


def get_forecast_history(models_dir: Path, limit: int = 20) -> list[dict[str, Any]]:
    history_file = models_dir / "forecast_history.json"
    if not history_file.exists():
        return []
    try:
        with open(history_file, "r", encoding="utf-8") as f:
            items = json.load(f)
        return items[: max(1, limit)]
    except Exception:
        return []


def _forecast_one_product(
    prod_row: Any,
    prod_panel: pd.DataFrame,
    model: Any,
    stats: TrainingStats,
    residual_stds: dict[int, float],
    global_residual_std: float,
    horizon_days: int,
    forecast_start_date: pd.Timestamp,
    settings: Settings,
) -> dict[str, Any]:
    pid = int(prod_row.product_id)
    cat_id = int(prod_row.category_id) if pd.notna(prod_row.category_id) else 0
    regular_price = float(prod_row.regular_price)
    selling_price = float(prod_row.effective_price) if float(prod_row.effective_price) > 0 else regular_price
    discount_rate = (
        max(0.0, min(0.85, (regular_price - selling_price) / regular_price))
        if regular_price > 0
        else 0.0
    )
    is_curr_promo = 1 if discount_rate > 0.01 else 0

    history_days = int(len(prod_panel))
    fallback_prior = float(stats.category_means.get(cat_id, stats.global_mean))
    if pid in stats.product_means:
        product_prior = float(stats.product_means[pid])
    else:
        # Adjust conservative prior by price tier for brand-new unseen products
        if selling_price >= 45_000_000:
            product_prior = min(fallback_prior, 0.45)
        elif selling_price >= 15_000_000:
            product_prior = min(fallback_prior, 1.2)
        else:
            product_prior = fallback_prior

    # Historical tail (last 30 days) for Actual vs Predicted visualization
    tail_df = prod_panel.sort_values("sale_date").tail(30)
    historical_series = [
        {
            "date": pd.Timestamp(r.sale_date).strftime("%Y-%m-%d"),
            "actual_quantity": round(float(r.quantity_sold), 2),
        }
        for r in tail_df.itertuples(index=False)
    ]

    recent_14 = prod_panel.sort_values("sale_date").tail(14)["quantity_sold"].astype(float)
    recent_avg = float(recent_14.mean()) if len(recent_14) > 0 else 0.0
    recent_std = float(recent_14.std(ddof=1)) if len(recent_14) >= 2 else max(0.3, global_residual_std)

    used_cold_start = history_days < 7
    res_std = float(residual_stds.get(pid, global_residual_std))

    forecast_series: list[dict[str, Any]] = []

    if used_cold_start:
        # Cold-start safe fallback when product has < 7 days of historical observations
        observed_mean = float(prod_panel["quantity_sold"].mean()) if history_days > 0 else 0.0
        base_rate = 0.5 * observed_mean + 0.5 * max(0.0, product_prior) if history_days > 0 else max(0.0, product_prior * 0.6)
        for h in range(1, horizon_days + 1):
            f_date = forecast_start_date + pd.Timedelta(days=h - 1)
            dow = int(f_date.dayofweek)
            wk_mult = 1.20 if dow in (5, 6) else 0.94
            pred_val = max(0.0, round(base_rate * wk_mult, 2))
            margin = max(0.5, pred_val * 0.65)
            forecast_series.append(
                {
                    "date": f_date.strftime("%Y-%m-%d"),
                    "horizon_day": h,
                    "predicted_quantity": pred_val,
                    "lower_bound": round(max(0.0, pred_val - margin), 2),
                    "upper_bound": round(pred_val + margin, 2),
                    "confidence_note": "cold_start_fallback",
                }
            )
    else:
        cleaned = apply_outlier_clipping(prod_panel, stats)
        history_buffer = cleaned.sort_values("sale_date")["quantity_clean"].astype(float).tolist()

        for h in range(1, horizon_days + 1):
            f_date = forecast_start_date + pd.Timedelta(days=h - 1)
            row_dict = build_single_step_feature_row(
                history_quantities=history_buffer,
                target_date=f_date,
                selling_price=selling_price,
                discount_rate=discount_rate,
                is_promotion=is_curr_promo,
                product_train_mean=product_prior,
            )
            X_step = pd.DataFrame([row_dict], columns=FEATURE_COLUMNS)
            raw_pred = float(model.predict(X_step)[0])
            pred_val = max(0.0, round(raw_pred, 2))

            # Append predicted step into buffer for strictly causal recursive multi-step forecasting
            history_buffer.append(pred_val)

            # 80% empirical interval widening gradually with horizon step
            margin = 1.28 * res_std * math.sqrt(1.0 + 0.08 * (h - 1))
            forecast_series.append(
                {
                    "date": f_date.strftime("%Y-%m-%d"),
                    "horizon_day": h,
                    "predicted_quantity": pred_val,
                    "lower_bound": round(max(0.0, pred_val - margin), 2),
                    "upper_bound": round(pred_val + margin, 2),
                    "confidence_note": "xgboost_recursive",
                }
            )

    total_pred = round(float(sum(pt["predicted_quantity"] for pt in forecast_series)), 2)
    avg_daily_pred = round(total_pred / float(horizon_days), 2)

    if recent_avg > 0.05:
        trend_pct = round(((avg_daily_pred - recent_avg) / recent_avg) * 100.0, 1)
    else:
        trend_pct = 0.0

    diff = avg_daily_pred - recent_avg
    if trend_pct >= 10.0 and diff >= 0.08:
        trend = "upward"
    elif trend_pct <= -10.0 and diff <= -0.08:
        trend = "downward"
    else:
        trend = "stable"

    rec = compute_product_recommendation(
        product_id=pid,
        sku=str(prod_row.sku),
        product_name=str(prod_row.product_name),
        current_stock=int(prod_row.stock_quantity),
        min_stock=int(prod_row.min_stock),
        horizon_days=horizon_days,
        forecast_demand=total_pred,
        demand_std_daily=max(res_std, recent_std),
        incoming_stock=0,
        lead_time_days=settings.default_lead_time_days,
        safety_stock_days=settings.default_safety_stock_days,
        service_level_z=settings.service_level_z,
        overstock_days_threshold=settings.overstock_days_threshold,
    )

    return {
        "product_id": pid,
        "sku": str(prod_row.sku),
        "product_name": str(prod_row.product_name),
        "category_id": cat_id,
        "current_stock": int(prod_row.stock_quantity),
        "min_stock": int(prod_row.min_stock),
        "selling_price": selling_price,
        "horizon_days": horizon_days,
        "total_predicted_demand": total_pred,
        "avg_daily_demand": avg_daily_pred,
        "recent_avg_daily_sales": round(recent_avg, 2),
        "trend": trend,
        "trend_pct": trend_pct,
        "risk_level": rec["alert_level"],
        "history_days_available": history_days,
        "used_cold_start_fallback": used_cold_start,
        "historical_series": historical_series,
        "forecast_series": forecast_series,
        "_demand_std": max(res_std, recent_std),
    }


def _load_context_panel(
    engine: Engine,
    settings: Settings,
    data_source: str,
    trained_source: str,
) -> tuple[pd.DataFrame, pd.DataFrame, str]:
    try:
        ds = load_training_dataset(
            engine=engine,
            settings=settings,
            data_source="real_orders",
            lookback_days=90,
        )
        return ds.products_df, ds.daily_df, ds.resolved_source
    except InsufficientHistoricalDataError:
        products_df = load_active_products(engine)
        if products_df.empty:
            raise
        empty_panel = pd.DataFrame(columns=["product_id", "sale_date", "quantity_sold", "selling_price", "discount_rate", "is_promotion"])
        return products_df, empty_panel, "real_orders"


def predict_product_demand(
    engine: Engine,
    settings: Settings,
    product_id: int,
    horizon_days: int = 7,
    data_source: str = "auto",
) -> dict[str, Any]:
    trained = load_trained_bundle(settings.models_dir)
    if trained is None:
        raise ModelNotTrainedError("Mô hình AI chưa được huấn luyện. Vui lòng huấn luyện mô hình trước khi dự báo.")

    meta = trained["metadata"]
    products_df, daily_df, resolved_source = _load_context_panel(
        engine=engine,
        settings=settings,
        data_source=data_source,
        trained_source=meta.get("training_data_source", "demo_dataset"),
    )

    prod_matches = products_df[products_df["product_id"] == int(product_id)]
    if prod_matches.empty:
        raise ValueError(f"Không tìm thấy sản phẩm đang hoạt động với ID = {product_id}.")

    prod_row = prod_matches.iloc[0]
    prod_panel = daily_df[daily_df["product_id"] == int(product_id)] if not daily_df.empty else pd.DataFrame()

    last_hist = pd.Timestamp(daily_df["sale_date"].max()) if not daily_df.empty else pd.Timestamp(date.today()) - pd.Timedelta(days=1)
    forecast_start = max(last_hist + pd.Timedelta(days=1), pd.Timestamp(date.today()))

    item = _forecast_one_product(
        prod_row=prod_row,
        prod_panel=prod_panel,
        model=trained["model"],
        stats=trained["stats"],
        residual_stds=trained["residual_stds"],
        global_residual_std=trained["global_residual_std"],
        horizon_days=horizon_days,
        forecast_start_date=forecast_start,
        settings=settings,
    )
    item.pop("_demand_std", None)

    now_iso = datetime.now(timezone.utc).isoformat()
    _append_forecast_history(
        settings.models_dir,
        {
            "timestamp": now_iso,
            "model_version": meta["model_version"],
            "forecast_type": "single_product",
            "horizon_days": horizon_days,
            "total_products": 1,
            "total_predicted_demand": item["total_predicted_demand"],
            "data_source": resolved_source,
        },
    )

    return {
        "model_version": meta["model_version"],
        "training_data_source": resolved_source,
        "generated_at": now_iso,
        "forecast": item,
    }


def predict_batch_demand(
    engine: Engine,
    settings: Settings,
    product_ids: list[int] | None = None,
    horizon_days: int = 7,
    data_source: str = "auto",
    record_history: bool = True,
) -> dict[str, Any]:
    trained = load_trained_bundle(settings.models_dir)
    if trained is None:
        raise ModelNotTrainedError("Mô hình AI chưa được huấn luyện. Vui lòng huấn luyện mô hình trước khi dự báo.")

    meta = trained["metadata"]
    products_df, daily_df, resolved_source = _load_context_panel(
        engine=engine,
        settings=settings,
        data_source=data_source,
        trained_source=meta.get("training_data_source", "demo_dataset"),
    )

    if product_ids:
        wanted = set(int(x) for x in product_ids)
        target_products = products_df[products_df["product_id"].isin(wanted)].copy()
    else:
        target_products = products_df.copy()

    last_hist = pd.Timestamp(daily_df["sale_date"].max()) if not daily_df.empty else pd.Timestamp(date.today()) - pd.Timedelta(days=1)
    forecast_start = max(last_hist + pd.Timedelta(days=1), pd.Timestamp(date.today()))

    forecasts: list[dict[str, Any]] = []
    for prod_row in target_products.itertuples(index=False):
        pid = int(prod_row.product_id)
        prod_panel = daily_df[daily_df["product_id"] == pid] if not daily_df.empty else pd.DataFrame()
        item = _forecast_one_product(
            prod_row=prod_row,
            prod_panel=prod_panel,
            model=trained["model"],
            stats=trained["stats"],
            residual_stds=trained["residual_stds"],
            global_residual_std=trained["global_residual_std"],
            horizon_days=horizon_days,
            forecast_start_date=forecast_start,
            settings=settings,
        )
        item.pop("_demand_std", None)
        forecasts.append(item)

    total_demand = round(float(sum(f["total_predicted_demand"] for f in forecasts)), 2)
    now_iso = datetime.now(timezone.utc).isoformat()

    if record_history:
        _append_forecast_history(
            settings.models_dir,
            {
                "timestamp": now_iso,
                "model_version": meta["model_version"],
                "forecast_type": "batch_forecast",
                "horizon_days": horizon_days,
                "total_products": len(forecasts),
                "total_predicted_demand": total_demand,
                "data_source": resolved_source,
            },
        )

    return {
        "model_version": meta["model_version"],
        "training_data_source": resolved_source,
        "horizon_days": horizon_days,
        "generated_at": now_iso,
        "total_products": len(forecasts),
        "total_predicted_demand": total_demand,
        "forecasts": forecasts,
    }


def generate_inventory_recommendations(
    engine: Engine,
    settings: Settings,
    horizon_days: int = 7,
    lead_time_days: int | None = None,
    safety_stock_days: int | None = None,
    service_level_z: float | None = None,
    overstock_days_threshold: int | None = None,
) -> dict[str, Any]:
    trained = load_trained_bundle(settings.models_dir)
    if trained is None:
        raise ModelNotTrainedError("Mô hình AI chưa được huấn luyện. Vui lòng huấn luyện mô hình trước khi lấy đề xuất nhập kho.")

    meta = trained["metadata"]
    lt = int(lead_time_days) if lead_time_days is not None else settings.default_lead_time_days
    ss_days = int(safety_stock_days) if safety_stock_days is not None else settings.default_safety_stock_days
    z_val = float(service_level_z) if service_level_z is not None else settings.service_level_z
    over_days = int(overstock_days_threshold) if overstock_days_threshold is not None else settings.overstock_days_threshold

    products_df, daily_df, resolved_source = _load_context_panel(
        engine=engine,
        settings=settings,
        data_source="auto",
        trained_source=meta.get("training_data_source", "demo_dataset"),
    )

    last_hist = pd.Timestamp(daily_df["sale_date"].max()) if not daily_df.empty else pd.Timestamp(date.today()) - pd.Timedelta(days=1)
    forecast_start = max(last_hist + pd.Timedelta(days=1), pd.Timestamp(date.today()))

    items: list[dict[str, Any]] = []
    summary = {"CRITICAL": 0, "WARNING": 0, "NORMAL": 0, "OVERSTOCK": 0, "total_recommended_units": 0}

    for prod_row in products_df.itertuples(index=False):
        pid = int(prod_row.product_id)
        prod_panel = daily_df[daily_df["product_id"] == pid] if not daily_df.empty else pd.DataFrame()
        fc = _forecast_one_product(
            prod_row=prod_row,
            prod_panel=prod_panel,
            model=trained["model"],
            stats=trained["stats"],
            residual_stds=trained["residual_stds"],
            global_residual_std=trained["global_residual_std"],
            horizon_days=horizon_days,
            forecast_start_date=forecast_start,
            settings=settings,
        )

        rec = compute_product_recommendation(
            product_id=pid,
            sku=str(prod_row.sku),
            product_name=str(prod_row.product_name),
            current_stock=int(prod_row.stock_quantity),
            min_stock=int(prod_row.min_stock),
            horizon_days=horizon_days,
            forecast_demand=fc["total_predicted_demand"],
            demand_std_daily=fc["_demand_std"],
            incoming_stock=0,
            lead_time_days=lt,
            safety_stock_days=ss_days,
            service_level_z=z_val,
            overstock_days_threshold=over_days,
        )
        items.append(rec)
        summary[rec["alert_level"]] += 1
        summary["total_recommended_units"] += rec["recommended_import_quantity"]

    priority_order = {"CRITICAL": 0, "WARNING": 1, "OVERSTOCK": 2, "NORMAL": 3}
    items.sort(key=lambda x: (priority_order.get(x["alert_level"], 9), -x["recommended_import_quantity"]))

    return {
        "model_version": meta["model_version"],
        "training_data_source": resolved_source,
        "horizon_days": horizon_days,
        "policy_assumptions": {
            "lead_time_days": lt,
            "safety_stock_days": ss_days,
            "service_level_z": z_val,
            "overstock_days_threshold": over_days,
            "is_assumption": True,
            "note": (
                "Thời gian cung ứng (lead time) và số ngày dự phòng an toàn là cấu hình giả định mặc định có thể chỉnh sửa "
                "(do bảng suppliers hiện tại không lưu lead_time riêng cho từng nhà cung cấp). "
                "Đề xuất chỉ mang tính chất khuyến nghị hỗ trợ quyết định, không tự động tạo phiếu nhập hay sửa stock_quantity."
            ),
        },
        "summary": summary,
        "items": items,
    }
