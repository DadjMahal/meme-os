#!/usr/bin/env python3
"""One-time setup for Sprint 04 (patch 006). Idempotent: run it as often as you like.

Appends the Sprint 04 task list to BACKLOG.md and the Sprint 04 status table to HANDOFF.md, so that
`bash scripts/q4 next` and the task-document tests work. Both source files stay in the tree as the record
of what the lead sent.
"""
import pathlib
import sys

PAIRS = (("docs/tasks/BACKLOG-S04.md", "docs/tasks/BACKLOG.md", "## Sprint 04 ("),
         ("docs/tasks/HANDOFF-S04-SECTION.md", "docs/tasks/HANDOFF.md", "## [ПОМІЧНИК] Sprint 04"))


def main(root=None) -> int:
    root = pathlib.Path(root) if root else pathlib.Path(__file__).resolve().parents[1]
    for src, dst, marker in PAIRS:
        target = root / dst
        text = target.read_text(encoding="utf-8")
        if marker in text:
            print(f"same     {dst}")
            continue
        target.write_text(text.rstrip("\n") + "\n" + (root / src).read_text(encoding="utf-8"), encoding="utf-8")
        print(f"appended {dst}")
    print('next: bash scripts/q4 next')
    return 0


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:2]))
