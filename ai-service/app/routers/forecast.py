from __future__ import annotations

import logging
from fastapi import APIRouter, Depends, HTTPException, Query, status
from app.config import Settings, get_settings
from app.database import get_engine
from app.schemas import (
    BatchForecastResponse,
    BatchPredictRequest,
    ForecastHistoryResponse,
    PredictRequest,
    ProductForecastResponse,
)
from app.security import verify_internal_token
from app.services.data_processor import InsufficientHistoricalDataError
from app.services.forecast_service import (
    ModelNotTrainedError,
    get_forecast_history,
    predict_batch_demand,
    predict_product_demand,
)

logger = logging.getLogger("techstore_ai.forecast")

router = APIRouter(
    prefix="/api/v1/forecast",
    tags=["Forecast"],
    dependencies=[Depends(verify_internal_token)],
)


@router.post("/predict", response_model=ProductForecastResponse)
def predict_single(
    payload: PredictRequest,
    settings: Settings = Depends(get_settings),
) -> ProductForecastResponse:
    engine = get_engine(settings)
    try:
        res = predict_product_demand(
            engine=engine,
            settings=settings,
            product_id=payload.product_id,
            horizon_days=payload.horizon_days,
            data_source=payload.data_source,
        )
        return ProductForecastResponse(**res)
    except ModelNotTrainedError as exc:
        raise HTTPException(
            status_code=status.HTTP_409_CONFLICT,
            detail={"code": "model_untrained", "message": str(exc)},
        ) from exc
    except ValueError as exc:
        raise HTTPException(
            status_code=status.HTTP_404_NOT_FOUND,
            detail={"code": "product_not_found", "message": str(exc)},
        ) from exc
    except InsufficientHistoricalDataError as exc:
        raise HTTPException(
            status_code=422,
            detail={"code": "insufficient_data", "message": str(exc)},
        ) from exc
    except Exception as exc:
        logger.exception("Single product forecast failed")
        raise HTTPException(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            detail={"code": "forecast_failed", "message": "Không thể thực hiện dự báo sản phẩm."},
        ) from exc


@router.post("/batch", response_model=BatchForecastResponse)
def predict_batch(
    payload: BatchPredictRequest,
    settings: Settings = Depends(get_settings),
) -> BatchForecastResponse:
    engine = get_engine(settings)
    try:
        res = predict_batch_demand(
            engine=engine,
            settings=settings,
            product_ids=payload.product_ids,
            horizon_days=payload.horizon_days,
            data_source=payload.data_source,
        )
        return BatchForecastResponse(**res)
    except ModelNotTrainedError as exc:
        raise HTTPException(
            status_code=status.HTTP_409_CONFLICT,
            detail={"code": "model_untrained", "message": str(exc)},
        ) from exc
    except InsufficientHistoricalDataError as exc:
        raise HTTPException(
            status_code=422,
            detail={"code": "insufficient_data", "message": str(exc)},
        ) from exc
    except Exception as exc:
        logger.exception("Batch forecast failed")
        raise HTTPException(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            detail={"code": "batch_forecast_failed", "message": "Không thể thực hiện dự báo hàng loạt."},
        ) from exc


@router.get("/history", response_model=ForecastHistoryResponse)
def forecast_history(
    limit: int = Query(default=20, ge=1, le=100),
    settings: Settings = Depends(get_settings),
) -> ForecastHistoryResponse:
    items = get_forecast_history(settings.models_dir, limit=limit)
    return ForecastHistoryResponse(items=items)
