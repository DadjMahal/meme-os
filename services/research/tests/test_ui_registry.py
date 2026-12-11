"""Guards the two registries that drive the UI and the analytics plane (ADR-0009, ADR-0010)."""
import json
import pathlib
import unittest

C = pathlib.Path(__file__).resolve().parents[3] / "contracts"
REG = json.loads((C / "ui/v1/resources.json").read_text())
CAT = json.loads((C / "analytics/v1/jobs.json").read_text())
STR_OR_NONE = (str, type(None))


def fixture(key):
    return json.loads((C / "ui/v1/fixtures" / REG["resources"][key]["fixture"]).read_text())


class UiRegistryTest(unittest.TestCase):
    def test_every_widget_points_to_a_resource_and_every_resource_is_shown(self):
        used = [w["resource"] for s in REG["sections"] for w in s["widgets"]]
        self.assertEqual(set(used), set(REG["resources"]))
        self.assertEqual(len({s["key"] for s in REG["sections"]}), len(REG["sections"]))
        for s in REG["sections"]:
            for w in s["widgets"]:
                self.assertIn(w["span"], range(1, 13))

    def test_resource_definitions(self):
        paths = set()
        for key, r in REG["resources"].items():
            self.assertIn(r["status"], REG["statuses"], key)
            self.assertIn(r["kind"], REG["kinds"], key)
            self.assertIn(r["widget"], REG["widgets"], key)
            self.assertIn(str(r["phase"]), REG["phases"], key)
            self.assertTrue(r["path"].startswith("/"), key)
            self.assertNotIn(r["path"], paths, "two resources must not share a path")
            paths.add(r["path"])

    def test_every_fixture_matches_its_widget_contract(self):
        for key, r in REG["resources"].items():
            doc = fixture(key)
            self.assertEqual((doc["resource"], doc["widget"]), (key, r["widget"]))
            d = doc["data"]
            with self.subTest(resource=key):
                if r["widget"] == "stat_tiles":
                    for t in d["tiles"]:
                        self.assertEqual(sorted(t), ["hint", "label", "state", "unit", "value"])
                        self.assertIsInstance(t["value"], STR_OR_NONE)
                        self.assertIn(t["state"], ("ok", "warn", "bad", "unknown"))
                        self.assertEqual(t["value"] is None, t["state"] == "unknown", "unknown value <=> unknown state")
                elif r["widget"] == "table":
                    keys = [c["key"] for c in d["columns"]]
                    self.assertTrue(d["rows"])
                    for row in d["rows"]:
                        self.assertEqual(list(row), keys)
                        for v in row.values():
                            self.assertIsInstance(v, STR_OR_NONE, "table cells are strings or null - no floats on the wire")
                elif r["widget"] == "line":
                    for s in d["series"]:
                        self.assertTrue(all(len(p) == 2 for p in s["points"]))
                elif r["widget"] == "bars":
                    for b in d["bars"]:
                        self.assertEqual(sorted(b), ["label", "note", "value"])
                elif r["widget"] == "list":
                    for i in d["items"]:
                        self.assertEqual(sorted(i), ["at", "body", "severity", "tag", "title"])
                        self.assertIn(i["severity"], ("info", "warn", "bad"))
                elif r["widget"] == "kv":
                    for p in d["pairs"]:
                        self.assertIsInstance(p["v"], STR_OR_NONE)

    def test_dummy_ids_look_dummy(self):
        blob = "".join((C / "ui/v1/fixtures" / r["fixture"]).read_text() for r in REG["resources"].values())
        self.assertIn("demo-", blob)
        self.assertNotRegex(blob, r"[1-9A-HJ-NP-Za-km-z]{43,44}", "no real-looking Solana addresses in fixtures")


class AnalyticsCatalogTest(unittest.TestCase):
    def test_jobs_are_well_formed(self):
        keys = [j["key"] for j in CAT["jobs"]]
        self.assertEqual(len(keys), len(set(keys)))
        for j in CAT["jobs"]:
            with self.subTest(job=j["key"]):
                self.assertIn(j["executor"], CAT["executors"])
                self.assertTrue(j["triggers"])
                for t in j["triggers"]:
                    self.assertIn(t["type"], ("schedule", "agent_loop", "event"), "manual is implicit")
                    if t["type"] == "schedule":
                        self.assertGreaterEqual(t["every_s"], 60)
                        self.assertLess(t.get("offset_s", 0), t["every_s"])
                    if t["type"] == "agent_loop":
                        self.assertGreaterEqual(t["min_interval_s"], 300, "an agent loop is a paced loop, not a busy loop")
                    if t["type"] == "event":
                        self.assertGreaterEqual(t["debounce_s"], 30)
                if j["executor"] == "ai_agent":
                    self.assertTrue(j["ai_task_key"])
                    self.assertIn(j["input_classification"], ("public", "internal", "confidential"))
                    self.assertGreater(j["budget"]["max_runs_per_day"], 0)
                    self.assertGreater(j["budget"]["max_cost_micro_usd_per_day"], 0)
                    self.assertIn(j["output"], ("insight", "proposal"), "agents interpret; they never emit metrics (spec 13.1)")
                else:
                    self.assertEqual(j["output"], "metric")
                if j["executor"] == "python":
                    self.assertTrue(j["task_type"])
                if j["executor"] == "laravel":
                    self.assertTrue(j["handler"])

    def test_only_built_jobs_are_enabled(self):
        # Every enabled job must have a working executor behind it.
        #
        # This used to be a hardcoded list of six keys, so it had to be edited by hand whenever the catalog changed;
        # AN-041 turning on the six agent jobs is exactly what made it fail while the catalog itself was correct.
        # What matters is the property: an enabled job either names a Python task the research worker serves, a
        # Laravel handler the scheduler can call, or an AI task key the router knows. An "enabled" job with a
        # missing executor reference can never produce anything, and that is the failure this test catches.
        for job in CAT["jobs"]:
            if not job["enabled"]:
                continue
            with self.subTest(job=job["key"]):
                self.assertIn(job["executor"], CAT["executors"])
                if job["executor"] == "python":
                    self.assertTrue(job.get("task_type"), "a Python job must name the task the worker serves")
                if job["executor"] == "laravel":
                    self.assertTrue(job.get("handler"), "a Laravel job must name the handler it calls")
                if job["executor"] == "ai_agent":
                    self.assertTrue(job.get("ai_task_key"), "an agent must name a routable task key")

        # AN-041 leaves exactly one job off, and it says why in the catalog rather than in a comment.
        off = [j for j in CAT["jobs"] if not j["enabled"]]
        self.assertEqual([j["key"] for j in off], ["sim.calibration_check"])
        self.assertTrue(off[0].get("disabled_reason"), "a job that is off must record the reason")

        enabled = {j["key"] for j in CAT["jobs"] if j["enabled"]}
        self.assertEqual(len(enabled), 12, "AN-041 turns on 12 of the 13 catalog jobs")
        self.assertIn("agent.performance_analyst", enabled)

    def test_the_coverage_job_names_a_dataset_instead_of_carrying_one(self):
        job = next(j for j in CAT["jobs"] if j["key"] == "data.coverage")
        self.assertIn("dataset_ref", job["params"], "D-013: the task names a dataset, it never carries rows")
        self.assertTrue(job["params"]["dataset_ref"].startswith("contracts/"), "the reference stays inside the allowed roots")
        self.assertGreater(job["params"]["max_gap_us"], 0)

    def test_job_catalog_fixture_lists_exactly_the_catalog(self):
        rows = fixture("analytics.jobs")["data"]["rows"]
        self.assertEqual([r["job"] for r in rows], [j["key"] for j in CAT["jobs"]])


if __name__ == "__main__":
    unittest.main()
