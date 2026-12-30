# Contributing — Ikabud Kernel OS POC

This repository is a **proof-of-concept snapshot** of the Ikabud Kernel OS, published so evaluators
can run, read and adapt it. Bug reports, fixes and documentation clarifications are welcome.

## Ground rules

- **Licence** — by submitting a contribution you agree that it is licensed under the
  [Apache License 2.0](LICENSE), the same licence as the rest of this repository. No separate
  agreement is needed.
- **No secrets or personal data** — do not put production credentials, tokens, customer data or
  personal data in issues, pull requests, fixtures or commits.
- **Security issues** — do not open a public issue; follow [SECURITY.md](SECURITY.md).
- **Keep changes focused** — one behaviour per pull request, with a short description of what
  changed and why.

## Where to look first

| What you want to change | Read first |
|---|---|
| Kernel / runtime | [docs/kernel/ARCHITECTURE.md](docs/kernel/ARCHITECTURE.md) |
| Module behaviour | [docs/kernel/module-development-guide.md](docs/kernel/module-development-guide.md) |
| Build a first module | [docs/kernel/module-quickstart.md](docs/kernel/module-quickstart.md) |
| DiSyL templates | [docs/kernel/disyl-language-reference.md](docs/kernel/disyl-language-reference.md) |
| CMS | [docs/cms/cms-module.md](docs/cms/cms-module.md) |
| Installing | [docs/kernel/installation.md](docs/kernel/installation.md) |

## What this POC does not include

The full distribution's test suite, CI workflows and internal tooling (`tests/`, `scripts/`,
`tools/`) are not part of this public snapshot, so `composer test` and the `tools/` scripts are
not available here.
