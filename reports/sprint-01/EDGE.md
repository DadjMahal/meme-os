# EDGE — домен обслуговує спільний проксі

Дата: 2026-12-07. Хост спільний (`selfdev` / `muster-web` / `memeos`), порти 80/443 належать стеку
`edge` (`~/projects/_edge`, правила — `~/projects/_edge/TEAM-RULES.md`).

## edge.sh status

```
NAME           IMAGE            COMMAND                  SERVICE   CREATED          STATUS         PORTS
edge-caddy-1   caddy:2-alpine   "caddy run --config …"   caddy     ...              Up ...         (network_mode: host)

Vhost-и (sites/):
  memeos.local.caddy           -> 127.0.0.1:8000
  muster.local.caddy           -> 127.0.0.1:3001
  selfdev.local.caddy          -> 127.0.0.1:3000
```

## edge.sh check (усі три домени)

```
  memeos.local       edge: 200  app(:8000): 200
  muster.local       edge: 307  app(:3001): 307
  selfdev.local      edge: 307  app(:3000): 307
```

## Чого в нашому стеку немає

- сервісу `caddy` у `docker-compose.yml`;
- публікації портів 80/443;
- власного CA (використовується том `mizh-svitamy_caddy-data`, уже довірений у Windows).

Наші порти (усі на 127.0.0.1): `8000` (web — наш застосунковий порт), `5432`, `6379`, `4222`,
`8222`, `8080`, `5173` — саме ті, що закріплені за MEME OS у TEAM-RULES.md.

## Логи Caddy

`docker logs edge-caddy-1 2>&1 | grep -c "unrecognized directive"` → `0`
(немає незакритих блоків у `sites/*.caddy`).

## hosts (Windows)

```
127.0.0.1 muster.local
127.0.0.1 memeos.local
127.0.0.1 selfdev.local
```

`edge.sh hosts` показує ті самі три рядки.

## Перевірка з Windows

```
https://memeos.local/        -> 200
https://memeos.local/login   -> 200
https://muster.local/        -> 307 (їхній редірект на логін, не змінено)
https://selfdev.local/       -> 307 (їхній редірект, не змінено)
```

## Як перевірити самому

```bash
cd ~/projects/_edge && ./edge.sh status && ./edge.sh check
cd ~/projects/memeos && make edge-check
curl -sk -o /dev/null -w '%{http_code}\n' https://memeos.local/login
```

## Що виправлено після появи `_edge`

До переходу на спільний стек домен висів на Caddy проєкту «Між світами» (site-блок у їхньому
`infra/local/Caddyfile` + `docker network connect` нашого `web` до мережі `mizh-svitamy_default`).
Це прибрано: того файлу більше не існує (їхній стек перебудовано на `_edge`, їхнє git-дерево чисте),
зайвий network-attach знято, у нас лишився тільки власний `sites/memeos.local.caddy`.
Деталі — `docs/ops/EDGE.md`.
