from __future__ import annotations

from dataclasses import dataclass
import math
import numpy as np
import pandas as pd


FEATURE_COLUMNS: list[str] = [
    "lag_1",
    "lag_7",
    "lag_14",
    "lag_30",
    "rolling_mean_7",
    "rolling_mean_14",
    "rolling_mean_30",
    "rolling_std_7",
    "momentum_7_30",
    "zero_rate_14",
    "day_of_week",
    "dow_sin",
    "dow_cos",
    "day_of_month",
    "month",
    "is_weekend",
    "is_payday_window",
    "selling_price",
    "log_selling_price",
    "discount_rate",
    "is_promotion",
    "product_train_mean",
]


@dataclass
class TrainingStats:
    outlier_caps: dict[int, float]
    product_means: dict[int, float]
    category_means: dict[int, float]
    global_mean: float

    def to_dict(self) -> dict:
        return {
            "outlier_caps": {str(k): float(v) for k, v in self.outlier_caps.items()},
            "product_means": {str(k): float(v) for k, v in self.product_means.items()},
            "category_means": {str(k): float(v) for k, v in self.category_means.items()},
            "global_mean": float(self.global_mean),
        }

    @classmethod
    def from_dict(cls, data: dict) -> "TrainingStats":
        return cls(
            outlier_caps={int(k): float(v) for k, v in data.get("outlier_caps", {}).items()},
            product_means={int(k): float(v) for k, v in data.get("product_means", {}).items()},
            category_means={int(k): float(v) for k, v in data.get("category_means", {}).items()},
            global_mean=float(data.get("global_mean", 0.5)),
        )


def fit_training_stats(daily_df: pd.DataFrame, train_end_date: pd.Timestamp) -> TrainingStats:
    """
    Fit outlier thresholds and target scale priors strictly on the training period
    (`sale_date <= train_end_date`) to guarantee zero validation/test leakage.
    """
    train_slice = daily_df[daily_df["sale_date"] <= train_end_date].copy()
    if train_slice.empty:
        train_slice = daily_df.copy()

    outlier_caps: dict[int, float] = {}
    product_means: dict[int, float] = {}

    for pid, grp in train_slice.groupby("product_id"):
        vals = grp["quantity_sold"].astype(float)
        q99 = float(np.quantile(vals, 0.99)) if len(vals) >= 10 else float(vals.max())
        mean_val = float(vals.mean())
        cap = max(q99 * 1.25, mean_val * 3.5, 3.0)
        outlier_caps[int(pid)] = cap
        clipped = np.minimum(vals, cap)
        product_means[int(pid)] = float(clipped.mean())

    category_means: dict[int, float] = {}
    if "category_id" in train_slice.columns:
        for cid, grp in train_slice.groupby("category_id"):
            category_means[int(cid)] = float(grp["quantity_sold"].astype(float).mean())

    global_mean = float(train_slice["quantity_sold"].astype(float).mean()) if not train_slice.empty else 0.5
    return TrainingStats(
        outlier_caps=outlier_caps,
        product_means=product_means,
        category_means=category_means,
        global_mean=global_mean,
    )


def apply_outlier_clipping(daily_df: pd.DataFrame, stats: TrainingStats, clip_up_to_date: pd.Timestamp | None = None) -> pd.DataFrame:
    """
    Clip anomalous spikes in historical series using training-fitted caps.
    Note: Test actuals for evaluation are NEVER modified when computing test metrics;
    clipping is applied to training targets and historical lag inputs.
    """
    df = daily_df.copy()
    caps = df["product_id"].map(stats.outlier_caps).fillna(max(stats.global_mean * 5.0, 10.0))
    if clip_up_to_date is not None:
        mask = df["sale_date"] <= clip_up_to_date
        df.loc[mask, "quantity_clean"] = np.minimum(df.loc[mask, "quantity_sold"], caps[mask])
        df.loc[~mask, "quantity_clean"] = df.loc[~mask, "quantity_sold"]
    else:
        df["quantity_clean"] = np.minimum(df["quantity_sold"], caps)
    return df


def create_supervised_features(daily_df: pd.DataFrame, stats: TrainingStats) -> pd.DataFrame:
    """
    Create lag, rolling, calendar, and price features strictly from past values (`shift(1)`).
    Target column remains `target_quantity` (`quantity_sold` on day t, clipped only on training split by caller).
    """
    df = apply_outlier_clipping(daily_df, stats)
    df = df.sort_values(["product_id", "sale_date"]).reset_index(drop=True)

    feature_frames: list[pd.DataFrame] = []

    for pid, grp in df.groupby("product_id", sort=False):
        g = grp.sort_values("sale_date").copy()
        # Use cleaned historical series for lag construction so extreme outliers don't corrupt rolling means
        past = g["quantity_clean"].shift(1)

        g["lag_1"] = past
        g["lag_7"] = g["quantity_clean"].shift(7)
        g["lag_14"] = g["quantity_clean"].shift(14)
        g["lag_30"] = g["quantity_clean"].shift(30)

        g["rolling_mean_7"] = past.rolling(window=7, min_periods=1).mean()
        g["rolling_mean_14"] = past.rolling(window=14, min_periods=1).mean()
        g["rolling_mean_30"] = past.rolling(window=30, min_periods=1).mean()
        g["rolling_std_7"] = past.rolling(window=7, min_periods=2).std().fillna(0.0)

        # Fill deeper lags causally for days 2..29 using known past rolling mean (never current/future!)
        g["lag_7"] = g["lag_7"].fillna(g["rolling_mean_7"])
        g["lag_14"] = g["lag_14"].fillna(g["rolling_mean_14"])
        g["lag_30"] = g["lag_30"].fillna(g["rolling_mean_30"])

        g["momentum_7_30"] = g["rolling_mean_7"] / (g["rolling_mean_30"] + 0.1)
        g["zero_rate_14"] = (past <= 0.0).astype(float).rolling(window=14, min_periods=1).mean()

        dow = g["day_of_week"].astype(float)
        g["dow_sin"] = np.sin(2.0 * math.pi * dow / 7.0)
        g["dow_cos"] = np.cos(2.0 * math.pi * dow / 7.0)

        g["selling_price"] = g["selling_price"].astype(float).clip(lower=0.0)
        g["log_selling_price"] = np.log1p(g["selling_price"])
        g["discount_rate"] = g["discount_rate"].astype(float).clip(0.0, 0.85)
        g["is_promotion"] = g["is_promotion"].astype(int)

        cat_id = int(g["category_id"].iloc[0]) if "category_id" in g.columns else 0
        fallback_mean = stats.category_means.get(cat_id, stats.global_mean)
        g["product_train_mean"] = float(stats.product_means.get(int(pid), fallback_mean))

        feature_frames.append(g)

    result = pd.concat(feature_frames, ignore_index=True)
    # Drop the very first observation of each product where lag_1 is unknown
    result = result.dropna(subset=["lag_1"]).reset_index(drop=True)
    return result


def build_single_step_feature_row(
    history_quantities: list[float],
    target_date: pd.Timestamp,
    selling_price: float,
    discount_rate: float,
    is_promotion: int,
    product_train_mean: float,
) -> dict[str, float]:
    """
    Build exact feature vector for recursive step `target_date` using only known/predicted
    values strictly prior to `target_date` (`history_quantities`).
    """
    if not history_quantities:
        history_quantities = [max(0.0, product_train_mean)]

    arr = np.asarray(history_quantities, dtype=float)
    n = len(arr)

    lag_1 = float(arr[-1])
    mean_7 = float(np.mean(arr[-min(7, n):]))
    mean_14 = float(np.mean(arr[-min(14, n):]))
    mean_30 = float(np.mean(arr[-min(30, n):]))
    std_7 = float(np.std(arr[-min(7, n):], ddof=1)) if n >= 2 else 0.0

    lag_7 = float(arr[-7]) if n >= 7 else mean_7
    lag_14 = float(arr[-14]) if n >= 14 else mean_14
    lag_30 = float(arr[-30]) if n >= 30 else mean_30

    momentum_7_30 = mean_7 / (mean_30 + 0.1)
    recent_14 = arr[-min(14, n):]
    zero_rate_14 = float(np.mean(recent_14 <= 0.05))

    dow = int(target_date.dayofweek)
    dom = int(target_date.day)
    month = int(target_date.month)
    is_weekend = 1 if dow in (5, 6) else 0
    is_payday_window = 1 if dom in (1, 2, 3, 10, 11, 12, 25, 26, 27) else 0

    clean_price = max(0.0, float(selling_price))
    clean_disc = min(0.85, max(0.0, float(discount_rate)))

    return {
        "lag_1": lag_1,
        "lag_7": lag_7,
        "lag_14": lag_14,
        "lag_30": lag_30,
        "rolling_mean_7": mean_7,
        "rolling_mean_14": mean_14,
        "rolling_mean_30": mean_30,
        "rolling_std_7": std_7,
        "momentum_7_30": momentum_7_30,
        "zero_rate_14": zero_rate_14,
        "day_of_week": float(dow),
        "dow_sin": math.sin(2.0 * math.pi * dow / 7.0),
        "dow_cos": math.cos(2.0 * math.pi * dow / 7.0),
        "day_of_month": float(dom),
        "month": float(month),
        "is_weekend": float(is_weekend),
        "is_payday_window": float(is_payday_window),
        "selling_price": clean_price,
        "log_selling_price": math.log1p(clean_price),
        "discount_rate": clean_disc,
        "is_promotion": float(int(is_promotion)),
        "product_train_mean": float(product_train_mean),
    }
