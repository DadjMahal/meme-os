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

## Коли домен не відкривається (розбір 2026-12-07)

Симптом: усі три домени (`memeos.local`, `selfdev.local`, `muster.local`) віддають `000` з Windows,
хоча всередині WSL `curl https://memeos.local` дає `200`, а `docker ps` показує живі контейнери.

Що відбувається: після рестарту WSL вікно між Windows і WSL (localhost-релей `wslrelay.exe` +
Hyper-V firewall) піднімається не одразу або не повністю. Тоді ICMP до WSL проходить (`ping` OK),
а TCP на 443 — ні.

Порядок розбору (зверху вниз, нічого не перезапускаючи навмання):

```bash
# 1. чи живий edge і застосунки всередині WSL
~/projects/_edge/edge.sh check         # memeos 200 / selfdev 307 / app(:PORT) відповідає?

# 2. чи є релей на боці Windows (має бути wslrelay.exe на 127.0.0.1:443)
powershell -NoProfile -Command "Get-NetTCPConnection -LocalPort 443 | Select-Object LocalAddress,State,OwningProcess"

# 3. чи проходять TCP-порти з Windows у WSL (443 має бути True)
powershell -NoProfile -Command "Test-NetConnection -ComputerName <IP-WSL> -Port 443"
```

Якщо `edge.sh check` зелений, а з Windows `443` закритий — це місток, не наш код:

* оновити hosts під поточний IP WSL: `~/projects/_edge/edge.sh windows-hosts` (один UAC);
* перевірити/оновити правила Hyper-V firewall спільним інструментом
  `~/projects/selfdev-work/tools/wsl-firewall.ps1` (той, що створює правила для TCP 80/443/3000/3001/8000);
* не робити `wsl --shutdown`, не зупиняти `docker.service` і не перезапускати чужі контейнери —
  у 2026-12-07 проблема зникла сама, щойно релей піднявся.

Якщо `edge.sh check` показує `app(:PORT): 000` — винен конкретний застосунок, а не місток:
підняти свій стек (`cd ~/projects/memeos && docker compose up -d`), чужі стеки — не чіпати,
повідомити власника проєкту (у розборі 2026-12-07 `muster.local` віддавав `502`, бо їхній
`frontend:3001` саме перезапускався, і піднявся сам).

Після рестарту WSL наш стек піднімається сам завдяки `restart: unless-stopped` — перевірено:
усі 10 контейнерів `Up` без ручного `up -d`.

## Чому `*.local` іноді не відкриваються і як це лікувати остаточно

Спостереження на цьому хості (2026-12-08, WSL **3.0.5.0**, `.wslconfig` відсутній):

1. `edge-caddy` працює в `network_mode: host` і слухає **лише IPv6-wildcard** (`ss -ltn6` показує
   `*:443`, `ss -ltn4` — порожній). Усередині WSL IPv4-зʼєднання ще проходять (v4-mapped), а з
   Windows через NAT/релей — ні.
2. Локальний релей WSL (`wslrelay.exe`, тримає `127.0.0.1:443`) після рестарту WSL піднімається не
   одразу; поки його немає, `127.0.0.1:443` з Windows «refused», хоча всередині WSL усе живе.
3. Якщо в hosts записано IP WSL, він змінюється після рестарту — саме тому й зʼявилися «оновлення
   кожні 5 хвилин».

### Варіанти, від найкращого

| Варіант | Що дає | Ціна |
|---|---|---|
| **`networkingMode=mirrored`** у `%USERPROFILE%\.wslconfig` → `wsl --shutdown` | Windows і WSL ділять loopback: `127.0.0.1:443` працює напряму, IP WSL більше не має значення, hosts завжди `127.0.0.1` | один рестарт WSL; потрібен WSL ≥ 2.0 (тут 3.0.5 — підтримується) |
| `bind 0.0.0.0` у site-блоках `_edge/sites/*.caddy` (або в глобальному блоці `Caddyfile`) | явний IPv4-listener на 443/80 — тоді шлях «hosts → IP WSL» стає надійним без релею | правка спільного стеку (робить власник хоста) |
| Tailscale (`tailscale up` + MagicDNS) | стабільні імена з будь-якого пристрою (телефон, інший ПК), справжні TLS-сертифікати | зовнішня залежність, трафік через tailnet; локальну проблему loopback/NAT сама не лікує |
| планова задача «перекладати hosts на поточний IP» | нічого не лікує остаточно | дає вікна, що блимають, і жене hosts туди-сюди — **не робити** |

### Що зроблено з нашого боку

* hosts: статичний `127.0.0.1 memeos.local` (окремим рядком), планових задач немає;
* `scripts/win/local-hosts.ps1` — ручний інструмент на випадок, якщо треба переписати свій рядок;
* порядок розбору — у розділі «Коли домен не відкривається» вище.
