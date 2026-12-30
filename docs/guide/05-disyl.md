# 05 — DiSyL

**DiSyL** (Declarative Ikabud Syntax Language) is the kernel's template language and rendering
runtime. A PHP handler prepares data and calls `app()->render($template, $context)`; the DiSyL
template declares what the HTML looks like, including governed components such as
`{ikb_entity_list}` that render structured data through the entity-view pipeline.

**Engine:** `kernel/DiSyL/` (`TemplateEngine`, `Compiler/`, `v4/Parser.php`, `ComponentRegistry`).
**Runtime version:** 4.8 (`DISYL_VERSION` in `kernel/DiSyL/Version.php`).

## Where templates live

| Location | Used for |
|---|---|
| `templates/pages/`, `templates/layouts/`, `templates/partials/` | Kernel pages (login, workspaces, admin, error pages) and layouts |
| `templates/modules/<module-id>/…` | A module's own templates (mirrors the module path when nested) |
| `storage/cms-themes/<slug>/…` | Theme templates (layouts, public pages, entity views, blocks) — see [ARK](07-ark-themes.md) |
| `modules/<id>/helpers/views/*.disyl` | Entity-view contracts (`{ikb_entity_view}` declarations) |

The CMS exposes the active theme under the template alias `_cms_active_theme`, so a CMS template
extends the theme layout with `{extends "_cms_active_theme/layouts/public.disyl"}` (see the weather
template below).

## PHP → template: how data arrives

```php
// modules/cms/handlers/79-weather-public.php
function cmsPublicWeather(array $params = []): void
{
    $city = trim((string)($_GET['city'] ?? 'London')) ?: 'London';

    echo app()->render('modules/cms/public/weather-public.disyl', [
        'page_title' => 'Weather for ' . $city . ' — Polyglot Demo',
        'city' => $city,
    ]);
}
```

Every key of the context array becomes a template variable. The template (`templates/modules/cms/public/weather-public.disyl`,
trimmed):

```disyl
{extends "_cms_active_theme/layouts/public.disyl"}

{block content}
<h1>Weather for {city}</h1>

{ikb_entity_detail source="weather.current" id="{city}" view="detailed" class="ikb-weather-detail" /}

{ikb_entity_list source="weather.forecast" view="card_grid" limit="5" class="ikb-weather-forecast" /}
{/block}
```

The two `ikb_*` components are where DiSyL meets the capability bus: they resolve an entity source
and view, call the entity capability and render the returned rows — see
[entity views](06-entity-views.md).

## Language essentials

```disyl
{* DiSyL comment: stripped from the output *}
{!-- HTML comment: appears in the page source --}
{# Twig-style comment: stripped from the output #}

{page_title}                     {* variables are bare — no $ prefix *}
{page.title}                     {* dot notation for nested arrays/objects *}
{name | upper}                   {* filters chain with the pipe *}
{content | raw}                  {* bypass HTML escaping — trusted content only *}

{if user.role == "admin"}
    <p>Admin</p>
{elseif user.role == "editor"}
    <p>Editor</p>
{else}
    <p>Other</p>
{/if}

{foreach notes as note}
    <li>{note.title}</li>
{/foreach}

{set total = price * quantity}

{extends "layouts/app.disyl"}
{block content} … {/block}
{include "partials/card.disyl" title=card.title}
{slot name="header"}
```

- **Escaping** — `{variable}` output is HTML-escaped by default. `|raw` bypasses escaping and is
  logged in strict mode (`DISYL_STRICT_MODE`). Only use it for trusted, already-sanitised content.
- **Arithmetic + filters** — `{a + b | filter}` applies the filter to `b` only; parenthesize:
  `{(a + b) | filter}`. The `{math equation="(a + b) | round:2"}` tag follows the same binding rule.
- **Loops** — `{foreach items as item}`, `{foreach items as key => item}`, `{for i in range(1, n)}`,
  `{for item in items}`.
- **Typed assignment (4.8)** — `{set name: string = "Alice"}`, `{set count: int = 42}`. Type-mismatch
  validation is opt-in (strict typed-assignment mode) and honours both interpreted and compiled
  runtimes.
- **Macros** — user-defined `{macro}` blocks (4.7); see the language reference.
- **Script/style blocks** — inside `<script>` / `<style>`, use DiSyL interpolation forms the engine
  recognises (`{var}`, `{var ?? 0}`); see the language reference before putting braces of your own
  in inline JS.

The complete list of filters, tags, security rules and error-recovery behaviour is
[disyl-language-reference.md](../kernel/disyl-language-reference.md).

## Components

Governed components are written as self-closing (or block) tags with attributes:

```disyl
{ikb_entity_list source="cms_post.recent" view="compact" limit="5" /}
{ikb_entity_detail source="cms_page" id="{page_id}" view="detailed" /}
{ikb_slot name="content.after"}
```

- **Built-in governed `ikb_*` components** are registered in `kernel/DiSyL/ComponentRegistry.php`
  (entity list/detail, panel, button, badge, slot, …). They carry contracts and validation; the
  entity components delegate to the entity-view pipeline.
- **Custom components** can be registered with
  `app()->templates()->registerComponent('name', function (array $attrs, string $body): string { … })`.
  ARK registers its own presentation components this way — `ark_card_grid`, `ark_hero` and others in
  `modules/cms/helpers/81-ark-components.php` ("Theme presents. Modules provide. DiSyL declares.").
- Component internals and framework bridges (Alpine.js / HTMX): see
  [disyl-component-system.md](../kernel/disyl-component-system.md).

## Compiled vs interpreted

- `DISYL_COMPILED_MODE=true` (default outside development) compiles templates to PHP via
  `kernel/DiSyL/Compiler/`; `false` uses the interpreted renderer. Both paths are kept in parity by
  the conformance suite (full distribution).
- Compiled templates live under `storage/cache`; clear with `php ikabud cache:clear --disyl-only`.
  Recompilation follows template mtime (and ancestor layout mtimes for `{extends}`).
- Strict mode (`DISYL_STRICT_MODE`) warns on undefined variables and logs raw-filter usage.

## Tooling

```bash
php ikabud disyl:lint                     # lint every template
php ikabud disyl:lint path/to/file.disyl  # lint one template
php ikabud disyl:lint --verbose
php ikabud disyl:parse path/to/file.disyl # print the v4 AST (--json)
php ikabud disyl:describe [--json]        # filters, components, constructs available
php ikabud disyl:describe-template <file> # who renders a template, from where
php ikabud disyl:inspect <file>           # variables, components, sources used
php ikabud disyl:list-sources             # entity sources available to entity components
php ikabud cache:clear --disyl-only       # clear compiled template cache
```

## Versions

- **Runtime reference:** [disyl-language-reference.md](../kernel/disyl-language-reference.md)
  documents **DiSyL 4.8** — the version the engine declares.
- **Grammar baseline:** [disyl-grammar-v4.7.md](../disyl/disyl-grammar-v4.7.md) and
  [disyl-grammar-v4.7.ebnf](../disyl/disyl-grammar-v4.7.ebnf) describe the **4.7 grammar**, which
  4.8 extends (notably typed `{set}` assignment and the conformance inventory). If the two appear
  to disagree, the language reference describes the 4.8 runtime.
- Historical design spec: [disyl-implementation-spec.md](../cms/disyl-implementation-spec.md)
  (4.7 baseline).

## Common pitfalls

- `{$name}` renders as literal text — DiSyL variables have **no `$`**.
- Filters bind tight: `{a + b | round}` filters `b`; write `{(a + b) | round}`.
- `|raw` on user content is an injection risk; render escaped values instead.
- Editing a layout (not just the child template) and seeing stale HTML — compiled cache tracks
  ancestor mtimes, but `php ikabud cache:clear --disyl-only` is the guaranteed reset.
- Template variables that are not passed by the handler render empty; use
  `php ikabud disyl:inspect <file>` or strict mode to catch them.

## Next

- [Entity views](06-entity-views.md) — how `{ikb_entity_list}` / `{ikb_entity_detail}` work.
- [ARK themes](07-ark-themes.md) — theme layouts, blocks and slots.
- Deeper DiSyL: [disyl-overview.md](../kernel/disyl-overview.md),
  [disyl-component-system.md](../kernel/disyl-component-system.md),
  [disyl-hydration-system.md](../kernel/disyl-hydration-system.md),
  [disyl-reactive-system.md](../kernel/disyl-reactive-system.md),
  [disyl-development-workflow.md](../kernel/disyl-development-workflow.md),
  [disyl/quickstart.md](../disyl/quickstart.md).
