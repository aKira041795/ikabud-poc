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
| `database/`, `migrations/`, `control-migrations/` | Schema and migrations (kernel; module migrations live in `modules/*/database/migrations/`) |
| `docs/` | Kernel + CMS documentation (start with `docs/kernel/installation.md` and `docs/kernel/ARCHITECTURE.md`) |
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

### Install (local)

1. `composer install`
2. Point a web server's document root at `public/` (Apache, nginx, or
   `php -S 127.0.0.1:8000 -t public public/router.php`).
3. Open `http://<your-host>/lock.php` and run the same wizard (tick **Advanced options → Multi-Tenant
   Mode** if you will add tenant domains locally).
4. Delete `public/lock.php` after installation.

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
`weather.forecast@1` over the kernel's capability wire protocol. Start it with
`python3 modules/weather-service/service.py` (default `127.0.0.1:9002`) and enable the
`weather-service` module; see `modules/weather-service/README.md`.

## Sign in (single-tenant install)

- Kernel: `/login`
- CMS: `/cms/login` — then the CMS admin at `/cms/admin` (content, media, menus, page builder)

## Documentation

- `docs/kernel/installation.md` — full installation guide (manual setup, vhost, multi-tenancy)
- `docs/kernel/ARCHITECTURE.md` — kernel architecture
- `docs/kernel/module-quickstart.md` · `docs/kernel/module-development-guide.md` — build a module
- `docs/kernel/disyl-overview.md` · `docs/kernel/disyl-language-reference.md` — DiSyL
- `docs/cms/cms-module.md` — CMS current-state guide
- `docs/kernel/kernel-stable-contracts.md` — what counts as stable API

## Licence

Apache License 2.0 — see [LICENSE](LICENSE), the plain-language summary in
[LICENSING.md](LICENSING.md), and the trademark and third-party attributions in [NOTICE](NOTICE).
The Ikabud name, the Ikabud logo and the "Kernel OS"/"DiSyL" product names are not licensed for use
as trademarks.
