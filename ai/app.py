"""
NeoShield AI service (FastAPI).

Endpoints are internal: the PHP backend calls them with the X-Internal-Token
header. The service does anomaly detection on aggregated surveillance series,
trend analysis and template-based report summaries. It does not diagnose.
"""
from __future__ import annotations

from contextlib import asynccontextmanager
from datetime import datetime, timezone
from typing import Any

from fastapi import FastAPI, Header, HTTPException
from pydantic import BaseModel, Field

import pipeline
from config import INTERNAL_TOKEN

STATE: dict[str, Any] = {"bundle": None, "loaded_at": None, "error": None}


@asynccontextmanager
async def lifespan(_: FastAPI):
    try:
        STATE["bundle"] = pipeline.load_model()
        STATE["loaded_at"] = datetime.now(timezone.utc).isoformat(timespec="seconds")
    except Exception as exc:  # keep serving /health with a clear error
        STATE["error"] = str(exc)
    yield


app = FastAPI(title="NeoShield AI Service", version="1.0.0", lifespan=lifespan)


class DetectRequest(BaseModel):
    metric: str = Field(default="positive_culture_rate_per_1000")
    series: list[dict]
    source: str | None = None
    lang: str = "en"


class TrendRequest(BaseModel):
    series: list[dict]


class SummarizeRequest(BaseModel):
    investigation: dict
    actions: list[dict] = []
    notes: list[dict] = []


class SummarizeReportRequest(BaseModel):
    report: dict
    lang: str = "en"


def check_token(token: str | None) -> None:
    if token != INTERNAL_TOKEN:
        raise HTTPException(status_code=401, detail="Invalid internal token.")


@app.get("/health")
def health() -> dict:
    bundle = STATE["bundle"]
    metadata = bundle.get("metadata", {}) if bundle else {}
    return {
        "status": "ok" if bundle else "degraded",
        "service": "neoshield-ai",
        "model_loaded": bundle is not None,
        "model_version": metadata.get("version"),
        "trained_at": metadata.get("trained_at"),
        "loaded_at": STATE["loaded_at"],
        "error": STATE["error"],
    }


@app.get("/model/status")
def model_status(x_internal_token: str | None = Header(default=None)) -> dict:
    check_token(x_internal_token)
    bundle = STATE["bundle"]
    if not bundle:
        raise HTTPException(status_code=503, detail="Model is not loaded.")
    metadata = bundle.get("metadata", {})
    return {
        "model_version": metadata.get("version"),
        "trained_at": metadata.get("trained_at"),
        "algorithm": "Isolation Forest (NumPy implementation, ai/iforest.py) over weekly aggregated surveillance features",
        "features": metadata.get("features", []),
        "metrics": metadata.get("metrics", {}),
        "dataset": {
            "path": "ai/data/synthetic_weekly_surveillance.csv",
            "origin": "synthetic generator (ai/data/generate_synthetic.py); not hospital data",
        },
        "limitations": [
            "The model detects unusual aggregated patterns. It does not diagnose infection.",
            "Evaluation uses injected synthetic labels. Clinical validation is still required.",
            "Missing denominators reduce confidence and are shown in each result.",
        ],
    }


@app.post("/anomaly/detect")
def detect(request: DetectRequest, x_internal_token: str | None = Header(default=None)) -> dict:
    check_token(x_internal_token)
    bundle = STATE["bundle"]
    if not bundle:
        raise HTTPException(status_code=503, detail="Model is not loaded.")
    if len(request.series) < 4:
        raise HTTPException(status_code=422, detail="At least four weekly points are needed.")
    arabic = request.lang == "ar"
    results = pipeline.detect(bundle, request.series, request.metric, request.lang)
    return {
        "model_version": bundle.get("metadata", {}).get("version"),
        "metrics": bundle.get("metadata", {}).get("metrics", {}),
        "metric": request.metric,
        "results": results,
        "limitations": (
            "درجات الشذوذ تصف انحرافًا إحصائيًا في مؤشرات مجمّعة. وهي لا تشخص العدوى في أي طفل."
        ) if arabic else "Anomaly scores describe statistical deviation in aggregated indicators. They do not diagnose infection in any infant.",
    }


@app.post("/trends/analyze")
def trends(request: TrendRequest, x_internal_token: str | None = Header(default=None)) -> dict:
    check_token(x_internal_token)
    if len(request.series) < 8:
        raise HTTPException(status_code=422, detail="At least eight weekly points are needed.")
    series = sorted(request.series, key=lambda item: item.get("week_start", ""))
    recent, previous = series[-4:], series[-8:-4]

    def total(rows: list[dict], key: str) -> float:
        return float(sum((row.get(key) or 0) for row in rows))

    recent_positive, previous_positive = total(recent, "positive_cultures"), total(previous, "positive_cultures")
    recent_days, previous_days = total(recent, "patient_days"), total(previous, "patient_days")
    recent_rate = round(recent_positive / recent_days * 1000, 2) if recent_days > 0 else None
    previous_rate = round(previous_positive / previous_days * 1000, 2) if previous_days > 0 else None
    change = None
    if recent_rate is not None and previous_rate not in (None, 0):
        change = round((recent_rate - previous_rate) / previous_rate * 100, 1)
    direction = "increased" if (change or 0) > 5 else ("decreased" if (change or 0) < -5 else "stable")
    return {
        "recent": {"weeks": 4, "positive_cultures": recent_positive, "patient_days": round(recent_days, 2), "rate_per_1000": recent_rate},
        "previous": {"weeks": 4, "positive_cultures": previous_positive, "patient_days": round(previous_days, 2), "rate_per_1000": previous_rate},
        "change_percent": change,
        "direction": direction,
        "summary": (
            "The positive culture rate " + direction +
            (f" by {abs(change)}% " if change is not None else " ") +
            f"in the last four weeks ({recent_positive} positive-culture admissions in {recent_days:.1f} patient-days) "
            f"against the four weeks before ({previous_positive} in {previous_days:.1f} patient-days)."
            + ("" if recent_rate is not None and previous_rate is not None else " A rate is missing because a denominator is missing.")
        ),
        "limitations": "Comparison of aggregated rates only. Review data completeness and case mix before you interpret the change.",
    }


@app.post("/reports/summarize")
def summarize(request: SummarizeRequest, x_internal_token: str | None = Header(default=None)) -> dict:
    check_token(x_internal_token)
    investigation = request.investigation
    open_actions = [a for a in request.actions if a.get("status") not in ("completed", "cancelled")]
    gaps: list[str] = []
    if not str(investigation.get("findings") or "").strip():
        gaps.append("Findings are empty.")
    if open_actions:
        gaps.append(f"{len(open_actions)} corrective action(s) are still open.")
    if not request.actions:
        gaps.append("No corrective action is recorded.")
    parts = [
        f"{investigation.get('title', 'Investigation')} ({investigation.get('investigation_code', 'n/a')}) "
        f"is {str(investigation.get('status', 'open')).replace('_', ' ')}.",
        f"Lead: {investigation.get('lead_name') or 'not assigned'}.",
        f"Opened: {str(investigation.get('opened_at') or 'n/a')[:10]}.",
    ]
    if investigation.get("explanation"):
        parts.append("Trigger: " + str(investigation["explanation"]))
    parts.append(f"{len(request.actions)} corrective action(s): " + ", ".join(
        f"{str(a.get('description', ''))[:60]} ({a.get('status')})" for a in request.actions) + "." if request.actions else "No corrective actions recorded.")
    parts.append(f"{len(request.notes)} alert note(s) on record.")
    return {
        "summary": " ".join(parts),
        "generated_by": "template-summarizer-v1 (AI service)",
        "sources": [
            "investigation:" + str(investigation.get("id")),
            "corrective_actions:" + str(len(request.actions)),
            "alert_notes:" + str(len(request.notes)),
        ],
        "gaps": gaps,
        "note": "This text reorganises stored records only. It adds no clinical finding and needs review before use.",
    }


@app.post("/reports/summarize-report")
def summarize_report(request: SummarizeReportRequest, x_internal_token: str | None = Header(default=None)) -> dict:
    check_token(x_internal_token)
    report = request.report
    section_notes = []
    for section in report.get("sections", []):
        rows = section.get("rows", [])
        section_notes.append(f"{section.get('heading')}: {len(rows)} row(s).")
    completeness = report.get("completeness", {}).get("overall", "n/a")
    arabic = request.lang == "ar"
    if arabic:
        return {
            "summary": (
                f"{report.get('title', 'تقرير')} من {report.get('period', {}).get('from')} إلى {report.get('period', {}).get('to')}. "
                f"اكتمال البيانات: {completeness}. " + " ".join(section_notes) +
                " كل الأرقام مأخوذة من قاعدة بيانات NeoShield عند إنشاء التقرير."
            ),
            "generated_by": "template-summarizer-v1 (خدمة الذكاء الاصطناعي)",
            "sources": ["report:" + str(report.get("type")), "sections:" + str(len(report.get("sections", [])))],
            "note": "راجع الصفوف الأساسية قبل مشاركة هذا الملخص.",
        }
    return {
        "summary": (
            f"{report.get('title', 'Report')} for {report.get('period', {}).get('from')} to {report.get('period', {}).get('to')}. "
            f"Data completeness: {completeness}. " + " ".join(section_notes) +
            " All figures come from the NeoShield database at generation time."
        ),
        "generated_by": "template-summarizer-v1 (AI service)",
        "sources": ["report:" + str(report.get("type")), "sections:" + str(len(report.get("sections", [])))],
        "note": "Review the underlying rows before you share this summary.",
    }


@app.post("/admin/train")
def retrain(x_internal_token: str | None = Header(default=None)) -> dict:
    check_token(x_internal_token)
    metadata = pipeline.train()
    STATE["bundle"] = pipeline.load_model()
    STATE["loaded_at"] = datetime.now(timezone.utc).isoformat(timespec="seconds")
    STATE["error"] = None
    return {"message": "Model retrained and reloaded.", "metadata": metadata}


if __name__ == "__main__":
    import uvicorn
    uvicorn.run("app:app", host="127.0.0.1", port=8001, reload=False)
