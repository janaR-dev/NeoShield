"""Train and evaluate the NeoShield anomaly model. This is the reproducible pipeline entry point.

Usage:
    python train.py --generate        # regenerate the synthetic dataset, then train
    python train.py                   # train on the existing dataset
"""
from __future__ import annotations

import argparse
import json
import subprocess
import sys
from pathlib import Path

import pipeline
from config import DATASET_PATH


def main() -> int:
    parser = argparse.ArgumentParser(description="Train the NeoShield Isolation Forest anomaly model.")
    parser.add_argument("--generate", action="store_true", help="Regenerate the synthetic weekly dataset first.")
    parser.add_argument("--weeks", type=int, default=312)
    parser.add_argument("--contamination", type=float, default=0.07)
    args = parser.parse_args()

    if args.generate or not DATASET_PATH.exists():
        script = Path(__file__).resolve().parent / "data" / "generate_synthetic.py"
        subprocess.run([sys.executable, str(script), "--weeks", str(args.weeks)], check=True)

    metadata = pipeline.train(contamination=args.contamination)
    print(json.dumps(metadata, indent=2))
    print("\nModel saved to ai/models/isolation_forest.pkl")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
