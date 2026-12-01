from __future__ import annotations

import logging
from typing import Literal
from fastapi import APIRouter, Depends, HTTPException, Query, status
from app.config import Settings, get_settings
from app.database import get_engine
from app.schemas import InventoryRecommendationResponse
from app.security import verify_internal_token
from app.services.forecast_service import ModelNotTrainedError, generate_inventory_recommendations

logger = logging.getLogger("techstore_ai.inventory")

router = APIRouter(
    prefix="/api/v1/inventory",
    tags=["Inventory Recommendations"],
    dependencies=[Depends(verify_internal_token)],
)


@router.get("/recommendations", response_model=InventoryRecommendationResponse)
def inventory_recommendations(
    horizon_days: int = Query(default=7),
    lead_time_days: int | None = Query(default=None, ge=1, le=60),
    safety_stock_days: int | None = Query(default=None, ge=0, le=30),
    service_level_z: float | None = Query(default=None, ge=0.5, le=3.5),
    overstock_days_threshold: int | None = Query(default=None, ge=15, le=365),
    settings: Settings = Depends(get_settings),
) -> InventoryRecommendationResponse:
    if horizon_days not in (7, 30):
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_ENTITY,
            detail={"code": "invalid_horizon", "message": "horizon_days phải là 7 hoặc 30 ngày."},
        )
    engine = get_engine(settings)
    try:
        res = generate_inventory_recommendations(
            engine=engine,
            settings=settings,
            horizon_days=horizon_days,
            lead_time_days=lead_time_days,
            safety_stock_days=safety_stock_days,
            service_level_z=service_level_z,
            overstock_days_threshold=overstock_days_threshold,
        )
        return InventoryRecommendationResponse(**res)
    except ModelNotTrainedError as exc:
        raise HTTPException(
            status_code=status.HTTP_409_CONFLICT,
            detail={"code": "model_untrained", "message": str(exc)},
        ) from exc
    except Exception as exc:
        logger.exception("Inventory recommendation generation failed")
        raise HTTPException(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            detail={"code": "recommendation_failed", "message": "Không thể tạo đề xuất nhập kho."},
        ) from exc
