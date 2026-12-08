# Sprint 02 — статус блоків

Оновлюється після кожного закритого блоку (Q-1). Джерела правди: `reports/sprint-02/*.log`,
`reports/sprint-02/screens/`, `docs/tasks/HANDOFF.md`.

| Блок | Статус | live-ресурсів (з 37) | задач каталогу (з 13) | Коментар |
|---|---|---|---|---|
| 0 · Борги й ворота | **partial** | 7 | 1 | W-030, F-030, I-032 — done; W-031, R-031, R-030a — partial; I-030, I-031, I-033, P-001 — not started |
| S · Синтетичний ринок | not started | 7 | 1 | блок не почато (ворота не закриті) |
| D · Data Platform | not started | 7 | 1 | — |
| N · Intelligence | not started | 7 | 1 | — |
| M · Simulation | not started | 7 | 1 | — |
| L · Budget & Strategy Lab | not started | 7 | 1 | — |
| A · AI Control Center | not started | 7 | 1 | — |
| P · Project Studio | not started | 7 | 1 | — |
| U · Інтерфейс | not started | 7 | 1 | — |
| O · Безперервна робота | not started | 7 | 1 | — |

## Блок 0 — детально

| Задача | Статус | Доказ |
|---|---|---|
| W-030 рендер за HTTPS-проксі | **done** | `W-030-before.log` (3 × mixed-content) → `W-030-after.log` (`RESULT: OK` для домену й внутрішньої адреси), `HttpsProxyUrlsTest` |
| F-030 `make ui-smoke` | **done** | `screens/internal/ui-smoke.json`, `screens/edge/ui-smoke.json` (13 сторінок, 0 проблем), `F-030-negative.log` |
| W-031 durable-споживання (Laravel) | partial | `contracts/nats/consumers.json`, лог `nats-init` (4 споживачі), pull + явний ack + стрипінг заголовків + DLQ; не доведені всі 5 перевірок ADR-0014 |
| R-031 durable-споживання (Rust) | partial | durable-споживач створює `nats-init`, `sim-runner` до нього приєднується й публікує події через HPUB з `Nats-Msg-Id` (без очікування ack — саме очікування зупиняло цикл) |
| R-030a наскрізний запуск | partial | `sim-runner` рахує запуск і публікує `completed` з `result_hash c35b46f5…5865fe` (== файловий replay); стабільних 5 прогонів поспіль немає: під час прогонів хост кілька разів перезапускав контейнери (`postgres: starting up`), через що частина запусків лишається `queued` |
| I-032 стан Windows/hosts | **done** | `schtasks`: задачі «MEME OS local site health» немає; стан у `docs/ops/EDGE.md` |
| I-030, I-031, I-033, P-001 | not started | — |

## Наступний крок

1. `sim-runner` → офіційний `async-nats` (ADR-0014 п.5 дозволяє прямо), щоб прибрати власний
   мінімальний клієнт із його read-timeout-ами.
2. `bash scripts/r031-acceptance.sh 5` на стабільному хості — має дати 5/5.
3. I-030 (runtime-образи + healthcheck + `service_healthy`), P-001, далі блоки S → D.
