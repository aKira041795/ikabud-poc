# 08 — Weather tutorial: the whole stack in one page

This is the shortest path from "clone" to "I understand every layer". The weather demo touches
**all six** parts of the kernel: manifest → capability → capability bus → ServiceProxy → Python →
DiSyL template → entity view → ARK layout.

## What you will end up with

`GET /cms/weather?city=Manila` on a tenant with the CMS module enabled renders:

- a **current-conditions detail card** (`weather.current` entity detail view `detailed`), and
- a **forecast card grid** (`weather.forecast` entity list view `card_grid`, limit 5),

both fed by a Python process called through the kernel capability bus.

```
Browser → /cms/weather?city=Manila
        → public/index.php → CMS route → cms:cmsPublicWeather
        → templates/modules/cms/public/weather-public.disyl
        → {ikb_entity_detail source="weather.current" …}
            → EntityViewResolver → CapabilityBus → ServiceProxy (HTTP POST 127.0.0.1:9002)
            → service.py → wttr.in (or mock) → JSON → DefaultEntityRenderer → HTML
```

## Step 1 — Start the Python service

```bash
python3 modules/weather-service/service.py
# [weather-service] Listening on http://127.0.0.1:9002
# [weather-service] Capabilities: ['weather.current@1', 'weather.forecast@1']
```

- Port `9002` (override `WEATHER_SERVICE_PORT`), host `127.0.0.1` (`WEATHER_SERVICE_HOST`).
- Optional bearer token: set `WEATHER_SERVICE_TOKEN` and configure the module's `service.auth` —
  empty means auth disabled (local dev default).
- Verify it is up:

  ```bash
  curl -s http://127.0.0.1:9002/health
  # {"ok": true, "service": "weather-service", "version": "1.0.0"}
  ```

It speaks the capability wire protocol: `POST /capability/call` with
`{"capability_id": "...", "payload": {...}, "caller": {...}}` and returns
`{"ok": true, "data": {...}}`. See [04-capabilities.md](04-capabilities.md) for the protocol.

Data source is **wttr.in** (free, no API key). If wttr.in is unreachable, timed out or returns an
unexpected shape, `service.py` logs to stderr and returns **mock data** — every row carries a
`source` field (`wttr.in` or `mock`), and the page renders that field so you can see which one you
got.

## Step 2 — Enable the module

The weather module ships disabled. Enable it for your tenant in **Admin → Modules** (the Modules
view runs install/enable checks) or via CLI against the installed environment:

```bash
php ikabud module:list | grep weather
php ikabud module:enable weather-service
```

What enabling does:

- the manifest's `service` block (runtime `python`, endpoint `http://127.0.0.1:9002`, health
  `GET /health`, timeout 10 s, 2 retries with backoff, circuit breaker 3 failures / 30 s cooldown)
  is registered as a ServiceProxy provider;
- `capabilities.exposes` registers `weather.current@1` and `weather.forecast@1` on the bus;
- `entity_sources.weather` registers the weather view contracts and — only if not already provided —
  the generic `entity.list.weather@1` / `entity.get.weather@1` handlers. In this POC the CMS bridge
  `modules/cms/helpers/59-weather-entity.php` already provides those handlers (and richer view
  contracts), so its versions are the ones in effect.

You do **not** need to start the Python process for the PHP side to load — the circuit breaker
means a dead service degrades to the contract's error state, not a white page.

## Step 3 — Inspect the capability from the CLI

```bash
php ikabud capability:describe weather.current@1 --with-modules
php ikabud capability:call weather.current@1 '{"city":"Manila"}' --with-modules
php ikabud capability:validate
```

`capability:describe` shows the provider module, endpoint, auth env status, consumers and the
input/output schema from `module.json`. `capability:call` goes through the **real** bus and
ServiceProxy, so it proves the Python service and the wire protocol at once.

If `capability:call` fails:

| Symptom | Cause | Check |
|---|---|---|
| `CapabilityNotFoundException` | module not enabled / tenant DB not bound | `php ikabud module:list`, admin Modules |
| connection refused | Python service not running / wrong port | `curl http://127.0.0.1:9002/health` |
| timeout / circuit open | service hung or wttr.in slow | stderr of `service.py`, `storage/logs/app.log` |
| `caller_policy_denied` | caller policy forbids the caller | `capability:describe` output, manifest `allow_callers` |
| HTTP 200 with `source: "mock"` | wttr.in unavailable, mock fallback | `service.py` stderr |

## Step 4 — Open the page

On a tenant with CMS enabled:

1. `http://<your-host>/cms/weather?city=Manila`
2. If you land on a login page, log in first (the public route is public, but your host may
   redirect to the tenant entry).
3. You should see the city name, the current-conditions card (temperature, condition, humidity,
   wind, feels like, source) and the forecast cards below.

The template is only two entity components:

```disyl
{ikb_entity_detail source="weather.current" id="{city}" view="detailed" class="ikb-weather-detail" /}
{ikb_entity_list source="weather.forecast" view="card_grid" limit="5" class="ikb-weather-forecast" /}
```

inside `templates/modules/cms/public/weather-public.disyl`, which extends the active theme layout:

```disyl
{extends "_cms_active_theme/layouts/public.disyl"}
```

## Step 5 — Change something and see it

### A. Add or reorder a field in a view

The view contract lives in TWO places for weather (intentionally, to demonstrate both):

- declaratively in `modules/weather-service/module.json` under `entity_sources.weather.views`,
- and in PHP in `modules/cms/helpers/59-weather-entity.php` (`$views->registerView('weather.current', 'detailed', […])`).

Add e.g. `"feels_like_c"` to the current detail fields (already present), or add `"wind_kph"` to
the forecast view's `fields` list in both places, restart, reload the page. A label comes from
`field_contracts.<field>.label`; `conditional_classes` on `temperature_c` / `high_c` apply the
`weather-tone--cold|cool|mild|warm|hot` classes.

### B. Change the template

Edit `templates/modules/cms/public/weather-public.disyl` (background colour, heading, a third
`{ikb_entity_list}` with `view="table"` or `view="compact"`).

If changes do not appear and `DISYL_COMPILED_MODE=true`, clear the DiSyL cache:

```bash
php ikabud disyl:cache:clear --disyl-only
```

…or add `?disyl_nocache=1` to the URL. See [05-disyl.md](05-disyl.md).

### C. Change the city default

`modules/cms/handlers/79-weather-public.php::cmsPublicWeather()` reads `$_GET['city']` and falls
back to `London`:

```php
$city = trim((string)($_GET['city'] ?? 'London'));
```

Change the fallback, or pass the city on the URL: `/cms/weather?city=Tokyo`.

### D. Call the service directly (no PHP)

```bash
curl -s -X POST http://127.0.0.1:9002/capability/call \
  -H 'Content-Type: application/json' \
  -d '{"capability_id":"weather.forecast@1","payload":{"city":"Manila","days":3},"caller":{"module":"curl"}}'
```

The response is the exact envelope the ServiceProxy consumes.

## Step 6 — Watch it fail honestly

1. **Stop Python** (`Ctrl+C` on `service.py`), then reload `/cms/weather?city=Manila`.
   - The first request fails through the retry policy (2 attempts, ~0.5 s backoff), then the
     circuit breaker opens after 3 failures for 30 s.
   - The entity contract's `error_state` is rendered: *"Weather service is temporarily
     unavailable."* — a page, not a 500.
2. **Start it again**, wait for the cooldown, reload → live data returns.
3. **Make `service.py` unreachable to wttr.in** (offline) → rows return with `source: "mock"`.
4. Read both logs for the call trace:

   ```bash
   tail -n 50 storage/logs/app.log
   tail -n 50 storage/logs/error.log
   ```

This is the honest-degradation pattern every provider should follow: contract-declared
`error_state`, circuit breaker in the manifest, fallback data with a visible `source` field, and
errors in the logs.

## Step 7 — Apply the pattern to a new module

1. `php ikabud make:module notes` — scaffolds `module.json`, routes, handlers, migration, test.
   See [03-modules.md](03-modules.md).
2. Export capabilities in `module.json` (schema included) and implement handlers in PHP
   (`*_capability_handlers()`), or add a `service` block + a process as weather-service does.
3. Declare an `entity_source` (or register view contracts) so templates can use
   `{ikb_entity_list}` / `{ikb_entity_detail}` — [06-entity-views.md](06-entity-views.md).
4. Add a tenant route + handler + DiSyL template.
5. Validate: `php ikabud module:validate notes`, `php ikabud capability:validate`,
   `php ikabud disyl:lint <template>`, then open the page and read both logs.

## Reference — files this tutorial touched

| Layer | File |
|---|---|
| Route | `modules/cms/routes.php` (`/cms/weather` → `cms:cmsPublicWeather`) |
| Handler | `modules/cms/handlers/79-weather-public.php` |
| Template | `templates/modules/cms/public/weather-public.disyl` |
| Entity bridge | `modules/cms/helpers/59-weather-entity.php` |
| Capabilities + entity source | `modules/weather-service/module.json` |
| Python provider | `modules/weather-service/service.py` |
| Service proxy (kernel) | `kernel/Capabilities/ServiceProxy.php` |
| Entity resolution (kernel) | `kernel/EntityContext/EntityViewResolver.php`, `DefaultEntityRenderer.php` |

## Next

- [01-request-walkthrough.md](01-request-walkthrough.md) — the same request traced step by step
  with every file anchor.
- [02-kernel.md](02-kernel.md) · [03-modules.md](03-modules.md) ·
  [04-capabilities.md](04-capabilities.md) · [05-disyl.md](05-disyl.md) ·
  [06-entity-views.md](06-entity-views.md) · [07-ark-themes.md](07-ark-themes.md)
