"""Reference logic for the source registry (ADR-0031): what a universe can show with the sources that are
usable right now, and what exactly is missing. Pure functions over contracts/sources/v1/sources.json and the
set of environment variable NAMES that are set (values are never read here). The PHP port used by
`sources.list` / `owner.actions` and by the "needs source" panel state must give the same answers (task D-210).
"""
import json
import pathlib

REGISTRY = pathlib.Path(__file__).resolve().parents[3] / "contracts/sources/v1/sources.json"


def load(path=REGISTRY):
    return json.loads(pathlib.Path(path).read_text(encoding="utf-8"))


def source_state(source, env_names):
    """not_implemented -> needs_key -> usable. Order matters: a key for an adapter that does not exist helps nobody."""
    if not source["implemented"]:
        return "not_implemented"
    if source["secret_env"] is not None and source["secret_env"] not in env_names:
        return "needs_key"
    return "usable"


def resource_state(reg, resource, universe, env_names):
    """{'state': ready | partial | needs_source, 'missing': [...], 'unlock': [{'source', 'why', 'owner_action'}]}

    ready        - every required event type is provided by a usable source of this universe
    partial      - required types are there, something from `better_with` is not (numbers that depend on it are null)
    needs_source - a required type (or wallet identity) is missing; `unlock` names the sources that would provide it
    Resources that are not universe-scoped (platform state) are always ready.
    """
    need = reg["resource_needs"][resource]
    if not need["universe_scoped"]:
        return {"state": "ready", "missing": [], "unlock": []}
    mine = [s for s in reg["sources"] if s["universe"] == universe]
    usable = [s for s in mine if source_state(s, env_names) == "usable"]
    have = {e for s in usable for e in s["provides"]}
    missing = [e for e in need["all"] if e not in have]
    if need["any"] and not have.intersection(need["any"]):
        missing += [e for e in need["any"] if e not in missing]
    need_wallets = need["wallets"] and not any(s["provides_wallets"] for s in usable)
    if missing or need_wallets:
        unlock = []
        for s in mine:
            state = source_state(s, env_names)
            helps = bool(set(missing).intersection(s["provides"])) or (need_wallets and s["provides_wallets"])
            if state != "usable" and helps:
                unlock.append({"source": s["id"], "why": state, "owner_action": s["owner_action"]})
        return {"state": "needs_source", "missing": missing + (["wallet_identity"] if need_wallets else []), "unlock": unlock}
    soft = [e for e in need["better_with"] if e not in have]
    return {"state": "partial" if soft else "ready", "missing": soft, "unlock": []}


def owner_actions(reg, env):
    """[{id, title, done}] - `env` is {NAME: value}; a decision is done when the variable has the expected value,
    a key is done when the variable is set and non-empty."""
    out = []
    for a in reg["owner_actions"]:
        value = env.get(a["env"], "")
        done = (value == a["expected"]) if a["kind"] == "decision" else bool(value)
        out.append({"id": a["id"], "title": a["title"], "done": done})
    return out
