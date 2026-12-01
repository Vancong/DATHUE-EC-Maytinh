from __future__ import annotations

from fastapi import APIRouter, Depends
from app.config import Settings, get_settings
from app.database import check_database_connection, get_engine
from app.schemas import HealthResponse
from app.services.model_trainer import get_training_status

router = APIRouter(tags=["Health"])


@router.get("/health", response_model=HealthResponse)
def health_check(settings: Settings = Depends(get_settings)) -> HealthResponse:
    engine = get_engine(settings)
    db_ok = check_database_connection(engine)
    train_status = get_training_status(settings.models_dir)
    is_ready = train_status.get("status") == "ready"

    return HealthResponse(
        status="ok" if db_ok else "degraded",
        service=settings.app_name,
        database_connected=db_ok,
        model_ready=is_ready,
        model_version=train_status.get("model_version"),
        trained_at=train_status.get("trained_at"),
    )
