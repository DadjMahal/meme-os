#!/usr/bin/env python3
"""Task queue for the assistant: what to do next, and one-line bookkeeping.

  python3 scripts/queue.py next               # the next open task, or QUEUE EMPTY
  python3 scripts/queue.py set F-103 done "reports/sprint-03/screens/market-radar.png"
  python3 scripts/queue.py status             # counts and every task that is not closed
  python3 scripts/queue.py can-stop           # exit 0 only when nothing is open

Order: docs/tasks/QUEUE-S03.txt (one task ID per line, `#` starts a comment; --queue picks another file).
Status: the task's row in docs/tasks/HANDOFF.md, the last such row in the file. No row = "not started".
`next` returns the first task in queue order that is open: "not started", or "partial" whose proof does not
start with "parked". Closed = done, superseded, blocked, or a parked partial.
"""
import argparse
import pathlib
import re
import sys

ID = r"(?:AN|PJ|[ADFIPRSW])-\d{3}[a-z]?"
ROW = re.compile(r"^\| (" + ID + r") \| ([^|]*) \| (.*) \|\s*$")
STATUSES = ("not started", "partial", "done", "blocked", "superseded")
SECTION = re.compile(r"^## \[ПОМІЧНИК\] Sprint \d\d\b")


def read_queue(path):
    out = []
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.split("#", 1)[0].strip()
        if line and line not in out:
            out.append(line)
    return out


def rows(handoff_text):
    """{task: (line index, status, proof)} - the last row for a task wins."""
    found = {}
    for i, line in enumerate(handoff_text.splitlines()):
        m = ROW.match(line)
        if m:
            found[m.group(1)] = (i, m.group(2).strip().strip("`").lower(), m.group(3).strip())
    return found


def titles(*texts):
    out = {}
    for text in texts:
        for tid, title in re.findall(r"^### (" + ID + r") — ([^\n]*)", text, re.M):
            out.setdefault(tid, title)
    return out


def pick_next(queue, found):
    for tid in queue:
        _, status, proof = found.get(tid, (0, "not started", ""))
        if status == "not started" or (status == "partial" and not proof.lower().startswith("parked")):
            return tid
    return None


def set_status(handoff_text, tid, status, proof):
    if status not in STATUSES:
        raise ValueError(f"status must be one of {STATUSES}")
    if not re.fullmatch(ID, tid):
        raise ValueError(f"not a task ID: {tid}")
    proof = " ".join(proof.replace("|", "/").split()) or "-"
    lines = handoff_text.splitlines()
    new = f"| {tid} | {status} | {proof} |"
    found = rows(handoff_text)
    if tid in found:
        lines[found[tid][0]] = new
    else:
        starts = [i for i, line in enumerate(lines) if SECTION.match(line)]
        if not starts:
            raise ValueError("HANDOFF.md has no '## [ПОМІЧНИК] Sprint NN' section to add the row to")
        end = next((i for i in range(starts[-1] + 1, len(lines)) if lines[i].startswith("## ")), len(lines))
        last = max((i for i in range(starts[-1], end) if ROW.match(lines[i])), default=None)
        if last is None:
            raise ValueError("the newest assistant section has no task table")
        lines.insert(last + 1, new)
    return "\n".join(lines) + ("\n" if handoff_text.endswith("\n") else "")


def main(argv=None, root=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--queue", default="docs/tasks/QUEUE-S03.txt")
    sub = ap.add_subparsers(dest="cmd", required=True)
    sub.add_parser("next")
    sub.add_parser("status")
    sub.add_parser("can-stop")
    sp = sub.add_parser("set")
    sp.add_argument("task")
    sp.add_argument("status", choices=STATUSES)
    sp.add_argument("proof")
    args = ap.parse_args(argv)

    root = pathlib.Path(root) if root else pathlib.Path(__file__).resolve().parents[1]
    handoff = root / "docs/tasks/HANDOFF.md"
    text = handoff.read_text(encoding="utf-8")
    queue = read_queue(root / args.queue)
    docs = [root / "docs/tasks/BACKLOG.md"] + sorted((root / "docs/tasks").glob("SPRINT-[0-9][0-9].md"))
    name = titles(*[p.read_text(encoding="utf-8") for p in docs if p.exists()])

    if args.cmd == "set":
        try:
            handoff.write_text(set_status(text, args.task, args.status, args.proof), encoding="utf-8")
        except ValueError as e:
            print(f"ERROR {e}")
            return 2
        text = handoff.read_text(encoding="utf-8")
        nxt = pick_next(queue, rows(text))
        print(f"{args.task} -> {args.status}. " + (f"NEXT {nxt} — {name.get(nxt, '')}" if nxt else "QUEUE EMPTY"))
        return 0

    found = rows(text)
    nxt = pick_next(queue, found)
    if args.cmd == "next":
        print(f"NEXT {nxt} — {name.get(nxt, '')}" if nxt else "QUEUE EMPTY")
        return 0
    if args.cmd == "can-stop":
        print("YES — the queue is empty" if nxt is None else f"NO — keep working. NEXT {nxt} — {name.get(nxt, '')}")
        return 0 if nxt is None else 1

    counts = {s: 0 for s in STATUSES}
    for tid in queue:
        counts[found.get(tid, (0, "not started", ""))[1] if found.get(tid, (0, "not started", ""))[1] in counts else "not started"] += 1
    print(f"{len(queue)} tasks: " + ", ".join(f"{n} {s}" for s, n in counts.items()))
    for tid in queue:
        _, status, proof = found.get(tid, (0, "not started", ""))
        if status in ("partial", "blocked"):
            print(f"  {tid} {status}: {proof}")
    print(f"NEXT {nxt} — {name.get(nxt, '')}" if nxt else "QUEUE EMPTY")
    return 0


if __name__ == "__main__":
    sys.exit(main())
