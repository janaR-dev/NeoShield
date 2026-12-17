"""Deeper evaluation of the NeoShield anomaly model.

A single 75/25 split gives one precision/recall figure that depends on which
outbreak weeks happen to fall in the test quarter. This script adds:

1. A rolling-origin backtest: six expanding-window folds. Each fold trains on
   every week before the test block and scores the next block.
2. A separation check: how well the anomaly score ranks labelled outbreak weeks
   above normal weeks (rank AUC), which does not depend on a threshold.
3. A contamination sweep: precision and recall for several threshold settings,
   so the default of 0.07 can be judged against the alternatives.

The labels are synthetic. These numbers measure agreement with the generator,
not clinical validity.

Usage:
    python evaluate.py            # print a report and write models/evaluation_report.json
"""
from __future__ import annotations

import json
from pathlib import Path

import numpy as np

import pipeline
from config import DATASET_PATH, FEATURES, MODELS_DIR
from iforest import IsolationForest, Standardizer, precision_recall_f1

REPORT_PATH = MODELS_DIR / "evaluation_report.json"


def rank_auc(labels: np.ndarray, scores: np.ndarray) -> float:
    """Probability that a labelled week scores higher than a normal week."""
    positive = scores[labels == 1]
    negative = scores[labels == 0]
    if len(positive) == 0 or len(negative) == 0:
        return 0.0
    differences = positive[:, None] - negative[None, :]
    return float(((differences > 0).sum() + 0.5 * (differences == 0).sum()) / differences.size)


def split_series(data, fraction: float):
    """Feature matrix, labels and the first test row for a time-ordered split."""
    matrix = data[FEATURES].astype(float).values
    labels = data["outbreak_label"].astype(int).values
    return matrix, labels, max(8, int(len(data) * fraction))


def fit_predict(train_matrix: np.ndarray, test_matrix: np.ndarray,
                contamination: float = 0.07):
    scaler = Standardizer().fit(train_matrix)
    model = IsolationForest(n_estimators=250, sample_size=256,
                            contamination=contamination, random_state=42)
    model.fit(scaler.transform(train_matrix))
    return model.decision_function(scaler.transform(test_matrix))


def rolling_origin(data, folds: int = 6) -> list[dict]:
    """Expanding-window backtest over the last part of the series."""
    matrix, labels, first_test = split_series(data, 0.5)
    # Reserve the last 50% of the series for testing, split into equal blocks.
    blocks = np.array_split(np.arange(first_test, len(data)), folds)
    results = []
    for number, block in enumerate(blocks, start=1):
        split = int(block[0])
        train_matrix, test_matrix = matrix[:split], matrix[block]
        test_labels = labels[block]
        decisions = fit_predict(train_matrix, test_matrix)
        predicted = (decisions < 0).astype(int)
        precision, recall, f1 = precision_recall_f1(test_labels, predicted)
        both_classes = len(np.unique(test_labels)) > 1
        results.append({
            "fold": number,
            "train_rows": split,
            "test_rows": int(len(block)),
            "test_from": str(data["week_start"].iloc[block[0]].date()),
            "test_to": str(data["week_start"].iloc[block[-1]].date()),
            "labelled_weeks": int(test_labels.sum()),
            "flagged_weeks": int(predicted.sum()),
            "precision": round(precision, 3) if both_classes else None,
            "recall": round(recall, 3) if both_classes else None,
            "f1": round(f1, 3) if both_classes else None,
            "auc": round(rank_auc(test_labels, -decisions), 3) if both_classes else None,
            "note": None if both_classes else "no labelled outbreak week in this test block",
        })
    return results


def contamination_sweep(data, values=(0.05, 0.07, 0.10, 0.14)) -> list[dict]:
    matrix, labels, split = split_series(data, 0.75)
    rows = []
    for contamination in values:
        decisions = fit_predict(matrix[:split], matrix[split:], contamination=contamination)
        predicted = (decisions < 0).astype(int)
        precision, recall, f1 = precision_recall_f1(labels[split:], predicted)
        rows.append({
            "contamination": contamination,
            "flagged_weeks": int(predicted.sum()),
            "precision": round(precision, 3),
            "recall": round(recall, 3),
            "f1": round(f1, 3),
        })
    return rows


def main() -> int:
    frame = pipeline.load_dataset(DATASET_PATH)
    validation = pipeline.validate(frame)
    data = pipeline.engineer_features(frame)

    folds = rolling_origin(data)
    scored = [fold for fold in folds if fold["f1"] is not None]

    summary = {
        "dataset": {
            "path": str(DATASET_PATH.relative_to(DATASET_PATH.parents[2])),
            "rows": int(len(data)),
            "labelled_outbreak_weeks": int(data["outbreak_label"].sum()),
            "validation": validation,
        },
        "rolling_origin": {
            "folds": folds,
            "folds_with_labelled_weeks": len(scored),
            "mean_f1": round(float(np.mean([f["f1"] for f in scored])), 3) if scored else None,
            "mean_auc": round(float(np.mean([f["auc"] for f in scored])), 3) if scored else None,
        },
        "contamination_sweep": contamination_sweep(data),
        "note": "Synthetic labels only. Not clinical validation.",
    }
    REPORT_PATH.write_text(json.dumps(summary, indent=2), encoding="utf-8")

    print(json.dumps({k: v for k, v in summary.items() if k != "rolling_origin"}, indent=2))
    print("Rolling-origin folds")
    for fold in folds:
        metrics = ("no labelled weeks" if fold["f1"] is None else
                   f"P {fold['precision']}, R {fold['recall']}, F1 {fold['f1']}, AUC {fold['auc']}")
        print(f"  fold {fold['fold']}: {fold['test_from']} .. {fold['test_to']} "
              f"labelled {fold['labelled_weeks']}, flagged {fold['flagged_weeks']}, {metrics}")
    rolling = summary["rolling_origin"]
    print(f"Folds with labels: {rolling['folds_with_labelled_weeks']}/{len(folds)}; "
          f"mean F1 {rolling['mean_f1']}, mean AUC {rolling['mean_auc']}")
    print(f"\nReport written to {REPORT_PATH}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
