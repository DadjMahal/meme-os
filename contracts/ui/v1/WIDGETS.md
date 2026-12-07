# Widget data contracts (ui/v1)

Кожен UI-ресурс повертає `{ "data": <shape>, "meta": {...} }` (`response.schema.json`). Форма `data` залежить від `meta.widget`:

| widget | data |
|---|---|
| `stat_tiles` | `{"tiles":[{"label":str,"value":str\|null,"unit":str\|null,"state":"ok"\|"warn"\|"bad"\|"unknown","hint":str\|null}]}` |
| `table` | `{"columns":[{"key":str,"label":str,"align":"left"\|"right"}],"rows":[{<key>: str\|null}]}` |
| `line` | `{"x_label":str,"y_label":str,"series":[{"name":str,"points":[[x:number,y:number]]}]}` |
| `bars` | `{"x_label":str,"y_label":str,"bars":[{"label":str,"value":number\|null,"note":str\|null}]}` |
| `list` | `{"items":[{"title":str,"body":str\|null,"tag":str\|null,"severity":"info"\|"warn"\|"bad","at":str\|null}]}` |
| `kv` | `{"pairs":[{"k":str,"v":str\|null}]}` |

Правила:
1. **Невідоме = `null`**, UI показує `unknown`; ніколи не `0` і не порожній рядок (ТЗ 14.2).
2. Суми й відсотки в `table`/`stat_tiles`/`kv` — **десяткові рядки** з одиницею в `label`/`unit`. Числа (`number`) дозволені лише як координати графіків (`line`, `bars`) — це відображення, з них нічого не рахують.
3. Фікстура ресурсу (`fixtures/<key>.json`) — це приклад контракту. Live-ендпоінт зобов'язаний повертати ту саму структуру ключів (shape-parity тест, задача F-006).
4. Спеціалізований компонент замість generic-віджета = зміна `widget` у реєстрі + новий рядок у цій таблиці + оновлена фікстура, одним PR.
