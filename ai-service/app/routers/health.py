"""Operational endpoints: health check and metrics scrape."""

from fastapi import APIRouter, Request, Response
from prometheus_client import CONTENT_TYPE_LATEST, generate_latest

from app.analyzers.registry import get_model_version, get_pipeline

router = APIRouter()


@router.get("/health")
def health() -> dict[str, str]:
    """Liveness plus the two facts an operator needs to identify a build.

    `sentiment_backend` is surfaced because the ONNX and lexicon backends
    are not equivalent in quality (see app.analyzers.sentiment): a
    container that silently came up on the fallback is a real incident,
    and this is where it becomes visible.
    """
    return {
        "status": "ok",
        "service": "ai-service",
        "model_version": get_model_version(),
        "sentiment_backend": get_pipeline().sentiment_backend_id,
    }


@router.get("/metrics", include_in_schema=False)
def metrics(request: Request) -> Response:
    """Prometheus exposition.

    Unsigned like `/health`: the service is internal and the output carries
    counts and timings only. It stays out of the OpenAPI contract because the
    backend never calls it.
    """
    collected = request.app.state.metrics
    collected.build.info(
        {
            "model_version": get_model_version(),
            "sentiment_backend": get_pipeline().sentiment_backend_id,
        }
    )
    return Response(generate_latest(collected.registry), media_type=CONTENT_TYPE_LATEST)
