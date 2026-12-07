# MEME OS і спільний edge-проксі (`~/projects/_edge`)

Ця машина спільна: на ній одночасно живуть `selfdev` (`selfdev.local`, :3000), `muster-web`
(`muster.local`, :3001) і `memeos` (`memeos.local`, :8000). Портами **80/443** володіє окремий
стек `edge` (`~/projects/_edge`), а не жоден із застосунків.

## Що робить MEME OS

| Що | Де | Значення |
|---|---|---|
| Порт застосунку | `docker-compose.yml` → `web` | `127.0.0.1:8000` (належить MEME OS) |
| Службові порти | `postgres/redis/nats/reverb/vite` | `127.0.0.1:5432/6379/4222+8222/8080/5173`, лише loopback |
| Сервіс `caddy` у compose | **немає** | 80/443 не публікуються |
| Vhost | `~/projects/_edge/sites/memeos.local.caddy` | `reverse_proxy 127.0.0.1:8000`, `tls internal` |
| CA | том `mizh-svitamy_caddy-data` | той самий, що вже довірений у Windows; новий не створюється |

`memeos.local.caddy` — єдиний файл поза цим репозиторієм, який сесія MEME OS має право редагувати.

## Як підняти / перевірити

```bash
# застосунок
cd ~/projects/memeos
docker compose up -d                         # postgres, redis, nats
docker compose --profile app up -d           # web, horizon, bus-*, scheduler, sim-runner (+ nats-init)
docker compose run --rm nats-init            # JetStream topology (ідемпотентно)

# vhost (лише свій файл)
cd ~/projects/_edge
./edge.sh reload
./edge.sh check      # memeos.local edge: 200, app(:8000): 200
./edge.sh status
docker logs edge-caddy-1 --tail=30 | grep -c "unrecognized directive"   # має бути 0
```

`make edge-check` у репозиторії MEME OS робить те саме у read-only режимі й не чіпає чужі проєкти.

## hosts (Windows, лише адміністратор)

Для памʼяті: спільний host має свій інструмент `~/projects/selfdev-work/tools/wsl-health.ps1`
(планова задача «WSL local sites health»). **Станом на 2026-12-07 ця задача в системі не зареєстрована**,
а той скрипт пише всі три домени одним рядком і може перемикати їх на IP WSL. Для MEME OS зроблено
свій, незалежний шлях — він чіпає лише `memeos.local`:

```
127.0.0.1 selfdev.local
127.0.0.1 muster.local
127.0.0.1 memeos.local
```

Кожен домен — окремим рядком: тоді Windows-резолвер повертає чистий A-запис саме для цього імені
(на спільному рядку `IP name1 name2 name3` резолвер віддає канонічним перше імʼя, і частина клієнтів
бачить `CNAME` без адреси — саме так `memeos.local` «не резолвився»).

| Що | Де |
|---|---|
| Скрипт лікування | `scripts/win/local-hosts.ps1` |
| Запуск з UAC | `scripts/win/fix-memeos-local.cmd` (двічі клікнути) |
| Планова задача кожні 5 хв | `scripts/win/register-memeos-health.ps1` (підвищений PowerShell) |
| Перевірка без запису | `powershell -ExecutionPolicy Bypass -File scripts/win/local-hosts.ps1 -DryRun` |
| Лог задачі | `%USERPROFILE%\Desktop\FreePi\memeos-work\memeos-health.log` |

Що робить скрипт: обирає адресу (спершу localhost-релей WSL `127.0.0.1`, інакше поточний IP WSL),
переписує **тільки** записи про `memeos.local` (чужі імена в тих самих рядках зберігаються), пише через
тимчасовий файл із резервною копією `hosts.bak-<час>` (hosts не може лишитися обрізаним), скидає
DNS-кеш і друкує перевірку (`ping`, `:443`, `https://memeos.local/login`).

Перевірено 2026-12-07: задача «MEME OS local site health» зареєстрована, `LastTaskResult = 0`,
у hosts один рядок `127.0.0.1 memeos.local`, `https://memeos.local/login → 200`.

## Чого MEME OS не робить

* не додає `caddy` у `docker-compose.yml` і не публікує 80/443;
* не редагує `sites/*.caddy` інших доменів, чужі compose-файли й чужі репозиторії;
* не виконує `docker system prune`, `down -v` на чужих стеках, `docker rm -f` чужих контейнерів;
* не зупиняє `docker.service` і не «звільняє» чужі порти — порт змінюється у своєму `.env`.

Історія: під час Sprint 01 домен спершу був підключений через Caddy проєкту «Між світами»
(до появи `_edge`). Після переходу на спільний стек це прибрано: залишився лише власний
`memeos.local.caddy`, зайвий network-attach до чужої мережі знято, файли інших проєктів не змінені.
