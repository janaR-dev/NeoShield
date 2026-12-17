"""
Preprocessing, training, evaluation and inference for the NeoShield anomaly model.

The model is an Isolation Forest (implemented in ai/iforest.py with NumPy) over
weekly aggregated surveillance features. It finds weeks that differ from the
recent pattern. It does not diagnose any infant.
"""
from __future__ import annotations

import json
import pickle
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import numpy as np
import pandas as pd

from config import (DATASET_PATH, EVALUATION_PLOT, FEATURE_LABELS,
                    FEATURE_LABELS_AR, FEATURES, METADATA_PATH, MODEL_PATH)
from iforest import IsolationForest, Standardizer, precision_recall_f1


def load_dataset(path: Path = DATASET_PATH) -> pd.DataFrame:
    frame = pd.read_csv(path)
    required = {"week_start", "positive_cultures", "alerts", "surveillance_events",
                "patient_days", "central_line_days"}
    missing = required - set(frame.columns)
    if missing:
        raise ValueError(f"Dataset is missing columns: {sorted(missing)}")
    frame["week_start"] = pd.to_datetime(frame["week_start"], errors="coerce")
    frame = frame.dropna(subset=["week_start"]).sort_values("week_start").reset_index(drop=True)
    return frame


def validate(frame: pd.DataFrame) -> dict[str, Any]:
    report: dict[str, Any] = {
        "rows": int(len(frame)),
        "duplicate_weeks": int(frame["week_start"].duplicated().sum()),
        "missing_values": {column: int(frame[column].isna().sum()) for column in frame.columns},
        "negative_values": int(sum((frame[c] < 0).sum() for c in
                                   ["positive_cultures", "alerts", "surveillance_events",
                                    "patient_days", "central_line_days"] if c in frame)),
        "weeks_without_denominator": int((frame["patient_days"].isna() | (frame["patient_days"].fillna(0) <= 0)).sum()),
    }
    report["passed"] = report["duplicate_weeks"] == 0 and report["negative_values"] == 0
    return report


def engineer_features(frame: pd.DataFrame) -> pd.DataFrame:
    data = frame.copy().sort_values("week_start").reset_index(drop=True)
    for column in ["positive_cultures", "alerts", "surveillance_events", "patient_days", "central_line_days"]:
        data[column] = pd.to_numeric(data[column], errors="coerce")
    # Missing denominators stay missing and are imputed with the median. A rate
    # is never calculated from a missing or zero denominator.
    data["patient_days"] = data["patient_days"].where(data["patient_days"] > 0)
    data["central_line_days"] = data["central_line_days"].where(data["central_line_days"] >= 0)
    data["patient_days"] = data["patient_days"].fillna(data["patient_days"].median())
    data["central_line_days"] = data["central_line_days"].fillna(0.0)

    rate = data["positive_cultures"] / data["patient_days"].where(data["patient_days"] > 0) * 1000
    data["rate_per_1000"] = rate.replace([np.inf, -np.inf], np.nan)
    data["rate_per_1000"] = data["rate_per_1000"].fillna(data["rate_per_1000"].median())

    data["roll_mean_4"] = data["rate_per_1000"].shift(1).rolling(4, min_periods=1).mean()
    data["roll_std_4"] = data["rate_per_1000"].shift(1).rolling(4, min_periods=1).std()
    std_fallback = data["rate_per_1000"].std() if data["rate_per_1000"].std() else 1.0
    data["roll_std_4"] = data["roll_std_4"].fillna(std_fallback)
    data["deviation_z"] = (data["rate_per_1000"] - data["roll_mean_4"]) / data["roll_std_4"].replace(0, np.nan)
    data["deviation_z"] = data["deviation_z"].fillna(0.0)
    data["week_over_week_change"] = data["rate_per_1000"].pct_change().replace([np.inf, -np.inf], np.nan).fillna(0.0)
    data["alerts_per_100_patient_days"] = data["alerts"] / data["patient_days"].where(data["patient_days"] > 0) * 100
    data["alerts_per_100_patient_days"] = data["alerts_per_100_patient_days"].fillna(0.0)
    return data.fillna(0.0)


def score_to_unit(decision: float, low: float, high: float) -> float:
    if high - low < 1e-9:
        return 0.5
    return float(max(0.0, min(1.0, (high - decision) / (high - low))))


def train(contamination: float = 0.07) -> dict[str, Any]:
    frame = load_dataset()
    validation = validate(frame)
    data = engineer_features(frame)
    matrix = data[FEATURES].astype(float).values

    split = max(8, int(len(data) * 0.75))
    train_matrix, test_matrix = matrix[:split], matrix[split:]
    scaler = Standardizer().fit(train_matrix)
    model = IsolationForest(
        n_estimators=250,
        sample_size=256,
        contamination=contamination,
        random_state=42,
    )
    model.fit(scaler.transform(train_matrix))
    train_decisions = model.decision_function(scaler.transform(train_matrix))
    bounds = (float(train_decisions.min()), float(train_decisions.max()))

    test_decisions = model.decision_function(scaler.transform(test_matrix))
    predicted = (test_decisions < 0).astype(int)
    labels = data["outbreak_label"].astype(int).values[split:] if "outbreak_label" in data else np.zeros(len(test_matrix))
    unit_scores = [score_to_unit(float(d), *bounds) for d in test_decisions]
    precision, recall, f1 = precision_recall_f1(labels, predicted)

    metrics: dict[str, Any] = {
        "rows_total": int(len(data)),
        "rows_train": int(split),
        "rows_test": int(len(test_matrix)),
        "contamination": contamination,
        "features": FEATURES,
    }
    if len(np.unique(labels)) > 1:
        metrics.update({
            "precision": round(precision, 3),
            "recall": round(recall, 3),
            "f1": round(f1, 3),
            "flagged_weeks_test": int(predicted.sum()),
            "labelled_outbreak_weeks_test": int(labels.sum()),
            "mean_score_flagged": round(float(np.mean([u for u, p in zip(unit_scores, predicted) if p == 1])), 3) if predicted.sum() else 0.0,
            "mean_score_clear": round(float(np.mean([u for u, p in zip(unit_scores, predicted) if p == 0])), 3) if (predicted == 0).sum() else 0.0,
        })
    metrics["validation"] = validation
    metrics["evaluation_note"] = (
        "Metrics compare model flags with the injected synthetic labels on the held-out last 25% of weeks. "
        "They measure agreement with a synthetic generator, not clinical validity."
    )

    version = "isolation-forest-" + datetime.now(timezone.utc).strftime("%Y%m%d%H%M")
    bundle = {
        "model": model,
        "scaler": scaler,
        "bounds": bounds,
        "features": FEATURES,
        "metadata": {
            "version": version,
            "trained_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
            "algorithm": "Isolation Forest (NumPy implementation, ai/iforest.py)",
            "metrics": metrics,
            "features": FEATURES,
        },
    }
    with MODEL_PATH.open("wb") as handle:
        pickle.dump(bundle, handle)
    METADATA_PATH.write_text(json.dumps(bundle["metadata"], indent=2), encoding="utf-8")
    _save_plot(data, split, unit_scores, predicted)
    return bundle["metadata"]


def _save_plot(data: pd.DataFrame, split: int, scores: list[float], predicted: np.ndarray) -> None:
    try:
        import matplotlib
        matplotlib.use("Agg")
        import matplotlib.pyplot as plt
    except Exception:  # optional dependency
        return
    fig, (ax1, ax2) = plt.subplots(2, 1, figsize=(10, 6), sharex=True)
    weeks = data["week_start"]
    ax1.plot(weeks, data["rate_per_1000"], color="#0e9f8e", linewidth=1.4, label="Rate /1000 patient-days")
    ax1.axvline(weeks.iloc[split], color="#94a3b8", linestyle="--", label="Train / test split")
    if "outbreak_label" in data:
        outbreak = data[data["outbreak_label"] == 1]
        ax1.scatter(outbreak["week_start"], outbreak["rate_per_1000"], color="#dc2626", s=22,
                    label="Labelled synthetic outbreak week")
    ax1.set_ylabel("Rate")
    ax1.legend(fontsize=8, loc="upper left")
    ax1.set_title("Synthetic weekly surveillance series and labelled outbreak weeks")
    test_weeks = weeks.iloc[split:]
    ax2.plot(test_weeks, scores, color="#1e3a8a", linewidth=1.4, label="Anomaly score (0-1)")
    flagged = [week for week, flag in zip(test_weeks, predicted) if flag == 1]
    ax2.scatter(flagged, [score for score, flag in zip(scores, predicted) if flag == 1],
                color="#f97316", s=24, label="Flagged week")
    ax2.set_ylabel("Score")
    ax2.set_xlabel("Week")
    ax2.legend(fontsize=8, loc="upper left")
    fig.tight_layout()
    fig.savefig(EVALUATION_PLOT, dpi=110)
    plt.close(fig)


def load_model() -> dict[str, Any]:
    if not MODEL_PATH.exists():
        train()
    with MODEL_PATH.open("rb") as handle:
        bundle = pickle.load(handle)
    if METADATA_PATH.exists():
        bundle["metadata"] = json.loads(METADATA_PATH.read_text(encoding="utf-8"))
    return bundle


def _series_to_frame(series: list[dict]) -> pd.DataFrame:
    rows = []
    for item in series:
        rows.append({
            "week_start": item.get("week_start"),
            "positive_cultures": item.get("positive_cultures"),
            "alerts": item.get("alerts"),
            "surveillance_events": item.get("surveillance_events"),
            "patient_days": item.get("patient_days"),
            "central_line_days": item.get("central_line_days"),
            "rate_per_1000": item.get("positive_culture_rate_per_1000"),
        })
    frame = pd.DataFrame(rows)
    frame["week_start"] = pd.to_datetime(frame["week_start"], errors="coerce")
    frame = frame.dropna(subset=["week_start"]).sort_values("week_start").reset_index(drop=True)
    for column in ["positive_cultures", "alerts", "surveillance_events", "patient_days", "central_line_days"]:
        frame[column] = pd.to_numeric(frame[column], errors="coerce")
    frame["rate_per_1000"] = pd.to_numeric(frame["rate_per_1000"], errors="coerce")
    # A missing patient-day denominator leaves the rate empty; we never invent one.
    has_denominator = frame["patient_days"].fillna(0) > 0
    needs_rate = has_denominator & frame["rate_per_1000"].isna()
    frame.loc[needs_rate, "rate_per_1000"] = (
        frame.loc[needs_rate, "positive_cultures"] / frame.loc[needs_rate, "patient_days"] * 1000
    )
    return frame


def detect(bundle: dict[str, Any], series: list[dict], metric: str, lang: str = "en") -> list[dict]:
    """Score each week. With lang="ar" the explanation text is Arabic."""
    arabic = lang == "ar"
    labels = FEATURE_LABELS_AR if arabic else FEATURE_LABELS
    if not series:
        return []
    frame = _series_to_frame(series)
    if frame.empty:
        return []
    features = engineer_features(frame)
    matrix = features[bundle["features"]].astype(float).values
    scaled = bundle["scaler"].transform(matrix)
    decisions = bundle["model"].decision_function(scaled)
    bounds = bundle["bounds"]
    unit_scores = [score_to_unit(float(d), bounds[0], bounds[1]) for d in decisions]
    feature_means = features[bundle["features"]].mean()
    feature_stds = features[bundle["features"]].std(ddof=0).replace(0, 1)

    results = []
    for index, row in features.iterrows():
        original = frame.iloc[index]
        is_anomaly = bool(decisions[index] < 0)
        z_values = ((row[bundle["features"]] - feature_means) / feature_stds).abs().sort_values(ascending=False)
        contributors = [{
            "feature": labels.get(feature, feature),
            "value": round(float(row[feature]), 3),
            "deviation": round(float(z_values[feature]), 2),
        } for feature in z_values.index[:3]]
        rate = original["rate_per_1000"]
        trend = float(row["week_over_week_change"]) * 100
        if arabic:
            rate_text = "غير متاح (لا يوجد مقام لأيام المريض)" if pd.isna(rate) else f"{float(rate):.2f} لكل 1000 يوم مريض"
            explanation = (
                f"أسبوع {row['week_start'].date().isoformat()}: معدل الزرع الإيجابي {rate_text} مع "
                f"{int(original['positive_cultures'])} إدخال بزرع إيجابي في {float(row['patient_days']):.1f} يوم مريض. "
                f"المعدل {float(row['deviation_z']):+.2f} انحراف معياري عن متوسط أربعة أسابيع "
                f"وتغيّر {trend:+.1f}% عن الأسبوع السابق. درجة غابة العزل: {unit_scores[index]:.2f}."
            )
            if is_anomaly:
                explanation += " يرصد النموذج هذا الأسبوع كنمط غير معتاد؛ والمراجعة البشرية تحدد معنى التغيّر."
        else:
            rate_text = "not available (no patient-day denominator)" if pd.isna(rate) else f"{float(rate):.2f} per 1000 patient-days"
            explanation = (
                f"Week of {row['week_start'].date().isoformat()}: positive culture rate is {rate_text} with "
                f"{int(original['positive_cultures'])} positive culture admission(s) in {float(row['patient_days']):.1f} patient-days. "
                f"The rate is {float(row['deviation_z']):+.2f} standard deviations from the four-week average "
                f"and changed {trend:+.1f}% against the previous week. Isolation Forest score: {unit_scores[index]:.2f}."
            )
            if is_anomaly:
                explanation += " The model flags this week as unusual; a human review decides what the change means."
        results.append({
            "week_start": row["week_start"].date().isoformat(),
            "week_end": (row["week_start"] + pd.Timedelta(days=6)).date().isoformat(),
            "value": None if pd.isna(rate) else round(float(rate), 3),
            "score": round(unit_scores[index], 3),
            "deviation_z": round(float(row["deviation_z"]), 2),
            "is_anomaly": is_anomaly,
            "priority": "high" if is_anomaly and unit_scores[index] >= 0.75 else ("medium" if is_anomaly else "low"),
            "contributors": contributors,
            "explanation": explanation,
            "review_focus": (
                "تحقق من اكتمال سجلات المختبر وجمع العينات ومدخلات أيام الأجهزة لهذا الأسبوع. "
                "وقارن بالفترة نفسها من العام الماضي قبل الوصول إلى نتيجة."
            ) if arabic else (
                "Check whether laboratory records, specimen collection and device-day entries for this week are complete. "
                "Compare with the same period last year before drawing a conclusion."
            ),
            "limitations": (
                "إشارة إحصائية مجمّعة فقط. ليست تشخيصًا وليست تنبؤًا لحالة مريض بعينه."
            ) if arabic else "Aggregated statistical signal only. Not a diagnosis and not a patient-level prediction.",
            "metric": metric,
        })
    return results
