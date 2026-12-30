# DiSyL 4.8 — Language Reference

> **Version:** 4.8.0 | **Engine:** TemplateEngine | **Parser:** v4 | **Compiler:** v8  
> **Last updated:** 2026-08-23  
> **Note:** Typed `{set}` assignment syntax (`{set name: string = ...}`) is active in the 4.8 runtime. Runtime type-mismatch validation is opt-in via strict typed-assignment mode (default off); interpreted and compiled runtimes both honor it.

---

## Quick Start

```disyl
{extends "layouts/main.disyl"}

{block body}
    {set title = "Welcome"}
    <h1>{title|upper}</h1>
    <p>Hello, {user.name|default:"Guest"}!</p>

    {ikb_entity_list source="cms_post.recent" view="card_grid" limit="6" /}
{/block}
```

---

## 1. Variables & Expressions

### Output

```
{variable}
{user.name}           — nested property access
{user.getName()}      — function call
{json_encode(data)}   — JSON-encode (JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
{json_decode(data).key} — JSON-decode to assoc array + dot-path access
```

### Assignment `{set}`

```
{set x = 42}
{set name = "Alice"}
{set total = price * quantity}
{set active = count > 0}
```

### Typed Assignment (v4.8)

```
{set name: string = "Alice"}
{set count: int = 42}
{set price: float = 9.99}
{set active: bool = true}
{set data: json = payload}
{set published_at: datetime = now}
```

Typed `{set}` is additive. In the default runtime, the annotation is preserved for authoring clarity but assignment behaves the same as untyped `{set}`.

To opt into runtime mismatch validation, enable strict typed assignment before rendering:

```php
$engine = new TemplateEngine($templateDir, $cacheDir, true, true);
// or:
$engine->enableStrictTypes(true);
```

When strict typed assignment is enabled, the interpreted and compiled runtimes validate the assigned PHP value against the declared type and emit a visible marker plus `write_log()` entry on mismatch. Strict typed assignment remains default **OFF** in production; the 2026-12-17 production census, mismatch taxonomy and rollout decision are recorded in [6.4 D3 strict typed-assignment rollout](6.4-d3-strict-typed-assignment-rollout.md).

### Runtime Type Validation Vocabulary

| Type | Accepted PHP values |
|------|----------------------|
| `string` | `string` |
| `int` | `int` |
| `float` | `float` |
| `bool` | `bool` |
| `array` | `array` |
| `json` | JSON-serializable value accepted by the runtime checker |
| `date` | Date-compatible value accepted by the runtime checker |
| `datetime` | Datetime-compatible value accepted by the runtime checker |
| `reference` | Reference-compatible scalar/object id accepted by the runtime checker |

### Arithmetic

```
{a + b}    {price * quantity}    {(a + b) * c}
{a / b}    {count % 2}           {total - discount}
```

### Ternary

```
{active ? "Yes" : "No"}
{count > 0 ? count : "none"}
{user.role == "admin" ? "Administrator" : user.role}
```

### Debug (✅ v4.7)

```
{debug myVar}     — pretty-prints any value with type info
{debug user}      — arrays as formatted JSON
```

### JSON Function Calls — `json_encode` / `json_decode` (✅ 2026-08-05)

The DiSyL engine now supports JSON serialization and parsing as **function calls**
(in addition to the existing `|json` filter). Registered in
`kernel/DiSyL/v4/FunctionRegistry.php`:

```
{json_encode(data)}         — JSON-encode to a string
{json_decode(data)}         — JSON-decode into an associative array
{json_decode(data).key}     — dot-path access into the decoded array
```

Behavior:

- **`json_encode`** mirrors `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, so
  slashes and non-ASCII characters are not escaped — output stays stable with the
  `|json` filter.
- **Use `{json_encode(data)|raw}` in JS/attribute contexts** (Alpine `x-data`,
  `<script>` blocks, `data-*` attributes) so the JSON string is not HTML-escaped
  into entities.
- **`json_decode`** returns an associative array; dot-path access like
  `{json_decode(payload).user_id}` resolves a nested key directly via
  `kernel/DiSyL/ExpressionEvaluator.php`.

Example:

```disyl
{set payload_json = '{"user_id":42,"role":"admin"}'}
{json_decode(payload_json).user_id}   → 42

{set payload = data}                  ← data is an array/object in the render context
{json_encode(payload)|raw}            → {"user_id":42,"role":"admin"}
```

> `json_encode` expects a **data structure** (array/object), not a JSON string.
> Passing the JSON string `payload_json` to `json_encode` would escape it into
> `"{\"user_id\":42,...}"`. Use separate variables for decode vs. encode.

### Entity View Field Reflection — `keyof` (✅ v4.7)

Resolves to the field name list of a registered entity view contract at runtime.
Works wherever an expression is expected — direct output, filters, `{for}` loops.

```
{keyof employee_profile}
  → ["first_name","last_name","email","phone","department"]

{keyof employee_profile.detailed}
  → ["first_name","last_name","...","salary","start_date"]

{keyof employee_profile | json}
  → same as default (JSON array)

{keyof employee_profile | join:", "}
  → first_name, last_name, email, phone, department

{for field in keyof employee_profile.detailed}
  <span>{field}</span>
{/for}
```

If the entity type or view is not found, returns `[]` (empty array).
Wildcard field contracts (`fields: '*'`) return `[]` — field list is unknown.

---

## 2. Filters

### Syntax

```
{var|filter}                  — no arguments
{var|filter:arg}              — positional argument
{var|filter:arg1:arg2}        — multiple positional
{var|filter:key="value"}      — named argument (✅ v4.7 — partial)
{var|upper|truncate:10}       — chained
```

### Built-in Filters

| Filter | Arguments | Description |
|--------|-----------|-------------|
| `upper` | — | Uppercase |
| `lower` | — | Lowercase |
| `capitalize` | — | First letter uppercase |
| `title` | — | Title Case (underscores → spaces) |
| `trim` | — | Trim whitespace |
| `truncate` | `length` or `5` | Truncate with `...` |
| `nl2br` | — | Newlines → `<br>` |
| `raw` | — | Skip HTML escaping |
| `esc_html` | — | HTML-escape |
| `esc_attr` | — | Attribute-safe escape |
| `esc_url` | — | URL sanitize |
| `esc_js` | — | JavaScript string escape |
| `json` | — | JSON encode |
| `json_attr` | — | JSON + HTML-escape (for `x-data`) |
| `date` | `format` or `"Y-m-d"` | Format date |
| `default` | fallback value | Default if null/empty |
| `count` | — | Count array elements |
| `join` | separator | Join array |
| `first` | — | First element/char |
| `last` | — | Last element |
| `number_format` | decimals | Format number |
| `keys` | — | Array keys |
| `values` | — | Array values |
| `filter` / `where` | predicate | Declarative predicate mini-syntax `item=>item.field=='x'` (not a closure) |
| `sum` | optional field path | Sum numeric items or a field path per item |

### Functions

Registered template functions are whitelisted in `FunctionRegistry` and published
with signatures by `php ikabud disyl:describe --json` (`functionContracts`).
Useful additions for repeated presentation logic:

```disyl
{in_array(role, ["admin", "cashier"]) ? "allowed" : "denied"}
{lookup(["draft" => "neutral", "paid" => "success"], status, "neutral")}
```

The `item=>item.field=='x'` token accepted by `|filter:` / `|where:` is a
deterministic predicate mini-syntax evaluated by `FilterRegistry`; it is **not**
a language-level closure (`fn(` remains prohibited).

### Named Arguments (✅ v4.7 — partial; named arg parsing exists, full test coverage pending)

```
{created_at|date:format="M d, Y"}
{description|truncate:length=100}
```

---

## 3. Control Structures

### `{if}` / `{elseif}` / `{else}`

```disyl
{if user.role == "admin"}
    <span>Admin Panel</span>
{elseif user.role == "editor"}
    <span>Editor Tools</span>
{else}
    <span>Welcome, {user.name}</span>
{/if}
```

### `{for}` / `{empty}`

```disyl
{for item in items}
    <li>{item.name}</li>
{empty}
    <li>No items found.</li>
{/for}
```

### `{foreach}`

```disyl
{foreach users as user}
    <div>{user.name} — {user.email}</div>
{/foreach}

{foreach users as id => user}
    <div>#{id}: {user.name}</div>
{/foreach}
```

### `{match}` / `{when}` / `{else}` (✅ v4.7)

```disyl
{match order.status}
    {when "paid"}<span class="green">Paid</span>{/when}
    {when "pending"}<span class="amber">Pending</span>{/when}
    {when "cancelled", "refunded"}<span class="red">Closed</span>{/when}
    {when "paid" guard order.amount > 1000}<span>High Value!</span>{/when}
    {when _}<span>Unknown</span>{/when}
    {else}<span>No status</span>{/else}
{/match}
```

### `{await}` / `{then}` / `{loading}` / `{catch}` (✅ v4.7)

```disyl
{await userData}
    {then}{value.name} is ready!{/then}
    {loading}<span>Loading user...</span>{/loading}
    {catch let=e}<span class="error">Error: {e}</span>{/catch}
{/await}
```

---

## 4. Templates & Inheritance

### `{extends}`

```disyl
{extends "layouts/admin.disyl"}
```

### `{block}`

```disyl
{block sidebar}
    <nav>Custom sidebar content</nav>
{/block}
```

### `{include}`

```disyl
{include "partials/header.disyl"}
{include "partials/card.disyl" title="Hello" subtitle=_subtitle|default:''}
{include "partials/metrics.disyl" metrics=[['label' => 'Total', 'value' => '₱10.00', 'when' => true]]}
```

Include props accept the full expression surface, including arrays and
associative maps (`['key' => value]`), comparisons, and ternaries. `{if}`
control tags inside an include prop are not supported; compute a value with a
ternary and a structured `when`/filter instead. Component contracts declare
the accepted props, required props, and their types (see §5.1).

### `{slot}`

```disyl
{slot name="head"}
    <meta name="description" content="...">
{/slot}
```

A slot directive requires an explicit name (`{slot name="head"}` or
`{slot head}`). A bare `{slot}` is an ordinary variable reference — loop
variables named `slot` render normally. Slot content is supplied through the
render context's `__slots` map (`['__slots' => ['head' => '<meta ...>']]`);
when absent, the block body is rendered as the default, and a self-closing
slot renders empty.

---

## 5. Components (`ikb_*`)

### 5.1 Component Contracts

Reusable partials/components declare machine-readable contracts as comment
directives in their own `.disyl` file:

```disyl
{# @component project-audit-ledger/components/pal_status_badge #}
{# @prop _sb_status: string #}
{# @prop _sb_label: string? #}
{# @slot header required #}
```

- `@prop name: type` — required prop.
- `@prop name: type?` or `@prop name: type = default` — optional; `required` /
  `optional` may be stated explicitly.
- Types: `string`, `number`, `int`, `float`, `bool`, `array`, `map`,
  `object`, `any` (a leading/trailing `?` marks nullability).
- `@slot name [required]` — declares a named slot.

ARK Workbench profile contracts in
`storage/application-profiles/*/contracts/*.contract.json` are loaded into the
same registry. `php ikabud disyl:describe --json` publishes `componentContracts`
and `governedComponentContracts`; `php ikabud disyl:lint` enforces include prop
existence/requiredness/literal types, slot names, macro arity and typed macro
arguments, plus governed `ikb_*` attribute allowlists and required attributes.

### Data

| Component | Description |
|-----------|-------------|
| `ikb_entity_list` | Governed entity list from source/view |
| `ikb_entity_detail` | Single entity detail view |
| `ikb_stat_card` | Statistic display card |
| `ikb_timeline` | Timeline list |
| `ikb_audit_log` | Audit log display |
| `ikb_table` | Raw table |
| `ikb_badge` | Badge/pill |

### Layout

| Component | Description |
|-----------|-------------|
| `ikb_section` | Page section |
| `ikb_container` | Centered container |
| `ikb_grid` | CSS grid |
| `ikb_card` | Card component |
| `ikb_panel` | Panel with header |
| `ikb_modal` | Modal dialog |
| `ikb_drawer` | Slide-out drawer |
| `ikb_alert` | Alert banner |
| `ikb_spinner` | Loading spinner |

### Form

| Component | Description |
|-----------|-------------|
| `ikb_form` | Form wrapper with CSRF |
| `ikb_input` | Input field |
| `ikb_textarea` | Textarea |
| `ikb_select` | Select dropdown |

### Interactive

| Component | Description |
|-----------|-------------|
| `ikb_button` | Button |
| `ikb_link` | Link |
| `ikb_export_button` | Governed export |
| `ikb_confirm_action` | Confirm dialog |

### Content

| Component | Description |
|-----------|-------------|
| `ikb_text` | Text block |
| `ikb_image` | Image |
| `ikb_icon` | Icon |

### Report

| Component | Description |
|-----------|-------------|
| `ikb_report` | Report container |
| `ikb_signature_block` | Signature block |

### AI

| Component | Description |
|-----------|-------------|
| `ikb_ai_summary` | AI-generated summary |
| `ikb_ai_assist` | AI writing assistant |

---

## 6. Entity Views

### View Contract Registration

Entity views are declared in DiSyL config files (`.disyl` under `helpers/views/`) using `{ikb_entity_view}`:

```disyl
{ikb_entity_view name="employee_profile" view="table"}
    {field name="first_name" type="string" renderer="text"}
    {field name="last_name"  type="string" renderer="text"}
    {field name="salary_type" type="enum" renderer="badge:{hourly|Daily}"}
    {field name="employment_status" type="enum" renderer="badge:{regular|Regular|green}"}
    {action name="view" url="/admin/wage/employees/{id}/view"}
    {action name="edit" url="/admin/wage/employees/{id}"}
{/ikb_entity_view}
```

Loaded via:
```php
\Ikabud\Kernel\DiSyL\TemplateEngine::loadViewConfigs(__DIR__ . '/views');
```

**Config loading errors** (parse failures, missing `name` attributes, invalid renderers) now throw `RuntimeException` with per-file details. Retrieve per-file results via `TemplateEngine::getLastLoadErrors()`. Previously silent parse failures are surfaced as errors in the log.

### Semantic Roles (✅ v4.7)

Fields can declare semantic roles for card_grid layout positioning:

```disyl
{ikb_entity_view name="cms_post" view="card_grid"}
    {field name="title"   type="string" role="title"}
    {field name="excerpt" type="string" role="subtitle"}
    {field name="image"   type="string" role="image"}
    {action name="view" url="{base_url}/cms/blog/{slug}"}
{/ikb_entity_view}
```

Supported roles: `title`, `subtitle`, `image`, `body`, `description`.

### View Contract Validation (✅ v4.7)

At registration time, every `{ikb_entity_view}` is validated for:
- **Duplicate field names** — two `{field name="same"}` declarations
- **Duplicate role values** — two fields with `role="title"`
- **Action URL placeholder mismatches** — `{id}` or `{slug}` in action URLs not matching any declared field

### Unknown Component Suggestion (✅ v4.7)

When a misspelled governed component is used (e.g., `{ikb_botton}` instead of `{ikb_button}`), the engine now suggests the closest match via Levenshtein distance:

```
Unknown component 'ikb_botton' — not registered. Did you mean 'ikb_button'?
```

### `ikb_entity_list`

```disyl
{ikb_entity_list 
    source="employee_profile.all" 
    view="table" 
    use="tailwind"
    limit="25"
    empty="No employees yet."
    actions="view,edit,delete"
    search="true"
    search-placeholder="Filter employees..."
    row-click="/admin/employees/{id}"
    row-click-target="_blank"
    header="#employeeFilters"
    bulk-actions="delete,export"
    bulk-action-url="/admin/employees/bulk"
    action-roles='{"delete":"admin","approve":["admin","supervisor"]}'
    auth-role="admin"
/}
```

| Attribute | Type | Description |
|-----------|------|-------------|
| `source` | string* | Entity source (e.g. `office_location`) |
| `view` | string | `compact`, `table`, `card_grid`, `detailed` |
| `use` | string | CSS framework: `tailwind`, `bootstrap`, `legacy` |
| `limit` | int | Max rows |
| `empty` | string | Empty state message |
| `actions` | string | Comma-separated: `view,edit,delete,approve` |
| `header` | string | HTML or `#blockName` above list |
| `search` | bool | Enable client-side filter (✅ v4.7) |
| `search-placeholder` | string | Search input placeholder (✅ v4.7) |
| `row-click` | string | URL pattern `{id}` substitution (✅ v4.7) |
| `row-click-target` | string | `_blank` etc. (✅ v4.7) |
| `bulk-actions` | string | Comma-separated bulk ops (✅ v4.7) |
| `bulk-action-url` | string | POST endpoint (✅ v4.7) |
| `auth-role` | string | Override role for visibility (✅ v4.7) |
| `action-roles` | JSON | Action → role map (✅ v4.7) |
| `class` | string | Additional CSS classes |
| `filter` | string | Comma-separated `key=value` pairs, `{var.path}` resolved from context |

### `ikb_entity_detail`

```disyl
{ikb_entity_detail 
    source="employee_profile" 
    id="{employeeId}" 
    view="detailed"
    fields="name,email,role,status"
/}
```

### Custom Row Rendering

```disyl
{ikb_entity_list source="employees" view="compact"}
    <div class="custom-row">
        <strong>{this.name}</strong> — {this.role}
    </div>
{/ikb_entity_list}
```

### Cell Renderers

Configured in `EntityViewResolver::builtinDefaults()`:

```
renderers: {
    "status": "badge:{\"active\":\"Active|green\",\"inactive\":\"Inactive|gray\"}",
    "amount": "money:2",
    "created_at": "datetime:date",
    "is_verified": "boolean"
}
```

---

## 7. User-Defined Macros (✅ v4.7)

### Definition

```disyl
{macro input(name: string, type: string = "text", label: string = "")}
    <div class="form-group">
        {if label}<label for="{name}">{label}</label>{/if}
        <input type="{type}" name="{name}" id="{name}"
               class="form-control" />
    </div>
{/macro}
```

Parameter type annotations are optional. When present, `disyl:lint` checks
call arity and literal argument types against the macro signature.

Expressions inside arrays, maps, include props and component props also
support associative literals (`['label' => 'Total']`) and inline ternaries
(`condition ? 'yes' : 'no'`).

### Calling

```disyl
{call input("email", "email", "Email Address")}
{call input("search")}                    — uses defaults
{call input("age", "number", "Age")}
```

### No-Arguments

```disyl
{macro footer()}
    <footer>&copy; 2026 My Company</footer>
{/macro}

{call footer}
```

---

## 8. Raw Blocks & Comments

### Comments

```
{!-- HTML comment: visible in output --}
{* DiSyL comment: stripped from output *}
{# Twig-style: stripped from output #}
```

### Raw Blocks

```
{verbatim}
    {if this}will NOT be processed{/if}
{/verbatim}

{literal}
    <script>const x = {notA_disyl_var};</script>
{/literal}
```

---

## 9. Security

### Auto-Escaping

All `{variable}` output is HTML-escaped by default. Use `|raw` to bypass (logged in strict mode).

### CSRF Protection

POST forms in entity actions auto-inject `_token` via `csrf_token()`.

### Sandbox

```
{sandbox allowed-tags="div,span,p,a"}
    {untrusted}
        User content here — only safe tags render
    {/untrusted}
{/sandbox}
```

### Strict Mode

- General DiSyL strict mode remains environment-controlled
- **Typed-assignment strict validation is separate and opt-in in v4.8**
- When typed-assignment strict validation is on, mismatches emit `[[DiSyL strict type mismatch: ...]]` and a `disyl.strict.[strict]` app log entry

---

## 10. Error Recovery

A malformed control structure does not abort the entire template:

```disyl
Section A — renders fine
{if broken{/if}           ← logs warning, skipped
Section B — still renders
```

---


## 11. Conformance, Jurisdiction & Promotion Lane (v4.8)

DiSyL 4.8 carries a canonical conformance inventory in `config/disyl-feature-inventory.json`. Its size is intentionally not fixed; entries are validated structurally and classified as one of four kinds:

| Kind | Meaning |
|---|---|
| `declarative_core` | Canonical language surface intended for general use |
| `governed_extension` | Blessed extensions with explicit governance |
| `compatibility_only` | Legacy compatibility surface retained but not promoted |
| `prohibited_application_logic` | Recognized surface intentionally rejected as application logic |

Each inventory entry carries per-surface fields for interpreted, compiled, renderable, LSP, resource-limit, and docs/EBNF references.

### Conformance Checker

Run the canonical checker with:

```bash
php tools/disyl-conformance-check.php
```

It verifies:
- inventory jurisdiction/classification coverage
- docs and EBNF references
- interpreted + compiled parity
- LSP surface coverage
- resource-limit surface coverage
- promotion-lane status

A green proof lane reports `poc5: lane_green=YES`; promotion and surface counts are derived from the current inventory rather than frozen in documentation.

### LSP Surface

The checker derives and validates block, keyword, component, expression, prohibited, and not-applicable surfaces from the current inventory.

### Resource-Limit Surface

Every construct must declare either a bounded limit or a justified not-applicable state. Runtime loop limits are explicitly bounded:
- interpreted: `10000`
- compiled: `100000`

### CI Gate

The strict proof lane is wired into `.github/workflows/ci.yml` under the `coding-standards` job:

```bash
php tools/disyl-conformance-check.php
```

This is the canonical jurisdiction/promotion gate for DiSyL 4.8.

## 11. Configuration

| Env Var | Default | Description |
|---------|---------|-------------|
| `DISYL_STRICT_MODE` | `true` (✅ v4.7+) | Enable strict warnings |
| `?disyl_nocache=1` | — | Force recompile (dev only) |

---

## 12. Module Wiring Checklist

For a module to expose entity views:

1. `module.json` — declare `entity.list.X@1` and `entity.get.X@1` in `capabilities.exposes`
2. `helpers.php` — map capability IDs to handler functions returning `{rows, total}`
3. `EntityViewResolver::builtinDefaults()` — register field/action/renderer definitions
4. Templates — use `{ikb_entity_list}` / `{ikb_entity_detail}`

---

## See Also

- `docs/kernel/entity-view-adoption-plan.md` — adoption status
- `docs/kernel/kernel-os-disyl-roadmap-status.md` — implementation status
- `docs/kernel/disyl-grammar-v11-planned-types.md` — v11 roadmap
- `kernel/DiSyL/Grammar/Planned.php` — future keywords
