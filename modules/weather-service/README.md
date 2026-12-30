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
**mock data** instead. Every result carries a `source` field (`wttr.in` or `mock`), and the demo
views display it, so you can always see which source answered.

## Entity views

`module.json` declares `entity_sources.weather` with qualifiers `current` → `weather.current@1`
and `forecast` → `weather.forecast@1` (`result_path: forecast`), plus view contracts (`card`,
`detailed`, `table`, `card_grid`, `compact`, `list`) with `field_contracts.label` entries
(e.g. `Temperature (°C)`, `High (°C)`) and `conditional_classes` rules on `temperature_c` /
`high_c` emitting `weather-tone--cold|cool|mild|warm|hot` (thresholds 5/18/30/38°C).

In this POC the CMS bridge `modules/cms/helpers/59-weather-entity.php` registers the
`weather.current` and `weather` view contracts and provides the `entity.list.weather@1` /
`entity.get.weather@1` capability handlers (which call `weather.current@1` and
`weather.forecast@1`). The kernel auto-registration for `entity_sources` still registers the
manifest's views, but it only generates generic list/get handlers when the entity capability is
not already registered — so here the CMS bridge handlers are the ones in effect.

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
