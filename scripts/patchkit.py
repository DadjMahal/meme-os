#!/usr/bin/env python3
"""Archive-based hand-off between the lead and the coding assistant (ADR-0002). Python stdlib only.

    python3 scripts/patchkit.py apply  ../meme-os-patch-003-YYYYMMDD.zip [--dry-run]
    python3 scripts/patchkit.py return --id 003          # -> ../meme-os-return-003-YYYYMMDD.zip for the lead
    python3 scripts/patchkit.py full   --version 0.3.0   # lead: full snapshot
    python3 scripts/patchkit.py build  --id 003 --base ../previous-full-or-return.zip   # lead: patch

A patch never silently overwrites local work. For every file the manifest carries the hash of the
version the lead started from (base_sha256):
    local == incoming            -> same       (nothing to do)
    local missing                -> added
    local == base                -> updated    (you did not touch it; safe overwrite)
    anything else                -> CONFLICT   (your file is kept; the lead's version is written next to
                                               it as <file>.incoming-<id> - merge by hand, see AGENTS.md)
"""
import argparse
import datetime
import hashlib
import json
import pathlib
import re
import subprocess
import sys
import zipfile

PREFIX = "meme-os/"
MANIFEST = "docs/process/patches/PATCH-{id}.json"
EXCLUDE_DIRS = {".git", "vendor", "node_modules", "target", "__pycache__", ".venv", ".idea", ".vscode"}
EXCLUDE_PREFIXES = ("apps/web/storage/", "apps/web/public/build/", "apps/web/bootstrap/cache/", "data/local/")
SECRET = re.compile(r"(^|/)\.env($|\.(?!example$))|\.(pem|key|p12)$|keypair.*\.json$|(^|/)id\.json$|(^|/)(secrets|wallets)/")
SKIP = re.compile(r"\.pyc$|\.incoming-\w+$|(^|/)\.DS_Store$|\.phpunit\.result\.cache$")


def sha(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def tree_files(root: pathlib.Path):
    """Relative posix paths of everything that may leave the machine. Secrets and build output never do."""
    out = []
    for p in sorted(root.rglob("*")):
        rel = p.relative_to(root).as_posix()
        if not p.is_file() or any(part in EXCLUDE_DIRS for part in p.relative_to(root).parts):
            continue
        if rel.startswith(EXCLUDE_PREFIXES) or SECRET.search(rel) or SKIP.search(rel):
            continue
        out.append(rel)
    return out


def write_zip(root: pathlib.Path, dest: pathlib.Path, files, extra=None) -> None:
    with zipfile.ZipFile(dest, "w", zipfile.ZIP_DEFLATED) as z:
        for rel in files:
            z.write(root / rel, PREFIX + rel)
        for rel, data in (extra or {}).items():
            z.writestr(PREFIX + rel, data)


def zip_hashes(path: pathlib.Path) -> dict:
    with zipfile.ZipFile(path) as z:
        return {n[len(PREFIX):]: sha(z.read(n)) for n in z.namelist() if n.startswith(PREFIX) and not n.endswith("/")}


def cmd_full(root, args) -> int:
    dest = root.parent / f"meme-os-v{args.version}-full-{args.date}.zip"
    files = tree_files(root)
    write_zip(root, dest, files)
    print(f"{dest}: {len(files)} files")
    return 0


def cmd_build(root, args) -> int:
    base = zip_hashes(pathlib.Path(args.base))
    manifest_rel = MANIFEST.format(id=args.id)
    files, entries = [], []
    for rel in tree_files(root):
        if rel == manifest_rel:
            continue
        digest = sha((root / rel).read_bytes())
        if base.get(rel) != digest:
            files.append(rel)
            entries.append({"path": rel, "sha256": digest, "base_sha256": base.get(rel)})
    current = set(tree_files(root))
    deleted = [{"path": rel, "base_sha256": h} for rel, h in sorted(base.items()) if rel not in current and not re.match(r"docs/process/patches/PATCH-\w+\.json$", rel)]
    manifest = {"patch": args.id, "created": args.date, "base": pathlib.Path(args.base).name, "files": entries, "deleted": deleted}
    text = json.dumps(manifest, indent=1) + "\n"
    (root / manifest_rel).parent.mkdir(parents=True, exist_ok=True)
    (root / manifest_rel).write_text(text, encoding="utf-8")
    dest = root.parent / f"meme-os-patch-{args.id}-{args.date}.zip"
    write_zip(root, dest, files, {manifest_rel: text})
    print(f"{dest}: {sum(e['base_sha256'] is None for e in entries)} new, {sum(e['base_sha256'] is not None for e in entries)} changed, {len(deleted)} deleted")
    return 0


def cmd_apply(root, args) -> int:
    with zipfile.ZipFile(args.zip) as z:
        names = [n for n in z.namelist() if re.fullmatch(re.escape(PREFIX) + r"docs/process/patches/PATCH-\w+\.json", n)]
        if len(names) != 1:
            print("not a patch archive (expected exactly one PATCH-<id>.json manifest); a *-full-* archive is unpacked, not applied")
            return 1
        manifest = json.loads(z.read(names[0]))
        pid, report = manifest["patch"], []
        for entry in manifest["files"]:
            rel, incoming = entry["path"], z.read(PREFIX + entry["path"])
            if sha(incoming) != entry["sha256"]:
                print(f"corrupt archive: {rel} does not match its manifest hash")
                return 1
            target = root / rel
            if not target.exists():
                status, dest = "added", target
            else:
                local = sha(target.read_bytes())
                if local == entry["sha256"]:
                    status, dest = "same", None
                elif local == entry["base_sha256"]:
                    status, dest = "updated", target
                else:
                    status, dest = "CONFLICT", target.with_name(target.name + f".incoming-{pid}")
            report.append((status, rel))
            if dest is not None and not args.dry_run:
                dest.parent.mkdir(parents=True, exist_ok=True)
                dest.write_bytes(incoming)
        for entry in manifest["deleted"]:
            target = root / entry["path"]
            if not target.exists():
                continue
            if sha(target.read_bytes()) == entry["base_sha256"]:
                report.append(("deleted", entry["path"]))
                if not args.dry_run:
                    target.unlink()
            else:
                report.append(("CONFLICT-delete", entry["path"]))
        if not args.dry_run:
            (root / names[0][len(PREFIX):]).parent.mkdir(parents=True, exist_ok=True)
            (root / names[0][len(PREFIX):]).write_bytes(z.read(names[0]))
    for status, rel in report:
        if status != "same":
            print(f"{status:16} {rel}")
    summary = {s: sum(1 for st, _ in report if st == s) for s in sorted({st for st, _ in report})}
    print(("DRY RUN " if args.dry_run else "") + f"patch {pid}: {summary}")
    conflicts = [rel for st, rel in report if st.startswith("CONFLICT")]
    if conflicts:
        print(f"{len(conflicts)} conflict(s): merge each <file>.incoming-{pid} by hand, delete it, and list the merge in docs/tasks/HANDOFF.md")
        return 2
    return 0


def cmd_return(root, args) -> int:
    leftovers = [p.relative_to(root).as_posix() for p in root.rglob("*.incoming-*") if not any(part in EXCLUDE_DIRS for part in p.parts)]
    if leftovers:
        print("unresolved patch conflicts, merge them first:\n  " + "\n  ".join(leftovers))
        return 2
    meta = [f"return id: {args.id}", f"created: {args.date}"]
    for title, cmd in (("git log", ["git", "log", "--oneline", "-n", "200"]), ("git status", ["git", "status", "--short"])):
        try:
            out = subprocess.run(cmd, cwd=root, capture_output=True, text=True, timeout=30).stdout
        except (OSError, subprocess.SubprocessError):
            out = "(git not available)\n"
        meta.append(f"\n== {title} ==\n{out}")
    files = tree_files(root)
    dest = root.parent / f"meme-os-return-{args.id}-{args.date}.zip"
    write_zip(root, dest, files, {"reports/return-meta.txt": "\n".join(meta)})
    print(f"{dest}: {len(files)} files (vendor/, node_modules/, target/, storage/, .env and key material are never included)")
    return 0


def main(argv=None, root=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    today = datetime.date.today().strftime("%Y%m%d")
    for name in ("apply", "return", "full", "build"):
        sp = sub.add_parser(name)
        sp.add_argument("--date", default=today)
        if name == "apply":
            sp.add_argument("zip")
            sp.add_argument("--dry-run", action="store_true")
        if name in ("return", "build"):
            sp.add_argument("--id", required=True)
        if name == "build":
            sp.add_argument("--base", required=True)
        if name == "full":
            sp.add_argument("--version", required=True)
    args = ap.parse_args(argv)
    root = pathlib.Path(root) if root else pathlib.Path(__file__).resolve().parents[1]
    return {"apply": cmd_apply, "return": cmd_return, "full": cmd_full, "build": cmd_build}[args.cmd](root, args)


if __name__ == "__main__":
    sys.exit(main())
