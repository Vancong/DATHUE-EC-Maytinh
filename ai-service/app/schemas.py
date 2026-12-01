from __future__ import annotations

from typing import Any, Literal
from pydantic import BaseModel, Field


DataSourceType = Literal["real_orders", "auto"]


class HealthResponse(BaseModel):
    status: str
    service: str
    database_connected: bool
    model_ready: bool
    model_version: str | None = None
    trained_at: str | None = None


class TrainRequest(BaseModel):
    data_source: DataSourceType = "real_orders"
    lookback_days: int = Field(default=180, ge=30, le=730)


class ModelMetricsBlock(BaseModel):
    mae: float
    rmse: float
    mape_nonzero: float | None = None
    wape: float | None = None
    sample_count: int
    nonzero_actual_count: int
    zero_actual_count: int


class TrainingStatusResponse(BaseModel):
    status: Literal["untrained", "training", "ready", "error", "insufficient_data"]
    model_version: str | None = None
    algorithm: str | None = None
    trained_at: str | None = None
    training_duration_ms: int | None = None
    training_data_source: str | None = None
    data_source_note: str | None = None
    data_start_date: str | None = None
    data_end_date: str | None = None
    train_rows: int = 0
    val_rows: int = 0
    test_rows: int = 0
    total_products: int = 0
    feature_columns: list[str] = Field(default_factory=list)
    test_metrics: ModelMetricsBlock | None = None
    baseline_ma7_metrics: ModelMetricsBlock | None = None
    baseline_lag7_metrics: ModelMetricsBlock | None = None
    beats_baseline_ma7: bool | None = None
    message: str | None = None


class PredictRequest(BaseModel):
    product_id: int = Field(..., gt=0)
    horizon_days: Literal[7, 30] = 7
    data_source: DataSourceType = "real_orders"


class BatchPredictRequest(BaseModel):
    product_ids: list[int] | None = None
    horizon_days: Literal[7, 30] = 7
    data_source: DataSourceType = "real_orders"


class HistoricalPoint(BaseModel):
    date: str
    actual_quantity: float


class DailyForecastPoint(BaseModel):
    date: str
    horizon_day: int
    predicted_quantity: float
    lower_bound: float
    upper_bound: float
    confidence_note: str


class ProductForecastItem(BaseModel):
    product_id: int
    sku: str
    product_name: str
    category_id: int | None = None
    current_stock: int
    min_stock: int
    selling_price: float
    horizon_days: int
    total_predicted_demand: float
    avg_daily_demand: float
    recent_avg_daily_sales: float
    trend: Literal["upward", "downward", "stable"]
    trend_pct: float
    risk_level: Literal["CRITICAL", "WARNING", "NORMAL", "OVERSTOCK"]
    history_days_available: int
    used_cold_start_fallback: bool
    historical_series: list[HistoricalPoint] = Field(default_factory=list)
    forecast_series: list[DailyForecastPoint] = Field(default_factory=list)


class ProductForecastResponse(BaseModel):
    model_version: str
    training_data_source: str
    generated_at: str
    forecast: ProductForecastItem


class BatchForecastResponse(BaseModel):
    model_version: str
    training_data_source: str
    horizon_days: int
    generated_at: str
    total_products: int
    total_predicted_demand: float
    forecasts: list[ProductForecastItem]


class ForecastHistoryEntry(BaseModel):
    timestamp: str
    model_version: str
    forecast_type: str
    horizon_days: int
    total_products: int
    total_predicted_demand: float
    data_source: str


class ForecastHistoryResponse(BaseModel):
    items: list[ForecastHistoryEntry]


class ComparisonRow(BaseModel):
    date: str
    product_id: int
    product_sku: str
    product_name: str
    actual: float
    predicted: float
    baseline_ma7: float
    error: float
    abs_error: float


class ProductEvaluationSummary(BaseModel):
    product_id: int
    product_sku: str
    product_name: str
    test_samples: int
    actual_sum: float
    predicted_sum: float
    mae: float
    rmse: float
    mape_nonzero: float | None = None
    baseline_ma7_mae: float


class EvaluationMetricsResponse(BaseModel):
    status: str
    model_version: str | None = None
    algorithm: str | None = None
    trained_at: str | None = None
    training_duration_ms: int | None = None
    training_data_source: str | None = None
    data_source_note: str | None = None
    split_info: dict[str, Any] = Field(default_factory=dict)
    xgboost_metrics: ModelMetricsBlock | None = None
    baseline_ma7_metrics: ModelMetricsBlock | None = None
    baseline_lag7_metrics: ModelMetricsBlock | None = None
    beats_baseline_ma7: bool | None = None
    improvement_vs_ma7_pct: float | None = None
    mape_explanation: str
    feature_importances: dict[str, float] = Field(default_factory=dict)
    per_product_metrics: list[ProductEvaluationSummary] = Field(default_factory=list)
    comparison_table: list[ComparisonRow] = Field(default_factory=list)


class InventoryRecommendationItem(BaseModel):
    product_id: int
    sku: str
    product_name: str
    current_stock: int
    min_stock: int
    incoming_stock: int
    horizon_days: int
    forecast_demand: float
    avg_daily_demand: float
    lead_time_days: int
    safety_stock: int
    reorder_point: int
    target_stock: int
    recommended_import_quantity: int
    days_of_supply: float | None = None
    alert_level: Literal["CRITICAL", "WARNING", "NORMAL", "OVERSTOCK"]
    explanation: str


class InventoryRecommendationResponse(BaseModel):
    model_version: str
    training_data_source: str
    horizon_days: int
    policy_assumptions: dict[str, Any]
    summary: dict[str, int]
    items: list[InventoryRecommendationItem]
