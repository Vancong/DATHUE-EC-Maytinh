from __future__ import annotations

from datetime import datetime, timezone
import json
from pathlib import Path
import time
from typing import Any

import joblib
import numpy as np
import pandas as pd
from sklearn.model_selection import TimeSeriesSplit
from sqlalchemy.engine import Engine
from xgboost import XGBRegressor

from app.config import Settings
from app.services.data_processor import (
    InsufficientHistoricalDataError,
    load_training_dataset,
)
from app.services.evaluation_service import (
    MAPE_EXPLANATION,
    build_evaluation_report,
    compute_regression_metrics,
)
from app.services.feature_engineering import (
    FEATURE_COLUMNS,
    TrainingStats,
    create_supervised_features,
    fit_training_stats,
)


_RUNTIME_STATUS: dict[str, Any] = {
    "is_training": False,
    "last_error": None,
    "last_status": None,
}


def get_model_paths(models_dir: Path) -> dict[str, Path]:
    models_dir.mkdir(parents=True, exist_ok=True)
    return {
        "latest_model": models_dir / "latest_model.joblib",
        "latest_metadata": models_dir / "latest_metadata.json",
        "latest_evaluation": models_dir / "latest_evaluation.json",
    }


def load_trained_bundle(models_dir: Path) -> dict[str, Any] | None:
    paths = get_model_paths(models_dir)
    if not paths["latest_model"].exists() or not paths["latest_metadata"].exists():
        return None

    artifact = joblib.load(paths["latest_model"])
    with open(paths["latest_metadata"], "r", encoding="utf-8") as f:
        metadata = json.load(f)

    return {
        "model": artifact["model"],
        "stats": TrainingStats.from_dict(artifact["training_stats"]),
        "residual_stds": {int(k): float(v) for k, v in artifact.get("residual_stds", {}).items()},
        "global_residual_std": float(artifact.get("global_residual_std", 0.8)),
        "feature_columns": artifact.get("feature_columns", FEATURE_COLUMNS),
        "metadata": metadata,
    }


def get_training_status(models_dir: Path) -> dict[str, Any]:
    if _RUNTIME_STATUS["is_training"]:
        return {
            "status": "training",
            "message": "Mô hình XGBoost đang trong quá trình huấn luyện...",
        }

    paths = get_model_paths(models_dir)
    if paths["latest_metadata"].exists() and paths["latest_model"].exists():
        with open(paths["latest_metadata"], "r", encoding="utf-8") as f:
            meta = json.load(f)
        return {
            "status": "ready",
            **meta,
        }

    if _RUNTIME_STATUS["last_status"] == "insufficient_data":
        return {
            "status": "insufficient_data",
            "message": _RUNTIME_STATUS["last_error"] or "Không đủ dữ liệu lịch sử để huấn luyện mô hình.",
        }

    if _RUNTIME_STATUS["last_error"]:
        return {
            "status": "error",
            "message": _RUNTIME_STATUS["last_error"],
        }

    return {
        "status": "untrained",
        "message": "Chưa có mô hình nào được huấn luyện. Hãy kích hoạt huấn luyện mô hình.",
    }


def load_latest_evaluation(models_dir: Path) -> dict[str, Any]:
    paths = get_model_paths(models_dir)
    if not paths["latest_evaluation"].exists():
        status_info = get_training_status(models_dir)
        return {
            "status": status_info["status"],
            "mape_explanation": MAPE_EXPLANATION,
            "split_info": {},
            "feature_importances": {},
            "per_product_metrics": [],
            "comparison_table": [],
        }

    with open(paths["latest_evaluation"], "r", encoding="utf-8") as f:
        data = json.load(f)
    return data


def train_xgboost_model(
    engine: Engine,
    settings: Settings,
    data_source: str = "auto",
    lookback_days: int = 180,
) -> dict[str, Any]:
    """
    Train, validate, evaluate, and persist an XGBoost Regressor for daily product demand forecasting.
    - Strictly chronological Train / Validation / Test split (70% / 15% / 15% of unique dates).
    - Compares squared-error vs Poisson count objective on Validation set only.
    - Evaluates final model once on Held-out Test Set against MA-7 and Lag-7 baselines.
    """
    _RUNTIME_STATUS["is_training"] = True
    _RUNTIME_STATUS["last_error"] = None
    _RUNTIME_STATUS["last_status"] = None
    t0 = time.perf_counter()

    try:
        bundle = load_training_dataset(
            engine=engine,
            settings=settings,
            data_source=data_source,
            lookback_days=lookback_days,
        )

        daily_df = bundle.daily_df
        unique_dates = np.sort(daily_df["sale_date"].unique())
        n_dates = len(unique_dates)
        if n_dates < 21:
            raise InsufficientHistoricalDataError(
                f"Không đủ chuỗi ngày liên tục để chia Train/Val/Test ({n_dates} < 21 ngày)."
            )

        n_train = max(12, int(round(n_dates * 0.70)))
        n_val = max(4, int(round(n_dates * 0.15)))
        if n_train + n_val >= n_dates - 3:
            n_val = max(3, (n_dates - n_train) // 2)
        train_end_date = pd.Timestamp(unique_dates[n_train - 1])
        val_end_date = pd.Timestamp(unique_dates[n_train + n_val - 1])

        # Fit preprocessing/encoding stats ONLY on training dates (zero leakage!)
        stats = fit_training_stats(daily_df, train_end_date=train_end_date)
        sup_df = create_supervised_features(daily_df, stats=stats)

        train_df = sup_df[sup_df["sale_date"] <= train_end_date].copy()
        val_df = sup_df[(sup_df["sale_date"] > train_end_date) & (sup_df["sale_date"] <= val_end_date)].copy()
        test_df = sup_df[sup_df["sale_date"] > val_end_date].copy()

        if train_df.empty or val_df.empty or test_df.empty:
            raise InsufficientHistoricalDataError(
                "Một trong các tập Train / Validation / Test bị rỗng sau khi tạo đặc trưng trễ."
            )

        X_train = train_df[FEATURE_COLUMNS]
        # Train on outlier-capped target so extreme anomalies don't skew gradients
        y_train = train_df["quantity_clean"].astype(float).to_numpy()

        X_val = val_df[FEATURE_COLUMNS]
        y_val = val_df["quantity_sold"].astype(float).to_numpy()

        X_test = test_df[FEATURE_COLUMNS]

        # TimeSeriesSplit cross-validation check on Train+Val
        train_val_df = pd.concat([train_df, val_df], ignore_index=True).sort_values(["sale_date", "product_id"])
        cv_maes: list[float] = []
        n_splits = 3 if len(train_val_df) >= 60 else 2
        tss = TimeSeriesSplit(n_splits=n_splits)
        X_tv = train_val_df[FEATURE_COLUMNS]
        y_tv = train_val_df["quantity_clean"].astype(float).to_numpy()
        for tr_idx, vl_idx in tss.split(X_tv):
            cv_model = XGBRegressor(
                objective="reg:squarederror",
                n_estimators=150,
                learning_rate=0.05,
                max_depth=4,
                subsample=0.85,
                colsample_bytree=0.85,
                tree_method="hist",
                random_state=42,
                n_jobs=2,
            )
            cv_model.fit(X_tv.iloc[tr_idx], y_tv[tr_idx], verbose=False)
            cv_preds = np.maximum(0.0, cv_model.predict(X_tv.iloc[vl_idx]))
            cv_maes.append(float(np.mean(np.abs(y_tv[vl_idx] - cv_preds))))

        # Candidate selection strictly on Validation Set
        candidates = [
            {
                "name": "xgboost_poisson",
                "params": {
                    "objective": "count:poisson",
                    "n_estimators": 450,
                    "learning_rate": 0.04,
                    "max_depth": 5,
                    "min_child_weight": 3,
                    "subsample": 0.85,
                    "colsample_bytree": 0.85,
                    "reg_alpha": 0.15,
                    "reg_lambda": 1.2,
                    "tree_method": "hist",
                    "early_stopping_rounds": 25,
                    "eval_metric": "mae",
                    "random_state": 42,
                    "n_jobs": 2,
                },
            },
            {
                "name": "xgboost_squarederror",
                "params": {
                    "objective": "reg:squarederror",
                    "n_estimators": 450,
                    "learning_rate": 0.04,
                    "max_depth": 5,
                    "min_child_weight": 3,
                    "subsample": 0.85,
                    "colsample_bytree": 0.85,
                    "reg_alpha": 0.2,
                    "reg_lambda": 1.5,
                    "tree_method": "hist",
                    "early_stopping_rounds": 25,
                    "eval_metric": "mae",
                    "random_state": 42,
                    "n_jobs": 2,
                },
            },
        ]

        best_model: XGBRegressor | None = None
        best_algo_name = "xgboost_regressor"
        best_val_mae = float("inf")
        best_val_preds = np.zeros_like(y_val)

        # Notice: count:poisson requires strictly >= 0 targets; if all y_train == 0, fallback to squarederror
        has_positive_train = bool(np.any(y_train > 0))

        for cand in candidates:
            if cand["params"]["objective"] == "count:poisson" and not has_positive_train:
                continue
            model = XGBRegressor(**cand["params"])
            model.fit(
                X_train,
                y_train,
                eval_set=[(X_val, y_val)],
                verbose=False,
            )
            val_preds = np.maximum(0.0, model.predict(X_val))
            val_m = compute_regression_metrics(y_val, val_preds)
            if val_m["mae"] < best_val_mae:
                best_val_mae = val_m["mae"]
                best_model = model
                best_algo_name = cand["name"]
                best_val_preds = val_preds

        assert best_model is not None

        # Calibrate per-product empirical residual std on Validation Set for prediction intervals
        val_df_res = val_df[["product_id"]].copy()
        val_df_res["residual"] = y_val - best_val_preds
        residual_stds: dict[int, float] = {}
        for pid, rgrp in val_df_res.groupby("product_id"):
            std_val = float(np.std(rgrp["residual"].to_numpy(), ddof=1)) if len(rgrp) >= 2 else 0.5
            residual_stds[int(pid)] = max(0.25, std_val)
        global_residual_std = max(0.35, float(np.std(val_df_res["residual"].to_numpy())))

        # Final unbiased evaluation on Held-out Test Set
        test_preds = np.maximum(0.0, best_model.predict(X_test))
        eval_report = build_evaluation_report(
            test_df=test_df,
            products_df=bundle.products_df,
            y_pred=test_preds,
        )

        val_metrics = compute_regression_metrics(y_val, best_val_preds)

        # Feature importances
        importances_raw = best_model.feature_importances_
        feat_imp = {
            col: round(float(val), 4)
            for col, val in sorted(
                zip(FEATURE_COLUMNS, importances_raw),
                key=lambda item: float(item[1]),
                reverse=True,
            )
        }

        now_utc = datetime.now(timezone.utc)
        version = now_utc.strftime("xgb-v%Y%m%d-%H%M%S")
        duration_ms = int(round((time.perf_counter() - t0) * 1000))

        split_info = {
            "train_start": pd.Timestamp(train_df["sale_date"].min()).strftime("%Y-%m-%d"),
            "train_end": pd.Timestamp(train_df["sale_date"].max()).strftime("%Y-%m-%d"),
            "train_rows": int(len(train_df)),
            "val_start": pd.Timestamp(val_df["sale_date"].min()).strftime("%Y-%m-%d"),
            "val_end": pd.Timestamp(val_df["sale_date"].max()).strftime("%Y-%m-%d"),
            "val_rows": int(len(val_df)),
            "test_start": pd.Timestamp(test_df["sale_date"].min()).strftime("%Y-%m-%d"),
            "test_end": pd.Timestamp(test_df["sale_date"].max()).strftime("%Y-%m-%d"),
            "test_rows": int(len(test_df)),
            "cv_splits": n_splits,
            "cv_mean_mae": round(float(np.mean(cv_maes)), 4) if cv_maes else None,
            "validation_mae": val_metrics["mae"],
        }

        metadata = {
            "model_version": version,
            "algorithm": best_algo_name,
            "trained_at": now_utc.isoformat(),
            "training_duration_ms": duration_ms,
            "training_data_source": bundle.resolved_source,
            "data_source_note": bundle.source_note,
            "data_start_date": bundle.start_date,
            "data_end_date": bundle.end_date,
            "train_rows": int(len(train_df)),
            "val_rows": int(len(val_df)),
            "test_rows": int(len(test_df)),
            "total_products": int(bundle.products_df["product_id"].nunique()),
            "feature_columns": FEATURE_COLUMNS,
            "test_metrics": eval_report["xgboost_metrics"],
            "baseline_ma7_metrics": eval_report["baseline_ma7_metrics"],
            "baseline_lag7_metrics": eval_report["baseline_lag7_metrics"],
            "beats_baseline_ma7": eval_report["beats_baseline_ma7"],
            "message": (
                f"Huấn luyện thành công mô hình {best_algo_name} ({version}). "
                f"Test MAE = {eval_report['xgboost_metrics']['mae']} "
                f"(Baseline MA-7 MAE = {eval_report['baseline_ma7_metrics']['mae']})."
            ),
        }

        full_evaluation_payload = {
            "status": "ready",
            "model_version": version,
            "algorithm": best_algo_name,
            "trained_at": now_utc.isoformat(),
            "training_duration_ms": duration_ms,
            "training_data_source": bundle.resolved_source,
            "data_source_note": bundle.source_note,
            "split_info": split_info,
            "feature_importances": feat_imp,
            **eval_report,
        }

        paths = get_model_paths(settings.models_dir)
        artifact_payload = {
            "model": best_model,
            "model_version": version,
            "algorithm": best_algo_name,
            "training_stats": stats.to_dict(),
            "residual_stds": {str(k): v for k, v in residual_stds.items()},
            "global_residual_std": global_residual_std,
            "feature_columns": FEATURE_COLUMNS,
        }

        joblib.dump(artifact_payload, settings.models_dir / f"model_{version}.joblib")
        joblib.dump(artifact_payload, paths["latest_model"])

        with open(settings.models_dir / f"metadata_{version}.json", "w", encoding="utf-8") as f:
            json.dump(metadata, f, ensure_ascii=False, indent=2)
        with open(paths["latest_metadata"], "w", encoding="utf-8") as f:
            json.dump(metadata, f, ensure_ascii=False, indent=2)
        with open(paths["latest_evaluation"], "w", encoding="utf-8") as f:
            json.dump(full_evaluation_payload, f, ensure_ascii=False, indent=2)

        _RUNTIME_STATUS["last_status"] = "ready"
        return {
            "status": "ready",
            **metadata,
        }

    except InsufficientHistoricalDataError as exc:
        _RUNTIME_STATUS["last_status"] = "insufficient_data"
        _RUNTIME_STATUS["last_error"] = str(exc)
        raise
    except Exception as exc:
        _RUNTIME_STATUS["last_status"] = "error"
        _RUNTIME_STATUS["last_error"] = str(exc)
        raise
    finally:
        _RUNTIME_STATUS["is_training"] = False
