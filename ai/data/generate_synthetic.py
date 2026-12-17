"""
Synthetic weekly NICU surveillance dataset.

This generator creates an explicitly SYNTHETIC dataset for training and
evaluation. It is not hospital data. It models a stable baseline with weekly
noise, seasonality and a small set of injected "outbreak" weeks that carry
labels so the anomaly model can be evaluated.

Run: python data/generate_synthetic.py [--weeks 312]
"""
from __future__ import annotations

import argparse
import csv
import math
import random
from datetime import date, timedelta
from pathlib import Path

FEATURES = ["positive_cultures", "alerts", "surveillance_events", "patient_days",
            "central_line_days", "rate_per_1000"]


def generate(weeks: int = 312, seed: int = 42) -> list[dict]:
    rng = random.Random(seed)
    start = date.today() - timedelta(weeks=weeks)
    rows: list[dict] = []
    outbreak_weeks = set()
    # Inject outbreak windows with 1-3 weeks each. Some windows are placed in the
    # recent quarter so the held-out test period contains labelled events.
    for _ in range(12):
        beginning = rng.randrange(12, weeks - 4)
        for offset in range(rng.choice([1, 2, 3])):
            outbreak_weeks.add(beginning + offset)
    for recent_start in (weeks - 26, weeks - 18, weeks - 11):
        for offset in range(2):
            outbreak_weeks.add(recent_start + offset)

    admissions_base = 22.0
    for index in range(weeks):
        week_start = start + timedelta(weeks=index)
        season = 1.0 + 0.15 * math.sin(2 * math.pi * index / 26)
        admissions = max(8.0, rng.gauss(admissions_base * season, 2.5))
        patient_days = admissions * rng.uniform(5.5, 7.5)
        central_line_days = patient_days * rng.uniform(0.18, 0.34)
        baseline_rate = 4.2 + rng.gauss(0, 0.45)
        if index in outbreak_weeks:
            baseline_rate *= rng.uniform(2.4, 4.2)
        positive = max(0.0, baseline_rate * patient_days / 1000)
        positives = int(round(positive + rng.gauss(0, 0.4)))
        if positives < 0:
            positives = 0
        alerts = int(round(positives * rng.uniform(1.8, 3.4) + rng.gauss(2, 1.5)))
        events = int(round(alerts * rng.uniform(0.7, 1.15)))
        # Simulate missing denominators in about 3% of weeks.
        missing = rng.random() < 0.03
        rows.append({
            "week_start": week_start.isoformat(),
            "positive_cultures": positives,
            "alerts": max(0, alerts),
            "surveillance_events": max(0, events),
            "patient_days": None if missing else round(patient_days, 2),
            "central_line_days": None if missing else round(central_line_days, 2),
            "rate_per_1000": None if missing or patient_days <= 0 else round(positives / patient_days * 1000, 3),
            "outbreak_label": 1 if index in outbreak_weeks else 0,
            "data_source": "synthetic",
        })
    return rows


def write_csv(rows: list[dict], path: Path) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(rows[0].keys()))
        writer.writeheader()
        writer.writerows(rows)


def main() -> None:
    parser = argparse.ArgumentParser(description="Generate the synthetic surveillance dataset.")
    parser.add_argument("--weeks", type=int, default=312)
    parser.add_argument("--out", type=Path, default=Path(__file__).resolve().parent / "synthetic_weekly_surveillance.csv")
    args = parser.parse_args()
    rows = generate(weeks=args.weeks)
    write_csv(rows, args.out)
    positives = sum(r["outbreak_label"] for r in rows)
    print(f"Wrote {len(rows)} synthetic weeks to {args.out} ({positives} labelled outbreak weeks).")


if __name__ == "__main__":
    main()
