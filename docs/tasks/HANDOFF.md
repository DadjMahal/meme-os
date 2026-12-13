## [ПОМІЧНИК] Sprint 02 — 2026-12-08

Стан: **блок 0 частково**, решта блоків не почата. Нижче — рядок статусу для кожної з 66 задач
(логіка: «має працювати» не є статусом; `partial` означає, що саме бракує).

| Задача | Статус | Що зроблено / чого бракує |
|---|---|---|
| W-030 | done | `trustProxies` зі списку `TRUSTED_PROXIES` (без зірочок), `APP_URL=https://memeos.local`, `make app` збирає асети й прибирає застарілий `public/hot`; `asset_check` 3×mixed-content → `RESULT: OK`; 3 feature-тести |
| I-037 | in progress | вимір часу життя WSL за завданням (`scripts/host/wsl-lifetime.sh`); до виміру гіпотеза ліда не підтверджена й не спростована |
| R-033 | done | крейт `meme-bus` у workspace (`crates/meme-bus`), `cargo build` + `clippy -D warnings` чисті, **3/3 інтеграційні тести проти справжнього NATS** (publish+дедуплікація, відсутній стрім, недоступний сервер), ціль `make rust-it`; лог `reports/sprint-02/R-033.log` |
| R-032 | done |  на ; веб-бік читає через ; **R-034: PASS 5/5** (5 запусків, рестарт  посеред польоту, пізній старт споживача, , DLQ 0) —  |
| W-034 | done | публікація йде через офіційний `basis-company/nats` 1.2.9 з **HPUB-заголовками** (`Message\Payload`, `Nats-Msg-Id`), ack JetStream читається core-запитом; `NatsBusTransportTest` 4/4, дедуплікація другого публікування з тим самим id підтверджена сервером (тест містив інвертоване очікування `afterFirst + 1` — виправлено на `afterFirst`, це виправлення багу тесту, а не підгонка); власний сокет-код у транспорті видалено (Q-12) |
| W-033 | done | `php artisan sim:reap` (кожну хвилину через `Schedule`): запуск у `queued`/`accepted`/`running` довше `MEMEOS_SIM_DEADLINE_S` (типово 900 с) закривається як `failed` + `deadline_exceeded`, закриття пише audit; `--dry-run`; `SimReaperTest` 3/3; повний PHP 169/169 |
| F-030 | done | `make ui-smoke` — Playwright, 12 розділів + Build progress, два проходи (`http://web:8000` і `https://memeos.local`), перевірка консолі/запитів/`#app`/кількості віджетів і бейджів; негативний прогін падає (лог є) |
| W-031 | done | контракти `consumers.json` + `nats-init`; приймання ADR-0014 доведено R-034: після прогонів `num_ack_pending=0`, DLQ порожній, команди переживають рестарт споживача |
| R-031 | done | durable pull-споживачі, явні ack; приймання доведено R-034 (PASS 5/5) |
| I-030 | not started | runtime-образи, healthcheck'и й `depends_on: service_healthy` не зроблено |
| I-031 | not started | розслідування «контейнери зупиняються / DNS до nats зникає» не оформлено; спостереження зібрані в HANDOFF нижче |
| R-030a | done | наскрізний прогін 5/5 з  = файловий replay; прогін із рестартом і з пізнім стартом споживача — теж PASS () |
| P-001 | not started | research-worker у режимі NATS не початий; durable-споживач `research-worker` уже створюється `nats-init` |
| I-032 | done | перевірено `schtasks`: задачі «MEME OS local site health» **немає** (видалено 2026-12-07); стан зведено в `docs/ops/EDGE.md` |
| I-033 | partial | CI спрацьовує і на `push` у `sprint-*` (раніше лише `main`), `nats-box` запінено на `0.16.0`; `timescaledb` **лишився `latest-pg16`** свідомо: пін на 2.17.2 зламав наявний том (дані ініціалізовані розширенням 2.32.2, `could not access file $libdir/timescaledb-2.32.2`) — пін вимагає міграції тому, це окреме рішення ліда |
| R-010 | done | crates/ingestor: trait Source + синтетичне джерело; tests/golden.rs — вивід побайтово дорівнює contracts/fixtures/market_events_sample.jsonl (3/3) |
| R-011 | done | publisher.rs: MARKET_EVENTS з Nats-Msg-Id=event_id, обмежений канал; повторний прогін не додав жодного повідомлення (стрім 124=124), жоден UI-ресурс не перемкнено |
| R-040 | done | contracts/synth/v1 (schema + demo + tiny) і crates/ingestor/src/scenario.rs: детермінований ГПВЧ sim-core::splitmix64, cpmm-v1 у цілих, архетипи organic/pump_dump/rug/sniper/wash_ring, дефекти постачання (пропуск, запізнілі, виправлення); scenario_it 7/7 |
| R-041 | done | ingestor serve: віртуальний годинник зі speed, курсор на томі, обмежений канал, heartbeat; сервіс ingestor у профілі app; пауза/старт з Operations (operations.manage + audit, IngestorControlTest 4/4); приймання: kill -9 на 2147 події -> після рестарту стрім 2914 = 2914 згенерованих, пауза тримала 18 с — reports/sprint-03/R-041.log |
| R-042 | done | crates/ingestor/src/record.rs: джерело «запис» через той самий trait Source; record_it 3/3 — round-trip побайтово, потік дорівнює market_events_sample.jsonl, порядок файлу збережено |
| R-012 | done | crates/ingestor/src/gaps.rs: provider_gap по кожнорму пулу (вікно без знімка), delayed за T1-T0, corrected за ревізією; gaps_it 3/3 — знайдено рівно всі пропуски сценарію, на чистому потоці нуль хибних |
| W-032 | done | meta.origin у кожній відповіді (real/synthetic/mixed), SYNTHETIC-чип на панелі й банер у шапці; ResourceOriginTest 4/4, PHP 180/180, ui-smoke 16/16 |
| F-031 | not started | дві шкали Build progress не зроблено |
| D-010 | done | store-writer пише market_events ідемпотентно (реплей: 3038 рядків = 3038 distinct event_id, стрім 5952->8866), ролі ADR-0019 4/4, market.pulse live 5/5 + p95 5.8 мс через HTTP kernel (bench-pulse.php), PHP 193/193, ui-smoke 16/16; відкрито: p95 не через сокет, бейдж не перезнятий — reports/sprint-03/D-010.log |
| D-011 | done | `market.new_pools` live: `GET /api/v1/market/pools/new` читає `market_events` (найновіший пул першим, ліквідність — з відкриваючого знімка, не з поточного), `MarketNewPoolsLiveTest` 5/5, p95 10.2 мс, знімок із бейджем LIVE — `reports/sprint-03/D-011.log` |
| D-012 | done | `market.liquidity_changes` live: `GET /api/v1/market/liquidity-changes` рахує зміну quote-резерву між найновішим знімком і найновішим, що старший за годину (вікно від стрічки, не від годинника); один знімок -> `null` + нотатка, не 0 %; `MarketLiquidityChangesLiveTest` 5/5, p95 3.4 мс — `reports/sprint-03/D-012.log` |
| W-020 | done | `market.tokens` live: `GET /api/v1/market/tokens` (ліквідність з найновішого знімка, обсяг за годину стрічки, `holders` = різні гаманці, `safety` = **null** до `baseline-v0`); `MarketTokensLiveTest` 6/6, p95 10.7 мс; Market Radar тепер 3/3 LIVE — `reports/sprint-03/W-020.log` |
| D-013 | done | `data.coverage` читає за `dataset_ref` (резолвер із білим списком коренів, відмова на `..`/абсолютний шлях/порожній файл), задача ввімкнена з `params`; research-worker у режимі NATS (`serve.py`, durable pull + явні ack, офіційний `nats-py`); запуск за розкладом -> `succeeded`, покриття пулу з відомим пропуском = 5 000 bps як у тесті; знайдено й закрито справжню причину «expired» — Horizon не слухав чергу `analytics`; Python 84/84, PHP 209/209 — `reports/sprint-03/D-013.log` |
| AN-005 | done | `pulse-rollup` (Rust) сам звітує `market.pulse_rollup` у `analysis_runs`: вікно рахується тією ж арифметикою, що в `RunPlanner`; рядки щохвилини зі `status=succeeded`, `executor=rust`; зупинка на 3 хвилини -> наступний рядок `missed_windows=3`, пропущені вікна відсутні в журналі; Rust 5/5, Python 84/84, PHP 209/209 — `reports/sprint-03/AN-005.log` |
| D-040 | done | вимірювання ADR-0003 (`scripts/d040-measure.sh`, boot_id однаковий на початку й у кінці): 24 год = 69 936 подій / 40 MB, 7 діб = 489 552 / **291 MB** (heap 123, індекси 169); p95 — pulse 20.4 -> 77.7 мс, new_pools 108 -> 924 мс, tokens 143 -> 938 мс, **liquidity_changes 974 мс -> 13 024 мс**; повільний запит = `distinct on (pool_ref)` над 163 184 знімками, external merge sort 17 MB; рекомендація — гіпертаблиць не вводити, спершу переписати liquidity-changes під індексний скан — `reports/sprint-03/D-040.md` |
| P-040 | done | `scripts/p040-evaluate.py` — єдиний читач прихованої розмітки (файл поза репо, ADR-0015): rug recall 1.0 / precision 0.5 (правило ловить і pump_dump, що теж витік ліквідності), rings recall 1.0 / precision 0.33 (граф без напрямку ребер), snipers precision 1.0 / recall 0.5 (поріг 5 угод), розумні гаманці — 2/2 у топ-квартилі рейтингу, медіанна позиція 3 з 19; параметри під розмітку НЕ підганялися — `reports/sprint-03/P-040.md` |
| S-030 | done | зліпок датасету: `sim:snapshot` пише MarketEvent v1 JSONL у `data/local/datasets/<sha256>.jsonl` + маніфест, sim-runner звіряє `dataset_hash` і відмовляє з `dataset_hash_mismatch`; два прогони на зліпку 62868c93… (3 038 подій) дали однаковий `result_hash` 03c8f368…, зокрема після рестарту sim-runner; `DatasetSnapshotTest` 5/5 — `reports/sprint-03/S-030.log` |
| R-030 | done | повний режим sim-runner: пише `paper_orders`/`paper_fills` (роль `memeos_sim`) ідемпотентно (`on conflict do nothing`), рядки пишуться до події `completed`, кількості звіряються з БД; прогін 2659f0fc: event 352 замовлень = 352 рядків, повторна доставка не додала нічого; `progress` 0/3038 дійшов до Laravel — `reports/sprint-03/R-030.log` |
| D-011 | done | GET /api/v1/market/pools/new читає market_events (нові пули першими, ліквідність з відкриваючого знімка), MarketNewPoolsLiveTest 5/5, origin synthetic/mixed/real, порожня БД -> порожня таблиця, p95 10.2 мс, знімок market-radar.png з бейджем LIVE, PHP 198/198 — reports/sprint-03/D-011.log |
| D-012 | done | GET /api/v1/market/liquidity-changes: зміна quote-резерву між найновішим знімком і найновішим старшим за годину, вікно від стрічки; один знімок -> null + note; MarketLiquidityChangesLiveTest 5/5, PHP 203/203, p95 3.4 мс, знімок market-radar.png з двома LIVE — reports/sprint-03/D-012.log |
| W-020 | done | GET /api/v1/market/tokens: рядок на токен (ліквідність з найновішого знімка, обсяг за годину стрічки, holders = різні гаманці, safety = null до baseline-v0); MarketTokensLiveTest 6/6, PHP 209/209, p95 10.7 мс, market-radar.png = 3/3 LIVE, 0 console errors — reports/sprint-03/W-020.log |
| D-013 | done | data.coverage читає за dataset_ref (білий список коренів, відмова на .., абсолютний шлях, порожній файл), задача ввімкнена з params; research-worker у NATS-режимі (durable pull + явні ack, nats-py); запуск за розкладом succeeded; покриття пулу з відомим пропуском = 5000 bps як у тесті; причина expired — Horizon не слухав чергу analytics, додано config/horizon.php; Python 84/84, PHP 209/209 — reports/sprint-03/D-013.log |
| AN-005 | done | pulse-rollup (Rust) сам звітує market.pulse_rollup: вікно тією ж арифметикою, що RunPlanner, рядок щохвилини status=succeeded executor=rust з metrics, dedupe_key як у планувальника; зупинка 3 хв -> missed_windows=3 і пропущені вікна відсутні; Rust 5/5, Python 84/84, PHP 209/209 — reports/sprint-03/AN-005.log |
| D-040 | done | d040-measure.sh + raw log: 24h=69936 подій/40MB, 168h=489552/291MB (heap 123+індекси 169); p95 pulse 20.4->77.7, new_pools 108->924, tokens 143->938, liquidity_changes 974->13024 мс; повільний план = distinct on(pool_ref) над 163184 знімками з external merge sort 17MB; рекомендація: без гіпертаблиць, спершу переписати liquidity-changes; boot_id однаковий — reports/sprint-03/D-040.md |
| D-020 | done | wallets.ranking live: FIFO PnL/win rate/median hold/trades/copyability з an_metrics+an_scores, сортування за PnL; IntelligenceLiveTest 10/10 (ranking), Python test_baseline 21/21; job wallet.score_recompute увімкнено — reports/sprint-03/N-block.log |
| W-021 | done | wallets.profile live: пари з an_metrics/an_scores, невідома метрика = null (не 0), first seen з market_events; IntelligenceLiveTest профіль — 219 PHP/1913 assertions — reports/sprint-03/N-block.log |
| D-021 | done | wallets.equity_curve live: кумулятивний realized PnL за добу з sell-подій, індексовано по днях; лін. серія у форматі фікстури — reports/sprint-03/N-block.log |
| D-022 | done | wallets.hold_time_hist live: сім фіксованих бакетів з an_metrics hold_bucket_s, порожні бакети = 0 робіт (не вигадані) — reports/sprint-03/N-block.log |
| D-023 | done | tokens.dossier live: kv з компонентів останнього score-рядка + ліквідність/холдери/обсяг/треди; невідоме = null — reports/sprint-03/N-block.log |
| D-024 | done | tokens.subscores live: Safety/Momentum/Quality 0-100 з baseline-v0, null-скор завжди з причиною ('no liquidity yet'); job token.risk_refresh увімкнено — reports/sprint-03/N-block.log |
| D-025 | done | tokens.timeline live: ціна з swap-подій по хвилинах, індексована до 100 (подвоєння = 200) — reports/sprint-03/N-block.log |
| D-026 | done | fraud.clusters live: зв'язні компоненти графа гаманців (синхронні купівлі + спільне фінансування), stable cluster_key з sha256; job fraud.graph_refresh увімкнено — reports/sprint-03/N-block.log |
| D-030 | done | candidates.new live: усі пороги одночасно (20 SOL ліквідності, 5 SOL обсягу, 30 холдерів, safety 40); токен, що не проходить один поріг, відсутній — reports/sprint-03/N-block.log |
| D-031 | done | risk.alerts live: рядки з an_alerts (liquidity_drop тощо), dedupe_key один на вікно — reports/sprint-03/N-block.log |
| P-040 | done | scripts/p040-evaluate.py + reports/sprint-03/P-040.md: rug recall 1.0/precision 0.5, rings recall 1.0/precision 0.33, snipers precision 1.0/recall 0.5, smart wallets 2/2 у топ-квартилі (медіана 3 з 19); розмітка поза репо, параметри не підганялися; JSON — reports/sprint-03/P-040.json |
| F-032 | not started | — |
| S-030 | done | sim:snapshot -> MarketEvent v1 JSONL у data/local/datasets/<sha256>.jsonl + маніфест; StartSimulation несе dataset_hash, sim-runner звіряє й відмовляє (dataset_hash_mismatch); два прогони на зліпку 62868c93 (3038 подій) = однаковий result_hash 03c8f368, у т.ч. після рестарту; DatasetSnapshotTest 5/5 — reports/sprint-03/S-030.log |
| R-030 | done | повний режим sim-runner: пише paper_orders/paper_fills (роль memeos_sim) ідемпотентно, рядки до події completed, кількості звірені з БД; прогін 2659f0fc: 352 замовлення в події = 352 рядків, повторна доставка не додала рядків; progress 0/3038 дійшов до Laravel; Rust 11/11, PHP 224/1923 — reports/sprint-03/R-030.log |
| S-010 | done | performance.summary live: GET /api/v1/performance/summary рахує 6 плиток із завершених прогонів вікна (P&L = final - start cash, fill rate з counters, сер. затримка, drawdown за run-level кривою, кількість прогонів, break-even null); PerformanceSummaryLiveTest 6/6, p95 3.9 мс; панель додано в Command Center з бейджем LIVE - reports/sprint-03/M-block.log |
| S-011 | done | simulations.latency_curve live: серія = прогони на тому самому зліпку з тим самим config, різні лише latency.added_delay_us (ключ експерименту = sha256 відсортованого config без latency/run_id/dataset_*); прогін без пари = одна точка + нотатка; SimulationCurvesLiveTest 5/5, p95 6.4 мс; демо: 5 прогонів 0/100/250/500/1000 мс - reports/sprint-03/M-block.log |
| S-012 | done | simulations.comparison live: baseline рахується з власних paper_fills (додає назад trading_fee_in/adverse_buffer_out + network_fee_native), третя колонка = realized_pnl_quote з an_metrics або null; drawdown null (один прогін не дає внутрішнього); SimulationCurvesLiveTest 5/5, p95 5.1 мс; Simulation Lab показує найновіший прогін - reports/sprint-03/M-block.log |
| W-022 | done | strategies.list live + POST /strategies/{id}/versions під strategies.edit з audit; версія незмінна (немає update/delete, повторний POST того самого config повертає наявну версію), невідомий id -> 404; StrategyVersionsTest 6/6, PHP 241/1991, p95 2.0 мс - reports/sprint-03/W-022.log |
| S-020 | done | S-020..S-023 land as one block (reports/sprint-03/L-block.log). budget.ladder live: GET /api/v1/budget/ladder — one row per budget of the newest family of runs (same snapshot + strategy + config, differing only in strategy.order_size_quote), a second run at the same size replaces the first instead of repeating it, ROI is on the deployed amount, a budget where nothing filled is executable=no with the reason (never 0 %). budget.return_chart live: the same rungs as ROI bars, a non-executable budget is a null bar. budget.cost_breakdown live: DEX fee + network fee + adverse buffer from paper_fills (fee and buffer converted to quote at the fill's own price), Total = the sum of the three and the test asserts that; price impact is deliberately not a fourth row because cpmm-v1 already applies it inside amount_out — the note says so. strategies.experiments live: run groups keyed by snapshot (read from the row) + strategy + config, gate derived (pass/fail by the best run, null while nothing filled). BudgetLabTest 7/7, full PHP 248/2025, p95 ladder 5.6 ms / chart 4.5 ms / breakdown 9.1 ms / experiments 5.6 ms. Demo sweep on the 62868c93 snapshot: 0.001/0.1/0.5/1/2 SOL → 545.6/535.0/253.2/181.1/−45.7 % ROI, cost breakdown 0.000223421 + 0.000000709 + 0.000374240 = 0.000598371 SOL per trade. /os/budget-lab 3/3 LIVE, /os/strategy-lab 2/2 LIVE, 0 console errors through https://memeos.local. |
| S-021 | done | S-020..S-023 land as one block (reports/sprint-03/L-block.log). budget.ladder live: GET /api/v1/budget/ladder — one row per budget of the newest family of runs (same snapshot + strategy + config, differing only in strategy.order_size_quote), a second run at the same size replaces the first instead of repeating it, ROI is on the deployed amount, a budget where nothing filled is executable=no with the reason (never 0 %). budget.return_chart live: the same rungs as ROI bars, a non-executable budget is a null bar. budget.cost_breakdown live: DEX fee + network fee + adverse buffer from paper_fills (fee and buffer converted to quote at the fill's own price), Total = the sum of the three and the test asserts that; price impact is deliberately not a fourth row because cpmm-v1 already applies it inside amount_out — the note says so. strategies.experiments live: run groups keyed by snapshot (read from the row) + strategy + config, gate derived (pass/fail by the best run, null while nothing filled). BudgetLabTest 7/7, full PHP 248/2025, p95 ladder 5.6 ms / chart 4.5 ms / breakdown 9.1 ms / experiments 5.6 ms. Demo sweep on the 62868c93 snapshot: 0.001/0.1/0.5/1/2 SOL → 545.6/535.0/253.2/181.1/−45.7 % ROI, cost breakdown 0.000223421 + 0.000000709 + 0.000374240 = 0.000598371 SOL per trade. /os/budget-lab 3/3 LIVE, /os/strategy-lab 2/2 LIVE, 0 console errors through https://memeos.local. |
| S-022 | done | S-020..S-023 land as one block (reports/sprint-03/L-block.log). budget.ladder live: GET /api/v1/budget/ladder — one row per budget of the newest family of runs (same snapshot + strategy + config, differing only in strategy.order_size_quote), a second run at the same size replaces the first instead of repeating it, ROI is on the deployed amount, a budget where nothing filled is executable=no with the reason (never 0 %). budget.return_chart live: the same rungs as ROI bars, a non-executable budget is a null bar. budget.cost_breakdown live: DEX fee + network fee + adverse buffer from paper_fills (fee and buffer converted to quote at the fill's own price), Total = the sum of the three and the test asserts that; price impact is deliberately not a fourth row because cpmm-v1 already applies it inside amount_out — the note says so. strategies.experiments live: run groups keyed by snapshot (read from the row) + strategy + config, gate derived (pass/fail by the best run, null while nothing filled). BudgetLabTest 7/7, full PHP 248/2025, p95 ladder 5.6 ms / chart 4.5 ms / breakdown 9.1 ms / experiments 5.6 ms. Demo sweep on the 62868c93 snapshot: 0.001/0.1/0.5/1/2 SOL → 545.6/535.0/253.2/181.1/−45.7 % ROI, cost breakdown 0.000223421 + 0.000000709 + 0.000374240 = 0.000598371 SOL per trade. /os/budget-lab 3/3 LIVE, /os/strategy-lab 2/2 LIVE, 0 console errors through https://memeos.local. |
| S-023 | done | S-020..S-023 land as one block (reports/sprint-03/L-block.log). budget.ladder live: GET /api/v1/budget/ladder — one row per budget of the newest family of runs (same snapshot + strategy + config, differing only in strategy.order_size_quote), a second run at the same size replaces the first instead of repeating it, ROI is on the deployed amount, a budget where nothing filled is executable=no with the reason (never 0 %). budget.return_chart live: the same rungs as ROI bars, a non-executable budget is a null bar. budget.cost_breakdown live: DEX fee + network fee + adverse buffer from paper_fills (fee and buffer converted to quote at the fill's own price), Total = the sum of the three and the test asserts that; price impact is deliberately not a fourth row because cpmm-v1 already applies it inside amount_out — the note says so. strategies.experiments live: run groups keyed by snapshot (read from the row) + strategy + config, gate derived (pass/fail by the best run, null while nothing filled). BudgetLabTest 7/7, full PHP 248/2025, p95 ladder 5.6 ms / chart 4.5 ms / breakdown 9.1 ms / experiments 5.6 ms. Demo sweep on the 62868c93 snapshot: 0.001/0.1/0.5/1/2 SOL → 545.6/535.0/253.2/181.1/−45.7 % ROI, cost breakdown 0.000223421 + 0.000000709 + 0.000374240 = 0.000598371 SOL per trade. /os/budget-lab 3/3 LIVE, /os/strategy-lab 2/2 LIVE, 0 console errors through https://memeos.local. |
| A-010 | done | провайдер `local-stub` за ADR-0021. `Domain/AI/Adapters/LocalStubAdapter.php` — детермінований, без мережі: відповідь будується з fact sheet останнього user-повідомлення, title завжди `STUB — …`, цитовані числа копіюються з фактів дослівно. `Support/DatabaseAdapterFactory.php` (type→adapter, невідомий тип = NotConfigured, не тихий stub), `DatabaseRouteRepository.php` (task+model+provider усі enabled), `DatabaseUsageRecorder.php` (лише метадані, spec 13.2). `MemeOsServiceProvider` додав три відсутні біндинги — до цього `TaskRouter` не міг виконати жодного виклику. `AiCatalogSeeder` — єдиний провайдер у сидері, `secret_ref = NULL`, `type = local`. AiControlTest 11/11: той самий набір фактів двічі дає побайтово той самий текст, і `Http::assertNothingSent()` доводить, що жодного мережевого виклику не було — reports/sprint-03/A-block.log |
| A-003 | done | `ai.models` live: `GET /api/v1/ai/models` читає `ai_providers`/`ai_models`; `secret_ref` ніколи не друкується — рядок показує лише `key: none/configured`, і тест перевіряє, що слова `secret` немає у відповіді. Сидер каталогу без ключів (`AiCatalogSeeder`: secret_ref NULL). AiControlTest 11/11, повний PHP 275/275 — reports/sprint-03/A-block.log |
| A-004 | done | `ai.task_routes` live + `PUT /api/v1/ai/task-routes/{task_key}` під правом `ai.manage` з audit у тій самій транзакції (`ai.task_route_changed`, before/after). Тест ролей: administrator 200, analyst 403. Маршрут, чий провайдер вимкнено, не виконується (route+model+provider усі enabled). AiControlTest 11/11 — reports/sprint-03/A-block.log |
| A-005 | done | `POST /api/v1/ai/providers/{provider}/test` виконує справжній `chat` через адаптер із фактом `probe.sent`, оновлює `health_state`/`health_checked_at` і пише audit `ai.provider_tested`; невідомий провайдер → 404. Для `local-stub` тест доводить детермінізм замість зв'язку: `Http::assertNothingSent()`. AiControlTest 11/11 — reports/sprint-03/A-block.log |
| A-006 | done | `ai.usage` live: агрегати з `ai_requests`. Порожній журнал дає справжні нулі з лічильників, а вартість — `null`: `sum()` над порожньою множиною повертає 0, тому стоїть явна перевірка `count() === 0 ? null : sum()`. Після одного виклику лічильники ненульові. AiControlTest 11/11 — reports/sprint-03/A-block.log |
| AN-020 | done | `analytics.budgets` live: `GET /api/v1/analytics/budgets` рахує плитки з `analysis_runs` і `analysis_job_states` — того самого журналу, який читає планувальник. Ліміт агентів підсумовується лише з УВІМКНЕНИХ задач каталогу (вимкнена не може витрачати), тож «cap 298, used 0» більше не показується. Тест звіряє значення з журналом і окремо доводить, що відсутній ліміт — це не нуль. AnalyticsLiveResourcesTest 8/8 — reports/sprint-03/A-block.log |
| AN-003 | done | тригери `event`: новий `Domain/Analytics/EventTrigger.php` викликається з `BusConsumeCommand` після `InboxProcessor::APPLIED`. Дебаунс не окремий таймер — `RunPlanner` згортає `now` у `floor(now/debounce_s)*debounce_s` і кладе бакет у `dedupe_key`, тому друга подія вікна програє гонку за claim. Приймальний тест: 100 подій `market.events.v1.swap` у одному 300-с вікні → рівно 1 `analysis_runs` рядок; сусідній бакет → другий запуск із іншим `dedupe_key`; сторонній subject → 0; пауза не пробивається. Виклик обгорнутий у try/catch, щоб аналітика не могла зірвати вже закомічену подію. EventTriggerTest 4/4 — reports/sprint-03/A-block.log |
| AN-021 | done | `AgentRunner` підключено до `RunAnalysisJob` (executor `ai_agent`). Новий `Agents/FactSheet.php` будує факти per job key (wallets.*, tokens.*, fraud.*, sim.*, strategies.*, market.*) — агент бачить лише свої факти. `AgentRunner` тепер повертає `model_ref = providerKey/modelId` замість `unknown`. Успіх → рядок `insights` з `ai_interpretation`; відмова fact-gate → run `rejected` + insight із причиною; AI недоступний → `failed` з `ai_unavailable`, детермінована частина системи не ламається (spec 18.1). AgentJobTest 4/4 — reports/sprint-03/A-block.log |
| AN-030 | done | `analytics.insights` live: `GET /api/v1/analytics/insights` показує `ai_interpretation` рядки з `model_ref`, булевим `stub` і бейджем `STUB — не справжній AI`; бейдж виводиться з типу провайдера (`ai_providers.type = local`), а не з прапорця, який можна забути виставити. `derived_metric` не називає моделі взагалі. Тести: рядок від stub-а бейджиться, детермінований — ні. rule L. AnalyticsLiveResourcesTest 8/8 — reports/sprint-03/A-block.log |
| AN-031 | done | `fraud.cases` live: `GET /api/v1/fraud/cases` читає `an_alerts` через JOIN з `an_clusters` за `subject_type = cluster`; кейс, чий кластер перераховано й зник, не показується — інакше це звинувачення без доказу, яке неможливо перевірити. Жоден кейс не вигадується: порожня база → порожній список із нотаткою. Тести: кейс посилається на живий кластер; осиротілий кейс не показується. rule L. AnalyticsLiveResourcesTest 8/8 — reports/sprint-03/A-block.log |
| PJ-001 | done | `projects.list` live: `GET /api/v1/projects` читає нові таблиці `projects` + `project_checklist_items` (нова міграція 2026_12_11_000030). Готовність до запуску **виводиться** з чекліста (done/total), не зберігається: проєкт без чекліста має `readiness: null` (невідомо), а не 0 %. Створення (`POST /projects`) і редагування (`PATCH /projects/{key}`) під правом `strategies.edit`, кожна зміна пише audit-рядок (`project.created`, `project.updated`) у тій самій транзакції (P-6). Коду розгортання токенів чи on-chain дій немає — і тест перелічує всі маршрути `/api/v1/projects`, щоб це довести. rule L. ProjectStudioTest 11/11, повний PHP 286/2164 — reports/sprint-03/P-block.log |
| PJ-002 | done | `projects.launch_checklist` live: `GET /api/v1/projects/{key}/launch-checklist` віддає пункти з `project_checklist_items` (порядок за `position`), кожен із станом todo/doing/done, severity і часом виконання. Зміна стану — `PATCH /projects/{key}/checklist/{item}`, право `strategies.edit`, і кожна зміна пише audit `project.checklist_item_changed`; повторне відкриття пункту очищає `done_at` (пункт, який перестав бути виконаним, не має часу виконання). Читач відповідає порожнім списком із нотаткою для невідомого проєкту, мутації — 404. rule L. ProjectStudioTest 11/11 — reports/sprint-03/P-block.log |
| F-020 | not started | — |
| F-033 | not started | — |
| F-034 | not started | — |
| AN-041 | done | каталог 12 з 13: усі agent.* увімкнено, sim.calibration_check лишається off із записаною в каталозі причиною. Кожна з 12 задач має succeeded-запуск від власного тригера (soak: 12/12), включно з agent.performance_analyst, який раніше не міг стартувати взагалі: каталог оголошував sim.evt.v1.completed, а шина публікує sim.evt.v1.<run_id>.completed — EventTrigger тепер канонізує subject. CatalogEnabledTest 8/8, EventTriggerTest 6/6, повний PHP 288/2171 — reports/sprint-03/AN-041.log |
| I-034 | done | reports/sprint-02/I-034.md + reports/sprint-03/I-034-soak.log: 60 хв без нагляду, RESULT: OK. дублікатів вікон 0, завислих 0, outbox pending 0, consumer pending 0, RestartCount 0 за прогін, 12/12 задач мають succeeded від власного тригера, ui-smoke зелений |
| I-035 | done | reports/sprint-02/I-035.md + reports/sprint-02/I-035-demo.log: make demo з чистого клону після make down основного стека, EXIT=0, DEMO READY, GET /login 200, GET /os 200. Прогін знайшов і виправив два дефекти: composer install мусить іти перед збіркою асетів (ziggy), і APP_KEY у .env.example порожній (MissingAppKeyException -> 500) |
| I-036 | done | reports/sprint-03/I-036.log |

### Зміни поза репозиторієм (Sprint 02)

* Планова задача Windows «MEME OS local site health» — **видалена** 2026-12-07 на прохання власника
  (блимала консоллю; періодичність не потрібна, у hosts статичний `127.0.0.1`). Доказ: `schtasks`
  не показує жодної задачі з «MEME/WSL»; стан описано в `docs/ops/EDGE.md`.
* Правила Hyper-V firewall для TCP 80/443/3000/3001/8000 оновлені 2026-12-07 спільним інструментом
  хоста після рестарту WSL (без цього з Windows не було TCP-доступу до доменів). Інструмент чужий,
  файли чужих проєктів не змінювалися.
* Більше нічого поза репозиторієм не змінювалося.

### Що потрібно, щоб закрити блок 0

`R-031`: замінити власний мінімальний NATS-клієнт у `sim-runner` на офіційний `async-nats`
(ADR-0014 п.5 прямо це дозволяє, «вирішує тест»): тест сьогодні показує, що власний клієнт не
отримує JetStream-ack на повторних публікаціях, тому `completed` публікується, але цикл споживання
далі не просувається стабільно. Після цього — 5 прогін `scripts/r031-acceptance.sh`, потім I-030
(runtime-образи), P-001, і далі блоки S → D.

# HANDOFF — журнал передачі

Єдиний канал між помічником і лідом. Нові записи додаються **згори**. Лід бачить тільки цей файл, `reports/` і код у return-архіві, тому кожне твердження має посилання на файл із фактичним виводом.

---

## [ПОМІЧНИК] Sprint 01 — 2026-12-07, гілка `sprint-01`, база `lead/v0.2.0`

**Підсумок одним абзацем:** блоки A, B і D виконані повністю; блок C виконано в Laravel-частині (JetStream-топологія, справжній publish з ack, `bus:consume` з inbox/DLQ/heartbeats, закриття аналітичних запусків результатом дослідження, живі `system.pulse` і `system.services`), але з двох NATS-сервісів доведений лише Laravel-бік: Rust `sim-runner serve` **написаний** (2 unit-тести, clippy чистий), однак наскрізний ланцюг «кнопка → completed з result_hash» у живій системі **не доведений** — у цьому WSL контейнери кілька разів втрачали DNS до сервісу `nats` посеред сценарію, тому R-030a = partial; Python `research-worker` (P-001) **не початий**. Практично: run доходить до `queued`, команда лежить у `sim.cmd.v1.start`. `make verify` зелений (8 кроків, 163 PHP-тести, 47 Python, 11 Rust, vue-tsc 0 помилок), реєстр UI: **7 live / 0 partial / 30 mock з 37**, застосунок відкривається на `https://memeos.local` через спільний edge-проксі (логін `analyst@memeos.local`, пароль `MEMEOS_DEMO_PASSWORD`). Найважливіше побачити ліду: `reports/sprint-01/verify.log`, `reports/sprint-01/screens/` і розділ «Зупинки» нижче.

### Задачі
| ID | Статус | Доказ (`reports/sprint-01/...`) | Примітка |
|---|---|---|---|
| I-001 | done | `I-001.log` | postgres `healthy`, redis/nats `running`, усі порти на `127.0.0.1`; JetStream увімкнений (`/jsz`); томи переживають `down/up` (перевірено таблицею-пробою) |
| P-000 | done | `P-000.log` | 47 тестів OK у контейнері; `make fixtures` не лишає diff |
| R-001 | done | `R-001.log` | fmt + clippy `-D warnings` + 9 тестів; 18/18 fill-векторів; `make sim-sample` двічі однаковий |
| W-001 | done | `W-001.log` | Laravel 12.75 / PHP 8.4.28 / Inertia 2.0 / Vue 3.5 / Node 22.23.5; overlay ліда не зачеплений (`git diff` порожній); `migrate:fresh` на PostgreSQL; 36 mock-маршрутів генеруються з реєстру |
| W-002 | done | `W-002.log` | 8 пунктів приймання = 8 тестів (`tests/Feature/Simulations`, `Feature/Bus`, `Feature/Analytics`) |
| W-003 | done | `W-003.log` | 5 демо-акаунтів, реєстрація = 404, вхід → `/os`, сидер відмовляє поза local/testing, `make seed` |
| I-002 | done | `verify.log`, `I-002.log` | `make verify` = 8 кроків, код 0; `make check` включає `test-web`; CI оновлено тим самим набором |
| F-001 | done | `F-001.log` | 12 розділів 200, невідомий → 404, жодних даних в Inertia-props, бейджі MOCK/LIVE, `null` → `unknown`, 403 → «немає доступу» |
| F-006 | done | `F-006.log` | 37/37 ресурсів + тест «перемкнув mock у live без маршруту → контракт ламається» |
| F-003 | done | `F-003.log` | Playwright (Chromium) у контейнері, 1440×900, 13 знімків; знімки блоку B збережені в `screens/block-b/` |
| F-009 | done | `F-009.log` | `screens/preview/` 13 знімків; 37 віджетів у превью = 37 у реєстрі; `make fixtures` без diff |
| I-003 | done | `I-003.log` | 7 streams за `contracts/nats/streams.json`, повторний запуск нічого не змінює, stream з `exec.>` відхиляється |
| W-004 | done | `W-004.log` | `NatsBusTransport` (власний клієнт: PUB + headers + ack); дубль `Nats-Msg-Id` → 1 повідомлення; NATS недоступний → рядок `pending`, `attempts+1`, після повернення доставлено |
| W-005 | done | `W-005.log` | inbox (унікальний `idempotency_key`), DLQ через outbox, статус лише вперед, `completed` пише `result_hash`/версії/`config_fingerprint`/`summary`/`finished_at`, heartbeat-upsert; усі приклади `bus_examples.json` обробляються |
| R-030a | **partial** | `reports/sprint-01/R-030a.log` | код написано (Rust-режим `sim-runner serve`, 2 unit-тести, clippy чистий, 18/18 + 33/33 вектори не зачеплені), але **e2e не доведено**: середовище WSL/Docker під час прогону кілька разів втрачало DNS до сервісу `nats` (`Name or service not known` / `Connection refused`), контейнери перезапускалися — див. «Зупинки» |
| P-001 | **not started** | — | див. «Зупинки» |
| AN-004 | done | `W-005.log` (розділ research) | 4 гілки + повторна доставка (`tests/Feature/Bus/ResearchResultHandlerTest.php`) |
| W-006 | done | `D-block.log` | web/scheduler/horizon/bus-relay/bus-consumer пишуть heartbeat у БД; правило unknown/down(>30 s)/ok; `system.pulse`, `system.services` → live |
| S-001 | done (UI+API), e2e-частина | `D-block.log` | `GET /simulations` live, `POST /simulations/sample` (analyst 202 / viewer 403), кнопка + опитування 5 с; **завершення запуску потребує R-030a** |
| AN-002 | done | `D-block.log` | `GET /analytics/runs` live; scheduler щохвилини планує `ops.outbox_backlog` |
| W-007 | done | `D-block.log` | `GET /ops/audit-log`, право `operations.manage` (operator 200, analyst 403), без значень секретів |
| W-008 | done | `D-block.log` | `GET /ops/kill-switch`, `POST /ops/ai-pause` (прапорець + audit в одній транзакції), fail-closed («paused» при нечитному прапорці) |
| _блок E_ | не брався | — | умова «A–D повністю done» не виконана (R-030a, P-001) |

### Числа, які лід перевірить першими
* `make verify`: **пройшов**, 8/8 кроків → `reports/sprint-01/verify.log`
* Python: **47** тестів; Rust: **11** тестів (2 contracts + 7 sim-core + 2 sim-runner NATS); PHP: **163** тести (1629 assertions); vue-tsc: **0** помилок
* Спільні вектори fill-моделі в Rust: **18 з 18** (`sim-core::fill::tests::matches_reference_vectors`)
* Спільні вектори планувальника в PHP: **33 з 33** (`tests/Unit/Analytics/RunPlannerVectorsTest.php`)
* `result_hash` двох прогонів sample-replay: `c35b46f5f2d53efbb739ccb4a3a7a277747a7bf454d253c6ca800a45ca5865fe` / те саме (`cmp` ідентичний)
* Реєстр UI: **live 7 / partial 0 / mock 30 з 37** (live: `analytics.jobs`, `analytics.runs`, `ops.audit_log`, `ops.kill_switch`, `simulations.runs`, `system.pulse`, `system.services`)

### Зміни в захищених шляхах
| Файл | Коміт | Що змінено | Чому поведінка не змінилася |
|---|---|---|---|
| `services/rust/crates/sim-core/src/fill.rs` | `fix(protected): ...` | `ceil_div` → `a.div_ceil(b)` (clippy `manual_is_multiple_of`) | той самий результат ділення з округленням угору |
| `services/rust/crates/sim-core/src/replay.rs`, `meme-contracts/src/lib.rs`, `sim-runner/src/main.rs` | `fix(protected): ...` | лише `cargo fmt` | форматування, нуль змін логіки |
| `docker-compose.yml` | W-001/W-004/W-005/I-003/W-006/F-003 | нові сервіси `nats-init`, `bus-consumer`, `node-tools`, `screenshots`; `vite` переїхав у профіль `tools`; прибрано `env_file` з `x-web` (щоб `phpunit.xml` міг задати `APP_ENV=testing`); heartbeat-цикли в командах web/horizon/scheduler | топологія й порти не змінилися; жоден сервіс не став доступним ззовні |
| `contracts/ui/v1/resources.json` | W-006/D | `status` 6 ресурсів `mock → live` | дозволено задачами W-006/S-001/AN-002/W-007/W-008; кожен перехід — разом зі справжнім ендпоінтом і зеленим F-006 |
| `apps/web/config/memeos.php` | — | **не змінювався** (`live_execution` лишився літералом `false`); таймаут ack читається з env у провайдері | — |

### Залежності (нові пакети й образи, точні версії)
| Де | Пакет / образ | Версія | Навіщо |
|---|---|---|---|
| `apps/web` | `laravel/framework` | 12.75.0 | W-001 (starter kit `laravel/vue-starter-kit`) |
| `apps/web` | `inertiajs/inertia-laravel` / `@inertiajs/vue3` / `vue` / `vite` / `vue-tsc` | 2.0 / 2.0.0-beta.3 / 3.5.13 / 6.0.3 / 2.2.x | W-001/F-001 |
| `apps/web` | `laravel/sanctum`, `laravel/horizon`, `laravel/reverb` | 4.5 / 5.52 / 1.14 | W-001 |
| `docker` | `natsio/nats-box` | `latest` (pull 2026-12-07) | I-003 |
| `docker` | `mcr.microsoft.com/playwright` | `v1.56.1-jammy` + `playwright@1.56.1` | F-003 |
| `docker` | `node:22-alpine`, `php:8.4-cli`, `composer:2`, `rust:1-bookworm`, `python:3.12-slim`, `timescale/timescaledb:latest-pg16`, `redis:7-alpine`, `nats:2-alpine` | як у compose | інфраструктура |
| — | **нових PHP/NATS-клієнтських пакетів немає** | — | `NatsBusTransport` і `bus:consume` — власний мінімальний клієнт (див. рішення нижче) |

### Рішення, ухвалені без ліда
* NATS-клієнт для Laravel написано сам (≈200 рядків, PUB + headers + синхронний ack на reply-inbox) замість `basis-company/nats`: потрібні саме per-message ack і `Nats-Msg-Id`, а пакетних API лід не перевіряв — менше ризику і нуль нових залежностей.
* `bus:consume` підписаний на звичайні core-subjects (`sim.evt.v1.>`, `research.result.v1.>`, `sys.health.v1.>`), а не на JetStream durable-consumer: довговічність дає stream, ідемпотентність — таблиця `inbox_messages` (вимога W-005), повторна доставка після падіння лишається можливою.
* У `x-web` прибрано `env_file: .env`, бо змінні контейнера перекривали `phpunit.xml` (`APP_ENV=testing`, `DB_DATABASE=memeos_test`) — тести йшли в dev-БД і CSRF не вимикався. Застосунок читає `apps/web/.env` (giтignored).
* `vite` переведено з профілю `app` у `tools`: `docker compose --profile app up -d` дає застосунок на зібраних ассетах без окремого dev-сервера.
* Heartbeats Laravel-процесів пишуться прямо в БД (як і наказано в W-006); цикли — у командах контейнерів, `scheduler` — через `everyTenSeconds()`.
* Порти, домен і проксі — за `~/projects/_workspace/WORKSPACE-RULES.md`; наш рядок реєстру: порт 1003, домен https://memeos.local. Своєї деталі про `_edge`, `hosts` і WSL проєкт більше не тримає (див. `docs/ops/EDGE.md`).
* Realtime (Reverb) піднято, але UI на нього не переведено: опитування раз на 5 с для Simulation Lab простіше й не додає другого шляху даних.
* Стійкість до рестартів: усі довгограючі сервіси мають `restart: unless-stopped`, стек піднімається сам; `sim-runner` має `RUSTUP_TOOLCHAIN=stable`, інакше rustup зациклювався на встановленні rustfmt/clippy.
* `DashboardTest` і `RegistrationTest` starter kit-у переписані: вони суперечили W-003 (реєстрація заборонена, `/dashboard` → `/os`). Це не послаблення — нові тести перевіряють нову, узгоджену поведінку.

### Співіснування на спільному хості (TEAM-RULES.md)
| Вимога | Стан у MEME OS |
|---|---|
| 80/443 — тільки стек `edge` | у нашому `docker-compose.yml` немає сервісу `caddy`, порти 80/443 не публікуються |
| свій порт застосунку | `web` → `127.0.0.1:8000`; решта — лише loopback: `5432`, `6379`, `4222/8222`, `8080`, `5173` |
| свій vhost | `~/projects/_edge/sites/memeos.local.caddy` → `reverse_proxy 127.0.0.1:8000` (єдиний файл поза репо, який ми редагуємо) |
| перевірка | `make edge-check` = `edge.sh check`: `memeos.local 200`, `muster.local 307`, `selfdev.local 307`; `unrecognized directive` у логах Caddy — 0 |
| чужі файли/контейнери | не змінювалися; помилка першої спроби (site-блок у конфігу «Між світами» + network-attach) виправлена, див. `docs/ops/EDGE.md` |
| hosts | окремий статичний рядок `127.0.0.1 memeos.local`; лікується вручну — `~/projects/_workspace/windows/ws-windows.ps1` (тека `scripts/win/` зникла з репозиторію в коміті 6f0c12c разом із WORKSPACE-RULES v1); фонових задач немає — див. `docs/ops/EDGE.md` |
| CA | не створювали: використовується том `mizh-svitamy_caddy-data` |

### Зупинки (STOP-n)
* **STOP-5 — R-030a і P-001.** R-030a: код `sim-runner serve` написано (власний blocking NATS-клієнт, durable-створення, core-sub на `sim.cmd.v1.start`, події `accepted/completed/failed` в Envelope з `Nats-Msg-Id`, heartbeat кожні 10 с, перевірка `dataset_ref` — 2 unit-тести зелені, clippy без попереджень). Довести ланцюг end-to-end **не вдалося**: під час прогону локальна Docker-мережа кілька разів втрачала резолв імені `nats` (`Name or service not known`, `Connection refused`), через що контейнери `sim-runner`/`bus-consumer`/`app` перезапускалися посеред сценарію. Лог спроб — `reports/sprint-01/R-030a.log`, сам сценарій — `scripts/e2e-sim.sh` (готовий, запускати на стабільному Docker: `bash scripts/e2e-sim.sh`). Код не підганяв і тестів не послаблював. P-001 (research worker у режимі NATS) не починав зовсім — бюджет прогону вичерпано; уся Laravel-частина під нього готова (`bus:consume` обробляє `research.result.v1.>` і закриває запуски, AN-004).
* STOP-1, STOP-2, STOP-3, STOP-4 — **не траплялися**: Rust збігся з векторами (18/18), PHP-планувальник — 33/33, контракти змінювалися лише адитивно (нова міграція замість правки наявних).
* Зауваження для ліда про середовище: контейнери в цьому WSL інстансі періодично зупиняються самі (спостерігалося тричі), а `docker compose run --rm rust` щоразу заново тягне rust-toolchain (мережа іноді падає на цьому). На стабільному Docker `make verify` і `scripts/e2e-sim.sh` варто прогнати ще раз.

### Відхилення від задач і відкриті питання до ліда
* `contracts/ui/v1/resources.json` згенерований `indent=1`; правки статусів зроблені точково, щоб diff лишався 6 рядків.
* `apps/web/config/inertia.php` (новий) вказує `testing.page_paths = resources/js/pages` — без нього `assertInertia` не бачить сторінок у нижньому регістрі.
* F-006: порівняння структури для `partial/live` дозволяє `null` замість скаляра й порожні списки рядків (вимога WIDGETS.md), але не дозволяє інший набір колонок — тест це перевіряє.
* Відкрите питання: чи влаштовує лід, що `sim-runner`/`research-worker` лишилися недописаними в цьому спринті, чи це має бути першим пунктом Sprint 02.

---

## [ЛІД] 2026-12-07 — v0.2.0, передача Sprint 01

* Обсяг роботи — `docs/tasks/SPRINT-01.md`: блоки A→D обов'язкові, E — якщо A–D повністю зелені.
* Перевірено запуском: лише Python, 47 тестів (еталон fill-моделі, еталон планувальника, покриття даних, реєстри UI й аналітики, контракти шини, patchkit, узгодженість ID задач).
* Не запускалося взагалі: Rust, PHP/Laravel, Vue/TypeScript, docker-compose, bootstrap-web.sh, CI. `ui-preview/index.html` перевірено лише як коректний HTML.
* Нове у v0.2.0 порівняно з кодом: контракти `sim_event`, `heartbeat`, `research_task`, `research_result` і `contracts/fixtures/bus_examples.json` — реалізацій для них ще немає, це блок C.
* Відкриті рішення власника (блокують Phase 1+, не цей спринт): OD-1 мережа MVP (припущення: Solana), OD-2 доступи GMGN/RPC, OD-3 AI-провайдери й бюджет.

## [ПОМІЧНИК] Sprint 03 — 2026-12-09

| Задача | Статус | Доказ |
|---|---|---|
| I-039 | done | `make doctor` (read-only, вихід 1 на проблемі) і `make bus-reset`; здоровий стек — exit 0, зупинений nats — exit 1 із назвою перевірки: `reports/sprint-03/I-039.log` |
| W-035 | done | `bus:consume` на `JetStreamPuller` + `InboxProcessor` (одна транзакція), сокет-коду 0 рядків; `InboxProcessorTest` 5/5, PHP 171/171: `reports/sprint-03/W-035.log` |
| R-034 | done | `scripts/bus-acceptance.sh` → **PASS 5/5**: 5 запусків поспіль, рестарт `bus-consumer` посеред польоту, пізній старт споживача, `num_ack_pending=0`, DLQ 0: `reports/sprint-03/R-034.log` |
| I-038 | done | `docker/images.lock` + digest у `docker-compose.yml` для 7 образів; `docker compose config` без unpinned (0), `make doctor` exit 0, том не чіпано (59 запусків на місці) |
| F-100 | done | `memeos/layouts/OsShell.vue` + токени; `/os` = Command Center |
| F-101 | done | `memeos/kit/` (14 компонентів) і `/os/kit` у всіх станах; `reports/sprint-03/screens/kit.png` |
| F-102 | done | `pages/os/CommandCenter.vue`; `reports/sprint-03/screens/os.png` |
| F-103 | done | `reports/sprint-03/screens/market-radar.png` |
| F-104 | done | `reports/sprint-03/screens/tokens.png` + `tokens-demo-1.png` |
| F-105 | done | `reports/sprint-03/screens/wallets.png` + `wallets-demo-1.png` |
| F-106 | done | `reports/sprint-03/screens/fraud.png` |
| F-107 | done | `reports/sprint-03/screens/simulation-lab.png` |
| F-108 | done | `reports/sprint-03/screens/budget-lab.png` |
| F-109 | done | `reports/sprint-03/screens/strategy-lab.png` |
| F-110 | done | `reports/sprint-03/screens/analytics.png` |
| F-111 | done | `reports/sprint-03/screens/ai-control.png` |
| F-112 | done | `reports/sprint-03/screens/project-studio.png` |
| F-113 | done | `reports/sprint-03/screens/operations.png` |
| F-114 | done | `reports/sprint-03/screens/progress.png` |
| F-115 | done | палітра `Ctrl K` + крок у `ui-smoke`: «Ctrl K → market radar → /os/market-radar» |
| F-116 | done | `make ui-shots` → `reports/sprint-03/gallery.html` (16 маршрутів, 0 консольних помилок); `ui-smoke` 16 сторінок 0 проблем |
| F-020 | superseded | → F-101 |
| F-031 | superseded | → F-114 |
| F-032 | superseded | виконано в F-104 (сторінка токена) і F-105 (сторінка гаманця): посилання з рядків таблиць, пошук за адресою, порожній стан для неіснуючого id |
| F-033 | superseded | стани віджетів → F-101 |
| F-034 | superseded | → F-110 |

**Оновлення 2026-12-12 (перед здачею).** Ворота знову зелені після правки Rust-воріт (`4c655c0`): пін тулчейну 1.94.1 зробив `make verify` чутливим до нових лінтів, і один із них викрив `scenario_it` із `|| true` — тест, що не міг упасти. 16 знімків і `reports/sprint-03/gallery.html` переснято після блоку C (`30e1542`). Повний вивід воріт — `reports/sprint-03/verify-report.log`, фінальний звіт — `reports/sprint-03/REVIEW.md`.

## [ПОМІЧНИК] Sprint 04 — 2026-12-12

| Задача | Статус | Доказ |
|---|---|---|
| W-200 | done | reports/sprint-04/W-200.log — guest / → 302 /login, auth / → 302 /os, Welcome.vue видалено, у збірці 0 файлів Welcome-* |
| W-201 | done | reports/sprint-04/W-201.log — 5 тестів: усі 5 ролей входять одним запитом, невідома роль 422, audit auth.demo_login, прапорець off → 404, production → 404; MEMEOS_DEMO_LOGIN у .env.example |
| F-200 | done | reports/sprint-04/F-200.log + reports/sprint-04/screens/login.png |
| F-201 | done | reports/sprint-04/F-201.log + screens/sidebar-user-menu.png — 0 заборонених рядків, vue-tsc чисто |
| F-202 | done | reports/sprint-04/F-202.log — внутрішній і доменний проходи з чистого профілю, негативний прогін падає |
| I-200 | done | reports/sprint-04/I-200.log — три останні запуски зелені (f6a8859, 7cb81c4, 13057d3) |
| I-201 | done | reports/sprint-04/I-201.log — VERIFY_EXIT=0 на зеленому, =1 на зламаному кроці |
| R-200 | done | reports/sprint-04/R-200.log — PASS 5/5 у кроці 7 воріт на цьому HEAD |
| F-203 | done | reports/sprint-04/F-203.log |
| F-204 | done | reports/sprint-04/F-204.log + reports/sprint-04/gallery.html |
| I-202 | not started | - |
| I-203 | done | tag sprint-03/done -> 7cb81c4, перший коміт з зеленим CI (run 49018463886); старі теги не рухалися |
| R-210 | done | reports/sprint-04/R-210.log — continuum_it 6/6 (детермінізм, склеювання, 30 токенів/год), ingestor --continuum, provides звірено тестом |
| R-211 | done | reports/sprint-04/R-211.log |
| R-212 | partial | parked: doctor-liveness зроблено і доведено (freshness-перевірки), але довід рестарту посеред потоку непереконливий: після truncate store-writer не записав нових рядків, cursor-фікс (ack замість каналу) у коді є |
| D-200 | not started | - |
| D-201 | not started | - |
| W-210 | done | reports/sprint-04/W-210.log — meta.stale у схемі й кожній відповіді, пороги 60/120 с, null as_of = stale |
| W-211 | done | reports/sprint-04/W-211.log — 39 live / 0 mock; tape і pipeline читають market_events/an_* |
| F-210 | not started | - |
| AN-200 | not started | - |
| AN-201 | not started | - |
| AN-202 | not started | - |
| AN-203 | not started | - |
| S-200 | not started | - |
| S-201 | not started | - |
| W-230 | not started | - |
| F-230 | not started | - |
| F-231 | not started | - |
| F-232 | not started | - |
| P-200 | not started | - |
| F-240 | not started | - |
| F-241 | not started | - |
| F-242 | not started | - |
| F-243 | not started | - |
| F-244 | not started | - |
| F-245 | not started | - |
| F-246 | not started | - |
| F-247 | not started | - |
| F-248 | not started | - |
| D-210 | not started | - |
| W-220 | not started | - |
| F-220 | not started | - |
| F-221 | not started | - |
| R-220 | not started | - |
| R-221 | not started | - |
| R-222 | not started | - |
| R-223 | blocked | owner: HELIUS_API_KEY — угоди з гаманцями без ключа не зібрати |
| R-224 | not started | - |
| A-200 | blocked | owner: DEEPSEEK_KEY — OPENAI-сумісний адаптер і прогін агентів без ключа не перевірити |
| A-201 | not started | - |
| A-202 | not started | - |
| I-210 | not started | - |
| I-211 | not started | - |
| F-250 | not started | - |
