# 08 — Weather tutorial: the whole stack in one page

This is the shortest path from "clone" to "I understand every layer". The weather demo touches
**all six** parts of the kernel: manifest → capability → capability bus → ServiceProxy → Python →
DiSyL template → entity view → the active theme's layout (ARK in this tutorial).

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
unexpected shape, `service.py` logs to stderr and returns **mock data**. Every current-conditions
row carries a `source` field (`wttr.in` or `mock`), and every forecast day row carries one too
(the forecast response also keeps an envelope-level `source`). The page renders `source` in both
the detail card and the forecast cards, so you can always see which source answered.

## Step 2 — Enable the module

The weather module ships disabled. Enable it for your tenant in **Admin → Modules** (the Modules
view runs install/enable checks) or via CLI against the installed environment:

```bash
php ikabud module:list | grep weather
php ikabud module:enable weather-service
```

What enabling does:

- the manifest's `service` block (runtime `python`, endpoint `http://127.0.0.1:9002`, health
  `GET /health`, timeout 10 s, circuit breaker 3 failures / 30 s cooldown) is registered as a
  ServiceProxy provider. The manifest also declares a retry policy (2 attempts, 500 ms backoff);
  the bus applies retries only to capability exposes marked `retry_safe: true`, which the weather
  exposes do not set — so a failed weather call is attempted once per request.
- `capabilities.exposes` registers `weather.current@1` and `weather.forecast@1` on the bus;
- `entity_sources.weather` registers the weather **view contracts** — fields, `field_contracts`
  labels, `conditional_classes` tone rules, `style_model`, limits, empty and error states. The
  manifest is the single source of truth for them; no PHP code declares weather views.
- the kernel auto-generates `entity.list.weather@1` / `entity.get.weather@1` unless a provider is
  already registered. In this POC `modules/cms/helpers/59-weather-entity.php` registers explicit
  handlers for those ids, mapping the entity-view payload (`filters.city`, `id`, `limit`) onto the
  weather capabilities' typed payload (`city`, `days`).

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

## Step 4 — Activate ARK and open the page

First activate the ARK reference theme and confirm it is current:

```bash
php ikabud theme:validate ark
php ikabud theme:activate ark
php ikabud theme:current
```

The weather template extends `_cms_active_theme/layouts/public.disyl`, which resolves to the active
theme's `layouts/public.disyl` (ARK here). Without an activated theme that alias falls back to the
CMS module's own `templates/modules/cms/layouts/public.disyl` — the page still renders, just
without ARK's layout and tokens. `php ikabud theme:deactivate` resets the active theme.

On a tenant with CMS enabled:

1. `http://<your-host>/cms/weather?city=Manila`
2. If you land on a login page, log in first (the public route is public, but your host may
   redirect to the tenant entry).
3. You should see the city name, the current-conditions card (temperature, condition, humidity,
   wind, feels like, source) and the forecast cards (date, high, low, condition, source) below.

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

### A. Add a forecast field end to end (contract evolution)

This is the smallest exercise that always changes what you see. Add a derived `range_c`
(high − low) to every forecast day:

1. **Provider** — `modules/weather-service/service.py`: in `fetch_forecast()` add
   `"range_c": float(day["maxtempC"]) - float(day["mintempC"])` to each forecast row, and add a
   `range_c` value to each row in `_mock_forecast()`.
2. **Contract** — `modules/weather-service/module.json`, under `entity_sources.weather.views`:
   - add `"range_c"` to `fields` in `card_grid`, `compact` and `list`;
   - add `"range_c": { "label": "Range (°C)" }` to each of those views' `field_contracts`.
3. **Restart** the Python process (it reads the code at start) and reload the page.

The forecast cards now render a `Range (°C)` field. No PHP changed: the view contract is declared
once in the manifest and the renderer reads `field_contracts` for labels. If the change does not
appear, clear the DiSyL cache (see B) — module manifests are otherwise re-read on the next request.

To remove a field, delete it from `fields`; to relabel one, edit `field_contracts.<field>.label`;
`conditional_classes` on `temperature_c` / `high_c` still drive the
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

1. **Transport failure — stop Python** (`Ctrl+C` on `service.py`), then reload
   `/cms/weather?city=Manila`.
   - The request fails at the ServiceProxy transport (`CapabilityCallException: ServiceProxy HTTP
     request failed`). Weather capabilities do not set `retry_safe`, so there is no retry — one
     attempt per request.
   - The entity contract's `error_state` is rendered: *"Weather service is temporarily
     unavailable."* — a page, not a 500.
   - After 3 failures on the same capability/provider within the breaker window (default 30 s) the
     circuit breaker opens for 30 s (`Capability circuit open`); one half-open probe is allowed
     after the cooldown.
2. **Start it again**, wait for the cooldown, reload → live data returns.
3. **Provider absence — disable the module** (`php ikabud module:disable weather-service`) while
   the Python process keeps running. This is not a transport failure: `capability:describe
   weather.current@1 --with-modules` shows no providers and `capability:call` fails with a
   capability/provider-not-found error. Re-enable the module afterwards.
4. **Upstream API unavailable — make wttr.in unreachable to the Python process** (offline / blocked
   host). Both module and process stay up: the service logs `wttr.in failed … using mock data`
   and returns mock rows with `source: "mock"` (the detail card and forecast cards both show it).
5. Read both logs for the call trace:

   ```bash
   tail -n 50 storage/logs/app.log
   tail -n 50 storage/logs/error.log
   ```

The three experiments fail at different layers — transport (`ServiceProxy`), provider
registration (capability bus), and upstream data (the Python service's own fallback). This is
the honest-degradation pattern every provider should follow: contract-declared `error_state`,
circuit breaker settings in the manifest, fallback data with a visible `source` field, and errors
in the logs.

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
| Entity capability handlers | `modules/cms/helpers/59-weather-entity.php` (maps entity-view payloads to weather capabilities; views are declared in the manifest) |
| Theme layout | `storage/cms-themes/ark/layouts/public.disyl` (via `_cms_active_theme`) |
| Capabilities + entity source + views | `modules/weather-service/module.json` |
| Python provider | `modules/weather-service/service.py` |
| Service proxy (kernel) | `kernel/Capabilities/ServiceProxy.php` |
| Entity resolution (kernel) | `kernel/EntityContext/EntityViewResolver.php`, `DefaultEntityRenderer.php` |

## Next

- [09-exercises.md](09-exercises.md) — three focused exercises: build your own module, consume
  another module's capability, present the same entity in two themes.
- [01-request-walkthrough.md](01-request-walkthrough.md) — the same request traced step by step
  with every file anchor.
- [02-kernel.md](02-kernel.md) · [03-modules.md](03-modules.md) ·
  [04-capabilities.md](04-capabilities.md) · [05-disyl.md](05-disyl.md) ·
  [06-entity-views.md](06-entity-views.md) · [07-ark-themes.md](07-ark-themes.md)
