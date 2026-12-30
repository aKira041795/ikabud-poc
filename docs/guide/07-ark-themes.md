# 07 — ARK themes

## What ARK is

**ARK — Architectural Reference Kit** is the production reference theme and *executable theme
specification* for Kernel OS 6.1+. It is not only a look-and-feel you install; it is the canonical
example of what a theme is allowed and expected to do. The theme's own doctrine:

```
Theme presents.
Modules provide.
DiSyL declares.
Kernel OS governs.
```

ARK is licensed **MIT** and is shipped in both POC profiles at `storage/cms-themes/ark/`
(248 files, ~1.3 MB, no binaries, no secrets). The CMS POC also ships the MIT `native-default`
theme (`storage/cms-themes/native-default/`) as a second, much smaller theme — used by
[exercise 3](09-exercises.md#exercise-3--present-the-same-entity-in-two-themes) to show that
presentation changes independently of business data.

A theme may **not**:

- run SQL or read module tables;
- perform authorization or make permission decisions;
- own business workflows or state transitions;
- require a JavaScript framework;
- hard-depend on a specific module;
- resolve tenants or request context.

A theme **may**: declare tokens and variants, own layouts and templates, declare slots, provide
renderer registries / block definitions / entity-view fallbacks, and supply a customizer schema.

## How a theme fits the runtime

The CMS renders pages through the **active theme**. Activation writes the theme slug into the
tenant's CMS settings (`theme:current` reports it). Templates address the active theme through the
virtual alias `_cms_active_theme`:

```disyl
{extends "_cms_active_theme/layouts/public.disyl"}
```

When no theme is active, the kernel falls back to its default theme; themes are discovered from
`storage/cms-themes/<slug>/` by `ThemeManager` / `TemplateEngine` (see
[theme-owned customizer architecture](../kernel/theme-owned-customizer-architecture.md) for the
ownership split between theme and companion modules).

## Directory layout (`storage/cms-themes/ark/`)

```
storage/cms-themes/ark/
├── theme.manifest.json            # the contract: name, version, compat, slots, views, tokens, variants…
├── tokens.json                    # design tokens (colors, typography, spacing, radius, shadows)
├── slots.json                     # declared slots
├── block-registry.json            # which blocks ARK publishes
├── block-definitions/             # 13 JSON block definitions (hero, card grid, stats, …)
├── renderer-registry.json         # builder → template renderer map
├── entity-view-map.json           # entity type/view → theme template overrides
├── entity-views/                  # fallback entity renderers: default-card/table/detail/compact.disyl
├── page-composition.schema.json   # JSON schema for page composition
├── safety-policy.json             # what theme JS/CSS may do (audited by theme:validate)
├── customizer.schema.json         # customizer sections/fields owned by ARK
├── layouts/                       # public.disyl, public-print.disyl, public-email.disyl, admin-preview.disyl
├── templates/                     # regions/ (header, footer, sidebar) and page templates
├── admin/, public/                # surface-specific templates
├── style.css, script.js           # the only assets; JS is optional
├── src/ArkCustomizerProvider.php  # PHP class named by manifest customizer.provider
└── docs/                          # 12-chapter theme handbook (see below)
```

### `theme.manifest.json` — the fields that matter

| Field | ARK value / meaning |
|---|---|
| `name`, `version`, `label`, `description`, `author`, `license` | `ark`, `3.0.0`, `ARK Reference Theme`, `MIT` |
| `kernel_os_compat`, `disyl_compat` | minimum Kernel OS / DiSyL versions |
| `customizer_scope`, `customizer` | `native`; `owns: true`, schema file, provider class `Ikabud\Themes\Ark\ArkCustomizerProvider`, sections `header/footer/sidebar/colors/theme/typography` |
| `regions` | `header` → `templates/regions/header.disyl`, `footer` → …, `sidebar` → … |
| `capabilities.requires` / `.supports` | requires nothing; supports `cms.entity.list`, `cms.entity.detail`, `theme.token.apply@1`, `theme.elements@1` |
| `shell`, `supported_surfaces` | `layouts/public.disyl`; `public`, `print`, `email` |
| `supported_slots` | the 16 slots below |
| `fallback_views` | `card`, `table`, `detail`, `compact` → `entity-views/default-*.disyl` |
| `design_language`, `accessibility`, `browser_support` | Inter scale, oklch palette, Tailwind v3 grid, Font Awesome 6; semantic landmarks, skip link, focus, `reduced_motion`, `aria_current`, `aria_sort`, 4.5:1 contrast |
| `required_assets`, `optional_assets`, `performance_budget` | `style.css` required; `script.js` optional; 80 KB CSS / 20 KB JS budget |
| `component_variants` | class maps for `ikb_panel`, `ikb_button`, `ikb_badge` (`tone`, `spacing`, `radius`, `variant`, `size`) |
| `theme`, `layout` | token defaults (colors, typography, spacing, radius, shadows) and layout metrics (`max_width: 1280px`, sticky 64 px header, sidebar width) |

`theme:validate` checks all of this — compat strings, manifest references, asset budget, safety
policy, anti-patterns — and **exits non-zero on errors**.

### Tokens

`tokens.json` holds the raw design tokens; the manifest `theme` block holds the same defaults in
the shape the runtime injects as CSS custom properties. Tokens are consumed by `style.css` via
`var(--…, fallback)` so a theme without the token file still renders. A companion **Theme Studio**
module can edit tokens and presets at runtime; ARK works fully without it.

### Slots (`supported_slots` — 16)

```
site.before · header.before · header.main · header.after
hero · breadcrumbs · content.before · content · content.after
sidebar.primary · sidebar.secondary
footer.before · footer.main · footer.after · site.after
notifications
```

A layout or template declares where content goes:

```disyl
{ikb_slot name="content.before"}
{block name="content"}{/block}
{ikb_slot name="content.after"}
```

Modules contribute into a slot through the SlotRegistry / CMS slot contribution path documented in
[theme-owned customizer architecture](../kernel/theme-owned-customizer-architecture.md). A layout
without the slot renders nothing there — the manifest's `supported_slots` must match the layout.

### Entity views and fallbacks

`entity-views/` holds the four generic fallback renderers (`default-card`, `default-table`,
`default-detail`, `default-compact`). `fallback_views` in the manifest maps view names to those
files; `entity-view-map.json` maps specific entity types/views to theme templates when the theme
wants to override a module's contract. A module's own view contract
([06-entity-views.md](06-entity-views.md)) wins; ARK's fallback only renders when no specific
template exists.

### Blocks and renderers

`block-definitions/*.json` describe builder blocks (13 files), `block-registry.json` is the index,
`renderer-registry.json` maps each block/renderer to the DiSyL template that renders it, and
`page-composition.schema.json` validates page compositions. Some block definitions target modules
that are **not part of the POC** (e.g. ecommerce storefront blocks) — those definitions are inert
until the corresponding module is installed; the CMS builder lists only blocks whose modules and
capabilities are present. `safety-policy.json` states what theme assets may do and is checked by
`theme:validate`.

### Theme components used by CMS

CMS registers five ARK presentation components in `modules/cms/helpers/81-ark-components.php`
(`ark_card_grid`, `ark_hero`, `ark_stats`, `ark_stat`, `ark_section_heading`) through the DiSyL
component registry. They are DiSyL components, so they work wherever the template engine runs —
no JS required.

## Working with themes (CLI)

```bash
php ikabud theme:list                    # installed themes (ark, default, …)
php ikabud theme:validate ark            # manifest, tokens, templates, assets, anti-patterns
php ikabud theme:validate --all
php ikabud theme:inspect ark             # layouts, slots, components, assets summary
php ikabud theme:activate ark            # set ARK as the active CMS public theme for this tenant
php ikabud theme:current                 # show the active theme
php ikabud theme:deactivate              # reset to native-default (when installed) or the CMS default layout
```

Run these against the installed tenant environment (see
[installation](../kernel/installation.md)); a fresh checkout has no database bound until
provisioned.

## Building your own theme on ARK

1. Copy `storage/cms-themes/ark` to `storage/cms-themes/<your-theme>`.
2. Edit `theme.manifest.json`: change `name`, `label`, `description`, `author`, `license`; keep or
   update `kernel_os_compat` / `disyl_compat`.
3. Change tokens in `tokens.json` / manifest `theme`, classes in `style.css`, and layouts in
   `layouts/`. Keep `supported_slots` honest with the layouts.
4. Remove any `entity-views/` fallback or `block-definitions/` you do not want to ship.
5. Validate and activate:

   ```bash
   php ikabud theme:validate <your-theme>
   php ikabud theme:inspect <your-theme>
   php ikabud theme:activate <your-theme>
   ```

6. Check both logs (`storage/logs/app.log`, `storage/logs/error.log`) after browsing a page; the
   template engine logs unresolved `{extends}` targets and missing slots.

## The ARK handbook

ARK ships its own 12-chapter documentation inside the theme:

| File | Topic |
|---|---|
| [README.md](../../storage/cms-themes/ark/docs/README.md) | doctrine, what ARK demonstrates, non-goals |
| [01-quickstart.md](../../storage/cms-themes/ark/docs/01-quickstart.md) | activate, inspect, first override |
| [02-manifest.md](../../storage/cms-themes/ark/docs/02-manifest.md) | every manifest field |
| [03-tokens.md](../../storage/cms-themes/ark/docs/03-tokens.md) | tokens → CSS custom properties |
| [04-entity-views.md](../../storage/cms-themes/ark/docs/04-entity-views.md) | fallbacks, `entity-view-map.json` |
| [05-blocks.md](../../storage/cms-themes/ark/docs/05-blocks.md) | block definitions and renderers |
| [06-variants.md](../../storage/cms-themes/ark/docs/06-variants.md) | component variant class maps |
| [07-customizer.md](../../storage/cms-themes/ark/docs/07-customizer.md) | `customizer.schema.json` + provider |
| [08-components.md](../../storage/cms-themes/ark/docs/08-components.md) | the `ark_*` components |
| [09-layouts.md](../../storage/cms-themes/ark/docs/09-layouts.md) | layouts, slots, regions |
| [10-multi-surface.md](../../storage/cms-themes/ark/docs/10-multi-surface.md) | print and email surfaces |
| [11-macros.md](../../storage/cms-themes/ark/docs/11-macros.md) | ARK's DiSyL macros |
| [12-deployment.md](../../storage/cms-themes/ark/docs/12-deployment.md) | shipping a theme |

Deeper design notes for maintainers live in
[ark-renderer-contract.md](../themes/ark-renderer-contract.md),
[ark-safety-policy.md](../themes/ark-safety-policy.md) and
[theme-owned-customizer-architecture.md](../kernel/theme-owned-customizer-architecture.md).

## Next

- [08-weather-tutorial.md](08-weather-tutorial.md) — see the whole stack work end to end.
- [cms-theme-design-architecture.md](../cms/cms-theme-design-architecture.md) — the CMS design
  decisions behind themes.
