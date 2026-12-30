# 09 — Three developer exercises

Each exercise is small, has a concrete acceptance check, and uses only what ships in this POC.
Run them on an installed POC (the [weather tutorial](08-weather-tutorial.md) gets you there),
with `php ikabud` commands executed from the repository root.

| Exercise | What it proves |
|---|---|
| [1. Build your first application](#exercise-1--build-your-first-application) | You can create an independent module |
| [2. Consume another module's capability](#exercise-2--consume-another-modules-capability) | Modules compose through capabilities, never through each other's code |
| [3. Present the same entity in two themes](#exercise-3--present-the-same-entity-in-two-themes) | Presentation changes without touching business functionality |

---

## Exercise 1 — Build your first application

**Goal:** a working `notes` module with its own table, route, page and test.

1. **Scaffold** the module:

   ```bash
   php ikabud make:module notes
   ```

   This creates `modules/notes/` (`module.json`, `routes.php`, `handlers.php`, `helpers.php`,
   `database/migrations/001_initial.sql`, `README.md`) and `tests/notes_module_test.php`.

2. **Run the scaffold test** — it checks the manifest, discovery, routes, helpers and both logs:

   ```bash
   php tests/notes_module_test.php
   # Result: 18 passed, 0 failed
   ```

3. **Add the table.** Uncomment the example `CREATE TABLE` in
   `modules/notes/database/migrations/001_initial.sql` (keep `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
   COLLATE=utf8mb4_unicode_ci`) and list the table in `modules/notes/module.json`:

   ```json
   "owns_tables": ["n_items"]
   ```

   Apply it and enable the module:

   ```bash
   php ikabud migrate notes
   php ikabud module:enable notes
   ```

   (`Admin → Modules` does the same enable if you prefer the UI.)

4. **Visit the page.** Sign in as an administrator and open `http://<your-host>/admin/notes`.
   The scaffold route `/admin/notes` → `notes:pageNotesHome` renders
   `templates/modules/notes/pages/home.disyl`. The nav entry points there for `admin` roles.

5. **Add one route and handler** to make it yours: in `modules/notes/routes.php` add
   `GET /api/v1/notes/ping` → `notes:apiNotesPing`, and in `handlers.php` add
   `function apiNotesPing(array $params = []): void { header('Content-Type: application/json');
   echo json_encode(['ok' => true, 'pong' => true]); }`. Add `POST /api/v1/notes/create` and a
   `pageNotesHome` query against `n_items` (see [module quickstart](../kernel/module-quickstart.md)
   for the exact code — the scaffold helpers `nCtx()`, `nDb()`, `nInput()`, `nRender()` are already
   in `helpers.php`).

**Acceptance**

- `php ikabud module:list` shows `notes` enabled.
- `php ikabud routes | grep notes` shows `/admin/notes`, `/api/v1/notes/health` and your new route.
- `GET /api/v1/notes/health` returns `{"ok":true,"module":"notes","version":"1.0.0"}`.
- `/admin/notes` renders for an admin and `php tests/notes_module_test.php` still passes.

**Why this matters:** the module owns its tables, routes, handlers and templates. It needed no
kernel edit and no core file change.

---

## Exercise 2 — Consume another module's capability

**Goal:** add a `notes.weather_brief@1` capability to the Notes module that asks the weather
module for current conditions through the capability bus. Notes never imports weather code.

1. **Declare the capability and its optional dependency** in `modules/notes/module.json`:

   ```json
   "capabilities": {
       "exposes": [
           {
               "id": "notes.weather_brief@1",
               "priority": 50,
               "modes": ["first"],
               "description": "Current weather summary for a city (composes weather.current@1)"
           }
       ],
       "depends": [
           { "id": "weather.current@1", "required": false }
       ]
   }
   ```

   `required: false` means the module installs and enables even when no weather provider exists
   (degraded); switch it to `true` to make the installer refuse with
   `422 missing_capability_providers` unless a provider is present.

2. **Implement the handler** in `modules/notes/helpers.php` (an export function returning the
   capability-id → callable map; the kernel loads `helpers.php` when the module is enabled):

   ```php
   function notes_capability_handlers(): array
   {
       return [
           'notes.weather_brief@1' => 'notes_cap_weather_brief_1',
       ];
   }

   function notes_cap_weather_brief_1(mixed $payload, string $capabilityId = '', string $providerId = ''): mixed
   {
       $city = is_array($payload) ? trim((string)($payload['city'] ?? '')) : '';
       if ($city === '') {
           $city = 'Manila';
       }

       $current = app()->cap()->call('weather.current@1', ['city' => $city], [
           'caller' => ['module' => 'notes'],
           'mode' => 'first',
           'timeout_ms' => 10000,
       ]);

       return [
           'city' => $current['city'] ?? $city,
           'summary' => sprintf('%s, %.1f°C', $current['condition'] ?? 'unknown', (float)($current['temperature_c'] ?? 0)),
           'source' => $current['source'] ?? 'unknown',
       ];
   }
   ```

   Notice there is no `use` of any weather class and no weather table read. The call goes through
   `app()->cap()->call()` with the caller identified as `notes`.

3. **Validate the declarations:**

   ```bash
   php ikabud capability:validate
   ```

   With `weather-service` enabled this prints the optional-dependency note for CMS and `✓ ok`;
   with `required: false` it never blocks the module.

4. **Call your capability** (with the weather service running and enabled — see
   [08-weather-tutorial.md](08-weather-tutorial.md) steps 1–2):

   ```bash
   php ikabud capability:describe notes.weather_brief@1 --with-modules
   php ikabud capability:describe weather.current@1 --with-modules
   php ikabud capability:call notes.weather_brief@1 '{"city":"Manila"}' --with-modules
   ```

   `weather.current@1` now lists `notes` under **Consumers** (from your `depends` declaration), and
   the call returns `city`, a one-line `summary` and the `source` reported by the weather service
   (`wttr.in` or `mock`).

**Acceptance**

- `php ikabud capability:describe notes.weather_brief@1 --with-modules` lists the Notes provider.
- `php ikabud capability:describe weather.current@1 --with-modules` lists `notes` under Consumers.
- `php ikabud capability:call notes.weather_brief@1 '{"city":"Manila"}' --with-modules` returns
  `city=Manila` and a `summary` built from weather data.
- Stop `weather-service` (or disable it) and call again: the call fails with a clear
  missing-capability/provider error rather than a fatal in Notes; with `required: true`,
  `php ikabud capability:validate` reports the missing required provider.

**Why this matters:** composition happens through versioned contracts on the bus. You could swap
the provider (a different weather module exposing `weather.current@1`) without changing Notes.

---

## Exercise 3 — Present the same entity in two themes

**Goal:** render the weather entity with ARK, then with the second bundled theme, and see that
business data is unchanged while presentation changes.

1. **ARK:**

   ```bash
   php ikabud theme:validate ark
   php ikabud theme:activate ark
   php ikabud theme:current
   ```

   Open `/cms/weather?city=Manila`. Note the city, temperature, condition and forecast days.

2. **Switch theme** (the POC also ships the MIT `native-default` theme):

   ```bash
   php ikabud theme:activate native-default
   php ikabud theme:current
   ```

   Reload the same URL. The values (city, temperature, forecast rows, source) are identical —
   only the layout, classes and tokens come from the active theme. The template extends
   `_cms_active_theme/layouts/public.disyl`, which resolves against whichever theme is active.

3. **Make a theme of your own** by copying a theme and changing its presentation:

   ```bash
   cp -r storage/cms-themes/native-default storage/cms-themes/my-theme
   # edit storage/cms-themes/my-theme/theme.manifest.json: name=my-theme, label="My Theme"
   # edit tokens.json (colors/typography) and/or style.css
   php ikabud theme:validate my-theme
   php ikabud theme:activate my-theme
   ```

   `php ikabud theme:deactivate` returns to `native-default`.

**Acceptance**

- In both themes `/cms/weather?city=Manila` shows the same city, temperature and forecast values.
- `php ikabud theme:validate ark`, `php ikabud theme:validate native-default` and
  `php ikabud theme:validate my-theme` all exit 0.
- `php ikabud theme:current` names the active theme.
- No theme file contains SQL, capability calls or permission logic — themes only present.

**Why this matters:** entity contracts live in `modules/weather-service/module.json`, the data
comes through the capability bus, and themes only supply layout, tokens and components.

---

## Where to go next

- [06-entity-views.md](06-entity-views.md) — once your module returns rows, declare a view contract.
- [04-capabilities.md](04-capabilities.md) — policies, multi-provider calls and service modules.
- [07-ark-themes.md](07-ark-themes.md) — theme manifest, tokens, slots and the ARK handbook.
