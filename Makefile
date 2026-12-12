.PHONY: doctor bus-reset ui-shots rust-it init up down check verify test-research test-rust test-web test-js guardrails seed sim-sample fmt bootstrap-web app ui-preview fixtures tick-dry screenshots ui-smoke ui-smoke-edge edge-check return demo demo-reset db-backup db-restore

# Registry row for this project (ports, domain): ~/projects/_workspace/registry.txt
WEB_PORT ?= $(shell sed -n 's/^WEB_PORT=//p' .env 2>/dev/null || echo 1003)
WEB_PORT := $(if $(WEB_PORT),$(WEB_PORT),1003)

# Container user: keeps files created inside containers owned by the developer, not root.
UID_GID := $(shell id -u):$(shell id -g)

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

rust-it: ## R-033: integration tests of meme-bus against the NATS from compose
	docker compose run --rm rust sh -c "cargo test -p meme-bus --test nats_it -- --test-threads=1"

test-web: ## Laravel tests (filter with FILTER=..., e.g. make test-web FILTER=tests/Feature/Bus)
	docker compose run --rm --user $(UID_GID) web-tools sh -c 'php artisan test $(FILTER)'

test-js: ## vue-tsc --noEmit + production build of the Vue shell
	docker compose run --rm node-tools sh -c 'npx vue-tsc --noEmit && npm run build'

guardrails: ## the three CI guardrails, runnable locally (task I-002)
	@! git ls-files | grep -E '(^|/)\.env$$|\.pem$$|\.key$$|keypair.*\.json$$|(^|/)id\.json$$' || (echo "FAIL secrets: a .env/key file is tracked"; exit 1)
	@! git grep -nEI '(BEGIN (RSA|EC|OPENSSH) PRIVATE KEY|sk-[A-Za-z0-9]{32,})' -- . ':!.github/workflows/ci.yml' || (echo "FAIL secrets: key material in the tree"; exit 1)
	@! grep -RnE 'SystemTime|Instant::now|std::thread|tokio|rand::|HashMap|f32|f64' services/rust/crates/sim-core/src || (echo "FAIL determinism: sim-core must stay pure"; exit 1)
	@grep -q "'enabled' => false" apps/web/config/memeos.php || (echo "FAIL live execution flag is not false"; exit 1)
	@echo "guardrails: OK (secrets, determinism boundary, live execution flag)"

verify: ## task I-002: every gate, in order, stopping at the first failure
	@bash scripts/verify.sh

seed: ## task W-003: demo accounts, one per role (local/testing only)
	docker compose run --rm --user $(UID_GID) web-tools php artisan db:seed --force

sim-sample: ## deterministic replay of the sample dataset; run twice - result_hash must be identical
	docker compose run --rm rust cargo run -q -p sim-runner -- /workspace/contracts/fixtures/market_events_sample.jsonl /workspace/contracts/fixtures/run_config_sample.json

bootstrap-web: ## task W-001
	./scripts/bootstrap-web.sh

app: ## Laravel stack: web, horizon, reverb, bus-relay, scheduler, sim-runner, research-worker -> http://localhost:8000/os
	@# W-030: the app profile runs on built assets. Build them once when the manifest is missing.
	@if [ ! -f apps/web/public/build/manifest.json ]; then \
		echo "== public/build/manifest.json is missing: building assets"; \
		docker compose run --rm node-tools sh -c 'npm ci --silent && npm run build'; \
	fi
	@# A stale public/hot file makes @vite point at a dev server that is not running -> white screen.
	@if [ -f apps/web/public/hot ] && ! docker compose ps --status running 2>/dev/null | grep -q 'memeos-vite-1'; then \
		echo "== stale apps/web/public/hot removed (no vite dev server running)"; \
		rm -f apps/web/public/hot; \
	fi
	docker compose --profile app up -d

fixtures: ## regenerate every generated contract artefact (must leave `git diff` empty)
	docker compose run --rm research sh -c 'python tools/gen_fill_vectors.py && python tools/gen_sample_events.py && python tools/gen_planner_vectors.py && python tools/gen_ui_fixtures.py && python ../../scripts/build_ui_preview.py'

ui-preview: ## static preview of all screens with dummy data -> ui-preview/index.html (no Docker needed: python3 scripts/build_ui_preview.py)
	python3 scripts/build_ui_preview.py

tick-dry: ## what would the analytics planner start right now?
	docker compose run --rm --user $(UID_GID) web-tools php artisan analytics:tick --dry-run

screenshots: ## task F-003: 12 sections + Build progress, 1440x900, into reports/sprint-01/screens
	docker compose run --rm --user $(UID_GID) screenshots

ui-smoke: ## task F-030: browser pass over all 12 sections + Build progress, internal base URL
	docker compose --profile tools run --rm screenshots node scripts/ui-smoke.mjs \
		--base http://web:8000 --label internal --out reports/sprint-04/screens/internal

doctor: ## task I-039: read-only health report (containers, ports, bus counters, outbox/DLQ, migrations, disk)
	sh scripts/doctor.sh

bus-reset: ## task I-039 (dev only): drain streams, recreate consumers, clear inbox and unsent outbox
	sh scripts/bus-reset.sh

ui-shots: ## task F-116: 1440x900 shots of every block-V route + reports/sprint-03/gallery.html
	docker compose --profile tools run --rm screenshots node scripts/os-shots.mjs

ui-smoke-edge: ## task F-030: the same pass through https://memeos.local (through the shared edge proxy)
	docker compose --profile tools run --rm screenshots node scripts/ui-smoke.mjs \
		--base https://memeos.local --label edge --out reports/sprint-04/screens/edge

# Layer boundaries: the shared proxy, ports 80/443/2019, hosts, WSL and the Docker daemon belong to the
# owner of the machine (see ~/projects/_workspace/WORKSPACE-RULES.md). This target only reads our own
# stack, and never runs or reloads the shared proxy.
edge-check: ## read-only: our app on 127.0.0.1:$(WEB_PORT) and the site through the shared proxy
	@curl -s -o /dev/null -w '  app 127.0.0.1:$(WEB_PORT) -> %{http_code}\n' http://127.0.0.1:$(WEB_PORT)/login --max-time 10 || true
	@curl -sk -o /dev/null -w '  https://memeos.local/login -> %{http_code}\n' https://memeos.local/login --max-time 10 || true
	@# F-030: a 200 proves nothing, the browser pass through the domain proves the screen renders.
	@$(MAKE) --no-print-directory ui-smoke-edge

return: ## archive for the lead: make return ID=S01
	python3 scripts/patchkit.py return --id $(ID)

check: test-research test-rust test-web ## the gate every PR must pass locally

# ---- I-035: one command from a clean clone to a working demo -----------------------------------------
# `make demo` is the OWNER-facing entry point (docs/OWNER-QUICKSTART.md). It is deliberately idempotent:
# running it on a half-built stack fixes what is missing instead of starting over, and it never deletes
# data unless you ask for `make demo-reset`. It does not touch ports 80/443 or the shared edge proxy.
demo: ## from a clean clone to a working demo (idempotent; safe to re-run)
	@bash scripts/demo.sh

demo-reset: ## demo, but first throw the local database away (destructive: this is the reset button)
	@bash scripts/demo.sh --reset

# ---- I-036: local database backup and restore --------------------------------------------------------
# A backup is a real custom-format archive written by pg_dump inside the postgres container, and the script
# proves pg_restore can read it before it claims success. Dumps live outside git, in data/backups/.
db-backup: ## dump the local database to data/backups/memeos-<utc>.dump (proves it is restorable)
	@bash scripts/db-backup.sh

db-restore: ## DESTRUCTIVE: replace the local database from a dump (make db-restore FILE=data/backups/...)
	@test -n "$(FILE)" || (echo "usage: make db-restore FILE=data/backups/memeos-<utc>.dump"; exit 2)
	@bash scripts/db-restore.sh "$(FILE)"
