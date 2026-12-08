# MEME OS на спільній машині

Порти, домен, проксі, `hosts`, WSL і Docker-демон на цій машині належать власнику. Повні правила —
**`~/projects/_workspace/WORKSPACE-RULES.md`** (читати повністю; вони заміняють усе, що раніше писалось
про порти, домени, Caddy, hosts і WSL, зокрема `~/projects/_edge/TEAM-RULES.md`).
Джерело правди про теки, порти й домени — **`~/projects/_workspace/registry.txt`**.

## Наш рядок у реєстрі

```
memeos   ~/projects/memeos   compose:memeos   1003   —   8010-8099   memeos.local,memeos.localhost
```

| Що | Значення |
|---|---|
| Тека | `~/projects/memeos` |
| Compose-проєкт | `memeos` (`name:` у `docker-compose.yml`) |
| Головний порт | **1003** (`WEB_PORT` у `.env`), застосунок усередині контейнера — 8000 |
| Службові порти (лише `127.0.0.1`) | 5432 postgres, 6379 redis, 4222/8222 nats, 8080 reverb, 5173 vite |
| Домен | https://memeos.local (аліас https://memeos.localhost) |
| Новий порт, якщо знадобиться | 8010–8099 — спершу дописати у свій рядок реєстру |

80/443/2019 належать стеку `edge`. Власного Caddy/nginx/traefik у нас немає і бути не може.

## Що робити, коли сайт не відкривається

```bash
~/projects/_workspace/scripts/ws-check.sh memeos     # нічого не змінює, каже шар збою
~/projects/_edge/edge.sh why                          # діагностика одним екраном (тільки читати)
```

* збій у **шарі проєкту** — лагодь за драбинкою з правил (ps -a і logs → `up -d <сервіс>` →
  `restart <сервіс>` → `down` і `up -d`, без `-v`);
* збій в **іншому шарі** — не лагодь, передай вивід власнику;
* `memeos-web` живий, а сайт віддає 502 — перевір, що в `.env` `WEB_PORT=1003`, і зроби
  `docker compose up -d web`.

`make edge-check` лише читає: наш застосунок на `127.0.0.1:1003`, домен через спільний проксі й
браузерний прохід `ui-smoke-edge`. Він нічого не запускає в чужому шарі.

## Чого проєкт не робить (W-3, W-5, W-6, W-9, W-10)

* не запускає, не зупиняє й не перезавантажує спільний проксі та не редагує `~/projects/_edge`;
* не редагує `hosts`, `.wslconfig`, `/etc/wsl.conf`, сертифікати, заплановані завдання Windows;
* не виконує `wsl --shutdown`, `systemctl restart docker`, `docker … prune`,
  `docker compose down -v` (для свого проєкту — лише коли дані одноразові, з описом у звіті),
  `docker stop/kill/rm` для чужих контейнерів, `pkill`/`killall`;
* не тримає `network_mode: host`, `container_name` без префікса `memeos-`, зовнішніх мереж і томів;
* не створює служб, cron і скриптів «самолікування».

Порушення цих правил попередніми сесіями й те, що з ними зроблено, описано в `docs/tasks/HANDOFF.md`
(розділ «Зміни поза репозиторієм»).
