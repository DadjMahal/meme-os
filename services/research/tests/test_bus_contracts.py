"""Bus payload contracts (sim events, heartbeats, research task/result): every example in
contracts/fixtures/bus_examples.json must satisfy its schema, and a few deliberately broken
payloads must be rejected. Stdlib only: `check` implements just the JSON-Schema subset we use."""
import copy
import json
import pathlib
import unittest

C = pathlib.Path(__file__).resolve().parents[3] / "contracts"
EXAMPLES = json.loads((C / "fixtures/bus_examples.json").read_text())
TYPES = {"string": str, "integer": int, "object": dict, "array": list, "boolean": bool, "null": type(None), "number": (int, float)}


def check(schema, value, path="$"):
    """Returns a list of violations (empty = valid). Supports: type, enum, required, properties, additionalProperties, items."""
    errors = []
    if "enum" in schema and value not in schema["enum"]:
        errors.append(f"{path}: {value!r} not in enum")
    if "type" in schema:
        names = schema["type"] if isinstance(schema["type"], list) else [schema["type"]]
        ok = any(isinstance(value, TYPES[n]) and not (n in ("integer", "number") and isinstance(value, bool)) for n in names)
        if not ok:
            return errors + [f"{path}: expected {names}, got {type(value).__name__}"]
    if isinstance(value, dict):
        props = schema.get("properties", {})
        for key in schema.get("required", []):
            if key not in value:
                errors.append(f"{path}: missing {key}")
        extra = schema.get("additionalProperties", True)
        for key, item in value.items():
            if key in props:
                errors += check(props[key], item, f"{path}.{key}")
            elif extra is False:
                errors.append(f"{path}: unexpected {key}")
            elif isinstance(extra, dict):
                errors += check(extra, item, f"{path}.{key}")
    if isinstance(value, list) and "items" in schema:
        for i, item in enumerate(value):
            errors += check(schema["items"], item, f"{path}[{i}]")
    return errors


def schema_of(group):
    return json.loads((C / EXAMPLES[group]["schema"]).read_text())


class BusContractsTest(unittest.TestCase):
    def test_every_example_matches_its_schema(self):
        groups = [g for g in EXAMPLES if not g.startswith("_")]
        self.assertEqual(sorted(groups), ["heartbeat", "research_result", "research_task", "sim_event"])
        for group in groups:
            for i, example in enumerate(EXAMPLES[group]["examples"]):
                self.assertEqual(check(schema_of(group), example), [], f"{group}[{i}]")

    def test_sim_event_examples_cover_every_status(self):
        statuses = {e["status"] for e in EXAMPLES["sim_event"]["examples"]}
        self.assertEqual(statuses, set(schema_of("sim_event")["properties"]["status"]["enum"]))

    def test_completed_sim_event_carries_the_reproducibility_proof(self):
        done = [e for e in EXAMPLES["sim_event"]["examples"] if e["status"] == "completed"][0]
        for key in ("engine_version", "fill_model_version", "config_fingerprint", "result_hash", "summary"):
            self.assertIsNotNone(done[key], key)
        self.assertEqual(len(done["result_hash"]), 64)
        self.assertIsInstance(done["summary"]["final_cash_quote"], str, "money is a decimal string")

    def test_broken_payloads_are_rejected(self):
        done = [e for e in EXAMPLES["sim_event"]["examples"] if e["status"] == "completed"][0]
        cases = []
        bad = copy.deepcopy(done); bad["summary"]["final_cash_quote"] = 9876543210; cases.append(("sim_event", bad))  # money as number
        bad = copy.deepcopy(done); del bad["result_hash"]; cases.append(("sim_event", bad))                           # missing field
        bad = copy.deepcopy(done); bad["status"] = "done"; cases.append(("sim_event", bad))                           # unknown status
        bad = copy.deepcopy(done); bad["pnl"] = "1"; cases.append(("sim_event", bad))                                 # undeclared field
        beat = copy.deepcopy(EXAMPLES["heartbeat"]["examples"][0]); beat["status"] = "down"; cases.append(("heartbeat", beat))  # 'down' is derived by the reader, never sent
        res = copy.deepcopy(EXAMPLES["research_result"]["examples"][0]); del res["code_version"]; cases.append(("research_result", res))
        cases.append(("research_task", {"job_key": "data.coverage"}))                                                   # run_id is mandatory (may be null)
        for group, payload in cases:
            self.assertNotEqual(check(schema_of(group), payload), [], f"{group}: {payload}")

    def test_envelope_schema_still_wraps_payload_as_object(self):
        env = json.loads((C / "envelope/v1/envelope.schema.json").read_text())
        self.assertEqual(env["properties"]["payload"]["type"], "object")
        self.assertIn("idempotency_key", env["required"])


if __name__ == "__main__":
    unittest.main()
