# apps/web — Laravel Web Control Plane (оверлей)

Тут лежить **лише доменний код MEME OS**, написаний лідом. Файлів самого фреймворку (artisan, composer.json, bootstrap/, public/ …) ще немає — їх генерує задача **W-001** (`scripts/bootstrap-web.sh`, офіційний Laravel Vue starter kit), не перезаписуючи цей оверлей.

> Стан: PHP/Vue-код **не запускався** (у середовищі ліда немає PHP і Node). Логіка планувальника аналітики перевірена на Python-еталоні; PHP-порт має пройти ті самі вектори.

## Що вже є
| Шлях | Призначення |
|---|---|
| `database/migrations/2026_12_07_*` | Сутності ТЗ §17.1, outbox/inbox, append-only audit, **аналітика: runs / job states / insights / system_flags** |
| `app/Domain/Shared/Bus` | Envelope, Outbox, BusTransport — єдиний шлях Laravel → NATS |
| `app/Domain/Audit` | AuditLogger (append-only, з маскуванням секретів) |
| `app/Domain/Risk` | ExecutionGate — детермінований fail-closed gate (ТЗ §15.2) |
| `app/Domain/AI` | TaskRouter, контракти адаптерів, OpenAI-compatible адаптер |
| `app/Domain/Simulations` | Еталонний вертикальний зріз: StartSimulation |
| `app/Domain/Ui` | `ResourceRegistry` — реєстр UI-ресурсів mock → live (ADR-0009) |
| `app/Domain/Analytics` | `RunPlanner` (чисте рішення), `RunLedger`, `AnalyticsTick`, `RunAnalysisJob`, агенти: `AgentRunner`, `NumericGrounding` (ADR-0010/0011) |
| `app/Http/Controllers/Api/V1` | simulations, system/health, **ui/registry, mock-ресурси, analytics/jobs** |
| `app/Console/Commands` | `bus:relay`, **`analytics:tick`** |
| `resources/js/memeos`, `resources/js/pages/memeos` | Vue-оболонка: shell, 6 generic-віджетів, сторінки Section і Build progress |
| `tests/Unit` | gate, роутер, **вектори планувальника, numeric grounding** (чистий PHPUnit, без БД) |

## Структура доменів
`app/Domain/{Identity,Market,Wallets,Tokens,Strategies,Simulations,AI,Analytics,Ui,Projects,Risk,Audit,Shared}`

Правила залежностей між модулями — у `docs/architecture/ARCHITECTURE.md` §4.
