# UI Blueprint v1 — як має виглядати й поводитись MEME OS

Еталон: `design/prototype/index.html` (ADR-0025). Цей документ називає частини прототипу й каже, як їх
перенести у Vue. Де документ мовчить — вирішує прототип; де мовчить прототип — найближчий схожий екран.

## 1. Принципи
1. **Екран відповідає на питання.** Кожен екран має підзаголовок-питання (у прототипі під `h1`). Блок, який
   не допомагає на нього відповісти, на екран не потрапляє.
2. **Походження видно завжди.** У шапці кожної панелі: тип даних (`FACT`, `ESTIMATE`, `METRIC`, `AI`, `PAPER`,
   `SYSTEM`) і стан (`MOCK`, `LIVE`, `LIVE · SYNTH`). Бейджі рахуються з реєстру й `meta` відповіді, не з коду екрана.
3. **Глобальний стан у шапці, не в налаштуваннях:** `DATA · SYNTHETIC`, `PAPER`, `LIVE EXECUTION · OFF · LOCKED`,
   `AI · ON/PAUSED`, годинник. Елемента, що вмикає live execution, не існує (ADR-0008).
4. **Від списку до причини за один клік:** рядок токена → досьє; рядок гаманця → профіль; запуск → деталі;
   блок карти системи → екран.
5. **Числа моноширинним шрифтом, вирівняні праворуч.** Зелений/червоний — лише знак зміни чи статус.
6. **Жодної порожнечі:** кожен блок має стани loading (скелет), empty (що зробити, щоб з'явились дані),
   error (що зламалось), forbidden.

## 2. Токени (перенести в Tailwind theme, імена зберегти)
| Токен | Значення | Вживання |
|---|---|---|
| `bg` / `bg2` / `panel` | `#0a0d13` / `#0e121b` / `#121824` | тло / бокова панель і вкладені блоки / панелі |
| `line` / `line2` | `#202a3c` / `#2b3752` | межі / межі інтерактивних елементів |
| `tx` / `mut` / `dim` | `#dbe2ee` / `#8591a6` / `#5b667a` | текст / другорядний / підписи колонок |
| `acc` / `cy` | `#8b6cff` / `#37c6ff` | акцент і дії / другий ряд даних |
| `up` / `dn` / `warn` | `#2fd08c` / `#ff5d7c` / `#ffb547` | добре / погано / увага |
| радіус | 10 px панелі, 8 px елементи, 999 px чипи | |
| шрифт | Inter або системний 13 px; числа — `ui-monospace` | |
| сітка | 12 колонок, проміжок 12 px; до 1180 px панелі на всю ширину | |
Оцінки 0–100: `≥70` — `up`, `45–69` — `warn`, `<45` — `dn` (одна функція на весь застосунок).

## 3. Оболонка
* **Бокова панель** 228 px, п'ять груп: Overview (Command Center, Scope & Progress) · Intelligence (Market Radar,
  Token Research, Wallet Intelligence, Fraud Explorer) · Labs · paper only (Simulation, Budget, Strategy) ·
  Automation (Analytics & Agents, AI Control Center) · Build & Ops (Project Studio, Operations & Security).
  Праворуч у рядку — `live/усього` віджетів розділу з реєстру.
* **Шапка** липка: пошук (`Ctrl K`), чипи глобального стану, годинник.
* **Заголовок екрана:** назва, підзаголовок-питання, дії праворуч (головна дія — одна, кольору `acc`).
* **Палітра команд** (`Ctrl K`): екрани, токени, гаманці; Enter відкриває перший збіг, Esc закриває.

## 4. Набір компонентів (`resources/js/memeos/kit/`)
| Прототип (функція) | Vue-компонент | Примітка |
|---|---|---|
| `panel` + `prov` | `Panel`, `ProvenanceBadges` | шапка, підпис, дії, бейджі; тіло — слот; обгортає `useResource` і стани |
| `tile` | `StatTile` | підпис, значення, дельта з кольором |
| `table` | `DataTable` | сортування за колонкою, рядок-посилання, липка шапка, числа праворуч |
| `spark` | `Sparkline` | SVG, без осей |
| `area`, `vbars` | `AreaChart`, `BarChart` | обгортки ECharts (ADR-0017); маркери подій на `AreaChart` |
| `hbar`, `pill`, `stp` | `ScoreBar`, `ScorePill`, `StatusPill` | колір з однієї функції оцінки / статусу |
| `.tag`, `.flag` | `Tag`, `Flag` | |
| `kv` | `KeyValue` | |
| `stepper`, `.prog` | `Stepper`, `ProgressBar` | стани кроку: done / now / fail / pending |
| `.kan` + `.card` | `Pipeline` | колонки зі списками карток |
| `lane` | `LaneTrack` | доріжка розкладу: риски, суцільна смуга, точки |
| граф у `vFraud` | `GraphView` | ECharts `graph`, кластери кольором |
| `ainote` | `AiNote` | текст + перелік фактів + впевненість + бейдж моделі |
| `.flow` | `SystemMap` | блоки зі статусом і стрілками, клік веде на екран |
| модальне вікно, toast | `Modal`, `Toast` | Radix Vue, що вже є в залежностях |
| — | `Skeleton`, `EmptyState`, `ErrorState`, `Forbidden` | стани з принципу 6 |
Сторінка `/os/kit` показує кожен компонент у всіх станах (це і документація, і ціль для знімка).

## 5. Екрани
Маршрут прототипу → маршрут застосунку. «Дані» — ресурси реєстру; **нове** = ресурс, якого ще немає:
додай його як `mock` з фікстурою (правило V-3 у `SPRINT-03.md`).

| Екран | Прототип → застосунок | Склад (згори донизу) | Дані |
|---|---|---|---|
| Command Center | `#/dash` → `/os` | 6 плиток · пульс ринку (8) + стрічка подій (4) · конвеєр кандидатів (12) · алерти, активність агентів, сервіси (4+4+4) | `system.pulse`, `performance.summary`, `market.pulse`, `candidates.new`, `risk.alerts`, `analytics.insights`, `system.services`; нове: `market.tape`, `candidates.pipeline` |
| Market Radar | `#/radar` → `/os/market-radar` | фільтри-чипи (у query string) · таблиця токенів · нові пули + зміни ліквідності | `market.tokens`, `market.new_pools`, `market.liquidity_changes` |
| Token Research | `#/token/<i>` → `/os/tokens` (список = Radar) і `/os/tokens/{mint}` | заголовок з оцінкою й діями · 6 плиток · ціна з маркерами подій (8) + підоцінки (4) · хронологія (5) + нотатка аналітика (7) · гаманці в токені | `tokens.dossier`, `tokens.subscores`, `tokens.timeline`; нове: `tokens.price_series`, `tokens.wallets` |
| Wallet Intelligence | `#/wallets`, `#/wallet/<i>` → `/os/wallets`, `/os/wallets/{address}` | рейтинг (7) + профіль (5) · крива капіталу (7) + розподіл часу утримання (5) | `wallets.*` |
| Fraud Explorer | `#/fraud` → `/os/fraud` | граф (8) + справи (4) · нотатка аналітика з альтернативними гіпотезами | `fraud.clusters`, `fraud.cases` |
| Simulation Lab | `#/sim/<i>` → `/os/simulation-lab`, `/os/simulation-lab/runs/{id}` | запуски (7) + деталі запуску зі степером (5) · PnL проти затримки (6) + порівняння fill-моделей (6) · модальне «New paper run» | `simulations.*` (runs уже live) |
| Budget Lab | `#/budget` → `/os/budget-lab` | драбина з 5 сходинок · дохідність за бюджетом + куди йдуть гроші | `budget.*` |
| Strategy Lab | `#/strategy` → `/os/strategy-lab` | стратегії (6) + diff параметрів (6) · експерименти | `strategies.*`; нове: `strategies.diff` |
| Analytics & Agents | `#/analytics` → `/os/analytics` | 6 плиток · розклад на 24 год доріжками · журнал запусків (7) + інсайти (5) · картки агентів · «Pause all AI» | `analytics.*` (jobs, runs уже live) |
| AI Control Center | `#/ai` → `/os/ai-control` | моделі (7) + запобіжники (5) · маршрути задач (7) + виклики за день (5) | `ai.*`, `ops.kill_switch` |
| Project Studio | `#/projects` → `/os/project-studio` | проєкти (6) + чекліст запуску (6) | `projects.*` |
| Operations & Security | `#/ops` → `/os/operations` | вимикач AI (6) + execution gate без елемента керування (6) · сервіси (4) + шина (8) · журнал аудиту | `ops.*`, `system.services`; нове: `system.bus` |
| Scope & Progress | `#/scope` → `/os/progress` | карта системи · дві шкали + «що побачите далі» · фази · 12 карток розділів з віджетами й задачами | реєстр; нове: `contracts/ui/v1/system_map.json` |

## 6. Поведінка, яку прототип показує і яку треба зберегти
* **Запуск симуляції:** кнопка → модальне вікно → рядок з'являється одразу як `queued` → степер рухається
  `queued → accepted → running → completed` без перезавантаження → `result_hash` і PnL. У застосунку статуси
  справжні (опитування `simulations.runs` кожні 2 с, поки запуск не термінальний); `failed` показує причину.
* **Пауза AI:** одна дія змінює чип у шапці, картки агентів, доріжки розкладу й плитку на Command Center.
* **Жива стрічка й плитки** оновлюються самі; решта екрана не перемальовується й не втрачає прокрутку.
* **Фільтри Radar** живуть в адресі сторінки: посилання відтворює той самий вигляд.

## 7. Чого не робити
Світлої теми, анімацій понад переходи стану, власних іконок, drag-and-drop, налаштування макета користувачем,
нових бібліотек поза дозволеними в `docs/process/AUTONOMY.md`, компонентів поза `kit/` для одного екрана.
