# Developer Documentation Layer + POC Documentation Sync

> **Released:** 2026-12-30
> **Theme:** A developer-facing documentation layer (docs/README.md + a guided tour) teaches what
> is in the repository — kernel, DiSyL, ARK, modules, capabilities, entity views — and the existing
> docs are corrected where they disagreed with the code. ARK is now included in the CMS POC export.
> **Scope:** `docs/README.md`, `docs/guide/`, `docs/kernel/`, `docs/cms/`, `docs/disyl/`,
> `docs/page-builder/`, `modules/weather-service/README.md`, `tools/poc-export.sh`,
> `tools/poc/README-*.md`, `public/router.php`, `ikabud`.

---

## 1. New developer documentation

| File | What it teaches |
|---|---|
| `docs/README.md` | Documentation home: the six core ideas, read order, reference tables, version notes, POC scope |
| `docs/guide/01-request-walkthrough.md` | `GET /cms/weather?city=Manila` traced end to end, with file anchors and the routes that skip parts of the pipeline |
| `docs/guide/02-kernel.md` | What the kernel owns, the `app()` container, routing, tenancy, DB access, extension surfaces, caching, stable contracts |
| `docs/guide/03-modules.md` | Module anatomy, `module.json` fields, handlers/routes/views, lifecycle, scaffold and validation |
| `docs/guide/04-capabilities.md` | Capability ids, exposes/depends, provider types (kernel, PHP handlers, service modules), resolution modes, caller policy, CLI inspection |
| `docs/guide/05-disyl.md` | Templates, syntax essentials, escaping, pipe-binding rule, compiled vs interpreted, tooling |
| `docs/guide/06-entity-views.md` | Entity source → capability → view contract → resolver → renderer, and how to add a view |
| `docs/guide/07-ark-themes.md` | ARK as executable theme spec: manifest, tokens, slots, layouts, blocks, customizer, CLI, building your own theme |
| `docs/guide/08-weather-tutorial.md` | Run and modify the polyglot weather example; watch failure degrade honestly |

The guide was drafted from a ChatGPT + Claude consultation and every factual claim was checked
against the repository before publication; claims that did not match the code were fixed in the docs
or, where the code was wrong, fixed in the code (see §3).

## 2. Existing documentation corrections

- `docs/kernel/choosing-the-right-primitive.md` — real APIs: `app()->hooks()->filter()` /
  `->action()`, `app()->events()->fire()`, `app()->cap()->call()`; capability resolution is
  priority DESC then registration order (not "single provider"); removed the invalid `$ctx->tenantId()`.
- `docs/kernel/ARCHITECTURE.md` — capability register/call examples, DiSyL examples without `$`
  prefixes, module tree now distinguishes the shipped POC modules from the full distribution,
  contributor links point at shipping docs.
- `docs/kernel/module-development-guide.md`, `docs/kernel/module-developer-guide.md`,
  `docs/kernel/contributor-workflows.md`, `docs/kernel/workflow-runtime-plan.md` — `app()->cap()->call()`
  instead of the non-existent `app()->capabilities()->call()`; provider tie-breaker corrected.
- `docs/kernel/adopter-guide.md` — PHP 8.2+ (was 8.1+).
- `docs/kernel/kernel-stable-contracts.md` — §11 reduced to the version-line rule (internal
  sibling-repo comparison removed); §12 theme findings marked as a historical audit snapshot.
- `docs/kernel/module-quickstart.md` — the orphaned `pageNotesHome` snippet moved back next to the
  step that introduces it.
- `docs/kernel/cli-tools-reference.md`, `docs/kernel/disyl-language-reference.md`,
  `docs/kernel/disyl-development-workflow.md`, `docs/page-builder/page-builder-technical-spec.md`,
  `docs/cms/cms-module.md`, release notes 3.2 — links to pruned internal docs redirected.
- `modules/weather-service/README.md` — real `/health` payload, `source` field and mock fallback,
  who provides `entity.list.weather@1` in the POC (CMS bridge), the live `/cms/weather` route,
  and the fact that `/cms/page/weather` is a full-distribution seeded page.
- `docs/disyl/quickstart.md` — the VS Code LSP extension is full-distribution only.

## 3. Code fixes found while verifying the documentation

| Fix | File | Evidence |
|---|---|---|
| PHP built-in server base path | `public/router.php` sets `$_SERVER['IKABUD_BASE_PATH'] = '/'` | `php -S` sets `SCRIPT_NAME` to the request path, so `php -S ... public/router.php` produced `/admin`-style links prefixed with the routed path |
| `capability:validate` optional providers | `ikabud` prints `i notes` for missing optional providers instead of counting them as warnings; exit 0 when only notes | a missing **optional** provider is a supported degraded state (module install allows it); validation now matches |
| `make:module` test folder | `ikabud` creates `tests/` before writing `tests/<id>_test.php` | on a tree without `tests/` (the POC export) the scaffold test file was silently not written |

## 4. POC export updates

- `tools/poc-export.sh` — CMS profile now also exports `docs/README.md`, `docs/guide/`,
  `storage/cms-themes/ark/` (with the ARK handbook), `docs/cms/cms-theme-design-architecture.md`,
  `docs/themes/ark-renderer-contract.md`, `docs/themes/ark-safety-policy.md`,
  `docs/kernel/theme-owned-customizer-architecture.md`.
- Pruned from both profiles as internal working documents: `kernel-os-disyl-roadmap-status.md`,
  `entity-view-adoption-plan.md`, `ikabud-roadmap.md`, `disyl-grammar-v11-planned-types.md`,
  the `6.4-*` gate records, `cms-akira-capability-namespace-and-adapter-plan.md`,
  `page-builder-roadmap.md`. Inbound links in shipping docs were redirected (§2).
- `tools/poc/README-cms.md` · `tools/poc/README-kernel.md` — "Start here" reading order, local
  quick start (with the router base-path note), ARK in the contents table (CMS), concrete weather
  steps, documentation index.

## 5. Verification

- `php tools/md-links-check.php <cms-export>` — checked 353 relative links across 90 markdown files,
  0 broken (the kernel-only profile still carries pre-existing links into CMS docs it does not
  export).
- Fresh CMS export:
  - `php ikabud theme:validate ark` → rc 0 (1 warning: entity-view drift not evaluated without
    registered view contracts).
  - `php ikabud capability:validate` → rc 0, prints a note that `cms` optionally depends on
    `ai.text.generate@1`.
  - `php ikabud make:module notes` → creates `tests/notes_module_test.php`.
  - `php ikabud disyl:lint templates/modules/cms/public/weather-public.disyl` → 1 pre-existing
    warning (the linter reports the self-closing `{ikb_entity_detail … /}` as unclosed).
  - `php -l public/router.php`, `php -l ikabud` → no syntax errors.
- Public clone check of `aKira041795/ikabud-poc`: tracked files only, docs present, `docs/README.md`
  and `docs/guide/` present, ARK theme present and valid.
