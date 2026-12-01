from __future__ import annotations

import logging
from fastapi import APIRouter, Depends, HTTPException, status
from app.config import Settings, get_settings
from app.database import get_engine
from app.schemas import TrainRequest, TrainingStatusResponse
from app.security import verify_internal_token
from app.services.data_processor import InsufficientHistoricalDataError
from app.services.model_trainer import get_training_status, train_xgboost_model

logger = logging.getLogger("techstore_ai.training")

router = APIRouter(
    prefix="/api/v1/training",
    tags=["Training"],
    dependencies=[Depends(verify_internal_token)],
)


@router.get("/status", response_model=TrainingStatusResponse)
def training_status(settings: Settings = Depends(get_settings)) -> TrainingStatusResponse:
    info = get_training_status(settings.models_dir)
    return TrainingStatusResponse(**info)


@router.post("/train", response_model=TrainingStatusResponse)
def trigger_training(
    payload: TrainRequest,
    settings: Settings = Depends(get_settings),
) -> TrainingStatusResponse:
    engine = get_engine(settings)
    try:
        logger.info(
            "Starting XGBoost training (data_source=%s, lookback_days=%d)",
            payload.data_source,
            payload.lookback_days,
        )
        result = train_xgboost_model(
            engine=engine,
            settings=settings,
            data_source=payload.data_source,
            lookback_days=payload.lookback_days,
        )
        return TrainingStatusResponse(**result)
    except InsufficientHistoricalDataError as exc:
        logger.warning("Insufficient historical data: %s", exc)
        raise HTTPException(
            status_code=422,
            detail={"code": "insufficient_data", "message": str(exc)},
        ) from exc
    except Exception as exc:
        logger.exception("Model training failed")
        raise HTTPException(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            detail={"code": "training_failed", "message": "Quá trình huấn luyện mô hình gặp lỗi nội bộ."},
        ) from exc
