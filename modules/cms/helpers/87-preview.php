<?php

declare(strict_types=1);

/**
 * Return the current preview signing key. This is deliberately not cached so
 * key rotation takes effect for the next signature operation.
 */
function cmsPreviewSigningKey(): string
{
    return (string)($_ENV['APP_KEY'] ?? getenv('APP_KEY') ?: '');
}

function cmsPreviewSignaturePayload(int $tenantId, int $contentId, int $expiresAt): string
{
    return "v1|{$tenantId}|{$contentId}|{$expiresAt}";
}

function cmsPreviewSign(int $tenantId, int $contentId, int $expiresAt): string
{
    $key = cmsPreviewSigningKey();
    if ($key === '') {
        return '';
    }

    return hash_hmac('sha256', cmsPreviewSignaturePayload($tenantId, $contentId, $expiresAt), $key);
}

function cmsPreviewVerify(int $tenantId, int $contentId, int $expiresAt, string $sig): bool
{
    if ($sig === '' || $expiresAt < time()) {
        return false;
    }

    $expected = cmsPreviewSign($tenantId, $contentId, $expiresAt);
    return $expected !== '' && hash_equals($expected, $sig);
}

function cmsPreviewSignedUrl(int $contentId, int $ttlSeconds = 3600): string
{
    // Check the key before auth so a keyless installation always fails closed.
    if ($contentId <= 0 || cmsPreviewSigningKey() === '') {
        return '';
    }

    $user = cmsCtxUser();
    if (!is_array($user) || !cmsUserCan($user, 'content.preview')) {
        return '';
    }
    cmsRequireCap('content.preview');

    $expiresAt = time() + $ttlSeconds;
    $sig = cmsPreviewSign(cmsRuntimeTenantId(), $contentId, $expiresAt);
    if ($sig === '') {
        return '';
    }

    return '/cms/preview/' . $contentId . '?exp=' . $expiresAt . '&sig=' . rawurlencode($sig);
}

/** @return array<string, string> */
function cmsPublicPreviewHeaders(): array
{
    return [
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'Cache-Control' => 'private, no-store, max-age=0',
    ];
}

// Keep the public preview handler available when the CMS helper facade is
// loaded on its own (CLI/headless consumers do not load handlers.php).
require_once __DIR__ . '/../handlers/90-public.php';
