# 01 — One Request, End to End

This page follows a single request — `GET /cms/weather?city=Manila` — from the front controller to
the HTML response. That route touches the kernel, a module, the capability bus, a polyglot provider,
the entity-view pipeline and DiSyL. Once you can trace it, the rest of the documentation is detail.

> **Not every request uses all six areas.** Most pages need only a route, a handler and a template.
> The variants at the bottom show what gets skipped.

## The shape of a page

```
GET /cms/weather?city=Manila
        │
        ▼
public/index.php            front controller + early cache/health checks
        │
        ▼
bootstrap.php → app()->boot()    kernel boot: config, DB, helpers, hooks/events/capabilities
        │
        ▼
kernel route table + module routes      route match: /cms/weather → cms:cmsPublicWeather
        │
        ▼
modules/cms/handlers/79-weather-public.php    cmsPublicWeather()
        │  app()->render('modules/cms/public/weather-public.disyl', [...])
        ▼
templates/modules/cms/public/weather-public.disyl      DiSyL template
        │  {ikb_entity_detail source="weather.current" ...}
        │  {ikb_entity_list source="weather.forecast" ...}
        ▼
EntityViewResolver → CapabilityBus::call('entity.get.weather@1' / 'entity.list.weather@1')
        │  provider: modules/cms/helpers/59-weather-entity.php
        ▼
CapabilityBus::call('weather.current@1' / 'weather.forecast@1')
        │  provider: modules/weather-service (ServiceProxy, HTTP)
        ▼
POST http://127.0.0.1:9002/capability/call → modules/weather-service/service.py → JSON
        │
        ▼
DefaultEntityRenderer → HTML (detail card + forecast grid)
```

## Step by step

| # | What happens | Where it lives |
|---|---|---|
| 1 | **Early fast paths run before the kernel boots.** A page-cache hit for a cacheable public GET is served here, and `/api/v1/health` answers here; static assets are served without a kernel boot. | `public/index.php` top; `src/helpers/fast-path-cache.php`, `src/helpers/fast-path-health.php` |
| 2 | **Bootstrap.** Environment loading, path/URL constants, global helpers (`app()`, `config()`, `request_id()`, `write_log()`), error handler. | `bootstrap.php` (required at `public/index.php`) |
| 3 | **Kernel boot.** `app()->boot()` loads `config/app.php`, the database, auth, hooks, events, capability bus, template engine. | `kernel/App.php` (`boot()`), `config/app.php` |
| 4 | **Tenant routing.** With multi-tenancy enabled, `TenantEntryRouter` maps the host to a tenant and can rewrite the URI to that tenant's entry module. | `kernel/Http/TenantEntryRouter.php`, `kernel/TenantResolver.php` |
| 5 | **Route table assembled.** Kernel routes (`kernelCoreRoutes()`) plus every enabled module's `routes.php` (`loadModuleRoutes()`). | `src/http/core-routes.php`, `src/helpers/module-manager.php` |
| 6 | **Dispatch hooks.** Request context is built and hooks run before matching. | `kernelBuildRequestDispatchContext()`, `kernelApplyRequestBeforeDispatch()` |
| 7 | **Route match.** `'/cms/weather' => 'cms:cmsPublicWeather'` — `moduleId:handlerFunction`; `{name}` path segments become `$params`. | `modules/cms/routes.php`, route loop in `public/index.php` |
| 8 | **Module handler invoked.** `executeModuleHandler()` checks the module is enabled and provisioned, then calls `cmsPublicWeather()`. | `src/helpers/module-manager.php` (`executeModuleHandler()`), `public/index.php` |
| 9 | **Handler builds context and renders.** It reads `?city=` (default `London`) and calls `app()->render('modules/cms/public/weather-public.disyl', [...])`. | `modules/cms/handlers/79-weather-public.php` |
| 10 | **DiSyL renders the template.** The template extends the active theme's public layout and embeds two entity components — one detail view, one list view. | `templates/modules/cms/public/weather-public.disyl` |
| 11 | **Entity view resolution.** `{ikb_entity_detail source="weather.current" view="detailed"}` and `{ikb_entity_list source="weather.forecast" view="card_grid"}` are resolved to capability calls and a view contract (fields, labels, tone classes). | `kernel/EntityContext/EntityViewResolver.php`, `kernel/EntityContext/DefaultEntityRenderer.php` |
| 12 | **Capability dispatch.** The entity capabilities call `weather.current@1` / `weather.forecast@1` through the capability bus; the `weather-service` provider is a `ServiceProxy` built from `service{}` in its manifest. | `kernel/Capabilities/CapabilityBus.php`, `kernel/Capabilities/ServiceProxy.php`, `modules/weather-service/module.json` |
| 13 | **Python answers.** `service.py` receives `POST /capability/call`, calls the handler for the capability id, returns `{"ok": true, "data": ...}`. | `modules/weather-service/service.py` |
| 14 | **HTML response.** `app()->render()` returns the page string; the front controller sends it with the kernel security headers. | `kernel/Http/SecurityHeaders.php` |

Two files in the middle of this chain are worth reading next:

- `modules/cms/helpers/59-weather-entity.php` — the weather entity capability handlers
  (`entity.list.weather@1`, `entity.get.weather@1`) that map entity-view payloads onto the weather
  capabilities; the view contracts themselves are declared in the weather manifest.
- `modules/weather-service/module.json` — `capabilities.exposes` (the two weather contracts) and
  `entity_sources.weather` (the declarative entity source with `current` and `forecast` qualifiers
  and the view contracts).

## Variants — what a request can skip

| Request | Path through the kernel | What is NOT involved |
|---|---|---|
| A plain module page (route → handler → template) | front controller → module route → handler → `app()->render()` | capabilities, entity views, ARK (unless the template extends a theme layout) |
| A cached public page (`fast-path-cache`) | served from `storage/cache` **before** `bootstrap.php` | kernel boot, routing, DB, module handlers — the cache is the whole answer |
| A CMS content page (`/cms/page/{slug}`) | front controller → CMS route → `cmsPublicPage()` → CMS template resolution → DiSyL template (`entity.view.disyl` / theme) | the weather capability; it uses `cms_content` through CMS's own handlers |
| A page-builder page | CMS route → builder document → builder renderer → themed shell | the standard entity template (`bypass_shell` when the builder owns the full page) |
| A tenant request | same as above after `TenantEntryRouter` rewrites host → tenant/entry module | dedicated tenant DB is used by the kernel's `db()` connection |

The point: the six areas **compose**; they are not a mandatory pipeline. Find the route, read the
handler, follow the template — that is the minimum every feature follows.

## Inspect it yourself

From the repository root (with the app installed, e.g. after running the installer):

```bash
# which modules are enabled and whether they are provisioned
php ikabud module:list

# the weather route and its handler
php ikabud routes | grep -i weather

# the entity source and its views
php ikabud disyl:list-sources
php ikabud entity:list

# the capability and its provider
php ikabud capability:describe weather.current@1 --with-modules
```

To watch the request happen, open `storage/logs/app.log` after loading `/cms/weather?city=Manila`; it
records request ids and capability/render activity. `storage/logs/error.log` is where PHP errors and
warnings land.

## Next

- [The kernel](02-kernel.md) — what runs before the route match, and what the kernel owns.
- [Modules](03-modules.md) — how `cms` and `weather-service` are put together.
- [Capabilities](04-capabilities.md) — `weather.current@1` and the bus behind it.
- [DiSyL](05-disyl.md) — what happens inside `app()->render()`.
- [Entity views](06-entity-views.md) — how `{ikb_entity_detail}` becomes a capability call + HTML.
- [ARK themes](07-ark-themes.md) — where `_cms_active_theme/layouts/public.disyl` comes from.
