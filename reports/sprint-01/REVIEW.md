# MEME OS · Sprint 01 — звіт для ревʼю

**Гілка:** `sprint-01` · **тег:** `sprint-01/done` · **база:** `lead/v0.2.0` (незмінений перший коміт архіву)
**Репозиторій:** https://github.com/DadjMahal/meme-os
**Дата:** 2026-12-07
**Домен:** https://memeos.local (логін `analyst@memeos.local`, пароль `memeos-demo-only`, усі демо-акаунти — `@memeos.local`)

Це головний документ для ревʼю. Логи-докази кожної задачі — у цій же теці (`reports/sprint-01/*.log`),
скріншоти — `reports/sprint-01/screens/`, повний звіт ліда з рішеннями та зупинками — `docs/tasks/HANDOFF.md`.

---

## 1. Підсумок одним абзацем

Блоки **A, B і D виконані повністю**. Блок **C виконаний у Laravel-частині** (JetStream-топологія, справжній
publish з ack, `bus:consume` з inbox-ідемпотентністю/DLQ/heartbeats, закриття аналітичних запусків
результатом дослідження, живі `system.pulse` і `system.services`), але з двох NATS-сервісів доведений лише
Laravel-бік: Rust `sim-runner serve` **написаний** (2 unit-тести, clippy чистий), однак наскрізний ланцюг
«кнопка → `completed` з `result_hash`» у живій системі **не доведений** — у цьому WSL контейнери кілька разів
втрачали DNS до сервісу `nats` посеред сценарію, тому **R-030a = partial**; Python `research-worker`
(**P-001**) **не початий**. Блок **E не брався** — умова входу (A–D повністю `done`) не виконана.

`make verify` зелений: 8 кроків, 163 PHP-тести (1629 assertions), 47 Python, 11 Rust, `vue-tsc` 0 помилок.
Реєстр UI: **7 live / 0 partial / 30 mock з 37**.

---

## 2. Як відкрити застосунок

| Що | Значення |
|---|---|
| URL | **https://memeos.local** |
| Демо-акаунти | `viewer@`, `analyst@`, `strategy@`, `operator@`, `administrator@` + `memeos.local` |
| Пароль | `memeos-demo-only` (з БД-сідера; реєстрація вимкнена — `POST /register` → 404) |
| Після входу | `/os` — 12 розділів, у кожного віджета бейдж **MOCK** або **LIVE** |
| Живі екрани | Simulation Lab (S-001), Analytics (AN-002), Operations (W-007/W-008), Progress |

### Інфраструктура домену

Домен віддає **спільний edge-проксі** хоста (`~/projects/_edge`, `docker compose` проєкт `edge`,
порти 80/443, `network_mode: host`). У нашому `docker-compose.yml` **немає** сервісу `caddy` і **немає**
публікації 80/443 — це вимога `~/projects/_edge/TEAM-RULES.md`.

* **стійкість до рестартів**: усі довгограючі сервіси мають `restart: unless-stopped` (postgres,
  redis, nats, web, horizon, reverb, bus-relay, bus-consumer, scheduler, sim-runner); одноразовий
  `nats-init` — без політики. Після рестарту WSL стек піднімається сам, без ручного `up -d`.
* наш vhost: `~/projects/_edge/sites/memeos.local.caddy` → `reverse_proxy 127.0.0.1:8000`;
  це єдиний файл поза репозиторієм, який ми редагуємо; чужі `sites/*.caddy` не змінювалися;
* наші порти (усі на 127.0.0.1): `8000` застосунок, `5432` Postgres, `6379` Redis, `4222/8222` NATS,
  `8080` Reverb, `5173` Vite;
* CA не створювали — використовується том `mizh-svitamy_caddy-data`, уже довірений у Windows;
* перевірка: `make edge-check` або `~/projects/_edge/edge.sh check` →
  `memeos.local 200`, `muster.local 307`, `selfdev.local 307`; `unrecognized directive` у логах Caddy — 0.

### Резолвінг `memeos.local` у Windows

Windows має знати адресу локального домену. Стан і інструменти:

* у `C:\Windows\System32\drivers\etc\hosts` — **окремий статичний рядок на кожен домен**
  (`127.0.0.1 memeos.local`), тому резолвер повертає чистий A-запис саме для цього імені;
* жодних фонових перевірок для цього не потрібно: адреса `127.0.0.1` не залежить від того,
  який IP отримала WSL після чергового рестарту — трафік іде через localhost-релей WSL, і
  зміна IP на цей шлях не впливає;
* ручний інструмент: `scripts/win/local-hosts.ps1` (запуск — `scripts/win/fix-memeos-local.cmd`,
  один UAC): вибирає адресу (спершу `127.0.0.1`, інакше поточний IP WSL), переписує **лише** записи
  про `memeos.local` (чужі домени в тих самих рядках зберігаються), пише через тимчасовий файл із
  резервною копією, скидає DNS-кеш і друкує перевірку; `-DryRun` — безпечний прогін без запису;
* **планових задач ми не створюємо**: `powershell.exe` у плановій задачі показує консольне вікно
  щоразу (навіть із `-WindowStyle Hidden`), а періодична перевірка тут не потрібна;
* перевірка вручну: `ping memeos.local` → `127.0.0.1`, `curl -k https://memeos.local/login` → `200`.

---

## 3. Статус по блоках і задачах

| Блок | Задачі | Статус | Доказ |
|---|---|---|---|
| **A · запускається** | I-001, P-000, R-001, W-001, W-002, W-003, I-002 | done | `I-001.log`, `P-000.log`, `R-001.log`, `W-001.log`, `W-002.log`, `W-003.log`, `I-002.log` |
| **B · видно** | F-001, F-006, F-003, F-009 | done | `F-001.log`, `F-006.log`, `F-003.log`, `F-009.log`, `screens/` |
| **C · шина справжня** | I-003, W-004, W-005, AN-004, W-006 | done | `I-003.log`, `W-004.log`, `W-005.log`, `D-block.log` |
| | R-030a | **partial** | `R-030a.log` — код написаний, e2e не доведений |
| | P-001 | **not started** | — |
| **D · перші live-екрани** | S-001, AN-002, W-007, W-008 | done | `D-block.log` |
| **E · понад план** | AN-020, A-003, A-004, A-006, W-022, R-010, R-011, AN-003 | не брався | умова входу не виконана |

### Що саме зроблено в C (Laravel-бік)

* **I-003** — 7 JetStream-стрімів за `contracts/nats/streams.json`, ідемпотентне створення,
  відмова створювати стрім, що покриває `exec.>` (заборонений префікс).
* **W-004** — `NatsBusTransport`: PUB + заголовки + JS-ack; дедуплікація за `Nats-Msg-Id`;
  при недоступності брокера — `pending` + лічильник спроб (нічого не губиться).
* **W-005** — `bus:consume`: inbox-ідемпотентність, DLQ через outbox, статусна драбина лише вперед,
  heartbeats, reconnect-loop.
* **AN-004** — результат дослідження (`research.result.v1.>`) закриває аналітичний запуск.
* **W-006** — heartbeats від web/scheduler/horizon/bus-relay/bus-consumer → живі
  `system.pulse` і `system.services` (unknown / ok / down > 30 с).

---

## 4. Числа для перевірки (`make verify`)

| Метрика | Значення |
|---|---|
| кроки `make verify` | **8 / 8**, `VERIFY OK: 8 steps passed`, `EXIT=0` |
| Python-тести | 47 passed (фікстури детерміновані) |
| Rust-тести | 11 (2 контракти, 7 sim-core, 2 sim-runner); `cargo fmt` + `clippy` чисті |
| PHP-тести | 163 passed, 1629 assertions |
| `vue-tsc --noEmit` | 0 помилок |
| Спільні вектори | fill **18/18**, планувальник **33/33** |
| Sample replay | байт-ідентичний двічі; `result_hash` = `c35b46f5f2d53efbb739ccb4a3a7a277747a7bf454d253c6ca800a45ca5865fe` |
| Реєстр UI | live **7**, partial **0**, mock **30** з 37 |
| Демо-акаунти | 5 (viewer / analyst / strategy / operator / administrator) |

---

## 5. Живі ресурси (7 із 37)

| Ресурс | Ендпоінт | Що всередині |
|---|---|---|
| `simulations.runs` | `GET /api/v1/simulations`, `POST /api/v1/simulations/sample` | останні 50 запусків із БД; кнопка «Run sample replay» (Analyst+) з опитуванням кожні 5 с |
| `analytics.runs` | `GET /api/v1/analytics/runs` | журнал `analysis_runs`; scheduler щохвилини планує `ops.outbox_backlog` |
| `ops.audit_log` | `GET /api/v1/ops/audit-log` | append-only аудит, право `operations.manage` (analyst → 403) |
| `ops.kill_switch` | `GET /api/v1/ops/kill-switch`, `POST /api/v1/ops/ai-pause` | прапорець AI + audit в одній транзакції; нечитний прапорець = «paused» (fail-closed) |
| `system.pulse` | `GET /api/v1/system/pulse` | реальні лічильники; невимірюване — `null` → «unknown», не 0 |
| `system.services` | `GET /api/v1/system/services` | heartbeats сервісів |
| `analytics.jobs` | `GET /api/v1/analytics/jobs` | каталог аналітики |

Решта 30 ресурсів — MOCK: вони віддають дані з фікстур і **явно позначені** бейджем, з
контрактним тестом на кожен (37/37 контрактів, `F-006.log`), включно з flip-тестом
(«mock → live без маршруту ламає контракт»).

---

## 6. Чого немає і чому (чесно)

### R-030a — partial (Rust `sim-runner serve` в NATS-режимі)

Написано: durable-створення, підписка на `sim.cmd.v1.start`, події `accepted`/`completed`/`failed`
в Envelope з `Nats-Msg-Id`, heartbeat кожні 10 с, перевірка `dataset_ref`, DNS-retry при підключенні.
2 unit-тести зелені, clippy чистий. Сценарій перевірки готовий: `bash scripts/e2e-sim.sh`.

**Що не доведено:** запуск із UI доходить до `queued` і там лишається — у цьому WSL контейнери
кілька разів втрачали DNS-імʼя `nats` («Name or service not known», «Connection refused») і
перезапускалися посеред сценарію. Лог спроб — `reports/sprint-01/R-030a.log`.

**Як домацати до done на стабільному Docker-хості:**
```bash
cd ~/projects/memeos && docker compose --profile app up -d
bash scripts/e2e-sim.sh    # очікування: run → completed, result_hash == файловому replay
```

### P-001 — not started (Python research-worker у NATS-режимі)

Не починався: бюджет прогону вичерпано. Laravel-частина під нього готова й протестована
(`bus:consume` обробляє `research.result.v1.>` і закриває запуски аналітики, 4 гілки + повторна
доставка — `ResearchResultHandlerTest`).

### Блок E

Не брався: умова входу (A–D повністю `done`) не виконана.

---

## 7. Захищені шляхи (AGENTS.md §5)

Зміни лише там, де це було необхідно, кожна описана в `docs/tasks/HANDOFF.md`:

* `services/rust/crates/sim-core/src/fill.rs` — `ceil_div` → `a.div_ceil(b)` (clippy, поведінка не змінена;
  доведено 18/18 векторами);
* `replay.rs`, `meme-contracts/lib.rs`, `sim-runner/main.rs` — форматування (`cargo fmt`);
* `config/memeos.php` — `live_execution` лишається буквальним `false` (guardrail у `make verify`).

---

## 8. Як перевірити за 5 хвилин

```bash
cd ~/projects/memeos

make verify          # Python + фікстури + Rust + replay + PHP + Vue + guardrails + реєстр  → 8/8
make edge-check      # memeos.local 200, muster.local 307, selfdev.local 307
curl -k https://memeos.local/login   # 200
make sim-sample      # двічі → байт-ідентичний результат, result_hash c35b46f5…

# на стабільному Docker:
bash scripts/e2e-sim.sh              # R-030a: run → completed
```

У браузері: `https://memeos.local` → логін → `/os`; у кожного віджета бейдж MOCK/LIVE;
Simulation Lab → «Run sample replay» (видно лише Analyst+); Operations → тумблер AI-pause
пише аудит і працює fail-closed.

---

## 9. Артефакти

| Що | Де |
|---|---|
| цей звіт | `reports/sprint-01/REVIEW.md` |
| HTML-версія для перегляду | `reports/sprint-01/review-pack.html` |
| логи-докази (по файлу на задачу) | `reports/sprint-01/*.log` (+ `verify.log`, `D-block.log`) |
| скріншоти | `reports/sprint-01/screens/` (13 екранів 1440×900), `screens/block-b/`, `screens/preview/` |
| інфраструктура домену | `docs/ops/EDGE.md`, `reports/sprint-01/EDGE.md` |
| інструменти резолвінгу в Windows (ручні, без фонових задач) | `scripts/win/local-hosts.ps1`, `fix-memeos-local.cmd` |
| звіт ліда (рішення, зупинки, захищені шляхи) | `docs/tasks/HANDOFF.md` |
| return-архів снапшота | `reports/sprint-01/meme-os-return-S01-20261207.zip` (у репозиторії тимчасово, приберемо після завершення проєкту) |
| git | `origin/sprint-01`, тег `sprint-01/done` |

> Архів у репозиторії зберігається **тимчасово**, для зручності ревʼю; після завершення проєкту
> видалимо з репозиторію (залишиться у ліда).
