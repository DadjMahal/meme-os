"""Task bookkeeping stays consistent: every task ID used in code, in the UI registry or in the
sprint documents is defined in docs/tasks/BACKLOG.md, and the documents the README points to exist."""
import json
import pathlib
import re
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[3]
TASK_ID = re.compile(r"\b(?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?\b")
BACKLOG = (ROOT / "docs/tasks/BACKLOG.md").read_text(encoding="utf-8")
DEFINED = set(re.findall(r"^### ((?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?) ", BACKLOG, re.M)) | set(re.findall(r"^\| ((?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?) \|", BACKLOG, re.M))
CODE_DIRS = ("apps", "services", "scripts", "docker", ".github")
CODE_FILES = ("Makefile", "docker-compose.yml", "contracts/nats/streams.json", "contracts/ui/v1/WIDGETS.md")
SKIP_DIRS = {"__pycache__", "vendor", "node_modules", "target", "storage", "tests"}


def code_references():
    files = [ROOT / f for f in CODE_FILES]
    for d in CODE_DIRS:
        files += [p for p in (ROOT / d).rglob("*") if p.is_file() and not SKIP_DIRS & set(p.relative_to(ROOT).parts)]
    refs = {}
    for p in files:
        if p.suffix in (".png", ".lock", ".jsonl", ".ico", ".woff2"):
            continue
        try:
            text = p.read_text(encoding="utf-8")
        except (UnicodeDecodeError, OSError):
            continue
        for tid in TASK_ID.findall(text):
            refs.setdefault(tid, p.relative_to(ROOT).as_posix())
    return refs


class TaskDocsTest(unittest.TestCase):
    def test_backlog_ids_are_unique(self):
        ids = re.findall(r"^### ((?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?) ", BACKLOG, re.M) + re.findall(r"^\| ((?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?) \|", BACKLOG, re.M)
        self.assertEqual(sorted(ids), sorted(set(ids)), "a task is defined twice")

    def test_every_task_referenced_in_code_is_in_the_backlog(self):
        missing = {tid: where for tid, where in code_references().items() if tid not in DEFINED}
        self.assertEqual(missing, {})

    def test_every_ui_resource_task_is_in_the_backlog(self):
        reg = json.loads((ROOT / "contracts/ui/v1/resources.json").read_text())
        missing = {k: r["task"] for k, r in reg["resources"].items() if r["task"] not in DEFINED}
        self.assertEqual(missing, {})

    def test_sprint_and_handoff_list_the_same_defined_tasks(self):
        sprint = (ROOT / "docs/tasks/SPRINT-01.md").read_text(encoding="utf-8")
        handoff = (ROOT / "docs/tasks/HANDOFF.md").read_text(encoding="utf-8")
        self.assertEqual(set(TASK_ID.findall(sprint)) - DEFINED, set())
        rows = [line for line in sprint.splitlines() if line.startswith("| **")]
        self.assertEqual(len(rows), 5, "blocks A-E")
        mandatory = set(TASK_ID.findall(" ".join(rows[:4])))
        reported = set(re.findall(r"^\| ((?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?) \|", handoff, re.M))
        self.assertEqual(mandatory, reported, "HANDOFF table must list exactly the mandatory sprint tasks")
        detailed = set(re.findall(r"^### ((?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?) ", BACKLOG, re.M))
        self.assertEqual(mandatory - detailed, set(), "every mandatory task needs full acceptance criteria")

    def test_documents_the_readme_points_to_exist(self):
        for rel in ("AGENTS.md", "VERSION", "docs/tasks/SPRINT-01.md", "docs/tasks/BACKLOG.md", "docs/tasks/HANDOFF.md",
                    "docs/architecture/ARCHITECTURE.md", "docs/architecture/DECISIONS.md", "ui-preview/index.html"):
            self.assertTrue((ROOT / rel).is_file(), rel)
        self.assertEqual((ROOT / "VERSION").read_text().strip(), "0.2.0")


if __name__ == "__main__":
    unittest.main()
