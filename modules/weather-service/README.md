# Weather Service (Python)

Polyglot weather information service — proves that Kernel OS capability bus can dispatch to non-PHP runtimes via `ServiceProxy`. Runs as an independent Python process.

## Capabilities

| Capability | Purpose |
|-----------|---------|
| `weather.current@1` | Get current weather for a location |
| `weather.forecast@1` | Get a 3-day forecast for a location |

## Entity views

`module.json` declares `entity_sources.weather` (qualifiers `current` and `forecast`) so the
kernel auto-registers the `weather` views (`card`, `detailed`, `table`, `card_grid`, `compact`,
`list`) and the `entity.list.weather@1` / `entity.get.weather@1` handlers. Views carry
`field_contracts.label` entries so table headers, detail fields and forecast cards display
human labels such as `Temperature (°C)` and `High (°C)`. Each current-conditions view declares
`conditional_classes` rules on `temperature_c` and each forecast view on `high_c`, emitting
`weather-tone--cold|cool|mild|warm|hot` (fallback thresholds 5/18/30/38°C); `public/assets/cms/cms-public.css`
maps those tone classes to the card/table/hero palette on both demo pages. The same views declare an
enabled `style_model` brief so `EntityStyleModeler` can generate the tone thresholds dynamically from
the palette intent; warm the cache with `php tools/entity-style-model.php --entity=weather --all-views`.
Public renders use the cached model rules when present and the deterministic fallback otherwise.

Live demo surfaces on a tenant with the module enabled:

- `/cms/weather` — themed public page: `weather.current` entity detail + forecast `card_grid`
- `/cms/page/weather` — builder page with the governed `weather.current` table and `weather.forecast` card grid

## Architecture

Demonstrates the polyglot service pattern:
1. PHP module declares capability in `module.json`
2. Kernel OS routes capability calls via `ServiceProxy`
3. Python service receives JSON over HTTP, returns structured response
4. No shared filesystem state — all data through wire protocol

## Files

- Manifest: [`module.json`](module.json)
- Service: [`service.py`](service.py)
