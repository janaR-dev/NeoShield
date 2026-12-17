"""Live smoke test for a running NeoShield AI service.

Start the service first, then run:
    python smoke_service.py [--url http://127.0.0.1:8001]

The checks use the synthetic weekly dataset and the development internal token.
"""
from __future__ import annotations

import argparse
import csv
import json
import sys
import urllib.error
import urllib.request
from pathlib import Path

from config import DATASET_PATH, INTERNAL_TOKEN


def call(base: str, path: str, payload: dict | None = None, token: str | None = INTERNAL_TOKEN):
    data = None if payload is None else json.dumps(payload).encode("utf-8")
    request = urllib.request.Request(base + path, data=data, method="GET" if payload is None else "POST")
    request.add_header("Content-Type", "application/json")
    if token:
        request.add_header("X-Internal-Token", token)
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            return response.status, json.loads(response.read().decode("utf-8"))
    except urllib.error.HTTPError as error:
        body = error.read().decode("utf-8")
        try:
            return error.code, json.loads(body)
        except json.JSONDecodeError:
            return error.code, {"detail": body}


def load_series(limit: int = 26) -> list[dict]:
    with DATASET_PATH.open(newline="", encoding="utf-8") as handle:
        rows = list(csv.DictReader(handle))[-limit:]
    series = []
    for row in rows:
        series.append({
            "week_start": row["week_start"],
            "positive_cultures": int(row["positive_cultures"]),
            "alerts": int(row["alerts"]),
            "surveillance_events": int(row["surveillance_events"]),
            "patient_days": float(row["patient_days"]) if row["patient_days"] else None,
            "central_line_days": float(row["central_line_days"]) if row["central_line_days"] else None,
            "positive_culture_rate_per_1000": float(row["rate_per_1000"]) if row["rate_per_1000"] else None,
        })
    return series


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--url", default="http://127.0.0.1:8001")
    args = parser.parse_args()
    base = args.url.rstrip("/")
    series = load_series()
    checks: list[tuple[str, bool, str]] = []

    status, body = call(base, "/health", token=None)
    checks.append(("health returns ok and a loaded model",
                   status == 200 and body.get("status") == "ok" and body.get("model_loaded") is True,
                   f"status={status} body={body}"))

    status, body = call(base, "/model/status")
    checks.append(("model status lists metrics and features",
                   status == 200 and "metrics" in body and len(body.get("features", [])) == 11,
                   f"status={status}"))

    status, body = call(base, "/model/status", token="wrong-token")
    checks.append(("bad internal token is rejected", status == 401, f"status={status}"))

    status, body = call(base, "/anomaly/detect",
                        {"metric": "positive_culture_rate_per_1000", "series": series})
    results = body.get("results", []) if status == 200 else []
    checks.append(("detect returns one scored week per input week",
                   status == 200 and len(results) == len(series),
                   f"status={status} results={len(results)} of {len(series)}"))
    checks.append(("detect flags at least one week and keeps scores in range",
                   status == 200 and any(r["is_anomaly"] for r in results)
                   and all(0.0 <= r["score"] <= 1.0 for r in results),
                   f"flagged={sum(1 for r in results if r.get('is_anomaly'))}"))

    status, body = call(base, "/anomaly/detect", {"metric": "rate", "series": series[:3]})
    checks.append(("detect rejects a series shorter than four weeks", status == 422, f"status={status}"))

    status, body = call(base, "/trends/analyze", {"series": series})
    checks.append(("trends returns a direction and a change percent",
                   status == 200 and body.get("direction") in {"increased", "decreased", "stable"}
                   and "change_percent" in body,
                   f"status={status} direction={body.get('direction')}"))

    status, body = call(base, "/trends/analyze", {"series": series[:5]})
    checks.append(("trends rejects a series shorter than eight weeks", status == 422, f"status={status}"))

    status, body = call(base, "/reports/summarize", {
        "investigation": {"id": 1, "title": "Late-onset sepsis cluster",
                          "investigation_code": "INV-T", "status": "open",
                          "findings": "Three positive cultures", "lead_name": "Demo lead",
                          "opened_at": "2026-12-01"},
        "actions": [{"description": "Audit central-line care", "status": "completed"}],
        "notes": [{"id": 1}],
    })
    checks.append(("summarize returns text, sources and a review note",
                   status == 200 and body.get("summary") and body.get("sources")
                   and "review" in body.get("note", "").lower(),
                   f"status={status}"))

    passed = sum(1 for _, ok, _ in checks if ok)
    for name, ok, detail in checks:
        print(f"PASS  {name}" if ok else f"FAIL  {name} ({detail})")
    print(f"\n{passed} passed, {len(checks) - passed} failed")
    return 0 if passed == len(checks) else 1


if __name__ == "__main__":
    sys.exit(main())
