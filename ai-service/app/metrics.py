"""Prometheus metrics for the analyzer (spec 3.6).

Only the analyze routes are measured: health checks and scrapes would drown
the latency histogram in requests that do no inference.

**Label discipline:** label values come from a closed set (route path and
status code). Feedback text, correlation ids and anything tenant-shaped never
become labels -- the first is PII (invariant I5) and the others would grow
without bound.

The service runs a single uvicorn worker (see the Dockerfile), so the
in-process registry is complete. More workers would need prometheus_client's
multiprocess mode.
"""

import time
from collections.abc import Awaitable, Callable

from fastapi import Request, Response
from prometheus_client import CollectorRegistry, Counter, Histogram, Info

MEASURED_PATHS = frozenset({"/v1/analyze", "/v1/analyze/batch"})

# 0.8 is a bucket boundary on purpose: it is the p95 latency objective.
_DURATION_BUCKETS = (0.01, 0.025, 0.05, 0.1, 0.2, 0.4, 0.8, 1.6, 3.2)


class Metrics:
    """One registry and its collectors, owned by one application instance."""

    def __init__(self) -> None:
        self.registry = CollectorRegistry()
        self.requests = Counter(
            "analyze_requests",
            "Requests to the analyze routes, by response status.",
            ("route", "status"),
            registry=self.registry,
        )
        self.duration = Histogram(
            "analyze_duration_seconds",
            "Time to answer a request to the analyze routes.",
            ("route",),
            buckets=_DURATION_BUCKETS,
            registry=self.registry,
        )
        self.build = Info(
            "analyzer_build",
            "Model version and sentiment backend in use.",
            registry=self.registry,
        )

    async def observe(
        self, request: Request, call_next: Callable[[Request], Awaitable[Response]]
    ) -> Response:
        """HTTP middleware: count and time one request, whatever its outcome."""
        route = request.url.path
        if route not in MEASURED_PATHS:
            return await call_next(request)

        status_code = 500
        started_at = time.perf_counter()
        try:
            response = await call_next(request)
            status_code = response.status_code
            return response
        finally:
            self.duration.labels(route).observe(time.perf_counter() - started_at)
            self.requests.labels(route, str(status_code)).inc()
