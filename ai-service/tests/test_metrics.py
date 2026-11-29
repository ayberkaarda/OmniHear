"""The /metrics exposition: what it counts, and what it must never contain."""

import json

from fastapi.testclient import TestClient
from prometheus_client.parser import text_string_to_metric_families

SECRET_TEXT = "Zamboni kalibrasyonu bozuldu ve QuixoticWidget9271 patladi"


def _sample(client: TestClient, name: str, **labels: str) -> float:
    """Current value of one sample, 0.0 when it has not been created yet."""
    response = client.get("/metrics")
    assert response.status_code == 200
    for family in text_string_to_metric_families(response.text):
        for sample in family.samples:
            if sample.name == name and all(sample.labels.get(k) == v for k, v in labels.items()):
                return sample.value
    return 0.0


def test_both_analyze_routes_are_counted_and_timed(client: TestClient, make_headers) -> None:
    single = json.dumps({"text": "ordinary feedback text"}).encode("utf-8")
    batch = json.dumps({"items": [{"id": "fb_1", "text": "ordinary text"}]}).encode("utf-8")

    for route, body in (("/v1/analyze", single), ("/v1/analyze/batch", batch)):
        requests = _sample(client, "analyze_requests_total", route=route, status="200")
        timed = _sample(client, "analyze_duration_seconds_count", route=route)

        assert client.post(route, content=body, headers=make_headers(body)).status_code == 200

        assert _sample(client, "analyze_requests_total", route=route, status="200") == requests + 1
        assert _sample(client, "analyze_duration_seconds_count", route=route) == timed + 1


def test_rejected_requests_are_counted_by_status(client: TestClient) -> None:
    labels = {"route": "/v1/analyze", "status": "401"}
    before = _sample(client, "analyze_requests_total", **labels)

    response = client.post(
        "/v1/analyze",
        content=b"{}",
        headers={"X-Correlation-Id": "abc-123", "X-Signature": "0" * 64},
    )

    assert response.status_code == 401
    assert _sample(client, "analyze_requests_total", **labels) == before + 1


def test_the_latency_objective_is_a_bucket_boundary(client: TestClient, make_headers) -> None:
    body = json.dumps({"text": "ordinary feedback text"}).encode("utf-8")
    client.post("/v1/analyze", content=body, headers=make_headers(body))

    assert 'le="0.8"' in client.get("/metrics").text


def test_health_checks_and_scrapes_are_not_measured(client: TestClient) -> None:
    client.get("/health")

    exposition = client.get("/metrics").text

    assert 'route="/health"' not in exposition
    assert 'route="/metrics"' not in exposition


def test_the_build_is_identified(client: TestClient) -> None:
    version = client.get("/health").json()["model_version"]

    assert _sample(client, "analyzer_build_info", model_version=version) == 1.0


def test_neither_text_nor_correlation_id_reaches_the_exposition(
    client: TestClient, make_headers
) -> None:
    body = json.dumps({"text": SECRET_TEXT, "language_hint": "tr"}).encode("utf-8")
    headers = make_headers(body)
    assert client.post("/v1/analyze", content=body, headers=headers).status_code == 200

    exposition = client.get("/metrics").text

    for token in ("Zamboni", "QuixoticWidget9271", "kalibrasyonu"):
        assert token not in exposition
    assert headers["X-Correlation-Id"] not in exposition
