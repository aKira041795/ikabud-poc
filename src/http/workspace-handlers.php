<?php

declare(strict_types=1);

/**
 * Kernel Workspaces — the unified ADMIN entry point (/workspaces).
 *
 * Model A (owner direction 2026-12-24): the workspace is an application launcher. Each tile
 * opens the module's own login page in a NEW TAB through GET /workspaces/open/{module}; the
 * module's authentication, session and processes are untouched. Tile visibility per account is
 * fine tuning stored in kernel_workspace_visibility. It is NOT access control: hiding a tile
 * does not remove the account in that application.
 */

if (!function_exists('kernelWorkspaceRequireAdmin')) {
    /**
     * The workspace has its OWN sign-in: an unauthenticated visitor goes to /workspaces/login
     * (never through a module's login first). A signed-in non-administrator gets 403.
     *
     * @return array<string,mixed> the authenticated administrator, or exits
     */
    function kernelWorkspaceRequireAdmin(): array
    {
        $user = app()->user();
        if (!is_array($user)) {
            app()->redirect('/workspaces/login');
        }

        $role = (string)($user['role'] ?? '');
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            http_response_code(403);
            echo app()->render('pages/403.disyl', [
                'page_title' => 'Access denied',
                'not_found_title' => 'Workspaces are restricted',
                'not_found_body' => 'Workspaces are available to organization administrators. If you are an administrator, sign in at /workspaces/login with an administrator account.',
            ]);
            exit;
        }

        return $user;
    }
}

if (!function_exists('kernelWorkspacesNoStoreHeaders')) {
    /** The launcher is per-account: it must never be cached across administrators. */
    function kernelWorkspacesNoStoreHeaders(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

if (!function_exists('kernelWorkspaceAudit')) {
    /** Best-effort audit record for a visibility change (never fails the request). */
    function kernelWorkspaceAudit(string $action, string $targetSource, string $targetUsername, array $data): void
    {
        try {
            app()->cap()->call('kernel.audit.record@1', [
                'module' => '_kernel',
                'action' => $action,
                'entity_type' => 'workspace_visibility',
                'entity_id' => $targetSource . ':' . kernelWorkspaceNormalizeUsername($targetUsername),
                'new_data' => $data,
            ], ['mode' => 'first']);
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('kernel_workspace_visibility_audit_failed', 'warning', [
                    'action' => $action,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}

if (!function_exists('kernelHandlePageWorkspaces')) {
    /** GET /workspaces — the admin launcher (manifest tiles, no business data). */
    function kernelHandlePageWorkspaces(): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();
        echo app()->render('pages/workspaces.disyl', kernelWorkspacesViewData($user));
        exit;
    }
}

if (!function_exists('kernelHandleWorkspacesModule')) {
    /**
     * GET /workspaces/module/{module} — ONE application's view: every concern that application
     * reports for this account, on its own page, with the other applications one click away.
     *
     * The applications were previously all drawn together on the launcher; an administrator who
     * works in one application had to read past the other two. This is the same data,
     * segregated by application (owner direction 2026-12-28).
     */
    function kernelHandleWorkspacesModule(string $moduleId): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();
        $moduleId = trim($moduleId);

        $view = kernelWorkspacesViewData($user, $moduleId);
        if (($view['workspace_focus'] ?? '') !== $moduleId || ($view['workspace_focus_tile'] ?? null) === null) {
            // Not a visible application for this account — the launcher explains what is available.
            app()->redirect('/workspaces?error=module_not_visible');
        }
        echo app()->render('pages/workspaces-module.disyl', $view);
        exit;
    }
}

if (!function_exists('kernelHandleWorkspacesWork')) {
    /**
     * GET /workspaces/work — every concern the connected applications report for this account,
     * in one list, each row opening its own application. The kernel composes module-owned
     * summaries; it adds no ranking, no cross-application total and no business rule.
     */
    function kernelHandleWorkspacesWork(): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();
        $filters = [];
        foreach (['app', 'scope', 'severity', 'assigned'] as $key) {
            $value = $_GET[$key] ?? '';
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value !== '' && strlen($value) <= 255) {
                $filters[$key] = $value;
            }
        }
        echo app()->render('pages/workspaces-work.disyl', kernelWorkspacesWorkViewData($user, $filters));
        exit;
    }
}

if (!function_exists('kernelHandleWorkspacesAttentionCoordination')) {
    /** POST acknowledgement state owned by the kernel; business resolution remains module-owned. */
    function kernelHandleWorkspacesAttentionCoordination(bool $acknowledge): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();
        app()->csrfEnforce();
        $input = app()->input();
        $itemId = (int)($input['item_id'] ?? 0);
        $result = $acknowledge
            ? kernelWorkspaceAttentionAcknowledge($itemId, $user, kernelWorkspaceTenantId())
            : kernelWorkspaceAttentionUnacknowledge($itemId, $user, kernelWorkspaceTenantId());
        $target = kernelWorkspaceAttentionReturnRedirect($input['return'] ?? '');
        app()->redirect($target . '?' . (($result['ok'] ?? false) ? 'saved=1' : 'error=attention_coordination'));
    }
}

if (!function_exists('kernelHandleWorkspacesAttentionAcknowledge')) {
    function kernelHandleWorkspacesAttentionAcknowledge(): void
    {
        kernelHandleWorkspacesAttentionCoordination(true);
    }
}

if (!function_exists('kernelHandleWorkspacesAttentionUnacknowledge')) {
    function kernelHandleWorkspacesAttentionUnacknowledge(): void
    {
        kernelHandleWorkspacesAttentionCoordination(false);
    }
}

if (!function_exists('kernelHandleWorkspacesAttentionAssignment')) {
    /** POST assignment state owned by the kernel; eligibility and permission remain module-owned. */
    function kernelHandleWorkspacesAttentionAssignment(bool $assign): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();
        app()->csrfEnforce();
        $input = app()->input();
        $itemId = (int)($input['item_id'] ?? 0);
        $tenantId = kernelWorkspaceTenantId();
        if ($assign) {
            $assigneeId = 0;
            $assigneeSource = trim((string)($input['assignee_source'] ?? ''));
            $raw = $input['assignee'] ?? '';
            if (is_int($raw)) {
                $assigneeId = $raw;
            } elseif (is_string($raw)) {
                $raw = trim($raw);
                $pos = strrpos($raw, ':');
                if ($pos !== false) {
                    if ($assigneeSource === '') $assigneeSource = trim(substr($raw, 0, $pos));
                    $assigneeId = (int)substr($raw, $pos + 1);
                } else {
                    $assigneeId = (int)$raw;
                }
            }
            $result = kernelWorkspaceAttentionAssign($itemId, $assigneeId, $assigneeSource, $user, $tenantId);
        } else {
            $result = kernelWorkspaceAttentionUnassign($itemId, $user, $tenantId);
        }
        $target = kernelWorkspaceAttentionReturnRedirect($input['return'] ?? '');
        app()->redirect($target . '?' . (($result['ok'] ?? false) ? 'saved=1' : 'error=attention_assignment'));
    }
}

if (!function_exists('kernelHandleWorkspacesAttentionAssign')) {
    function kernelHandleWorkspacesAttentionAssign(): void
    {
        kernelHandleWorkspacesAttentionAssignment(true);
    }
}

if (!function_exists('kernelHandleWorkspacesAttentionUnassign')) {
    function kernelHandleWorkspacesAttentionUnassign(): void
    {
        kernelHandleWorkspacesAttentionAssignment(false);
    }
}

if (!function_exists('kernelHandleWorkspacesAttentionWatch')) {
    /** POST /workspaces/attention/watch — save or restore this administrator's personal watch list. */
    function kernelHandleWorkspacesAttentionWatch(): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();
        app()->csrfEnforce();
        $input = app()->input();
        $tenantId = kernelWorkspaceTenantId();
        $catalog = kernelWorkspaceSignalCatalog($tenantId);
        $action = trim((string)($input['action'] ?? 'save'));
        $prefs = [];
        if ($action === 'restore') {
            foreach ($catalog as $signal) {
                $prefs[$signal['module_id'] . '|' . $signal['key']] = null;
            }
        } else {
            $watch = $input['watch'] ?? [];
            $watch = is_array($watch) ? $watch : [];
            foreach ($catalog as $index => $signal) {
                $identity = $signal['module_id'] . '|' . $signal['key'];
                $raw = $watch[$index] ?? ($watch[(string)$index] ?? '0');
                $value = is_scalar($raw) ? trim((string)$raw) : '0';
                $prefs[$identity] = $value === '1' ? 1 : 0;
            }
        }
        $result = kernelWorkspaceAttentionSavePrefs($user, $prefs, $tenantId);
        $view = is_string($input['view'] ?? null) ? trim((string)$input['view']) : '';
        $target = '/workspaces/work';
        $query = [];
        if ($view === 'all' || $view === 'watching') {
            $query[] = 'view=' . $view;
        }
        if (($result['ok'] ?? false) !== true) {
            $query[] = 'error=attention_watch';
        }
        if ($query !== []) {
            $target .= '?' . implode('&', $query);
        }
        app()->redirect($target);
    }
}

if (!function_exists('kernelHandleWorkspacesLogin')) {
    /**
     * GET|POST /workspaces/login — the Workspaces sign-in. Direct and immediate: an administrator
     * signs in here and lands on the launcher; no module login is required first. The session is a
     * kernel-cookie workspace session carrying the authenticated account's identity — no module
     * session is created (tiles still open each module's own login).
     */
    function kernelHandleWorkspacesLogin(): void
    {
        kernelWorkspacesNoStoreHeaders();

        // Already signed in as an administrator → straight to the launcher.
        $current = app()->user();
        if (is_array($current) && in_array((string)($current['role'] ?? ''), ['admin', 'superadmin'], true)) {
            app()->redirect('/workspaces');
        }

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            echo app()->render('pages/workspaces-login.disyl', kernelWorkspacesLoginViewData());
            exit;
        }

        app()->csrfEnforce();
        $input = app()->input();
        $username = trim((string)($input['username'] ?? ''));
        $password = (string)($input['password'] ?? '');

        $rate = kernelConsumeLoginRateLimit('workspaces');
        if (!empty($rate['limited'])) {
            http_response_code(429);
            $retry = max(1, (int)($rate['retry_after'] ?? 0));
            $wait = $retry > 60 ? (int)ceil($retry / 60) . ' minute(s)' : $retry . ' second(s)';
            echo app()->render('pages/workspaces-login.disyl', kernelWorkspacesLoginViewData([
                'error' => 'Too many sign-in attempts. Please wait ' . $wait . ' and try again.',
                'username' => $username,
            ]));
            exit;
        }

        if ($username === '' || $password === '') {
            http_response_code(422);
            echo app()->render('pages/workspaces-login.disyl', kernelWorkspacesLoginViewData([
                'error' => 'Enter your username and password.',
                'username' => $username,
            ]));
            exit;
        }

        $auth = kernelWorkspaceAuthenticate($username, $password);
        if ($auth === null) {
            http_response_code(401);
            echo app()->render('pages/workspaces-login.disyl', kernelWorkspacesLoginViewData([
                'error' => 'That username and password did not match an account on this organization.',
                'username' => $username,
            ]));
            exit;
        }

        $authUser = $auth['user'];
        $role = (string)($authUser['role'] ?? '');
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            http_response_code(403);
            echo app()->render('pages/workspaces-login.disyl', kernelWorkspacesLoginViewData([
                'error' => 'Workspaces are for organization administrators. Sign in to your application from the links below.',
                'username' => $username,
            ]));
            exit;
        }

        $sub = trim((string)($authUser['sub'] ?? ''));
        $id = (int)($authUser['id'] ?? 0);
        if ($id <= 0 && $sub !== '' && preg_match('/:(\d+)$/', $sub, $m)) {
            $id = (int)$m[1];
        }
        $payload = [
            'sub' => $sub !== '' ? $sub : ($role . ':' . $id),
            'id' => $id,
            'username' => (string)($authUser['username'] ?? $username),
            'name' => (string)($authUser['full_name'] ?? $authUser['name'] ?? $username),
            'email' => (string)($authUser['email'] ?? ''),
            'role' => $role,
            'source' => $auth['source'],
            // Marks a Workspaces sign-in session (kernel cookie only — never a module cookie).
            'workspace_session' => true,
        ];
        if (isset($authUser['token_version'])) {
            $payload['token_version'] = (int)$authUser['token_version'];
        }

        $token = app()->jwt()->generate($payload);
        $cookieName = (string)config('app.cookie_name', 'app_token');
        setcookie($cookieName, $token, [
            'expires' => time() + (int)config('app.jwt.expiration', 86400),
            'path' => '/',
            'httponly' => true,
            'secure' => is_https(),
            'samesite' => config('cookie.samesite', 'Strict'),
        ]);
        // A successful sign-in clears the failed-attempt budget (same rule as module logins).
        if (function_exists('kernelResetLoginRateLimit')) {
            kernelResetLoginRateLimit('workspaces');
        }
        app()->csrfRotate(true);
        app()->redirect('/workspaces');
    }
}

if (!function_exists('kernelHandleWorkspacesLogout')) {
    /**
     * GET /workspaces/logout — end the Workspaces sign-in and return to the sign-in page.
     * It also clears the same-account module cookie when one exists (same rule as kernel logout).
     */
    function kernelHandleWorkspacesLogout(): void
    {
        $user = app()->user();
        clearAuthCookie((string)config('app.cookie_name', 'app_token'));
        $source = is_array($user) ? trim((string)($user['source'] ?? '')) : '';
        if ($source !== '' && $source !== 'kernel') {
            $enabled = function_exists('getEnabledModules') ? getEnabledModules() : [];
            $moduleCookie = trim((string)($enabled[$source]['auth_cookie'] ?? ''));
            if ($moduleCookie !== '') {
                clearAuthCookie($moduleCookie);
            }
        }
        app()->csrfRotate(true);
        app()->redirect('/workspaces/login');
    }
}

if (!function_exists('kernelHandleWorkspaceRedirect')) {
    /** GET /workspace — legacy alias kept so old links land on /workspaces. */
    function kernelHandleWorkspaceRedirect(): void
    {
        app()->redirect('/workspaces', 302);
    }
}

if (!function_exists('kernelHandleWorkspaceOpen')) {
    /**
     * GET /workspaces/open/{module} — re-validate the launch on every click, then send the new
     * tab to the module's own login page (entry declared in module.json).
     */
    function kernelHandleWorkspaceOpen(string $moduleId): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();

        $check = kernelWorkspaceLaunchCheck($user, $moduleId);
        if ($check['ok']) {
            app()->redirect($check['entry'], 302);
        }

        http_response_code((int)$check['status']);
        if ((int)$check['status'] === 403) {
            echo app()->render('pages/403.disyl', [
                'page_title' => 'Access denied',
                'not_found_title' => 'Application hidden from your workspace',
                'not_found_body' => $check['message'],
            ]);
        } else {
            echo app()->render('pages/404.disyl', [
                'page_title' => 'Not found',
                'not_found_title' => 'Application not available',
                'not_found_body' => $check['message'],
            ]);
        }
        exit;
    }
}

if (!function_exists('kernelHandleWorkspacesConnect')) {
    /** GET /workspaces/connect/{module} — begin the explicit module-owned connection ceremony. */
    function kernelHandleWorkspacesConnect(string $moduleId): void
    {
        $user = app()->user();
        $actor = is_array($user) ? kernelWorkspaceActor($user) : null;
        if (!is_array($actor) || $actor['id'] <= 0 || $actor['source'] === '' || $actor['username'] === '') {
            app()->redirect('/workspaces/login');
        }

        kernelWorkspacesNoStoreHeaders();
        $tenantId = kernelWorkspaceTenantId();
        $moduleId = trim($moduleId);
        $connected = kernelWorkspaceConnected($tenantId);
        if (!isset($connected[$moduleId])) {
            app()->redirect('/workspaces?error=connect_module');
        }

        $now = time();
        $claims = [
            'typ' => 'workspace_connect',
            'kernel_user_id' => $actor['id'],
            'kernel_user_source' => $actor['source'],
            // Displayed on the module's confirmation page, so the person can confirm the two
            // accounts are theirs. A source and an id ("daily-ledger #20") told them nothing.
            'kernel_user_name' => $actor['name'],
            'kernel_username' => $actor['username'],
            'module_id' => $moduleId,
            'tenant_id' => $tenantId,
            'nonce' => bin2hex(random_bytes(16)),
            'iat' => $now,
            // Signing in to the module is part of the ceremony and a person needs time to do it;
            // 120s expired mid-login (measured 2026-12-27). Still single-purpose and short-lived.
            'exp' => $now + 600,
        ];
        $encode = static function (string $value): string {
            return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        };
        $header = $encode((string)json_encode(['typ' => 'JWT', 'alg' => 'HS256'], JSON_UNESCAPED_SLASHES));
        $body = $encode((string)json_encode($claims, JSON_UNESCAPED_SLASHES));
        $secret = (string)config('app.jwt.secret', 'change-me-in-env');
        $signature = $encode(hash_hmac('sha256', $header . '.' . $body, $secret, true));
        $token = $header . '.' . $body . '.' . $signature;

        kernelWorkspaceAudit('workspace.connect.start', 'kernel', $actor['username'], ['module' => $moduleId]);
        $connectPath = (string)($connected[$moduleId]['connect_path'] ?? ('/' . $moduleId . '/workspace/connect'));
        app()->redirect($connectPath . '?connect_token=' . rawurlencode($token), 302);
    }
}

if (!function_exists('kernelHandleWorkspacesAttention')) {
    /** GET /workspaces/attention/{module}/{key} — request and POST a module-owned handoff. */
    function kernelHandleWorkspacesAttention(string $moduleId, string $key): void
    {
        $user = app()->user();
        $actor = is_array($user) ? kernelWorkspaceActor($user) : null;
        if (!is_array($actor) || $actor['id'] <= 0 || $actor['source'] === '' || $actor['username'] === '') {
            app()->redirect('/workspaces/login');
        }

        $moduleId = trim($moduleId);
        $connected = kernelWorkspaceConnected(kernelWorkspaceTenantId());
        if (!isset($connected[$moduleId])) {
            app()->redirect('/workspaces?error=attention_module');
        }

        $hadContext = function_exists('kernel_request_context_has')
            && kernel_request_context_has('_capability_call_context');
        $previousContext = function_exists('kernel_request_context_get')
            ? kernel_request_context_get('_capability_call_context') : null;
        try {
            kernel_request_context_set('_capability_call_context', [
                'module' => 'kernel',
                'user' => $user,
                'tenant_id' => kernelWorkspaceTenantId(),
                'request_id' => function_exists('request_id') ? request_id() : null,
            ]);
            $requestedRef = is_string($_GET['ref'] ?? null) ? $_GET['ref'] : '';
            $payload = function_exists('kernelWorkspaceHandoffPayload')
                ? kernelWorkspaceHandoffPayload($key, $requestedRef)
                : ['destination_key' => $key];
            $result = app()->cap()->call(
                $moduleId . '.workspace.handoff@1',
                $payload,
                ['caller' => ['module' => 'kernel'], 'mode' => 'first']
            );
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => 'unavailable'];
        } finally {
            if ($hadContext) kernel_request_context_set('_capability_call_context', $previousContext);
            else kernel_request_context_delete('_capability_call_context');
        }

        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            $error = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($result['error'] ?? 'unavailable')));
            app()->redirect('/workspaces?error=attention_' . ($error !== '' ? $error : 'unavailable'));
        }

        $code = (string)($result['code'] ?? '');
        $redeemUrl = (string)($result['redeem_url'] ?? '');
        if ($code === '' || !str_starts_with($redeemUrl, '/' . $moduleId . '/')) {
            app()->redirect('/workspaces?error=attention_invalid_response');
        }

        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        echo app()->render('pages/workspaces-handoff.disyl', [
            'page_title' => 'Continue to ' . (string)$connected[$moduleId]['label'],
            'module_label' => (string)$connected[$moduleId]['label'],
            'redeem_url' => $redeemUrl,
            'handoff_code' => $code,
            // The module guard validates the token that belongs to the module's own session: the
            // JWT-derived one when that module's auth cookie is in this browser, the PHP session
            // token otherwise. moduleCsrfToken() chooses exactly the way the guard does.
            // Measured 2026-12-27: with a Daily Ledger session open the redeem POST answered
            // 403 x-csrf-status=invalid because the page only carried the session token.
            'handoff_csrf_token' => function_exists('moduleCsrfToken')
                ? moduleCsrfToken($moduleId)
                : app()->csrfToken(),
        ]);
        exit;
    }
}

if (!function_exists('kernelHandleWorkspacesAccess')) {
    /**
     * GET|POST /workspaces/access — visibility fine tuning: the signed-in administrator's own
     * tiles, and per-account overrides for another administrator's account.
     */
    function kernelHandleWorkspacesAccess(): void
    {
        $user = kernelWorkspaceRequireAdmin();
        kernelWorkspacesNoStoreHeaders();

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST') {
            app()->csrfEnforce();
            $input = app()->input();
            $action = trim((string)($input['action'] ?? 'self'));
            $tenantId = kernelWorkspaceTenantId();
            $connected = kernelWorkspaceConnected($tenantId);
            $actor = kernelWorkspaceActor($user);

            if ($action === 'disconnect') {
                $moduleId = trim((string)($input['module'] ?? ''));
                $pointer = isset($connected[$moduleId])
                    ? kernelWorkspaceConnectionFor($moduleId, $actor['id'], $tenantId, (string)$actor['source'])
                    : null;
                if (!is_array($pointer) || (string)($pointer['status'] ?? '') !== 'active') {
                    app()->redirect('/workspaces/access?error=disconnect_module');
                }

                $hadContext = function_exists('kernel_request_context_has')
                    && kernel_request_context_has('_capability_call_context');
                $previousContext = function_exists('kernel_request_context_get')
                    ? kernel_request_context_get('_capability_call_context') : null;
                try {
                    kernel_request_context_set('_capability_call_context', [
                        'module' => 'kernel',
                        'user' => $user,
                        'tenant_id' => $tenantId,
                        'request_id' => function_exists('request_id') ? request_id() : null,
                    ]);
                    $result = app()->cap()->call(
                        $moduleId . '.workspace.disconnect@1',
                        [],
                        ['caller' => ['module' => 'kernel'], 'mode' => 'first']
                    );
                } catch (\Throwable $e) {
                    $result = ['ok' => false, 'error' => 'disconnect_failed'];
                } finally {
                    if ($hadContext) kernel_request_context_set('_capability_call_context', $previousContext);
                    else kernel_request_context_delete('_capability_call_context');
                }

                if (!is_array($result) || ($result['ok'] ?? false) !== true) {
                    app()->redirect('/workspaces/access?error=disconnect_failed');
                }
                kernelWorkspaceConnectionRevoke($moduleId, $actor['id'], 'kernel', $actor['username'], $tenantId, (string)$actor['source']);
                kernelWorkspaceAudit('workspace.connection.disconnect', 'kernel', $actor['username'], ['module' => $moduleId]);
                app()->redirect('/workspaces/access?saved=1');
            }

            if ($action === 'settings') {
                if (!kernelWorkspaceActorCanConfigurePresentation($user)) {
                    app()->redirect('/workspaces/access?error=settings_forbidden');
                }

                $logoUrl = $input['logo_url'] ?? null;
                $supportUrl = $input['support_url'] ?? null;
                $fields = [
                    'default_scheme' => $input['default_scheme'] ?? '',
                    'region' => $input['region'] ?? '',
                    'logo_url' => $logoUrl === '' ? null : $logoUrl,
                    'support_url' => $supportUrl === '' ? null : $supportUrl,
                ];
                $saved = kernelWorkspaceSaveSettings($fields, $user, $tenantId);
                if (!$saved['ok']) {
                    $errors = [
                        'settings_scheme' => 'settings_scheme',
                        'settings_region' => 'settings_region',
                        'settings_url' => 'settings_url',
                        'save_failed' => 'save_failed',
                    ];
                    $error = $errors[$saved['error'] ?? 'save_failed'] ?? 'save_failed';
                    app()->redirect('/workspaces/access?error=' . $error . '&settings_error=1');
                }

                $settings = $saved['settings'];
                kernelWorkspaceAudit('workspace.settings.save', 'kernel', $actor['username'], [
                    'default_scheme' => $settings['default_scheme'],
                    'region' => $settings['region'],
                    'logo_url' => $settings['logo_url'],
                    'support_url' => $settings['support_url'],
                ]);
                app()->redirect('/workspaces/access?saved=1');
            }

            if ($action === 'presentation') {
                if (!kernelWorkspaceActorCanConfigurePresentation($user)) {
                    app()->redirect('/workspaces/access?error=presentation_forbidden');
                }

                $moduleId = trim((string)($input['module'] ?? ''));
                $fields = [];
                foreach (['label', 'order', 'description', 'icon', 'accent', 'section'] as $field) {
                    $value = trim((string)($input[$field] ?? ''));
                    $fields[$field] = $value === '' ? null : $value;
                }

                $saved = kernelWorkspaceSavePresentationOverrideFields($moduleId, $fields, $tenantId);
                if (!$saved['ok']) {
                    $errorMap = [
                        'label_too_long' => 'presentation_label',
                        'label_duplicate' => 'presentation_duplicate_label',
                        'order_out_of_range' => 'presentation_order',
                        'description_too_long' => 'presentation_description',
                        'section_too_long' => 'presentation_section',
                        'invalid_icon' => 'presentation_icon',
                        'invalid_accent' => 'presentation_accent',
                        'module_not_available' => 'presentation_module',
                        'save_failed' => 'save_failed',
                    ];
                    $error = $errorMap[$saved['error'] ?? 'save_failed'] ?? 'save_failed';
                    app()->redirect('/workspaces/access?error=' . $error);
                }

                kernelWorkspaceAudit('workspace.presentation.save', 'kernel', $actor['username'], [
                    'module' => $moduleId,
                    'label' => $saved['label'] ?? null,
                    'order' => $saved['order'] ?? null,
                    'description' => $saved['description'] ?? null,
                    'icon' => $saved['icon'] ?? null,
                    'accent' => $saved['accent'] ?? null,
                    'section' => $saved['section'] ?? null,
                ]);
                app()->redirect('/workspaces/access?saved=1');
            }

            $source = $actor['source'];
            $username = $actor['username'];

            if ($action === 'other' || $action === 'reset_other') {
                $source = trim((string)($input['target_source'] ?? ''));
                $username = trim((string)($input['target_username'] ?? ''));
                $allowedSources = array_keys($connected);
                $allowedSources[] = 'kernel';
                if ($source === '' || !in_array($source, $allowedSources, true)) {
                    app()->redirect('/workspaces/access?error=source');
                }
                if ($username === '' || mb_strlen($username) > 190 || preg_match('/[\x00-\x1F\x7F]/', $username) === 1) {
                    app()->redirect('/workspaces/access?error=username');
                }
            }

            if ($action === 'reset_other') {
                $reset = kernelWorkspaceResetVisibility($source, $username, $tenantId);
                if ($reset['ok']) {
                    kernelWorkspaceAudit('workspace.visibility.reset', $source, $username, ['reset' => true]);
                }
                app()->redirect('/workspaces/access?' . ($reset['ok'] ? 'saved=1' : 'error=save_failed'));
            }

            $posted = $input['modules'] ?? [];
            $posted = is_array($posted) ? array_map('strval', $posted) : [];
            $visibleByModule = [];
            foreach ($connected as $moduleId => $decl) {
                $visibleByModule[$moduleId] = in_array($moduleId, $posted, true);
            }

            $saved = kernelWorkspaceSaveVisibility($user, $source, $username, $visibleByModule, $tenantId);
            if (!$saved['ok']) {
                http_response_code(422);
                $data = kernelWorkspacesAccessViewData($user);
                $data['workspace_access_error'] = $saved['error'];
                echo app()->render('pages/workspaces-access.disyl', $data);
                exit;
            }

            kernelWorkspaceAudit('workspace.visibility.save', $source, $username, $visibleByModule);
            app()->redirect('/workspaces/access?saved=1');
        }

        echo app()->render('pages/workspaces-access.disyl', kernelWorkspacesAccessViewData($user));
        exit;
    }
}

if (!function_exists('kernelHandleWorkspacesManifest')) {
    /** GET /workspaces/manifest.webmanifest — installable web-app manifest (one icon). */
    function kernelHandleWorkspacesManifest(): void
    {
        kernelWorkspacesNoStoreHeaders();
        header('Content-Type: application/manifest+json; charset=utf-8');
        // Soft identity: the browser fetches the manifest with cookies while signed in; an
        // unauthenticated fetch still receives a valid manifest with a generic name.
        $user = app()->user();
        $data = kernelWorkspacesManifestData(is_array($user) ? $user : []);
        if (!is_array($user) || !in_array((string)($user['role'] ?? ''), ['admin', 'superadmin'], true)) {
            $data['name'] = 'Workspaces';
        }
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!function_exists('kernelHandleWorkspacesServiceWorker')) {
    /**
     * GET /workspaces/sw.js — minimal pass-through service worker. It NEVER caches responses:
     * its only job is to make the launcher installable as one icon; a cached launcher must never
     * be served across administrators. Service-Worker-Allowed lets the registration scope be
     * /workspaces (the launcher URL has no trailing slash, so the default /workspaces/ scope
     * would not control it).
     */
    function kernelHandleWorkspacesServiceWorker(): void
    {
        $scope = kernelWorkspacesBasePath() . '/workspaces';
        header('Content-Type: text/javascript; charset=utf-8');
        header('Service-Worker-Allowed: ' . $scope);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo "// Kernel Workspaces service worker — network only, nothing is cached.\n"
            . "self.addEventListener('install', function () { self.skipWaiting(); });\n"
            . "self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });\n"
            . "self.addEventListener('fetch', function () { /* pass through to the network */ });\n";
        exit;
    }
}
