<?php

declare(strict_types=1);

/**
 * Settings storage boundary for secret / credential fields.
 *
 * A field is treated as secret when the module manifest declares it as
 * `type: password|secret`, sets `sensitive: true` / `secret: true`, or its key
 * name is credential-shaped (e.g. `*_api_key`, `*_secret`, `*_password`,
 * `*_token`). The credential-shaped key rule is the safety net for keys that
 * are not yet declared in a manifest (`search_grounding_api_key`, legacy keys).
 *
 * Every settings write path (`saveTenantModuleSettings`,
 * `saveTenantModuleSettingsForTenant`, `saveModuleSettings`) runs
 * `moduleSettingsPrepareSecretWrites()`:
 *   - plaintext values are encrypted at rest (AES-256-GCM envelope JSON);
 *   - an encrypted envelope that decrypts to the same plaintext is preserved
 *     byte-identically, so an untouched settings form does not churn the
 *     stored ciphertext;
 *   - a masked placeholder (`***...`) is never persisted;
 *   - encryption failure aborts the save instead of storing plaintext.
 *
 * Every settings read path (`getModuleSettings`, `getModuleSettingsForTenant`)
 * runs `moduleSettingsDecryptSecrets()`, so existing consumers keep receiving
 * plaintext credentials. Admin/API responses must use
 * `moduleSettingsMaskSettings()` (or `moduleSettingsMaskValue()`), and audit
 * payloads must use `moduleSettingsRedactAuditData()`.
 */

/**
 * Normalise a settings key for matching.
 */
function moduleSettingsNormalizeKeyName(string $key): string
{
    return strtolower(trim($key));
}

/**
 * Whether a settings key name looks like a credential.
 *
 * Suffix match catches `*_api_key`, `*_api_secret`, `*_secret`, `*_secret_key`,
 * `*_password`, `*_token`, `*_private_key`, `*_credential`. The `*_env` suffix
 * convention holds env-var NAMES (not secrets) and is excluded.
 */
function moduleSettingsIsSecretKeyName(string $key): bool
{
    $normalized = moduleSettingsNormalizeKeyName($key);
    if ($normalized === '') {
        return false;
    }

    if (preg_match('/(?:^|_)(?:api_?key|api_?secret|secret|secret_key|password|passwd|token|private_key|private_key_pem|credential)$/', $normalized) === 1) {
        return true;
    }

    if (str_ends_with($normalized, '_env')) {
        return false;
    }

    return preg_match('/(?:api_?key|api_?secret|secret_key|private_key)/', $normalized) === 1;
}

/**
 * Whether a value is a masked placeholder produced by a read API (`***abcd`).
 */
function moduleSettingsIsMaskedPlaceholder(mixed $value): bool
{
    return is_string($value) && preg_match('/^\*{3,}/', trim($value)) === 1;
}

/**
 * Locate a module manifest without invoking module discovery (settings reads
 * can run while discovery is still in progress).
 */
function moduleSettingsManifestPath(string $moduleId): ?string
{
    $moduleId = trim($moduleId);
    if ($moduleId === '' || preg_match('/^[A-Za-z0-9._-]+$/', $moduleId) !== 1) {
        return null;
    }

    $base = defined('BASE_PATH') ? BASE_PATH . '/modules' : dirname(__DIR__, 2) . '/modules';
    $direct = $base . '/' . $moduleId . '/module.json';
    if (is_file($direct)) {
        return $direct;
    }

    $nested = glob($base . '/*/' . $moduleId . '/module.json', GLOB_NOSORT);
    if (is_array($nested) && $nested !== [] && is_file($nested[0])) {
        return $nested[0];
    }

    return null;
}

/**
 * @return list<array<string, mixed>>
 */
function moduleSettingsManifestFields(string $moduleId): array
{
    static $cache = [];
    if (array_key_exists($moduleId, $cache)) {
        return $cache[$moduleId];
    }

    $fields = [];
    $path = moduleSettingsManifestPath($moduleId);
    if ($path !== null) {
        $decoded = json_decode((string)@file_get_contents($path), true);
        if (is_array($decoded) && is_array($decoded['settings_fields'] ?? null)) {
            foreach ($decoded['settings_fields'] as $field) {
                if (is_array($field)) {
                    $fields[] = $field;
                }
            }
        }
    }

    return $cache[$moduleId] = $fields;
}

/**
 * Declared secret keys for a module (manifest-declared + credential-shaped names).
 *
 * @return list<string>
 */
function moduleSettingsSecretKeys(string $moduleId): array
{
    static $cache = [];
    if (isset($cache[$moduleId])) {
        return $cache[$moduleId];
    }

    $keys = [];
    foreach (moduleSettingsManifestFields($moduleId) as $field) {
        $key = trim((string)($field['key'] ?? ''));
        if ($key === '') {
            continue;
        }
        $type = strtolower(trim((string)($field['type'] ?? 'text')));
        $declared = in_array($type, ['password', 'secret'], true)
            || !empty($field['sensitive'])
            || !empty($field['secret']);
        if ($declared || moduleSettingsIsSecretKeyName($key)) {
            $keys[$key] = true;
        }
    }

    return $cache[$moduleId] = array_keys($keys);
}

/**
 * Whether the given setting key is secret for the given module.
 */
function moduleSettingsIsSecretKey(string $moduleId, string $key): bool
{
    if (moduleSettingsIsSecretKeyName($key)) {
        return true;
    }

    return in_array($key, moduleSettingsSecretKeys($moduleId), true);
}

/**
 * Decode an encrypted envelope from a stored value.
 *
 * @return array{ciphertext:string,iv:string,tag:string,key_id?:string}|null
 */
function moduleSettingsEnvelopeFromValue(mixed $value): ?array
{
    if (is_array($value)) {
        $decoded = $value;
    } elseif (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed[0] !== '{') {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return null;
        }
    } else {
        return null;
    }

    foreach (['ciphertext', 'iv', 'tag'] as $required) {
        if (!isset($decoded[$required]) || !is_string($decoded[$required]) || $decoded[$required] === '') {
            return null;
        }
    }

    return $decoded;
}

function moduleSettingsIsEnvelope(mixed $value): bool
{
    return moduleSettingsEnvelopeFromValue($value) !== null;
}

/**
 * Encrypt one secret plaintext value into the stored envelope string.
 *
 * @throws RuntimeException when encryption is unavailable/fails — callers must
 *                          not fall back to storing plaintext.
 */
function moduleSettingsEncryptSecretValue(string $plaintext): string
{
    $envelope = (new \Ikabud\Kernel\Crypto())->encryptString($plaintext);
    $encoded = json_encode($envelope, JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded) || $encoded === '') {
        throw new \RuntimeException('Failed to encode encrypted settings envelope.');
    }
    return $encoded;
}

/**
 * Decrypt a stored secret value. Non-envelopes pass through (legacy plaintext).
 * An envelope that cannot be decrypted yields '' (fail-closed: ciphertext is
 * never handed to a caller as if it were a credential).
 */
function moduleSettingsDecryptSecretValue(mixed $value, string $key = ''): mixed
{
    $envelope = moduleSettingsEnvelopeFromValue($value);
    if ($envelope === null) {
        return $value;
    }

    try {
        return (new \Ikabud\Kernel\Crypto())->decryptString(
            $envelope['ciphertext'],
            $envelope['iv'],
            $envelope['tag'],
            isset($envelope['key_id']) ? (string)$envelope['key_id'] : null
        );
    } catch (\Throwable $e) {
        if (function_exists('write_log')) {
            write_log('settings: failed to decrypt secret setting', 'warning', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
        }
        return '';
    }
}

/**
 * Decrypt secret values in a module settings array.
 *
 * @param array<string, mixed> $settings
 * @return array<string, mixed>
 */
function moduleSettingsDecryptSecrets(string $moduleId, array $settings): array
{
    foreach ($settings as $key => $value) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        if (!moduleSettingsIsSecretKey($moduleId, $key)) {
            continue;
        }
        $settings[$key] = moduleSettingsDecryptSecretValue($value, $key);
    }

    return $settings;
}

/**
 * Encrypt secret values in a module settings array (no existing-value compare).
 * Masked placeholders are dropped (never persisted); encryption failure throws.
 *
 * @param array<string, mixed> $settings
 * @return array<string, mixed>
 * @throws RuntimeException
 */
function moduleSettingsEncryptSecrets(string $moduleId, array $settings): array
{
    foreach ($settings as $key => $value) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        if (!moduleSettingsIsSecretKey($moduleId, $key)) {
            continue;
        }
        if (!is_string($value) || $value === '') {
            continue;
        }
        if (moduleSettingsIsEnvelope($value)) {
            continue;
        }
        if (moduleSettingsIsMaskedPlaceholder($value)) {
            unset($settings[$key]);
            continue;
        }
        try {
            $settings[$key] = moduleSettingsEncryptSecretValue($value);
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('settings: refused to persist secret setting in plaintext', 'error', [
                    'module' => $moduleId,
                    'key' => $key,
                    'error' => $e->getMessage(),
                ]);
            }
            throw new \RuntimeException('Failed to encrypt secret setting "' . $key . '" for module "' . $moduleId . '".', 0, $e);
        }
    }

    return $settings;
}

/**
 * Prepare secret writes against the currently stored raw values:
 *   - unchanged plaintext compared to an existing envelope keeps the stored
 *     envelope byte-identical (no ciphertext churn);
 *   - masked placeholders are skipped (existing value kept);
 *   - '' clears the value (stored empty, non-secret);
 *   - changed plaintext is encrypted; encryption failure throws.
 *
 * @param array<string, mixed> $settings
 * @param array<string, mixed> $existingRaw existing stored raw values keyed by setting key
 * @return array<string, mixed>
 * @throws RuntimeException
 */
function moduleSettingsPrepareSecretWrites(string $moduleId, array $settings, array $existingRaw): array
{
    foreach ($settings as $key => $value) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        if (!moduleSettingsIsSecretKey($moduleId, $key)) {
            continue;
        }
        if ($value === null) {
            $settings[$key] = '';
            continue;
        }
        if (!is_string($value) || $value === '') {
            continue;
        }
        if (moduleSettingsIsEnvelope($value)) {
            continue;
        }
        if (moduleSettingsIsMaskedPlaceholder($value)) {
            unset($settings[$key]);
            continue;
        }

        $existing = $existingRaw[$key] ?? null;
        $existingEnvelope = moduleSettingsEnvelopeFromValue($existing);
        if ($existingEnvelope !== null) {
            try {
                $existingPlaintext = (new \Ikabud\Kernel\Crypto())->decryptString(
                    $existingEnvelope['ciphertext'],
                    $existingEnvelope['iv'],
                    $existingEnvelope['tag'],
                    isset($existingEnvelope['key_id']) ? (string)$existingEnvelope['key_id'] : null
                );
            } catch (\Throwable $e) {
                $existingPlaintext = null;
            }
            if ($existingPlaintext !== null && $existingPlaintext === $value) {
                // Preserve the stored envelope byte-identically.
                unset($settings[$key]);
                continue;
            }
        }

        try {
            $settings[$key] = moduleSettingsEncryptSecretValue($value);
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                write_log('settings: refused to persist secret setting in plaintext', 'error', [
                    'module' => $moduleId,
                    'key' => $key,
                    'error' => $e->getMessage(),
                ]);
            }
            throw new \RuntimeException('Failed to encrypt secret setting "' . $key . '" for module "' . $moduleId . '".', 0, $e);
        }
    }

    return $settings;
}

/**
 * Replace secret values with '' so they are never echoed by an admin/API payload.
 *
 * @param array<string, mixed> $settings
 * @return array<string, mixed>
 */
function moduleSettingsMaskSettings(string $moduleId, array $settings): array
{
    foreach ($settings as $key => $value) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        if (moduleSettingsIsSecretKey($moduleId, $key)) {
            $settings[$key] = '';
        }
    }

    return $settings;
}

/**
 * Mask a single secret value for a "configured" hint (`***last4`).
 */
function moduleSettingsMaskValue(mixed $value): string
{
    $plain = trim((string)$value);
    if ($plain === '') {
        return '';
    }
    if (strlen($plain) <= 4) {
        return '****';
    }
    return '***' . substr($plain, -4);
}

/**
 * Redact credential-shaped keys in an audit payload (recursively).
 *
 * Key names stay (so an audit row still says which setting changed); values
 * become `[REDACTED]`. Encrypted envelopes are redacted the same way.
 *
 * @param mixed $data
 * @return mixed
 */
function moduleSettingsRedactAuditData(mixed $data): mixed
{
    if (!is_array($data)) {
        return $data;
    }

    $out = [];
    foreach ($data as $key => $value) {
        if (is_string($key) && $key !== '' && moduleSettingsIsSecretKeyName($key)) {
            $out[$key] = '[REDACTED]';
            continue;
        }
        $out[$key] = moduleSettingsRedactAuditData($value);
    }

    return $out;
}

/**
 * Fetch currently stored raw values for the secret keys present in `$settings`.
 * Used to preserve envelopes on untouched round-trips.
 *
 * @param array<string, mixed> $settings
 * @return array<string, mixed>
 */
function moduleSettingsFetchExistingRawValues(PDO $db, int $tenantId, string $moduleId, array $settings): array
{
    if ($tenantId <= 0 || $moduleId === '') {
        return [];
    }

    $secretKeys = [];
    foreach ($settings as $key => $value) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        if (!moduleSettingsIsSecretKey($moduleId, $key)) {
            continue;
        }
        if (moduleSettingsIsEnvelope($value)) {
            continue;
        }
        $secretKeys[] = $key;
    }
    if ($secretKeys === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($secretKeys), '?'));
    $sql = 'SELECT setting_key, setting_value FROM ' . moduleTenantSettingsTable()
        . ' WHERE tenant_id = ? AND module_id = ? AND setting_key IN (' . $placeholders . ')';
    $stmt = $db->prepare($sql);
    $stmt->execute(array_merge([$tenantId, $moduleId], $secretKeys));

    $existing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = trim((string)($row['setting_key'] ?? ''));
        if ($key === '') {
            continue;
        }
        $raw = (string)($row['setting_value'] ?? 'null');
        $decoded = json_decode($raw, true);
        $existing[$key] = json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
    }

    return $existing;
}
