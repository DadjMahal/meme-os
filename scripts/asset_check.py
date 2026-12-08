#!/usr/bin/env python3
"""Does a page of the app reach the browser with assets the browser will actually load? (tasks W-030, F-030)

    python3 scripts/asset_check.py https://memeos.local/login --insecure
    python3 scripts/asset_check.py http://127.0.0.1:8000/login --json

HTTP 200 on the page proves nothing about rendering: an Inertia page is an empty <div id="app"> until its
JavaScript runs. This tool fetches the page the way the browser would, lists every script/stylesheet it
references and reports the reasons a browser refuses them:

    mixed-content     https page, http asset (TLS proxy in front, the app does not trust X-Forwarded-Proto)
    vite-dev-server   the page points at the Vite dev server (apps/web/public/hot exists)
    unroutable-host   asset host is 0.0.0.0 / [::]
    localhost-asset   asset on localhost while the page was opened under another host name
    asset-status / asset-type / asset-empty / asset-unreachable   the asset itself is broken
    no-js-entry       the page references no script at all
    scheme-downgrade  an https request ended on an http URL

Exit code: 0 = no problems, 1 = problems found, 2 = page not reachable. Python stdlib only.
This is a fast pre-check. The proof of rendering is the browser run in `make ui-smoke` (F-030).
"""
import argparse
import html.parser
import json
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request

LOCAL_HOSTS = {"localhost", "127.0.0.1", "::1"}
UNROUTABLE_HOSTS = {"0.0.0.0", "::"}
DEV_PATH_PREFIXES = ("/@vite", "/@id/", "/resources/")
HINTS = {
    "mixed-content": "the browser blocks http scripts on an https page: trust the proxy (X-Forwarded-Proto) so the app generates https URLs",
    "vite-dev-server": "remove apps/web/public/hot (or run the dev server on purpose) and build assets: npm run build",
    "unroutable-host": "an asset URL with host 0.0.0.0/[::] cannot be opened from a browser",
    "localhost-asset": "the asset lives on localhost but the page was opened under another host name",
    "asset-status": "the asset URL does not answer 200",
    "asset-type": "the asset is served with the wrong Content-Type (an HTML error page instead of JS/CSS?)",
    "asset-empty": "the asset is empty",
    "asset-unreachable": "the asset URL cannot be fetched",
    "no-js-entry": "the page references no script: nothing can render the app",
    "scheme-downgrade": "an https request was redirected to http",
    "page-status": "the page itself does not answer 200",
    "page-type": "the page is not HTML",
    "page-unreachable": "the page cannot be fetched (DNS, TLS, proxy or the app is down)",
}


class _Collector(html.parser.HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.assets = []  # (kind, raw url) in document order
        self.has_app_root = False

    def handle_starttag(self, tag, attrs):
        a = {k: (v or "") for k, v in attrs}
        if tag == "script" and a.get("src"):
            self.assets.append(("script", a["src"]))
        elif tag == "link" and a.get("href"):
            rel = set(a.get("rel", "").lower().split())
            if "stylesheet" in rel:
                self.assets.append(("style", a["href"]))
            elif "modulepreload" in rel:
                self.assets.append(("script", a["href"]))
        if a.get("id") == "app":
            self.has_app_root = True


def extract_assets(html_text):
    """-> ([(kind, raw_url)], has_app_root). kind is 'script' or 'style'."""
    c = _Collector()
    c.feed(html_text)
    return c.assets, c.has_app_root


def classify(page_url, raw_url):
    """-> (absolute_url, [problem codes], same_site). Pure: no network."""
    absolute = urllib.parse.urljoin(page_url, raw_url)
    page, asset = urllib.parse.urlsplit(page_url), urllib.parse.urlsplit(absolute)
    if asset.scheme not in ("http", "https"):
        return absolute, [], False
    host, page_host = asset.hostname or "", page.hostname or ""
    try:
        port = asset.port
    except ValueError:
        port = None
    problems = []
    if port == 5173 or asset.path.startswith(DEV_PATH_PREFIXES):
        problems.append("vite-dev-server")
    if host in UNROUTABLE_HOSTS:
        problems.append("unroutable-host")
    elif host in LOCAL_HOSTS and page_host not in LOCAL_HOSTS:
        problems.append("localhost-asset")
    # browsers treat http://localhost as trustworthy, every other http origin is blocked on an https page
    if page.scheme == "https" and asset.scheme == "http" and host not in LOCAL_HOSTS:
        problems.append("mixed-content")
    return absolute, problems, host == page_host


def fetch(url, insecure=False, timeout=10.0):
    ctx = ssl._create_unverified_context() if insecure else None
    req = urllib.request.Request(url, headers={"User-Agent": "memeos-asset-check/1", "Accept": "*/*"})
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as r:
            body = r.read()
            return {"status": r.status, "type": r.headers.get("Content-Type", ""), "bytes": len(body), "final_url": r.geturl(), "body": body}
    except urllib.error.HTTPError as e:
        ctype = e.headers.get("Content-Type", "") if e.headers else ""
        return {"status": e.code, "type": ctype, "bytes": 0, "final_url": url, "body": b""}
    except (urllib.error.URLError, OSError, ValueError) as e:
        return {"status": None, "type": "", "bytes": 0, "final_url": url, "body": b"", "error": str(e)}


def check(page_url, insecure=False, timeout=10.0, fetcher=fetch):
    report = {"page": page_url, "reachable": True, "status": None, "problems": [], "warnings": [], "assets": []}
    page = fetcher(page_url, insecure, timeout)
    report["status"] = page["status"]
    if page["status"] is None:
        report["reachable"] = False
        report["problems"].append({"code": "page-unreachable", "detail": page.get("error", "")})
        report["ok"] = False
        return report
    base = page["final_url"] or page_url
    if page_url.startswith("https://") and base.startswith("http://"):
        report["problems"].append({"code": "scheme-downgrade", "detail": base})
    if page["status"] != 200:
        report["problems"].append({"code": "page-status", "detail": str(page["status"])})
    if "html" not in page["type"].lower():
        report["problems"].append({"code": "page-type", "detail": page["type"]})
    assets, has_root = extract_assets(page["body"].decode("utf-8", "replace"))
    if not has_root:
        report["warnings"].append("no element with id=\"app\" in the page (not an Inertia page?)")
    if not any(kind == "script" for kind, _ in assets):
        report["problems"].append({"code": "no-js-entry", "detail": ""})
    for kind, raw in assets:
        absolute, problems, same_site = classify(base, raw)
        entry = {"kind": kind, "url": absolute, "same_site": same_site, "problems": list(problems), "status": None, "type": "", "bytes": 0}
        blocked = "mixed-content" in problems or "unroutable-host" in problems
        if same_site and not blocked:
            got = fetcher(absolute, insecure, timeout)
            entry.update(status=got["status"], type=got["type"], bytes=got["bytes"])
            want = "javascript" if kind == "script" else "css"
            if got["status"] is None:
                entry["problems"].append("asset-unreachable")
            elif got["status"] != 200:
                entry["problems"].append("asset-status")
            else:
                ctype = got["type"].lower()
                if want not in ctype and not (kind == "script" and "ecmascript" in ctype):
                    entry["problems"].append("asset-type")
                if got["bytes"] == 0:
                    entry["problems"].append("asset-empty")
        report["assets"].append(entry)
        for code in entry["problems"]:
            report["problems"].append({"code": code, "detail": absolute})
    report["ok"] = not report["problems"]
    return report


def render(report):
    lines = [f"PAGE  {report['page']}  status={report['status']}"]
    for a in report["assets"]:
        mark = "FAIL" if a["problems"] else ("OK  " if a["same_site"] else "EXT ")
        tail = ", ".join(a["problems"]) if a["problems"] else (f"{a['status']} {a['type']} {a['bytes']} B" if a["same_site"] else "external, not fetched")
        lines.append(f"  {mark}  {a['kind']:<6} {a['url']}  {tail}")
    for wtext in report["warnings"]:
        lines.append(f"  WARN  {wtext}")
    codes = sorted({p["code"] for p in report["problems"]})
    for code in codes:
        lines.append(f"  -> {code}: {HINTS.get(code, '')}")
    lines.append("RESULT: OK" if report["ok"] else f"RESULT: {len(report['problems'])} problem(s): {', '.join(codes)}")
    return "\n".join(lines)


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("url", nargs="+")
    ap.add_argument("--insecure", action="store_true", help="do not verify TLS (local CA)")
    ap.add_argument("--timeout", type=float, default=10.0)
    ap.add_argument("--json", action="store_true")
    args = ap.parse_args(argv)
    reports = [check(u, args.insecure, args.timeout) for u in args.url]
    if args.json:
        print(json.dumps(reports, indent=1, ensure_ascii=False))
    else:
        print("\n\n".join(render(r) for r in reports))
    if any(not r["reachable"] for r in reports):
        return 2
    return 0 if all(r["ok"] for r in reports) else 1


if __name__ == "__main__":
    sys.exit(main())
