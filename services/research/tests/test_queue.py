"""scripts/queue.py: the order of work and the one-line bookkeeping the assistant uses instead of editing HANDOFF by hand."""
import contextlib
import importlib.util
import io
import pathlib
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[3]
spec = importlib.util.spec_from_file_location("queue_tool", ROOT / "scripts/queue.py")
queue_tool = importlib.util.module_from_spec(spec)
spec.loader.exec_module(queue_tool)

HANDOFF = """# HANDOFF

## [ПОМІЧНИК] Sprint 02 — 2026-12-08

| Задача | Статус | Доказ |
|---|---|---|
| S-010 | not started | - |
| W-030 | done | log |

## [ПОМІЧНИК] Sprint 03 — 2026-12-09

| Задача | Статус | Доказ |
|---|---|---|
| F-102 | done | os.png |
| F-103 | not started | черга |
| F-116 | partial | 2 of 15 |
| R-034 | blocked | W-035 |

## Далі
"""
BACKLOG = "### F-103 — Market Radar\ntext\n### F-104 — Token Research\n### F-116 — Gallery\n### S-010 — Synth\n"
QUEUE = "# order\nF-102\nF-103\nF-104  # no row yet\nF-116\nR-034\nS-010\n"


class QueueTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = pathlib.Path(self.tmp.name)
        (self.root / "docs/tasks").mkdir(parents=True)
        (self.root / "docs/tasks/HANDOFF.md").write_text(HANDOFF, encoding="utf-8")
        (self.root / "docs/tasks/BACKLOG.md").write_text(BACKLOG, encoding="utf-8")
        (self.root / "docs/tasks/QUEUE-S03.txt").write_text(QUEUE, encoding="utf-8")

    def tearDown(self):
        self.tmp.cleanup()

    def run_tool(self, *argv):
        buf = io.StringIO()
        with contextlib.redirect_stdout(buf):
            code = queue_tool.main(list(argv), root=self.root)
        return code, buf.getvalue()

    def handoff(self):
        return (self.root / "docs/tasks/HANDOFF.md").read_text(encoding="utf-8")

    def test_next_follows_the_queue_order_and_skips_closed_tasks(self):
        self.assertEqual(self.run_tool("next"), (0, "NEXT F-103 — Market Radar\n"))
        self.run_tool("set", "F-103", "done", "screens/market-radar.png")
        self.assertIn("NEXT F-104", self.run_tool("next")[1])  # a task without a row is not started
        self.run_tool("set", "F-104", "done", "screens/tokens.png")
        self.assertIn("NEXT F-116", self.run_tool("next")[1])  # an unfinished partial keeps its place in the order
        self.run_tool("set", "F-116", "partial", "parked: edge proxy answers 502")
        self.assertIn("NEXT S-010", self.run_tool("next")[1])  # blocked R-034 is skipped; older sections count too
        self.run_tool("set", "S-010", "blocked", "needs a decision")
        self.assertEqual(self.run_tool("next"), (0, "QUEUE EMPTY\n"))

    def test_can_stop_is_an_exit_code(self):
        code, out = self.run_tool("can-stop")
        self.assertEqual(code, 1)
        self.assertIn("NO — keep working. NEXT F-103", out)
        for tid in ("F-103", "F-104", "S-010", "F-116"):
            self.run_tool("set", tid, "done", "x")
        self.assertEqual(self.run_tool("can-stop")[0], 0)

    def test_set_rewrites_the_row_in_place_and_keeps_the_table_format(self):
        self.run_tool("set", "F-103", "done", "a | b\n c")
        text = self.handoff()
        self.assertIn("| F-103 | done | a / b c |", text)
        self.assertEqual(text.count("| F-103 |"), 1)
        self.assertTrue(text.index("| F-102 |") < text.index("| F-103 |") < text.index("| F-116 |"))
        self.assertTrue(text.endswith("## Далі\n"))

    def test_set_adds_a_missing_row_to_the_newest_section(self):
        self.run_tool("set", "F-104", "partial", "half")
        text = self.handoff()
        self.assertTrue(text.index("| R-034 |") < text.index("| F-104 | partial | half |") < text.index("## Далі"))

    def test_bad_input_changes_nothing(self):
        before = self.handoff()
        self.assertEqual(self.run_tool("set", "nonsense", "done", "x")[0], 2)
        with self.assertRaises(SystemExit), contextlib.redirect_stderr(io.StringIO()):
            queue_tool.main(["set", "F-103", "finished", "x"], root=self.root)
        self.assertEqual(self.handoff(), before)

    def test_status_lists_parked_and_blocked(self):
        out = self.run_tool("status")[1]
        self.assertIn("6 tasks: 3 not started, 1 partial, 1 done, 1 blocked, 0 superseded", out)
        self.assertIn("F-116 partial: 2 of 15", out)
        self.assertIn("R-034 blocked: W-035", out)

    def test_the_shipped_queue_names_only_backlog_tasks(self):
        backlog = (ROOT / "docs/tasks/BACKLOG.md").read_text(encoding="utf-8")
        defined = set(queue_tool.titles(backlog)) | set(queue_tool.re.findall(r"^\| (" + queue_tool.ID + r") \|", backlog, queue_tool.re.M))
        queue = queue_tool.read_queue(ROOT / "docs/tasks/QUEUE-S03.txt")
        self.assertGreater(len(queue), 20)
        self.assertEqual([t for t in queue if t not in defined], [])
        self.assertEqual(queue[:3], ["F-103", "F-104", "F-105"])
