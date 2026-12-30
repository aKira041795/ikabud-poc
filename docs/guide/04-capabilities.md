# 04 — Capabilities

A capability is a **named, versioned, typed contract** through which one part of the system asks
another for something and gets a result synchronously. Capabilities are why Ikabud modules can be
composed without calling each other's classes: the caller knows the contract (`weather.current@1`),
the kernel resolves a provider, checks policy, and dispatches the call — whether the provider is
PHP in another module, the kernel itself, or a Python service on `127.0.0.1:9002`.

**Files:** `kernel/Capabilities/` (`CapabilityRegistry`, `CapabilityBus`, `CapabilityResolver`,
`ServiceProxy`), `src/helpers/module-manager.php`, `modules/*/module.json`.

## Anatomy of a capability

```
weather.current@1
   │        │      └─ major version (contract generation)
   │        └──────── operation
   └───────────────── domain
```

- The **id** is `domain.operation@major` (e.g. `cms.content.get@1`, `kernel.auth.user@1`).
  `kernel.*` ids are reserved for kernel-provided contracts.
- The **provider** exposes it from `module.json` → `capabilities.exposes`:

```json
{
    "id": "weather.current@1",
    "priority": 100,
    "modes": ["first"],
    "description": "Get current weather for a city",
    "schema": {
        "input": {
            "type": "object",
            "required": ["city"],
            "properties": { "city": { "type": "string" } }
        },
        "output": {
            "type": "object",
            "properties": {
                "city": { "type": "string" },
                "temperature_c": { "type": "number" },
                "condition": { "type": "string" }
            }
        }
    }
}
```

(from `modules/weather-service/module.json`)

The **consumer** declares the dependency in `capabilities.depends` — a bare id string is
**required**, an object with `"required": false` is **optional**:

```json
"depends": [
    "tinymce.assets.get@1",
    { "id": "ai.text.generate@1", "required": false }
]
```

| Dependency | Effect when no provider is available |
|---|---|
| required (default) | install/update is refused (`missing_capability_providers`, HTTP 422); enabling is refused; an already-enabled module is skipped with a log entry at boot |
| optional (`required: false`) | the module still installs and enables, reported as **degraded** (the response lists the missing ids) |

Kernel-provided contracts (`kernel.*`, `workflow.*`, `workspace.connection.*`, …) are always
available and are registered by `kernel/App.php` at boot.

## Registry vs Bus

Two different `app()` accessors — a frequent source of confusion:

| Accessor | Class | What it does |
|---|---|---|
| `app()->capabilities()` | `CapabilityRegistry` | The **registry**: `register(...)`, `registerProvider(...)`, `has()`, `providers()`, `resolve()`, `inspect()`, `capabilityIds()`. It does **not** have a `call()` method. |
| `app()->cap()` | `CapabilityBus` | The **bus**: `call($capabilityId, $payload, $options)`. It wraps provider selection, policy, schema checks, retries, timeout and the circuit breaker. |

```php
// Correct call — the provider returns the weather payload
$result = app()->cap()->call('weather.current@1', ['city' => 'Manila']);
```

`app()->capabilities()->call(...)` throws "method does not exist". Registering a provider manually
(rare — manifests do it for you) is
`app()->capabilities()->register($capabilityId, $providerId, $handler, $priority, $modes, $meta)`.
A class implementing `CapabilityProviderContract` can be registered with `registerProvider()`.

## Who can provide a capability

1. **Kernel** — boot-registered contracts such as:
   `kernel.auth.user@1`, `kernel.auth.authenticate@1` (pipeline), `kernel.auth.require@1`,
   `kernel.audit.record@1`, `kernel.http.request_context@1`, `kernel.render.context@1`,
   `workflow.state.get@1`, `workflow.transition@1`, `workspace.connection.record@1`,
   `workspace.connection.revoke@1`.
2. **PHP modules** — an entry in `capabilities.exposes` plus a handler in the module's
   `*_capability_handlers()` map (see [module-development-guide.md](../kernel/module-development-guide.md#capability-contracts)).
3. **Polyglot service modules** — `type: "service-module"` with a `service {}` block in `module.json`.
   The kernel registers each exposed capability with a `ServiceProxy` handler
   (`kernel/Capabilities/ServiceProxy.php`), which POSTs JSON to `{endpoint}/capability/call`.

   Wire protocol (`http+json`):

   ```
   POST {endpoint}/capability/call
   Authorization: Bearer {token}            (when service.auth.token_env is configured)
   {"capability_id": "weather.current@1", "payload": {...}, "caller": {...}}

   → {"ok": true, "data": {...}}    (returned as the capability result)
   → {"ok": false, "error": "..."}  (raises CapabilityCallException)
   ```

   `modules/weather-service/service.py` implements this protocol in ~200 lines of standard-library
   Python — the smallest complete example of a provider in another language.

## Resolution: which provider runs

When several providers expose the same capability:

1. **Priority** — higher `priority` runs first (`kernel` contracts register at 1000; CMS handlers
   typically 50; the weather service uses 100).
2. **Registration order** — equal priority is a FIFO tie-break: the provider registered first wins.

A capability declared as `first` mode (default) dispatches only to the selected provider;
`pipeline` calls all providers in order, passing the output forward
(e.g. `kernel.auth.authenticate@1` is a pipeline: kernel 1000, CMS 500); `fanout` calls all and
returns a summary. Per call, pass options:

```php
app()->cap()->call('search.query@1', ['q' => 'ledger'], [
    'mode' => 'first',            // first | pipeline | fanout
    'provider' => 'search',       // force a specific provider id
    'strict' => false,            // fanout: throw if any provider fails
]);
```

Unknown/missing provider → `CapabilityNotFoundException`; provider failure →
`CapabilityCallException` (both in `kernel/Capabilities/`). Transport tuning (`timeout_ms`,
`retries`, `retry_delay_ms` / backoff multiplier, breaker `failure_threshold` / `cooldown_seconds`)
defaults from `config/app.php` (`CAP_*` env vars), is overridden by a service module's `service {
retry, circuit_breaker, timeout_ms }` (registered as provider metadata), and can be overridden per
call. Retries apply only to capability exposes marked `"retry_safe": true` (default: one attempt
per call).

## Caller context and authorization

- The bus resolves the **caller** from ambient context or the `caller` option
  (`['caller' => ['module' => 'cms', 'user' => $user]]`): `module`, `user`, `request_id`.
- Policies may deny a caller: a provider's `capabilities.policy` can set `allow_callers` /
  `deny_callers` (default or per capability) — a denied caller yields `caller_policy_denied`; the
  provider must be active for the tenant (`provider_inactive` otherwise); kernel contracts may also
  require actor authentication.
- Kernel authorization policy (`CapabilityAuthorizationRegistry`) and signed service requests
  (`ServiceProxyV2`) extend this for hardened deployments — in the POC the manifest policy +
  provider readiness is the working path.

## Choosing the right primitive

| You need… | Primitive |
|---|---|
| Another module (or service) to do something and return a result | **Capability** (`app()->cap()->call`) |
| To announce that something happened; others may react | **Event** (`app()->events()->fire`) |
| To let modules modify a value the kernel computes | **Hook** (`app()->hooks()->filter`) |
| Tenant-configurable "when X happens, do Y" automation | **Trigger** (manifest + `TriggerService`) |
| To expose an HTTP endpoint | **Route** (`routes.php` → `moduleId:handler`) |
| To display structured module data | **Entity view** ([06-entity-views.md](06-entity-views.md)) |

Full decision guide: [choosing-the-right-primitive.md](../kernel/choosing-the-right-primitive.md).
Worked patterns: [cross-module-playbook.md](../kernel/cross-module-playbook.md).

> **Name collision to know:** the CMS also has "entity capabilities" — feature profiles attached to a
> CMS content entity (`pricing`, `inventory`, `booking`, …), implemented in
> `modules/cms/helpers/56-entity-capabilities.php`. Those are **not** capability-bus contracts; they
> drive CMS entity template blocks. Only providers registered on the bus (manifest `exposes`) are
> capabilities in the sense of this guide.

## Inspect and exercise capabilities

```bash
php ikabud capability:list                              # kernel-registered capabilities
php ikabud capability:list --with-modules               # includes module providers (needs an installed app)
php ikabud capability:describe weather.current@1 --with-modules
php ikabud capability:call weather.current@1 '{"city":"Manila"}' --with-modules
php ikabud capability:validate                          # manifest check; optional deps are notes, not errors
```

`capability:describe` prints providers (priority, modes, origin, schema), consumers, and policy.
`capability:validate` reports invalid manifests, missing required providers and schema divergence
between providers.

## Add a capability: checklist

1. Declare it in the provider's `module.json` → `capabilities.exposes` (id, priority, modes,
   description, input/output schema).
2. Implement the handler in the provider: a PHP function in the module's `*_capability_handlers()`
   map, or the matching endpoint in a service module.
3. Declare the dependency in every consumer's `capabilities.depends` — mark it `required: false`
   only when the consumer can work without it.
4. Add `capabilities.policy.allow_callers` if only specific modules may call it.
5. Validate: `php ikabud capability:validate`, then exercise with
   `php ikabud capability:call <id> '<json>' --with-modules`.
6. Document the contract in the provider's README and keep the payload stable — capability ids are
   stable contracts ([kernel-stable-contracts.md](../kernel/kernel-stable-contracts.md)).

## Next

- [DiSyL](05-disyl.md) — rendering the results.
- [Entity views](06-entity-views.md) — the entity capabilities (`entity.list.*@1`, `entity.get.*@1`)
  are ordinary capabilities with a convention.
- [The weather tutorial](08-weather-tutorial.md) — call `weather.current@1` end to end.
