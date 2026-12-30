<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Http;

/** One safe rendering boundary for every Kernel OS HTML error response. */
final class KernelErrorRenderer
{
    /** @param array<string,mixed> $context */
    public static function render(int $status, array $context = []): string
    {
        $defaults = self::defaults($status);
        $data = array_replace($defaults, $context);
        $data['error_status'] = $status;
        $templateStatus = in_array($status, [403, 404, 500], true) ? $status : ($status === 503 ? 'maintenance' : 500);
        $template = (string)($data['template'] ?? ('pages/' . $templateStatus . '.disyl'));
        unset($data['template']);

        if (function_exists('app')) {
            try {
                $html = app()->render($template, $data);
                if (is_string($html) && trim($html) !== '') {
                    return $html;
                }
            } catch (\Throwable $ignored) {
                // Early boot and template failures deliberately use the self-contained shell.
            }
        }
        return self::fallback($status, $data);
    }

    /** @return array<string,mixed> */
    private static function defaults(int $status): array
    {
        return match ($status) {
            403 => ['page_title' => 'Access denied', 'not_found_title' => 'Access denied', 'not_found_body' => 'This request was refused before anything was changed.', 'error_action_label' => 'Go back', 'error_action_url' => '/'],
            404 => ['page_title' => 'Page not found', 'not_found_title' => 'We could not find that page.', 'not_found_body' => 'The address may be outdated or the page may have moved.', 'error_action_label' => 'Open home', 'error_action_url' => '/'],
            503 => ['page_title' => 'Service unavailable', 'not_found_title' => 'Service temporarily unavailable', 'not_found_body' => 'Please wait a moment and try again.', 'error_action_label' => 'Try again', 'error_action_url' => '/'],
            default => ['page_title' => 'Server error', 'not_found_title' => 'Something went wrong on our side.', 'not_found_body' => 'The error was recorded. Please try again safely.', 'error_action_label' => 'Try again', 'error_action_url' => '/'],
        };
    }

    /** @param array<string,mixed> $data */
    private static function fallback(int $status, array $data): string
    {
        $esc = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $title = $data['csrf_title'] ?? $data['not_found_title'] ?? $data['page_title'];
        $copy = $data['csrf_copy'] ?? $data['not_found_body'];
        $action = $data['error_action_label'] ?? ($status === 404 ? 'Open home' : 'Try again');
        $url = $data['error_action_url'] ?? '/';
        $secondaryLabel = $data['error_secondary_label'] ?? ($status === 403 ? 'Open home' : 'Go back');
        $secondaryUrl = $data['error_secondary_url'] ?? '/';
        $csrfAttr = isset($data['csrf_reason']) ? ' data-csrf-reason="' . $esc($data['csrf_reason']) . '"' : '';
        $reference = !empty($data['csrf_reference']) ? '<span>Reference <strong>' . $esc($data['csrf_reference']) . '</strong></span>' : '';
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $esc($data['page_title']) . ' · Ikabud</title>'
            . '<style>*{box-sizing:border-box}body{margin:0;padding:20px;min-height:100vh;display:grid;place-items:center;background:#edf3fb;color:#0f172a;font-family:system-ui,sans-serif}.kernel-error{width:min(760px,100%);padding:clamp(22px,5vw,42px);border:1px solid #d5deea;border-radius:24px;background:#fff;box-shadow:0 24px 60px #0f172a1f}.kernel-error-brand{display:flex;align-items:center;gap:14px}.kernel-error-brand img{width:76px;height:76px;object-fit:contain;border:1px solid #dbe3ee;border-radius:18px}.kernel-error-code{margin-top:24px;font-size:72px;font-weight:900;line-height:1;color:#cbd5e1}.kernel-error-title{font-size:clamp(28px,6vw,44px);line-height:1.08}.kernel-error-copy{color:#526077;line-height:1.7}.kernel-error-actions{margin-top:24px}.kernel-error-actions a{display:inline-block;padding:12px 18px;border-radius:10px;background:#2563eb;color:#fff;font-weight:700;text-decoration:none}.kernel-error-guidance{margin-top:24px;padding:15px;border-radius:12px;background:#f1f5f9}.kernel-error-status{color:#475569;font-weight:700}</style></head><body>'
            . '<main class="kernel-error kernel-error--' . $status . '" data-kernel-error="' . $status . '"' . $csrfAttr . ' aria-labelledby="kernel-error-title"><div class="kernel-error-brand"><img src="/assets/brand/ikabud-logo.png" alt="Ikabud Kernel OS logo"><strong>Ikabud · Kernel OS Recovery</strong></div><div class="kernel-error-code">' . $status . '</div><div class="kernel-error-status">HTTP ' . $status . '</div><h1 id="kernel-error-title" class="kernel-error-title">' . $esc($title) . '</h1><p class="kernel-error-copy">' . $esc($copy) . '</p><div class="kernel-error-actions"><a href="' . $esc($url) . '">' . $esc($action) . '</a> <a href="' . $esc($secondaryUrl) . '">' . $esc($secondaryLabel) . '</a></div><section class="kernel-error-guidance"><strong>What to do next</strong><p>Return to a trusted screen and try again. If this continues, contact your administrator.</p>' . $reference . '</section></main></body></html>';
    }
}
