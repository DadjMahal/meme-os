#!/usr/bin/env python3
"""Static, zero-JavaScript preview of the whole MEME OS UI, built from the SAME registry + fixtures + CSS
the real Vue shell uses (ADR-0009).

    python3 scripts/build_ui_preview.py      # rewrites ui-preview/index.html - open it in any browser

Why it exists: the owner must be able to SEE every screen and the mock/live progress without Docker.
It is a visual reference for the Vue shell, not a second frontend: no logic lives here, and it is deleted
when the shell reaches parity (task F-009). CI keeps it in sync (`git diff --exit-code`).
"""
import html
import json
import pathlib

ROOT = pathlib.Path(__file__).resolve().parents[1]
UI = ROOT / "contracts/ui/v1"
CSS = ROOT / "apps/web/resources/js/memeos/memeos.css"
OUT = ROOT / "ui-preview/index.html"
COLORS = ["#58a6ff", "#3fb950", "#d29922", "#f778ba", "#a371f7"]
KIND = {"onchain_fact": "on-chain fact", "provider_estimate": "provider estimate", "derived_metric": "computed metric",
        "ai_interpretation": "AI interpretation", "paper_simulation": "paper simulation", "system": "system"}
e = html.escape
UNKNOWN = '<span class="mo-unknown">unknown</span>'


def num(v):
    return ("%.2f" % v).rstrip("0").rstrip(".") if isinstance(v, float) else str(v)


def w_stat_tiles(d):
    out = []
    for t in d["tiles"]:
        value = f'<b class="mo-unknown">unknown</b>' if t["value"] is None else f'<b>{e(t["value"])}' + (f'<small>{e(t["unit"])}</small>' if t["unit"] else "") + "</b>"
        out.append(f'<div class="mo-tile {t["state"]}"><span>{e(t["label"])}</span>{value}' + (f'<em>{e(t["hint"])}</em>' if t["hint"] else "") + "</div>")
    return '<div class="mo-tiles">' + "".join(out) + "</div>"


def w_table(d):
    cls = lambda c: ' class="r"' if c["align"] == "right" else ""
    head = "".join(f"<th{cls(c)}>{e(c['label'])}</th>" for c in d["columns"])
    rows = "".join("<tr>" + "".join(f"<td{cls(c)}>{UNKNOWN if r[c['key']] is None else e(r[c['key']])}</td>" for c in d["columns"]) + "</tr>" for r in d["rows"])
    return f'<table class="mo-table"><thead><tr>{head}</tr></thead><tbody>{rows}</tbody></table>'


def w_list(d):
    out = []
    for it in d["items"]:
        small = " · ".join(e(x) for x in (it["tag"], it["at"]) if x)
        out.append(f'<li class="{it["severity"]}"><strong>{e(it["title"])}</strong>' + (f"<p>{e(it['body'])}</p>" if it["body"] else "") + f"<small>{small}</small></li>")
    return '<ul class="mo-list">' + "".join(out) + "</ul>"


def w_kv(d):
    return '<dl class="mo-kv">' + "".join(f"<dt>{e(p['k'])}</dt>" + (f"<dd>{e(p['v'])}</dd>" if p["v"] is not None else '<dd class="mo-unknown">unknown</dd>') for p in d["pairs"]) + "</dl>"


W, H = 600, 220


def w_line(d):
    L, R, T, B = 44, 10, 10, 26
    pts = [p for s in d["series"] for p in s["points"]]
    if not pts:
        return '<p class="mo-state">no data</p>'
    x0, x1 = min(p[0] for p in pts), max(p[0] for p in pts)
    y0, y1 = min(0, min(p[1] for p in pts)), max(p[1] for p in pts)
    sx = lambda x: L + (x - x0) / ((x1 - x0) or 1) * (W - L - R)
    sy = lambda y: T + (1 - (y - y0) / ((y1 - y0) or 1)) * (H - T - B)
    lines = "".join(f'<polyline points="{" ".join(f"{sx(x):.1f},{sy(y):.1f}" for x, y in s["points"])}" fill="none" stroke="{COLORS[i % len(COLORS)]}" stroke-width="1.8"/>'
                    for i, s in enumerate(d["series"]))
    legend = "".join(f'<span><i style="background:{COLORS[i % len(COLORS)]}"></i>{e(s["name"])}</span>' for i, s in enumerate(d["series"]))
    return (f'<div class="mo-chart"><svg viewBox="0 0 {W} {H}" role="img" aria-label="{e(d["y_label"])} by {e(d["x_label"])}">'
            f'<line class="axis" x1="{L}" x2="{W - R}" y1="{sy(0):.1f}" y2="{sy(0):.1f}"/><line class="axis" x1="{L}" x2="{L}" y1="{T}" y2="{H - B}"/>'
            f'<text x="{L - 6}" y="{T + 10}" text-anchor="end">{num(y1)}</text><text x="{L - 6}" y="{H - B}" text-anchor="end">{num(y0)}</text>'
            f'<text x="{L}" y="{H - 8}">{num(x0)}</text><text x="{W - R}" y="{H - 8}" text-anchor="end">{num(x1)} {e(d["x_label"])}</text>{lines}</svg>'
            f'<div class="mo-legend">{legend}<span>y: {e(d["y_label"])}</span></div></div>')


def w_bars(d):
    L, R, T, B = 44, 10, 12, 40
    vals = [b["value"] for b in d["bars"] if b["value"] is not None]
    y0, y1 = min([0] + vals), max([0] + vals)
    sy = lambda y: T + (1 - (y - y0) / ((y1 - y0) or 1)) * (H - T - B)
    step = (W - L - R) / max(1, len(d["bars"]))
    g = []
    for i, b in enumerate(d["bars"]):
        cx, note = L + i * step + step / 2, (" — " + b["note"]) if b["note"] else ""
        if b["value"] is None:
            g.append(f'<text x="{cx:.1f}" y="{sy(0) - 6:.1f}" text-anchor="middle">?<title>{e(b["label"])}: unknown{e(note)}</title></text>')
        else:
            g.append(f'<rect x="{L + i * step + step * 0.15:.1f}" y="{min(sy(b["value"]), sy(0)):.1f}" width="{step * 0.7:.1f}" height="{abs(sy(b["value"]) - sy(0)):.1f}" '
                     f'fill="{"#f85149" if b["value"] < 0 else "#58a6ff"}" rx="2"><title>{e(b["label"])}: {num(b["value"])}{e(note)}</title></rect>')
        g.append(f'<text x="{cx:.1f}" y="{H - B + 14}" text-anchor="middle">{e(b["label"])}</text>')
    return (f'<div class="mo-chart"><svg viewBox="0 0 {W} {H}" role="img" aria-label="{e(d["y_label"])} by {e(d["x_label"])}">'
            f'<line class="axis" x1="{L}" x2="{W - R}" y1="{sy(0):.1f}" y2="{sy(0):.1f}"/>'
            f'<text x="{L - 6}" y="{T + 8}" text-anchor="end">{num(y1)}</text><text x="{L - 6}" y="{H - B}" text-anchor="end">{num(y0)}</text>{"".join(g)}</svg>'
            f'<div class="mo-legend"><span>x: {e(d["x_label"])}</span><span>y: {e(d["y_label"])}</span><span>? = unknown</span></div></div>')


RENDER = {"stat_tiles": w_stat_tiles, "table": w_table, "list": w_list, "kv": w_kv, "line": w_line, "bars": w_bars}


def widget(wd, res):
    data = json.loads((UI / "fixtures" / res["fixture"]).read_text())["data"]
    foot = (f'dummy data · goes live in phase {res["phase"]}' + (f' · {res["task"]}' if res["task"] else "")) if res["status"] == "mock" else "static preview of a live resource"
    return (f'<section class="mo-w {res["status"]}" style="grid-column:span {wd["span"]}"><header class="mo-w-head"><h2>{e(wd["title"])}</h2>'
            f'<span class="mo-badge">{KIND[res["kind"]]}</span><span class="mo-badge {res["status"]}">{res["status"].upper()}</span></header>'
            f'<div class="mo-w-body">{RENDER[res["widget"]](data)}</div><footer class="mo-w-foot"><span>{e(wd["resource"])}</span><span>{foot}</span></footer></section>')


def count(widgets, resources):
    c = {"total": 0, "mock": 0, "partial": 0, "live": 0}
    for wd in widgets:
        c["total"] += 1
        c[resources[wd["resource"]]["status"]] += 1
    return c


def top(title, totals):
    bar = "".join(f'<i class="{k}" style="width:{totals[k] * 100 / totals["total"]:.2f}%"></i>' for k in ("live", "partial", "mock"))
    return (f'<header class="mo-top"><h1>{e(title)}</h1><span class="mo-bar" title="{totals["live"]} live / {totals["partial"]} partial / {totals["mock"]} mock">{bar}</span>'
            '<span class="mo-badge mock">STATIC PREVIEW · DUMMY DATA</span><span class="mo-badge paper">PAPER</span><span class="mo-badge off">LIVE EXECUTION OFF</span></header>')


def progress_page(reg, totals):
    res, all_w = reg["resources"], [wd for s in reg["sections"] for wd in s["widgets"]]
    tiles = [f'<div class="mo-tile ok"><span>All widgets</span><b>{totals["live"] * 100 // totals["total"]}<small>% live</small></b><em>{totals["live"]} live · {totals["partial"]} partial · {totals["mock"]} mock</em></div>']
    for phase, name in reg["phases"].items():
        mine = [wd for wd in all_w if str(res[wd["resource"]]["phase"]) == phase]
        live = sum(res[wd["resource"]]["status"] == "live" for wd in mine)
        tiles.append(f'<div class="mo-tile {"ok" if mine and live == len(mine) else "unknown"}"><span>Phase {phase} · {e(name)}</span><b>{live}/{len(mine)}<small>live</small></b></div>')
    out = ['<section class="mo-w" style="grid-column:span 12"><header class="mo-w-head"><h2>Real data coverage by phase</h2></header>'
           f'<div class="mo-w-body"><div class="mo-tiles">{"".join(tiles)}</div></div></section>']
    for s in reg["sections"]:
        c = count(s["widgets"], res)
        rows = "".join(f'<tr><td>{e(wd["title"])}</td><td>{e(wd["resource"])}</td><td><span class="mo-badge {res[wd["resource"]]["status"]}">{res[wd["resource"]]["status"].upper()}</span></td>'
                       f'<td class="r">{res[wd["resource"]]["phase"]}</td><td>{e(res[wd["resource"]]["task"] or "—")}</td></tr>' for wd in s["widgets"])
        out.append(f'<section class="mo-w" style="grid-column:span 6"><header class="mo-w-head"><h2>{e(s["title"])}</h2><span class="mo-pct">{c["live"]}/{c["total"]} live</span></header>'
                   f'<div class="mo-w-body"><table class="mo-table"><thead><tr><th>Widget</th><th>Resource</th><th>Status</th><th class="r">Phase</th><th>Task</th></tr></thead><tbody>{rows}</tbody></table></div></section>')
    return "".join(out)


def build() -> str:
    reg = json.loads((UI / "resources.json").read_text())
    res = reg["resources"]
    totals = count([wd for s in reg["sections"] for wd in s["widgets"]], res)
    nav, pages, active = [], [], []
    first = reg["sections"][0]["key"]
    for s in reg["sections"]:
        c = count(s["widgets"], res)
        nav.append(f'<a href="#{s["key"]}">{e(s["title"])}<span class="mo-pct{" done" if c["live"] == c["total"] else ""}">{c["live"]}/{c["total"]} live</span></a>')
        pages.append(f'<div class="page" id="{s["key"]}">{top(s["title"], totals)}<div class="mo-grid">{"".join(widget(wd, res[wd["resource"]]) for wd in s["widgets"])}</div></div>')
        active.append(f'body:has(#{s["key"]}:target) .mo-nav a[href="#{s["key"]}"]')
    nav.append(f'<a href="#progress">Build progress<span class="mo-pct">{totals["live"] * 100 // totals["total"]}%</span></a>')
    pages.append(f'<div class="page" id="progress">{top("Build progress", totals)}<div class="mo-grid">{progress_page(reg, totals)}</div></div>')
    active += ['body:has(#progress:target) .mo-nav a[href="#progress"]', f'body:not(:has(.page:target)) .mo-nav a[href="#{first}"]']
    extra = ("body{margin:0}.page{display:none}.page:target{display:block}" + f"body:not(:has(.page:target)) #{first}{{display:block}}"
             + ",".join(active) + "{background:var(--panel);box-shadow:inset 2px 0 0 var(--accent)}")
    return ("<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
            "<title>MEME OS — UI preview (dummy data)</title><style>" + CSS.read_text() + extra + "</style></head><body>"
            "<!-- GENERATED by scripts/build_ui_preview.py from contracts/ui/v1 - do not edit by hand -->"
            '<div class="mo-app"><aside class="mo-side"><div class="mo-brand">MEME OS<small>research &amp; simulation</small></div>'
            f'<nav class="mo-nav">{"".join(nav)}</nav></aside><div class="mo-main">{"".join(pages)}</div></div></body></html>\n')


if __name__ == "__main__":
    OUT.parent.mkdir(parents=True, exist_ok=True)
    OUT.write_text(build(), encoding="utf-8")
    print(f"wrote {OUT} ({OUT.stat().st_size} bytes)")
