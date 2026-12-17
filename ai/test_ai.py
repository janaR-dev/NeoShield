"""Tests for the NeoShield AI service code.

Run with the AI virtual environment:
    python test_ai.py

These tests use only generated synthetic data. They check the algorithm,
preprocessing edge cases and the response contract. They do not check clinical
accuracy; evaluate.py reports the synthetic-label metrics.
"""
from __future__ import annotations

import sys
import unittest
from datetime import date, timedelta
from pathlib import Path

import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parent))

import pipeline  # noqa: E402
from config import FEATURES, INTERNAL_TOKEN  # noqa: E402
from iforest import IsolationForest, Standardizer, precision_recall_f1  # noqa: E402


def weekly_frame(weeks: int = 60, seed: int = 7) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    start = date(2025, 1, 6)
    rows = []
    for index in range(weeks):
        patient_days = float(rng.uniform(110, 180))
        positive = int(rng.integers(0, 4))
        rows.append({
            "week_start": (start + timedelta(weeks=index)).isoformat(),
            "positive_cultures": positive,
            "alerts": int(rng.integers(1, 12)),
            "surveillance_events": int(rng.integers(1, 10)),
            "patient_days": patient_days,
            "central_line_days": round(patient_days * 0.25, 2),
            "rate_per_1000": round(positive / patient_days * 1000, 3),
            "outbreak_label": 0,
        })
    # One obvious spike week so the model has something to find.
    if weeks > 46:
        rows[45]["positive_cultures"] = 40
        rows[45]["rate_per_1000"] = round(40 / rows[45]["patient_days"] * 1000, 3)
        rows[45]["outbreak_label"] = 1
    return pd.DataFrame(rows)


class TestIsolationForest(unittest.TestCase):
    def setUp(self) -> None:
        rng = np.random.default_rng(3)
        normal = rng.normal(size=(200, 4))
        self.outliers = np.array([[7.0, 7.0, 7.0, 7.0], [6.5, -7.0, 6.0, -6.0]])
        self.normal = normal
        self.scaler = Standardizer().fit(normal)
        self.model = IsolationForest(n_estimators=80, sample_size=64,
                                     contamination=0.05, random_state=11)
        self.model.fit(self.scaler.transform(normal))

    def test_outliers_score_higher_than_normal_points(self):
        normal_scores = self.model._raw_scores(self.scaler.transform(self.normal))
        outlier_scores = self.model._raw_scores(self.scaler.transform(self.outliers))
        self.assertTrue(outlier_scores.min() > normal_scores.mean())

    def test_outliers_are_flagged(self):
        decisions = self.model.decision_function(self.scaler.transform(self.outliers))
        self.assertTrue(np.all(decisions < 0))

    def test_training_is_deterministic_for_a_fixed_seed(self):
        repeat = IsolationForest(n_estimators=80, sample_size=64,
                                 contamination=0.05, random_state=11)
        repeat.fit(self.scaler.transform(self.normal))
        first = self.model._raw_scores(self.scaler.transform(self.outliers))
        second = repeat._raw_scores(self.scaler.transform(self.outliers))
        np.testing.assert_allclose(first, second)

    def test_threshold_flags_about_the_contamination_share(self):
        decisions = self.model.decision_function(self.scaler.transform(self.normal))
        share = float((decisions < 0).mean())
        self.assertGreater(share, 0.0)
        self.assertLess(share, 0.15)

    def test_scaler_does_not_divide_by_zero(self):
        flat = np.ones((5, 3))
        scaler = Standardizer().fit(flat)
        scaled = scaler.transform(flat)
        self.assertFalse(np.isnan(scaled).any())


class TestMetrics(unittest.TestCase):
    def test_precision_recall_f1(self):
        labels = np.array([1, 1, 1, 0, 0, 0])
        predicted = np.array([1, 1, 0, 1, 0, 0])
        precision, recall, f1 = precision_recall_f1(labels, predicted)
        self.assertAlmostEqual(precision, 2 / 3, places=6)
        self.assertAlmostEqual(recall, 2 / 3, places=6)
        self.assertAlmostEqual(f1, 2 / 3, places=6)

    def test_metrics_without_true_positives_are_zero(self):
        precision, recall, f1 = precision_recall_f1(np.array([1, 0]), np.array([0, 0]))
        self.assertEqual(precision, 0.0)
        self.assertEqual(recall, 0.0)
        self.assertEqual(f1, 0.0)


class TestPreprocessing(unittest.TestCase):
    def test_validation_passes_on_generated_data(self):
        report = pipeline.validate(weekly_frame())
        self.assertTrue(report["passed"])
        self.assertEqual(report["duplicate_weeks"], 0)

    def test_validation_catches_duplicate_and_negative_rows(self):
        frame = weekly_frame(10)
        frame.loc[3, "week_start"] = frame.loc[2, "week_start"]
        frame.loc[4, "positive_cultures"] = -1
        report = pipeline.validate(frame)
        self.assertFalse(report["passed"])
        self.assertEqual(report["duplicate_weeks"], 1)
        self.assertGreaterEqual(report["negative_values"], 1)

    def test_missing_denominator_never_creates_a_rate(self):
        frame = weekly_frame(12)
        frame.loc[5, "patient_days"] = None
        frame.loc[5, "rate_per_1000"] = None
        checked = pipeline._series_to_frame(frame.to_dict("records"))
        self.assertTrue(pd.isna(checked.loc[5, "rate_per_1000"]))
        data = pipeline.engineer_features(frame)
        self.assertFalse(data[FEATURES].isna().any().any())

    def test_zero_patient_days_does_not_divide_by_zero(self):
        frame = weekly_frame(12)
        frame.loc[2, "patient_days"] = 0
        data = pipeline.engineer_features(frame)
        self.assertTrue(np.isfinite(data["rate_per_1000"]).all())

    def test_duplicate_columns_do_not_crash(self):
        frame = weekly_frame(12).drop(columns=["outbreak_label"])
        data = pipeline.engineer_features(frame)
        self.assertEqual(len(data), 12)


class TestDetectContract(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        frame = weekly_frame()
        data = pipeline.engineer_features(frame)
        matrix = data[FEATURES].astype(float).values
        scaler = Standardizer().fit(matrix)
        model = IsolationForest(n_estimators=100, sample_size=64,
                                contamination=0.07, random_state=5)
        model.fit(scaler.transform(matrix))
        decisions = model.decision_function(scaler.transform(matrix))
        cls.bundle = {
            "model": model,
            "scaler": scaler,
            "bounds": (float(decisions.min()), float(decisions.max())),
            "features": FEATURES,
            "metadata": {"version": "test"},
        }
        cls.series = [
            {
                "week_start": row["week_start"],
                "positive_cultures": int(row["positive_cultures"]),
                "alerts": int(row["alerts"]),
                "surveillance_events": int(row["surveillance_events"]),
                "patient_days": float(row["patient_days"]),
                "central_line_days": float(row["central_line_days"]),
                "positive_culture_rate_per_1000": float(row["rate_per_1000"]),
            }
            for _, row in frame.iterrows()
        ]

    def test_one_result_per_week(self):
        results = pipeline.detect(self.bundle, self.series, "positive_culture_rate_per_1000")
        self.assertEqual(len(results), len(self.series))

    def test_result_fields_and_ranges(self):
        results = pipeline.detect(self.bundle, self.series, "positive_culture_rate_per_1000")
        for result in results:
            self.assertGreaterEqual(result["score"], 0.0)
            self.assertLessEqual(result["score"], 1.0)
            self.assertIn(result["priority"], {"low", "medium", "high"})
            self.assertEqual(len(result["contributors"]), 3)
            self.assertIn("not a diagnosis", result["limitations"].lower())
            self.assertIn("week of", result["explanation"].lower())

    def test_spike_week_is_flagged(self):
        results = pipeline.detect(self.bundle, self.series, "positive_culture_rate_per_1000")
        spike = results[45]
        self.assertTrue(spike["is_anomaly"], "the injected spike week should be flagged")
        self.assertEqual(spike["priority"], "high")

    def test_empty_series_returns_nothing(self):
        self.assertEqual(pipeline.detect(self.bundle, [], "rate"), [])

    def test_missing_denominator_is_reported_not_invented(self):
        series = [dict(item) for item in self.series]
        series[10]["patient_days"] = None
        series[10]["positive_culture_rate_per_1000"] = None
        results = pipeline.detect(self.bundle, series, "rate")
        self.assertIsNone(results[10]["value"])
        self.assertIn("not available", results[10]["explanation"])


class TestServiceHandlers(unittest.TestCase):
    """Call the FastAPI handlers directly with their request models."""

    @classmethod
    def setUpClass(cls) -> None:
        import app as service
        cls.service = service

    def test_token_check_rejects_a_bad_token(self):
        with self.assertRaises(Exception):
            self.service.check_token("wrong")

    def test_trends_needs_eight_weeks(self):
        series = [{"week_start": f"2026-01-{index + 1:02d}", "positive_cultures": 1,
                   "patient_days": 100} for index in range(4)]
        request = self.service.TrendRequest(series=series)
        with self.assertRaises(Exception):
            self.service.trends(request, x_internal_token=INTERNAL_TOKEN)

    def test_trends_reports_a_rising_rate(self):
        series = []
        for index in range(8):
            series.append({
                "week_start": f"2026-0{1 + index // 4}-{1 + index % 4:02d}",
                "positive_cultures": 2 if index < 4 else 8,
                "patient_days": 100,
            })
        result = self.service.trends(self.service.TrendRequest(series=series),
                                     x_internal_token=INTERNAL_TOKEN)
        self.assertEqual(result["direction"], "increased")
        self.assertGreater(result["change_percent"], 0)
        self.assertIn("limitations", result)

    def test_summarize_flags_empty_findings_and_open_actions(self):
        request = self.service.SummarizeRequest(
            investigation={"id": 1, "title": "Cluster", "investigation_code": "INV-1",
                           "status": "open", "findings": ""},
            actions=[{"description": "Audit line care", "status": "open"}],
        )
        result = self.service.summarize(request, x_internal_token=INTERNAL_TOKEN)
        self.assertTrue(any("Findings are empty" in gap for gap in result["gaps"]))
        self.assertTrue(any("still open" in gap for gap in result["gaps"]))
        self.assertIn("needs review", result["note"].lower())


if __name__ == "__main__":
    unittest.main(verbosity=2)
