"""Configuration for the NeoShield AI service."""
from __future__ import annotations

import os
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent
MODELS_DIR = BASE_DIR / "models"
DATA_DIR = BASE_DIR / "data"

INTERNAL_TOKEN = os.environ.get("NEOSHIELD_AI_TOKEN", "neoshield-internal-dev-token")
HOST = os.environ.get("NEOSHIELD_AI_HOST", "127.0.0.1")
PORT = int(os.environ.get("NEOSHIELD_AI_PORT", "8001"))

MODEL_PATH = MODELS_DIR / "isolation_forest.pkl"
METADATA_PATH = MODELS_DIR / "model_metadata.json"
DATASET_PATH = DATA_DIR / "synthetic_weekly_surveillance.csv"
EVALUATION_PLOT = MODELS_DIR / "evaluation.png"

FEATURES = [
    "positive_cultures",
    "alerts",
    "surveillance_events",
    "patient_days",
    "central_line_days",
    "rate_per_1000",
    "roll_mean_4",
    "roll_std_4",
    "deviation_z",
    "week_over_week_change",
    "alerts_per_100_patient_days",
]

FEATURE_LABELS = {
    "positive_cultures": "positive cultures",
    "alerts": "alerts generated",
    "surveillance_events": "surveillance signals",
    "patient_days": "patient-days",
    "central_line_days": "central-line days",
    "rate_per_1000": "positive culture rate per 1000 patient-days",
    "roll_mean_4": "four-week average rate",
    "roll_std_4": "four-week variability",
    "deviation_z": "deviation from the recent mean (z-score)",
    "week_over_week_change": "change against the previous week",
    "alerts_per_100_patient_days": "alerts per 100 patient-days",
}

FEATURE_LABELS_AR = {
    "positive_cultures": "الزرعات الإيجابية",
    "alerts": "التنبيهات المنشأة",
    "surveillance_events": "إشارات الترصد",
    "patient_days": "أيام المريض",
    "central_line_days": "أيام الخط المركزي",
    "rate_per_1000": "معدل الزرع الإيجابي لكل 1000 يوم مريض",
    "roll_mean_4": "متوسط المعدل لأربعة أسابيع",
    "roll_std_4": "تغيّر المعدل لأربعة أسابيع",
    "deviation_z": "الانحراف عن المتوسط الأخير (درجة z)",
    "week_over_week_change": "التغيّر مقابل الأسبوع السابق",
    "alerts_per_100_patient_days": "التنبيهات لكل 100 يوم مريض",
}

MODELS_DIR.mkdir(parents=True, exist_ok=True)
DATA_DIR.mkdir(parents=True, exist_ok=True)
