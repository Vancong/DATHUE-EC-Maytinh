from __future__ import annotations

import os
from dataclasses import dataclass, field
from pathlib import Path
from dotenv import load_dotenv

BASE_DIR = Path(__file__).resolve().parent.parent
load_dotenv(BASE_DIR / ".env")


def _parse_origins(raw: str) -> list[str]:
    return [item.strip() for item in raw.split(",") if item.strip()]


@dataclass
class Settings:
    app_name: str = field(default_factory=lambda: os.getenv("AI_APP_NAME", "TechStore AI Forecasting Service"))
    app_env: str = field(default_factory=lambda: os.getenv("AI_APP_ENV", "local"))
    host: str = field(default_factory=lambda: os.getenv("AI_HOST", "127.0.0.1"))
    port: int = field(default_factory=lambda: int(os.getenv("AI_PORT", "8001")))
    service_token: str = field(
        default_factory=lambda: os.getenv("AI_SERVICE_TOKEN", "techstore-internal-ai-secret-token-2026")
    )
    allowed_origins: list[str] = field(
        default_factory=lambda: _parse_origins(
            os.getenv("AI_ALLOWED_ORIGINS", "http://127.0.0.1:8000,http://localhost:8000")
        )
    )

    db_connection: str = field(default_factory=lambda: os.getenv("DB_CONNECTION", "mysql"))
    db_host: str = field(default_factory=lambda: os.getenv("DB_HOST", "127.0.0.1"))
    db_port: int = field(default_factory=lambda: int(os.getenv("DB_PORT", "3306")))
    db_database: str = field(default_factory=lambda: os.getenv("DB_DATABASE", "techstore"))
    db_username: str = field(default_factory=lambda: os.getenv("DB_USERNAME", "root"))
    db_password: str = field(default_factory=lambda: os.getenv("DB_PASSWORD", ""))
    sqlite_url: str | None = field(default_factory=lambda: os.getenv("SQLITE_TEST_URL"))

    models_dir: Path = field(
        default_factory=lambda: Path(os.getenv("AI_MODELS_DIR", str(Path(__file__).resolve().parent / "models")))
    )
    auto_train_on_startup: bool = field(
        default_factory=lambda: os.getenv("AUTO_TRAIN_ON_STARTUP", "true").strip().lower() in ("1", "true", "yes")
    )

    min_real_days: int = field(default_factory=lambda: int(os.getenv("MIN_REAL_DAYS", "45")))
    min_real_sale_events: int = field(default_factory=lambda: int(os.getenv("MIN_REAL_SALE_EVENTS", "60")))

    default_lead_time_days: int = field(default_factory=lambda: int(os.getenv("DEFAULT_LEAD_TIME_DAYS", "5")))
    default_safety_stock_days: int = field(default_factory=lambda: int(os.getenv("DEFAULT_SAFETY_STOCK_DAYS", "2")))
    service_level_z: float = field(default_factory=lambda: float(os.getenv("SERVICE_LEVEL_Z", "1.65")))
    overstock_days_threshold: int = field(default_factory=lambda: int(os.getenv("OVERSTOCK_DAYS_THRESHOLD", "75")))

    def build_database_url(self) -> str:
        if self.sqlite_url:
            return self.sqlite_url
        if self.db_connection == "sqlite":
            return f"sqlite:///{self.db_database}"
        password_part = f":{self.db_password}" if self.db_password else ""
        return (
            f"mysql+pymysql://{self.db_username}{password_part}"
            f"@{self.db_host}:{self.db_port}/{self.db_database}?charset=utf8mb4"
        )


def get_settings() -> Settings:
    settings = Settings()
    settings.models_dir.mkdir(parents=True, exist_ok=True)
    return settings
