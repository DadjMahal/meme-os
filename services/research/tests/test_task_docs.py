"""Task bookkeeping stays consistent: every task ID used in code, in the UI registry or in the
sprint documents is defined in docs/tasks/BACKLOG.md, every sprint task has acceptance criteria and an
explicit status row in HANDOFF, and the documents the README points to exist."""
import json
import pathlib
import re
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[3]
ID = r"(?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?"
TASK_ID = re.compile(r"\b" + ID + r"\b")
HEAD = re.compile(r"^### (" + ID + r") ", re.M)
ROW = re.compile(r"^\| (" + ID + r") \|", re.M)
BACKLOG = (ROOT / "docs/tasks/BACKLOG.md").read_text(encoding="utf-8")
HANDOFF = (ROOT / "docs/tasks/HANDOFF.md").read_text(encoding="utf-8")
DETAILED = set(HEAD.findall(BACKLOG))
DEFINED = DETAILED | set(ROW.findall(BACKLOG))
SPRINTS = {p.stem[-2:]: p.read_text(encoding="utf-8") for p in sorted((ROOT / "docs/tasks").glob("SPRINT-[0-9][0-9].md"))}
CODE_DIRS = ("apps", "services", "scripts", "docker", ".github")
CODE_FILES = ("Makefile", "docker-compose.yml", "contracts/nats/streams.json", "contracts/ui/v1/WIDGETS.md")
SKIP_DIRS = {"__pycache__", "vendor", "node_modules", "target", "storage", "tests"}


def code_references():
    files = [ROOT / f for f in CODE_FILES]
    for d in CODE_DIRS:
        files += [p for p in (ROOT / d).rglob("*") if p.is_file() and not SKIP_DIRS & set(p.relative_to(ROOT).parts)]
    refs = {}
    for p in files:
        if p.suffix in (".png", ".lock", ".jsonl", ".ico", ".woff2", ".zip"):
            continue
        try:
            text = p.read_text(encoding="utf-8")
        except (UnicodeDecodeError, OSError):
            continue
        for tid in TASK_ID.findall(text):
            refs.setdefault(tid, p.relative_to(ROOT).as_posix())
    return refs


def block_rows(text):
    return [line for line in text.splitlines() if line.startswith("| **")]


def handoff_sections():
    """{'01': the assistant's HANDOFF section for Sprint 01, ...} - a section runs until the next '## ' heading."""
    out = {}
    for part in re.split(r"^(?=## )", HANDOFF, flags=re.M):
        m = re.match(r"## \[ПОМІЧНИК\] Sprint (\d\d)\b", part)
        if m:
            out[m.group(1)] = out.get(m.group(1), "") + part
    return out


class TaskDocsTest(unittest.TestCase):
    def test_backlog_ids_are_unique(self):
        ids = HEAD.findall(BACKLOG) + ROW.findall(BACKLOG)
        self.assertEqual(sorted(ids), sorted(set(ids)), "a task is defined twice")

    def test_every_task_referenced_in_code_is_in_the_backlog(self):
        missing = {tid: where for tid, where in code_references().items() if tid not in DEFINED}
        self.assertEqual(missing, {})

    def test_every_ui_resource_task_is_in_the_backlog(self):
        reg = json.loads((ROOT / "contracts/ui/v1/resources.json").read_text())
        missing = {k: r["task"] for k, r in reg["resources"].items() if r["task"] not in DEFINED}
        self.assertEqual(missing, {})

    def test_every_sprint_mentions_only_defined_tasks(self):
        self.assertIn("01", SPRINTS)
        for nn, text in SPRINTS.items():
            self.assertEqual(set(TASK_ID.findall(text)) - DEFINED, set(), f"SPRINT-{nn}.md")

    def test_sprint_01_and_its_handoff_list_the_same_tasks(self):
        rows = block_rows(SPRINTS["01"])
        self.assertEqual(len(rows), 5, "blocks A-E")
        mandatory = set(TASK_ID.findall(" ".join(rows[:4])))
        section = handoff_sections().get("01")
        self.assertIsNotNone(section, "HANDOFF has no assistant section for Sprint 01")
        self.assertEqual(mandatory, set(ROW.findall(section)), "HANDOFF table must list exactly the mandatory sprint tasks")
        self.assertEqual(mandatory - DETAILED, set(), "every mandatory task needs full acceptance criteria")

    def test_later_sprints_every_task_has_criteria_and_a_status_row(self):
        sections = handoff_sections()
        for nn, text in SPRINTS.items():
            if nn == "01":
                continue
            rows = block_rows(text)
            self.assertTrue(rows, f"SPRINT-{nn}.md has no block table")
            tasks = set(TASK_ID.findall(" ".join(rows)))
            described = set(HEAD.findall(text)) | set(ROW.findall(text))
            self.assertEqual(tasks - described, set(), f"SPRINT-{nn}.md: task without acceptance criteria")
            self.assertEqual(described - tasks, set(), f"SPRINT-{nn}.md: task described but in no block")
            if nn in sections:  # the assistant has started reporting this sprint
                reported = set(ROW.findall(sections[nn]))
                self.assertEqual(tasks - reported, set(), f"HANDOFF Sprint {nn}: every sprint task needs an explicit status row")
                self.assertEqual(reported - DEFINED, set(), f"HANDOFF Sprint {nn}: unknown task")

    def test_documents_the_readme_points_to_exist(self):
        for rel in ("AGENTS.md", "VERSION", "docs/tasks/SPRINT-01.md", "docs/tasks/SPRINT-02.md", "docs/tasks/BACKLOG.md",
                    "docs/tasks/HANDOFF.md", "docs/architecture/ARCHITECTURE.md", "docs/architecture/DECISIONS.md",
                    "docs/architecture/DECISIONS-S02.md", "ui-preview/index.html"):
            self.assertTrue((ROOT / rel).is_file(), rel)
        self.assertEqual((ROOT / "VERSION").read_text().strip(), "0.2.0")


if __name__ == "__main__":
    unittest.main()
