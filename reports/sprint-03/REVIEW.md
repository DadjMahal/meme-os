# Sprint 03 — фінальний звіт для рев'ювера (2026-12-12)

Гілка `sprint-03`. Черга порожня: `python3 scripts/queue.py status` → **71 задача, 0 not started, 0 partial,
69 done, 0 blocked, 2 superseded**. Ворота `make verify` — **9/9 кроків, зелено** (лог
`reports/sprint-03/verify-report.log`). Усе нижче перевірено запуском 2026-12-12, не переказом.

## 1. Гілка, теги, коміти

* `origin/sprint-03`: 62 коміти від `sprint-02`, 97 від `main`.
* Теги: `sprint-03/block-0`, `sprint-03/visual`; обидва вказують на `f231fc3` — коміт звіту, у якому блок 0 і блок V були вже закриті.
  Це маркери закриття, а не прив'язка до конкретної задачі.
* Код і знімки: `4c655c0` (зелені Rust-ворота), `30e1542` (16 знімків + галерея після блоку C).
* Далі — тільки docs: `d13b55b` (цей звіт і виправлення шляхів), `ea6b118` (куди вказують теги), `577b3b5` (промпт ревювера — в репозиторії), `b4d35f0` (посилання на докази замість тимчасових тек); далі — цей звіт і текст для ревювера. Код від зеленого прогону `make verify` не змінювався: `git diff 4c655c0..HEAD -- services apps scripts contracts docker` порожній.

## 2. Що власник бачить (перевірено запуском)

| Що | Стан |
|---|---|
| `http://127.0.0.1:1003/os` | 200 (порт `WEB_PORT`, контейнер слухає 8000) |
| `https://memeos.local/os` | 200; vhost `~/projects/_edge/sites/memeos.local.caddy` → `reverse_proxy 127.0.0.1:1003` (єдиний апстрім, мертвий 8000 прибрано 2026-12-09) |
| `~/projects/_workspace/scripts/ws-check.sh memeos` | 3× OK: застосунок 200, `https://memeos.local` 200, `https://memeos.localhost` 200 |
| Маршрутів у продукті | 16: 13 екранів прототипу + `/os/kit` + досьє токена + профіль гаманця |
| Галерея | `reports/sprint-03/gallery.html` — 16 знімків 1440×900, переснято після блоку C |
| Реєстр UI | **37 live / 0 partial / 2 mock з 39**; обидва mock — `market.tape`, `candidates.pipeline` (F-102, додані за правилом V-3) |

## 3. Блок 0 — розблокування (4/4)

| Задача | Доказ |
|---|---|
| I-039 | `make doctor` (read-only, exit 1 на проблемі) і `make bus-reset`; здоровий стек — exit 0, зупинений nats — exit 1 із назвою перевірки: `reports/sprint-03/I-039.log` |
| W-035 | `bus:consume` читає через офіційний клієнт (`JetStreamPuller`), застосовує через `InboxProcessor` (inbox + обробник + DLQ в одній транзакції); власного сокет-коду 0 рядків: `reports/sprint-03/W-035.log` |
| R-034 | `scripts/bus-acceptance.sh` → **PASS 5/5**: 5 запусків поспіль, рестарт `bus-consumer` посеред польоту, пізній старт споживача, `num_ack_pending=0`, DLQ порожній: `reports/sprint-03/R-034.log` |
| I-038 | 7 образів запінено за digest (`docker/images.lock` + `docker-compose.yml`), том і дані не чіпано, `make doctor` exit 0: `reports/sprint-03/I-039.log` |

Після R-034 у HANDOFF закрито R-032, R-031, R-030a, W-031 — це ті самі дефекти Z-8/Z-9, що блокували Sprint 02.

## 4. Блок V — видимий продукт (17/17)

F-100…F-116 закриті; екрани зібрані з `kit/` за прототипом, кожен проходить `make ui-smoke` і має знімок.
Зауваження проміжного рев'ю закриті так:

| Зауваження | Як закрито |
|---|---|
| Z-15 обсяг | облік — одна команда `queue.py`, зупинка — його код виходу (`docs/process/LOOP.md`) |
| Z-16 ключі меню | `layouts/OsShell.vue` читає ключі реєстру; `Scope & Progress` веде на `/os/progress` |
| Z-17 домен 502 | причина — другий, мертвий апстрім `8000` у vhost; прибрано, домен 200 (розділ 2) |
| Z-18 блок 0 після екранів | виконано в цьому порядку |
| Z-19 крихкий підрахунок бейджів | `Panel` віддає `data-source`, `scripts/os-shots.mjs` рахує за ним |
| Z-20 сітка | `span` діє лише від `xl` |
| Z-21 таблиця без слотів | `kit/DataTable.vue` має слот клітинки |

Знімки: `reports/sprint-03/screens/` (16 файлів). Відхилення від прототипу названі в `DECISIONS-LOG.md`
(SVG-графіки замість ECharts, F-101).

## 5. Блок C — перенесене зі Sprint 02 (53 задачі: 51 done, 2 superseded)

| Блок | Задачі | Доказ |
|---|---|---|
| S · синтетичний ринок | R-010, R-011, R-040, R-041, R-042, R-012, W-032, F-031→superseded | `reports/sprint-03/R-041.log`, `reports/sprint-03/S-030.log` |
| D · Data Platform | D-010, D-011, D-012, W-020, D-013, AN-005, D-040 | `reports/sprint-03/D-010.log` … `D-013.log`, `D-040.md`, `AN-005.log` |
| N · Intelligence | D-020…D-031, W-021, P-040, F-032→superseded | `reports/sprint-03/N-block.log`, `P-040.md` + `P-040.json` |
| M · Simulation | S-030, R-030, S-010, S-011, S-012 | `reports/sprint-03/S-030.log`, `R-030.log`, `M-block.log` |
| L · Budget & Strategy Lab | W-022, S-020, S-021, S-022, S-023 | `reports/sprint-03/W-022.log`, `L-block.log` |
| A · AI Control Center | A-010, A-003, A-004, A-005, A-006, AN-020, AN-003, AN-021, AN-030, AN-031 | `reports/sprint-03/A-block.log` |
| P · Project Studio | PJ-001, PJ-002 | `reports/sprint-03/P-block.log` |
| O · безперервна робота | AN-041, I-034, I-035, I-036 | `reports/sprint-03/AN-041.log`, `I-034-soak.log`, `reports/sprint-02/I-035-demo.log`, `reports/sprint-03/I-036.log` |

Найважливіше з блоку C:

* **R-034 5/5** — запуск із кнопки доходить до `completed` з `result_hash`, рівним файловому replay.
* **D-010** — `market.pulse` live, p95 5.8 мс (через HTTP kernel, не сокет — названо в HANDOFF).
* **D-040** — вимірювання 24 год / 7 діб: 291 MB і `liquidity_changes` p95 13 с на 163 184 знімках;
  рекомендація — без гіпертаблиць, спершу переписати запит (`reports/sprint-03/D-040.md`).
* **P-040** — оцінка на прихованій розмітці без підгонки параметрів: rug recall 1.0 / precision 0.5,
  rings 1.0 / 0.33, snipers 1.0 / 0.5, smart wallets 2/2 у топ-квартилі.
* **AN-041** — каталог 12 з 13 задач увімкнено, кожна має `succeeded` від власного тригера.
* **I-034** — 60 хв без нагляду, `RESULT: OK`; **I-035** — `make demo` з чистого клону, `DEMO READY`;
  **I-036** — `db-backup`/`db-restore` з чесним round-trip.

## 6. Ворота (повний вивід — `reports/sprint-03/verify-report.log`)

| Крок | Результат |
|---|---|
| Python | **105 тестів, OK** (у т.ч. `test_task_docs`, `test_queue`) |
| Фікстури | генератори детерміновані, `git diff` порожній |
| Rust | fmt + clippy `-D warnings` + **50 тестів** зелено |
| Replay | два прогони побайтово однакові, `result_hash` є |
| Laravel | **296 тестів / 2231 твердження, PASS** на PostgreSQL |
| Vue | `vue-tsc --noEmit` 0 помилок, `npm run build` зелений |
| Guardrails | секретів немає, `sim-core` чистий, live execution `false` |
| UI smoke | **16 сторінок, 0 проблем** внутрішньою адресою |
| Реєстр UI | live 37 / partial 0 / mock 2 з 39 |

## 7. Виправлено в цій сесії

1. **`make verify` був червоний на кроці 3.** Пін тулчейну 1.94.1 (`ea1355c`) зробив ворота
   відтворюваними, але clippy нового stable відхилив код, який старий пропускав; один із лінтів викрив
   **тест, що не міг упасти** — `scenario_it` містив `.any(...) || true`. Виправлено по суті (`4c655c0`):
   `is_multiple_of`, прибране мертве присвоєння, два `allow` із причиною (поле контракту, широкий білдер),
   замість `|| true` — справжній тест «sniper-пул дає 6 покупок у перші 10 с».
2. **Галерея й знімки були від 2026-12-09**, до блоку C: не показували Budget/Strategy Lab, панель
   performance на Command Center і LIVE-бейджі. Переснято, 16 маршрутів, 0 консольних помилок (`30e1542`).
3. **Хибний шлях у HANDOFF**: `scripts/win/local-hosts.ps1` / `fix-memeos-local.cmd` у репозиторії немає
   з коміту `6f0c12c` (WORKSPACE-RULES v1). Замінено на фактичний інструмент хоста
   `~/projects/_workspace/windows/ws-windows.ps1`.
4. Рішення записані в `docs/tasks/DECISIONS-LOG.md`; у HANDOFF доданий рядок про здачу.
5. **Прибрано робочі теки на хості** (`memeos-freshclone`, `memeos-sprint-03-gallery`, `memeos-work` — клон і чорнові файли попередніх сесій, ~360 MB) і виправлено три посилання в `reports/sprint-02/`, які вели на зниклі шляхи; докази лишились у репозиторії (`b4d35f0`).

## 8. Межі й відкриті речі (щоб не виглядало краще, ніж є)

* Два ресурси лишаються `mock` за правилом V-3 (`market.tape`, `candidates.pipeline`) — це демо-стрічка
  й пайплайн кандидатів до появи живих даних.
* `live execution` вимкнено (`config/memeos.php`), `live.approve` неможливий навіть адміністратору — ADR-0008.
* Відкриті рішення власника: OD-1 (мережа MVP), OD-2 (GMTO/RPC доступи), OD-3 (AI-провайдери й бюджет).
* AI-провайдер — `local-stub` (ADR-0021): тексти агентів детерміновані й позначені `STUB`, не справжня модель.
* D-040: `liquidity_changes` на 7-денному обсязі — 13 с; до Phase 4 запит треба переписати (рекомендація в логу).
* На Command Center «Market pulse» порожній за останні 6 год і в панелі System у `bus-consumer` старий
  heartbeat — це чесні порожні/застарілі стани, не помилки екрана; консоль і запити чисті.
* `I-033` (Sprint 02, не переносився) лишився `partial`: `timescaledb` свідомо не запінено, пін ламає
  наявний том — рішення ліда окреме.

## 9. Як перевірити самому

```bash
cd ~/projects/memeos && git checkout sprint-03 && git pull
python3 scripts/queue.py status          # 69 done, 2 superseded, QUEUE EMPTY
make verify                              # 9 кроків, VERIFY OK
make ui-shots                            # 16 знімків + reports/sprint-03/gallery.html
~/projects/_workspace/scripts/ws-check.sh memeos
```

Відкрити `https://memeos.local/os` (логін `analyst@memeos.local`, пароль з `MEMEOS_DEMO_PASSWORD` у `.env`)
і `reports/sprint-03/gallery.html`.

## 10. Текст для ліда

`origin/sprint-03`, теги `sprint-03/block-0` і `sprint-03/visual`, останній код — `30e1542`, ворота —
`reports/sprint-03/verify-report.log` (9/9), звіт — цей файл. Відхилень від задачі, які не названі в
`DECISIONS-LOG.md`, немає. Зупинок не було.

## 11. Помилки в текстах промптів (виправлено для наступного промпту)

| У промптах було | Насправді |
|---|---|
| домен 502 / «застосунок на `127.0.0.1:8000`» (Sprint 03, частина 2) | застосунок на **1003** (`WEB_PORT`), vhost веде на 1003; 8000 — лише порт усередині контейнера |
| `ws-check.sh memeos` без шляху | `~/projects/_workspace/scripts/ws-check.sh memeos` |
| `scripts/win/local-hosts.ps1`, `fix-memeos-local.cmd` (HANDOFF Sprint 01) | їх немає з `6f0c12c`; інструмент хоста — `~/projects/_workspace/windows/ws-windows.ps1` |
| `reports/sprint-03/screens/<маршрут>.png` | для сторінок деталей імена не з маршруту: `tokens-demo-1.png`, `wallets-demo-1.png` |
| «13 екранів» як повний перелік | 16 маршрутів: 13 + `/os/kit` + токен + гаманець |

Готовий виправлений промпт для рев'ювера — `reports/sprint-03/REVIEW-PROMPT.md` (лежить у репозиторії,
поруч зі звітом: тека задач на хості призначена лише для архівів і промптів власника).

Готовий текст для відправки ревюверу — `reports/sprint-03/REVIEW-MESSAGE.md`.
