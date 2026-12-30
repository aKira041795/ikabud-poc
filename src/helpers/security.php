<?php
/**
 * Security helpers — thin wrappers that delegate to kernel methods.
 * 
 * These exist so that legacy code calling csrfToken() / csrfField() / csrfEnforce()
 * still works, but the actual implementation lives in the kernel (App.php).
 */

declare(strict_types=1);

function csrfToken(): string
{
    return app()->csrfToken();
}

function csrfField(): string
{
    return app()->csrfField();
}

function csrfEnforce(): void
{
    app()->csrfEnforce();
}

function csrf_verify(): void
{
    app()->csrfEnforce();
}

function kernelUserIsKernelAdmin(array $user, array $roles = ['admin']): bool
{
    return $user !== []
        && (string)($user['source'] ?? '') === 'kernel'
        && in_array((string)($user['role'] ?? ''), $roles, true);
}

/**
 * Derive a CSRF token from a JWT auth cookie (Double Submit Cookie pattern).
 *
 * Uses HKDF-style derivation with the application secret to prevent
 * token forgery even if the raw cookie value is exposed:
 *
 *   hash_hmac('sha256', 'csrf|' . hash('sha256', $cookieValue), $appSecret)
 *
 * Falls back to the session-based token if no JWT cookie is present.
 *
 * @param string $cookieName The name of the JWT auth cookie to derive from.
 * @return string The derived CSRF token, or session token as fallback.
 */
function csrfTokenFromJwt(string $cookieName = 'attendance_wage_token'): string
{
    $cookieValue = $_COOKIE[$cookieName] ?? '';
    if ($cookieValue !== '') {
        // HKDF-style derivation: bind to app secret + cookie hash.
        //
        // The secret lives at 'app.jwt.secret' (config/app.php:26). This previously read
        // 'app.secret', which config never defines, so config() returned its default on every
        // call and the token was derived from the literal 'change-me-in-env' even on a correctly
        // configured deployment - leaving the cookie value as the only entropy and defeating the
        // reason this binds to an app secret at all. Verified 2026-12-08 by
        // tests/kernel_csrf_token_uses_configured_secret_test.php.
        // (kernel/JWT.php:46-48 already refuses to boot without a 32+ char JWT_SECRET, so the
        // fallback below is unreachable on a running deployment.)
        $appSecret = function_exists('config') ? (string)config('app.jwt.secret', 'change-me-in-env') : 'change-me-in-env';
        if ($appSecret === 'change-me-in-env' && function_exists('write_log')) {
            write_log('csrfTokenFromJwt: using default app secret — set JWT_SECRET in environment', 'warning');
        }
        return hash_hmac(
            'sha256',
            'csrf|' . hash('sha256', $cookieValue),
            $appSecret
        );
    }
    return csrfToken();
}

/**
 * Enforce CSRF token validation using a JWT-derived token.
 *
 * Reads the JWT cookie, re-derives the expected hash, and compares
 * against $_POST['_token'] or X-CSRF-Token header. Falls back to
 * session-based enforcement when the JWT cookie is absent.
 *
 * @param string $cookieName The name of the JWT auth cookie.
 */
function csrfEnforceFromJwt(string $cookieName = 'attendance_wage_token'): void
{
    $input = app()->input();
    $token = $input['_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || $token === '') {
        \Ikabud\Kernel\Http\CsrfManager::respondFailure('expired', null, 'Missing CSRF token');
    }
    $expected = csrfTokenFromJwt($cookieName);
    if (!hash_equals($expected, $token)) {
        \Ikabud\Kernel\Http\CsrfManager::respondFailure('invalid', null, 'Invalid CSRF token');
    }
}

/**
 * CSRF token for a module-owned FORM page.
 *
 * A module route POST is validated by the module guard against the token derived from that
 * module's JWT auth cookie (`csrfEnforceFromJwt`). Rendering `app()->csrfToken()` (the PHP
 * session token) on such a page produces a form that can never pass the guard: measured
 * 2026-12-27 in a browser — the Workspaces connect confirmation answered 403 for every module
 * whose user was signed in. Use this on any module page that posts to a module route.
 */
function moduleCsrfToken(string $moduleId): string
{
    $cookieName = moduleCsrfCookieName($moduleId);
    return $cookieName !== '' && (($_COOKIE[$cookieName] ?? '') !== '')
        ? csrfTokenFromJwt($cookieName)
        : csrfToken();
}

/** Enforce CSRF the same way the module guard does for a module route POST. */
function moduleCsrfEnforce(string $moduleId): void
{
    $cookieName = moduleCsrfCookieName($moduleId);
    if ($cookieName !== '' && (($_COOKIE[$cookieName] ?? '') !== '')) {
        csrfEnforceFromJwt($cookieName);
        return;
    }
    app()->csrfEnforce();
}

/**
 * The enabled module that owns a request path, or null for a kernel route.
 *
 * Module routes live at `/<module>/...` and `/admin/<module>/...`.
 */
function kernelModuleIdForPath(string $uri): ?string
{
    $path = parse_url($uri, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return null;
    }
    if (preg_match('#^/(?:admin/)?([A-Za-z0-9_\-]+)(?:/|$)#', $path, $m) !== 1) {
        return null;
    }
    $candidate = $m[1];
    $modules = function_exists('getEnabledModules') ? (array)getEnabledModules() : [];
    return isset($modules[$candidate]) ? $candidate : null;
}

/**
 * ONE CSRF rule for every state-changing request — the module rule when the path belongs to an
 * enabled module, the PHP-session rule for kernel routes.
 *
 * WHY THIS EXISTS (measured 2026-12-28): the kernel safety net in public/index.php enforced
 * `CsrfManager::enforce()` (PHP-session token) on every non-API POST, while the module guard in
 * executeModuleHandler enforced the JWT-derived token whenever the module's own auth cookie was
 * present. With that cookie in the browser NO token satisfied both gates: the session token passed
 * the safety net and failed the module guard, the derived token (which moduleCsrfToken() renders on
 * the Workspaces handoff page) failed the safety net first. Every Workspaces attention handoff
 * answered 403 "Form out of date" — e.g. POST /attendance-wage/workspace/redeem.
 *
 * Both gates must call `moduleCsrfEnforce()`/`kernelCsrfEnforceForPath()` and nothing else, so the
 * token a page renders (moduleCsrfToken) is always the token the request is checked against.
 */
function kernelCsrfEnforceForPath(string $uri): void
{
    $path = parse_url($uri, PHP_URL_PATH);
    $path = is_string($path) && $path !== '' ? $path : '/';

    // A module sign-in route keeps the session token: its page renders app()->csrfToken() (a
    // browser holding a stale module cookie is exactly the person who needs the sign-in form),
    // and the module guard exempts this same path. Measured 2026-12-28: applying the module rule
    // here answered a stale-cookie sign-in with 403 "Form out of date".
    if (preg_match('#^/(?:admin/)?[a-zA-Z0-9\-]+/auth/login$#', $path) === 1) {
        app()->csrfEnforce();
        return;
    }

    $moduleId = kernelModuleIdForPath($path);
    if ($moduleId !== null) {
        moduleCsrfEnforce($moduleId);
        return;
    }
    app()->csrfEnforce();
}

/** The auth cookie a module declares in its manifest (`auth_cookie`), or '' when none. */
function moduleCsrfCookieName(string $moduleId): string
{
    $modules = function_exists('getEnabledModules') ? (array)getEnabledModules() : [];
    return trim((string)($modules[$moduleId]['auth_cookie'] ?? ''));
}

function clearAuthCookie(string $cookieName): void
{
    setcookie($cookieName, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'secure' => is_https(),
        'samesite' => config('cookie.samesite', 'Strict'),
    ]);
}

/**
 * CSP nonce for inline script/style tags.
 *
 * Generates a per-request nonce value suitable for use as
 * `<script nonce="{csp_nonce}">` in DiSyL templates.
 *
 * When CSP_NONCE_MODE is enabled, the nonce is included in the
 * Content-Security-Policy header and 'unsafe-inline' is removed
 * from script-src. Templates must carry the matching nonce
 * attribute on every inline <script> tag.
 *
 * Migration path:
 *   1. Set CSP_NONCE_MODE=false (default) — current behavior
 *   2. Add nonce="{csp_nonce}" to all inline <script> tags
 *   3. Set CSP_NONCE_MODE=true — nonce enforces, unsafe-inline removed
 */
function csp_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        try {
            $nonce = bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            $nonce = bin2hex(uniqid('', true) . random_int(0, PHP_INT_MAX));
        }
    }
    return $nonce;
}

/**
 * Whether CSP nonce enforcement mode is active.
 * Controlled by CSP_NONCE_MODE env var (default: false).
 */
function csp_nonce_mode_enabled(): bool
{
    static $enabled = null;
    if ($enabled === null) {
        $raw = $_ENV['CSP_NONCE_MODE'] ?? $_ENV['APP_CSP_NONCE_MODE'] ?? '';
        $enabled = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }
    return $enabled;
}
