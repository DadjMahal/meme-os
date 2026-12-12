"""Guards the source registry (ADR-0031, ADR-0032) and pins the reference answers the PHP port must reproduce."""
import copy
import json
import pathlib
import re
import unittest

from memeos_research import sources_ref as ref

C = pathlib.Path(__file__).resolve().parents[3] / "contracts"
REG = ref.load()
UI = json.loads((C / "ui/v1/resources.json").read_text())
EVENT_TYPES = json.loads((C / "events/v1/market_event.schema.json").read_text())["properties"]["event_type"]["enum"]


def with_implemented(*ids):
    """The registry with exactly these real adapters implemented - independent of the flags in the file,
    which change as adapters land (R-221, R-223)."""
    reg = copy.deepcopy(REG)
    for s in reg["sources"]:
        s["implemented"] = s["universe"] == "synthetic" or s["id"] in ids
    return reg


class SourceRegistryTest(unittest.TestCase):
    def test_event_types_are_the_canonical_ones(self):
        self.assertEqual(REG["event_types"], EVENT_TYPES)
        for s in REG["sources"]:
            self.assertEqual(set(s["provides"]) - set(EVENT_TYPES), set(), s["id"])
        for key, need in REG["resource_needs"].items():
            self.assertEqual(set(need["all"] + need["any"] + need["better_with"]) - set(EVENT_TYPES), set(), key)

    def test_sources_are_well_formed(self):
        ids = [s["id"] for s in REG["sources"]]
        self.assertEqual(len(ids), len(set(ids)))
        actions = {a["id"] for a in REG["owner_actions"]}
        for s in REG["sources"]:
            self.assertIn(s["universe"], REG["universes"], s["id"])
            self.assertEqual(s["auth"] == "none", s["secret_env"] is None, s["id"])
            self.assertTrue(s["owner_action"] is None or s["owner_action"] in actions, s["id"])
            if s["universe"] != "synthetic":
                self.assertTrue(s["terms_doc"], f"{s['id']}: a real source needs a terms document (ADR-0032)")
        for universe in REG["universes"]:
            self.assertTrue([s for s in REG["sources"] if s["universe"] == universe], universe)

    def test_no_source_ever_asks_for_signing_material(self):
        """ADR-0008: nothing in this system holds a key that can move funds."""
        bad = re.compile(r"PRIVATE|MNEMONIC|SEED|KEYPAIR|WALLET_KEY", re.I)
        for s in REG["sources"]:
            self.assertFalse(s["secret_env"] and bad.search(s["secret_env"]), s["id"])
        for a in REG["owner_actions"]:
            self.assertFalse(bad.search(a["env"]), a["id"])
        self.assertIn("GMGN_PRIVATE_KEY", next(s for s in REG["sources"] if s["id"] == "gmgn")["forbidden_env"])

    def test_every_ui_resource_declares_what_it_needs(self):
        self.assertEqual(set(UI["resources"]) - set(REG["resource_needs"]), set(),
                         "a new UI resource must say which event types it needs, or that it is not universe-scoped")
        for key, need in REG["resource_needs"].items():
            if not need["universe_scoped"]:
                self.assertEqual((need["all"], need["any"], need["wallets"], need["better_with"]), ([], [], False, []), key)
            else:
                self.assertTrue(need["all"] or need["any"], key)

    def test_the_synthetic_universe_serves_every_resource(self):
        reg = with_implemented()
        for key in reg["resource_needs"]:
            self.assertEqual(ref.resource_state(reg, key, "synthetic", set())["state"], "ready", key)

    def test_real_universe_before_any_adapter(self):
        reg = with_implemented()
        st = ref.resource_state(reg, "market.new_pools", "real", set())
        self.assertEqual(st["state"], "needs_source")
        self.assertEqual(st["unlock"], [{"source": "dexscreener", "why": "not_implemented", "owner_action": None}])
        self.assertEqual(ref.resource_state(reg, "system.pulse", "real", set())["state"], "ready")

    def test_real_universe_with_the_keyless_adapter(self):
        reg = with_implemented("dexscreener")
        self.assertEqual(ref.resource_state(reg, "market.new_pools", "real", set())["state"], "ready")
        self.assertEqual(ref.resource_state(reg, "market.tokens", "real", set()), {"state": "partial", "missing": ["swap"], "unlock": []})
        st = ref.resource_state(reg, "wallets.ranking", "real", set())
        self.assertEqual(st["state"], "needs_source")
        self.assertEqual(st["missing"], ["swap", "wallet_identity"])
        self.assertEqual(st["unlock"], [{"source": "helius", "why": "not_implemented", "owner_action": "OA-2"}])

    def test_a_key_without_an_adapter_changes_nothing_and_an_adapter_without_a_key_asks_for_it(self):
        self.assertEqual(ref.resource_state(with_implemented("dexscreener"), "market.tape", "real", {"HELIUS_API_KEY"})["state"], "needs_source")
        reg = with_implemented("dexscreener", "helius")
        self.assertEqual(ref.resource_state(reg, "market.tape", "real", set())["unlock"],
                         [{"source": "helius", "why": "needs_key", "owner_action": "OA-2"}])
        for key in ("market.tape", "wallets.ranking", "fraud.clusters", "market.tokens"):
            self.assertEqual(ref.resource_state(reg, key, "real", {"HELIUS_API_KEY"})["state"], "ready", key)

    def test_owner_actions(self):
        done = {a["id"]: a["done"] for a in ref.owner_actions(REG, {"MEMEOS_NETWORK": "solana", "HELIUS_API_KEY": "x", "DEEPSEEK_KEY": ""})}
        self.assertEqual(done, {"OA-1": True, "OA-2": True, "OA-3": False, "OA-4": False})
        self.assertFalse(ref.owner_actions(REG, {"MEMEOS_NETWORK": "base"})[0]["done"])


if __name__ == "__main__":
    unittest.main()
