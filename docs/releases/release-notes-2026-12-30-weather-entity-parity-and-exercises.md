# Weather Entity Parity, Tutorial Corrections and Developer Exercises

> **Released:** 2026-12-30
> **Theme:** Address the chair's P1 findings on the weather demo (single source of view contracts,
> accurate tutorial, explicit ARK activation) and add the next step: three focused developer
> exercises plus an automated clean-install check.
> **Scope:** `modules/weather-service/`, `modules/cms/helpers/59-weather-entity.php`,
> `docs/guide/`, `docs/engineering/entity-source-parity-weather.md`, `tools/poc-export.sh`,
> `tools/poc-clean-install-check.php`, `tests/fixtures/auto_entity_caller_inventory.json`.

---

## 1. Chair P1 findings — state after this change

| Finding | Resolution |
|---|---|
| Weather example exposes architectural duplication (`59-weather-entity.php` re-declared views the manifest already declares) | **View contracts unified on the manifest.** CMS no longer registers weather views. Only the entity capability handlers remain in CMS, with a parity matrix recording why they cannot be removed yet (`docs/engineering/entity-source-parity-weather.md`). |
| Tutorial's first modification exercise could produce no visible change (`wind_kph` is not in forecast rows; `feels_like_c` already present) | Exercise replaced with a guaranteed-visible contract-evolution walkthrough: add a derived `range_c` in the provider + manifest contract and see it render. |
| "Every row carries a `source` field" was false for forecast rows | `service.py` now puts `source` in every forecast day row (live and mock), the manifest `card_grid`/`compact`/`list` views include `source` + its label, and the tutorial text is precise. |
| ARK activation not explicit; fresh-install default theme unverified | Tutorial now runs `php ikabud theme:activate ark` + `theme:current` before opening the page and explains the CMS default-layout fallback. The MIT `native-default` theme ships in the CMS POC so a second real theme exists. |

## 2. Weather view contracts — one owner

- `modules/cms/helpers/59-weather-entity.php` no longer registers any view contract. It contains
  only the `entity.list.weather@1` / `entity.get.weather@1` (+ legacy aliases) handlers that map
  entity-view payloads (`filters.city`, `id`, `limit`) onto the weather capabilities
  (`city`, `days`).
- `modules/weather-service/module.json` (`entity_sources.weather.views`) is the single source of
  truth: fields, `field_contracts` labels, `conditional_classes`, `style_model`, limits and
  states.
- `weather.current.*` view registrations removed — `EntityViewResolver::parseSource()` splits at
  the last dot, so those contracts were unreachable through `resolve()` / `resolveDetail()`
  (sources `weather.current` / `weather.forecast` resolve to entity type `weather` + qualifier).
- Measured before removal: the effective merged contracts already came from weather-service
  (registered after CMS); after removal the same contracts resolve from the manifest.
- Forecast contracts (`card_grid`, `compact`, `list`) now include `source` with label `Source`.

Why the remaining CMS handlers are not removed yet — parity gaps measured and recorded in
`docs/engineering/entity-source-parity-weather.md`: payload mapping (`filters.city`/`id` → `city`,
`limit` → `days`), schema `required: ["city"]`, caller identity (`cms` vs consuming caller),
entity authority (`entities.weather` is claimed by CMS), legacy capability ids, and the builder
page seed / browser spec that use `source: weather.current`. Proposed kernel payload mapping is
sketched there as the next contract.

## 3. Developer exercises + second theme

- `docs/guide/09-exercises.md` — three focused exercises with acceptance checks:
  1. build a Notes module with `make:module`, a table, a route, a page and its scaffold test;
  2. consume `weather.current@1` from a `notes.weather_brief@1` capability (optional dependency,
     caller context, bus only — no imports across modules);
  3. present the same weather entity in two themes (`ark` and `native-default`) and copy one into
     a custom theme.
- `storage/cms-themes/native-default/` (MIT, 22 files) added to the CMS POC export so exercise 3
  and `theme:deactivate` have a real second theme.
- `docs/README.md`, `docs/guide/07-ark-themes.md`, `docs/guide/08-weather-tutorial.md` and the POC
  READMEs updated for both themes and the exercises page.

## 4. Clean-install verification automation

- `tools/poc-clean-install-check.php` — copies an export to a temp dir, starts
  `php -S 127.0.0.1:<port> -t public public/router.php`, runs the real installer
  (`POST /lock.php step=install`) against a fresh database, asserts `storage/.installed`, `.env`,
  `/login` (200), `theme:validate/activate/current ark`, starts the Python weather service and
  asserts `/cms/weather?city=Manila` renders. It drops the database it created and removes the temp
  copy.
  - `--dry-run` (no database needed) verified: temp copy created, `php -S` started, `/lock.php`
    reachable, wizard markup rendered.
  - `--db-name=<empty db>` mode supports a db-scoped MySQL account (verified in MySQL 8 that
    `CREATE DATABASE IF NOT EXISTS` succeeds for an existing database with db-scoped grants).
  - Full DB-backed run needs credentials with CREATE DATABASE (or an empty database) — not
    available in the implementation environment, so it remains the one open verification item.

## 5. Verification

- `php ikabud entity:describe weather` → six views from the manifest, forecast views include
  `source`; `entity:describe weather.current` → no registered contracts.
- Live resolver probe against the running Python service (wttr.in reachable): forecast list
  returns 3 rows with `source: wttr.in`; detail resolves `Manila`; full template render produces
  the detail card, forecast cards, tone classes, `Source` labels and live values.
- Tests: `entity_source_capability_truth` 21, `disyl_entity_source_validation` 10,
  `entity_view_conditional_classes` 21, `entity_style_modeler` 39, `polyglot_weather` 17,
  `cms_weather_e2e` pass, `cms_builder_entity_list_source` 9,
  `auto_entity_caller_inventory` 36, `auto_entity_caller_identity` 107,
  `module_certification_service_module` 11, `module_certification_capability_truth` 10.
- `tests/fixtures/auto_entity_caller_inventory.json` regenerated — only evidence line numbers in
  `59-weather-entity.php` changed.
- `php tools/md-links-check.php <cms-export>` — 0 broken relative links after re-export.
