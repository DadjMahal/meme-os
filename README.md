# MEME OS

Платформа досліджень і paper-симуляції ринку мем-токенів. **Реальних угод немає й у MVP не буде** (ADR-0008).

## З чого почати
| Хто | Що відкрити |
|---|---|
| Власник | `ui-preview/index.html` у браузері — усі екрани на dummy-даних і сторінка Build progress (Docker не потрібен) |
| Помічник (AI) | `AGENTS.md` → `docs/tasks/SPRINT-01.md` → `docs/tasks/BACKLOG.md` |
| Усі | `docs/architecture/ARCHITECTURE.md`, `docs/architecture/DECISIONS.md` |

## Карта репозиторію
```
contracts/            контракти між сервісами + реєстр UI + каталог аналітики + фікстури (джерело правди)
apps/web/             Laravel Control Plane (доменний оверлей; фреймворк генерує задача W-001)
services/rust/        ingestor, sim-core, sim-runner
services/research/    Python: еталони, покриття даних, тести контрактів
scripts/              bootstrap-web.sh, build_ui_preview.py, patchkit.py
ui-preview/           статичний перегляд UI (згенерований)
docs/                 архітектура, рішення, задачі, журнал передачі
```

## Команди
```
make init            # .env + postgres, redis, nats
make check           # Python + Rust тести
make bootstrap-web   # W-001: Laravel + Vue starter kit
make app             # увесь Laravel-стек -> http://localhost:8000/os
make fixtures        # перегенерувати всі згенеровані артефакти (git diff має лишитися порожнім)
make ui-preview      # оновити ui-preview/index.html
make verify          # усі перевірки однією командою (створює задача I-002)
make return ID=S01   # архів для ліда
```

## Стан на v0.2.0 (чесно)
* Перевірено запуском: Python (47 тестів) — еталон fill-моделі, еталон планувальника аналітики, покриття даних, реєстр UI, каталог аналітики, контракти шини, patchkit, узгодженість ID задач.
* Написано, але **не запускалося** (у ліда немає відповідних середовищ): Rust, PHP/Laravel, Vue/TypeScript, docker-compose, CI. Довести це до зеленого й до справжньої шини — зміст `docs/tasks/SPRINT-01.md`.
* `ui-preview/index.html` перевірено лише структурно (коректний HTML), у браузері лід його не відкривав.
* Реєстр UI: 1 ресурс live, 36 mock. Після Sprint 01 очікується щонайменше 7 live.
