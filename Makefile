.PHONY: init up down check test-research test-rust test-web sim-sample fmt bootstrap-web app ui-preview fixtures tick-dry return

init: ## first run
	@test -f .env || cp .env.example .env
	docker compose up -d

up:
	docker compose up -d

down:
	docker compose down

test-research: ## Python reference model + contract fixtures
	docker compose run --rm research

test-rust: ## fmt + clippy + tests for the Rust workspace
	docker compose run --rm rust sh -c 'cargo fmt --all -- --check && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace'

test-web: ## Laravel tests (after W-001)
	docker compose run --rm web-tools php artisan test

sim-sample: ## deterministic replay of the sample dataset; run twice - result_hash must be identical
	docker compose run --rm rust cargo run -q -p sim-runner -- /workspace/contracts/fixtures/market_events_sample.jsonl /workspace/contracts/fixtures/run_config_sample.json

bootstrap-web: ## task W-001
	./scripts/bootstrap-web.sh

app: ## Laravel stack: web, horizon, reverb, bus-relay, scheduler, vite -> http://localhost:8000/os
	docker compose --profile app up -d

fixtures: ## regenerate every generated contract artefact (must leave `git diff` empty)
	docker compose run --rm research sh -c 'python tools/gen_fill_vectors.py && python tools/gen_sample_events.py && python tools/gen_planner_vectors.py && python tools/gen_ui_fixtures.py && python ../../scripts/build_ui_preview.py'

ui-preview: ## static preview of all screens with dummy data -> ui-preview/index.html (no Docker needed: python3 scripts/build_ui_preview.py)
	python3 scripts/build_ui_preview.py

tick-dry: ## what would the analytics planner start right now?
	docker compose run --rm web-tools php artisan analytics:tick --dry-run

return: ## archive for the lead: make return ID=S01
	python3 scripts/patchkit.py return --id $(ID)

check: test-research test-rust ## the gate every PR must pass locally (add test-web after W-001)
