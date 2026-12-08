# MEME OS · Sprint 02 — звіт для ревʼю

**Гілка:** `sprint-02` · **база:** `sprint-01` (вершина) · **Коміт патча:** `lead: patch 002`
**Дата:** 2026-12-08 · **Домен:** https://memeos.local (`analyst@memeos.local` / `memeos-demo-only`)

Це головний документ спринту. Логи — `reports/sprint-02/*.log`, знімки через домен —
`reports/sprint-02/screens/edge/`, статуси по кожній із 66 задач — `docs/tasks/HANDOFF.md`
(розділ `## [ПОМІЧНИК] Sprint 02`).

---

## 1. Підсумок

Спринт **не завершений**: закрито **блок 0 частково**. Закрито два борги, які блокували все інше:

* **Z-1 / W-030 — порожня сторінка за доменом.** Причина не «гіпотеза», а вимір: HTML з
  `https://memeos.local` посилався на `http://memeos.local/build/assets/*.js`, і браузер блокував їх
  як mixed content. Після виправлення `asset_check` дає `RESULT: OK` для домену й для внутрішньої
  адреси (`W-030-before.log` → `W-030-after.log`).
* **Z-2 / W-031 + R-031 — втрачені команди.** durable-споживачі тепер оголошені в
  `contracts/nats/consumers.json` і створюються `nats-init`; `bus:consume` тягне з них із явним ack,
  `sim-runner` приєднується до свого durable-споживача. Перший наскрізний прогін доходить до
  `completed` з `result_hash`, що дорівнює файловому replay.

**Чого бракує для блоку 0:** стабільності `sim-runner` (див. §5) і задач I-030, I-031, I-033, P-001.
Решта блоків (S, D, N, M, L, A, P, U, O) не почата — див. §6.

`make verify` зелений (8 кроків + новий крок `ui-smoke`), Python 62, Rust 11, PHP 167, `vue-tsc` 0.

---

## 2. Що саме зроблено в блоці 0

| Задача | Статус | Доказ |
|---|---|---|
| W-030 | done | `W-030-before.log` (3× mixed-content) → `W-030-after.log` (`RESULT: OK` ×2); `HttpsProxyUrlsTest` (3 тести: довірений проксі → https, недовірений → заголовок ігнорується, у коді немає зірочки) |
| F-030 | done | `screens/internal/ui-smoke.json`, `screens/edge/ui-smoke.json` — 13 сторінок, 0 проблем; `F-030-negative.log` — з вимкненим W-030 прогін падає (сторінка порожня) |
| W-031 | partial | `contracts/nats/consumers.json`; `nats-init` лог створення 4 споживачів; `bus:consume` — pull з ack, стрипінг `NATS/1.0`-заголовків, DLQ. Не доведені всі 5 перевірок ADR-0014 |
| R-031 | partial | `R-030a.log` — запуск доходить до `completed`, але повторні публікації впираються в ack-шлях власного Rust-клієнта |
| R-030a | partial | перший прогін: `E2E OK ... result_hash c35b46f5…5865fe` (== файловий replay); 5 прогін поспіль — ні |
| I-032 | done | `schtasks`: задачі «MEME OS local site health» немає (видалена 2026-12-07) |
| P-001, I-030, I-031, I-033 | not started | див. HANDOFF |

### Зміни в коді (дозволені Q-6)

* `apps/web/bootstrap/app.php` — `trustProxies` зі списку `TRUSTED_PROXIES` (без зірочок);
* `apps/web/.env` (приватний) — `APP_URL=https://memeos.local`, `TRUSTED_PROXIES=…`;
* `.env.example` — пояснення обох змінних; `SANCTUM_STATEFUL_DOMAINS` покриває домен;
* `Makefile` — `app` збирає асети, якщо немає маніфесту, і прибирає застарілий `public/hot`;
  нові цілі `ui-smoke`, `ui-smoke-edge`; `edge-check` тепер робить браузерний прохід;
* `docker-compose.yml` — `TRUSTED_PROXIES` для `web`, `extra_hosts: memeos.local:host-gateway`
  для контейнера знімків (щоб прохід через домен ішов справді через edge);
* `scripts/ui-smoke.mjs` (новий), `scripts/r031-acceptance.sh` (новий),
  `contracts/nats/consumers.json` (новий), `scripts/nats-init.sh` (споживачі),
  `apps/web/app/Console/Commands/BusConsumeCommand.php`, `services/rust/crates/sim-runner/src/nats.rs`.

Захищені шляхи: поведінка `sim-core`, fact-gate, планувальника й `ExecutionGate` **не змінювалася**.

---

## 3. Перемикання реєстру UI

**Перемикань немає.** Реєстр лишається 7 live / 0 partial / 30 mock із 37. Причина: правило L вимагає
восьми пунктів одночасно (справжній ендпоінт, еталонний тест, `meta.origin`, порожня БД, права,
point-in-time, p95, знімок через домен) — жоден ресурс блоку 0 їх не стосується, а блоки S/D, які
вводять дані, не почато. Каталог аналітики: **1 з 13** задач увімкнено (без змін).

---

## 4. Годинний прогін (I-034)

**Не виконувався.** Умова сенсу — стабільний блок 0; при незакритому R-031 прогін міряв би
нестабільність власного клієнта, а не систему. Чесний статус: `not started`.

Спостереження, які все ж зібрані під час роботи (для I-031):
контейнери кілька разів поспіль стартували «Up N seconds» після рестартів WSL; `docker inspect`
показує `RestartCount=0` для довгограючих сервісів із `restart: unless-stopped` — тобто самі
контейнери не падають, перезапускається вся WSL-машина. Ознак OOM не бачив.

---

## 5. Оцінювання якості `baseline-v0` (P-040)

**Не виконувалося**: аналітика `baseline-v0` (блок N) не реалізована, розмітка теж. Чесний статус:
`not started`.

---

## 6. Статус блоків

| Блок | Статус | Коментар |
|---|---|---|
| 0 · Борги й ворота | **partial** | W-030 done, F-030 done, I-032 done; W-031/R-031/R-030a partial; I-030, I-031, I-033, P-001 не почато |
| S · Синтетичний ринок | not started | — |
| D · Data Platform | not started | — |
| N · Intelligence | not started | — |
| M · Simulation | not started | — |
| L · Budget & Strategy Lab | not started | — |
| A · AI Control Center | not started | — |
| P · Project Studio | not started | — |
| U · Інтерфейс | not started | — |
| O · Безперервна робота | not started | — |

---

## 7. Головна перешкода й що з нею робити

`sim-runner` використовує власний мінімальний NATS-клієнт. Він коректно приєднується до
durable-споживача, отримує команду, рахує запуск і публікує `completed` (перший прогін це довів),
але **не отримує JetStream-ack** на регулярних публікаціях: `nats read: Resource temporarily
unavailable`. Наслідок — цикл споживання не просувається стабільно, тому 4 з 5 прогонів лишаються
в `queued`.

ADR-0014 п.5 прямо дозволяє перейти на офіційний клієнт («вирішує тест, а не смак»). Наступний крок
у Sprint 02: `async-nats` для `sim-runner` (не для `sim-core`), після чого
`bash scripts/r031-acceptance.sh 5` має дати 5/5, і блок 0 закривається.

---

## 8. Зміни поза репозиторієм

* Планова задача Windows «MEME OS local site health» — **видалена** (блимала консоллю; періодичність
  не потрібна: у hosts статичний `127.0.0.1 memeos.local`). Підтверджено `schtasks` — задач немає.
* Правила Hyper-V firewall (TCP 80/443/3000/3001/8000) оновлені спільним інструментом хоста
  `~/projects/selfdev-work/tools/wsl-firewall.ps1` після рестарту WSL — інакше з Windows домени не
  відкривалися. Чужі файли й контейнери не змінювалися.
* `~/projects/_edge/sites/memeos.local.caddy` — власний vhost (дозволено правилами хоста).

---

## 9. Як перевірити

```bash
cd ~/projects/memeos

make verify            # 8 кроків + ui-smoke (браузерний прогін усередині)
make edge-check        # edge.sh check + браузерний прогін через https://memeos.local
make ui-smoke-edge     # окремо: 13 сторінок через домен, знімки в reports/sprint-02/screens/edge

python3 scripts/asset_check.py https://memeos.local/login http://127.0.0.1:8000/login --insecure

bash scripts/r031-acceptance.sh 5    # R-030a/R-031: 5 прогонів + рестарт + пізній старт споживача
```
