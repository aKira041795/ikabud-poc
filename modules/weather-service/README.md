# Weather Service (Python)

Polyglot weather information service — proves that the Kernel OS capability bus can dispatch to
non-PHP runtimes via `ServiceProxy`. Runs as an independent Python process.

## Capabilities

| Capability | Purpose |
|-----------|---------|
| `weather.current@1` | Get current weather for a location (input: `city`) |
| `weather.forecast@1` | Get a 3-day forecast for a location (input: `city`, optional `days`) |

## Run it

```bash
python3 modules/weather-service/service.py
# [weather-service] Listening on http://127.0.0.1:9002
# [weather-service] Capabilities: ['weather.current@1', 'weather.forecast@1']

curl -s http://127.0.0.1:9002/health
# {"ok": true, "service": "weather-service", "version": "1.0.0"}
```

Then enable the module for the tenant (Admin → Modules, or `php ikabud module:enable weather-service`).

Environment: `WEATHER_SERVICE_HOST` (default `127.0.0.1`), `WEATHER_SERVICE_PORT` (default `9002`),
`WEATHER_SERVICE_TOKEN` (optional bearer token; empty = auth disabled).

## Data source

Current conditions and forecast come from **wttr.in** (free, no API key). If wttr.in is
unreachable, times out or returns an unexpected shape, the service logs to stderr and returns
**mock data** instead. Every current-conditions row carries a `source` field (`wttr.in` or `mock`),
and every forecast day row carries one too (the forecast response also keeps an envelope-level
`source`). The demo views display `source`, so you can always see which source answered.

## Entity views

`module.json` is the single source of truth for the weather **view contracts**: it declares
`entity_sources.weather` with qualifiers `current` → `weather.current@1` and `forecast` →
`weather.forecast@1` (`result_path: forecast`), plus views (`card`, `detailed`, `table`,
`card_grid`, `compact`, `list`) with `field_contracts.label` entries (e.g. `Temperature (°C)`,
`High (°C)`, `Source`), `conditional_classes` rules on `temperature_c` / `high_c` emitting
`weather-tone--cold|cool|mild|warm|hot` (thresholds 5/18/30/38°C), and a `style_model` brief.

The kernel auto-registers those views on boot. `entity.list.weather@1` / `entity.get.weather@1`
are provided in this POC by CMS's explicit capability handlers
(`modules/cms/helpers/59-weather-entity.php`), which map the entity-view payload
(`filters.city`, `id`, `limit`) onto `city` / `days` and call `weather.current@1` /
`weather.forecast@1`. Because a provider is already registered, the kernel keeps the manifest
views but skips generating a second entity handler.

The views also declare an enabled `style_model` brief (field, intent, palette, `sample_values`,
`coverage`) from which thresholds can be generated; public renders use cached model rules when
present and the deterministic `conditional_classes` fallback otherwise.

## Live demo surface

On a tenant with the CMS module and `weather-service` enabled:

- `/cms/weather?city=Manila` — themed public page: `weather.current` entity detail + forecast
  `card_grid` (`templates/modules/cms/public/weather-public.disyl`, handler
  `modules/cms/handlers/79-weather-public.php::cmsPublicWeather`; `city` defaults to `London`).

The builder page `/cms/page/weather` referenced by older notes is a full-distribution demo that
requires authored CMS content with the weather blocks; it is not seeded in this POC.

## Architecture

Demonstrates the polyglot service pattern:
1. PHP module declares capabilities + service endpoint in `module.json`
2. Kernel OS routes capability calls via `ServiceProxy`
3. Python service receives `POST /capability/call` JSON over HTTP, returns `{"ok": true, "data": …}`
4. No shared filesystem state — all data through the wire protocol

## Files

- Manifest: [`module.json`](module.json)
- Service: [`service.py`](service.py)
