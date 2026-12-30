# Ikabud Kernel OS + CMS — Proof-of-Concept (POC)

**Kernel OS 6.2 / DiSyL 4.8.** Kernel OS is the governed runtime: routing, capabilities, events,
workflows, permissions and persistence. **CMS** is the flagship module: content types, pages,
posts, media, menus, categories, content revisions, theme customizer and a visual page builder,
rendered through **DiSyL** (the kernel's template language). A Python weather service ships
alongside as the polyglot proof — a capability provider in another language, dispatched through the
same capability bus.

This repository is a **proof-of-concept slice** of the Ikabud platform, released under the
[Apache License 2.0](LICENSE) so evaluators — enterprise teams, angel investors, partners — can
run it, read it and adapt it. See [LICENSING.md](LICENSING.md) and [NOTICE](NOTICE).

## Start here — understand the code

New to the codebase? Read the developer documentation in this order:

1. **[docs/README.md](docs/README.md)** — the documentation map: the six core ideas (kernel, DiSyL,
   ARK, modules, capabilities, entity views) and every reference document.
2. **[docs/guide/01-request-walkthrough.md](docs/guide/01-request-walkthrough.md)** — one real
   request (`GET /cms/weather?city=Manila`) traced from the front controller to HTML.
3. **[docs/guide/08-weather-tutorial.md](docs/guide/08-weather-tutorial.md)** — run and change the
   polyglot example end to end (the fastest way to see every layer work).
4. Then the area guides: [kernel](docs/guide/02-kernel.md) ·
   [modules](docs/guide/03-modules.md) · [capabilities](docs/guide/04-capabilities.md) ·
   [DiSyL](docs/guide/05-disyl.md) · [entity views](docs/guide/06-entity-views.md) ·
   [ARK themes](docs/guide/07-ark-themes.md) · [developer exercises](docs/guide/09-exercises.md).

## Quick start (local, ~5 minutes)

Requirements: PHP 8.2+ with `pdo_mysql`, `mbstring`, `json`, `openssl`, `session`; MySQL 5.7+ (or
MariaDB 10.2+); Composer 2.

```bash
composer install
php -S 127.0.0.1:8000 -t public public/router.php
```

Open `http://127.0.0.1:8000/lock.php` and run the installer wizard (Requirements → Database → Site
& Admin → Install). On success, delete `public/lock.php`, then sign in at `/login` with the admin
account you created. `public/router.php` is written for the PHP built-in server: it sets
`IKABUD_BASE_PATH=/` so links and assets resolve at the server root instead of being prefixed with
the request path. For Apache/nginx point the document root at `public/` (see the next section).

Want the weather demo? Start the Python service (`python3 modules/weather-service/service.py`),
enable **weather-service** in **Modules** (`/admin/modules`), activate a theme
(`php ikabud theme:activate ark`; `native-default` also ships), then open
`/cms/weather?city=Manila` — details in [Weather service](#weather-service-polyglot-poc) and
`docs/guide/08-weather-tutorial.md`.

## What is in this repository

| Path | What it is |
|---|---|
| `kernel/` | Kernel OS: App singleton, capability bus, event bus, hooks, entity context, workflow runtime, DiSyL engine (interpreted + compiled) |
| `src/` | Shared kernel helpers: module manager, routing, security headers |
| `config/` | Configuration structure (database, DiSyL inventory, entity presets) |
| `public/` | Web root — router, installer (`lock.php`), kernel and CMS assets (incl. the built page-builder bundle) |
| `templates/` | Kernel DiSyL pages + `templates/modules/cms/` (CMS admin and public templates) |
| `modules/cms/` | **CMS** — handlers, helpers, entity views, database migrations and seeds, `builder-ui/` (React/Vite source) |
| `modules/users/`, `modules/media/`, `modules/search/`, `modules/tinymce/` | The MIT-licensed modules CMS depends on (users, media library, search index, shared editor service) |
| `modules/weather-service/` | **Polyglot POC** — a Python service dispatched through the capability bus (`weather.current@1`, `weather.forecast@1`) |
| `storage/cms-themes/ark/` | **ARK reference theme** — the executable theme specification (manifest, tokens, 16 slots, layouts, entity-view fallbacks, block definitions) plus its 12-chapter handbook in `storage/cms-themes/ark/docs/` |
| `storage/cms-themes/native-default/` | The MIT **native-default** theme — a second bundled theme for comparing presentation independently of data (see `docs/guide/09-exercises.md`) |
| `database/`, `migrations/`, `control-migrations/` | Schema and migrations (kernel; module migrations live in `modules/*/database/migrations/`) |
| `docs/` | Developer documentation — **start at [docs/README.md](docs/README.md)**, then the guided tour in `docs/guide/` |
| `ikabud` | CLI (`php ikabud help`) |
| `LICENSE`, `NOTICE`, `LICENSING.md` | Licence, attributions/trademarks, plain-language summary |

## What is NOT in this repository

The other commercial modules (daily ledger, WMS, attendance & payroll, ecommerce, guidance, the
Akira and healthcare suites), the full test suite, internal tooling and tenant data are not part of
this POC snapshot.

## Requirements

- PHP **8.2+** with `pdo_mysql`, `mbstring`, `json`, `openssl`, `session`
- MySQL **5.7+** (or MariaDB 10.2+) — the Compatibility profile; MySQL 8.0+ unlocks the Enterprise
  profile (see `docs/kernel/database-profiles.md`)
- Apache 2.4+ with `mod_rewrite` (or any PHP-capable web server; `php -S` with `public/router.php`
  works locally)
- Composer 2 (for the vendor libraries in `composer.json`)
- Optional: Node 18+ if you want to rebuild the page-builder UI (`modules/cms/builder-ui`, `npm install && npm run build`)

## Install (local)

See [Quick start](#quick-start-local-5-minutes) above. For manual setups (Apache vhost, nginx,
multi-tenant mode), see `docs/kernel/installation.md`.

## Install (shared hosting — Bluehost / cPanel)

1. In cPanel → **MySQL Databases**, create the application database and user and grant ALL privileges.
2. In cPanel → **Domains** (or **Subdomains**), create the domain/subdomain and set its document root
   to `public/` of the folder you unpack this repository into.
3. Upload and extract this repository into that folder.
4. Open the domain/subdomain in a browser — the installer runs (`/lock.php`):
   **Requirements** → **Database** → **Site & Admin** → **Install**.
   - Database step: enter the cPanel database name, user, password and host `localhost`, then
     **Test Connection**.
   - To host tenants, open **Advanced options**, tick **Multi-Tenant Mode**, and fill the
     control-plane database (its own database + user, and an encryption key for stored tenant DB
     passwords).
5. On success the kernel admin is installed. Delete `public/lock.php`.
6. Sign in at `https://<your-host>/login` (or the site URL you entered) with the admin account you
   created.

The installer works over `http://` too (local or before SSL): it writes `APP_FORCE_HTTPS=0` when the
site address is `http://`, so `/login` is reachable without manual `.env` edits. An `https://` site
address keeps the HTTPS redirect.

## Modules — install, enable, uninstall

Signed in as the kernel admin, open **Modules** (`/admin/modules`).

- **Install** — use the **Install Module** upload zone with a `.zip` whose single top-level folder
  contains `module.json` (e.g. `zip -r notes.zip notes/`). The installer validates the manifest,
  package, suite contract and capability requirements:
  - a module whose **required** capability provider is missing is refused
    (`422 missing_capability_providers`) and leaves no files on disk;
  - a missing **optional** provider is allowed — the module installs and enables in a degraded
    state, reported in the response (`degraded`).
- **Enable / Disable** — per module card.
- **Schema** — in a single-tenant install, installing or enabling a module runs its pending
  migrations (and declared seeds) automatically.
- **Uninstall** — per module card: removes the module directory and its templates; **database
  tables and data are kept**. The kernel refuses (HTTP 409) to uninstall a module that is a tenant's
  entry module or is required by another enabled module.

The same lifecycle is available from the CLI: `php ikabud module:list`,
`php ikabud module:enable <id>`, `php ikabud module:disable <id>`.

## Add a tenant with its own domain (CMS as the entity)

A tenant is one domain + one dedicated database + one **entry module**. The kernel maps the domain
to the tenant and routes its root traffic to that module. Everything below is done in the browser —
no CLI is required.

1. The tenant domain/subdomain must point to the **same** kernel folder's `public/` (step 2 above).
   Create the tenant's database and user in cPanel and grant ALL privileges.
2. Sign in to the kernel admin and open **Tenants** (`/admin/tenants`).
3. Click **+ Create Tenant**: enter the tenant key, the tenant's domain, the admin email and pick
   **Entry Module = Content Management System (cms)**.
4. On the tenant card click **Add DB** and enter the tenant database host (`localhost`), port,
   database name, user and password. Saving provisions the database — kernel tables plus the entry
   module's schema and seed data (for CMS: content types, `cms_users`, pages, posts, media, menus,
   builder tables).
5. Click **Enable** to activate the tenant (the kernel refuses to activate a tenant without a
   dedicated DB connection).
6. Click **Password** to set the tenant's CMS administrator password (`cms_users`).
7. Open the tenant domain — it serves the CMS site; sign in at `/cms/login` → `/cms/admin`
   (content, media, menus, page builder).

## Weather service (polyglot POC)

`modules/weather-service/` is a standalone Python process exposing `weather.current@1` and
`weather.forecast@1` over the kernel's capability wire protocol.

1. Start the service: `python3 modules/weather-service/service.py` (listens on `127.0.0.1:9002`;
   check `curl -s http://127.0.0.1:9002/health`).
2. Enable the module: **Modules** (`/admin/modules`) → enable **weather-service**, or
   `php ikabud module:enable weather-service`. The kernel admin must be on the same install/tenant.
3. Activate a theme so ARK's layout and tokens apply: `php ikabud theme:activate ark`
   (`php ikabud theme:current` confirms; `native-default` is the second bundled theme). Without an
   active theme the page renders with the CMS module's own `layouts/public.disyl`.
4. Open `/cms/weather?city=Manila` — the current-conditions detail card and the forecast grid are
   rendered through the entity-view pipeline and the active theme. `city` defaults to `London`.
5. Optional CLI check: `php ikabud capability:describe weather.current@1 --with-modules` and
   `php ikabud capability:call weather.current@1 '{"city":"Manila"}' --with-modules`.

The service calls wttr.in (no API key). If wttr.in is unreachable it returns mock data and the
`source` field shows `mock` instead of `wttr.in`. Stopping the service makes the page show the
contract's error state ("Weather service is temporarily unavailable."); after 3 failures on the
same capability/provider within the breaker window the circuit breaker opens for 30 s. Disabling
the `weather-service` module removes the provider instead (not a transport failure). See
`modules/weather-service/README.md` and
[docs/guide/08-weather-tutorial.md](docs/guide/08-weather-tutorial.md).

## Sign in (single-tenant install)

- Kernel: `/login`
- CMS: `/cms/login` — then the CMS admin at `/cms/admin` (content, media, menus, page builder)

## Documentation

- **[docs/README.md](docs/README.md)** — documentation map (start here)
- **Guided tour** — `docs/guide/`: [one request end to end](docs/guide/01-request-walkthrough.md),
  [kernel](docs/guide/02-kernel.md), [modules](docs/guide/03-modules.md),
  [capabilities](docs/guide/04-capabilities.md), [DiSyL](docs/guide/05-disyl.md),
  [entity views](docs/guide/06-entity-views.md), [ARK themes](docs/guide/07-ark-themes.md),
  [weather tutorial](docs/guide/08-weather-tutorial.md),
  [three developer exercises](docs/guide/09-exercises.md)
- `docs/kernel/installation.md` — full installation guide (manual setup, vhost, multi-tenancy)
- `docs/kernel/ARCHITECTURE.md` — kernel architecture
- `docs/kernel/module-development-guide.md` · `docs/kernel/module-quickstart.md` — build a module
- `docs/kernel/disyl-overview.md` · `docs/kernel/disyl-language-reference.md` — DiSyL
- `docs/cms/cms-module.md` · `docs/cms/cms-capability-map.md` — CMS guide and capability inventory
- `storage/cms-themes/ark/docs/` — the ARK theme handbook (manifest, tokens, slots, blocks, layouts)
- `docs/kernel/kernel-stable-contracts.md` — what counts as stable API

## Licence

Apache License 2.0 — see [LICENSE](LICENSE), the plain-language summary in
[LICENSING.md](LICENSING.md), and the trademark and third-party attributions in [NOTICE](NOTICE).
The Ikabud name, the Ikabud logo and the "Kernel OS"/"DiSyL" product names are not licensed for use
as trademarks.
