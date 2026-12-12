# MEME OS · Sprint 03 — промпт рев'юверу (виправлений, 2026-12-12)

Ти рев'ювер Sprint 03. Це **виправлена** версія промпту: у попередніх текстах (Sprint 03 і Sprint 03, частина 2)
були шляхи, порти й імена файлів, яких у проєкті не існує. Нижче — фактичне середовище, виправлення й точний
перелік того, що перевірити. Нічого не змінюй у сусідніх проєктах, hosts, проксі та WSL-конфігурації.

## 0. Середовище (перевірені факти, не переказ)

* Хост: Windows 11. Тека задач — `C:\Users\seria\Desktop\FreePi\memeos` (промпти, архіви патчів, тимчасові
  логи). Тут нічого не запускати.
* WSL: дистрибутив **`Ubuntu-26.04`**. Команда `wsl -d Ubuntu` завершується `WSL_E_DISTRO_NOT_FOUND`.
* Репозиторій: `~/projects/memeos` у WSL, гілка **`sprint-03`**, remote `DadjMahal/meme-os`.
* Сусідні проєкти: `~/projects/muster-web`, `~/projects/selfdev`. Спільний edge-шар: `~/projects/_edge`,
  інструменти хоста: `~/projects/_workspace`. **Їх не чіпати** — тільки читати.
* Домени: `https://memeos.local`, `https://muster.local`, `https://selfdev.local`.
  Vhost MEME OS: `~/projects/_edge/sites/memeos.local.caddy` → `reverse_proxy 127.0.0.1:1003`.
* Застосунок: `http://127.0.0.1:1003/os` (порт `WEB_PORT`; `8000` — це порт **усередині** контейнера `web`).

## 1. Виправлення до попередніх промптів (не повторюй їхніх помилок)

| У промптах було | Правильно |
|---|---|
| «застосунок на `127.0.0.1:8000`», «домен віддає 502, бо vhost веде на 8000» | застосунок на **1003**; vhost веде на 1003, домен віддає 200 (мертвий 8000-апстрім прибрано 2026-12-09) |
| `ws-check.sh memeos` без шляху | `~/projects/_workspace/scripts/ws-check.sh memeos` |
| `scripts/win/local-hosts.ps1`, `fix-memeos-local.cmd` (HANDOFF Sprint 01) | цих файлів немає з коміту `6f0c12c` (WORKSPACE-RULES v1); інструмент хоста — `~/projects/_workspace/windows/ws-windows.ps1` |
| `reports/sprint-03/screens/<маршрут>.png` | для сторінок деталей імена не з маршруту: `tokens-demo-1.png`, `wallets-demo-1.png` |
| «13 екранів» як повний перелік | 16 маршрутів: 13 екранів прототипу + `/os/kit` + досьє токена + профіль гаманця |
| «патч у теці задач» | архіви `meme-os-patch-004-20261209.zip` і `meme-os-patch-005-20261209.zip` лежать у `~/projects/` (на рівень вище репозиторію), уже застосовані |
| `make verify` «8 кроків» (Sprint 01) | зараз **9 кроків** (додано UI smoke і підрахунок реєстру) |

## 2. Що зробити (у цьому порядку, усередині WSL)

```bash
wsl -d Ubuntu-26.04
cd ~/projects/memeos
git checkout sprint-03 && git pull
python3 scripts/queue.py status            # 71 задача: 69 done, 2 superseded, QUEUE EMPTY
make verify                                # 9 кроків → VERIFY OK (≈12 хв)
make ui-shots                              # 16 знімків + reports/sprint-03/gallery.html
~/projects/_workspace/scripts/ws-check.sh memeos
```

Далі — очима: `https://memeos.local/os` (логін `analyst@memeos.local`, пароль з `MEMEOS_DEMO_PASSWORD` у `.env`)
і `reports/sprint-03/gallery.html`.

## 3. Що має зійтися (числа з зелених воріт, `reports/sprint-03/verify-report.log`)

| Перевірка | Очікувано |
|---|---|
| Python | 105 тестів, OK (включно з `test_task_docs`, `test_queue`) |
| Rust | fmt + clippy `-D warnings` + 50 тестів |
| Laravel | 296 тестів / 2231 твердження, PASS на PostgreSQL |
| Vue | `vue-tsc --noEmit` 0 помилок, `npm run build` зелений |
| UI smoke | 16 сторінок, 0 проблем |
| Реєстр UI | 37 live / 0 partial / 2 mock з 39; mock — `market.tape`, `candidates.pipeline` (F-102, правило V-3) |
| Домен | `ws-check.sh memeos`: застосунок 200, `https://memeos.local` 200, `https://memeos.localhost` 200 |
| Блок 0 | R-034 `PASS 5/5` у `reports/sprint-03/R-034.log`; I-039, W-035, I-038 — логи там само |

## 4. Що перевіряти очима, а не вірити звіту

* Галерея: 16 знімків, на кожному видно бейджі `LIVE`/`MOCK`/`SYNTHETIC`; жодного екрана з битою версткою.
* Порожні стани мають бути **свідомими**: `Market pulse` за останні 6 год порожній, у панелі System у
  `bus-consumer` старий heartbeat, `Risk alerts` пише «No data yet.» — це чесно, не помилка екрана.
* Агентські тексти позначені `STUB` — провайдер `local-stub` (ADR-0021), не справжня модель.
* Реєстр оновлюється лише додаванням: нові ресурси не змінюють форму наявних (V-3).
* Прототип `design/prototype/index.html` — еталон порядку блоків; екрани мають йому відповідати.

## 5. Де лежить звіт помічника

* `reports/sprint-03/REVIEW.md` — головний звіт (гілка, теги, доказ на кожен блок, що виправлено, що відкрито).
* `reports/sprint-03/verify-report.log` — повний вивід воріт.
* `docs/tasks/HANDOFF.md`, розділ `## [ПОМІЧНИК] Sprint 03 — 2026-12-09` — рядок статусу на кожну з 21 задачі.
* `docs/tasks/DECISIONS-LOG.md` — ухвалені рішення й відхилення.
* Логи задач — `reports/sprint-03/*.log`, `*.md`, `*.json`.
* Цей промпт — `reports/sprint-03/REVIEW-PROMPT.md`.

## 6. Що свідомо не зроблено (не вважати дефектом)

* Два ресурси лишаються `mock` (див. §3) — демо-стрічка й пайплайн кандидатів до живих даних.
* `live execution` вимкнено (`config/memeos.php`), `live.approve` неможливий навіть адміністратору (ADR-0008).
* Відкриті рішення власника: OD-1 (мережа MVP), OD-2 (GMGN/RPC доступи), OD-3 (AI-провайдери й бюджет).
* D-040: `liquidity_changes` на 7-денному обсязі — 13 с; переписати запит — задача Phase 4, не Sprint 03.
* `I-033` (Sprint 02, не переносився в Sprint 03) — `partial`: `timescaledb` не запінено свідомо, пін ламає
  наявний том.

## 7. Вердикт

Напиши: (а) прийнято / прийнято із зауваженнями / не прийнято — по кожному блоку 0, V, C окремо;
(б) кожне зауваження з ID задачі, файлом і рядком; (в) чи збіглися числа §3 з тим, що ти отримав сам;
(г) список розбіжностей між звітом і фактичним станом, якщо вони є.
