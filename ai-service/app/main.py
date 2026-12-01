from __future__ import annotations

from contextlib import asynccontextmanager
import logging
import time
from fastapi import FastAPI, Request
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import JSONResponse

from app.config import get_settings
from app.database import check_database_connection, get_engine
from app.routers import evaluation, forecast, health, inventory, training
from app.services.data_processor import InsufficientHistoricalDataError
from app.services.model_trainer import train_xgboost_model

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(name)s: %(message)s",
)
logger = logging.getLogger("techstore_ai")


@asynccontextmanager
async def lifespan(app: FastAPI):
    settings = get_settings()
    model_file = settings.models_dir / "latest_model.joblib"
    if settings.auto_train_on_startup and not model_file.exists():
        try:
            engine = get_engine(settings)
            if check_database_connection(engine):
                logger.info("No trained model found on disk; auto-training initial XGBoost model from MySQL orders...")
                result = train_xgboost_model(engine=engine, settings=settings, data_source="real_orders", lookback_days=180)
                logger.info(
                    "Initial AI model auto-trained successfully: %s (MAE=%.4f)",
                    result.get("model_version"),
                    result.get("test_metrics", {}).get("mae", 0.0),
                )
        except InsufficientHistoricalDataError as exc:
            logger.warning("Skipping startup auto-train (insufficient historical data): %s", exc)
        except Exception:
            logger.exception("Non-fatal error during startup auto-train; service will start in untrained state.")
    yield


def create_app() -> FastAPI:
    settings = get_settings()

    app = FastAPI(
        title=settings.app_name,
        description=(
            "Microservice dự báo nhu cầu bán hàng (XGBoost Regressor) và đề xuất nhập kho an toàn "
            "dành riêng cho hệ thống thương mại điện tử TechStore."
        ),
        version="1.0.0",
        lifespan=lifespan,
    )

    app.add_middleware(
        CORSMiddleware,
        allow_origins=settings.allowed_origins,
        allow_credentials=False,
        allow_methods=["GET", "POST"],
        allow_headers=["Content-Type", "X-AI-Service-Token"],
    )

    @app.middleware("http")
    async def log_requests(request: Request, call_next):
        start_time = time.perf_counter()
        response = await call_next(request)
        elapsed_ms = (time.perf_counter() - start_time) * 1000.0
        logger.info("%s %s -> %d (%.1f ms)", request.method, request.url.path, response.status_code, elapsed_ms)
        return response

    @app.exception_handler(Exception)
    async def global_exception_handler(request: Request, exc: Exception):
        logger.exception("Unhandled error on %s %s", request.method, request.url.path)
        return JSONResponse(
            status_code=500,
            content={"detail": {"code": "internal_error", "message": "Lỗi nội bộ tại AI Service."}},
        )

    app.include_router(health.router)
    app.include_router(training.router)
    app.include_router(forecast.router)
    app.include_router(evaluation.router)
    app.include_router(inventory.router)

    return app


app = create_app()
