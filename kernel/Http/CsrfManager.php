<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Http;

/**
 * CSRF token management — generate, rotate, validate, and render tokens.
 *
 * Extracted from App.php for testability and single responsibility.
 * Uses PHP sessions for token storage.
 *
 * @package Ikabud\Kernel\Http
 */
final class CsrfManager
{
    /**
     * HTTP status for a CSRF failure.
     *
     * 419 is a non-standard code that Apache 2.4 rewrites to HTTP 500, which made
     * every expired login/form submit look like a server crash. A standard 403 keeps
     * the true meaning (request refused before any mutation) on every web stack.
     */
    public const FAILURE_STATUS = 403;

    /**
     * Get or generate the current CSRF token.
     */
    public static function token(): string
    {
        self::ensureSession();
        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }

    /**
     * Rotate the CSRF token and optionally regenerate the session ID.
     */
    public static function rotate(bool $regenerateSessionId = false): string
    {
        self::ensureSession();
        if ($regenerateSessionId && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['_csrf_token'];
    }

    /**
     * Render a hidden HTML input field containing the CSRF token.
     */
    public static function field(): string
    {
        return '<input type="hidden" name="_token" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * True only when the current session already holds a token that matches the
     * presented one. Never creates a token, so a failure can tell an expired
     * session (no token) from a stale form (a token exists but differs).
     */
    public static function matches(mixed $token): bool
    {
        self::ensureSession();
        $expected = $_SESSION['_csrf_token'] ?? '';
        return is_string($token)
            && $token !== ''
            && is_string($expected)
            && $expected !== ''
            && hash_equals($expected, $token);
    }

    /**
     * 'expired' when the session holds no token (signed out or session gone),
     * 'invalid' when a token exists but the submitted one differs (stale form,
     * another tab, rotated token).
     */
    public static function failureReason(): string
    {
        self::ensureSession();
        $expected = $_SESSION['_csrf_token'] ?? '';
        return (is_string($expected) && $expected !== '') ? 'invalid' : 'expired';
    }

    /**
     * Validate the CSRF token from the current request input or header.
     *
     * On failure the kernel answers HTTP 403 (not 419 - Apache maps that
     * non-standard code to 500) with JSON for API/XHR callers and a full recovery
     * page for browser form submissions.
     *
     * @param callable(array): void|null $sendJson Optional JSON responder (kept for legacy callers)
     */
    public static function enforce(?callable $sendJson = null): void
    {
        $input = Input::get();
        $token = $input['_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!self::matches($token)) {
            self::respondFailure(self::failureReason(), $sendJson);
        }
    }

    /**
     * Send the one CSRF failure response contract shared by every kernel entry point.
     *
     * @param callable(array): void|null $sendJson
     */
    public static function respondFailure(string $reason = 'invalid', ?callable $sendJson = null, ?string $errorMessage = null): void
    {
        $reason = $reason === 'expired' ? 'expired' : 'invalid';
        $error = $errorMessage !== null && $errorMessage !== '' ? $errorMessage : 'Invalid CSRF token';
        $payload = self::failurePayload($reason, $error);
        $requestId = isset($payload['request_id']) ? (string)$payload['request_id'] : '';

        if (!headers_sent()) {
            http_response_code(self::FAILURE_STATUS);
            header('X-CSRF-Status: ' . $reason);
            if ($requestId !== '') {
                header('X-Request-Id: ' . $requestId);
            }
        }

        if ($sendJson !== null) {
            $sendJson($payload);
            exit;
        }

        if (self::wantsJsonResponse()) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        echo self::renderFailurePage($reason, $requestId);
        exit;
    }

    /**
     * @return array<string, mixed>
     */
    private static function failurePayload(string $reason, string $error): array
    {
        $expired = $reason === 'expired';
        $payload = [
            'ok' => false,
            'error' => $error,
            'code' => $expired ? 'csrf_session_expired' : 'csrf_token_invalid',
            'csrf_status' => $reason,
            'message' => $expired
                ? 'Your session expired. Reload the page and submit the form again.'
                : 'This form is out of date. Reload the page and submit the form again.',
        ];
        if (function_exists('request_id')) {
            $id = (string)request_id();
            if ($id !== '') {
                $payload['request_id'] = $id;
            }
        }
        return $payload;
    }

    private static function wantsJsonResponse(): bool
    {
        if (function_exists('kernel_is_api_request') && kernel_is_api_request()) {
            return true;
        }
        $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
        if ($path !== '' && RequestContext::matchIsApiRoute($path)) {
            return true;
        }
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        if (str_contains($accept, 'application/json') || str_contains($accept, '+json')) {
            return true;
        }
        if (strtolower(trim((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''))) === 'xmlhttprequest') {
            return true;
        }
        $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        return str_contains($contentType, 'application/json');
    }

    private static function renderFailurePage(string $reason, string $requestId): string
    {
        $expired = $reason === 'expired';
        $context = [
            'page_title' => $expired ? 'Session expired' : 'Form out of date',
            'csrf_reason' => $reason,
            'csrf_title' => $expired ? 'Your session expired before the form was sent.' : 'This form is no longer valid.',
            'csrf_copy' => $expired
                ? 'For your security, the form was stopped before it reached the server. Nothing was submitted and no changes were saved.'
                : 'The security token on this page no longer matches your session. Nothing was submitted and no changes were saved.',
            'csrf_status_label' => $expired ? 'Expired' : 'Out of date',
            'csrf_reference' => $requestId,
            'template' => 'pages/csrf-expired.disyl',
            'error_action_label' => 'Go back to the form',
            'error_action_url' => '/',
        ];
        return KernelErrorRenderer::render(self::FAILURE_STATUS, $context);
    }

    /**
     * Ensure a PHP session is active.
     */
    private static function ensureSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            self::ensureWritableSessionPath();
            session_start();
        }
    }

    private static function ensureWritableSessionPath(): void
    {
        if (function_exists('kernel_ensure_writable_session_path')) {
            kernel_ensure_writable_session_path();
            return;
        }

        $current = session_save_path();
        $path = $current !== '' ? $current : sys_get_temp_dir();

        if (is_dir($path) && is_writable($path)) {
            return;
        }

        $fallback = dirname(__DIR__, 2) . '/storage/sessions';
        if ((!is_dir($fallback) && !@mkdir($fallback, 0700, true)) || !is_writable($fallback)) {
            $fallback = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . '/ikabud-sessions';
            if (!is_dir($fallback)) {
                @mkdir($fallback, 0700, true);
            }
        }

        if (is_dir($fallback) && is_writable($fallback)) {
            session_save_path($fallback);
        }
    }
}
