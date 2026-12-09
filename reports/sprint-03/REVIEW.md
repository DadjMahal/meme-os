# Sprint 03 — підсумок (2026-12-09)

Гілка `sprint-03`. Теги: `sprint-03/block-0`, `sprint-03/visual`.

## Що тепер видно
`http://127.0.0.1:1003/os` (і `https://memeos.local/os`) — 13 екранів за прототипом плюс `/os/kit` і сторінки
деталей: Command Center, Market Radar, досьє токена, гаманці й профіль, Fraud Explorer, Simulation Lab, Budget Lab,
Strategy Lab, Analytics & Agents, AI Control Center, Project Studio, Operations & Security, Scope & Progress.
Галерея всіх 16 маршрутів: `reports/sprint-03/gallery.html`.

## Блок 0 (розблокування) — закрито
| Задача | Результат |
|---|---|
| I-039 | `make doctor` (exit 1 на проблемі) і `make bus-reset`; лог `reports/sprint-03/I-039.log` |
| W-035 | `bus:consume` читає через офіційний клієнт (`JetStreamPuller`), застосовує через `InboxProcessor` (inbox + обробник + DLQ в одній транзакції); сокет-коду 0 рядків |
| R-034 | **PASS 5/5** — 5 запусків поспіль, рестарт споживача посеред польоту, пізній старт споживача, `num_ack_pending=0`, DLQ порожній: `reports/sprint-03/R-034.log` |
| I-038 | 7 образів запінено за digest (`docker/images.lock`), том і дані не чіпано |

Після R-034 у HANDOFF закрито R-032, R-031, R-030a, W-031 — це ті самі дефекти Z-8/Z-9, які блокували Sprint 02.

## Блок V — закрито (F-100…F-116)
Код екранів написав лід (патч 005); моя частина — підготовка й приймання:
* `kit/DataTable.vue` — слот клітинки (Z-21), `kit/Panel.vue` — `data-source` і span лише від `xl` (Z-19, Z-20);
* `kit/index.ts` — 14 експортів, усі компоненти показані на `/os/kit`;
* `layouts/OsShell.vue` — ключі меню = ключі реєстру (Z-16), пункт Scope & Progress веде на `/os/progress`;
* `data/actions.ts` — обидві дії йдуть через `data/api.ts` тим самим запитом, що й наявні кнопки;
* 12 маршрутів + палітра `Ctrl K` (F-115) + `make ui-shots` і галерея (F-116).

## Змінено в коді ліда по суті (не через компілятор)
1. `Panel.vue` — текст стану `forbidden` тепер «Немає доступу …»: `ui-smoke` вимагає видимого стану відмови, інакше
   403 вважається помилкою екрана.
2. `scripts/ui-smoke.mjs` — нові екрани рахуються за `section[data-source]`, а не за старою сіткою `section.mo-w`;
   відмова (403) зараховується, якщо на екрані є панель без джерела.
3. `OsShellTest` — тести Sprint 01 очікували `memeos/Section` на кожній секції; тепер вони звіряються з таблицею
   маршрутів `SPRINT-03-PART2.md`, сума реєстру береться з файлу контракту, а не з числа 37.

## Домен
`memeos.local` веде на `127.0.0.1:1003` (vhost `_edge/sites/memeos.local.caddy`). Діагностика:
`reports/sprint-03/edge-502.log` — `ws-check.sh memeos`: застосунок 200, `https://memeos.local` 200,
`https://memeos.localhost` 200. Раніше 502 давав другий (мертвий) апстрім `127.0.0.1:8000` у тому ж vhost;
його прибрано з дозволу власника.

## Перевірки
* `make ui-smoke` (внутрішня адреса): **16 сторінок, 0 проблем**.
* `make ui-shots`: 16 знімків, 0 консольних помилок.
* `npx vue-tsc --noEmit` + `npm run build`: чисто.
* PHP **171/171**, Python 62/62, Rust 11/11 + `meme-bus` 3/3.

## Далі за чергою
`python3 scripts/queue.py next` → перенесені блоки Sprint 02 (R-010 … O-*, 51 задача). Блок 0 і блок V закриті.
