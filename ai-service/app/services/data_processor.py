from __future__ import annotations

from dataclasses import dataclass
from datetime import date
import numpy as np
import pandas as pd
from sqlalchemy import text
from sqlalchemy.engine import Engine

from app.config import Settings


class InsufficientHistoricalDataError(ValueError):
    """Raised when historical sales data in `orders` is insufficient to train or evaluate safely."""


@dataclass
class DatasetBundle:
    daily_df: pd.DataFrame
    products_df: pd.DataFrame
    resolved_source: str
    source_note: str
    start_date: str
    end_date: str


def load_active_products(engine: Engine) -> pd.DataFrame:
    query = text(
        """
        SELECT
            id AS product_id,
            sku,
            name AS product_name,
            category_id,
            CAST(price AS FLOAT) AS regular_price,
            CAST(sale_price AS FLOAT) AS sale_price,
            CAST(COALESCE(sale_price, price) AS FLOAT) AS effective_price,
            stock_quantity,
            COALESCE(min_stock, 5) AS min_stock,
            COALESCE(sold_quantity, 0) AS sold_quantity,
            created_at
        FROM products
        WHERE deleted_at IS NULL
          AND is_active = 1
        ORDER BY id ASC
        """
    )
    with engine.connect() as conn:
        df = pd.read_sql_query(query, conn)

    if df.empty:
        return df

    df["product_id"] = df["product_id"].astype(int)
    df["stock_quantity"] = df["stock_quantity"].fillna(0).astype(int)
    df["min_stock"] = df["min_stock"].fillna(5).astype(int)
    df["regular_price"] = pd.to_numeric(df["regular_price"], errors="coerce").fillna(0.0)
    df["effective_price"] = pd.to_numeric(df["effective_price"], errors="coerce").fillna(df["regular_price"])
    return df


def _query_real_delivered_sales(engine: Engine) -> pd.DataFrame:
    """
    Extract actual completed sales strictly from `orders` + `order_items` where `order_status = 'delivered'`
    (100% synchronized with `OrderService::updateStatus` rule for `sold_quantity`).
    Excludes pending, confirmed, processing, shipping, cancelled, failed_delivery, and soft-deleted orders.
    """
    query = text(
        """
        SELECT
            oi.product_id,
            DATE(o.created_at) AS sale_date,
            SUM(oi.quantity) AS quantity_sold,
            AVG(CAST(oi.unit_price AS FLOAT)) AS selling_price,
            AVG(
                CASE
                    WHEN p.price > 0 THEN
                        (
                            CAST(p.price AS FLOAT)
                            - (
                                CAST(oi.unit_price AS FLOAT)
                                * (
                                    1.0 - CASE
                                        WHEN o.subtotal > 0 THEN CAST(o.discount_amount AS FLOAT) / CAST(o.subtotal AS FLOAT)
                                        ELSE 0.0
                                    END
                                )
                            )
                        ) / CAST(p.price AS FLOAT)
                    ELSE 0.0
                END
            ) AS effective_discount_ratio,
            MAX(CASE WHEN o.discount_amount > 0 THEN 1 ELSE 0 END) AS has_coupon_promo
        FROM order_items oi
        INNER JOIN orders o ON o.id = oi.order_id
        INNER JOIN products p ON p.id = oi.product_id
        WHERE o.order_status = 'delivered'
          AND o.deleted_at IS NULL
        GROUP BY oi.product_id, DATE(o.created_at)
        ORDER BY sale_date ASC
        """
    )
    with engine.connect() as conn:
        df = pd.read_sql_query(query, conn)

    if df.empty:
        return pd.DataFrame(
            columns=["product_id", "sale_date", "quantity_sold", "selling_price", "discount_rate", "is_promotion"]
        )

    df["product_id"] = df["product_id"].astype(int)
    df["sale_date"] = pd.to_datetime(df["sale_date"]).dt.normalize()
    df["quantity_sold"] = pd.to_numeric(df["quantity_sold"], errors="coerce").fillna(0.0).clip(lower=0.0)
    df["selling_price"] = pd.to_numeric(df["selling_price"], errors="coerce")
    df["discount_rate"] = pd.to_numeric(df["effective_discount_ratio"], errors="coerce").fillna(0.0).clip(0.0, 0.85)
    df["is_promotion"] = (
        (pd.to_numeric(df["has_coupon_promo"], errors="coerce").fillna(0) > 0) | (df["discount_rate"] > 0.09)
    ).astype(int)
    return df[["product_id", "sale_date", "quantity_sold", "selling_price", "discount_rate", "is_promotion"]]


def build_complete_daily_panel(
    products_df: pd.DataFrame,
    raw_sales_df: pd.DataFrame,
    lookback_days: int = 180,
    reference_today: pd.Timestamp | None = None,
) -> pd.DataFrame:
    """
    Construct a continuous daily time series `(product_id, date)` without future data leakage.
    - Excludes any record strictly in the future (`sale_date > reference_today`).
    - Fills transaction-free active days with `quantity_sold = 0.0` (never confusing 0 sales with missing data).
    - Respects newly created products so pre-launch days are not fabricated.
    """
    if products_df.empty:
        raise InsufficientHistoricalDataError("Không có sản phẩm đang hoạt động nào trong bảng products.")

    today_ts = (reference_today or pd.Timestamp(date.today())).normalize()
    sales = raw_sales_df.copy()

    if not sales.empty:
        sales["sale_date"] = pd.to_datetime(sales["sale_date"]).dt.normalize()
        sales = sales[sales["sale_date"] <= today_ts].copy()

    if sales.empty:
        raise InsufficientHistoricalDataError("Chưa có đơn hàng giao thành công (delivered) nào trong cơ sở dữ liệu.")

    sales = (
        sales.groupby(["product_id", "sale_date"], as_index=False)
        .agg(
            quantity_sold=("quantity_sold", "sum"),
            selling_price=("selling_price", "mean"),
            discount_rate=("discount_rate", "mean"),
            is_promotion=("is_promotion", "max"),
        )
    )

    global_end = sales["sale_date"].max()
    earliest_data_date = sales["sale_date"].min()
    lookback_start = global_end - pd.Timedelta(days=max(1, lookback_days - 1))
    global_start = max(earliest_data_date, lookback_start)

    sales = sales[(sales["sale_date"] >= global_start) & (sales["sale_date"] <= global_end)].copy()

    panels: list[pd.DataFrame] = []

    for prod in products_df.itertuples(index=False):
        pid = int(prod.product_id)
        prod_sales = sales[sales["product_id"] == pid].sort_values("sale_date")

        created_ts = pd.NaT
        if getattr(prod, "created_at", None) is not None:
            created_ts = pd.to_datetime(prod.created_at, errors="coerce")
            if pd.notna(created_ts):
                if getattr(created_ts, "tzinfo", None) is not None:
                    created_ts = created_ts.tz_localize(None)
                created_ts = created_ts.normalize()

        if not prod_sales.empty:
            first_sale = prod_sales["sale_date"].min()
            if pd.notna(created_ts):
                prod_start = max(global_start, min(first_sale, created_ts))
            else:
                prod_start = global_start
            # For established catalog products that already have sales during the window,
            # ensure continuous coverage from global_start if their first sale occurred early or created_at was migrated later
            if pd.notna(created_ts) and first_sale < created_ts:
                prod_start = global_start
        else:
            if pd.notna(created_ts) and created_ts <= global_end:
                prod_start = max(global_start, created_ts)
            else:
                prod_start = global_end

        date_idx = pd.date_range(start=prod_start, end=global_end, freq="D")
        grid = pd.DataFrame({"sale_date": date_idx})
        grid["product_id"] = pid

        merged = grid.merge(prod_sales, on=["product_id", "sale_date"], how="left")

        merged["quantity_sold"] = merged["quantity_sold"].fillna(0.0).clip(lower=0.0)

        default_price = float(prod.effective_price) if float(prod.effective_price) > 0 else float(prod.regular_price)
        reg_price = float(prod.regular_price) if float(prod.regular_price) > 0 else default_price
        base_disc = max(0.0, (reg_price - default_price) / reg_price) if reg_price > 0 else 0.0

        # Strictly causal forward-fill (never bfill!)
        merged["selling_price"] = merged["selling_price"].ffill().fillna(default_price).clip(lower=0.0)

        inferred_disc = np.where(
            reg_price > 0,
            np.clip((reg_price - merged["selling_price"]) / reg_price, 0.0, 0.85),
            base_disc,
        )
        merged["discount_rate"] = merged["discount_rate"].fillna(pd.Series(inferred_disc, index=merged.index)).clip(0.0, 0.85)
        merged["is_promotion"] = merged["is_promotion"].fillna((merged["discount_rate"] > base_disc + 0.01).astype(int)).astype(int)

        merged["stock_quantity"] = int(prod.stock_quantity)
        merged["regular_price"] = reg_price
        merged["category_id"] = int(prod.category_id) if pd.notna(prod.category_id) else 0

        merged["day_of_week"] = merged["sale_date"].dt.dayofweek.astype(int)
        merged["day_of_month"] = merged["sale_date"].dt.day.astype(int)
        merged["month"] = merged["sale_date"].dt.month.astype(int)
        merged["is_weekend"] = merged["day_of_week"].isin([5, 6]).astype(int)
        merged["is_payday_window"] = merged["day_of_month"].isin([1, 2, 3, 10, 11, 12, 25, 26, 27]).astype(int)

        panels.append(merged)

    full_df = pd.concat(panels, ignore_index=True)
    full_df = full_df.sort_values(["sale_date", "product_id"]).reset_index(drop=True)
    return full_df


def load_training_dataset(
    engine: Engine,
    settings: Settings,
    data_source: str = "real_orders",
    lookback_days: int = 180,
) -> DatasetBundle:
    """
    Load historical sales exclusively from real completed orders (`orders` + `order_items` where `order_status = 'delivered'`).
    Does NOT use any separate demo dataset table.
    """
    products_df = load_active_products(engine)
    if products_df.empty:
        raise InsufficientHistoricalDataError("Hệ thống chưa có sản phẩm đang kinh doanh để dự báo.")

    real_df = _query_real_delivered_sales(engine)
    today_ts = pd.Timestamp(date.today()).normalize()
    if not real_df.empty:
        real_df = real_df[real_df["sale_date"] <= today_ts].copy()

    real_events = int((real_df["quantity_sold"] > 0).sum()) if not real_df.empty else 0
    real_span_days = (
        int((real_df["sale_date"].max() - real_df["sale_date"].min()).days) + 1
        if not real_df.empty
        else 0
    )

    if real_df.empty or real_span_days < 21 or real_events < 15:
        raise InsufficientHistoricalDataError(
            f"Dữ liệu đơn hàng thực tế (delivered) hiện chưa đủ để huấn luyện mô hình chuỗi thời gian "
            f"(hiện có {real_events} điểm bán khác 0 trên phạm vi {real_span_days} ngày; cần tối thiểu 21 ngày và 15 điểm bán)."
        )

    daily_df = build_complete_daily_panel(
        products_df=products_df,
        raw_sales_df=real_df,
        lookback_days=lookback_days,
        reference_today=today_ts,
    )

    unique_dates = daily_df["sale_date"].nunique()
    if unique_dates < 21:
        raise InsufficientHistoricalDataError(
            f"Chuỗi thời gian đơn hàng thực tế chỉ có {unique_dates} ngày (< 21 ngày tối thiểu để chia Train/Val/Test)."
        )

    source_note = (
        f"Huấn luyện trực tiếp 100% từ dữ liệu đơn hàng thực tế trong MySQL "
        f"(bảng orders & order_items với order_status = 'delivered': {real_events} ngày-sản phẩm có giao dịch)."
    )

    return DatasetBundle(
        daily_df=daily_df,
        products_df=products_df,
        resolved_source="real_orders",
        source_note=source_note,
        start_date=daily_df["sale_date"].min().strftime("%Y-%m-%d"),
        end_date=daily_df["sale_date"].max().strftime("%Y-%m-%d"),
    )
