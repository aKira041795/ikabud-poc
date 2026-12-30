# Ikabud Kernel OS — Documentation

Ikabud is a PHP application kernel for building modular applications that share functionality through
versioned **capability contracts**. This repository is the public proof-of-concept (POC): the kernel,
**DiSyL** (the template language), the **CMS** module with the **ARK** reference theme, and a Python
**weather service** that shows how another language can provide capabilities through the same bus.

## The six core ideas

| Area | Question it answers | What it is | Start with |
|---|---|---|---|
| **Kernel** | Who coordinates execution? | `kernel/`, `src/`, `bootstrap.php`, `public/index.php`: boot, routing, auth, tenancy, DB access, events/hooks, caching | [guide/02-kernel.md](guide/02-kernel.md) |
| **Modules** | Where does functionality live? | A manifest-driven package under `modules/`: `module.json`, routes, handlers, helpers, migrations, templates | [guide/03-modules.md](guide/03-modules.md) |
| **Capabilities** | How is functionality shared? | Typed, versioned contracts on the capability bus — `weather.current@1`, `cms.content.get@1` | [guide/04-capabilities.md](guide/04-capabilities.md) |
| **Entity views** | How does data become a card, table or detail view? | `entity_sources` + view contracts + `EntityViewResolver` + `DefaultEntityRenderer` | [guide/06-entity-views.md](guide/06-entity-views.md) |
| **DiSyL** | How is the interface expressed? | Declarative templates: `{variable}`, `{if}`, `{foreach}`, `{extends}`, governed `{ikb_*}` components | [guide/05-disyl.md](guide/05-disyl.md) |
| **ARK** | How is the visual system applied? | The reference theme ("Architectural Reference Kit"): manifest, tokens, slots, layouts, blocks, customizer | [guide/07-ark-themes.md](guide/07-ark-themes.md) |

These areas are composable, not mandatory on every request. A plain module page needs a route, a
handler and a DiSyL template — nothing else. The weather page is the tour that uses all of them.
Start with [one request, end to end](guide/01-request-walkthrough.md).

## Read in this order

1. [One request, end to end](guide/01-request-walkthrough.md) — follow `GET /cms/weather?city=Manila`
   from the front controller to HTML, then the variants that skip parts of the pipeline.
2. [The kernel](guide/02-kernel.md) — what the kernel owns, the `app()` container, routing, tenancy,
   DB access, caching, and where to extend.
3. [Modules](guide/03-modules.md) — anatomy of a module, the manifest, handlers, migrations,
   install / enable / uninstall.
4. [Capabilities](guide/04-capabilities.md) — declaring, providing, calling and authorizing
   capabilities; PHP and polyglot providers.
5. [DiSyL](guide/05-disyl.md) — how PHP hands data to a template and how the template renders it.
6. [Entity views](guide/06-entity-views.md) — turning module data into lists, cards and detail views.
7. [ARK themes](guide/07-ark-themes.md) — the reference theme and how a theme plugs into rendering.
8. [Tutorial: weather end to end](guide/08-weather-tutorial.md) — run and modify the polyglot example.
9. [Three developer exercises](guide/09-exercises.md) — build a module, consume another module's
   capability, present the same entity in two themes.

## Reference

### Kernel

| Document | What it covers |
|---|---|
| [kernel/ARCHITECTURE.md](kernel/ARCHITECTURE.md) | System architecture: layers, the App singleton, request lifecycle, core subsystems |
| [kernel/kernel-stable-contracts.md](kernel/kernel-stable-contracts.md) | What counts as a stable contract: manifest, routes, capabilities, hooks/events, tenancy |
| [kernel/api-reference.md](kernel/api-reference.md) | HTTP API reference: auth, content negotiation, rate limits |
| [kernel/choosing-the-right-primitive.md](kernel/choosing-the-right-primitive.md) | Capability vs event vs hook vs trigger |
| [kernel/cross-module-playbook.md](kernel/cross-module-playbook.md) | Integration patterns with working examples |
| [kernel/integration-bridge.md](kernel/integration-bridge.md) | Event → capability routing |
| [kernel/kernel-auto-wiring.md](kernel/kernel-auto-wiring.md) | Route and handler auto-wiring conventions |
| [kernel/polyglot-service-guide.md](kernel/polyglot-service-guide.md) | Writing service modules in Python, Node, Go or any other runtime |
| [kernel/tenancy-roadmap.md](kernel/tenancy-roadmap.md) | Multi-tenancy design: control plane, tenant databases, domains |
| [kernel/database-profiles.md](kernel/database-profiles.md) | Compatibility (MySQL 5.7) and Enterprise (MySQL 8.0+) database profiles |
| [kernel/workflow-runtime-plan.md](kernel/workflow-runtime-plan.md) | Workflow runtime |
| [kernel/co-owned-tables.md](kernel/co-owned-tables.md) | Shared-table ownership rules |
| [kernel/migration-workflow.md](kernel/migration-workflow.md) | Schema-change workflow |
| [kernel/cli-tools-reference.md](kernel/cli-tools-reference.md) | CLI command reference |
| [kernel/installation.md](kernel/installation.md) | Installation, manual setup, multi-tenancy |
| [kernel/adopter-guide.md](kernel/adopter-guide.md) | Operating a deployment: backups, upgrades |
| [kernel/production-deployment-guide.md](kernel/production-deployment-guide.md) | Production deployment guide |

### DiSyL

| Document | What it covers |
|---|---|
| [kernel/disyl-overview.md](kernel/disyl-overview.md) | What DiSyL is and the rendering stack |
| [kernel/disyl-language-reference.md](kernel/disyl-language-reference.md) | Complete language and runtime behaviour (4.8) |
| [kernel/disyl-component-system.md](kernel/disyl-component-system.md) | Governed components and framework bridges |
| [kernel/disyl-hydration-system.md](kernel/disyl-hydration-system.md) | Hydration islands |
| [kernel/disyl-reactive-system.md](kernel/disyl-reactive-system.md) | Reactive client blocks |
| [kernel/disyl-development-workflow.md](kernel/disyl-development-workflow.md) | Engine-first development loop |
| [disyl/quickstart.md](disyl/quickstart.md) | Short syntax tour |
| [disyl/disyl-grammar-v4.7.md](disyl/disyl-grammar-v4.7.md) · [.ebnf](disyl/disyl-grammar-v4.7.ebnf) | Grammar reference (4.7 baseline) |
| [disyl/engine-first-fix-strategy.md](disyl/engine-first-fix-strategy.md) | When to fix the engine instead of the template |

### Modules, capabilities, entity views, CMS

| Document | What it covers |
|---|---|
| [kernel/module-quickstart.md](kernel/module-quickstart.md) | Build a Notes module in 30 minutes |
| [kernel/module-development-guide.md](kernel/module-development-guide.md) | Full module authoring guide |
| [kernel/module-manifest-schema.md](kernel/module-manifest-schema.md) | `module.json` schema |
| [kernel/entity-context-system.md](kernel/entity-context-system.md) | Entity context and `ContextRegistry` (render-context profiles) |
| [cms/cms-module.md](cms/cms-module.md) | CMS current-state guide |
| [cms/cms-implementation-guide.md](cms/cms-implementation-guide.md) | CMS implementation conventions |
| [cms/cms-architecture.md](cms/cms-architecture.md) | CMS architecture |
| [cms/cms-capability-map.md](cms/cms-capability-map.md) | CMS capability inventory |
| [cms/cms-extension-lifecycle.md](cms/cms-extension-lifecycle.md) | CMS sub-module and extension lifecycle |
| [cms/disyl-implementation-spec.md](cms/disyl-implementation-spec.md) | DiSyL 4.7 implementation spec (historical baseline) |
| [page-builder/page-builder-technical-spec.md](page-builder/page-builder-technical-spec.md) | Page builder specification |

### Themes — ARK

| Document | What it covers |
|---|---|
| [ARK theme documentation](../storage/cms-themes/ark/docs/README.md) | The reference theme's own handbook (13 chapters: quickstart, manifest, tokens, entity views, blocks, variants, customizer, components, layouts, multi-surface, macros, deployment) |
| [guide/07-ark-themes.md](guide/07-ark-themes.md) | How a theme plugs into rendering, why a theme must not own data or permissions, and the two themes shipped in this POC (`ark`, `native-default`) |

### Background

| Document | What it covers |
|---|---|
| [PHILOSOPHY.md](PHILOSOPHY.md) | Principles and design rationale |
| [TERMINOLOGY.md](TERMINOLOGY.md) | Canonical terms and retired terms |
| [architecture/product-suite-extension-adr.md](architecture/product-suite-extension-adr.md) | Product suites and extension contract |

## Version notes

- **Kernel OS 6.2.0** — `Ikabud\Kernel\App::KERNEL_VERSION` in `kernel/App.php`.
- **DiSyL 4.8.0** — `DISYL_VERSION` in `kernel/DiSyL/Version.php`; the runtime reference is
  [kernel/disyl-language-reference.md](kernel/disyl-language-reference.md). The grammar documents
  ([disyl/disyl-grammar-v4.7.md](disyl/disyl-grammar-v4.7.md) and its `.ebnf`) describe the 4.7
  grammar baseline that 4.8 builds on; 4.8 adds strict typed assignment
  (`{set name: type = expr}`) and the conformance inventory.

## Scope of this POC

This repository ships the kernel, DiSyL, the CMS module and its helper modules (`users`, `media`,
`search`, `tinymce`), the ARK reference theme, and the Python `weather-service`. Business modules
(daily ledger, WMS, ecommerce, guidance, …), the test suite, CI workflows and internal tooling
(`tests/`, `scripts/`, `tools/`) belong to the full Ikabud distribution and are not part of this
snapshot; documents mention such features as "(full distribution)".

## Conventions in these docs

- **Reference** documents describe behaviour as implemented and point at the file that implements it.
- **Guide** documents ([docs/guide/](guide/)) teach a path through the code with one working example.
- Historical or version-specific documents say so in their first lines.
- Terms used across the documentation are defined in [TERMINOLOGY.md](TERMINOLOGY.md).
