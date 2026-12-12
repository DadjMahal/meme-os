# BACKLOG

Джерело правди про задачі. ID з цього файлу використовуються в коді (`task W-004`), у реєстрі UI (`contracts/ui/v1/resources.json → task`) і в комітах. Тест `services/research/tests/test_task_docs.py` перевіряє, що кожен такий ID тут існує.

Префікси: **I** інфраструктура · **P** Python · **R** Rust · **W** Laravel · **F** frontend · **AN** аналітика й агенти · **A** AI Control Center · **S** симуляція/безпека · **D** дані · **PJ** Project Studio.
«Дозволені шляхи» — де задача може змінювати файли. Для захищених шляхів діє `AGENTS.md` §5, якщо задача не дозволяє більше явно.

---

# Sprint 01 (порядок і ворота — `SPRINT-01.md`)

## Блок A — запускається

### I-001 — Перший запуск інфраструктури
Дозволені шляхи: `docker-compose.yml`, `docker/`, `.env.example`, `Makefile`.
Зробити: `make init`; підняти postgres, redis, nats. Виправити compose, якщо не стартує. Записати фактичні теги/digest образів у HANDOFF.
Приймання:
* `docker compose ps` — postgres `healthy`, redis і nats `running`; усі порти прив'язані до `127.0.0.1`.
* `curl -s 127.0.0.1:8222/jsz` показує ввімкнений JetStream.
* `docker compose down && docker compose up -d` зберігає дані томів.

### P-000 — Python-ворота в контейнері
Дозволені шляхи: `Makefile`, `docker-compose.yml`.
Приймання:
* `make test-research` — 47 тестів, OK.
* `make fixtures`, після нього `git status --porcelain contracts ui-preview` порожній (генератори детерміновані).

### R-001 — Rust workspace зелений
Дозволені шляхи: `services/rust/**` (у `sim-core` і `meme-contracts` — лише виправлення компіляції), `Makefile`.
Зробити: `make test-rust` (fmt, clippy `-D warnings`, test). Закомітити `Cargo.lock`.
Приймання:
* Усі тести проходять, clippy без попереджень.
* Rust-тест спільних векторів: усі 18 векторів з `contracts/fixtures/fill_model_v1_vectors.json` збігаються побітово. Розбіжність у числах = **STOP-1**.
* `make sim-sample` двічі → вивід ідентичний (`cmp`); `result_hash` записано в HANDOFF.
* Guardrail з CI проходить: у `sim-core/src` немає `SystemTime|Instant::now|std::thread|tokio|rand::|HashMap|f32|f64`.

### W-001 — Laravel bootstrap
Дозволені шляхи: `apps/web/**` (нові файли фреймворку), `scripts/bootstrap-web.sh`, `docker/web/Dockerfile`, `docker-compose.yml`, `.env.example`.
Зробити: `make bootstrap-web` (офіційний Laravel Vue starter kit: Inertia + Vue 3 + TypeScript + екрани входу). Скрипт — чернетка: якщо назва пакета чи розкладка змінилися, адаптуй, зберігши принцип «оверлей ліда не перезаписується». Далі: зареєструвати `MemeOsServiceProvider`; Sanctum stateful для first-party SPA; PostgreSQL для застосунку й тестів (БД `memeos_test`, не sqlite); Redis для черг, кешу, сесій; закомітити `composer.lock` і `package-lock.json`.
Приймання:
* Одразу після генерації `git diff --stat lead/v0.2.0 -- apps/web/app apps/web/database apps/web/config/memeos.php apps/web/routes/api_v1.php apps/web/routes/web_memeos.php` порожній: генератор не зачепив код ліда.
* `php artisan migrate:fresh` проходить на PostgreSQL (міграції фреймворку + 6 міграцій ліда).
* `php artisan route:list --path=api/v1` показує справжні маршрути й 36 згенерованих mock-маршрутів.
* `php artisan test --testsuite=Unit` зелений, включно з 4 тестами ліда. `RunPlannerVectorsTest` проходить усі 33 векторів; розбіжність у рішенні = **STOP-2**.
* Версії PHP, Laravel, Inertia, Vue, Node — у HANDOFF.

### W-002 — Feature-тести еталонного зрізу та інваріантів
Дозволені шляхи: `apps/web/tests/**`, `apps/web/database/factories/**`, виправлення запуску в `apps/web/app/**`.
Тести (усі на PostgreSQL):
1. `POST /api/v1/simulations` від analyst → 202; рівно по одному рядку в `simulation_runs` (`environment=paper`, `status=queued`), `audit_events` (`simulation.started`) і `outbox_messages` (`sim.cmd.v1.start`, `pending`) з однаковим `correlation_id`; envelope містить усі обов'язкові поля `contracts/envelope/v1/envelope.schema.json`.
2. Viewer → 403 і жодного рядка; гість → 401.
3. Атомарність: примусова помилка outbox → немає ні run, ні audit.
4. `audit_events` незмінний: `UPDATE` і `DELETE` завершуються помилкою БД.
5. Рядок симуляції з `environment`, відмінним від `paper`, БД відхиляє.
6. `bus:relay --once` з log-транспортом: `pending → sent`; з транспортом, що падає: `attempts+1`, відкладення, `failed` після `max_attempts`.
7. `analytics:tick`: для `ops.outbox_backlog` рівно один рядок `analysis_runs` на вікно; повторний tick у тому ж вікні не додає нічого; `--dry-run` нічого не пише; запуск завершується `succeeded`.
8. `live.approve` заборонено навіть адміністратору, доки прапорець `false`.
Приймання: `php artisan test` зелений; кожен пункт має свій тест.

### W-003 — Вхід і демо-користувачі
Дозволені шляхи: `apps/web/database/seeders/**`, `apps/web/routes/**` (маршрути starter kit), `apps/web/tests/**`, `.env.example`, `Makefile`.
Зробити: сидер створює по одному користувачу на роль (`viewer@memeos.local` … `administrator@memeos.local`), пароль із `MEMEOS_DEMO_PASSWORD`; працює лише в `local`/`testing`, інакше кидає виняток. Публічну реєстрацію вимкнути. Після входу — редирект на `/os`. Ціль `make seed`.
Приймання: тести — вхід кожною роллю і `/os` → 200; гість → редирект на вхід; маршрут реєстрації недоступний; сидер відмовляє в `production`.

### I-002 — `make verify` і паритет із CI
Дозволені шляхи: `Makefile`, `.github/workflows/ci.yml` (додавати кроки; guardrail-кроки не прибирати), `scripts/`.
Зробити: ціль `verify`, що послідовно й до першої помилки виконує: Python-тести → синхронність фікстур → Rust (fmt, clippy, test) → sample-replay двічі + `cmp` → `php artisan test` → `vue-tsc --noEmit` + `npm run build` → три guardrail-перевірки з `ci.yml` → друк підсумку реєстру (live/partial/mock). `make check` доповнити `test-web`. CI має виконувати те саме.
Приймання: `make verify` завершується кодом 0; вивід у `reports/sprint-01/verify.log`. Штучно зламаний тест у будь-якій із трьох мов робить `make verify` червоним (перевірити й відкотити).

## Блок B — видно

### F-001 — Vue-оболонка в справжньому застосунку
Дозволені шляхи: `apps/web/resources/**`, `apps/web/vite.config.*`, `apps/web/tsconfig*.json`, `apps/web/package.json`, `apps/web/tests/**`.
Зробити: під'єднати `resources/js/memeos` і `pages/memeos` до Inertia-резолвера starter kit; підключити `memeos.css`; виправити типи.
Приймання:
* `/os` — оболонка з навігацією на 12 розділів; `/os/{section}` показує всі віджети розділу; `/os/progress` рахує прогрес із реєстру; невідомий розділ → 404.
* Кожен віджет завантажує дані сам через `/api/v1` (жодних даних у Inertia props), показує бейдж MOCK/LIVE і тип даних; `null` відображається як `unknown`.
* Стани віджета: завантаження, помилка, «немає доступу» (403). Помилка одного ресурсу не ламає сторінку.
* `vue-tsc --noEmit` — 0 помилок; `npm run build` проходить.
* Feature-тест: 12 ключів розділів → 200, невідомий → 404.

### F-006 — Тест контракту UI-ресурсів (shape parity)
Дозволені шляхи: `apps/web/tests/Feature/Ui/**`.
Зробити: один тест, керований реєстром. Для **кожного** з 37 ресурсів: `GET` його шлях (для `{id}` — будь-який demo-ідентифікатор) → 200; обгортка відповідає `contracts/ui/v1/response.schema.json`; `meta.source`, `meta.kind`, `meta.widget` дорівнюють реєстру; для `mock` — `data` дорівнює фікстурі; для `partial`/`live` — структура ключів `data` збігається зі структурою фікстури за правилами `contracts/ui/v1/WIDGETS.md` (порожні списки рядків допустимі, набір колонок — ні).
Приймання: тест зелений для всіх 37; якщо локально перемкнути будь-який mock-ресурс у `live` без справжнього маршруту, тест падає (перевірити, описати в лозі, відкотити).

### F-003 — Знімки екранів
Дозволені шляхи: `scripts/`, `Makefile`, `docker-compose.yml` (сервіс у профілі `tools`), `reports/`.
Зробити: `make screenshots` — headless-браузер (Playwright у контейнері) входить як analyst і знімає 12 розділів + Build progress, 1440×900, вся сторінка → `reports/sprint-01/screens/<nn>-<section>.png`. Запустити наприкінці блоку B і ще раз наприкінці спринту (фінальні знімки замінюють попередні; знімки блоку B зберегти в `screens/block-b/`).
Приймання: 13 файлів; на знімках видно бейджі. Якщо Playwright встановити не вдалося — статус `blocked` з логом, інші задачі це не зупиняє.

### F-009 — Статичний перегляд відповідає оболонці
Дозволені шляхи: `scripts/build_ui_preview.py`, `ui-preview/` (тільки як результат генерації), `apps/web/resources/js/memeos/memeos.css`.
Зробити: відкрити `ui-preview/index.html` тим самим headless-браузером, зняти всі розділи → `reports/sprint-01/screens/preview/`. Порівняти зі справжньою оболонкою: ті самі розділи, кількість віджетів, бейджі. Дефекти виправляти в генераторі, не в HTML.
Приймання: знімки є; `make fixtures` не лишає diff; Python-тести зелені; відмінності від оболонки перелічені в HANDOFF.

## Блок C — шина справжня

### I-003 — Ініціалізація JetStream
Дозволені шляхи: `docker-compose.yml` (новий одноразовий сервіс `nats-init`), `scripts/`, `docker/`.
Зробити: сервіс створює/оновлює streams рівно за `contracts/nats/streams.json`; ідемпотентний; завершується помилкою, якщо будь-який stream покриває `exec.>`.
Приймання: `nats stream ls` — 7 streams, конфігурація збігається з файлом; повторний запуск нічого не змінює.

### W-004 — NatsBusTransport
Дозволені шляхи: `apps/web/app/Domain/Shared/Bus/NatsBusTransport.php` (новий файл), `apps/web/app/Providers/MemeOsServiceProvider.php`, `apps/web/composer.json`, `apps/web/tests/**`, `.env.example`.
Зробити: реалізація `BusTransport`: публікація в JetStream з очікуванням ack і заголовком `Nats-Msg-Id`; без ack або за тайм-аутом — виняток (relay повторить). Прив'язати `'nats'` у провайдері; у тестах лишається `log`. Клієнт: орієнтир — `basis-company/nats`; лід не перевіряв, чи він уміє публікацію з ack і заголовками, тож переконайся й за потреби обери інший (HANDOFF §«Залежності»).
Приймання (інтеграційні тести з NATS із compose):
* Два publish з однаковим `Nats-Msg-Id` у межах duplicate window → у stream одне повідомлення.
* NATS зупинено → publish кидає виняток, рядок outbox лишається `pending` з `attempts+1`; після повернення NATS `bus:relay` доставляє його.

### W-005 — `bus:consume`: вхідні повідомлення через inbox
Дозволені шляхи: `apps/web/app/Console/Commands/**`, `apps/web/app/Domain/{Simulations,Analytics,Ui}/**` (нові обробники), `apps/web/database/migrations/` (**нова** міграція `service_heartbeats`), `apps/web/tests/**`, `docker-compose.yml` (сервіс `bus-consumer`, профіль `app`).
Зробити: durable-споживачі `sim.evt.v1.>` і `research.result.v1.>` та читання `sys.health.v1.>`.
* Обробка повідомлення в Envelope = одна транзакція: запис у `inbox_messages` (унікальність за `idempotency_key`) → якщо дублікат, ack і пропуск → обробник модуля-власника → commit → ack.
* Payload перевіряється за схемою з `contracts/events/v1/`. Невалідний → у `dlq.<subject>` з причиною (публікація — через `Outbox`), ack.
* Статус симуляції рухається лише вперед: `queued → accepted → running → completed | failed`. Запізніла подія статус назад не повертає.
* Heartbeat (без Envelope): upsert останнього значення на (`service`, `instance`) у `service_heartbeats`.
Приймання (тести обробників, без NATS): той самий envelope двічі → один ефект; `completed` записує `result_hash`, версії, `config_fingerprint`, `summary`, `finished_at`; `failed` записує помилку; `completed`, а потім `accepted` → лишається `completed`; невалідний payload → рядок outbox на `dlq.*`. Усі приклади з `contracts/fixtures/bus_examples.json` обробляються без помилок.

### R-030a — sim-runner: режим NATS
Зріз задачі R-030: події й підсумок через шину. Запис `paper_orders`/`paper_fills` у БД лишається в R-030 (Phase 3).
Дозволені шляхи: `services/rust/crates/sim-runner/**`, `services/rust/crates/meme-contracts/**` (**нові** типи Envelope і sim event за вже наявними схемами), `services/rust/Cargo.toml`, `docker-compose.yml` (сервіс `sim-runner`, профіль `app`), `scripts/e2e-sim.sh`. `sim-core` не змінюється.
Зробити: `sim-runner serve` — durable pull-споживач `sim.cmd.v1.start`. На кожну команду: розібрати Envelope → якщо `deadline_us` минув, подія `failed` / `deadline_exceeded` → подія `accepted` → розв'язати `dataset_ref` відносно `SIM_DATASET_ROOT` (лише відносний шлях без `..`, лише всередині `contracts/fixtures/` або `data/local/datasets/`; інакше `failed` / `dataset_ref_rejected`) → `run_replay` → подія `completed` з підсумком, скопійованим із `RunResult` → ack команди. Події — в Envelope: `producer = sim-runner`, `correlation_id` з команди, `causation_id = message_id` команди, `idempotency_key` і subject за `contracts/events/v1/sim_event.schema.json`, `Nats-Msg-Id = idempotency_key`. Heartbeat кожні 10 с за `heartbeat.schema.json`. Файловий режим CLI працює як раніше. Async-рантайм і весь I/O — тільки в `sim-runner`. Клієнт: орієнтир — `async-nats`.
Приймання:
* Rust-тести: приклади `sim_event` і `heartbeat` з `bus_examples.json` проходять serialize → deserialize без втрат; `dataset_ref` з `../`, абсолютним шляхом і шляхом поза дозволеними теками відхиляється.
* `scripts/e2e-sim.sh`: `POST /api/v1/simulations` із sample-конфігом → за ≤ 30 с run у БД `completed` з непорожнім `result_hash`. Два запуски з тим самим конфігом дають однаковий `result_hash`. Очікується, що він дорівнює `result_hash` файлового `make sim-sample` (хеш не включає `run_id`); якщо ні — не підганяй, опиши в HANDOFF.
* Зупинка `sim-runner` під час обробки й перезапуск: команда доставляється повторно, у БД один `completed`, дублікатів немає.

### P-001 — research worker: режим NATS
Дозволені шляхи: `services/research/memeos_research/worker.py`, `services/research/pyproject.toml`, `services/research/tests/**`, `docker-compose.yml` (сервіс `research-worker`, профіль `app`), `apps/web/app/Console/Commands/**` (команда `research:ping`).
Зробити: `python -m memeos_research.worker serve` — durable-споживач `RESEARCH_TASKS`; результат публікується за `contracts/events/v1/research_result.schema.json` (`run_id` з задачі, `code_version`, `causation_id`, `idempotency_key`); heartbeat. Клієнт NATS (орієнтир — `nats-py`) — лише в необов'язковому extra `worker`: еталонні модулі й наявні тести лишаються без залежностей. Побудова результату — чиста функція, окремо від транспорту. Режим stdin лишається.
Приймання: тести без NATS — `ok`, `expired`, `unknown_task`, виняток в обробнику → `error`; кожен результат проходить перевірку схеми (валідатор із `tests/test_bus_contracts.py`). Наскрізно: `php artisan research:ping` → задача через outbox → результат у `inbox_messages`.

### AN-004 — Результат дослідження закриває запуск аналітики
Дозволені шляхи: `apps/web/app/Domain/Analytics/**` (новий обробник; `RunLedger` — лише виклик наявних методів), `apps/web/tests/**`.
Зробити: обробник `research.result`: знайти `analysis_runs` за `run_id`; `ok` → `succeeded` з метриками з `result`; `error` / `expired` / `unknown_task` → `failed` з причиною; невідомий або вже завершений запуск → нічого не робити. Задачі каталогу не вмикати (`data.coverage` чекає реальних даних, D-013).
Приймання: feature-тести на всі чотири гілки й повторну доставку.

### W-006 — Heartbeats → `system.pulse` і `system.services` live
Дозволені шляхи: `apps/web/app/Http/Controllers/Api/V1/**`, `apps/web/app/Domain/Ui/**`, `apps/web/app/Console/Commands/**`, `apps/web/routes/api_v1.php`, `apps/web/tests/**`, `contracts/ui/v1/resources.json` (тільки `status` цих двох ресурсів), `ui-preview/` (перегенерація).
Зробити: процеси Laravel (`bus-relay`, `bus-consumer`, `scheduler`, `horizon`) пишуть свій heartbeat у `service_heartbeats` напряму в БД (не через NATS: це та сама зона, а outbox не для телеметрії). Rust і Python публікують у NATS, запис робить `bus-consumer`. Стан NATS визначається зі з'єднання `bus-consumer`/`bus-relay`. Справжні контролери `/system/pulse` і `/system/services` з формою фікстур; `SystemHealthController` заповнює `nats`, `sim_runner`, `research_worker`. Правило статусу — з `heartbeat.schema.json`: не бачили → `unknown`; старше 30 с → `down`; інакше надісланий статус.
Приймання: F-006 проходить для обох ресурсів у статусі `live`; тести трьох станів (unknown / down / ok); після `docker compose stop sim-runner` сервіс стає `down` не пізніше ніж за 40 с (відповіді API до і після — в лог).

## Блок D — перші live-екрани

### S-001 — `simulations.runs` live і кнопка «Run sample replay»
Залежить: F-001, W-005, R-030a.
Дозволені шляхи: `apps/web/app/Http/Controllers/Api/V1/**`, `apps/web/app/Domain/Simulations/**`, `apps/web/routes/api_v1.php`, `apps/web/resources/js/**`, `apps/web/tests/**`, `contracts/ui/v1/resources.json` (тільки `status` ресурсу), `ui-preview/`.
Зробити: `GET /api/v1/simulations` — останні 50 запусків із БД у формі фікстури. `POST /api/v1/simulations/sample` — сервер бере `contracts/fixtures/run_config_sample.json` і викликає `StartSimulation` (право `simulations.create`). У Simulation Lab — кнопка над таблицею, видима від ролі Analyst; таблиця оновлюється опитуванням раз на 5 с, доки є незавершені запуски.
Приймання: натискання → рядок `queued` → `completed` з `result_hash`; viewer кнопки не бачить і отримує 403 на POST; F-006 проходить; знімок екрана з LIVE-таблицею.

### AN-002 — `analytics.runs` live
Дозволені шляхи: як у S-001, для `Domain/Analytics` і ресурсу `analytics.runs`.
Зробити: `GET /api/v1/analytics/runs` — останні 50 рядків `analysis_runs` у формі фікстури.
Приймання: при запущеному `scheduler` за 3 хвилини з'являється щонайменше 2 запуски `ops.outbox_backlog` зі статусом `succeeded`; F-006 проходить; знімок.

### W-007 — `ops.audit_log` live
Дозволені шляхи: як у S-001, для ресурсу `ops.audit_log`; `Domain/Audit` — тільки читання наявного.
Зробити: `GET /api/v1/ops/audit-log` — останні 100 записів; право `operations.manage`. Для нижчих ролей віджет показує «немає доступу».
Приймання: тести ролей (operator 200, analyst 403); у відповіді немає значень секретів; F-006 проходить; знімок від імені operator.

### W-008 — `ops.kill_switch` live і перемикач паузи AI
Дозволені шляхи: як у S-001, для ресурсу `ops.kill_switch`; `Domain/Analytics/SystemFlags.php` — лише виклик.
Зробити: `GET /api/v1/ops/kill-switch` — справжні значення у формі фікстури (середовище `paper`, live execution вимкнено, `ai_paused`, стан tick). `POST /api/v1/ops/ai-pause` `{paused: bool}` — право `operations.manage`; одна транзакція: прапорець + audit. Перемикач в UI від ролі Operator.
Приймання: тести — перемикання створює audit-запис; analyst → 403; якщо прапорець прочитати неможливо, відповідь показує «paused» (fail-closed); F-006 проходить; знімок.

## Блок E — понад план (лише коли A–D повністю `done`)

| ID | Задача | Приймання |
|---|---|---|
| AN-020 | `analytics.budgets` live: добові ліміти й витрати з `RunLedger::budgetContext` | F-006; значення збігаються з журналом запусків |
| A-003 | `ai.models` live: читання `ai_providers`/`ai_models`; сидер каталогу без ключів (`secret_ref` порожній) | F-006; у відповіді немає секретів |
| A-004 | `ai.task_routes` live (читання) + `PUT /ai/task-routes/{task_key}` з правом `ai.manage` і audit | F-006; тест ролей; зміна маршруту аудитується |
| A-006 | `ai.usage` live: агрегати з `ai_requests` (за відсутності запитів — нулі з лічильників, вартість `null`) | F-006 |
| W-022 | `strategies.list` live (читання) + `POST /strategies/{id}/versions` з правом `strategies.edit`; версії незмінні після створення | F-006; тест незмінності версії |
| R-010 | ingestor: trait `Source` + синтетичне джерело (порт `tools/gen_sample_events.py`) | вивід Rust-джерела побайтово дорівнює `market_events_sample.jsonl` |
| R-011 | ingestor: публікація в `MARKET_EVENTS` з `Nats-Msg-Id = event_id`, обмежений канал | повторна публікація того самого набору не збільшує stream; **жоден `market.*` ресурс UI не перемикається** |
| AN-003 | Тригери `event`: `bus-consumer` викликає `AnalyticsTick` з `cause = event` і debounce-вікном | тест: 100 подій у вікні → один запуск |

---

# Після Sprint 01

## Заблоковано рішеннями власника
| ID | Рішення | Блокує |
|---|---|---|
| OD-1 | Мережа MVP (припущення: Solana, SOL-quoted constant-product пули — ADR-0013) | R-013, D-*, fill-моделі під конкретні DEX |
| OD-2 | Доступи: GMGN API (обсяг, ліміти, умови), RPC / quote-провайдер | R-012, R-013, D-010…D-013 |
| OD-3 | Дозволені AI-провайдери за класами даних, добовий бюджет AI | AN-021, AN-030, AN-031, A-005 |

## Phase 1 — Data Platform
| ID | Задача |
|---|---|
| R-012 | ingestor: перепідключення, failover провайдера, виявлення пропусків → `quality_flags: provider_gap` |
| R-013 | ingestor: реальні адаптери (RPC WebSocket, GMGN) |
| D-010 | Сховище подій: запис `MARKET_EVENTS` у `market_events`; `market.pulse` live; гіпертаблиця — лише після вимірювань (ADR-0003) |
| D-011 | `market.new_pools` live |
| D-012 | `market.liquidity_changes` live |
| D-013 | `data.coverage`: `dataset_ref` замість inline-подій; увімкнути задачу каталогу |
| W-020 | `market.tokens` live |
| AN-005 | `market.pulse_rollup`: Rust-сервіс сам звітує свої запуски в журнал аналітики |
| I-020 | Закріпити образи за digest; production-образ web; розгортання на сервері |
| S-002 | Production secret resolver (ADR-0007) замість `EnvSecretResolver` |

## Phase 2 — Intelligence
| ID | Задача |
|---|---|
| D-020 | `wallets.ranking` live: метрики гаманців і copyability |
| W-021 | `wallets.profile` live |
| D-021 | `wallets.equity_curve` live |
| D-022 | `wallets.hold_time_hist` live |
| D-023 | `tokens.dossier` live |
| D-024 | `tokens.subscores` live: Safety / Momentum / Quality |
| D-025 | `tokens.timeline` live |
| D-026 | `fraud.clusters` live: кластеризація графа гаманців |
| D-030 | `candidates.new` live |
| D-031 | `risk.alerts` live |

## Phase 3 — Simulation MVP
| ID | Задача |
|---|---|
| R-030 | sim-runner: повний режим — завантаження датасету зі сховища, запис `paper_orders`/`paper_fills`, події `progress` |
| S-010 | `performance.summary` live |
| S-011 | `simulations.latency_curve` live: latency sweep |
| S-012 | `simulations.comparison` live: стратегія проти baseline |

## Phase 4 — Budget & Strategy Lab
| ID | Задача |
|---|---|
| S-020 | `budget.ladder` live |
| S-021 | `budget.return_chart` live |
| S-022 | `budget.cost_breakdown` live |
| S-023 | `strategies.experiments` live |

## Phase 5 — AI Control Center і агенти
| ID | Задача |
|---|---|
| A-005 | `POST /ai/providers/{id}/test` — перевірка провайдера |
| AN-021 | Під'єднати `AgentRunner` до `RunAnalysisJob`; `AiResponse` повертає провайдера й модель |
| AN-030 | `analytics.insights` live |
| AN-031 | `fraud.cases` live |

## Phase 6 — Project Studio
| ID | Задача |
|---|---|
| PJ-001 | `projects.list` live |
| PJ-002 | `projects.launch_checklist` live |

## Frontend, без прив'язки до фази
| ID | Задача |
|---|---|
| F-020 | Рішення щодо бібліотеки графіків замість SVG-віджетів (потрібен лід) |

## Зроблено лідом
| ID | Задача |
|---|---|
| AN-001 | `analytics.jobs` live: каталог аналітики з реєстру; ручний запуск і пауза задач |

## Власник — лід (помічник не бере)
| ID | Тема |
|---|---|
| L-1 | replay-v1: власні fills не рухають історичні резерви (немає self-impact) |
| L-2 | replay-v1: одна quote-валюта, вона ж валюта комісії |
| L-3 | replay-v1: одна позиція на пул, без часткового take-profit |

---

# Sprint 02 (порядок, правила й критерії приймання — `SPRINT-02.md`)

Задачі з таблиць «Після Sprint 01» і з блоку E, узяті в Sprint 02, лишаються визначеними вище; їхні критерії приймання — у `SPRINT-02.md`. Нижче — лише нові ID.

| ID | Задача |
|---|---|
| W-030 | Застосунок рендериться за HTTPS-проксі (довірені проксі, `APP_URL`, зібрані асети) |
| W-031 | Durable-споживання в Laravel (`bus:consume`) за ADR-0014 |
| W-032 | `meta.origin` у відповідях API, бейджі походження й банер (ADR-0016) |
| F-030 | `make ui-smoke`: браузерна перевірка рендеру внутрішньою адресою і через edge-домен |
| F-031 | Build progress: дві шкали й журнал перемикань реєстру |
| F-032 | Перехід углиб: сторінки токена й гаманця, пошук за адресою |
| F-033 | Стани віджетів, автооновлення, вибір часового діапазону |
| F-034 | Екран Analytics & Agents: розклад, історія, дії, деталі запуску |
| I-030 | Runtime-образи й healthcheck для сервісів профілю `app` (ADR-0020) |
| I-031 | Розслідування зупинок контейнерів і втрати DNS до nats |
| I-032 | Звірка стану Windows (планова задача, hosts) з документами |
| I-033 | CI на GitHub для `sprint-*`; явні версії образів замість `latest` |
| I-034 | Годинний прогін без нагляду (`scripts/soak.sh`) |
| I-035 | `make demo` з чистого клону й `docs/OWNER-QUICKSTART.md` |
| I-036 | Резервна копія й відновлення PostgreSQL (локально) |
| R-031 | Durable-споживання в Rust (`sim-runner`) за ADR-0014 |
| R-032 | `sim-runner` на `meme-bus` замість власного NATS-клієнта (ADR-0022, ADR-0023) |
| R-033 | Крейт `meme-bus`: єдиний Rust-доступ до NATS на офіційному клієнті (ADR-0022) |
| W-033 | Reaper: запуск симуляції не лишається нетермінальним після дедлайну (ADR-0023) |
| W-034 | Laravel: шина на підтримуваному клієнті замість сокетів (ADR-0022) |
| I-037 | Час життя WSL: вимір, причина рестартів, виправлення (ADR-0024) |
| R-040 | Генератор сценаріїв синтетичного ринку (ADR-0015) |
| R-041 | ingestor: безперервний режим синтетичного джерела |
| R-042 | ingestor: джерело «запис» (канонічний JSONL) |
| D-040 | Вимірювання сховища для ADR-0003 |
| P-040 | Оцінювання `baseline-v0` проти прихованої розмітки |
| S-030 | Зліпок датасету зі сховища (`dataset_ref` з хешем вмісту) |
| A-010 | AI-провайдер `local-stub` (ADR-0021) |
| AN-041 | Увімкнення каталогу аналітики: 12 з 13 задач |

## Sprint 03 (критерії приймання — `docs/tasks/SPRINT-03.md`)

| ID | Назва |
|---|---|
| I-039 | `make doctor` і `make bus-reset` |
| W-035 | `bus:consume` на офіційному клієнті; inbox і обробник в одній транзакції |
| R-034 | Приймання шини з кодом виходу |
| I-038 | Образи за digest (ADR-0027) |
| F-100 | Оболонка й токени |
| F-101 | Набір компонентів і `/os/kit` |
| F-102 | Command Center |
| F-103 | Market Radar |
| F-104 | Token Research: досьє `/os/tokens/{mint}` |
| F-105 | Wallet Intelligence: рейтинг і `/os/wallets/{address}` |
| F-106 | Fraud Explorer |
| F-107 | Simulation Lab і деталі запуску |
| F-108 | Budget Lab |
| F-109 | Strategy Lab |
| F-110 | Analytics & Agents |
| F-111 | AI Control Center |
| F-112 | Project Studio |
| F-113 | Operations & Security |
| F-114 | Scope & Progress |
| F-115 | Палітра команд |
| F-116 | Візуальний гейт і галерея |

## Sprint 04 (критерії приймання — у `docs/tasks/SPRINT-04.md`)

| ID | Задача | Блок |
|---|---|---|
| W-200 | `/` веде в продукт | E · Вхід власника |
| W-201 | Вхід одним кліком у local | E · Вхід власника |
| F-200 | Сторінка входу MEME OS | E · Вхід власника |
| F-201 | Залишки стартера прибрано | E · Вхід власника |
| F-202 | Шлях власника в браузерній перевірці | E · Вхід власника |
| I-200 | CI зелений | Q · Борги Sprint 03 |
| I-201 | `make verify` каже правду кодом виходу | Q · Борги Sprint 03 |
| R-200 | Приймання шини входить у ворота | Q · Борги Sprint 03 |
| F-203 | Браузерна перевірка не пропускає екран без панелей | Q · Борги Sprint 03 |
| F-204 | Галерея рахує бейджі правильно | Q · Борги Sprint 03 |
| I-202 | Хвости Sprint 02 закрито | Q · Борги Sprint 03 |
| I-203 | Тег закриття Sprint 03 | Q · Борги Sprint 03 |
| R-210 | Генератор ринку не закінчується | L · Живий ринок |
| R-211 | Масштаб демо-ринку | L · Живий ринок |
| R-212 | Потік не зупиняється мовчки | L · Живий ринок |
| D-200 | Ретеншн і згортки | L · Живий ринок |
| D-201 | `market.liquidity_changes` швидкий | L · Живий ринок |
| W-210 | Свіжість у кожній відповіді | L · Живий ринок |
| W-211 | Останні два mock стають live | L · Живий ринок |
| F-210 | Екран живе на очах | L · Живий ринок |
| AN-200 | Знахідки як дані | N · Аналітика, яку видно |
| AN-201 | Дайджест «останні 24 години» | N · Аналітика, яку видно |
| AN-202 | Щоденний звіт | N · Аналітика, яку видно |
| AN-203 | Алерти з життєвим циклом | N · Аналітика, яку видно |
| S-200 | Безперервний paper-цикл | N · Аналітика, яку видно |
| S-201 | Три демо-стратегії як дані | N · Аналітика, яку видно |
| W-230 | Ресурси аналітики | N · Аналітика, яку видно |
| F-230 | Блок «Today» на Command Center | N · Аналітика, яку видно |
| F-231 | Екран Insights | N · Аналітика, яку видно |
| F-232 | Екран Paper Trading | N · Аналітика, яку видно |
| P-200 | Якість детекторів на великому ринку | N · Аналітика, яку видно |
| F-240 | Паритет із прототипом | U · UX до «майже готово» |
| F-241 | Пошук і палітра команд | U · UX до «майже готово» |
| F-242 | Таблиці як у робочому інструменті | U · UX до «майже готово» |
| F-243 | Діапазон часу | U · UX до «майже готово» |
| F-244 | «Що це» в кожній панелі | U · UX до «майже готово» |
| F-245 | Стани панелей | U · UX до «майже готово» |
| F-246 | «Start here» | U · UX до «майже готово» |
| F-247 | Scope & Progress на справжніх даних | U · UX до «майже готово» |
| F-248 | Три ширини | U · UX до «майже готово» |
| D-210 | Реєстр джерел у продукті | X · Реальні дані |
| W-220 | Всесвіт даних: synthetic або real | X · Реальні дані |
| F-220 | Перемикач SYNTH / REAL | X · Реальні дані |
| F-221 | Екран Data Sources & Owner actions | X · Реальні дані |
| R-220 | Рекордер і умови джерела | X · Реальні дані |
| R-221 | Адаптер DexScreener (без ключа) | X · Реальні дані |
| R-222 | Агрегати джерела — окремо | X · Реальні дані |
| R-223 | Адаптер Helius (за ключем) | X · Реальні дані |
| R-224 | Аналітика в REAL | X · Реальні дані |
| A-200 | Справжній AI-провайдер за ключем | G · AI з ключем |
| A-201 | Добовий ліміт у грошах | G · AI з ключем |
| A-202 | У запит іде лише пакет фактів | G · AI з ключем |
| I-210 | Дві години без нагляду | Z · Здача |
| I-211 | Чистий клон → живий продукт | Z · Здача |
| F-250 | Сторінка для власника | Z · Здача |
