# Review Three — Failure Experiments, Theme Comparison and Manifest Formatting

> **Released:** 2026-12-30
> **Theme:** Chair's third review follow-up: the two remaining documentation corrections in
> `docs/guide/09-exercises.md`, plus a formatting-only normalisation of the weather manifest.
> **Scope:** `docs/guide/09-exercises.md`, `docs/guide/08-weather-tutorial.md`,
> `docs/guide/04-capabilities.md`, `tools/poc/README-cms.md`,
> `modules/weather-service/module.json` (formatting only).

---

## 1. Separate transport failure, provider absence and upstream fallback

`docs/guide/09-exercises.md` Exercise 2 now documents **three distinct failure experiments**
instead of treating "stop the Python process" and "disable the module" as one scenario:

| Experiment | Layer | Observable result |
|---|---|---|
| Transport failure — Python process stopped, module enabled | `ServiceProxy` / capability bus | `CapabilityCallException: ServiceProxy HTTP request failed…`; one attempt per call because weather exposes do not set `retry_safe: true`; page renders the contract `error_state`; after 3 failures on the same capability/provider within the breaker window (default 30 s) the breaker opens for 30 s (`Capability circuit open`), then allows one half-open probe |
| Provider absence — `weather-service` module disabled | Capability registry / dependency resolution | `capability:describe weather.current@1 --with-modules` shows no providers; `capability:call` reports capability/provider-not-found (not a transport error); Notes stays installed with a `required: false` dependency, `required: true` makes `capability:validate` report the missing provider |
| Upstream API unavailable — wttr.in unreachable | Python service | Call succeeds: `service.py` logs the upstream failure to stderr and returns mock rows with `source: "mock"`; the page renders normally |

The same three experiments are now listed in `docs/guide/08-weather-tutorial.md` Step 6.

**Retry wording corrected while checking the facts:** the weather manifest declares
`service.retry` (2 attempts, 500 ms backoff), but `serviceManifestTransportMeta()` sets
`retries = 0` unless the capability expose declares `"retry_safe": true`, and the weather exposes
do not. The docs now state one attempt per call and describe the breaker settings that do apply
(`timeout_ms` 10 s, threshold 3, cooldown 30 s — verified in `CapabilityBus`). The same clarification
was added to `docs/guide/04-capabilities.md` and `tools/poc/README-cms.md`.

## 2. Theme comparison without promising identical live values

Exercise 3 no longer says the weather values are identical across themes (live wttr.in data can
change between requests). It now compares the **same entity structure** — sources, fields, labels
and `weather-tone--*` classes — and points to the deterministic mock fallback (`wttr.in`
unreachable → fixed mock rows with `source: "mock"`) for an exact-value comparison.

## 3. Manifest formatting

`modules/weather-service/module.json` was reformatted by an editor formatter (inline objects and
arrays expanded to multi-line). The decoded JSON is identical to the previous commit — no semantic
change (checked by decoding both revisions and comparing the structures).

## 4. Verification

- JSON semantic comparison of `modules/weather-service/module.json` vs `HEAD` — identical.
- `php tools/md-links-check.php <cms-export>` — 0 broken relative links after re-export.
- No PHP/runtime code changed in this round; prior test results remain valid.
