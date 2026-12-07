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

## Чого MEME OS не робить

* не додає `caddy` у `docker-compose.yml` і не публікує 80/443;
* не редагує `sites/*.caddy` інших доменів, чужі compose-файли й чужі репозиторії;
* не виконує `docker system prune`, `down -v` на чужих стеках, `docker rm -f` чужих контейнерів;
* не зупиняє `docker.service` і не «звільняє» чужі порти — порт змінюється у своєму `.env`.

Історія: під час Sprint 01 домен спершу був підключений через Caddy проєкту «Між світами»
(до появи `_edge`). Після переходу на спільний стек це прибрано: залишився лише власний
`memeos.local.caddy`, зайвий network-attach до чужої мережі знято, файли інших проєктів не змінені.
