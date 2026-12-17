"""
Isolation Forest in NumPy.

The machine that runs this demo blocks some scikit-learn compiled extensions, so
this module implements the same algorithm with NumPy only. It follows the method
in Liu, Ting and Zhou (2008): random isolation trees, average path length and an
anomaly score of 2^(-E[h(x)]/c(n)).
"""
from __future__ import annotations

from dataclasses import dataclass

import numpy as np

EULER = 0.5772156649015329


def _average_path(n: int) -> float:
    if n <= 1:
        return 0.0
    if n == 2:
        return 1.0
    return 2.0 * (np.log(n - 1) + EULER) - 2.0 * (n - 1) / n


@dataclass
class Node:
    feature: int = -1
    threshold: float = 0.0
    left: "Node | None" = None
    right: "Node | None" = None
    size: int = 0
    leaf_depth: int = 0

    @property
    def is_leaf(self) -> bool:
        return self.left is None or self.right is None


class Standardizer:
    def __init__(self) -> None:
        self.mean: np.ndarray | None = None
        self.std: np.ndarray | None = None

    def fit(self, matrix: np.ndarray) -> "Standardizer":
        self.mean = matrix.mean(axis=0)
        self.std = matrix.std(axis=0)
        self.std[self.std < 1e-9] = 1.0
        return self

    def transform(self, matrix: np.ndarray) -> np.ndarray:
        assert self.mean is not None and self.std is not None
        return (matrix - self.mean) / self.std


class IsolationForest:
    def __init__(self, n_estimators: int = 200, sample_size: int = 256,
                 contamination: float = 0.07, random_state: int = 42) -> None:
        self.n_estimators = n_estimators
        self.sample_size = sample_size
        self.contamination = contamination
        self.random_state = random_state
        self.trees: list[Node] = []
        self.threshold: float = 0.0
        self._sample_size_used: int = 0

    def fit(self, matrix: np.ndarray) -> "IsolationForest":
        rng = np.random.default_rng(self.random_state)
        self.rng = rng
        rows = matrix.shape[0]
        sample = min(self.sample_size, rows)
        self._sample_size_used = sample
        height_limit = max(1, int(np.ceil(np.log2(max(2, sample)))))
        self.trees = []
        for _ in range(self.n_estimators):
            index = rng.choice(rows, size=sample, replace=False)
            self.trees.append(self._build(matrix[index], 0, height_limit))
        scores = self._raw_scores(matrix)
        self.threshold = float(np.quantile(scores, 1.0 - self.contamination))
        return self

    def _build(self, matrix: np.ndarray, depth: int, limit: int) -> Node:
        if depth >= limit or matrix.shape[0] <= 1:
            return Node(size=matrix.shape[0], leaf_depth=depth)
        features = matrix.shape[1]
        feature = int(self.rng.integers(features))
        column = matrix[:, feature]
        low, high = float(column.min()), float(column.max())
        if high - low < 1e-12:
            return Node(size=matrix.shape[0], leaf_depth=depth)
        threshold = float(self.rng.uniform(low, high))
        mask = column < threshold
        if mask.all() or not mask.any():
            return Node(size=matrix.shape[0], leaf_depth=depth)
        return Node(
            feature=feature,
            threshold=threshold,
            left=self._build(matrix[mask], depth + 1, limit),
            right=self._build(matrix[~mask], depth + 1, limit),
            size=matrix.shape[0],
            leaf_depth=depth,
        )

    def _path(self, point: np.ndarray, node: Node, depth: int = 0) -> float:
        while not node.is_leaf:
            if point[node.feature] < node.threshold:
                node = node.left  # type: ignore[assignment]
            else:
                node = node.right  # type: ignore[assignment]
            depth += 1
        return depth + _average_path(node.size)

    def _raw_scores(self, matrix: np.ndarray) -> np.ndarray:
        normalizer = _average_path(self._sample_size_used) or 1.0
        scores = np.zeros(matrix.shape[0], dtype=float)
        for index, point in enumerate(matrix):
            mean_path = float(np.mean([self._path(point, tree) for tree in self.trees]))
            scores[index] = 2.0 ** (-mean_path / normalizer)
        return scores

    def decision_function(self, matrix: np.ndarray) -> np.ndarray:
        """Matches the scikit-learn convention: negative values are anomalous."""
        return self.threshold - self._raw_scores(matrix)

def precision_recall_f1(labels: np.ndarray, predicted: np.ndarray) -> tuple[float, float, float]:
    true_positive = int(np.sum((labels == 1) & (predicted == 1)))
    false_positive = int(np.sum((labels == 0) & (predicted == 1)))
    false_negative = int(np.sum((labels == 1) & (predicted == 0)))
    precision = true_positive / (true_positive + false_positive) if true_positive + false_positive else 0.0
    recall = true_positive / (true_positive + false_negative) if true_positive + false_negative else 0.0
    f1 = 2 * precision * recall / (precision + recall) if precision + recall else 0.0
    return precision, recall, f1
