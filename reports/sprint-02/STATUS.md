# Sprint 02 — статус блоків

Оновлюється після кожного закритого блоку (правило Q-1). Джерела правди: логи `reports/sprint-02/*.log`,
знімки `reports/sprint-02/screens/`, `docs/tasks/HANDOFF.md`.

| Блок | Статус | live-ресурсів (з 37) | увімкнених задач каталогу (з 13) | Коментар |
|---|---|---|---|---|
| 0 · Борги й ворота | in progress | 7 | 1 | W-030 + F-030 закрито; W-031/R-031/R-030a — далі |
| S · Синтетичний ринок | not started | — | — | — |
| D · Data Platform | not started | — | — | — |
| N · Intelligence | not started | — | — | — |
| M · Simulation | not started | — | — | — |
| L · Budget & Strategy Lab | not started | — | — | — |
| A · AI Control Center | not started | — | — | — |
| P · Project Studio | not started | — | — | — |
| U · Інтерфейс | not started | — | — | — |
| O · Безперервна робота | not started | — | — | — |

## Що закрито в блоці 0

| Задача | Статус | Доказ |
|---|---|---|
| W-030 рендер за HTTPS-проксі | **done** | `W-030-before.log` (3 × mixed-content) → `W-030-after.log` (RESULT: OK для домену й для `127.0.0.1:8000`); `HttpsProxyUrlsTest` 3 тести |
| F-030 `make ui-smoke` | **done** | `screens/internal/ui-smoke.json`, `screens/edge/ui-smoke.json` — 13 сторінок, 0 проблем; негативний прогін `F-030-negative.log` (сторінка порожня, прогін падає) |

Причина порожньої сторінки (Z-1) підтверджена виміром, а не припущенням: HTML з `https://memeos.local`
посилався на `http://memeos.local/build/assets/*.js` — браузер блокує це як mixed content.
