# Licensing — Ikabud Kernel OS POC

This repository is the **public proof-of-concept (POC) slice** of the Ikabud platform. It is
released under the **Apache License, Version 2.0** — see [LICENSE](LICENSE).

Copyright (c) 2026 Noah C. Omamalin. See [NOTICE](NOTICE) for attributions and trademarks.

## What you may do — free use

Under Apache-2.0 you may, free of charge and without asking permission:

- use the code for any purpose, including commercial use;
- copy, modify, merge and adapt it;
- publish, distribute and sublicense it;
- run it as a hosted or self-hosted service.

## What stays protected

The licence protects the author's work while allowing that free use:

- **Attribution stays with the author** — keep the copyright, licence and attribution notices
  (`LICENSE`, `NOTICE`, and any source-file notices) in copies you distribute.
- **Changes must be stated** — when you redistribute a modified copy, say what you changed.
- **NOTICE files travel with the work** — keep their contents intact in derivative distributions.
- **Patents** — contributors grant a patent licence, and it ends for anyone who sues over patents
  (LICENSE § 3).
- **No warranty, no liability** — the software is provided "as is" (LICENSE §§ 7–8).
- **Names and marks are not licensed** — the licence grants no trademark rights (LICENSE § 6); see
  below.

## Trademarks

The names **"Ikabud"**, the **Ikabud logo**, and the product names **"Kernel OS"** and **"DiSyL"**
are marks of the copyright holder. You may use these names only for reasonable and customary
reference — for example, saying that your project is built on Ikabud Kernel OS, or keeping the
names in a NOTICE file. Do not use them as your own product or brand name, or in a way that
suggests endorsement or that a modified copy is the official Ikabud product.

## Scope — what this licence covers

- **This repository** — the kernel, DiSyL, the CMS POC, the weather polyglot POC and the helper
  modules it ships with — is licensed as a whole under Apache-2.0, except for the third-party
  components listed below.
- **The full Ikabud platform is not in this repository.** The commercial modules (daily ledger,
  WMS, attendance & payroll, ecommerce, guidance, the CMS Akira suite) and the private monorepo are
  governed by separate terms and are not licensed by this file.
- The helper modules `modules/users`, `modules/media`, `modules/search`, `modules/tinymce` and
  `modules/weather-service` keep their own **MIT** licence, as declared in each `module.json`. MIT
  is compatible with Apache-2.0.

## Third-party components

Third-party components retain their own licences:

- **Composer libraries** declared in `composer.json` — `phpoffice/phpword`,
  `phpmailer/phpmailer`, `dompdf/dompdf`, `symfony/yaml` — are installed from Packagist under their
  respective licences.
- **TinyMCE** assets under `public/assets/cms/tinymce/` keep their own licence file
  (`public/assets/cms/tinymce/license.md`) and notices (`notices.txt`).
- **The prebuilt page-builder bundle** `public/assets/cms/builder/builder.js` bundles open-source
  libraries (React, React DOM, lucide-react, react-hot-toast, TinyMCE) under their respective
  licences; the source is in `modules/cms/builder-ui/` (`package.json`).

## Historical note

The private monorepo from which this POC is exported previously used an open-core model
(MIT Community Edition + Ikabud Commercial License). That model still applies to the private
monorepo; it does not govern this POC snapshot.

---

_This file is a plain-language summary provided for clarity, not legal advice. The full licence
text in [LICENSE](LICENSE) and the attributions in [NOTICE](NOTICE) are authoritative._
