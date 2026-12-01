from __future__ import annotations

import math
import numpy as np
import pandas as pd


MAPE_EXPLANATION = (
    "Chỉ số MAPE an toàn (Safe Non-Zero MAPE) chỉ tính phần trăm sai số tuyệt đối trên các bản ghi có "
    "nhu cầu thực tế > 0 (actual > 0), tuyệt đối không chia cho 0 đối với các ngày sản phẩm không phát sinh đơn hàng. "
    "Giới hạn của MAPE: với các mặt hàng giá trị cao bán chậm (nhiều ngày bán 0 hoặc 1 chiếc), sai lệch nhỏ 0.5 chiếc "
    "vẫn tạo tỷ lệ % cao; vì vậy hệ thống tính kèm MAE, RMSE và WAPE (Tổng |sai số| / Tổng sản lượng thực tế) để đánh giá toàn diện."
)


def compute_regression_metrics(y_true: np.ndarray, y_pred: np.ndarray) -> dict:
    y_t = np.asarray(y_true, dtype=float)
    y_p = np.maximum(0.0, np.asarray(y_pred, dtype=float))

    n = int(len(y_t))
    if n == 0:
        return {
            "mae": 0.0,
            "rmse": 0.0,
            "mape_nonzero": None,
            "wape": None,
            "sample_count": 0,
            "nonzero_actual_count": 0,
            "zero_actual_count": 0,
        }

    abs_err = np.abs(y_t - y_p)
    mae = float(np.mean(abs_err))
    rmse = float(math.sqrt(float(np.mean((y_t - y_p) ** 2))))

    nonzero_mask = y_t > 0.0
    nonzero_count = int(np.sum(nonzero_mask))
    zero_count = int(n - nonzero_count)

    if nonzero_count > 0:
        mape_nonzero = round(float(np.mean(abs_err[nonzero_mask] / y_t[nonzero_mask]) * 100.0), 2)
    else:
        mape_nonzero = None

    total_actual = float(np.sum(y_t))
    wape = round(float(np.sum(abs_err) / total_actual * 100.0), 2) if total_actual > 0.0 else None

    return {
        "mae": round(mae, 4),
        "rmse": round(rmse, 4),
        "mape_nonzero": mape_nonzero,
        "wape": wape,
        "sample_count": n,
        "nonzero_actual_count": nonzero_count,
        "zero_actual_count": zero_count,
    }


def build_evaluation_report(
    test_df: pd.DataFrame,
    products_df: pd.DataFrame,
    y_pred: np.ndarray,
    max_comparison_rows: int = 120,
) -> dict:
    """
    Compare XGBoost predictions on held-out chronological Test Set against two transparent baselines:
    1) Moving Average 7 Days (`rolling_mean_7`)
    2) Seasonal Naive 7 Days (`lag_7`)
    """
    eval_df = test_df.copy().reset_index(drop=True)
    eval_df["predicted"] = np.maximum(0.0, np.asarray(y_pred, dtype=float))
    eval_df["baseline_ma7"] = np.maximum(0.0, eval_df["rolling_mean_7"].astype(float).to_numpy())
    eval_df["baseline_lag7"] = np.maximum(0.0, eval_df["lag_7"].astype(float).to_numpy())

    prod_meta = products_df[["product_id", "sku", "product_name"]].drop_duplicates("product_id")
    eval_df = eval_df.merge(prod_meta, on="product_id", how="left")
    eval_df["sku"] = eval_df["sku"].fillna("UNKNOWN")
    eval_df["product_name"] = eval_df["product_name"].fillna("Sản phẩm")

    y_actual = eval_df["quantity_sold"].astype(float).to_numpy()
    xgb_metrics = compute_regression_metrics(y_actual, eval_df["predicted"].to_numpy())
    ma7_metrics = compute_regression_metrics(y_actual, eval_df["baseline_ma7"].to_numpy())
    lag7_metrics = compute_regression_metrics(y_actual, eval_df["baseline_lag7"].to_numpy())

    beats_ma7 = bool(xgb_metrics["mae"] < ma7_metrics["mae"])
    if ma7_metrics["mae"] > 0:
        improvement_pct = round(
            ((ma7_metrics["mae"] - xgb_metrics["mae"]) / ma7_metrics["mae"]) * 100.0, 2
        )
    else:
        improvement_pct = 0.0

    # Per-product evaluation summary
    per_product: list[dict] = []
    for pid, grp in eval_df.groupby("product_id"):
        p_actual = grp["quantity_sold"].astype(float).to_numpy()
        p_pred = grp["predicted"].to_numpy()
        p_ma7 = grp["baseline_ma7"].to_numpy()
        p_m = compute_regression_metrics(p_actual, p_pred)
        p_b = compute_regression_metrics(p_actual, p_ma7)
        per_product.append(
            {
                "product_id": int(pid),
                "product_sku": str(grp["sku"].iloc[0]),
                "product_name": str(grp["product_name"].iloc[0]),
                "test_samples": int(len(grp)),
                "actual_sum": round(float(np.sum(p_actual)), 2),
                "predicted_sum": round(float(np.sum(p_pred)), 2),
                "mae": p_m["mae"],
                "rmse": p_m["rmse"],
                "mape_nonzero": p_m["mape_nonzero"],
                "baseline_ma7_mae": p_b["mae"],
            }
        )
    per_product.sort(key=lambda x: x["actual_sum"], reverse=True)

    # Detailed comparison rows (most recent test dates first)
    sorted_rows = eval_df.sort_values(["sale_date", "product_id"], ascending=[False, True]).head(max_comparison_rows)
    comparison_table: list[dict] = []
    for row in sorted_rows.itertuples(index=False):
        actual_val = round(float(row.quantity_sold), 2)
        pred_val = round(float(row.predicted), 2)
        b_ma7 = round(float(row.baseline_ma7), 2)
        err = round(pred_val - actual_val, 2)
        comparison_table.append(
            {
                "date": pd.Timestamp(row.sale_date).strftime("%Y-%m-%d"),
                "product_id": int(row.product_id),
                "product_sku": str(row.sku),
                "product_name": str(row.product_name),
                "actual": actual_val,
                "predicted": pred_val,
                "baseline_ma7": b_ma7,
                "error": err,
                "abs_error": round(abs(err), 2),
            }
        )

    return {
        "xgboost_metrics": xgb_metrics,
        "baseline_ma7_metrics": ma7_metrics,
        "baseline_lag7_metrics": lag7_metrics,
        "beats_baseline_ma7": beats_ma7,
        "improvement_vs_ma7_pct": improvement_pct,
        "mape_explanation": MAPE_EXPLANATION,
        "per_product_metrics": per_product,
        "comparison_table": comparison_table,
    }
