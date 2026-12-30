# 02 — The Kernel

The kernel is the governed runtime that sits between the web server and the modules. It owns the
request lifecycle, tenancy, authentication, database access, the capability bus, events and hooks,
rendering dispatch and caching. Modules own business behaviour and their own tables.

**Files:** `bootstrap.php`, `public/index.php`, `kernel/`, `src/`, `config/`.

## What the kernel owns — and what it does not

| The kernel owns | A module owns |
|---|---|
| Boot, config, error handling, request id | Its manifest (`module.json`), routes, handlers, helpers |
| Routing and handler dispatch | Its templates (`templates/modules/<id>/...`) |
| Tenancy: host → tenant, control plane, per-tenant DB | Its own tables (declared in `owns_tables` / `reads_tables`) |
| Auth cookie/session, roles, CSRF | Its own login pages or auth flow (when it declares `auth_owned`) |
| Capability bus, events, hooks, triggers | The capabilities it exposes and depends on |
| DiSyL engine, entity-view resolver, theme validator | Its view contracts and entity sources |
| Caching, security headers, logging | Its settings, its migrations and seeds |

If you are unsure where a change belongs: business rules and data go in a module; anything that
coordinates modules or enforces a cross-cutting rule goes in the kernel (and needs a stable contract
— see [kernel-stable-contracts.md](../kernel/kernel-stable-contracts.md)).

## Boot sequence

1. **`public/index.php`** is the only entry point.
   - Early, pre-kernel paths run first: page-cache fast path for cacheable public GETs
     (`src/helpers/fast-path-cache.php`), `/api/v1/health`
     (`src/helpers/fast-path-health.php`), static assets, and the "not installed" redirect to
     `lock.php`.
   - Then `bootstrap.php` is required: `.env` loading, `BASE_PATH` / `BASE_URL` constants, global
     helpers, error/exception handler, logging (`write_log()`), request id (`request_id()`).
   - Kernel helpers are required (`src/helpers/module-manager.php`, `src/http/*`).
2. **`app()->boot()`** (`kernel/App.php`) loads `config/app.php`, initialises the database
   connection(s), auth, hooks, event bus, capability registry/bus, template engine, entity
   resolver, cache and slot registry. `App` is a lazy-loading singleton — accessors create services
   on first use.
3. **Route table**: kernel routes (`kernelCoreRoutes()` in `src/http/core-routes.php`) + every
   enabled module's `routes.php` (`loadModuleRoutes()`).
4. **Dispatch hooks** run (`kernelBuildRequestDispatchContext()` / `kernelApplyRequestBeforeDispatch()`).
5. **Route match + handler call**: a handler string without `:` is a kernel handler (a `switch` in
   `public/index.php`); `moduleId:functionName` goes through `executeModuleHandler()`
   (`src/helpers/module-manager.php`), which verifies the module is enabled and provisioned before
   calling the function.

## The `app()` container

`app()` returns the `Ikabud\Kernel\App` singleton. The accessors you will use most:

| Area | Accessor | Notes |
|---|---|---|
| Database | `db()`, `controlDb()`, `dbForTenant($id)` | `db()` is the active (tenant) database; `controlDb()` is the tenant registry |
| Auth | `user()`, `setUser()`, `isAuthenticated()`, `requireAuth()`, `requireRole()`, `requireAnyRole()` | `require*` throw/redirect when the caller lacks the role |
| Capabilities | `cap()` | Returns `CapabilityBus` — **call it with `->call()`** |
| | `capabilities()` | Returns `CapabilityRegistry` — register/lookup/inspect providers (no `call()`) |
| Events | `events()` | `EventBus`: `listen()`, `fire()`, `fireDurable()`, `defer()` |
| Hooks | `hooks()` | `Hooks`: `on()`, `filter()`, `filterNullable()`, `action()` |
| Rendering | `render($template, $context)`, `templates()` | `render()` returns the rendered string; `templates()` is the DiSyL `TemplateEngine` |
| Entity views | `entityViews()`, `entityRenderers()`, `entityCellRenderers()`, `entityContexts()` | Resolver, default renderer, cell renderers, context registry |
| Cache | `cache()` | File-based cache (`storage/cache`) |
| JWT | `jwt()` | Token issue/verify for API auth |
| Tenancy | `tenant()` | `TenantResolver` |
| Config | `config($key, $default)` | Reads `config/app.php` |
| CSRF | `csrfToken()`, `csrfField()`, `csrfEnforce()` | Automatic safety net also enforces CSRF on session-backed mutations |
| HTTP | `input()`, `json()`, `html()`, `redirect()`, `isHtmx()`, `paginate()` | Small response helpers |
| Workflow | `workflow()`, `workflowEngine()` | State-machine runtime |
| Integrations | `triggers()`, `integrationBridge()` | Declarative event → action routing |

**Common mistake:** `app()->capabilities()` is the *registry*, not the bus.
`app()->capabilities()->call(...)` fails with "method does not exist". Use
`app()->cap()->call('capability@1', $payload)`.

## Routing

A module declares routes in `routes.php` and returns a map of method → pattern → handler:

```php
// modules/cms/routes.php (excerpt)
return [
    'GET' => [
        '/cms/admin'          => 'cms:cmsAdminDashboard',
        '/cms/page/{slug}'    => 'cms:cmsPublicPage',
        '/cms/weather'        => 'cms:cmsPublicWeather',
        '/cms/content/{id}'   => 'cms:cmsApiContentGet',
    ],
    'POST' => [ /* ... */ ],
];
```

- `{name}` segments match one path segment and arrive as `$params['name']` in the handler.
- A `moduleId:functionName` handler is resolved to the function in that module's loaded handlers.
- Kernel-level routes and APIs live in `src/http/core-routes.php` (and are dispatched in
  `public/index.php`); they include auth, tenants, modules, workspaces and admin endpoints.
- HTML routes return a rendered page; API routes return JSON via `app()->json([...])` (the envelope
  is `{ok, data, error, meta, request_id}`). Full reference: [api-reference.md](../kernel/api-reference.md).
- Authorization belongs in the handler: `app()->requireRole('admin')`,
  `nCtx()->requireAnyRole(...)`, `app()->csrfEnforce()` on mutations, or a capability check.

## Modules and discovery

- `discoverModules()` (`src/helpers/module-manager.php`) scans `modules/*/module.json` (and suite
  sub-modules). `getEnabledModules()` returns the enabled subset, filtered by capability
  requirements: a module whose **required** capability dependency has no provider is skipped with a
  log entry; a missing **optional** dependency leaves it enabled/degraded.
- Enable/disable lives in `storage/modules.json` in single-tenant installs and in
  `tenant_module_settings` in multi-tenant installs.
- Kernel admin module lifecycle (upload ZIP → install → enable → uninstall) lives in
  `src/http/admin-handlers.php`; the underlying helpers are in `src/helpers/module-manager.php`
  (`installModuleFromZip()`, `updateModuleFromZip()`, `uninstallModule()`). See
  [modules](03-modules.md) for the lifecycle and the capability gate.

## Tenancy

- **Control plane** (`CONTROL_DB_*`): tenant registry (`kernel_tenants`), domains
  (`kernel_tenant_domains`), per-tenant DB connection rows (encrypted password), module catalog and
  entitlements.
- **Tenant database**: each tenant gets its own database; `app()->db()` is switched to the tenant's
  connection for the request. Tenant DB rows may never point at the kernel's base database — the
  resolver rejects that fail-closed.
- **Routing**: `TenantResolver` resolves the host to a tenant; `TenantEntryRouter` rewrites `/` (and
  unmapped paths) to that tenant's **entry module** (`entry_module_id`, e.g. `cms`).
- **Provisioning**: the tenant admin flow (`Add DB`) or `php ikabud tenant:provision <id>` creates
  the kernel schema, module migrations and seeds, and the entry module's admin user.
- Design details: [tenancy-roadmap.md](../kernel/tenancy-roadmap.md).

## Data access and table ownership

- `app()->db()` returns `KernelPDO` / `ModuleDB`-aware PDO. A module may only touch tables declared in
  its `module.json`: `owns_tables` (read/write), `reads_tables` (read-only), `co_owns_tables`
  (shared infrastructure such as `audit_logs`, `kernel_search_index`). Undeclared access is blocked
  at runtime by `ModuleDB` and reported by `php ikabud module:check-boundaries`.
- Migrations live in `modules/<id>/database/migrations/` and are listed in `module.json`
  (`migrations`); seeds in `seeds`. Kernel migrations are `migrations/*.sql` and
  `database/migrations/*.sql` (control plane: `control-migrations/`).
- `php ikabud migrate [module]` applies pending migrations (and tenant copies in multi-tenant mode);
  the installer runs the kernel schema then all module migrations/seeds.
- Schema-change rules: [migration-workflow.md](../kernel/migration-workflow.md) and
  [database-profiles.md](../kernel/database-profiles.md) (Compatibility = MySQL 5.7-safe SQL).

## Extension surfaces

The kernel gives modules five ways to interact. Choose deliberately —
[choosing-the-right-primitive.md](../kernel/choosing-the-right-primitive.md) is the decision guide.

| Primitive | Use it when | Quick example |
|---|---|---|
| **Capability** | Another module (or runtime) must do something and return a result | `app()->cap()->call('weather.current@1', ['city' => 'Manila'])` |
| **Event** | Something happened and others may react | `app()->events()->fire('cms.content.published', ['id' => $id])` |
| **Hook** | Let modules modify a value the kernel computes | `app()->hooks()->filter('kernel.nav_items', $items)` |
| **Trigger** | Tenant-configurable "when event X, do Y" rules | declared in `module.json`, run by `TriggerService` |
| **Route** | Expose an HTTP endpoint | `routes.php` → `moduleId:handler` |

See [capabilities](04-capabilities.md) for the capability contract surface and
[cross-module-playbook.md](../kernel/cross-module-playbook.md) for worked integration patterns.

## Rendering

`app()->render($template, $context)` runs the DiSyL `TemplateEngine` on a template path
(`templates/` root or `templates/modules/<id>/...`) and returns the HTML string. DiSyL handles
layout inheritance, components (`{ikb_entity_list}`, ...) and escaping. The full language is in
[DiSyL](05-disyl.md); entity components in [entity views](06-entity-views.md); themes in
[ARK](07-ark-themes.md).

## Caching

- **Compiled DiSyL templates** — compiled mode is on outside development (`DISYL_COMPILED_MODE`);
  `php ikabud cache:clear --disyl-only` clears the compiled cache. Editing a template in compiled
  mode is detected via mtime; editing an ancestor layout is also tracked (`{extends}` scanning).
- **File cache** — `app()->cache()` over `storage/cache/`.
- **Fast-path page cache** — for cacheable public GETs the cached HTML can be served before the
  kernel boots (`PAGE_CACHE_FAST_PATH`); `php ikabud cache:clear` clears it.
- **Observability** — `storage/logs/app.log` (structured events with request id) and
  `storage/logs/error.log` (PHP errors). Check both when something fails.

## CLI

`php ikabud <command>` (see [cli-tools-reference.md](../kernel/cli-tools-reference.md)). The
commands that work in this POC without extra tooling:

```bash
php ikabud module:list            # modules + enabled state
php ikabud module:status <id>     # module diagnostics
php ikabud routes                 # registered routes
php ikabud capability:list        # kernel capabilities (--with-modules loads module providers)
php ikabud capability:describe <id> --with-modules
php ikabud capability:validate    # capability manifest check
php ikabud migrate [module]       # run pending migrations
php ikabud cache:clear            # clear caches (--disyl-only, --apcu-only)
php ikabud doctor                 # environment health check
php ikabud disyl:lint [path]      # template lint
```

## Stable contracts vs internals

Treat these as stable public surfaces: the module manifest structure, route map conventions,
capability IDs and payload contracts, hook/event names, tenant/auth safety invariants, module
settings helpers, and the polyglot wire protocol. Everything else in `kernel/` and `src/` may move.
The authoritative list is [kernel-stable-contracts.md](../kernel/kernel-stable-contracts.md).

## Common mistakes

- `app()->capabilities()->call(...)` — the registry has no `call()`; use `app()->cap()->call(...)`.
- Writing `{$variable}` in DiSyL — DiSyL variables are bare: `{variable}`, `{page.title}`.
- Calling another module's classes or querying its tables directly — declare a capability or a
  dependency instead.
- Skipping `owns_tables`/`reads_tables` — the runtime blocks the query.
- Editing kernel files for a feature that belongs in a module (or in a capability contract).

## Next

- [Modules](03-modules.md) → [Capabilities](04-capabilities.md) → [DiSyL](05-disyl.md) →
  [Entity views](06-entity-views.md) → [ARK themes](07-ark-themes.md)
- Deeper reference: [ARCHITECTURE.md](../kernel/ARCHITECTURE.md) ·
  [kernel-stable-contracts.md](../kernel/kernel-stable-contracts.md)
