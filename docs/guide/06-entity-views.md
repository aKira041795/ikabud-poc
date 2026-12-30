# 06 — Entity Views

Entity views answer one question: **how does structured module data become a card, a table, a
detail view or a card grid — without the template knowing which module produced it?**

A module (or a service module) declares an **entity source**; templates ask for a **view** of that
source (`{ikb_entity_list source="weather.forecast" view="card_grid"}`); the kernel resolves the
view contract, calls the entity capability through the bus, and renders the rows with the
contract's fields, labels and conditional classes.

**Files:** `kernel/EntityContext/` (`EntityViewResolver`, `DefaultEntityRenderer`,
`CellRendererRegistry`, `ContextRegistry`), `kernel/DiSyL/ComponentRegistry.php`,
`src/helpers/module-routes.php`, `modules/*/module.json` (`entity_sources`),
`modules/*/helpers/views/*.disyl`.

## The pipeline

```
{ikb_entity_list source="weather.forecast" view="card_grid" limit="5"}
        │
        ▼
ComponentRegistry → ikb_entity_list component
        │
        ▼
EntityViewResolver::resolve(source, view)          parse "weather.forecast" → entity "weather", qualifier "forecast"
        │   view contract: fields, labels, classes, limit, empty/error state
        ▼
CapabilityBus::call('entity.list.weather@1', ['qualifier' => 'forecast', 'limit' => 5])
        │   provider → weather.current@1 / weather.forecast@1 → ServiceProxy → Python
        ▼
rows + contract → DefaultEntityRenderer::renderListFromResult() → HTML
```

Detail views use the same path with
`EntityViewResolver::resolveDetail($source, $entityId, $view)` and the
`entity.get.<type>@1` capability pair (`{ikb_entity_detail source="weather.current" id="{city}" view="detailed"}`).

## What a module declares

### 1. `entity_sources` in `module.json`

`modules/weather-service/module.json`:

```json
"entity_sources": {
    "weather": {
        "qualifiers": {
            "forecast": { "capability": "weather.forecast@1", "result_path": "forecast" },
            "current":  { "capability": "weather.current@1" }
        },
        "get_capability": "weather.current@1",
        "default_view": "card_grid",
        "views": {
            "detailed": {
                "fields": ["city", "temperature_c", "condition", "humidity", "wind_kph", "feels_like_c", "source"],
                "limit": 1,
                "empty_state": "No weather data.",
                "error_state": "Weather service is temporarily unavailable.",
                "field_contracts": {
                    "city": { "label": "City" },
                    "temperature_c": { "label": "Temperature (°C)" }
                },
                "conditional_classes": [
                    { "when": "temperature_c >= 38", "class": "weather-tone--hot" },
                    { "when": "temperature_c >= 18 && temperature_c < 30", "class": "weather-tone--mild" }
                ]
            },
            "card_grid": { "fields": ["date", "high_c", "low_c", "condition"], "limit": 5 }
        }
    }
}
```

- **`qualifiers`** map a `source` suffix (`weather.current`, `weather.forecast`) to the capability
  that supplies the rows and, optionally, the `result_path` inside the capability result
  (`forecast` is an array inside the service response).
- **`get_capability`** supplies a single-entity detail lookup.
- **`views`** are the view contracts — what `view="…"` selects.

When a module loads, `src/helpers/module-routes.php` reads `entity_sources`, registers each view
via `EntityViewResolver::registerView()`, and — **only if the `entity.list.<type>@1` capability is
not already registered** — registers a generic handler that forwards the qualifier's capability
call. That is why the weather service's two capabilities work through the standard entity
components without any module-specific code in the kernel.

### 2. The entity capability pair

The convention is two capabilities per entity type:

- `entity.list.<type>@1` — returns `['rows' => [...], 'total' => n]` (or a plain list)
- `entity.get.<type>@1` — returns one entity (detail)

They are ordinary capabilities on the bus — they can be provided by a module's
`*_capability_handlers()` map (CMS does this for `cms_post`, `cms_page`, `cms_media`, `cms_user`,
`cms_product` and the weather entity capabilities) or auto-generated from `entity_sources`. Because
they are bus capabilities, caller policy, provider priority and the rest of the capability rules
apply ([04-capabilities.md](04-capabilities.md)).

For weather:

- the **view contracts** are declared in `modules/weather-service/module.json`
  (`entity_sources.weather.views`) — fields, `field_contracts` labels, `conditional_classes`,
  `style_model`, limits and empty/error states. The manifest is the single source of truth; no PHP
  declares weather views.
- **`entity.list.weather@1` / `entity.get.weather@1`** are provided by CMS's capability handler map
  (`modules/cms/helpers/59-weather-entity.php`), which maps the entity-view payload
  (`filters.city`, `id`, `limit`) onto the weather capabilities (`city`, `days`). Because a provider
  is already registered, the kernel's `entity_sources` auto-generation keeps the manifest views but
  skips generating a second handler (`if (!app()->capabilities()->has($listCapId))`).
- `parseSource()` splits a source at its **last dot**: both `weather.current` and `weather.forecast`
  resolve to entity type `weather` with qualifier `current` / `forecast`. The qualifier selects the
  list route (`weather.forecast` → forecast rows, `weather.current` → current row), and the
  `weather` entity type carries the `detailed` view used by `{ikb_entity_detail}`.

### 3. DiSyL view contracts (CMS style)

Modules can also declare views as DiSyL contract files in `modules/<id>/helpers/views/*.disyl`,
loaded by `TemplateEngine::loadViewConfigs()`:

```disyl
{ikb_entity_view name="cms_post" view="card_grid"}
    {field name="title" role="title"}
    {field name="excerpt" role="subtitle"}
    {field name="featured_image" role="image"}
{/ikb_entity_view}
```

CMS ships contracts for `cms_post`, `cms_page`, `cms_media`, `cms_user`, `cms_product` in
`modules/cms/helpers/views/`. View contracts support field lists, semantic roles for cards
(`title`, `subtitle`, `image`), actions, conditional classes and detail fields — see
[cms-module.md](../cms/cms-module.md) and the existing files.

## What a view contract can say

| Key | Effect |
|---|---|
| `fields` | Ordered list of fields to display (`*` = every field) |
| `field_contracts` | Per-field presentation hints — `label` (table headers, detail labels), renderer, formatting |
| `role` | Semantic card roles (`title`, `subtitle`, `image`) for `card_grid` layout |
| `actions` | Row/record actions (URL templates with placeholders) |
| `conditional_classes` | `[{"when": "temperature_c >= 38", "class": "weather-tone--hot"}]` — evaluated per row |
| `style_model` | Optional brief (`field`, `intent`, `palette`, `sample_values`, `coverage`) from which thresholds can be generated; deterministic `conditional_classes` are the fallback |
| `limit`, `sort`, `sort_field`, `sort_direction` | Paging/ordering defaults (override per tag attribute) |
| `empty_state`, `error_state` | Text shown when there are no rows or the capability call fails |
| `exportable` | Whether the view can be exported |

The renderers live in `DefaultEntityRenderer` (`renderList()`, `renderListFromResult()`,
`renderDetail()`, `renderCell()`, `entityErrorState()`); cell types are resolved through
`CellRendererRegistry` (`app()->entityCellRenderers()`).

## Using a view in a template

```disyl
{* list view with a qualifier and an explicit limit *}
{ikb_entity_list source="weather.forecast" view="card_grid" limit="5" class="ikb-weather-forecast" /}

{* detail view for one record *}
{ikb_entity_detail source="weather.current" id="{city}" view="detailed" class="ikb-weather-detail" /}

{* CMS content — no qualifier means the default qualifier *}
{ikb_entity_list source="cms_post.recent" view="compact" limit="5" empty="No posts yet." /}
```

Attributes on the tag override the contract for that use (e.g. `limit`, `sort_field`). A view whose
capability fails renders the contract's `error_state` (the weather contract says
"Weather service is temporarily unavailable.").

## Adding a new entity view

1. **Decide the source name** `<type>` (use underscores, e.g. `weather`; the capability ids are
   `entity.list.weather@1` / `entity.get.weather@1`).
2. **Declare `entity_sources` in `module.json`** (qualifiers → capabilities, `views` with fields,
   `field_contracts`, `empty_state`, `error_state`) — the declarative route.
   *or* provide `entity.list.<type>@1` / `entity.get.<type>@1` handlers in your module's
   `*_capability_handlers()` map and register view contracts with `EntityViewResolver::registerView()`
   or `{ikb_entity_view}` files in `helpers/views/`.
3. **Return rows in the agreed shape** — `['rows' => [...], 'total' => n]` from list capabilities,
   one associative array from get capabilities.
4. **Use it in a template** with `{ikb_entity_list}` / `{ikb_entity_detail}`.
5. **Validate**:

   ```bash
   php ikabud disyl:list-sources        # the source is registered
   php ikabud entity:list               # the view contracts (needs an installed app)
   php ikabud entity:describe <source>  # one source's views + resolved context
   php ikabud disyl:inspect <template>  # variables/components/sources used by a template
   php ikabud disyl:lint <template>
   ```

6. Check `storage/logs/app.log` and `storage/logs/error.log` — the resolver logs contract/field
   mismatches.

## When NOT to use entity views

Entity views handle **single-source display**. Computed cross-entity metrics, multi-source
aggregations, tabs, charts and multi-field filter forms belong in the handler / composite DiSyL
template layer, with the handler passing aggregate data into the context.

The render **context** side — filters, query params, user/role and sort overrides that a template
passes into `ikb_entity_list` resolution — is documented in
[entity-context-system.md](../kernel/entity-context-system.md) and inspectable with
`php ikabud entity:context <source>`. That registry is a separate mechanism from the view
contracts above; both feed `EntityViewResolver::resolve()`.

## Next

- [DiSyL](05-disyl.md) — the components and expression language behind the tags.
- [ARK themes](07-ark-themes.md) — theme overrides for entity views (`entity-views/` fallbacks,
  `entity-view-map.json`).
- CMS reference: [cms/cms-module.md](../cms/cms-module.md),
  [cms/cms-capability-map.md](../cms/cms-capability-map.md).
