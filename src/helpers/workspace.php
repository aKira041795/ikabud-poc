<?php

declare(strict_types=1);

require_once __DIR__ . '/security.php';

/**
 * Kernel Workspaces — the unified ADMIN entry point (/workspaces).
 *
 * Owner direction 2026-12-24 (Model A): the workspace is an application launcher only.
 * A module opts in with a closed `workspace` block in module.json:
 *
 *   "workspace": {
 *     "label": "Daily Ledger",
 *     "description": "Branch ledger, cashiering and daily records",
 *     "entry": "/daily-ledger/login",
 *     "icon": "ledger",
 *     "order": 10
 *   }
 *
 * Rules (owner + chair/red-team review, .ai/consult/unified-admin-workspace-*):
 *  - Tiles come from tenant-ACTIVE modules only (Activation Before Participation).
 *  - The entry is a module-owned internal path: first segment is the module id, no scheme,
 *    no protocol-relative URL, no query/fragment/traversal. A foreign/external destination
 *    rejects the declaration.
 *  - The launcher reads no module table. Attention is composed only through each active module's
 *    declared, actor-scoped workspace.summary@1 capability.
 *  - Visibility is per-account fine tuning stored in kernel_workspace_visibility
 *    (absent row = visible). It hides a TILE; it is not access control — each module
 *    keeps its own authentication and authorization.
 *  - A tile opens a NEW TAB through /workspaces/open/{module}, which re-validates the
 *    module, its declaration and the account's visibility before redirecting to the
 *    module's own login page.
 */

if (!function_exists('kernelWorkspaceIconNames')) {
    /** Icon keys the launcher can draw. A declaration naming anything else falls back to generic. */
    function kernelWorkspaceIconNames(): array
    {
        return ['ledger', 'warehouse', 'attendance', 'generic'];
    }
}

if (!function_exists('kernelWorkspaceEntryIsOwned')) {
    /**
     * True when $entry is an internal path owned by $moduleId.
     * Rejects schemes (http:, javascript:, //host), queries, fragments, traversal and any
     * destination whose first path segment is not the declaring module's id.
     */
    function kernelWorkspaceEntryIsOwned(string $moduleId, string $entry): bool
    {
        $moduleId = trim($moduleId);
        $entry = trim($entry);
        if ($moduleId === '' || $entry === '' || $entry[0] !== '/' || str_starts_with($entry, '//')) {
            return false;
        }
        if (str_contains($entry, ':') || str_contains($entry, '?') || str_contains($entry, '#') || str_contains($entry, '\\')) {
            return false;
        }
        if (preg_match('#^/[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_.-]*)*/?$#i', $entry) !== 1) {
            return false;
        }
        $first = strtok(ltrim($entry, '/'), '/');
        return is_string($first) && $first !== '' && strcasecmp($first, $moduleId) === 0;
    }
}

if (!function_exists('kernelWorkspaceDeclaration')) {
    /**
     * Validate and normalize one module's `workspace` block (closed key set). Fail-closed:
     * a malformed field or a destination not owned by the module rejects the whole block.
     *
     * @param array<string,mixed> $manifest
     * @return array{module:string,label:string,description:string,entry:string,icon:string,accent:string,order:int}|null
     */
    function kernelWorkspaceDeclaration(string $moduleId, array $manifest): ?array
    {
        $moduleId = trim($moduleId);
        if ($moduleId === '') {
            return null;
        }
        $block = $manifest['workspace'] ?? null;
        if (!is_array($block)) {
            return null;
        }

        // Closed block: an unknown key means the declaration is not one this kernel understands.
        foreach (array_keys($block) as $key) {
            if (!in_array((string)$key, ['label', 'description', 'entry', 'connect_path', 'icon', 'accent', 'order', 'destinations', 'signals'], true)) {
                return null;
            }
        }

        $label = trim((string)($block['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 60) {
            return null;
        }

        $description = trim((string)($block['description'] ?? ''));
        if (mb_strlen($description) > 160) {
            return null;
        }

        $entry = trim((string)($block['entry'] ?? ''));
        if (!kernelWorkspaceEntryIsOwned($moduleId, $entry)) {
            return null;
        }

        $connectPath = trim((string)($block['connect_path'] ?? ''));
        if ($connectPath !== '' && !kernelWorkspaceEntryIsOwned($moduleId, $connectPath)) {
            return null;
        }

        $icon = trim((string)($block['icon'] ?? 'generic'));
        if (!in_array($icon, kernelWorkspaceIconNames(), true)) {
            $icon = 'generic';
        }

        $accent = trim((string)($block['accent'] ?? 'primary'));
        if (!in_array($accent, ['primary', 'success', 'warning'], true)) {
            return null;
        }

        $order = $block['order'] ?? 100;
        if (is_string($order) && ctype_digit($order)) {
            $order = (int)$order;
        }
        if (!is_int($order)) {
            return null;
        }

        $destinations = $block['destinations'] ?? [];
        if (!is_array($destinations)) {
            return null;
        }
        $normalizedDestinations = [];
        foreach ($destinations as $key => $destination) {
            if (!is_string($key) || $key === '' || !is_string($destination)) {
                continue;
            }
            $normalizedDestinations[$key] = trim($destination);
        }

        return [
            'module' => $moduleId,
            'label' => $label,
            'description' => $description,
            'entry' => $entry,
            'connect_path' => $connectPath !== '' ? $connectPath : '/' . $moduleId . '/workspace/connect',
            'icon' => $icon,
            'accent' => $accent,
            'order' => $order,
            'destinations' => $normalizedDestinations,
        ];
    }
}

if (!function_exists('kernelWorkspaceDeclarations')) {
    /**
     * Every enabled module that declares a valid `workspace` block, ordered for display.
     *
     * @return array<string,array{module:string,label:string,description:string,entry:string,icon:string,order:int}>
     */
    function kernelWorkspaceDeclarations(): array
    {
        $out = [];
        $modules = function_exists('getEnabledModules') ? getEnabledModules() : [];
        foreach ($modules as $key => $module) {
            if (!is_array($module)) {
                continue;
            }
            $moduleId = trim((string)($module['id'] ?? $key));
            $decl = kernelWorkspaceDeclaration($moduleId, $module);
            if ($decl !== null) {
                $out[$decl['module']] = $decl;
            }
        }
        uasort($out, static function (array $a, array $b): int {
            return [$a['order'], $a['label']] <=> [$b['order'], $b['label']];
        });
        return $out;
    }
}

if (!function_exists('kernelWorkspaceSignalCatalog')) {
    /**
     * The plain-language CATALOGUE of signals the enabled applications declare in their
     * `workspace.signals` manifest array. Each declaration is validated: non-empty key, label
     * and description, kind attention|awareness, boolean default_watch, and no duplicate key
     * inside one module. Identity is always module_id|key (a key is not globally unique).
     *
     * @return list<array{module_id:string,module_label:string,key:string,label:string,description:string,kind:string,default_watch:bool}>
     */
    function kernelWorkspaceSignalCatalog(?int $tenantId = null): array
    {
        $out = [];
        $modules = function_exists('getEnabledModules') ? getEnabledModules() : [];
        foreach (kernelWorkspaceConnected($tenantId) as $moduleId => $decl) {
            $manifest = is_array($modules[$moduleId] ?? null) ? $modules[$moduleId] : [];
            $declared = $manifest['workspace']['signals'] ?? [];
            if (!is_array($declared)) {
                continue;
            }
            $seen = [];
            foreach ($declared as $signal) {
                if (!is_array($signal)) {
                    continue;
                }
                $key = is_string($signal['key'] ?? null) ? trim($signal['key']) : '';
                $label = is_string($signal['label'] ?? null) ? trim($signal['label']) : '';
                $description = is_string($signal['description'] ?? null) ? trim($signal['description']) : '';
                $kind = is_string($signal['kind'] ?? null) ? trim($signal['kind']) : '';
                $defaultWatch = $signal['default_watch'] ?? null;
                if ($key === '' || $label === '' || $description === ''
                    || !in_array($kind, ['attention', 'awareness'], true)
                    || !is_bool($defaultWatch)) {
                    continue;
                }
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = [
                    'module_id' => (string)$moduleId,
                    'module_label' => (string)($decl['label'] ?? $moduleId),
                    'key' => $key,
                    'label' => $label,
                    'description' => $description,
                    'kind' => $kind,
                    'default_watch' => $defaultWatch,
                ];
            }
        }
        return $out;
    }
}

if (!function_exists('kernelWorkspaceAttentionPrefsTableExists')) {
    function kernelWorkspaceAttentionPrefsTableExists(?PDO $db): bool
    {
        return $db instanceof PDO && function_exists('tenantDatabaseHasTable')
            && tenantDatabaseHasTable($db, 'kernel_workspace_attention_prefs');
    }
}

if (!function_exists('kernelWorkspaceAttentionPrefs')) {
    /**
     * Explicit watch overrides for THIS actor only: ['module|key' => 0|1].
     * Absent key = inherit the declaration's default_watch.
     *
     * @param array<string,mixed> $user
     * @return array<string,0|1>
     */
    function kernelWorkspaceAttentionPrefs(array $user, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $db = kernelWorkspaceDb($tenantId);
        $actor = kernelWorkspaceActor($user);
        if ($tenantId === null || !$db || $actor['id'] <= 0 || $actor['source'] === ''
            || !kernelWorkspaceAttentionPrefsTableExists($db)) {
            return [];
        }
        try {
            $rows = kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $actor): array {
                $stmt = $db->prepare('SELECT module_id, signal_key, is_watched FROM kernel_workspace_attention_prefs WHERE tenant_id=? AND kernel_user_id=? AND kernel_user_source=?');
                $stmt->execute([$tenantId, $actor['id'], $actor['source']]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            });
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $moduleId = trim((string)($row['module_id'] ?? ''));
            $signalKey = trim((string)($row['signal_key'] ?? ''));
            if ($moduleId === '' || $signalKey === '') {
                continue;
            }
            $out[$moduleId . '|' . $signalKey] = ((int)($row['is_watched'] ?? 0)) === 1 ? 1 : 0;
        }
        return $out;
    }
}

if (!function_exists('kernelWorkspaceAttentionSavePrefs')) {
    /**
     * Save this actor's personal watch overrides. Keys are 'module|key'; values are 1 (watch),
     * 0 (unwatch) or null (remove the override = restore the declared default). An unknown
     * signal rejects the whole write and nothing is stored.
     *
     * @param array<string,mixed> $user
     * @param array<string,0|1|null> $prefs
     * @return array{ok:bool,error?:string}
     */
    function kernelWorkspaceAttentionSavePrefs(array $user, array $prefs, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $actor = kernelWorkspaceActor($user);
        if ($tenantId === null || $actor['id'] <= 0 || $actor['source'] === '') {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $db = kernelWorkspaceDb($tenantId);
        if (!$db || !kernelWorkspaceAttentionPrefsTableExists($db)) {
            return ['ok' => false, 'error' => 'unavailable'];
        }
        $catalog = kernelWorkspaceSignalCatalog($tenantId);
        $known = [];
        foreach ($catalog as $signal) {
            $known[$signal['module_id'] . '|' . $signal['key']] = [$signal['module_id'], $signal['key']];
        }
        $normalized = [];
        foreach ($prefs as $identity => $value) {
            $identity = is_string($identity) ? trim($identity) : '';
            if ($identity === '' || !isset($known[$identity])) {
                return ['ok' => false, 'error' => 'unknown_signal'];
            }
            if ($value === null) {
                $normalized[$identity] = null;
            } elseif ($value === true || $value === 1 || $value === '1') {
                $normalized[$identity] = 1;
            } elseif ($value === false || $value === 0 || $value === '0') {
                $normalized[$identity] = 0;
            } else {
                return ['ok' => false, 'error' => 'invalid_value'];
            }
        }
        try {
            return kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $actor, $normalized, $known): array {
                $db->beginTransaction();
                try {
                    foreach ($normalized as $identity => $value) {
                        [$moduleId, $signalKey] = $known[$identity];
                        if ($value === null) {
                            $db->prepare('DELETE FROM kernel_workspace_attention_prefs WHERE tenant_id=? AND kernel_user_id=? AND kernel_user_source=? AND module_id=? AND signal_key=?')
                                ->execute([$tenantId, $actor['id'], $actor['source'], $moduleId, $signalKey]);
                        } else {
                            $db->prepare('INSERT INTO kernel_workspace_attention_prefs (tenant_id, kernel_user_id, kernel_user_source, module_id, signal_key, is_watched, updated_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE is_watched=VALUES(is_watched), updated_at=NOW()')
                                ->execute([$tenantId, $actor['id'], $actor['source'], $moduleId, $signalKey, $value]);
                        }
                    }
                    $db->commit();
                    return ['ok' => true];
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $e;
                }
            });
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'save_failed'];
        }
    }
}

if (!function_exists('kernelWorkspaceTenantId')) {
    /** Current tenant id, or null when the host has no tenant context. */
    function kernelWorkspaceTenantId(): ?int
    {
        try {
            $tenantId = app()->tenant()->current();
        } catch (\Throwable $e) {
            return null;
        }
        $tenantId = $tenantId !== null ? (int)$tenantId : 0;
        return $tenantId > 0 ? $tenantId : null;
    }
}

if (!function_exists('kernelWorkspaceConnected')) {
    /**
     * Declarations for modules that are ACTIVE for the tenant (Activation Before Participation).
     *
     * A host with no tenant context has no connected applications: in multi-tenant mode the
     * kernel host does not serve module routes, so it must not advertise tiles that 404.
     *
     * @return array<string,array{module:string,label:string,description:string,entry:string,icon:string,order:int}>
     */
    function kernelWorkspaceConnected(?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $multiTenant = false;
        try {
            $multiTenant = app()->tenant()->isEnabled();
        } catch (\Throwable $e) {
            $multiTenant = false;
        }
        if ($tenantId === null && $multiTenant) {
            return [];
        }

        $active = [];
        foreach (kernelWorkspaceDeclarations() as $moduleId => $decl) {
            if (!function_exists('moduleIsActive') || moduleIsActive($moduleId, $tenantId)) {
                $active[$moduleId] = $decl;
            }
        }
        return $active;
    }
}

if (!function_exists('kernelModuleAdminSettingsPath')) {
    /**
     * The first declared GET route that ends in /settings and is not an API route, or null
     * when the module declares none. Read from the module's routes.php, never stored.
     */
    function kernelModuleAdminSettingsPath(string $moduleId): ?string
    {
        $moduleId = trim($moduleId);
        if ($moduleId === '' || preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $moduleId) !== 1) {
            return null;
        }

        $routesFile = '';
        if (function_exists('modulePathForId')) {
            $modulePath = modulePathForId($moduleId);
            if (is_string($modulePath) && $modulePath !== '') {
                $candidate = rtrim($modulePath, '/') . '/routes.php';
                if (is_file($candidate)) {
                    $routesFile = $candidate;
                }
            }
        }
        if ($routesFile === '') {
            $fallback = dirname(__DIR__, 2) . '/modules/' . $moduleId . '/routes.php';
            if (is_file($fallback)) {
                $routesFile = $fallback;
            }
        }
        if ($routesFile === '') {
            return null;
        }

        try {
            $routes = require $routesFile;
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($routes) || !is_array($routes['GET'] ?? null)) {
            return null;
        }

        foreach (array_keys($routes['GET']) as $path) {
            $path = trim((string)$path);
            if ($path === '' || str_contains($path, '/api/')) {
                continue;
            }
            if (preg_match('#/settings/?$#', $path) === 1) {
                $normalized = rtrim($path, '/');
                return $normalized === '' ? '/' : $normalized;
            }
        }
        return null;
    }
}

if (!function_exists('kernelTenantApplications')) {
    /**
     * Applications ACTIVE for the tenant, derived from the kernel workspace declarations.
     * Presentation overrides feed label/description/icon/accent and the effective order.
     *
     * @return list<array{module:string,label:string,description:string,icon:string,accent:string,order:int,is_primary:bool,open_url:string,settings_url:?string}>
     */
    function kernelTenantApplications(?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $overrides = kernelWorkspacePresentationOverrides($tenantId);
        $primary = ($tenantId !== null && function_exists('tenantEntryModuleIdForTenant'))
            ? tenantEntryModuleIdForTenant($tenantId)
            : null;

        $rows = [];
        foreach (kernelWorkspaceConnected($tenantId) as $key => $decl) {
            $moduleId = trim((string)($decl['module'] ?? $key));
            if ($moduleId === '') {
                continue;
            }
            $override = $overrides[$moduleId] ?? [];
            $rows[] = [
                'module' => $moduleId,
                'label' => (string)($override['label'] ?? $decl['label'] ?? $moduleId),
                'description' => (string)($override['description'] ?? $decl['description'] ?? ''),
                'icon' => (string)($override['icon'] ?? $decl['icon'] ?? 'generic'),
                'accent' => (string)($override['accent'] ?? $decl['accent'] ?? 'primary'),
                'order' => (int)($override['order'] ?? $decl['order'] ?? 100),
                'is_primary' => $moduleId === $primary,
                'open_url' => (string)($decl['entry'] ?? ''),
                'settings_url' => kernelModuleAdminSettingsPath($moduleId),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['order'], $a['module']] <=> [$b['order'], $b['module']];
        });
        return $rows;
    }
}

if (!function_exists('kernelWorkspacePresentationOverrides')) {
    /**
     * Valid launcher-only presentation overrides for connected applications.
     *
     * @return array<string,array{label:?string,order:?int,description:?string,icon:?string,accent:?string,section:?string}>
     */
    function kernelWorkspacePresentationOverrides(?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        if ($tenantId === null || !function_exists('readTenantModuleSettingsForTenant')) {
            return [];
        }

        $overrides = [];
        foreach (kernelWorkspaceConnected($tenantId) as $moduleId => $decl) {
            try {
                $settings = readTenantModuleSettingsForTenant($moduleId, $tenantId);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($settings)) {
                continue;
            }

            $label = null;
            if (isset($settings['_workspace_label']) && is_string($settings['_workspace_label'])) {
                $candidate = trim($settings['_workspace_label']);
                if ($candidate !== '' && mb_strlen($candidate) <= 60) {
                    $label = $candidate;
                }
            }

            $order = $settings['_workspace_order'] ?? null;
            if (is_string($order) && ctype_digit($order)) {
                $order = (int)$order;
            }
            if (!is_int($order) || $order < 0 || $order > 999) {
                $order = null;
            }

            $description = null;
            if (isset($settings['_workspace_description']) && is_string($settings['_workspace_description'])) {
                $candidate = preg_replace('/\s+/u', ' ', trim($settings['_workspace_description'])) ?? '';
                if ($candidate !== '' && mb_strlen($candidate) <= 160) {
                    $description = $candidate;
                }
            }
            $icon = $settings['_workspace_icon'] ?? null;
            if (!is_string($icon) || !in_array($icon, ['ledger', 'warehouse', 'attendance', 'generic'], true)) {
                $icon = null;
            }
            $accent = $settings['_workspace_accent'] ?? null;
            if (!is_string($accent) || !in_array($accent, ['primary', 'success', 'warning'], true)) {
                $accent = null;
            }
            $section = null;
            if (isset($settings['_workspace_section']) && is_string($settings['_workspace_section'])) {
                $candidate = preg_replace('/\s+/u', ' ', trim($settings['_workspace_section'])) ?? '';
                if ($candidate !== '' && mb_strlen($candidate) <= 40) {
                    $section = $candidate;
                }
            }

            if ($label !== null || $order !== null || $description !== null || $icon !== null || $accent !== null || $section !== null) {
                $overrides[$moduleId] = compact('label', 'order', 'description', 'icon', 'accent', 'section');
            }
        }
        return $overrides;
    }
}

if (!function_exists('kernelWorkspaceSavePresentationOverrideFields')) {
    /**
     * Save only the supplied launcher presentation fields; unknown fields are ignored.
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    function kernelWorkspaceSavePresentationOverrideFields(string $moduleId, array $fields, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $moduleId = trim($moduleId);
        $connected = kernelWorkspaceConnected($tenantId);
        if (!array_key_exists($moduleId, $connected)) {
            return ['ok' => false, 'error' => 'module_not_available'];
        }

        $normalized = [];
        $cleanText = static function ($value, int $limit, string $error): array {
            if ($value === null || $value === '') {
                return ['ok' => true, 'value' => null];
            }
            if (!is_string($value)) {
                return ['ok' => false, 'error' => $error];
            }
            $value = preg_replace('/[\p{Cc}\p{Cf}]+/u', '', trim($value)) ?? '';
            $value = preg_replace('/\s+/u', ' ', $value) ?? '';
            $value = trim($value);
            if ($value === '') {
                return ['ok' => true, 'value' => null];
            }
            if (mb_strlen($value) > $limit) {
                return ['ok' => false, 'error' => $error];
            }
            return ['ok' => true, 'value' => $value];
        };

        foreach (['label' => [60, 'label_too_long'], 'description' => [160, 'description_too_long'], 'section' => [40, 'section_too_long']] as $key => $rule) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $result = $cleanText($fields[$key], $rule[0], $rule[1]);
            if (!$result['ok']) {
                return ['ok' => false, 'error' => $result['error']];
            }
            $normalized[$key] = $result['value'];
        }

        if (array_key_exists('order', $fields)) {
            $order = $fields['order'];
            if ($order === null || $order === '') {
                $order = null;
            } elseif (is_string($order) && ctype_digit($order)) {
                $order = (int)$order;
            }
            if ($order !== null && (!is_int($order) || $order < 0 || $order > 999)) {
                return ['ok' => false, 'error' => 'order_out_of_range'];
            }
            $normalized['order'] = $order;
        }

        foreach (['icon' => ['ledger', 'warehouse', 'attendance', 'generic'], 'accent' => ['primary', 'success', 'warning']] as $key => $allowed) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $value = $fields[$key];
            if ($value === null || $value === '') {
                $normalized[$key] = null;
            } elseif (!is_string($value) || !in_array($value, $allowed, true)) {
                return ['ok' => false, 'error' => $key === 'icon' ? 'invalid_icon' : 'invalid_accent'];
            } else {
                $normalized[$key] = $value;
            }
        }

        if (array_key_exists('label', $normalized) && $normalized['label'] !== null) {
            $wanted = mb_strtolower(trim($normalized['label']));
            $overrides = kernelWorkspacePresentationOverrides($tenantId);
            foreach ($connected as $otherId => $decl) {
                if ($otherId === $moduleId) {
                    continue;
                }
                $effective = $overrides[$otherId]['label'] ?? $decl['label'];
                if ($wanted === mb_strtolower(trim((string)$effective))) {
                    return ['ok' => false, 'error' => 'label_duplicate'];
                }
            }
        }

        if ($normalized === []) {
            return ['ok' => true];
        }
        $settings = [];
        foreach ($normalized as $key => $value) {
            $settings['_workspace_' . $key] = $value;
        }
        if ($tenantId === null || !function_exists('saveTenantModuleSettingsForTenant')
            || !saveTenantModuleSettingsForTenant($moduleId, $tenantId, $settings)) {
            return ['ok' => false, 'error' => 'save_failed'];
        }
        return ['ok' => true] + $normalized;
    }
}

if (!function_exists('kernelWorkspaceSavePresentationOverride')) {
    /** @return array{ok:bool,error?:string,label?:?string,order?:?int} */
    function kernelWorkspaceSavePresentationOverride(string $moduleId, ?string $label, ?int $order, ?int $tenantId = null): array
    {
        return kernelWorkspaceSavePresentationOverrideFields($moduleId, ['label' => $label, 'order' => $order], $tenantId);
    }
}

if (!function_exists('kernelWorkspaceActorCanConfigurePresentation')) {
    /** @param array<string,mixed> $user */
    function kernelWorkspaceActorCanConfigurePresentation(array $user): bool
    {
        return kernelUserIsKernelAdmin($user, ['admin', 'superadmin']);
    }
}

if (!function_exists('kernelWorkspaceActor')) {
    /**
     * Normalized identity of the signed-in workspace user. The workspace identity is the
     * session that authenticated on this host (source = the module that issued it).
     *
     * @param array<string,mixed> $user
     * @return array{source:string,username:string,id:int,name:string,role:string}
     */
    function kernelWorkspaceActor(array $user): array
    {
        $source = trim((string)($user['source'] ?? '')) ?: 'kernel';
        $username = trim((string)($user['username'] ?? ''));
        if ($username === '') {
            $username = trim((string)($user['sub'] ?? ''));
        }
        $name = trim((string)($user['name'] ?? ''));
        if ($name === '') {
            $name = $username;
        }
        return [
            'source' => $source,
            'username' => $username,
            'id' => (int)($user['id'] ?? 0),
            'name' => $name,
            'role' => (string)($user['role'] ?? ''),
        ];
    }
}

if (!function_exists('kernelWorkspaceNormalizeUsername')) {
    /** Account usernames are matched case-insensitively (the DB collation is case-insensitive too). */
    function kernelWorkspaceNormalizeUsername(string $username): string
    {
        return mb_strtolower(trim($username));
    }
}

if (!function_exists('kernelWorkspaceRoleLabel')) {
    function kernelWorkspaceRoleLabel(string $role): string
    {
        $role = strtolower(trim($role));
        if ($role === 'superadmin') {
            return 'Super administrator';
        }
        if ($role === 'admin') {
            return 'Administrator';
        }
        return $role !== '' ? ucfirst($role) : 'User';
    }
}

if (!function_exists('kernelWorkspaceOrgLabel')) {
    /** Human label for the organization this workspace serves. */
    function kernelWorkspaceOrgLabel(?int $tenantId): string
    {
        if ($tenantId !== null && $tenantId > 0) {
            try {
                $stmt = app()->controlDb()->prepare('SELECT display_name FROM kernel_tenants WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $tenantId]);
                $displayName = trim((string)$stmt->fetchColumn());
                if ($displayName !== '') {
                    return $displayName;
                }
            } catch (\Throwable $e) {
                // A control DB failure must not prevent the honest host fallback.
            }
        }

        $requestHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if ($requestHost === '') {
            return '';
        }
        $parts = parse_url('http://' . $requestHost);
        if (!is_array($parts)
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['path'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return '';
        }
        $host = strtolower(trim((string)$parts['host']));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return '';
        }
        return $host;
    }
}

if (!function_exists('kernelWorkspaceDb')) {
    /** Tenant database for the workspace visibility table (null when no tenant context). */
    function kernelWorkspaceDb(?int $tenantId = null): ?PDO
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        if ($tenantId === null) {
            return null;
        }
        try {
            return app()->dbForTenant($tenantId);
        } catch (\Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('kernelWorkspaceVisibilityTableExists')) {
    function kernelWorkspaceVisibilityTableExists(?PDO $db): bool
    {
        if (!$db instanceof PDO) {
            return false;
        }
        if (function_exists('tenantDatabaseHasTable')) {
            return tenantDatabaseHasTable($db, 'kernel_workspace_visibility');
        }
        try {
            $stmt = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'kernel_workspace_visibility' LIMIT 1");
            $stmt->execute();
            return (bool)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('kernelWorkspaceSettingsTableExists')) {
    function kernelWorkspaceSettingsTableExists(?PDO $db): bool
    {
        if (!$db instanceof PDO) {
            return false;
        }
        if (function_exists('tenantDatabaseHasTable')) {
            return tenantDatabaseHasTable($db, 'kernel_workspace_settings');
        }
        try {
            $stmt = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'kernel_workspace_settings' LIMIT 1");
            $stmt->execute();
            return (bool)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('kernelWorkspaceWithKernelTable')) {
    /**
     * Run a kernel-owned table query.
     *
     * `workspace.connection.record@1` is called from INSIDE the module's confirm handler, so the
     * query runs in that module's context, where the ModuleDB ownership gate refuses a module
     * touching a kernel table. Measured 2026-12-27: "Database access denied: Module 'daily-ledger'
     * accessed undeclared table 'kernel_workspace_connections'" — the connect ceremony recorded
     * nothing and the workspace stayed "Not connected". Kernel services reading or writing
     * kernel-owned tables during a module request MUST escalate (KernelPDO::kernelEscalationEnter).
     *
     * @param callable():mixed $fn
     * @return mixed
     */
    function kernelWorkspaceWithKernelTable(callable $fn)
    {
        $kernelPdoClass = '\\Ikabud\\Kernel\\Database\\KernelPDO';
        if (!class_exists($kernelPdoClass)
            || !method_exists($kernelPdoClass, 'kernelEscalationEnter')
            || !method_exists($kernelPdoClass, 'kernelEscalationLeave')) {
            return $fn();
        }
        $kernelPdoClass::kernelEscalationEnter();
        try {
            return $fn();
        } finally {
            $kernelPdoClass::kernelEscalationLeave();
        }
    }
}

if (!function_exists('kernelWorkspaceConnectionTableExists')) {
    function kernelWorkspaceConnectionTableExists(?PDO $db): bool
    {
        if (!$db instanceof PDO) {
            return false;
        }
        if (function_exists('tenantDatabaseHasTable')) {
            return tenantDatabaseHasTable($db, 'kernel_workspace_connections');
        }
        try {
            $stmt = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'kernel_workspace_connections' LIMIT 1");
            $stmt->execute();
            return (bool)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('kernelWorkspaceConnectionFor')) {
    /** @return array{module_id:string,kernel_user_id:int,connection_id:string,status:string,linked_at:?string,last_verified_at:?string,revoked_at:?string}|null */
    function kernelWorkspaceConnectionFor(string $moduleId, int $kernelUserId, ?int $tenantId = null, string $kernelUserSource = ''): ?array
    {
        $db = kernelWorkspaceDb($tenantId);
        if (!$db instanceof PDO) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_read_failed', 'warning', [
                    'module_id' => trim($moduleId), 'kernel_user_id' => $kernelUserId, 'error' => 'tenant database unavailable',
                ]);
            }
            return null;
        }
        if (!kernelWorkspaceConnectionTableExists($db)) {
            return null;
        }
        $kernelUserSource = mb_substr(trim($kernelUserSource), 0, 64);
        try {
            $row = kernelWorkspaceWithKernelTable(static function () use ($db, $moduleId, $kernelUserId, $kernelUserSource) {
                // Keyed by (id, SOURCE): the id is the one from the table that authenticated the
                // Workspaces session, so two people from two modules can share a number.
                $stmt = $db->prepare(
                    'SELECT module_id, kernel_user_id, connection_id, status, linked_at, last_verified_at, revoked_at'
                    . ' FROM kernel_workspace_connections'
                    . ' WHERE module_id = :module_id AND kernel_user_id = :kernel_user_id'
                    . ' AND kernel_user_source = :kernel_user_source LIMIT 1'
                );
                $stmt->execute([
                    ':module_id' => trim($moduleId),
                    ':kernel_user_id' => $kernelUserId,
                    ':kernel_user_source' => $kernelUserSource,
                ]);
                $found = $stmt->fetch(PDO::FETCH_ASSOC);
                return is_array($found) ? $found : null;
            });
            if (!is_array($row)) {
                return null;
            }
            return [
                'module_id' => (string)$row['module_id'],
                'kernel_user_id' => (int)$row['kernel_user_id'],
                'connection_id' => (string)$row['connection_id'],
                'status' => (string)$row['status'],
                'linked_at' => $row['linked_at'] !== null ? (string)$row['linked_at'] : null,
                'last_verified_at' => $row['last_verified_at'] !== null ? (string)$row['last_verified_at'] : null,
                'revoked_at' => $row['revoked_at'] !== null ? (string)$row['revoked_at'] : null,
            ];
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_read_failed', 'warning', [
                    'module_id' => trim($moduleId), 'kernel_user_id' => $kernelUserId, 'error' => $e->getMessage(),
                ]);
            }
            return null;
        }
    }
}

if (!function_exists('kernelWorkspaceConnectionsForActor')) {
    /** @return list<array{module_id:string,kernel_user_id:int,connection_id:string,status:string,linked_at:?string,last_verified_at:?string,revoked_at:?string}> */
    function kernelWorkspaceConnectionsForActor(int $kernelUserId, ?int $tenantId = null, string $kernelUserSource = ''): array
    {
        $db = kernelWorkspaceDb($tenantId);
        if (!$db instanceof PDO) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_read_failed', 'warning', [
                    'kernel_user_id' => $kernelUserId, 'error' => 'tenant database unavailable',
                ]);
            }
            return [];
        }
        if (!kernelWorkspaceConnectionTableExists($db)) {
            return [];
        }
        $kernelUserSource = mb_substr(trim($kernelUserSource), 0, 64);
        try {
            $fetched = kernelWorkspaceWithKernelTable(static function () use ($db, $kernelUserId, $kernelUserSource) {
                $stmt = $db->prepare(
                    'SELECT module_id, kernel_user_id, connection_id, status, linked_at, last_verified_at, revoked_at'
                    . ' FROM kernel_workspace_connections'
                    . ' WHERE kernel_user_id = :kernel_user_id AND kernel_user_source = :kernel_user_source'
                    . ' ORDER BY module_id ASC'
                );
                $stmt->execute([':kernel_user_id' => $kernelUserId, ':kernel_user_source' => $kernelUserSource]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            });
            $rows = [];
            foreach ($fetched as $row) {
                $rows[] = [
                    'module_id' => (string)$row['module_id'],
                    'kernel_user_id' => (int)$row['kernel_user_id'],
                    'connection_id' => (string)$row['connection_id'],
                    'status' => (string)$row['status'],
                    'linked_at' => $row['linked_at'] !== null ? (string)$row['linked_at'] : null,
                    'last_verified_at' => $row['last_verified_at'] !== null ? (string)$row['last_verified_at'] : null,
                    'revoked_at' => $row['revoked_at'] !== null ? (string)$row['revoked_at'] : null,
                ];
            }
            return $rows;
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_read_failed', 'warning', [
                    'kernel_user_id' => $kernelUserId, 'error' => $e->getMessage(),
                ]);
            }
            return [];
        }
    }
}

if (!function_exists('kernelWorkspaceConnectionRecord')) {
    /** @return array{ok:bool,error?:string} */
    function kernelWorkspaceConnectionRecord(
        string $moduleId,
        int $kernelUserId,
        string $connectionId,
        string $actorSource = '',
        string $actorUsername = '',
        ?int $tenantId = null,
        string $kernelUserSource = ''
    ): array {
        $moduleId = trim($moduleId);
        $connectionId = trim($connectionId);
        $kernelUserSource = mb_substr(trim($kernelUserSource), 0, 64);
        if (!array_key_exists($moduleId, kernelWorkspaceConnected($tenantId))) {
            return ['ok' => false, 'error' => 'module_not_available'];
        }
        if ($kernelUserId <= 0) {
            return ['ok' => false, 'error' => 'invalid_user'];
        }
        if ($connectionId === '' || strlen($connectionId) > 64
            || preg_match('/^[A-Za-z0-9._:-]+$/', $connectionId) !== 1) {
            return ['ok' => false, 'error' => 'invalid_connection_id'];
        }

        $db = kernelWorkspaceDb($tenantId);
        if (!kernelWorkspaceConnectionTableExists($db)) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_save_failed', 'warning', [
                    'module_id' => $moduleId, 'kernel_user_id' => $kernelUserId, 'error' => 'connection table unavailable',
                ]);
            }
            return ['ok' => false, 'error' => 'save_failed'];
        }
        try {
            kernelWorkspaceWithKernelTable(static function () use ($db, $moduleId, $kernelUserId, $connectionId, $actorSource, $actorUsername, $kernelUserSource) {
                // The unique key is (kernel_user_id, kernel_user_source, module_id), so a person
                // from another module table who happens to share the number can no longer
                // overwrite this pointer through ON DUPLICATE KEY UPDATE.
                $stmt = $db->prepare(
                    'INSERT INTO kernel_workspace_connections'
                    . ' (module_id, kernel_user_id, kernel_user_source, connection_id, status, linked_at, last_verified_at, revoked_at, updated_by_source, updated_by_username)'
                    . " VALUES (:module_id, :kernel_user_id, :kernel_user_source, :connection_id, 'active', NOW(), NOW(), NULL, :actor_source, :actor_username)"
                    . " ON DUPLICATE KEY UPDATE connection_id = VALUES(connection_id), status = 'active',"
                    . ' linked_at = COALESCE(linked_at, NOW()), last_verified_at = NOW(), revoked_at = NULL,'
                    . ' updated_by_source = VALUES(updated_by_source), updated_by_username = VALUES(updated_by_username)'
                );
                $stmt->execute([
                    ':module_id' => $moduleId,
                    ':kernel_user_id' => $kernelUserId,
                    ':kernel_user_source' => $kernelUserSource,
                    ':connection_id' => $connectionId,
                    ':actor_source' => mb_substr(trim($actorSource), 0, 64),
                    ':actor_username' => mb_substr(trim($actorUsername), 0, 190),
                ]);
            });
            return ['ok' => true];
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_save_failed', 'warning', [
                    'module_id' => $moduleId, 'kernel_user_id' => $kernelUserId, 'error' => $e->getMessage(),
                ]);
            }
            return ['ok' => false, 'error' => 'save_failed'];
        }
    }
}

if (!function_exists('kernelWorkspaceConnectionRevoke')) {
    /** @return array{ok:bool,error?:string} */
    function kernelWorkspaceConnectionRevoke(
        string $moduleId,
        int $kernelUserId,
        string $actorSource = '',
        string $actorUsername = '',
        ?int $tenantId = null,
        string $kernelUserSource = ''
    ): array {
        $moduleId = trim($moduleId);
        $kernelUserSource = mb_substr(trim($kernelUserSource), 0, 64);
        if (!array_key_exists($moduleId, kernelWorkspaceConnected($tenantId))) {
            return ['ok' => false, 'error' => 'module_not_available'];
        }
        if ($kernelUserId <= 0) {
            return ['ok' => false, 'error' => 'invalid_user'];
        }
        $db = kernelWorkspaceDb($tenantId);
        if (!kernelWorkspaceConnectionTableExists($db)) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_save_failed', 'warning', [
                    'module_id' => $moduleId, 'kernel_user_id' => $kernelUserId, 'error' => 'connection table unavailable',
                ]);
            }
            return ['ok' => false, 'error' => 'save_failed'];
        }
        try {
            kernelWorkspaceWithKernelTable(static function () use ($db, $moduleId, $kernelUserId, $actorSource, $actorUsername, $kernelUserSource) {
                $stmt = $db->prepare(
                    "UPDATE kernel_workspace_connections SET status = 'revoked', revoked_at = NOW(),"
                    . ' updated_by_source = :actor_source, updated_by_username = :actor_username'
                    . " WHERE module_id = :module_id AND kernel_user_id = :kernel_user_id"
                    . " AND kernel_user_source = :kernel_user_source AND status = 'active'"
                );
                $stmt->execute([
                    ':module_id' => $moduleId,
                    ':kernel_user_id' => $kernelUserId,
                    ':kernel_user_source' => $kernelUserSource,
                    ':actor_source' => mb_substr(trim($actorSource), 0, 64),
                    ':actor_username' => mb_substr(trim($actorUsername), 0, 190),
                ]);
            });
            return ['ok' => true];
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_connection_save_failed', 'warning', [
                    'module_id' => $moduleId, 'kernel_user_id' => $kernelUserId, 'error' => $e->getMessage(),
                ]);
            }
            return ['ok' => false, 'error' => 'save_failed'];
        }
    }
}

if (!function_exists('kernelWorkspaceNormalizeSetting')) {
    /** @return array{ok:bool,value:mixed,error?:string} */
    function kernelWorkspaceNormalizeSetting(string $key, $value): array
    {
        if ($key === 'default_scheme') {
            if (!is_string($value) || !in_array($value, ['dark', 'light', 'system'], true)) {
                return ['ok' => false, 'value' => null, 'error' => 'settings_scheme'];
            }
            return ['ok' => true, 'value' => $value];
        }
        if ($key === 'region') {
            if (!is_string($value) || strlen($value) > 20
                || preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $value) !== 1) {
                return ['ok' => false, 'value' => null, 'error' => 'settings_region'];
            }
            return ['ok' => true, 'value' => $value];
        }
        if ($key === 'logo_url' || $key === 'support_url') {
            if ($value === null || $value === '') {
                return ['ok' => true, 'value' => null];
            }
            if (!is_string($value) || strlen($value) > 500
                || preg_match('/[\s\x00-\x1F\x7F]/u', $value) === 1) {
                return ['ok' => false, 'value' => null, 'error' => 'settings_url'];
            }

            if ($value[0] === '/' && !str_starts_with($value, '//') && !str_contains($value, '\\')) {
                $path = preg_split('/[?#]/', $value, 2)[0] ?? $value;
                $segments = explode('/', $path);
                if (!in_array('..', $segments, true)) {
                    return ['ok' => true, 'value' => $value];
                }
            } elseif (str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false) {
                $parts = parse_url($value);
                if (is_array($parts) && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])) {
                    return ['ok' => true, 'value' => $value];
                }
            }
            return ['ok' => false, 'value' => null, 'error' => 'settings_url'];
        }
        return ['ok' => false, 'value' => null, 'error' => 'settings_unknown'];
    }
}

if (!function_exists('kernelWorkspaceSettings')) {
    /** @return array{default_scheme:string,logo_url:?string,support_url:?string,region:string} */
    function kernelWorkspaceSettings(?int $tenantId = null): array
    {
        $defaults = ['default_scheme' => 'dark', 'logo_url' => null, 'support_url' => null, 'region' => 'en'];
        $resolvedTenantId = $tenantId ?? kernelWorkspaceTenantId();
        $db = kernelWorkspaceDb($resolvedTenantId);
        if (!$db instanceof PDO) {
            if ($resolvedTenantId !== null && function_exists('write_log')) {
                write_log('kernel_workspace_settings_read_failed', 'warning', ['error' => 'tenant database unavailable']);
            }
            return $defaults;
        }
        if (!kernelWorkspaceSettingsTableExists($db)) {
            return $defaults;
        }

        try {
            $stmt = $db->query('SELECT setting_key, setting_value FROM kernel_workspace_settings');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = (string)($row['setting_key'] ?? '');
                if (!array_key_exists($key, $defaults)) {
                    continue;
                }
                $normalized = kernelWorkspaceNormalizeSetting($key, $row['setting_value'] ?? null);
                if ($normalized['ok']) {
                    $defaults[$key] = $normalized['value'];
                }
            }
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_settings_read_failed', 'warning', ['error' => $e->getMessage()]);
            }
            return ['default_scheme' => 'dark', 'logo_url' => null, 'support_url' => null, 'region' => 'en'];
        }
        return $defaults;
    }
}

if (!function_exists('kernelWorkspaceSaveSettings')) {
    /**
     * Save only supplied launcher-wide presentation settings; unknown fields are ignored.
     *
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    function kernelWorkspaceSaveSettings(array $fields, array $actor, ?int $tenantId = null): array
    {
        $normalized = [];
        foreach (['default_scheme', 'logo_url', 'support_url', 'region'] as $key) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $result = kernelWorkspaceNormalizeSetting($key, $fields[$key]);
            if (!$result['ok']) {
                return ['ok' => false, 'error' => $result['error']];
            }
            $normalized[$key] = $result['value'];
        }
        if ($normalized === []) {
            return ['ok' => true, 'settings' => kernelWorkspaceSettings($tenantId)];
        }

        $db = kernelWorkspaceDb($tenantId);
        if (!$db instanceof PDO || !kernelWorkspaceSettingsTableExists($db)) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_settings_save_failed', 'warning', ['error' => 'settings table unavailable']);
            }
            return ['ok' => false, 'error' => 'save_failed'];
        }
        $identity = kernelWorkspaceActor($actor);
        try {
            $db->beginTransaction();
            $stmt = $db->prepare(
                'INSERT INTO kernel_workspace_settings'
                . ' (setting_key, setting_value, updated_by_source, updated_by_username, updated_at)'
                . ' VALUES (:setting_key, :setting_value, :source, :username, NOW())'
                . ' ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),'
                . ' updated_by_source = VALUES(updated_by_source),'
                . ' updated_by_username = VALUES(updated_by_username), updated_at = NOW()'
            );
            foreach ($normalized as $key => $value) {
                $stmt->execute([
                    ':setting_key' => $key,
                    ':setting_value' => $value,
                    ':source' => $identity['source'],
                    ':username' => $identity['username'],
                ]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (function_exists('write_log')) {
                write_log('kernel_workspace_settings_save_failed', 'warning', ['error' => $e->getMessage()]);
            }
            return ['ok' => false, 'error' => 'save_failed'];
        }
        return ['ok' => true, 'settings' => kernelWorkspaceSettings($tenantId)];
    }
}

if (!function_exists('kernelWorkspaceSchemePresentation')) {
    /** @return array{lang:string,scheme_mode:string,default_theme:string,logo_url:?string,support_url:?string} */
    function kernelWorkspaceSchemePresentation(array $settings): array
    {
        $defaults = ['default_scheme' => 'dark', 'logo_url' => null, 'support_url' => null, 'region' => 'en'];
        foreach (['default_scheme', 'logo_url', 'support_url', 'region'] as $key) {
            if (array_key_exists($key, $settings)) {
                $candidate = kernelWorkspaceNormalizeSetting($key, $settings[$key]);
                if ($candidate['ok']) {
                    $defaults[$key] = $candidate['value'];
                }
            }
        }
        $mode = $defaults['default_scheme'];
        return [
            'lang' => $defaults['region'],
            'scheme_mode' => $mode,
            'default_theme' => $mode === 'light' ? 'light' : 'dark',
            'logo_url' => $defaults['logo_url'],
            'support_url' => $defaults['support_url'],
        ];
    }
}

if (!function_exists('kernelWorkspacePresentationViewData')) {
    /** @return array<string,mixed> */
    function kernelWorkspacePresentationViewData(?int $tenantId): array
    {
        $presentation = kernelWorkspaceSchemePresentation(kernelWorkspaceSettings($tenantId));
        return [
            'workspace_lang' => $presentation['lang'],
            'workspace_scheme_mode' => $presentation['scheme_mode'],
            'workspace_default_theme' => $presentation['default_theme'],
            'workspace_logo_url' => $presentation['logo_url'],
            'workspace_support_url' => $presentation['support_url'],
            'workspace_support_external' => is_string($presentation['support_url'])
                && str_starts_with($presentation['support_url'], 'https://'),
        ];
    }
}

if (!function_exists('kernelWorkspaceVisibilityRows')) {
    /**
     * Visibility override rows for the tenant (optionally filtered to one account).
     *
     * @return list<array{user_source:string,user_username:string,module_id:string,is_visible:bool,updated_by_source:string,updated_by_username:string,updated_at:string}>
     */
    function kernelWorkspaceVisibilityRows(?PDO $db, ?string $source = null, ?string $username = null): array
    {
        if (!kernelWorkspaceVisibilityTableExists($db)) {
            return [];
        }
        try {
            $sql = 'SELECT user_source, user_username, module_id, is_visible, updated_by_source, updated_by_username, updated_at FROM kernel_workspace_visibility';
            $params = [];
            if ($source !== null && $username !== null) {
                $sql .= ' WHERE user_source = :source AND user_username = :username';
                $params[':source'] = $source;
                $params[':username'] = kernelWorkspaceNormalizeUsername($username);
            }
            $sql .= ' ORDER BY user_source ASC, user_username ASC, module_id ASC';
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[] = [
                    'user_source' => (string)$row['user_source'],
                    'user_username' => (string)$row['user_username'],
                    'module_id' => (string)$row['module_id'],
                    'is_visible' => (int)$row['is_visible'] === 1,
                    'updated_by_source' => (string)($row['updated_by_source'] ?? ''),
                    'updated_by_username' => (string)($row['updated_by_username'] ?? ''),
                    'updated_at' => (string)($row['updated_at'] ?? ''),
                ];
            }
            return $rows;
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_visibility_read_failed', 'warning', ['error' => $e->getMessage()]);
            }
            return [];
        }
    }
}

if (!function_exists('kernelWorkspaceVisibilityForActor')) {
    /**
     * Effective visibility map (module_id => bool) for one account: explicit row wins,
     * absent row = visible. An unreadable table falls back to the default (visible) and
     * never blocks the launcher.
     *
     * @param array<string,mixed> $user
     * @return array<string,bool>
     */
    function kernelWorkspaceVisibilityForActor(array $user, ?int $tenantId = null): array
    {
        $actor = kernelWorkspaceActor($user);
        if ($actor['username'] === '') {
            return [];
        }
        $db = kernelWorkspaceDb($tenantId);
        $map = [];
        foreach (kernelWorkspaceVisibilityRows($db, $actor['source'], $actor['username']) as $row) {
            $map[$row['module_id']] = $row['is_visible'];
        }
        return $map;
    }
}

if (!function_exists('kernelWorkspaceModuleVisibleForActor')) {
    /**
     * True when the account may see the module's tile. Explicit row wins; absent = visible.
     *
     * @param array<string,mixed> $user
     */
    function kernelWorkspaceModuleVisibleForActor(array $user, string $moduleId, ?int $tenantId = null): bool
    {
        $map = kernelWorkspaceVisibilityForActor($user, $tenantId);
        return array_key_exists($moduleId, $map) ? (bool)$map[$moduleId] : true;
    }
}

if (!function_exists('kernelWorkspaceLaunchCheck')) {
    /**
     * Re-validate a tile launch: declared module, tenant-active, declaration owned by the module,
     * account visibility. Called by GET /workspaces/open/{module} on every click.
     *
     * @param array<string,mixed> $user
     * @return array{ok:bool,reason:string,status:int,entry:string,message:string}
     */
    function kernelWorkspaceLaunchCheck(array $user, string $moduleId, ?int $tenantId = null): array
    {
        $moduleId = trim($moduleId);
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();

        if ($moduleId === '' || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $moduleId) !== 1) {
            return [
                'ok' => false,
                'reason' => 'unknown',
                'status' => 404,
                'entry' => '',
                'message' => 'That application does not exist in this workspace.',
            ];
        }

        $declarations = kernelWorkspaceDeclarations();
        if (!isset($declarations[$moduleId])) {
            return [
                'ok' => false,
                'reason' => 'unknown',
                'status' => 404,
                'entry' => '',
                'message' => 'That application does not exist in this workspace.',
            ];
        }

        $connected = kernelWorkspaceConnected($tenantId);
        if (!isset($connected[$moduleId])) {
            return [
                'ok' => false,
                'reason' => 'inactive',
                'status' => 404,
                'entry' => '',
                'message' => 'This application is not connected to this organization.',
            ];
        }

        if (!kernelWorkspaceModuleVisibleForActor($user, $moduleId, $tenantId)) {
            return [
                'ok' => false,
                'reason' => 'hidden',
                'status' => 403,
                'entry' => '',
                'message' => 'This application is hidden from your workspace. Manage access to show it in your workspace.',
            ];
        }

        return [
            'ok' => true,
            'reason' => 'ok',
            'status' => 302,
            'entry' => $declarations[$moduleId]['entry'],
            'message' => '',
        ];
    }
}

if (!function_exists('kernelWorkspaceSaveVisibility')) {
    /**
     * Persist visibility rows for one account across every connected module.
     *
     * @param array<string,mixed> $actor signed-in workspace user recorded as updated_by
     * @param array<string,bool> $visibleByModule module_id => visible (connected modules only)
     * @return array{ok:bool,error:string}
     */
    function kernelWorkspaceSaveVisibility(array $actor, string $targetSource, string $targetUsername, array $visibleByModule, ?int $tenantId = null): array
    {
        $targetSource = trim($targetSource);
        $targetUsername = kernelWorkspaceNormalizeUsername($targetUsername);
        if ($targetSource === '' || $targetUsername === '') {
            return ['ok' => false, 'error' => 'An account source and username are required.'];
        }

        $db = kernelWorkspaceDb($tenantId);
        if (!$db instanceof PDO) {
            return ['ok' => false, 'error' => 'The organization database is unavailable.'];
        }
        if (!kernelWorkspaceVisibilityTableExists($db)) {
            return ['ok' => false, 'error' => 'Workspace visibility is not provisioned for this organization yet.'];
        }

        $actorIdentity = kernelWorkspaceActor($actor);
        try {
            $stmt = $db->prepare(
                'INSERT INTO kernel_workspace_visibility'
                . ' (user_source, user_username, module_id, is_visible, updated_by_source, updated_by_username, updated_at)'
                . ' VALUES (:source, :username, :module, :visible, :by_source, :by_username, NOW())'
                . ' ON DUPLICATE KEY UPDATE'
                . ' is_visible = VALUES(is_visible),'
                . ' updated_by_source = VALUES(updated_by_source),'
                . ' updated_by_username = VALUES(updated_by_username),'
                . ' updated_at = NOW()'
            );
            foreach ($visibleByModule as $moduleId => $visible) {
                $stmt->execute([
                    ':source' => $targetSource,
                    ':username' => $targetUsername,
                    ':module' => (string)$moduleId,
                    ':visible' => $visible ? 1 : 0,
                    ':by_source' => $actorIdentity['source'],
                    ':by_username' => kernelWorkspaceNormalizeUsername($actorIdentity['username']),
                ]);
            }
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_visibility_save_failed', 'warning', ['error' => $e->getMessage()]);
            }
            return ['ok' => false, 'error' => 'Workspace visibility could not be saved.'];
        }

        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('kernelWorkspaceResetVisibility')) {
    /**
     * Remove every visibility override for one account (back to the default: visible).
     *
     * @return array{ok:bool,error:string}
     */
    function kernelWorkspaceResetVisibility(string $targetSource, string $targetUsername, ?int $tenantId = null): array
    {
        $targetSource = trim($targetSource);
        $targetUsername = kernelWorkspaceNormalizeUsername($targetUsername);
        if ($targetSource === '' || $targetUsername === '') {
            return ['ok' => false, 'error' => 'An account source and username are required.'];
        }
        $db = kernelWorkspaceDb($tenantId);
        if (!$db instanceof PDO || !kernelWorkspaceVisibilityTableExists($db)) {
            return ['ok' => false, 'error' => 'Workspace visibility is not provisioned for this organization yet.'];
        }
        try {
            $stmt = $db->prepare('DELETE FROM kernel_workspace_visibility WHERE user_source = :source AND user_username = :username');
            $stmt->execute([':source' => $targetSource, ':username' => $targetUsername]);
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_visibility_reset_failed', 'warning', ['error' => $e->getMessage()]);
            }
            return ['ok' => false, 'error' => 'Workspace visibility could not be reset.'];
        }
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('kernelWorkspaceSourceLabel')) {
    /** Display label for an account source (e.g. daily-ledger -> "Daily Ledger"). */
    function kernelWorkspaceSourceLabel(string $source): string
    {
        $source = trim($source);
        if ($source === '' || $source === 'kernel') {
            return 'Kernel OS';
        }
        $declarations = kernelWorkspaceDeclarations();
        if (isset($declarations[$source])) {
            return $declarations[$source]['label'];
        }
        $modules = function_exists('getEnabledModules') ? getEnabledModules() : [];
        $name = trim((string)($modules[$source]['name'] ?? ''));
        return $name !== '' ? $name : $source;
    }
}

if (!function_exists('kernelWorkspacesBasePath')) {
    /** URL base path for this install ('' at a host root, '/subpath' behind a subfolder). */
    function kernelWorkspacesBasePath(): string
    {
        $base = function_exists('kernel_request_base_path') ? (string)kernel_request_base_path() : '';
        // CLI/tests have no URL prefix: kernel_request_base_path() falls back to SCRIPT_NAME,
        // which is a filesystem path there. Only accept something that reads as a URL prefix.
        if ($base === '' || $base[0] !== '/' || str_starts_with($base, '//') || str_contains($base, '.php') || str_contains($base, '\\')) {
            return '';
        }
        return rtrim($base, '/');
    }
}

if (!function_exists('kernelWorkspaceAssetVersion')) {
    /**
     * Cache-busting query value for the Workspaces stylesheet and scripts.
     *
     * Static code assets are served with `Cache-Control: public, max-age=3600` and their URLs are not
     * fingerprinted (src/helpers/static-asset.php). A returning administrator therefore kept the
     * previous workspace.js / workspaces.css for up to an hour after a deploy: the fresh HTML showed
     * the scheme toggle, but the cached script had no handler for it — the button did nothing
     * (owner report 2026-12-24). The version is the newest mtime of the three files, so any change
     * to them changes the URL and the browser fetches the fresh asset.
     */
    function kernelWorkspaceAssetVersion(): string
    {
        $newest = 0;
        foreach (['workspaces.css', 'theme-boot.js', 'workspace.js'] as $file) {
            $mtime = @filemtime(PUBLIC_PATH . '/assets/workspaces/' . $file);
            if (is_int($mtime) && $mtime > $newest) {
                $newest = $mtime;
            }
        }
        return $newest > 0 ? (string)$newest : '1';
    }
}

if (!function_exists('kernelWorkspaceSummaryItemKeys')) {
    /**
     * The keys a module's `workspace.summary@1` item may carry.
     *
     * The first five are required and keep their original meaning. Everything after them is
     * optional presentation of the SAME figure — added so a card can say what the number means
     * (headline, scope, age, concentration) instead of a bare total. The module owns every word
     * and every calculation; the kernel only validates, bounds and renders.
     *
     * @return list<string>
     */
    function kernelWorkspaceSummaryItemKeys(): array
    {
        return [
            'key', 'label', 'count', 'severity', 'destination_key',
            'headline', 'context', 'action_label', 'facts', 'segments', 'breakdown', 'backlog',
        ];
    }
}

if (!function_exists('kernelWorkspaceSummaryCardItem')) {
    /**
     * Validate and bound the optional presentation fields of one summary item. A malformed
     * optional field is DROPPED (the card falls back to label · count); it never fails the
     * module, because the required five fields were already checked by the caller.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    function kernelWorkspaceSummaryCardItem(array $item): array
    {
        $cap = static function (mixed $value, int $max = 160): string {
            if (!is_string($value)) {
                return '';
            }
            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
            return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1) . '…' : $value;
        };
        // Every rendered string is bounded, the required ones included: a module must not be able
        // to make the kernel hold or print an arbitrarily large card payload.
        $out = [
            'key' => $cap($item['key'], 60),
            'label' => $cap($item['label'], 80),
            'count' => (int)$item['count'],
            'severity' => $cap($item['severity'], 20),
            'destination_key' => $cap($item['destination_key'], 60),
        ];
        foreach (['headline', 'context', 'action_label'] as $field) {
            $text = $cap($item[$field] ?? null);
            if ($text !== '') {
                $out[$field] = $text;
            }
        }
        // Facts are label + pre-formatted display strings. No HTML is accepted; the template
        // escapes every value it prints.
        $facts = [];
        foreach (is_array($item['facts'] ?? null) ? $item['facts'] : [] as $fact) {
            if (!is_array($fact) || count($facts) >= 4) {
                continue;
            }
            $label = $cap($fact['label'] ?? null, 60);
            $display = $cap($fact['display'] ?? null, 80);
            if ($label !== '' && $display !== '') {
                $facts[] = ['label' => $label, 'display' => $display];
            }
        }
        if ($facts !== []) {
            $out['facts'] = $facts;
        }
        // Segments and breakdown are bounded lists of label + count.
        foreach (['segments' => 4, 'breakdown' => 4] as $field => $limit) {
            $rows = [];
            foreach (is_array($item[$field] ?? null) ? $item[$field] : [] as $row) {
                if (!is_array($row) || count($rows) >= $limit) {
                    continue;
                }
                $label = $cap($row['label'] ?? null, 60);
                $count = $row['count'] ?? null;
                if ($label !== '' && is_int($count) && $count >= 0) {
                    $rows[] = ['label' => $label, 'count' => $count];
                }
            }
            if ($rows !== []) {
                $out[$field] = $rows;
            }
        }
        $backlog = is_array($item['backlog'] ?? null) ? $item['backlog'] : null;
        if ($backlog !== null) {
            $label = $cap($backlog['label'] ?? null, 60);
            $count = $backlog['count'] ?? null;
            if ($label !== '' && is_int($count) && $count >= 0) {
                $out['backlog'] = ['label' => $label, 'count' => $count];
            }
        }
        return $out;
    }
}

if (!function_exists('kernelWorkspaceAsOfLabel')) {
    /**
     * Format a module-owned summary timestamp in the operator's configured timezone.
     * Invalid values stay absent rather than being replaced with the kernel's current time.
     */
    function kernelWorkspaceAsOfLabel(?string $asOf): string
    {
        $asOf = trim((string)$asOf);
        if ($asOf === '') {
            return '';
        }
        $timestamp = strtotime($asOf);
        if ($timestamp === false) {
            return '';
        }
        $format = date('Y-m-d', $timestamp) === date('Y-m-d') ? 'g:i A' : 'M j, g:i A';
        return date($format, $timestamp);
    }
}

if (!function_exists('kernelWorkspaceAttention')) {
    /**
     * Compose module-owned workspace summaries without reading module business tables.
     *
     * @param array<string,mixed> $user
     * @param array<string,array<string,mixed>> $connected
     * @return list<array<string,mixed>>
     */
    function kernelWorkspaceAttention(array $user, array $connected, ?int $tenantId): array
    {
        $modules = function_exists('getEnabledModules') ? getEnabledModules() : [];
        $attention = [];
        foreach ($connected as $moduleId => $decl) {
            $manifest = is_array($modules[$moduleId] ?? null) ? $modules[$moduleId] : [];
            $declaresSummary = false;
            foreach ((array)($manifest['capabilities']['exposes'] ?? []) as $expose) {
                if (is_array($expose) && (string)($expose['id'] ?? '') === 'workspace.summary@1') {
                    $declaresSummary = true;
                    break;
                }
            }
            if (!$declaresSummary) {
                continue;
            }

            $entry = [
                'module' => $moduleId,
                'label' => (string)$decl['label'],
                'status' => 'unavailable',
                'items' => [],
                'as_of' => null,
            ];
            $hadContext = function_exists('kernel_request_context_has')
                && kernel_request_context_has('_capability_call_context');
            $previousContext = function_exists('kernel_request_context_get')
                ? kernel_request_context_get('_capability_call_context')
                : null;
            try {
                kernel_request_context_set('_capability_call_context', [
                    'module' => 'kernel',
                    'user' => $user,
                    'tenant_id' => $tenantId,
                    'request_id' => request_id(),
                ]);
                $result = app()->cap()->call(
                    $moduleId . '.workspace.summary@1',
                    [],
                    ['caller' => ['module' => 'kernel'], 'mode' => 'first']
                );

                $validTopLevel = is_array($result)
                    && array_keys($result) !== []
                    && count(array_diff(array_keys($result), ['status', 'items', 'as_of'])) === 0
                    && isset($result['status'], $result['items'], $result['as_of'])
                    && in_array($result['status'], ['ok', 'not_connected', 'unavailable'], true)
                    && is_array($result['items'])
                    && is_string($result['as_of']);
                if (!$validTopLevel) {
                    throw new \UnexpectedValueException('Malformed workspace summary');
                }

                $entry['status'] = $result['status'];
                $entry['as_of'] = $result['as_of'];
                if ($result['status'] === 'ok') {
                    $destinations = is_array($decl['destinations'] ?? null) ? $decl['destinations'] : [];
                    foreach ($result['items'] as $item) {
                        $keys = is_array($item) ? array_keys($item) : [];
                        if (!is_array($item)
                            || $keys === []
                            || array_diff($keys, kernelWorkspaceSummaryItemKeys()) !== []
                            || !is_string($item['key'] ?? null) || $item['key'] === ''
                            || !is_string($item['label'] ?? null) || $item['label'] === ''
                            || !is_int($item['count'] ?? null) || $item['count'] < 0
                            || !is_string($item['severity'] ?? null) || $item['severity'] === ''
                            || !is_string($item['destination_key'] ?? null) || $item['destination_key'] === '') {
                            throw new \UnexpectedValueException('Malformed workspace summary item');
                        }
                        $destination = $destinations[$item['destination_key']] ?? null;
                        if (!is_string($destination)
                            || !str_starts_with($destination, '/' . $moduleId . '/')) {
                            continue;
                        }
                        // A card is a bounded summary, not a report: at most 8 items per module.
                        if (count($entry['items']) >= 8) {
                            continue;
                        }
                        $entry['items'][] = kernelWorkspaceSummaryCardItem($item) + ['destination' => $destination];
                    }
                } elseif ($result['items'] !== []) {
                    throw new \UnexpectedValueException('Non-ok workspace summary carried items');
                }
            } catch (\Throwable $e) {
                $entry['status'] = 'unavailable';
                $entry['items'] = [];
                $entry['as_of'] = null;
            } finally {
                if ($hadContext) {
                    kernel_request_context_set('_capability_call_context', $previousContext);
                } else {
                    kernel_request_context_delete('_capability_call_context');
                }
            }
            $attention[] = $entry;
        }
        return $attention;
    }
}

if (!function_exists('kernelWorkspaceAttentionTableExists')) {
    function kernelWorkspaceAttentionTableExists(?PDO $db): bool
    {
        return $db instanceof PDO && tenantDatabaseHasTable($db, 'kernel_workspace_attention_items')
            && tenantDatabaseHasTable($db, 'kernel_workspace_attention_events');
    }
}

if (!function_exists('kernelWorkspaceAttentionSourceState')) {
    /** Request-local status of each source's most recent collection attempt. */
    function kernelWorkspaceAttentionSourceState(?array $replace = null, ?array $actor = null): array
    {
        static $latest = [];
        static $byActor = [];
        $actorKey = $actor === null ? null : (string)($actor['source'] ?? '') . "\0" . (string)($actor['id'] ?? '');
        if ($replace !== null) {
            $latest = $replace;
            if ($actorKey !== null) $byActor[$actorKey] = $replace;
        }
        return $actorKey === null ? $latest : ($byActor[$actorKey] ?? []);
    }
}

if (!function_exists('kernelWorkspaceAttentionSourcesTableExists')) {
    function kernelWorkspaceAttentionSourcesTableExists(?PDO $db): bool
    {
        if (!$db instanceof PDO) {
            return false;
        }
        if (function_exists('tenantDatabaseHasTable')) {
            return tenantDatabaseHasTable($db, 'kernel_workspace_attention_sources');
        }
        try {
            $stmt = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'kernel_workspace_attention_sources' LIMIT 1");
            $stmt->execute();
            return (bool)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('kernelWorkspaceAttentionShortError')) {
    /** A single-line, bounded provider failure message; never persists credential-like tokens. */
    function kernelWorkspaceAttentionShortError(?string $error, string $fallback = 'Provider failed'): string
    {
        $message = (string)($error ?? '');
        $message = preg_replace('/\s+/u', ' ', strip_tags($message)) ?? '';
        $message = trim($message);
        if ($message === '') {
            $message = $fallback;
        }
        $message = preg_replace('/\b[A-Za-z0-9_\-]{32,}\b/', '[redacted]', $message) ?? $message;
        return mb_substr($message, 0, 255);
    }
}

if (!function_exists('kernelWorkspaceAttentionRecordSource')) {
    /** Record one provider attempt without ever failing the reconciliation itself. */
    function kernelWorkspaceAttentionRecordSource(?PDO $db, int $tenantId, string $moduleId, string $status, ?string $error = null): void
    {
        if (!$db instanceof PDO || $tenantId <= 0 || $moduleId === '') {
            return;
        }
        if (!kernelWorkspaceAttentionSourcesTableExists($db)) {
            return;
        }
        if (!in_array($status, ['ok', 'unavailable', 'not_connected'], true)) {
            $status = 'unavailable';
        }
        $errorValue = $status === 'ok'
            ? null
            : kernelWorkspaceAttentionShortError($error, 'Provider reported ' . $status);
        try {
            kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $moduleId, $status, $errorValue): void {
                $stmt = $db->prepare(
                    "INSERT INTO kernel_workspace_attention_sources"
                    . " (tenant_id, module_id, last_attempt_at, last_success_at, last_status, last_error, updated_at)"
                    . " VALUES (:tenant, :module, NOW(), IF(:success_status = 'ok', NOW(), NULL), :status, :error, NOW())"
                    . " ON DUPLICATE KEY UPDATE"
                    . " last_attempt_at = NOW(),"
                    . " last_status = VALUES(last_status),"
                    . " last_error = VALUES(last_error),"
                    . " last_success_at = IF(VALUES(last_status) = 'ok', NOW(), last_success_at),"
                    . " updated_at = NOW()"
                );
                $stmt->execute([
                    ':tenant' => $tenantId,
                    ':module' => $moduleId,
                    ':success_status' => $status,
                    ':status' => $status,
                    ':error' => $errorValue,
                ]);
            });
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_attention_source_record_failed', 'warning', [
                    'module_id' => $moduleId,
                    'error' => kernelWorkspaceAttentionShortError($e->getMessage(), 'health write failed'),
                ]);
            }
        }
    }
}

if (!function_exists('kernelWorkspaceAttentionRelativeTime')) {
    /** Human relative time for provider freshness, e.g. "2 minutes ago". */
    function kernelWorkspaceAttentionRelativeTime(?string $datetime): string
    {
        $datetime = trim((string)$datetime);
        if ($datetime === '') {
            return '';
        }
        $timestamp = strtotime($datetime);
        if ($timestamp === false) {
            return '';
        }
        $seconds = max(0, time() - $timestamp);
        if ($seconds < 60) {
            return 'just now';
        }
        $unit = static function (int $amount, string $name): string {
            return $amount . ' ' . $name . ($amount === 1 ? '' : 's') . ' ago';
        };
        if ($seconds < 3600) {
            return $unit((int)floor($seconds / 60), 'minute');
        }
        if ($seconds < 86400) {
            return $unit((int)floor($seconds / 3600), 'hour');
        }
        if ($seconds < 2592000) {
            return $unit((int)floor($seconds / 86400), 'day');
        }
        return $unit((int)floor($seconds / 2592000), 'month');
    }
}

if (!function_exists('kernelWorkspaceAttentionFreshness')) {
    /**
     * Per-provider freshness for the work queue. Only providers whose latest attempt failed or
     * that have never succeeded are named; successful providers stay silent.
     *
     * @param array<string,mixed> $user
     * @param array<string,mixed> $visibility
     * @param array<string,mixed> $reconciled
     * @return array{state:string,notice:list<array<string,string>>}
     */
    function kernelWorkspaceAttentionFreshness(array $user, ?int $tenantId, array $visibility, array $reconciled): array
    {
        $db = kernelWorkspaceDb($tenantId);
        $rowsByModule = [];
        $newestSeenByModule = [];
        if ($tenantId !== null && $db instanceof PDO && kernelWorkspaceAttentionSourcesTableExists($db)) {
            try {
                $rows = kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId) {
                    $stmt = $db->prepare(
                        'SELECT module_id, last_attempt_at, last_success_at, last_status, last_error'
                        . ' FROM kernel_workspace_attention_sources WHERE tenant_id = ?'
                    );
                    $stmt->execute([$tenantId]);
                    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                });
                foreach ($rows as $row) {
                    $rowsByModule[(string)$row['module_id']] = $row;
                }
            } catch (\Throwable $e) {
                $rowsByModule = [];
            }
            if (kernelWorkspaceAttentionTableExists($db)) {
                try {
                    $seen = kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId) {
                        $stmt = $db->prepare(
                            'SELECT module_id, MAX(last_seen_at) AS newest_seen'
                            . ' FROM kernel_workspace_attention_items WHERE tenant_id = ? GROUP BY module_id'
                        );
                        $stmt->execute([$tenantId]);
                        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    });
                    foreach ($seen as $row) {
                        if (!empty($row['newest_seen'])) {
                            $newestSeenByModule[(string)$row['module_id']] = (string)$row['newest_seen'];
                        }
                    }
                } catch (\Throwable $e) {
                    $newestSeenByModule = [];
                }
            }
        } else {
            foreach ((array)($reconciled['sources'] ?? []) as $source) {
                if (!is_array($source)) {
                    continue;
                }
                $moduleId = (string)($source['module'] ?? '');
                if ($moduleId === '') {
                    continue;
                }
                $rowsByModule[$moduleId] = [
                    'last_status' => (string)($source['status'] ?? ''),
                    'last_success_at' => null,
                ];
            }
        }

        $notice = [];
        $state = 'ok';
        foreach (kernelWorkspaceAttentionModules($user, $tenantId) as $moduleId => $decl) {
            $visible = array_key_exists($moduleId, $visibility) ? (bool)$visibility[$moduleId] : true;
            if (!$visible) {
                continue;
            }
            $row = $rowsByModule[$moduleId] ?? null;
            $status = is_array($row) ? (string)($row['last_status'] ?? '') : '';
            $lastSuccess = is_array($row) && !empty($row['last_success_at']) ? (string)$row['last_success_at'] : '';
            if ($status === 'ok' && $lastSuccess !== '') {
                continue;
            }
            $moduleState = $status === 'unavailable' ? 'failed' : 'unknown';
            if ($lastSuccess === '' && isset($newestSeenByModule[$moduleId])) {
                $lastSuccess = $newestSeenByModule[$moduleId];
            }
            $notice[] = [
                'module_id' => (string)$moduleId,
                'label' => (string)($decl['label'] ?? $moduleId),
                'state' => $moduleState,
                'last_success_label' => kernelWorkspaceAttentionRelativeTime($lastSuccess),
            ];
            if ($moduleState === 'failed') {
                $state = 'failed';
            } elseif ($state !== 'failed') {
                $state = 'unknown';
            }
        }
        return ['state' => $state, 'notice' => $notice];
    }
}

if (!function_exists('kernelWorkspaceAttentionFreshnessForModule')) {
    /** The same freshness shape, narrowed to one application. */
    function kernelWorkspaceAttentionFreshnessForModule(array $freshness, string $moduleId): array
    {
        $notice = [];
        $state = 'ok';
        foreach ((array)($freshness['notice'] ?? []) as $entry) {
            if (!is_array($entry) || (string)($entry['module_id'] ?? '') !== $moduleId) {
                continue;
            }
            $notice[] = $entry;
            $entryState = (string)($entry['state'] ?? '');
            if ($entryState === 'failed') {
                $state = 'failed';
            } elseif ($state !== 'failed' && $entryState === 'unknown') {
                $state = 'unknown';
            }
        }
        return ['state' => $state, 'notice' => $notice];
    }
}

if (!function_exists('kernelWorkspaceAttentionReturnRedirect')) {
    /**
     * Where a POSTed acknowledgement/assignment returns to. Only `work` or an existing
     * connected `module:<moduleId>` is accepted; everything else lands on /workspaces/work.
     */
    function kernelWorkspaceAttentionReturnRedirect($return): string
    {
        $value = is_string($return) ? trim($return) : '';
        if ($value === 'work') {
            return '/workspaces/work';
        }
        if (preg_match('/^module:([A-Za-z0-9][A-Za-z0-9._-]{0,63})$/', $value, $match) === 1) {
            $moduleId = (string)$match[1];
            $connected = kernelWorkspaceConnected();
            if (array_key_exists($moduleId, $connected)) {
                return '/workspaces/module/' . rawurlencode($moduleId);
            }
        }
        return '/workspaces/work';
    }
}

if (!function_exists('kernelWorkspaceAttentionModules')) {
    /** Modules connected to this actor that declare the individual-attention capability. */
    function kernelWorkspaceAttentionModules(array $user, ?int $tenantId): array
    {
        $manifests = function_exists('getEnabledModules') ? getEnabledModules() : [];
        $out = [];
        foreach (kernelWorkspaceConnected($tenantId) as $moduleId => $decl) {
            $declares = false;
            foreach ((array)($manifests[$moduleId]['capabilities']['exposes'] ?? []) as $expose) {
                if (is_array($expose) && (string)($expose['id'] ?? '') === 'workspace.attention.list@1') {
                    $declares = true;
                    break;
                }
            }
            if ($declares) $out[$moduleId] = $decl;
        }
        return $out;
    }
}

if (!function_exists('kernelWorkspaceAttentionValidItem')) {
    /** Validate and normalize one untrusted module item. Null makes the whole source incomplete. */
    function kernelWorkspaceAttentionValidItem(array $item, array $decl): ?array
    {
        $required = ['signal','source_ref','severity','title','summary','scope','destination_key','destination_ref','as_of'];
        if (array_diff($required, array_keys($item)) !== [] || !is_array($item['scope'] ?? null)) return null;
        foreach (['signal','source_ref','severity','title','summary','destination_key','as_of'] as $key) {
            if (!is_string($item[$key] ?? null) || trim($item[$key]) === '') return null;
        }
        if (!is_scalar($item['destination_ref'] ?? null)) return null;
        foreach (['type','ref','label'] as $key) {
            if (!is_string($item['scope'][$key] ?? null) || trim($item['scope'][$key]) === '') return null;
        }
        if (!in_array($item['severity'], ['info','warning','critical'], true)) return null;
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/', $item['signal']) !== 1
            || strlen($item['source_ref']) > 191 || strlen((string)$item['destination_ref']) > 191
            || strlen($item['destination_key']) > 100 || strtotime($item['as_of']) === false) return null;
        $destination = $decl['destinations'][$item['destination_key']] ?? null;
        if (!is_string($destination) || !str_starts_with($destination, '/' . $decl['module'] . '/')) return null;
        $plain = static function (string $value, int $limit): ?string {
            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
            if ($value === '' || mb_strlen($value) > $limit || strip_tags($value) !== $value) return null;
            return $value;
        };
        $title = $plain($item['title'], 255);
        $summary = $plain($item['summary'], 500);
        $scopeLabel = $plain($item['scope']['label'], 191);
        if ($title === null || $summary === null || $scopeLabel === null) return null;
        return [
            'signal_key' => $item['signal'], 'source_ref' => $item['source_ref'],
            'scope_type' => mb_substr(trim($item['scope']['type']), 0, 40),
            'scope_ref' => mb_substr(trim($item['scope']['ref']), 0, 191), 'scope_label' => $scopeLabel,
            'severity' => $item['severity'], 'title' => $title, 'summary' => $summary,
            'destination_key' => $item['destination_key'], 'destination_ref' => (string)$item['destination_ref'],
            'source_as_of' => gmdate('Y-m-d H:i:s', (int)strtotime($item['as_of'])),
        ];
    }
}

if (!function_exists('kernelWorkspaceAttentionReconcile')) {
    function kernelWorkspaceAttentionReconcile(array $user, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $db = kernelWorkspaceDb($tenantId);
        if ($tenantId === null || !kernelWorkspaceAttentionTableExists($db)) return ['ok' => false, 'sources' => []];
        $sources = [];
        foreach (kernelWorkspaceAttentionModules($user, $tenantId) as $moduleId => $decl) {
            $source = ['module' => $moduleId, 'label' => $decl['label'], 'status' => 'unavailable', 'complete' => false, 'source_refs' => []];
            $recordError = null;
            $had = function_exists('kernel_request_context_has') && kernel_request_context_has('_capability_call_context');
            $previous = function_exists('kernel_request_context_get') ? kernel_request_context_get('_capability_call_context') : null;
            try {
                kernel_request_context_set('_capability_call_context', [
                    'module' => 'kernel', 'user' => $user, 'tenant_id' => $tenantId,
                    'request_id' => function_exists('request_id') ? request_id() : null,
                ]);
                $result = app()->cap()->call($moduleId . '.workspace.attention.list@1', [], [
                    'caller' => ['module' => 'kernel'], 'mode' => 'first',
                ]);
                $topValid = is_array($result) && ($result['version'] ?? null) === 1
                    && in_array($result['status'] ?? null, ['ok','not_connected','unavailable'], true)
                    && is_bool($result['complete'] ?? null) && is_array($result['items'] ?? null)
                    && is_array($result['scopes'] ?? null)
                    && is_string($result['as_of'] ?? null) && array_key_exists('cursor', $result);
                if (!$topValid) throw new \UnexpectedValueException('Malformed attention response');
                $source['status'] = (string)$result['status'];
                $source['complete'] = $result['complete'];
                if ($result['status'] !== 'ok') {
                    $source['complete'] = false;
                    $recordError = 'Provider reported ' . (string)$result['status'];
                    $sources[] = $source;
                    continue;
                }
                $scopeSet = [];
                $valid = true;
                foreach ($result['scopes'] as $scope) {
                    if (!is_array($scope)
                        || !is_string($scope['type'] ?? null) || trim($scope['type']) === '' || strlen(trim($scope['type'])) > 40
                        || !is_string($scope['ref'] ?? null) || trim($scope['ref']) === '' || strlen(trim($scope['ref'])) > 191
                        || !is_string($scope['label'] ?? null) || trim($scope['label']) === '' || mb_strlen(trim($scope['label'])) > 191
                        || strip_tags($scope['label']) !== $scope['label']) {
                        $valid = false;
                        break;
                    }
                    $scopeSet[trim($scope['type']) . "\0" . trim($scope['ref'])] = true;
                }
                $normalized = [];
                foreach ($result['items'] as $raw) {
                    $item = is_array($raw) ? kernelWorkspaceAttentionValidItem($raw, $decl) : null;
                    if ($item === null) { $valid = false; break; }
                    $identity = $item['signal_key'] . "\0" . $item['source_ref'];
                    if (isset($normalized[$identity])) { $valid = false; break; }
                    $normalized[$identity] = $item;
                }
                if (!$valid) {
                    $source['status'] = 'unavailable'; $source['complete'] = false;
                    $recordError = 'Malformed attention scope or item response';
                    $sources[] = $source;
                    continue;
                }
                $trustworthyComplete = $result['complete'] === true && $scopeSet !== [];
                foreach ($normalized as $item) {
                    if (!isset($scopeSet[$item['scope_type'] . "\0" . $item['scope_ref']])) {
                        $trustworthyComplete = false;
                        break;
                    }
                }
                if (!$trustworthyComplete) $source['complete'] = false;
                $source['source_refs'] = array_values(array_map(static fn(array $item): string => $item['source_ref'], $normalized));

                kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $moduleId, $normalized, $trustworthyComplete, $scopeSet): void {
                    $db->beginTransaction();
                    try {
                        $openStmt = $db->prepare("SELECT * FROM kernel_workspace_attention_items WHERE tenant_id = :tenant AND module_id = :module AND source_state = 'open' FOR UPDATE");
                        $openStmt->execute([':tenant' => $tenantId, ':module' => $moduleId]);
                        $open = [];
                        foreach ($openStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $open[$row['signal_key'] . "\0" . $row['source_ref']] = $row;
                        foreach ($normalized as $identity => $item) {
                            if (isset($open[$identity])) {
                                $row = $open[$identity];
                                $newer = $row['source_as_of'] === null || $item['source_as_of'] >= $row['source_as_of'];
                                $sql = 'UPDATE kernel_workspace_attention_items SET last_seen_at = NOW(), updated_at = NOW()';
                                $params = [':id' => (int)$row['id'], ':tenant' => $tenantId];
                                if ($newer) {
                                    $sql .= ', source_as_of=:asof, severity=:severity, title=:title, summary=:summary, scope_type=:stype, scope_ref=:sref, scope_label=:slabel, destination_key=:dkey, destination_ref=:dref';
                                    $params += [':asof'=>$item['source_as_of'], ':severity'=>$item['severity'], ':title'=>$item['title'], ':summary'=>$item['summary'], ':stype'=>$item['scope_type'], ':sref'=>$item['scope_ref'], ':slabel'=>$item['scope_label'], ':dkey'=>$item['destination_key'], ':dref'=>$item['destination_ref']];
                                }
                                $sql .= ' WHERE id=:id AND tenant_id=:tenant';
                                $db->prepare($sql)->execute($params);
                                unset($open[$identity]);
                                continue;
                            }
                            $latest = $db->prepare('SELECT occurrence, source_state FROM kernel_workspace_attention_items WHERE tenant_id=? AND module_id=? AND signal_key=? AND source_ref=? ORDER BY occurrence DESC LIMIT 1 FOR UPDATE');
                            $latest->execute([$tenantId,$moduleId,$item['signal_key'],$item['source_ref']]);
                            $prior = $latest->fetch(PDO::FETCH_ASSOC);
                            $occurrence = is_array($prior) ? (int)$prior['occurrence'] + 1 : 1;
                            $event = is_array($prior) ? 'reopened' : 'discovered';
                            $insert = $db->prepare('INSERT INTO kernel_workspace_attention_items (tenant_id,module_id,signal_key,source_ref,occurrence,scope_type,scope_ref,scope_label,severity,title,summary,destination_key,destination_ref,first_seen_at,last_seen_at,source_as_of,source_state,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),?,\'open\',NOW(),NOW())');
                            $insert->execute([$tenantId,$moduleId,$item['signal_key'],$item['source_ref'],$occurrence,$item['scope_type'],$item['scope_ref'],$item['scope_label'],$item['severity'],$item['title'],$item['summary'],$item['destination_key'],$item['destination_ref'],$item['source_as_of']]);
                            $itemId = (int)$db->lastInsertId();
                            $db->prepare('INSERT INTO kernel_workspace_attention_events (tenant_id,attention_item_id,event_type,actor_id,occurred_at) VALUES (?,?,?,NULL,NOW())')->execute([$tenantId,$itemId,$event]);
                        }
                        if ($trustworthyComplete) {
                            foreach ($open as $row) {
                                if (!isset($scopeSet[(string)$row['scope_type'] . "\0" . (string)$row['scope_ref']])) continue;
                                $update = $db->prepare("UPDATE kernel_workspace_attention_items SET source_state='resolved', updated_at=NOW() WHERE id=? AND tenant_id=? AND source_state='open'");
                                $update->execute([(int)$row['id'],$tenantId]);
                                if ($update->rowCount() === 1) $db->prepare('INSERT INTO kernel_workspace_attention_events (tenant_id,attention_item_id,event_type,actor_id,occurred_at) VALUES (?,?,' . $db->quote('resolved') . ',NULL,NOW())')->execute([$tenantId,(int)$row['id']]);
                            }
                        }
                        $db->commit();
                    } catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
                });
                $sources[] = $source;
            } catch (\Throwable $e) {
                $source['status'] = 'unavailable'; $source['complete'] = false; $sources[] = $source;
                $recordError = $e->getMessage();
                if (function_exists('write_log')) write_log('kernel_workspace_attention_reconcile_failed', 'warning', ['module_id'=>$moduleId, 'error'=>kernelWorkspaceAttentionShortError($e->getMessage(), 'reconcile failed')]);
            } finally {
                kernelWorkspaceAttentionRecordSource(
                    $db,
                    $tenantId,
                    (string)$moduleId,
                    (string)$source['status'],
                    $source['status'] === 'ok' ? null : ($recordError ?? ('Provider reported ' . $source['status']))
                );
                if ($had) kernel_request_context_set('_capability_call_context', $previous);
                else kernel_request_context_delete('_capability_call_context');
            }
        }
        kernelWorkspaceAttentionSourceState($sources, $user);
        return ['ok' => true, 'sources' => $sources];
    }
}

if (!function_exists('kernelWorkspaceAttentionAssignable')) {
    /**
     * Ask the OWNING application who may receive one of its concerns.
     * A module that does not declare workspace.attention.assignable@1 never guesses.
     *
     * @param array<string,mixed> $item row from the queue (scope array or scope_type/scope_ref)
     * @param array<string,mixed> $actor
     * @return array{ok:bool,assignees:list<array{kernel_user_id:int,kernel_user_source:string,label:string,role:string}>}
     */
    function kernelWorkspaceAttentionAssignable(array $item, array $actor, ?int $tenantId = null): array
    {
        $empty = ['ok' => false, 'assignees' => []];
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        if ($tenantId === null || $tenantId <= 0) return $empty;

        $moduleId = trim((string)($item['module_id'] ?? ''));
        $scope = is_array($item['scope'] ?? null) ? $item['scope'] : [];
        $scopeType = trim((string)($item['scope_type'] ?? ($scope['type'] ?? '')));
        $scopeRef = trim((string)($item['scope_ref'] ?? ($scope['ref'] ?? '')));
        $signalKey = trim((string)($item['signal_key'] ?? ''));
        $sourceRef = trim((string)($item['source_ref'] ?? ''));
        if ($moduleId === '' || $scopeType === '' || $scopeRef === '' || $signalKey === '' || $sourceRef === '') return $empty;

        $manifests = function_exists('getEnabledModules') ? getEnabledModules() : [];
        $declares = false;
        foreach ((array)($manifests[$moduleId]['capabilities']['exposes'] ?? []) as $expose) {
            if (is_array($expose) && (string)($expose['id'] ?? '') === 'workspace.attention.assignable@1') {
                $declares = true;
                break;
            }
        }
        if (!$declares) return $empty;

        $had = function_exists('kernel_request_context_has') && kernel_request_context_has('_capability_call_context');
        $previous = function_exists('kernel_request_context_get') ? kernel_request_context_get('_capability_call_context') : null;
        try {
            kernel_request_context_set('_capability_call_context', [
                'module' => 'kernel',
                'user' => $actor,
                'tenant_id' => $tenantId,
                'request_id' => function_exists('request_id') ? request_id() : null,
            ]);
            $result = app()->cap()->call($moduleId . '.workspace.attention.assignable@1', [
                'signal_key' => $signalKey,
                'scope_type' => $scopeType,
                'scope_ref' => $scopeRef,
                'source_ref' => $sourceRef,
            ], ['caller' => ['module' => 'kernel'], 'mode' => 'first']);
            if (!is_array($result) || ($result['status'] ?? '') !== 'ok' || !is_array($result['assignees'] ?? null)) return $empty;
            if (array_key_exists('version', $result) && (int)$result['version'] !== 1) return $empty;
            $assignees = [];
            $seen = [];
            foreach ($result['assignees'] as $candidate) {
                if (!is_array($candidate)) continue;
                $kernelUserId = (int)($candidate['kernel_user_id'] ?? 0);
                $source = trim((string)($candidate['kernel_user_source'] ?? ''));
                $label = trim((string)($candidate['label'] ?? ''));
                if ($kernelUserId <= 0 || $source === '' || $label === '') continue;
                $key = $kernelUserId . "\0" . $source;
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $assignees[] = [
                    'kernel_user_id' => $kernelUserId,
                    'kernel_user_source' => $source,
                    'label' => $label,
                    'role' => trim((string)($candidate['role'] ?? '')),
                ];
            }
            return ['ok' => true, 'assignees' => $assignees];
        } catch (\Throwable $e) {
            return $empty;
        } finally {
            if ($had) kernel_request_context_set('_capability_call_context', $previous);
            else kernel_request_context_delete('_capability_call_context');
        }
    }
}

if (!function_exists('kernelWorkspaceAttentionAssign')) {
    /**
     * Assign an open concern to a person the owning application named as eligible.
     * Kernel coordination state only: never writes to a module table and never grants permission.
     */
    function kernelWorkspaceAttentionAssign(int $itemId, int $assigneeKernelUserId, string $assigneeSource, array $actor, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $normalized = kernelWorkspaceActor($actor);
        if ($tenantId === null || $tenantId <= 0 || $itemId <= 0 || $normalized['id'] <= 0 || $normalized['role'] !== 'admin') {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $assigneeSource = trim($assigneeSource);
        if ($assigneeKernelUserId <= 0 || $assigneeSource === '') return ['ok' => false, 'error' => 'not_assignable'];
        $db = kernelWorkspaceDb($tenantId);
        if (!kernelWorkspaceAttentionTableExists($db)) return ['ok' => false, 'error' => 'unavailable'];
        try {
            $row = kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $itemId): ?array {
                $stmt = $db->prepare('SELECT * FROM kernel_workspace_attention_items WHERE id=? AND tenant_id=? LIMIT 1');
                $stmt->execute([$itemId, $tenantId]);
                $found = $stmt->fetch(PDO::FETCH_ASSOC);
                return is_array($found) ? $found : null;
            });
            if (!is_array($row) || (string)($row['source_state'] ?? '') !== 'open') {
                return ['ok' => false, 'error' => 'not_found'];
            }
            $eligible = kernelWorkspaceAttentionAssignable($row, $actor, $tenantId);
            $match = null;
            if (($eligible['ok'] ?? false) === true) {
                foreach ((array)($eligible['assignees'] ?? []) as $entry) {
                    if ((int)($entry['kernel_user_id'] ?? 0) === $assigneeKernelUserId
                        && (string)($entry['kernel_user_source'] ?? '') === $assigneeSource) {
                        $match = $entry;
                        break;
                    }
                }
            }
            if (!is_array($match)) return ['ok' => false, 'error' => 'not_assignable'];

            return kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $itemId, $assigneeKernelUserId, $assigneeSource, $match, $normalized): array {
                $db->beginTransaction();
                try {
                    $stmt = $db->prepare("SELECT source_state, assigned_kernel_user_id, assigned_kernel_user_source FROM kernel_workspace_attention_items WHERE id=? AND tenant_id=? FOR UPDATE");
                    $stmt->execute([$itemId, $tenantId]);
                    $current = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!is_array($current) || (string)($current['source_state'] ?? '') !== 'open') {
                        $db->rollBack();
                        return ['ok' => false, 'error' => 'not_found'];
                    }
                    $already = (int)($current['assigned_kernel_user_id'] ?? 0) === $assigneeKernelUserId
                        && (string)($current['assigned_kernel_user_source'] ?? '') === $assigneeSource;
                    if (!$already) {
                        $db->prepare('UPDATE kernel_workspace_attention_items SET assigned_kernel_user_id=?, assigned_kernel_user_source=?, assigned_at=NOW(), updated_at=NOW() WHERE id=? AND tenant_id=?')
                            ->execute([$assigneeKernelUserId, $assigneeSource, $itemId, $tenantId]);
                        $metadata = json_encode([
                            'assigned_kernel_user_id' => $assigneeKernelUserId,
                            'assigned_kernel_user_source' => $assigneeSource,
                            'label' => (string)($match['label'] ?? ''),
                            'role' => (string)($match['role'] ?? ''),
                        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        $db->prepare('INSERT INTO kernel_workspace_attention_events (tenant_id,attention_item_id,event_type,actor_id,occurred_at,metadata_json) VALUES (?,?,?,?,NOW(),?)')
                            ->execute([$tenantId, $itemId, 'assigned', $normalized['id'], $metadata]);
                    }
                    $db->commit();
                    return ['ok' => true, 'changed' => !$already];
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $e;
                }
            });
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'save_failed'];
        }
    }
}

if (!function_exists('kernelWorkspaceAttentionUnassign')) {
    /** Clear kernel assignment state and append one history event. */
    function kernelWorkspaceAttentionUnassign(int $itemId, array $actor, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $normalized = kernelWorkspaceActor($actor);
        if ($tenantId === null || $tenantId <= 0 || $itemId <= 0 || $normalized['id'] <= 0 || $normalized['role'] !== 'admin') {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $db = kernelWorkspaceDb($tenantId);
        if (!kernelWorkspaceAttentionTableExists($db)) return ['ok' => false, 'error' => 'unavailable'];
        try {
            return kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $itemId, $normalized): array {
                $db->beginTransaction();
                try {
                    $stmt = $db->prepare('SELECT assigned_kernel_user_id, assigned_kernel_user_source, assigned_at FROM kernel_workspace_attention_items WHERE id=? AND tenant_id=? FOR UPDATE');
                    $stmt->execute([$itemId, $tenantId]);
                    $current = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!is_array($current)) {
                        $db->rollBack();
                        return ['ok' => false, 'error' => 'not_found'];
                    }
                    $previousId = (int)($current['assigned_kernel_user_id'] ?? 0);
                    $previousSource = (string)($current['assigned_kernel_user_source'] ?? '');
                    $wasAssigned = $previousId > 0 || $previousSource !== '' || ($current['assigned_at'] ?? null) !== null;
                    if ($wasAssigned) {
                        $db->prepare("UPDATE kernel_workspace_attention_items SET assigned_kernel_user_id=NULL, assigned_kernel_user_source='', assigned_at=NULL, updated_at=NOW() WHERE id=? AND tenant_id=?")
                            ->execute([$itemId, $tenantId]);
                        $metadata = json_encode([
                            'assigned_kernel_user_id' => $previousId > 0 ? $previousId : null,
                            'assigned_kernel_user_source' => $previousSource,
                        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        $db->prepare('INSERT INTO kernel_workspace_attention_events (tenant_id,attention_item_id,event_type,actor_id,occurred_at,metadata_json) VALUES (?,?,?,?,NOW(),?)')
                            ->execute([$tenantId, $itemId, 'unassigned', $normalized['id'], $metadata]);
                    }
                    $db->commit();
                    return ['ok' => true, 'changed' => $wasAssigned];
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $e;
                }
            });
        } catch (\Throwable $e) {
            if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
            return ['ok' => false, 'error' => 'save_failed'];
        }
    }
}

if (!function_exists('kernelWorkspaceAttentionItems')) {
    function kernelWorkspaceAttentionItems(array $user, ?int $tenantId = null, array $filters = []): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $db = kernelWorkspaceDb($tenantId);
        if ($tenantId === null || !kernelWorkspaceAttentionTableExists($db)) return ['items'=>[], 'sources'=>kernelWorkspaceAttentionSourceState(null, $user)];
        $state = (string)($filters['state'] ?? 'open');
        if (!in_array($state, ['open','resolved','all'], true)) $state = 'open';
        $sql = 'SELECT * FROM kernel_workspace_attention_items WHERE tenant_id=:tenant';
        $params = [':tenant'=>$tenantId];
        if ($state !== 'all') { $sql .= ' AND source_state=:state'; $params[':state']=$state; }
        if (isset($filters['module_id']) && is_string($filters['module_id'])) { $sql .= ' AND module_id=:module'; $params[':module']=$filters['module_id']; }
        $assignedFilter = is_string($filters['assigned'] ?? null) ? trim($filters['assigned']) : '';
        if ($assignedFilter === 'me') {
            $identity = kernelWorkspaceActor($user);
            if ($identity['id'] > 0 && $identity['source'] !== '') {
                $sql .= ' AND assigned_kernel_user_id=:assigned_me_id AND assigned_kernel_user_source=:assigned_me_source';
                $params[':assigned_me_id'] = $identity['id'];
                $params[':assigned_me_source'] = $identity['source'];
            } else {
                $sql .= ' AND 1=0';
            }
        } elseif ($assignedFilter === 'unassigned') {
            $sql .= " AND (assigned_kernel_user_id IS NULL OR assigned_kernel_user_id=0) AND assigned_kernel_user_source=''";
        }
        $sql .= " ORDER BY CASE severity WHEN 'critical' THEN 1 WHEN 'warning' THEN 2 ELSE 3 END, first_seen_at ASC, id ASC LIMIT 1000";
        $rows = kernelWorkspaceWithKernelTable(static function () use ($db,$sql,$params) { $stmt=$db->prepare($sql); $stmt->execute($params); return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []; });
        $decls = kernelWorkspaceConnected($tenantId);
        $collection = kernelWorkspaceAttentionSourceState(null, $user);
        $allowedByModule = [];
        foreach ($collection as $source) {
            if (!is_array($source) || ($source['status'] ?? '') !== 'ok') continue;
            $allowedByModule[(string)$source['module']] = array_fill_keys(array_map('strval', (array)($source['source_refs'] ?? [])), true);
        }
        $items = [];
        foreach ($rows as $row) {
            $module = (string)$row['module_id'];
            // Once this request has collected sources, expose only records returned for this
            // actor. This prevents one branch-scoped administrator seeing another's queue rows.
            if ($collection !== [] && (!isset($allowedByModule[$module]) || !isset($allowedByModule[$module][(string)$row['source_ref']]))) continue;
            $items[] = [
                'id'=>(int)$row['id'], 'module_id'=>$module, 'module_label'=>(string)($decls[$module]['label'] ?? $module),
                'signal_key'=>(string)$row['signal_key'], 'source_ref'=>(string)$row['source_ref'], 'occurrence'=>(int)$row['occurrence'],
                'severity'=>(string)$row['severity'], 'title'=>(string)$row['title'], 'summary'=>(string)$row['summary'],
                'scope'=>['type'=>(string)$row['scope_type'],'ref'=>(string)$row['scope_ref'],'label'=>(string)$row['scope_label']],
                'destination_key'=>(string)$row['destination_key'], 'destination_ref'=>(string)$row['destination_ref'],
                'state'=>(string)$row['source_state'], 'acknowledged'=>$row['acknowledged_at'] !== null,
                'acknowledged_by'=>$row['acknowledged_by'] !== null ? (int)$row['acknowledged_by'] : null,
                'first_seen_at'=>(string)$row['first_seen_at'], 'last_seen_at'=>(string)$row['last_seen_at'],
                'source_as_of'=>$row['source_as_of'] !== null ? (string)$row['source_as_of'] : null,
                'assigned_kernel_user_id'=>isset($row['assigned_kernel_user_id']) && $row['assigned_kernel_user_id'] !== null ? (int)$row['assigned_kernel_user_id'] : null,
                'assigned_kernel_user_source'=>(string)($row['assigned_kernel_user_source'] ?? ''),
                'assigned_at'=>isset($row['assigned_at']) && $row['assigned_at'] !== null ? (string)$row['assigned_at'] : null,
                'assigned_label'=>'',
            ];
        }
        $assignedItems = [];
        foreach ($items as $index => $item) {
            if ((int)($item['assigned_kernel_user_id'] ?? 0) > 0) {
                $assignedItems[(int)$item['id']] = $index;
            }
        }
        if ($assignedItems !== []) {
            $ids = array_keys($assignedItems);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $eventRows = kernelWorkspaceWithKernelTable(static function () use ($db, $tenantId, $placeholders, $ids): array {
                $stmt = $db->prepare("SELECT attention_item_id, event_type, metadata_json FROM kernel_workspace_attention_events WHERE tenant_id=? AND event_type='assigned' AND attention_item_id IN ({$placeholders}) ORDER BY id DESC");
                $stmt->execute(array_merge([$tenantId], $ids));
                return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            });
            $pending = $assignedItems;
            foreach ($eventRows as $eventRow) {
                $itemId = (int)$eventRow['attention_item_id'];
                if (!isset($pending[$itemId])) continue;
                $meta = json_decode((string)($eventRow['metadata_json'] ?? ''), true);
                if (!is_array($meta)) continue;
                $index = $pending[$itemId];
                if ((int)($meta['assigned_kernel_user_id'] ?? 0) !== (int)($items[$index]['assigned_kernel_user_id'] ?? 0)
                    || (string)($meta['assigned_kernel_user_source'] ?? '') !== (string)($items[$index]['assigned_kernel_user_source'] ?? '')) {
                    continue;
                }
                $label = trim((string)($meta['label'] ?? ''));
                if ($label !== '') $items[$index]['assigned_label'] = $label;
                unset($pending[$itemId]);
            }
        }
        return ['items'=>$items, 'sources'=>kernelWorkspaceAttentionSourceState(null, $user)];
    }
}

if (!function_exists('kernelWorkspaceAttentionAcknowledge')) {
    function kernelWorkspaceAttentionAcknowledge(int $itemId, array $user, ?int $tenantId = null): array
    {
        return kernelWorkspaceAttentionSetAcknowledged($itemId, $user, $tenantId, true);
    }
}
if (!function_exists('kernelWorkspaceAttentionUnacknowledge')) {
    function kernelWorkspaceAttentionUnacknowledge(int $itemId, array $user, ?int $tenantId = null): array
    {
        return kernelWorkspaceAttentionSetAcknowledged($itemId, $user, $tenantId, false);
    }
}
if (!function_exists('kernelWorkspaceAttentionSetAcknowledged')) {
    function kernelWorkspaceAttentionSetAcknowledged(int $itemId, array $user, ?int $tenantId, bool $acknowledged): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        $actor = kernelWorkspaceActor($user);
        if ($tenantId === null || $itemId <= 0 || $actor['id'] <= 0 || !in_array((string)($user['role'] ?? ''), ['admin','superadmin'], true)) return ['ok'=>false,'error'=>'forbidden'];
        $db = kernelWorkspaceDb($tenantId);
        if (!kernelWorkspaceAttentionTableExists($db)) return ['ok'=>false,'error'=>'unavailable'];
        try {
            return kernelWorkspaceWithKernelTable(static function () use ($db,$tenantId,$itemId,$actor,$acknowledged): array {
                $db->beginTransaction();
                $stmt=$db->prepare('SELECT acknowledged_by, acknowledged_at FROM kernel_workspace_attention_items WHERE id=? AND tenant_id=? FOR UPDATE');
                $stmt->execute([$itemId,$tenantId]); $row=$stmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row)) { $db->rollBack(); return ['ok'=>false,'error'=>'not_found']; }
                $changed = $acknowledged ? $row['acknowledged_at'] === null : $row['acknowledged_at'] !== null;
                if ($changed) {
                    if ($acknowledged) $db->prepare('UPDATE kernel_workspace_attention_items SET acknowledged_by=?, acknowledged_at=NOW(), updated_at=NOW() WHERE id=? AND tenant_id=?')->execute([$actor['id'],$itemId,$tenantId]);
                    else $db->prepare('UPDATE kernel_workspace_attention_items SET acknowledged_by=NULL, acknowledged_at=NULL, updated_at=NOW() WHERE id=? AND tenant_id=?')->execute([$itemId,$tenantId]);
                    $event=$acknowledged?'acknowledged':'acknowledgement_cleared';
                    $db->prepare('INSERT INTO kernel_workspace_attention_events (tenant_id,attention_item_id,event_type,actor_id,occurred_at) VALUES (?,?,?,?,NOW())')->execute([$tenantId,$itemId,$event,$actor['id']]);
                }
                $db->commit(); return ['ok'=>true,'changed'=>$changed];
            });
        } catch (\Throwable $e) { if ($db instanceof PDO && $db->inTransaction()) $db->rollBack(); return ['ok'=>false,'error'=>'save_failed']; }
    }
}

if (!function_exists('kernelWorkspaceAttentionEvents')) {
    function kernelWorkspaceAttentionEvents(int $itemId, array $user, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? kernelWorkspaceTenantId();
        if ($tenantId === null || $itemId <= 0 || !in_array((string)($user['role'] ?? ''), ['admin','superadmin'], true)) return ['events'=>[]];
        $db=kernelWorkspaceDb($tenantId); if (!kernelWorkspaceAttentionTableExists($db)) return ['events'=>[]];
        $rows=kernelWorkspaceWithKernelTable(static function () use ($db,$tenantId,$itemId) {
            $stmt=$db->prepare('SELECT e.event_type,e.actor_id,e.occurred_at,e.metadata_json FROM kernel_workspace_attention_events e INNER JOIN kernel_workspace_attention_items i ON i.id=e.attention_item_id AND i.tenant_id=e.tenant_id WHERE e.tenant_id=? AND e.attention_item_id=? ORDER BY e.occurred_at DESC,e.id DESC LIMIT 20');
            $stmt->execute([$tenantId,$itemId]); return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        });
        $events=[]; foreach($rows as $row) $events[]=['event_type'=>(string)$row['event_type'],'actor_id'=>$row['actor_id']!==null?(int)$row['actor_id']:null,'occurred_at'=>(string)$row['occurred_at'],'metadata'=>$row['metadata_json']!==null?(json_decode((string)$row['metadata_json'],true) ?: null):null];
        return ['events'=>$events];
    }
}

if (!function_exists('kernelWorkspaceSafeDestinationRef')) {
    /** Only an opaque, URL-safe record reference is ever carried; anything else is dropped. */
    function kernelWorkspaceSafeDestinationRef(string $destinationRef): string
    {
        $destinationRef = trim($destinationRef);
        return preg_match('/\A[A-Za-z0-9._:\-]{1,191}\z/', $destinationRef) === 1 ? $destinationRef : '';
    }
}

if (!function_exists('kernelWorkspaceHandoffPayload')) {
    /**
     * Payload for <module>.workspace.handoff@1: the destination key, plus the record reference
     * ONLY when it is safe. An empty or unsafe reference leaves the key absent.
     *
     * @return array<string,string>
     */
    function kernelWorkspaceHandoffPayload(string $destinationKey, string $destinationRef = ''): array
    {
        $payload = ['destination_key' => $destinationKey];
        $safeRef = kernelWorkspaceSafeDestinationRef($destinationRef);
        if ($safeRef !== '') {
            $payload['destination_ref'] = $safeRef;
        }
        return $payload;
    }
}

if (!function_exists('kernelWorkspaceAttentionEnrichRow')) {
    /**
     * One durable concern row in the shape both the work queue and the module page render.
     * Eligible assignees are memoized per (module, scope) for this request.
     *
     * @param array<string,mixed> $item durable item from kernelWorkspaceAttentionItems()
     * @param array<string,array<string,mixed>> $assignableMemo
     * @return array<string,mixed>
     */
    function kernelWorkspaceAttentionEnrichRow(array $item, array $user, ?int $tenantId, string $base, array &$assignableMemo): array
    {
        $moduleId = (string)($item['module_id'] ?? '');
        $firstSeen = strtotime((string)($item['first_seen_at'] ?? ''));
        $ageSeconds = $firstSeen === false ? 0 : max(0, time() - $firstSeen);
        $age = $ageSeconds < 3600 ? max(1, (int)floor($ageSeconds / 60)) . ' min ago'
            : ($ageSeconds < 86400 ? (int)floor($ageSeconds / 3600) . ' hr ago'
                : (int)floor($ageSeconds / 86400) . ' days ago');
        $item['age_label'] = $age;
        $actionUrl = $base . '/workspaces/attention/' . rawurlencode($moduleId) . '/' . rawurlencode((string)($item['destination_key'] ?? ''));
        $safeRef = kernelWorkspaceSafeDestinationRef((string)($item['destination_ref'] ?? ''));
        if ($safeRef !== '') {
            $actionUrl .= '?ref=' . rawurlencode($safeRef);
        }
        $item['action_url'] = $actionUrl;
        $item['events'] = array_slice((array)(kernelWorkspaceAttentionEvents((int)($item['id'] ?? 0), $user, $tenantId)['events'] ?? []), 0, 5);
        $scope = is_array($item['scope'] ?? null) ? $item['scope'] : [];
        $scopeType = (string)($scope['type'] ?? '');
        $scopeRef = (string)($scope['ref'] ?? '');
        $memoKey = $moduleId . "\0" . $scopeType . "\0" . $scopeRef;
        if (!isset($assignableMemo[$memoKey])) {
            $assignableMemo[$memoKey] = kernelWorkspaceAttentionAssignable($item, $user, $tenantId);
        }
        $eligibility = $assignableMemo[$memoKey];
        $assignees = is_array($eligibility['assignees'] ?? null) ? $eligibility['assignees'] : [];
        $item['assignees'] = $assignees;
        $item['assignable'] = ($eligibility['ok'] ?? false) === true;
        $assignedId = (int)($item['assigned_kernel_user_id'] ?? 0);
        $assignedSource = (string)($item['assigned_kernel_user_source'] ?? '');
        if ($assignedId > 0 && trim((string)($item['assigned_label'] ?? '')) === '') {
            foreach ($assignees as $candidate) {
                if ((int)($candidate['kernel_user_id'] ?? 0) === $assignedId
                    && (string)($candidate['kernel_user_source'] ?? '') === $assignedSource) {
                    $item['assigned_label'] = (string)($candidate['label'] ?? '');
                    break;
                }
            }
        }
        if ($assignedId > 0 && trim((string)($item['assigned_label'] ?? '')) === '') {
            foreach ((array)($item['events'] ?? []) as $event) {
                $meta = is_array($event['metadata'] ?? null) ? $event['metadata'] : [];
                if ((string)($event['event_type'] ?? '') === 'assigned'
                    && (int)($meta['assigned_kernel_user_id'] ?? 0) === $assignedId
                    && (string)($meta['assigned_kernel_user_source'] ?? '') === $assignedSource
                    && trim((string)($meta['label'] ?? '')) !== '') {
                    $item['assigned_label'] = trim((string)$meta['label']);
                    break;
                }
            }
        }
        return $item;
    }
}

if (!function_exists('kernelWorkspaceWorkRows')) {
    /**
     * Flatten composed module summaries into ONE cross-application work queue.
     *
     * The kernel adds no meaning here: a row is the module's own concern, the module's own
     * headline and the module's own action label. Order is the module's declared order and then
     * the module's item order — the kernel does not rank or score work it does not understand, and
     * it does not add counts across applications (their units differ: periods, findings,
     * dispatches). Any module declaring `workspace.summary@1` contributes rows through this same
     * call; nothing below knows the names Daily Ledger, WMS or Attendance & Wages.
     *
     * @param list<array<string,mixed>> $attention entries from kernelWorkspaceAttention()
     * @return list<array<string,mixed>>
     */
    function kernelWorkspaceWorkRows(array $attention, string $base): array
    {
        $rows = [];
        foreach ($attention as $entry) {
            if (!is_array($entry) || (string)($entry['status'] ?? '') !== 'ok') {
                continue;
            }
            $moduleId = (string)($entry['module'] ?? '');
            if ($moduleId === '') {
                continue;
            }
            $moduleLabel = (string)($entry['label'] ?? $moduleId);
            $asOf = is_string($entry['as_of'] ?? null) ? $entry['as_of'] : null;
            $asOfLabel = kernelWorkspaceAsOfLabel($asOf);
            foreach ((array)($entry['items'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $destinationKey = (string)($item['destination_key'] ?? '');
                if ($destinationKey === '') {
                    continue;
                }
                $headline = (string)($item['headline'] ?? '');
                $label = (string)($item['label'] ?? '');
                $actionLabel = (string)($item['action_label'] ?? '');
                $actionUrl = $base . '/workspaces/attention/' . rawurlencode($moduleId) . '/' . rawurlencode($destinationKey);
                $destinationRef = kernelWorkspaceSafeDestinationRef((string)($item['destination_ref'] ?? ''));
                if ($destinationRef !== '') {
                    $actionUrl .= '?ref=' . rawurlencode($destinationRef);
                }
                $rows[] = [
                    'module' => $moduleId,
                    'module_label' => $moduleLabel,
                    'module_url' => $base . '/workspaces/module/' . rawurlencode($moduleId),
                    'key' => (string)($item['key'] ?? ''),
                    'severity' => (string)($item['severity'] ?? 'info'),
                    'headline' => $headline !== '' ? $headline : $label,
                    'context' => (string)($item['context'] ?? ''),
                    'action_label' => $actionLabel !== '' ? $actionLabel : $label,
                    'action_url' => $actionUrl,
                    'as_of_label' => $asOfLabel,
                ];
            }
        }
        return $rows;
    }
}

if (!function_exists('kernelWorkspacesWorkViewData')) {
    /**
     * View data for GET /workspaces/work — every concern the connected applications report for
     * this account, in one list, each row opening its own application.
     *
     * Built from the launcher's already-composed attention (one capability call per module, not
     * two): the kernel calls no module business table and holds no business rule. Applications
     * that are hidden from this account are omitted; an application that could not answer, or is
     * not connected yet, is reported as itself — never as "no work".
     *
     * @param array<string,mixed> $user
     * @param array<string,mixed> $filters optional filters: app, scope, severity, assigned
     * @return array<string,mixed>
     */
    function kernelWorkspacesWorkViewData(array $user, array $filters = []): array
    {
        $context = [];
        $data = kernelWorkspacesViewData($user, null, $context);
        $tenantId = kernelWorkspaceTenantId();
        $base = (string)$data['workspace_base'];
        $visibility = (array)($context['visibility'] ?? kernelWorkspaceVisibilityForActor($user, $tenantId));
        $reconciled = (array)($context['reconciled'] ?? []);
        $actorIdentity = (array)($context['actor'] ?? kernelWorkspaceActor($user));
        $view = (isset($filters['view']) && is_string($filters['view']) && trim($filters['view']) === 'all') ? 'all' : 'watching';
        $catalog = kernelWorkspaceSignalCatalog($tenantId);
        $prefs = kernelWorkspaceAttentionPrefs($user, $tenantId);
        $watchedSignals = [];
        $catalogCounts = [];
        foreach ($catalog as $signal) {
            $identity = $signal['module_id'] . '|' . $signal['key'];
            $watchedSignals[$identity] = array_key_exists($identity, $prefs)
                ? ((int)$prefs[$identity] === 1)
                : (bool)$signal['default_watch'];
            $catalogCounts[$identity] = 0;
        }
        $durableItems = [];
        // Eligibility is a module-owned answer. Memoize it per (module, scope) for this request so
        // a queue of many concerns in the same scope does not repeat the same capability call.
        $assignableMemo = [];
        foreach ((array)($context['attention_items'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $durableItems[] = kernelWorkspaceAttentionEnrichRow($item, $user, $tenantId, $base, $assignableMemo);
        }

        // The filter options and counts are derived from the authorized rows BEFORE filtering.
        $authorizedItems = $durableItems;
        $applicationsByKey = [];
        $scopesByKey = [];
        $anyAssignable = false;
        $assignedToMeCount = 0;
        $watchedItemCount = 0;
        $severityLabels = ['critical' => 'Critical', 'warning' => 'Warning', 'info' => 'Informational'];
        $severityCounts = array_fill_keys(array_keys($severityLabels), 0);
        foreach ($authorizedItems as $item) {
            if (($item['assignable'] ?? false) === true) {
                $anyAssignable = true;
            }
            if ((int)($item['assigned_kernel_user_id'] ?? 0) > 0
                && (int)($item['assigned_kernel_user_id'] ?? 0) === $actorIdentity['id']
                && (string)($item['assigned_kernel_user_source'] ?? '') === $actorIdentity['source']) {
                $assignedToMeCount++;
            }
            $itemSignalIdentity = (string)($item['module_id'] ?? '') . '|' . (string)($item['signal_key'] ?? '');
            if (isset($catalogCounts[$itemSignalIdentity])) {
                $catalogCounts[$itemSignalIdentity]++;
            }
            if ($watchedSignals[$itemSignalIdentity] ?? true) {
                $watchedItemCount++;
            }
            $moduleId = (string)($item['module_id'] ?? '');
            if ($moduleId === '') {
                continue;
            }
            if (!isset($applicationsByKey[$moduleId])) {
                $applicationsByKey[$moduleId] = [
                    'id' => $moduleId,
                    'label' => (string)($item['module_label'] ?? $moduleId),
                    'count' => 0,
                ];
            }
            $applicationsByKey[$moduleId]['count']++;
            $scope = is_array($item['scope'] ?? null) ? $item['scope'] : [];
            $scopeType = (string)($scope['type'] ?? '');
            $scopeRef = (string)($scope['ref'] ?? '');
            if ($scopeType !== '' && $scopeRef !== '') {
                $scopeKey = $moduleId . ':' . $scopeType . ':' . $scopeRef;
                if (!isset($scopesByKey[$scopeKey])) {
                    $scopeLabel = (string)($scope['label'] ?? '');
                    $scopesByKey[$scopeKey] = [
                        'key' => $scopeKey,
                        'module_id' => $moduleId,
                        'type' => $scopeType,
                        'ref' => $scopeRef,
                        'label' => $scopeLabel !== '' ? $scopeLabel : $scopeRef,
                        'count' => 0,
                    ];
                }
                $scopesByKey[$scopeKey]['count']++;
            }
            $severity = (string)($item['severity'] ?? '');
            if (isset($severityCounts[$severity])) {
                $severityCounts[$severity]++;
            }
        }
        $applications = array_values($applicationsByKey);
        $scopes = array_values($scopesByKey);
        $severities = [];
        foreach ($severityLabels as $value => $label) {
            $severities[] = ['value' => $value, 'label' => $label, 'count' => $severityCounts[$value]];
        }
        $assignments = $anyAssignable
            ? [['value' => 'me', 'label' => 'Assigned to me', 'count' => $assignedToMeCount]]
            : [];

        $selected = ['app' => '', 'scope' => '', 'severity' => '', 'assigned' => ''];
        if (isset($filters['app']) && is_string($filters['app'])) {
            $candidate = trim($filters['app']);
            if ($candidate !== '' && isset($applicationsByKey[$candidate])) {
                $selected['app'] = $candidate;
            }
        }
        if (isset($filters['scope']) && is_string($filters['scope'])) {
            $candidate = trim($filters['scope']);
            if ($candidate !== '' && isset($scopesByKey[$candidate])) {
                $selected['scope'] = $candidate;
            }
        }
        if (isset($filters['severity']) && is_string($filters['severity'])) {
            $candidate = trim($filters['severity']);
            if ($candidate !== '' && array_key_exists($candidate, $severityLabels)) {
                $selected['severity'] = $candidate;
            }
        }
        if (isset($filters['assigned']) && is_string($filters['assigned'])) {
            $candidate = trim($filters['assigned']);
            if (in_array($candidate, ['me', 'unassigned'], true)) {
                $selected['assigned'] = $candidate;
            }
        }

        $filteredItems = [];
        foreach ($authorizedItems as $item) {
            if ($view === 'watching') {
                $itemSignalIdentity = (string)($item['module_id'] ?? '') . '|' . (string)($item['signal_key'] ?? '');
                $isWatched = $watchedSignals[$itemSignalIdentity] ?? true;
                $assignedToActor = (int)($item['assigned_kernel_user_id'] ?? 0) > 0
                    && (int)($item['assigned_kernel_user_id'] ?? 0) === $actorIdentity['id']
                    && (string)($item['assigned_kernel_user_source'] ?? '') === $actorIdentity['source'];
                if (!$isWatched && !$assignedToActor) {
                    continue;
                }
            }
            if ($selected['app'] !== '' && (string)($item['module_id'] ?? '') !== $selected['app']) {
                continue;
            }
            if ($selected['severity'] !== '' && (string)($item['severity'] ?? '') !== $selected['severity']) {
                continue;
            }
            if ($selected['scope'] !== '') {
                $scope = is_array($item['scope'] ?? null) ? $item['scope'] : [];
                $itemScopeKey = (string)($item['module_id'] ?? '') . ':' . (string)($scope['type'] ?? '') . ':' . (string)($scope['ref'] ?? '');
                if ($itemScopeKey !== $selected['scope']) {
                    continue;
                }
            }
            if ($selected['assigned'] === 'me') {
                if ((int)($item['assigned_kernel_user_id'] ?? 0) <= 0
                    || (int)($item['assigned_kernel_user_id'] ?? 0) !== $actorIdentity['id']
                    || (string)($item['assigned_kernel_user_source'] ?? '') !== $actorIdentity['source']) {
                    continue;
                }
            } elseif ($selected['assigned'] === 'unassigned') {
                if ((int)($item['assigned_kernel_user_id'] ?? 0) > 0
                    || trim((string)($item['assigned_kernel_user_source'] ?? '')) !== '') {
                    continue;
                }
            }
            $filteredItems[] = $item;
        }

        $visibleAttention = [];
        $unavailable = [];
        $notConnected = [];
        foreach ((array)($data['workspace_attention'] ?? []) as $entry) {
            $moduleId = (string)($entry['module'] ?? '');
            if ($moduleId === '') {
                continue;
            }
            $visible = array_key_exists($moduleId, $visibility) ? (bool)$visibility[$moduleId] : true;
            if (!$visible) {
                continue;
            }
            $visibleAttention[] = $entry;
            $status = (string)($entry['status'] ?? 'unavailable');
            if ($status === 'unavailable') {
                $unavailable[] = [
                    'module' => $moduleId,
                    'label' => (string)($entry['label'] ?? $moduleId),
                    'url' => $base . '/workspaces/module/' . rawurlencode($moduleId),
                ];
            } elseif ($status === 'not_connected') {
                $notConnected[] = [
                    'module' => $moduleId,
                    'label' => (string)($entry['label'] ?? $moduleId),
                    'connect_url' => $base . '/workspaces/connect/' . rawurlencode($moduleId),
                ];
            }
        }

        // Individual-attention source failures are named too. Do not turn an unavailable source
        // into an empty-success message, and do not duplicate a summary-source state.
        foreach ((array)($reconciled['sources'] ?? []) as $source) {
            if (!is_array($source) || ($source['status'] ?? '') === 'ok') continue;
            $moduleId = (string)($source['module'] ?? '');
            if ($moduleId === '') continue;
            $target =& $unavailable;
            if (($source['status'] ?? '') === 'not_connected') $target =& $notConnected;
            if (array_filter($target, static fn(array $row): bool => ($row['module'] ?? '') === $moduleId)) { unset($target); continue; }
            if (($source['status'] ?? '') === 'not_connected') $target[]=['module'=>$moduleId,'label'=>(string)($source['label'] ?? $moduleId),'connect_url'=>$base.'/workspaces/connect/'.rawurlencode($moduleId)];
            else $target[]=['module'=>$moduleId,'label'=>(string)($source['label'] ?? $moduleId),'url'=>$base.'/workspaces/module/'.rawurlencode($moduleId)];
            unset($target);
        }

        $catalogGroups = [];
        $catalogGroupIndex = [];
        foreach ($catalog as $index => $signal) {
            // Awareness is a read-only digest, not a concern the admin can toggle on a watch list.
            if ((string)($signal['kind'] ?? '') === 'awareness') {
                continue;
            }
            $moduleId = $signal['module_id'];
            if (!isset($catalogGroupIndex[$moduleId])) {
                $catalogGroupIndex[$moduleId] = count($catalogGroups);
                $catalogGroups[] = [
                    'module_id' => $moduleId,
                    'module_label' => $signal['module_label'],
                    'watched_count' => 0,
                    'total_count' => 0,
                    'signals' => [],
                ];
            }
            $identity = $moduleId . '|' . $signal['key'];
            $isWatched = (bool)($watchedSignals[$identity] ?? $signal['default_watch']);
            $catalogGroups[$catalogGroupIndex[$moduleId]]['signals'][] = [
                'index' => $index,
                'key' => $signal['key'],
                'label' => $signal['label'],
                'description' => $signal['description'],
                'watched' => $isWatched,
                'count' => (int)($catalogCounts[$identity] ?? 0),
            ];
            $catalogGroups[$catalogGroupIndex[$moduleId]]['total_count']++;
            if ($isWatched) {
                $catalogGroups[$catalogGroupIndex[$moduleId]]['watched_count']++;
            }
        }

        return [
            'page_title' => 'Work — Workspaces',
            'workspace_attention_items' => $filteredItems,
            'workspace_attention_view' => $view,
            'workspace_attention_catalog' => $catalogGroups,
            'workspace_attention_filters' => [
                'applications' => $applications,
                'scopes' => $scopes,
                'severities' => $severities,
                'assignments' => $assignments,
            ],
            'workspace_attention_selected' => $selected,
            'workspace_attention_freshness' => (array)($context['freshness'] ?? kernelWorkspaceAttentionFreshness($user, $tenantId, $visibility, $reconciled)),
            'workspace_attention_counts' => [
                'total' => count($authorizedItems),
                'shown' => count($filteredItems),
                'critical' => (int)($severityCounts['critical'] ?? 0),
                'assigned_to_me' => $assignedToMeCount,
                'watching' => $watchedItemCount,
            ],
            'workspace_nav_open_count' => (int)($context['open_count'] ?? count($authorizedItems)),
            'workspace_attention_csrf' => app()->csrfToken(),
            'workspace_work_rows' => kernelWorkspaceWorkRows($visibleAttention, $base),
            'workspace_work_unavailable' => $unavailable,
            'workspace_work_not_connected' => $notConnected,
        ] + $data;
    }
}

if (!function_exists('kernelWorkspaceLauncherError')) {
    /**
     * A plain sentence for a ?error= returned by a connect or attention redirect.
     * Before this the launcher showed nothing at all, so a failed Connect looked like a no-op.
     */
    function kernelWorkspaceLauncherError(): string
    {
        $code = trim((string)($_GET['error'] ?? ''));
        if ($code === '') {
            return '';
        }
        if ($code === 'connect_token') {
            return 'That connection link has expired or was already used. Press Connect to try again.';
        }
        if ($code === 'connect_record') {
            return 'The connection could not be saved. Please try again.';
        }
        if ($code === 'connect_module' || $code === 'attention_module') {
            return 'That application is not available in this workspace.';
        }
        if ($code === 'module_not_visible') {
            return 'That application is not part of your workspace.';
        }
        if (str_starts_with($code, 'attention_')) {
            return 'That application could not open that item right now. Please try again.';
        }
        return '';
    }
}

if (!function_exists('kernelWorkspacesViewData')) {
    /**
     * View data for GET /workspaces — the launcher. Tiles compose manifest declarations, tenant
     * activation and visibility overrides; attention is obtained only from declared module-owned
     * summary capabilities. The kernel reads no module business table.
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    function kernelWorkspacesViewData(array $user, ?string $focusModule = null, ?array &$context = null): array
    {
        $tenantId = kernelWorkspaceTenantId();
        $connected = kernelWorkspaceConnected($tenantId);
        $actor = kernelWorkspaceActor($user);
        $visibility = kernelWorkspaceVisibilityForActor($user, $tenantId);
        $base = kernelWorkspacesBasePath();

        // One durable collection per request: every count and every module slice below is derived
        // from this single reconcile + item read, never re-queried per tile or per row.
        $catalog = kernelWorkspaceSignalCatalog($tenantId);
        $signalKinds = [];
        foreach ($catalog as $signal) {
            $signalKinds[$signal['module_id'] . '|' . $signal['key']] = (string)($signal['kind'] ?? 'attention');
        }
        $reconciled = kernelWorkspaceAttentionReconcile($user, $tenantId);
        $durable = kernelWorkspaceAttentionItems($user, $tenantId);
        $authorizedItems = [];
        $attentionItems = [];
        $awarenessItems = [];
        $moduleOpenCounts = [];
        $criticalCount = 0;
        $assignedToMeCount = 0;
        foreach ((array)($durable['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $moduleId = (string)($item['module_id'] ?? '');
            $visible = array_key_exists($moduleId, $visibility) ? (bool)$visibility[$moduleId] : true;
            if (!$visible) {
                continue;
            }
            $authorizedItems[] = $item;
            $signalIdentity = $moduleId . '|' . (string)($item['signal_key'] ?? '');
            // An unknown signal keeps today's behaviour: it is an open concern (attention).
            if (($signalKinds[$signalIdentity] ?? 'attention') === 'awareness') {
                $awarenessItems[] = $item;
                continue;
            }
            $attentionItems[] = $item;
            $moduleOpenCounts[$moduleId] = ($moduleOpenCounts[$moduleId] ?? 0) + 1;
            if ((string)($item['severity'] ?? '') === 'critical') {
                $criticalCount++;
            }
            if ((int)($item['assigned_kernel_user_id'] ?? 0) > 0
                && (int)($item['assigned_kernel_user_id'] ?? 0) === $actor['id']
                && (string)($item['assigned_kernel_user_source'] ?? '') === $actor['source']) {
                $assignedToMeCount++;
            }
        }
        $navOpenCount = count($attentionItems);
        $freshness = kernelWorkspaceAttentionFreshness($user, $tenantId, $visibility, $reconciled);
        $context = [
            'reconciled' => $reconciled,
            'durable' => $durable,
            'authorized_items' => $authorizedItems,
            'attention_items' => $attentionItems,
            'awareness_items' => $awarenessItems,
            'module_counts' => $moduleOpenCounts,
            'critical' => $criticalCount,
            'assigned_to_me' => $assignedToMeCount,
            'open_count' => $navOpenCount,
            'freshness' => $freshness,
            'visibility' => $visibility,
            'actor' => $actor,
        ];

        // At a glance: a read-only digest of declared awareness items, grouped in catalogue order.
        // No assignable capability is consulted here — awareness items are not concerns to assign.
        $awarenessByIdentity = [];
        foreach ($awarenessItems as $item) {
            $identity = (string)($item['module_id'] ?? '') . '|' . (string)($item['signal_key'] ?? '');
            $awarenessByIdentity[$identity][] = $item;
        }
        $awarenessGroups = [];
        $awarenessGroupIndex = [];
        foreach ($catalog as $signal) {
            if ((string)($signal['kind'] ?? '') !== 'awareness') {
                continue;
            }
            $identity = $signal['module_id'] . '|' . $signal['key'];
            if (empty($awarenessByIdentity[$identity])) {
                continue;
            }
            $moduleId = (string)$signal['module_id'];
            if (!isset($awarenessGroupIndex[$moduleId])) {
                $awarenessGroupIndex[$moduleId] = count($awarenessGroups);
                $awarenessGroups[] = [
                    'module_id' => $moduleId,
                    'module_label' => (string)$signal['module_label'],
                    'count' => 0,
                    'rows' => [],
                ];
            }
            $groupIndex = $awarenessGroupIndex[$moduleId];
            foreach ($awarenessByIdentity[$identity] as $item) {
                $destinationKey = (string)($item['destination_key'] ?? '');
                if ($destinationKey === '') {
                    continue;
                }
                $actionUrl = $base . '/workspaces/attention/' . rawurlencode($moduleId) . '/' . rawurlencode($destinationKey);
                $safeRef = kernelWorkspaceSafeDestinationRef((string)($item['destination_ref'] ?? ''));
                if ($safeRef !== '') {
                    $actionUrl .= '?ref=' . rawurlencode($safeRef);
                }
                $scope = is_array($item['scope'] ?? null) ? $item['scope'] : [];
                $asOf = $item['source_as_of'] ?? ($item['as_of'] ?? null);
                $awarenessGroups[$groupIndex]['rows'][] = [
                    'title' => (string)($item['title'] ?? ''),
                    'summary' => (string)($item['summary'] ?? ''),
                    'as_of_label' => kernelWorkspaceAsOfLabel(is_string($asOf) ? $asOf : null),
                    'action_url' => $actionUrl,
                    'scope_label' => (string)($scope['label'] ?? ''),
                ];
                $awarenessGroups[$groupIndex]['count']++;
            }
        }
        foreach ($awarenessGroups as &$group) {
            usort($group['rows'], static function (array $a, array $b): int {
                $byScope = strcmp((string)$a['scope_label'], (string)$b['scope_label']);
                return $byScope !== 0 ? $byScope : strcmp((string)$a['title'], (string)$b['title']);
            });
        }
        unset($group);

        $tiles = [];
        $hiddenCount = 0;
        foreach ($connected as $moduleId => $decl) {
            $visible = array_key_exists($moduleId, $visibility) ? (bool)$visibility[$moduleId] : true;
            if (!$visible) {
                $hiddenCount++;
                continue;
            }
            $tiles[] = [
                'module' => $moduleId,
                'label' => $decl['label'],
                'description' => $decl['description'],
                'icon' => $decl['icon'],
                'accent' => $decl['accent'],
                'section' => null,
                'url' => $base . '/workspaces/open/' . rawurlencode($moduleId),
            ];
        }

        $overrides = kernelWorkspacePresentationOverrides($tenantId);
        foreach ($tiles as &$tile) {
            $moduleId = $tile['module'];
            foreach (['label', 'description', 'icon', 'accent', 'section'] as $field) {
                $value = $overrides[$moduleId][$field] ?? null;
                if (is_string($value) && $value !== '') {
                    $tile[$field] = $value;
                }
            }
        }
        unset($tile);
        usort($tiles, static function (array $a, array $b) use ($connected, $overrides): int {
            $aModule = (string)$a['module'];
            $bModule = (string)$b['module'];
            $aOrder = $overrides[$aModule]['order'] ?? $connected[$aModule]['order'];
            $bOrder = $overrides[$bModule]['order'] ?? $connected[$bModule]['order'];
            return $aOrder === $bOrder ? strcmp($aModule, $bModule) : ($aOrder <=> $bOrder);
        });

        $seenLabels = [];
        foreach ($tiles as &$tile) {
            $labelKey = mb_strtolower(trim((string)$tile['label']));
            if (isset($seenLabels[$labelKey])) {
                $tile['label'] = $connected[$tile['module']]['label'];
                $labelKey = mb_strtolower(trim((string)$tile['label']));
            }
            $seenLabels[$labelKey] = true;
        }
        unset($tile);

        $tileGroups = [];
        $groupIndexes = [];
        // The card IS the application: its body is the module's own summary, and the app is the
        // source rather than the destination. Attention rows and tiles said the same thing twice,
        // so the card carries both — the work on top, "open the application" as a secondary link.
        $attention = kernelWorkspaceAttention($user, $connected, $tenantId);
        $attentionByModule = [];
        foreach ($attention as $entry) {
            $attentionByModule[(string)$entry['module']] = $entry;
        }
        foreach ($tiles as &$tile) {
            $entry = $attentionByModule[(string)$tile['module']] ?? null;
            $tile['status'] = is_array($entry) ? (string)$entry['status'] : 'unavailable';
            $tile['items'] = is_array($entry) ? $entry['items'] : [];
            $tile['as_of'] = is_array($entry) ? $entry['as_of'] : null;
            $tile['as_of_label'] = $tile['status'] === 'ok'
                ? kernelWorkspaceAsOfLabel(is_string($tile['as_of']) ? $tile['as_of'] : null)
                : '';
            $tile['open_count'] = (int)($moduleOpenCounts[(string)$tile['module']] ?? 0);
        }
        unset($tile);

        foreach ($tiles as $tile) {
            $section = trim((string)($tile['section'] ?? ''));
            if (!array_key_exists($section, $groupIndexes)) {
                $groupIndexes[$section] = count($tileGroups);
                $tileGroups[] = ['section' => $section, 'tiles' => []];
            }
            $tileGroups[$groupIndexes[$section]]['tiles'][] = $tile;
        }

        $emptyReason = '';
        if ($tenantId === null) {
            $emptyReason = 'no_tenant';
        } elseif ($connected === []) {
            $emptyReason = 'none_connected';
        } elseif ($tiles === []) {
            $emptyReason = 'all_hidden';
        }

        $orgLabel = kernelWorkspaceOrgLabel($tenantId);
        $nameParts = preg_split('/\s+/u', trim($actor['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = '';
        foreach (array_slice($nameParts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        if ($initials === '') {
            $initials = mb_strtoupper(mb_substr($actor['username'], 0, 1));
        }
        // One tab per application: clicking a module opens ITS view — every concern that
        // application reports for this account, on its own page (owner direction 2026-12-28).
        $focusModule = $focusModule !== null ? trim($focusModule) : '';
        $tabs = [];
        $focusTile = null;
        foreach ($tiles as $tile) {
            $isActive = $focusModule !== '' && (string)$tile['module'] === $focusModule;
            if ($isActive) {
                $focusTile = $tile;
            }
            $tabs[] = [
                'module' => (string)$tile['module'],
                'label' => (string)$tile['label'],
                'icon' => (string)$tile['icon'],
                'accent' => (string)$tile['accent'],
                'status' => (string)($tile['status'] ?? 'unavailable'),
                'active' => $isActive,
                'url' => $base . '/workspaces/module/' . rawurlencode((string)$tile['module']),
            ];
        }
        if ($focusModule !== '' && $focusTile === null) {
            $focusModule = '';
        }

        $focusAttention = null;
        $viewFreshness = $freshness;
        if ($focusModule !== '' && $focusTile !== null) {
            $moduleItems = array_values(array_filter(
                $attentionItems,
                static fn(array $item): bool => (string)($item['module_id'] ?? '') === $focusModule
            ));
            $focusTotal = count($moduleItems);
            $focusRows = [];
            $focusAssignableMemo = [];
            foreach (array_slice($moduleItems, 0, 50) as $item) {
                $focusRows[] = kernelWorkspaceAttentionEnrichRow($item, $user, $tenantId, $base, $focusAssignableMemo);
            }
            $focusAttention = [
                'items' => $focusRows,
                'total' => $focusTotal,
                'capped' => $focusTotal > 50,
            ];
            $viewFreshness = kernelWorkspaceAttentionFreshnessForModule($freshness, $focusModule);
        }

        $result = [
            'page_title' => $focusTile !== null ? (string)$focusTile['label'] . ' — Workspaces' : 'Workspaces',
            'workspace_doc_title' => $orgLabel !== '' ? 'Workspaces — ' . $orgLabel : 'Workspaces',
            'workspace_tiles' => $tiles,
            'workspace_tile_groups' => $tileGroups,
            'workspace_tile_count' => count($tiles),
            'workspace_tabs' => $tabs,
            'workspace_focus' => $focusModule,
            'workspace_focus_tile' => $focusTile,
            'workspace_attention_freshness' => $viewFreshness,
            'workspace_nav_open_count' => $navOpenCount,
            'workspace_attention_csrf' => app()->csrfToken(),
            'workspace_attention' => $attention,
            'workspace_awareness' => $awarenessGroups,
            'workspace_actor' => [
                'name' => $actor['name'],
                'username' => $actor['username'],
                'role' => $actor['role'],
                'role_label' => kernelWorkspaceRoleLabel($actor['role']),
                'source' => $actor['source'],
                'source_label' => kernelWorkspaceSourceLabel($actor['source']),
                'initials' => $initials,
            ],
            'workspace_org_label' => $orgLabel,
            'workspace_base' => $base,
            'workspace_body_class' => '',
            'workspace_asset_version' => kernelWorkspaceAssetVersion(),
            'workspace_empty_reason' => $emptyReason,
            'workspace_hidden_count' => $hiddenCount,
            'workspace_error' => kernelWorkspaceLauncherError(),
        ] + kernelWorkspacePresentationViewData($tenantId);
        if ($focusModule !== '' && $focusTile !== null && is_array($focusAttention)) {
            $result['workspace_focus_attention'] = $focusAttention;
        }
        return $result;
    }
}

if (!function_exists('kernelWorkspacesAccessViewData')) {
    /**
     * View data for GET /workspaces/access — the visibility fine-tuning screen.
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    function kernelWorkspacesAccessViewData(array $user): array
    {
        $tenantId = kernelWorkspaceTenantId();
        $connected = kernelWorkspaceConnected($tenantId);
        $actor = kernelWorkspaceActor($user);
        $db = kernelWorkspaceDb($tenantId);
        $tableReady = kernelWorkspaceVisibilityTableExists($db);
        $actorKey = $actor['source'] . ':' . kernelWorkspaceNormalizeUsername($actor['username']);

        $selfRows = [];
        foreach (kernelWorkspaceVisibilityRows($db, $actor['source'], $actor['username']) as $row) {
            $selfRows[$row['module_id']] = $row['is_visible'];
        }

        $myModules = [];
        foreach ($connected as $moduleId => $decl) {
            $myModules[] = [
                'module' => $moduleId,
                'label' => $decl['label'],
                'description' => $decl['description'],
                'checked' => array_key_exists($moduleId, $selfRows) ? $selfRows[$moduleId] : true,
            ];
        }

        // Connected-application state is composed from the kernel's pointer truth and the
        // module-owned summary contract. The kernel does not inspect module business tables.
        $summariesByModule = [];
        foreach (kernelWorkspaceAttention($user, $connected, $tenantId) as $summary) {
            $summariesByModule[(string)$summary['module']] = $summary;
        }
        $workspaceConnections = [];
        $modules = function_exists('getEnabledModules') ? getEnabledModules() : [];
        foreach ($connected as $moduleId => $decl) {
            $manifest = is_array($modules[$moduleId] ?? null) ? $modules[$moduleId] : [];
            $declaresSummary = false;
            foreach ((array)($manifest['capabilities']['exposes'] ?? []) as $expose) {
                if (is_array($expose) && (string)($expose['id'] ?? '') === 'workspace.summary@1') {
                    $declaresSummary = true;
                    break;
                }
            }
            if (!$declaresSummary) {
                continue;
            }
            $pointer = kernelWorkspaceConnectionFor($moduleId, $actor['id'], $tenantId, (string)$actor['source']);
            $isConnected = is_array($pointer) && (string)($pointer['status'] ?? '') === 'active';
            $status = $isConnected ? 'connected' : 'unlinked';
            if ((string)($summariesByModule[$moduleId]['status'] ?? '') === 'unavailable') {
                $status = 'unavailable';
            }
            $workspaceConnections[] = [
                'module' => $moduleId,
                'label' => (string)$decl['label'],
                'connected' => $isConnected,
                'status' => $status,
                'connect_url' => '/workspaces/connect/' . $moduleId,
            ];
        }

        $presentationOverrides = kernelWorkspacePresentationOverrides($tenantId);
        $presentationRows = [];
        foreach ($connected as $moduleId => $decl) {
            $overrideLabel = $presentationOverrides[$moduleId]['label'] ?? null;
            $overrideOrder = $presentationOverrides[$moduleId]['order'] ?? null;
            $overrideDescription = $presentationOverrides[$moduleId]['description'] ?? null;
            $overrideIcon = $presentationOverrides[$moduleId]['icon'] ?? null;
            $overrideAccent = $presentationOverrides[$moduleId]['accent'] ?? null;
            $overrideSection = $presentationOverrides[$moduleId]['section'] ?? null;
            $presentationRows[] = [
                'module' => $moduleId,
                'module_label' => $decl['label'],
                'description' => $decl['description'],
                'override_label' => $overrideLabel,
                'override_order' => $overrideOrder,
                'override_description' => $overrideDescription,
                'override_icon' => $overrideIcon,
                'override_accent' => $overrideAccent,
                'override_section' => $overrideSection,
                'effective_label' => $overrideLabel ?? $decl['label'],
                'effective_order' => $overrideOrder ?? $decl['order'],
                'effective_description' => $overrideDescription ?? $decl['description'],
                'effective_icon' => $overrideIcon ?? $decl['icon'],
                'effective_accent' => $overrideAccent ?? $decl['accent'],
                'effective_section' => $overrideSection,
            ];
        }

        // Grouped overrides for OTHER accounts (to review or reset).
        $grouped = [];
        foreach (kernelWorkspaceVisibilityRows($db) as $row) {
            $key = $row['user_source'] . ':' . kernelWorkspaceNormalizeUsername($row['user_username']);
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'source' => $row['user_source'],
                    'username' => $row['user_username'],
                    'source_label' => kernelWorkspaceSourceLabel($row['user_source']),
                    'is_self' => $key === $actorKey,
                    'shown' => [],
                    'hidden' => [],
                    'updated_by_source' => $row['updated_by_source'],
                    'updated_by_username' => $row['updated_by_username'],
                    'updated_by_label' => $row['updated_by_source'] !== ''
                        ? kernelWorkspaceSourceLabel($row['updated_by_source']) . ' · ' . $row['updated_by_username']
                        : $row['updated_by_username'],
                    'updated_at' => $row['updated_at'],
                ];
            }
            if ($row['is_visible']) {
                $grouped[$key]['shown'][] = kernelWorkspaceSourceLabel($row['module_id']);
            } else {
                $grouped[$key]['hidden'][] = kernelWorkspaceSourceLabel($row['module_id']);
            }
            if ($row['updated_at'] > $grouped[$key]['updated_at']) {
                $grouped[$key]['updated_by_source'] = $row['updated_by_source'];
                $grouped[$key]['updated_by_username'] = $row['updated_by_username'];
                $grouped[$key]['updated_by_label'] = $row['updated_by_source'] !== ''
                    ? kernelWorkspaceSourceLabel($row['updated_by_source']) . ' · ' . $row['updated_by_username']
                    : $row['updated_by_username'];
                $grouped[$key]['updated_at'] = $row['updated_at'];
            }
        }
        $otherAccounts = [];
        foreach ($grouped as $group) {
            if (!$group['is_self']) {
                $otherAccounts[] = $group;
            }
        }

        // Sources that can hold a workspace account: connected modules + the kernel.
        $sources = [];
        foreach ($connected as $moduleId => $decl) {
            $sources[] = ['source' => $moduleId, 'label' => $decl['label']];
        }
        $sources[] = ['source' => 'kernel', 'label' => 'Kernel OS'];

        $error = '';
        $errorCode = trim((string)($_GET['error'] ?? ''));
        if ($errorCode === 'source') {
            $error = 'Choose an account type from the list.';
        } elseif ($errorCode === 'username') {
            $error = 'Enter the username of the administrator account.';
        } elseif ($errorCode === 'save_failed') {
            $error = isset($_GET['settings_error'])
                ? 'Settings could not be saved.'
                : 'Workspace visibility could not be saved. Please try again.';
        } elseif ($errorCode === 'presentation_forbidden') {
            $error = 'Only a kernel administrator can change launcher presentation.';
        } elseif ($errorCode === 'presentation_label') {
            $error = 'Labels must be 1-60 characters.';
        } elseif ($errorCode === 'presentation_duplicate_label') {
            $error = 'That tile label is already used by another application.';
        } elseif ($errorCode === 'presentation_order') {
            $error = 'Order must be a whole number from 0 to 999.';
        } elseif ($errorCode === 'presentation_description') {
            $error = 'Descriptions must be 160 characters or fewer.';
        } elseif ($errorCode === 'presentation_section') {
            $error = 'Section names must be 40 characters or fewer.';
        } elseif ($errorCode === 'presentation_icon') {
            $error = 'Choose a supported icon.';
        } elseif ($errorCode === 'presentation_accent') {
            $error = 'Choose a supported colour accent.';
        } elseif ($errorCode === 'presentation_module') {
            $error = 'That application is not available in this workspace.';
        } elseif ($errorCode === 'settings_scheme') {
            $error = 'Choose Dark, Light or follow the system.';
        } elseif ($errorCode === 'settings_region') {
            $error = 'Enter a region such as en or en-PH.';
        } elseif ($errorCode === 'settings_url') {
            $error = 'Use an https:// address or a path that starts with a single /.';
        } elseif ($errorCode === 'settings_forbidden') {
            $error = 'Only a kernel administrator can change workspace settings.';
        } elseif ($errorCode === 'disconnect_module') {
            $error = 'That application is not connected to your workspace account.';
        } elseif ($errorCode === 'disconnect_failed') {
            $error = 'The application could not be disconnected. Please try again.';
        }

        $orgLabel = kernelWorkspaceOrgLabel($tenantId);

        return [
            'page_title' => 'Workspace visibility',
            'workspace_doc_title' => 'Workspace visibility' . ($orgLabel !== '' ? ' — ' . $orgLabel : ''),
            'workspace_base' => kernelWorkspacesBasePath(),
            'workspace_body_class' => '',
            'workspace_asset_version' => kernelWorkspaceAssetVersion(),
            'workspace_org_label' => $orgLabel,
            'workspace_actor' => [
                'name' => $actor['name'],
                'username' => $actor['username'],
                'role_label' => kernelWorkspaceRoleLabel($actor['role']),
                'source_label' => kernelWorkspaceSourceLabel($actor['source']),
            ],
            'workspace_access_modules' => $myModules,
            'workspace_connections' => $workspaceConnections,
            'workspace_access_can_override' => kernelWorkspaceActorCanConfigurePresentation($user),
            'workspace_access_settings_can_edit' => kernelWorkspaceActorCanConfigurePresentation($user),
            'workspace_settings_can_edit' => kernelWorkspaceActorCanConfigurePresentation($user),
            'workspace_access_overrides' => $presentationRows,
            'workspace_access_sources' => $sources,
            'workspace_access_other_accounts' => $otherAccounts,
            'workspace_access_table_ready' => $tableReady,
            'workspace_access_saved' => isset($_GET['saved']),
            'workspace_access_error' => $error,
        ] + kernelWorkspacePresentationViewData($tenantId);
    }
}


if (!function_exists('kernelWorkspacesManifestData')) {
    /**
     * Web app manifest for installing the workspace as one desktop/tablet icon.
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    function kernelWorkspacesManifestData(array $user): array
    {
        $org = kernelWorkspaceOrgLabel(kernelWorkspaceTenantId());
        $name = $org !== '' ? $org . ' Workspaces' : 'Workspaces';
        $base = kernelWorkspacesBasePath();
        return [
            'id' => $base . '/workspaces',
            'name' => $name,
            'short_name' => 'Workspaces',
            'description' => 'The unified entry point for the applications connected to this organization.',
            'start_url' => $base . '/workspaces',
            'scope' => $base . '/workspaces',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#0b1427',
            'theme_color' => '#0b1427',
            'icons' => [
                [
                    'src' => $base . '/assets/workspaces/icon-192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => $base . '/assets/workspaces/icon-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => $base . '/assets/workspaces/icon-maskable-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
            ],
        ];
    }
}

if (!function_exists('kernelWorkspaceAuthenticateSource')) {
    /**
     * Authenticate one account for ONE source through the kernel auth pipeline
     * (kernel.auth.authenticate@1). Module sources use the pipeline's "@<module>:<username>"
     * account convention; the kernel users table uses the bare username.
     *
     * @return array{user:array<string,mixed>,source:string}|null
     */
    function kernelWorkspaceAuthenticateSource(string $source, string $username, string $password): ?array
    {
        $source = trim($source);
        $username = trim($username);
        if ($source === '' || $username === '' || $password === '') {
            return null;
        }
        $probe = $source === 'kernel' ? $username : '@' . $source . ':' . $username;
        try {
            $result = app()->cap()->call('kernel.auth.authenticate@1', [
                'username' => $probe,
                'password' => $password,
            ], ['mode' => 'pipeline', 'strict_pipeline' => false]);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($result) || !is_array($result['user'] ?? null)) {
            return null;
        }
        $resultSource = trim((string)($result['source'] ?? ''));
        // A provider must only answer for the source that was asked for.
        if ($resultSource === '' || $resultSource !== $source) {
            return null;
        }
        return ['user' => $result['user'], 'source' => $resultSource];
    }
}

if (!function_exists('kernelWorkspaceLoginSources')) {
    /**
     * Sources the Workspaces sign-in tries, in order: the kernel users table first, then the
     * connected applications in their declared (tile) order.
     *
     * @return list<string>
     */
    function kernelWorkspaceLoginSources(?int $tenantId = null): array
    {
        $sources = ['kernel'];
        foreach (array_keys(kernelWorkspaceConnected($tenantId)) as $moduleId) {
            if (!in_array($moduleId, $sources, true)) {
                $sources[] = $moduleId;
            }
        }
        return $sources;
    }
}

if (!function_exists('kernelWorkspaceAuthenticate')) {
    /**
     * Direct Workspaces sign-in: try every sign-in source until one authenticates the
     * username/password. No module session is created — the workspace keeps its own session.
     *
     * @return array{user:array<string,mixed>,source:string}|null
     */
    function kernelWorkspaceAuthenticate(string $username, string $password, ?int $tenantId = null): ?array
    {
        foreach (kernelWorkspaceLoginSources($tenantId) as $source) {
            $auth = kernelWorkspaceAuthenticateSource($source, $username, $password);
            if ($auth !== null) {
                return $auth;
            }
        }
        return null;
    }
}

if (!function_exists('kernelWorkspacesLoginViewData')) {
    /**
     * View data for GET /workspaces/login — the direct Workspaces sign-in page.
     *
     * @param array{error?:string,username?:string} $state
     * @return array<string,mixed>
     */
    function kernelWorkspacesLoginViewData(array $state = []): array
    {
        $tenantId = kernelWorkspaceTenantId();
        $base = kernelWorkspacesBasePath();
        $orgLabel = kernelWorkspaceOrgLabel($tenantId);

        $apps = [];
        foreach (kernelWorkspaceConnected($tenantId) as $moduleId => $decl) {
            $apps[] = [
                'module' => $moduleId,
                'label' => $decl['label'],
                'url' => $base . $decl['entry'],
            ];
        }

        return [
            'page_title' => 'Sign in to Workspaces',
            'workspace_doc_title' => 'Sign in' . ($orgLabel !== '' ? ' — ' . $orgLabel : ''),
            'workspace_base' => $base,
            'workspace_body_class' => 'ws-login-page',
            'workspace_asset_version' => kernelWorkspaceAssetVersion(),
            'workspace_org_label' => $orgLabel,
            'workspace_login_error' => (string)($state['error'] ?? ''),
            'workspace_login_username' => (string)($state['username'] ?? ''),
            'workspace_login_apps' => $apps,
        ] + kernelWorkspacePresentationViewData($tenantId);
    }
}
