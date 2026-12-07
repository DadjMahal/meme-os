# contracts/ — міжсервісні контракти (джерело істини)

Усе, що перетинає межу сервісу (Laravel ⇄ Rust ⇄ Python), описано тут. Код у `apps/` і `services/` лише **дзеркалить** ці файли.

| Шлях | Що це |
|---|---|
| `events/v1/market_event.schema.json` | Канонічна ринкова подія (ТЗ 4.2) |
| `envelope/v1/envelope.schema.json` | Обгортка команд/подій: correlation_id, idempotency_key, deadline, audit (ТЗ 3.4) |
| `commands/v1/*.schema.json` | Payload-и команд |
| `events/v1/sim_event.schema.json` | Payload подій симуляції `sim.evt.v1.<run_id>.<status>` (в Envelope) |
| `events/v1/heartbeat.schema.json` | Heartbeat `sys.health.v1.<service>.<instance>` (без Envelope) і правило unknown/down |
| `commands/v1/research_task.schema.json`, `events/v1/research_result.schema.json` | Задача й результат research worker (в Envelope) |
| `fixtures/bus_examples.json` | Приклади всіх payload-ів шини; звіряються зі схемами тестом |
| `nats/streams.json` | Топологія JetStream: streams, subjects, хто пише / хто читає |
| `fixtures/fill_model_v1_vectors.json` | Спільні тест-вектори fill-моделі (Python-еталон → Rust) |
| `fixtures/market_events_sample.jsonl` | Синтетичний датасет для replay |
| `fixtures/run_config_sample.json` | Приклад `RunConfig` |
| `fixtures/analytics_planner_vectors.json` | Спільні вектори планувальника аналітики (Python-еталон → PHP `RunPlanner`) |
| `ui/v1/resources.json` | **Реєстр UI**: розділи → віджети → ресурси, статус `mock`/`partial`/`live` (ADR-0009) |
| `ui/v1/fixtures/*.json` | Dummy-дані кожного ресурсу = приклад контракту його форми |
| `ui/v1/WIDGETS.md`, `ui/v1/response.schema.json` | Форми даних віджетів і обгортка `{data, meta}` |
| `analytics/v1/jobs.json` | **Каталог аналітики**: усі періодичні задачі й агенти, їхні тригери та бюджети (ADR-0010) |

## Правила змін (обов'язкові)
1. **Тільки адитивні зміни в межах v1** (нове необов'язкове поле з `null` за замовчуванням). Усе інше → `v2` поруч, v1 лишається.
2. Зміна контракту = один PR, у якому одночасно оновлено: схему, Rust-типи (`meme-contracts`), Python/PHP-дзеркала, фікстури й тести.
3. Суми — цілі числа в базових одиницях, на дроті — **десяткові рядки**. Час — UTC мікросекунди (`*_us`). `float` заборонений.
4. Невідоме значення — `null`, ніколи не `0` (ТЗ 14.2).
5. Вектори випущеної версії fill-моделі не редагуються; нова поведінка = нова версія моделі (ТЗ 8.4).
6. Зміни в `contracts/` рев'ює лід (CODEOWNERS).
