from __future__ import annotations

from fastapi import APIRouter, Depends
from app.config import Settings, get_settings
from app.schemas import EvaluationMetricsResponse
from app.security import verify_internal_token
from app.services.model_trainer import load_latest_evaluation

router = APIRouter(
    prefix="/api/v1/evaluation",
    tags=["Evaluation"],
    dependencies=[Depends(verify_internal_token)],
)


@router.get("/metrics", response_model=EvaluationMetricsResponse)
def evaluation_metrics(settings: Settings = Depends(get_settings)) -> EvaluationMetricsResponse:
    report = load_latest_evaluation(settings.models_dir)
    return EvaluationMetricsResponse(**report)
