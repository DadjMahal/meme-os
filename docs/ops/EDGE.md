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

```
127.0.0.1 selfdev.local
127.0.0.1 muster.local
127.0.0.1 memeos.local
```

Кожен домен — **окремим статичним рядком**. Причина: на спільному рядку `IP name1 name2 name3`
Windows-резолвер віддає канонічним перше імʼя, і частина клієнтів бачить `CNAME` без адреси — саме
так `memeos.local` «не резолвився», коли всі три домени лежали в одному рядку.

`127.0.0.1` тут не випадковий: трафік іде через localhost-релей WSL, тому **зміна IP WSL після
рестарту на цей шлях не впливає** і жодних періодичних перевірок не потрібно.

| Що | Де |
|---|---|
| Ручний скрипт лікування | `scripts/win/local-hosts.ps1` |
| Запуск з UAC (двічі клікнути) | `scripts/win/fix-memeos-local.cmd` |
| Перевірка без запису | `powershell -ExecutionPolicy Bypass -File scripts/win/local-hosts.ps1 -DryRun` |
| Штатна перевірка хоста | `~/projects/_edge/edge.sh check` |

Що робить скрипт: обирає адресу (спершу localhost-релей WSL `127.0.0.1`, інакше поточний IP WSL),
переписує **тільки** записи про `memeos.local` (чужі імена в тих самих рядках зберігаються), пише через
тимчасовий файл із резервною копією `hosts.bak-<час>` (hosts не може лишитися обрізаним), скидає
DNS-кеш і друкує перевірку (`ping`, `:443`, `https://memeos.local/login`).

### Чому фонових задач немає (і як робити їх правильно)

Планова задача з `powershell.exe` показує **консольне вікно щоразу**, навіть із `-WindowStyle Hidden`
— вікно блимає перед очима власника кожні N хвилин. Для hosts це ще й зайве: адреса статична.

Порядок дій, коли домен раптом не відкривається:

```bash
~/projects/_edge/edge.sh check                 # хто відповідає: edge чи застосунок
~/projects/_edge/edge.sh windows-hosts         # оновити hosts під поточний IP WSL (один UAC)
cd ~/projects/memeos && docker compose up -d   # якщо app(:8000) не відповідає
```

Якщо колись справді знадобиться періодичність — **не** через `powershell.exe` у задачі:

- обгортка `wscript.exe` навколо `.vbs` з `WshShell.Run "<команда>", 0, False` — вікна немає
  взагалі (`0` = приховане вікно, `False` = не чекати завершення);
- або реєстрація задачі з «Run whether user is logged on or not» — тоді процес іде в session 0
  і консолі на екрані не зʼявляється;
- і спершу спитати власника хоста, чи така періодичність не заважатиме.

## Чого MEME OS не робить
