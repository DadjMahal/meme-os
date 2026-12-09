# Sprint 03, частина 2 — інтеграція екранів ліда

Задачі ті самі, що в `SPRINT-03.md` (ID і зміст без змін). Змінюється спосіб: для F-103…F-114 код уже написано
(патч 005), твоя робота — зібрати, підключити, перевірити. Порядок — `docs/tasks/QUEUE-S03.txt`,
правила — `docs/process/LOOP.md`.

## Підготовка (один коміт `integration: lead screens build`)
1. **Слот клітинки в `kit/DataTable.vue` (Z-21).** У `<td>` заміни `{{ row[c.key] }}` на
   `<slot :name="`cell-${c.key}`" :row="row" :value="row[c.key]">{{ row[c.key] }}</slot>`.
2. **`kit/Panel.vue` (Z-19, Z-20).** На корінь додай `:data-source="props.meta?.source ?? 'none'"`. Проліт лише
   від `xl`: `:style="{ '--span': String(props.span) }"` і клас `xl:[grid-column:span_var(--span)]` замість
   `gridColumn` у стилі.
3. **`kit/index.ts`.** Додай експорт `StatusChip`, `LineChart`, `VBars`, `Feed`, `KeyValue`, `Steps`, `Meter`;
   покажи їх на `/os/kit`.
4. **`layouts/OsShell.vue` (Z-16).** Ключі меню — ключі реєстру: `market-radar`, `project-studio`; пункт
   `Scope & Progress` веде на `/os/progress` і не залежить від реєстру. Значення `active` на сторінках ліда вже такі.
5. **`data/actions.ts`.** Дві функції мають надсилати рівно те, що надсилають наявні кнопки запуску симуляції й
   вимикача AI; мережевий виклик — через `data/api.ts`. Сигнатури не змінюй.
6. **Маршрути.** Сторінка отримує лише названий проп.

| Маршрут | Сторінка | Проп | Задача |
|---|---|---|---|
| `/os/market-radar` | `os/MarketRadar` | — | F-103 |
| `/os/tokens`, `/os/tokens/{mint}` | `os/TokenDossier` | `mint` | F-104 |
| `/os/wallets`, `/os/wallets/{address}` | `os/Wallets` | `address` | F-105 |
| `/os/fraud` | `os/Fraud` | — | F-106 |
| `/os/simulation-lab` | `os/SimulationLab` | — | F-107 |
| `/os/budget-lab` | `os/BudgetLab` | — | F-108 |
| `/os/strategy-lab` | `os/StrategyLab` | — | F-109 |
| `/os/analytics` | `os/Analytics` | — | F-110 |
| `/os/ai-control` | `os/AiControl` | — | F-111 |
| `/os/project-studio` | `os/ProjectStudio` | — | F-112 |
| `/os/operations` | `os/Operations` | — | F-113 |
| `/os/progress` | `os/Scope` | — | F-114 |

7. `npx vue-tsc --noEmit`, `npm run build`, форматер і лінтер проєкту — до нуля помилок (L-7).

## Приймання екрана (F-103…F-114), однакове для всіх
* маршрут відкривається під `analyst@memeos.local`, консоль і мережа без помилок (`make ui-smoke`, внутрішня адреса);
* кількість панелей з `data-source` дорівнює кількості віджетів секції в реєстрі, а поділ `live`/`mock` збігається
  з реєстром (для F-114 — панелей з `data-source` немає, числа плиток дорівнюють `totals` реєстру);
* знімок 1440×900 у `reports/sprint-03/screens/<маршрут>.png`;
* `python3 scripts/queue.py set <ID> done "reports/sprint-03/screens/<маршрут>.png"`.

Додатково: F-103 — клік по рядку токена відкриває `/os/tokens/<token_id>`; F-105 — клік по гаманцю змінює три
блоки праворуч; F-107 — «New paper run» створює запуск, і він з'являється в таблиці без перезавантаження сторінки;
F-113 — кнопка вимикача змінює чип AI у шапці після оновлення стану з сервера.

## Після екранів
* **F-116:** `os-shots.mjs` знімає всі 15 маршрутів, рахує бейджі за `data-source`; `make ui-smoke` пише в
  `reports/sprint-03/`. Галерея — `reports/sprint-03/gallery.html`. Після цього — повідомлення власнику (L-6а).
* **Домен (Z-17), лише читання:** вивід `~/projects/_workspace/scripts/ws-check.sh memeos` і
  `~/projects/_edge/edge.sh why` збережи в `reports/sprint-03/edge-502.log`; одним рядком запиши, на який порт
  веде vhost `memeos.local`. Нічого в чужому шарі не змінюй. Доки домен віддає 502, доказом екрана є внутрішня
  адреса; прохід через домен повторюється один раз, коли власник полагодить проксі.
* **F-115**, далі блок 0 (I-039 → W-035 → R-034 → I-038), далі перенесені блоки — усе за чергою.
