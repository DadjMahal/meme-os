"""Dataset references for research tasks (D-013).

A task carries `dataset_ref`, not the rows: a reference is small enough for the bus, and the worker reads
the file itself. Only two roots are allowed (the same rule sim-runner applies to its datasets), no absolute
paths and no `..`.
"""
import json
import os
from typing import Any, Dict, List

ALLOWED_ROOTS = ("contracts", "datasets", "services/research/data")


class DatasetError(Exception):
    """The reference is refused or unreadable. The message is safe to send back in a result."""


def repo_root() -> str:
    """The checkout that holds `contracts/`.

    An explicit `MEMEOS_DATASET_ROOT` (or `SIM_DATASET_ROOT`, which sim-runner already sets) wins. Otherwise
    the root is found by walking up from this file, so the worker behaves the same in the container (where the
    repo is mounted at /workspace) and on a developer machine.
    """
    for key in ("MEMEOS_DATASET_ROOT", "SIM_DATASET_ROOT"):
        if os.environ.get(key):
            return os.environ[key]

    here = os.path.dirname(os.path.abspath(__file__))
    while True:
        if os.path.isdir(os.path.join(here, "contracts")):
            return here
        parent = os.path.dirname(here)
        if parent == here:
            return "/workspace"
        here = parent


def resolve(dataset_ref: str, root: str = None) -> str:
    if not dataset_ref or dataset_ref.startswith("/") or ".." in dataset_ref.split("/"):
        raise DatasetError(f"dataset_ref refused: {dataset_ref!r}")
    if not any(dataset_ref == r or dataset_ref.startswith(r + "/") for r in ALLOWED_ROOTS):
        raise DatasetError(f"dataset_ref outside the allowed roots: {dataset_ref!r}")
    path = os.path.join(root or repo_root(), dataset_ref)
    if not os.path.isfile(path):
        raise DatasetError(f"dataset not available: {dataset_ref}")
    return path


def load_events(dataset_ref: str, root: str = None) -> List[Dict[str, Any]]:
    """Read a JSONL dataset of canonical MarketEvent v1 rows."""
    path = resolve(dataset_ref, root)
    events = []
    with open(path, "r", encoding="utf-8") as fh:
        for lineno, line in enumerate(fh, 1):
            line = line.strip()
            if not line:
                continue
            try:
                events.append(json.loads(line))
            except json.JSONDecodeError as e:
                raise DatasetError(f"dataset {dataset_ref} line {lineno} is not JSON: {e.msg}")
    if not events:
        raise DatasetError(f"dataset is empty: {dataset_ref}")
    return events
