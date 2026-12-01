from __future__ import annotations

import hmac
from fastapi import Depends, Header, HTTPException, status
from app.config import Settings, get_settings


def verify_internal_token(
    x_ai_service_token: str | None = Header(default=None, alias="X-AI-Service-Token"),
    settings: Settings = Depends(get_settings),
) -> None:
    """Protect internal AI endpoints using constant-time token comparison."""
    if not x_ai_service_token:
        raise HTTPException(
            status_code=status.HTTP_401_UNAUTHORIZED,
            detail="Missing internal authentication header X-AI-Service-Token.",
        )

    expected = settings.service_token or ""
    if not expected or not hmac.compare_digest(x_ai_service_token.encode("utf-8"), expected.encode("utf-8")):
        raise HTTPException(
            status_code=status.HTTP_403_FORBIDDEN,
            detail="Invalid internal AI service token.",
        )
