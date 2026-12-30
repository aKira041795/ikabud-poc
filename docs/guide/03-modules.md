# 03 — Modules

A module is a manifest-driven package that adds functionality to the kernel: it declares what it
owns (tables, capabilities, events), exposes HTTP routes, loads handlers and helpers, and ships
templates and migrations. Modules never call each other's classes — they talk through capabilities,
events, hooks or integration declarations.

**Files:** `modules/`, `templates/modules/`, `src/helpers/module-manager.php`.

## Anatomy of a module

```
modules/notes/
├── module.json                 ← the manifest: identity, tables, capabilities, events, nav, settings
├── routes.php                  ← method → path → 'notes:handlerFunction'
├── handlers.php                ← handler functions (pages + APIs)
├── helpers.php                 ← scoped helpers (nCtx(), nDb(), nInput(), nRender())
├── database/
│   ├── migrations/001_initial.sql
│   └── seeds/…
├── README.md
└── (optional) helpers/views/*.disyl      ← entity-view contracts
templates/modules/notes/
├── pages/home.disyl
└── partials/…
```

Mirror the module's path under `templates/modules/` (a nested module `modules/<suite>/<id>/` lives
in `templates/modules/<suite>/<id>/`). Not every module needs every part: `modules/search` has no
templates; a `service-module` has no PHP at all (see the weather service below).

## `module.json`

The manifest is the single source of truth for what a module is. Schema reference:
[module-manifest-schema.md](../kernel/module-manifest-schema.md); authoring guide:
[module-development-guide.md](../kernel/module-development-guide.md).

| Field | Purpose |
|---|---|
| `id`, `name`, `version`, `description`, `author`, `license` | Identity. `id` must match the folder name; `version` is semver; `license` is required by the licensing check |
| `type` | `"module"` (default, PHP) or `"service-module"` (polyglot runtime reached through `ServiceProxy`) |
| `kernel_companion` | `true` lets the kernel admin reach the module's admin pages/nav (`kernelAdminAccessGranted()`) |
| `depends` | Module-level dependencies (module ids): `["users","media","search"]` |
| `owns_tables` / `reads_tables` / `co_owns_tables` | Table ownership enforced by `ModuleDB` |
| `migrations`, `seeds` | Paths relative to the module directory, applied on install/migrate/provisioning |
| `capabilities.exposes` | Capability contracts this module provides (id, priority, modes, schema, description) |
| `capabilities.depends` | Capabilities it consumes: `"x@1"` (required) or `{"id": "x@1", "required": false}` (optional) |
| `capabilities.policy` | Optional caller allow/deny lists (`allow_callers`, `deny_callers`) and provider selection policy |
| `events` | Events the module fires (`key`, `description`, `available_vars`) |
| `nav` | Top-nav / admin entries (`label`, `url`, `icon`, `roles`) |
| `settings` / `settings_fields`, `uninstall` | Settings defaults and lifecycle policy |
| `service` | For `type: "service-module"`: endpoint, protocol, timeout, retry, circuit breaker, auth |
| `entity_sources` | Declarative entity data sources + views (see [entity views](06-entity-views.md)) |
| `auth_owned`, `auth_cookie` | Module-owned users table and auth cookie (entry modules such as CMS) |
| `suite`, `kind`, `extends`, `extension_points`, `contributes`, `admin_contributions`, `compatibility` | Additive product-suite contract (full distribution / extensions); see [product-suite-extension-adr.md](../architecture/product-suite-extension-adr.md) |

Minimal valid manifest (from the scaffold):

```json
{
    "id": "notes",
    "name": "Notes",
    "version": "1.0.0",
    "kernel_companion": true,
    "owns_tables": ["n_notes"],
    "reads_tables": [],
    "migrations": ["database/migrations/001_initial.sql"],
    "capabilities": { "exposes": [], "depends": [] }
}
```

## Routes, handlers, helpers

- **`routes.php`** returns `['GET' => ['/notes' => 'notes:pageNotesHome'], 'POST' => [...]]`.
  `{name}` segments become `$params['name']`; a handler string is always `moduleId:functionName`.
- **`handlers.php`** / `handlers/*.php` define those functions. For a large module, `handlers.php` is
  a loader that `require_once`s concern files in order — the CMS does exactly that
  (`modules/cms/handlers.php` loads `00-bootstrap.php`, `10-auth.php`, … `90-public.php`,
  `79-weather-public.php`, …).
- **`helpers.php`** holds the module's scoped helpers. The scaffold generates
  `nCtx()` (context: auth/roles), `nDb()` (module DB), `nInput()` (request input), `nRender()`
  (template render). Helpers are auto-loaded when the module is enabled.
- Handler capabilities: `app()->render($template, $context)`, `app()->user()` /
  `app()->requireRole(...)`, `app()->input()`, `app()->json([...])`,
  `app()->cap()->call(...)`, `app()->events()->fire(...)`.

## Migrations and seeds

- Put SQL in `modules/<id>/database/migrations/` and list it in `migrations`. Write idempotent,
  MySQL 5.7-safe SQL (InnoDB, matching FK types, no CTEs/window functions — see
  [database-profiles.md](../kernel/database-profiles.md)).
- `php ikabud migrate <module>` runs pending migrations. In a single-tenant install, installing or
  enabling a module through the kernel admin also applies its pending migrations and seeds
  automatically; multi-tenant provisioning applies them per tenant.

## Templates

A handler renders a template under `templates/`:

```php
echo app()->render('modules/notes/pages/home.disyl', ['page_title' => 'Notes', 'notes' => $notes]);
```

DiSyL syntax is in [05-disyl.md](05-disyl.md); entity components in
[06-entity-views.md](06-entity-views.md).

## Lifecycle — install, enable, uninstall

With the kernel admin signed in, **Modules** (`/admin/modules`) manages every module:

- **Install** — upload a `.zip` whose single top-level folder contains `module.json`. The installer
  validates the manifest and package, runs the certification/suite gates, then the **capability
  provider gate**: a module whose **required** capability provider is missing is refused
  (`422 missing_capability_providers`) and nothing is left on disk; a missing **optional** provider
  is allowed and the module enables in a degraded state. On success the module is enabled and, in a
  single-tenant install, its pending migrations + seeds are applied immediately.
- **Enable / Disable** — per module card; enabling runs the same capability check and schema sync.
- **Uninstall** — removes the module directory and its template subtree and **keeps database tables
  and data** (`php ikabud module:uninstall <id> --purge` drops owned tables). Refused (HTTP 409)
  when the module is a tenant's entry module or another enabled module depends on it (module-level
  `depends` or a required capability it exposes).

CLI equivalents: `php ikabud module:list`, `module:enable <id>`, `module:disable <id>`,
`module:validate <id>`, `module:status <id>`, `module:uninstall <id> [--purge]`.

Module loading follows the manifest's capability requirements: a missing **required** provider keeps
the module from loading; a missing **optional** provider logs nothing fatal and the module runs
degraded.

## Three modules to study

| Module | Size | Why study it |
|---|---|---|
| **`modules/search`** | small | A plain PHP module: manifest (`owns_tables: []`, `co_owns_tables: ["kernel_search_index"]`, `reads_tables: ["cms_content"]`), one `capabilities.exposes` block (`search.query@1`, `search.index.upsert@1`, …), routes + helpers, no templates |
| **`modules/weather-service`** | small | The **polyglot** module: `type: "service-module"`, `service {}` config (endpoint `http://127.0.0.1:9002`, timeout, retry, circuit breaker), two capabilities, `entity_sources`, and a Python `service.py` (no PHP). See [the weather tutorial](08-weather-tutorial.md) |
| **`modules/cms`** | large | A full application module: entry module for tenants, `auth_owned` (`cms_users`), concern-split handlers/helpers, view contracts (`helpers/views/cms_*.disyl`), builder API, theme + customizer, entity capabilities, CMS admin and public surfaces |

Read `modules/cms/routes.php` first — it is a map of the CMS surface
(`/cms/login`, `/cms/admin/*`, `/api/v1/cms/*`, `/cms/*` public routes).

## Scaffold a module

```bash
php ikabud make:module notes
```

The scaffolder creates `modules/notes/` (`module.json`, `routes.php`, `handlers.php`, `helpers.php`,
`database/migrations/001_initial.sql`, `README.md`), `templates/modules/notes/{pages,partials}` and
`tests/notes_module_test.php`, with `kernel_companion: true` in the manifest. Then:

```bash
php ikabud migrate notes        # create its tables
php tests/notes_module_test.php # verify the scaffold
```

The full walkthrough — handlers, API, events, admin page — is
[module-quickstart.md](../kernel/module-quickstart.md).

## Validate and inspect

```bash
php ikabud module:list               # enabled/disabled state
php ikabud module:status <id>        # manifest + capability diagnostics
php ikabud module:validate <id>      # full compliance checks
php ikabud routes | grep <path>      # registered routes
php ikabud capability:list --with-modules
php ikabud capability:validate
php ikabud disyl:lint templates/modules/<id>
```

## Rules that keep modules composable

- **Never query another module's tables.** Use its capability or declare `reads_tables` for a
  genuinely shared, kernel-owned table.
- **Declare everything you expose or own** in `module.json` (`exposes`, `owns_tables`, `events`).
- **No kernel edits needed.** If you need a new extension point, that is a contract change — see
  [kernel-stable-contracts.md](../kernel/kernel-stable-contracts.md).
- **Required vs optional dependencies matter**: required refuses install/load when the provider is
  absent; optional runs degraded.
- **A module is loaded only when enabled** — and only when its required capability providers exist.

## Next

- [Capabilities](04-capabilities.md) — what `exposes`/`depends` actually do.
- [DiSyL](05-disyl.md) — writing the module's templates.
- [Entity views](06-entity-views.md) — presenting the module's data.
- References: [module-quickstart.md](../kernel/module-quickstart.md),
  [module-development-guide.md](../kernel/module-development-guide.md),
  [module-manifest-schema.md](../kernel/module-manifest-schema.md),
  [polyglot-service-guide.md](../kernel/polyglot-service-guide.md),
  [cross-module-playbook.md](../kernel/cross-module-playbook.md).
