#!/usr/bin/env php
<?php

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    echo "This script must be run from the command line.\n";
    exit(1);
}

/**
 * CMS AI content automation worker.
 *
 * Multi-tenant installs require an explicit tenant — the worker refuses to run
 * without one, before any plan query or provider call:
 *
 *   php modules/cms/cli/generate-ai-content.php --tenant=<id|key|domain>
 *
 * --tenant may also be supplied via the IKABUD_TENANT environment variable.
 * --dry-run resolves and binds the tenant, reports credential presence (no
 * secret values), and exits without executing any plan.
 */

$basePath = dirname(__DIR__, 3);
require_once $basePath . '/src/helpers/cli-bootstrap.php';

$options = getopt('', ['tenant:', 'dry-run']);
$tenantArg = trim((string)($options['tenant'] ?? ''));
if ($tenantArg === '') {
    $envTenant = getenv('IKABUD_TENANT');
    $tenantArg = is_string($envTenant) ? trim($envTenant) : '';
}
$dryRun = array_key_exists('dry-run', $options);

if ($tenantArg !== '') {
    // Mark the CLI process as tenant-capable before bootstrap so tenant-scoped
    // settings mode is active (same convention as the daily-ledger workers).
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['REQUEST_URI'] = '/cli/cms/ai-content';
}

try {
    $app = kernelCliBootstrap($basePath);
} catch (Throwable $e) {
    fwrite(STDERR, 'Bootstrap failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$multiTenant = false;
try {
    $multiTenant = (bool) $app->config('app.multi_tenant.enabled', false);
} catch (Throwable $e) {
    $multiTenant = false;
}

if ($multiTenant && $tenantArg === '') {
    fwrite(
        STDERR,
        "Tenant is required in a multi-tenant installation.\n"
        . "Usage: php modules/cms/cli/generate-ai-content.php --tenant=<id|key|domain> [--dry-run]\n"
    );
    exit(2);
}

/**
 * Resolve a tenant selector (numeric id, tenant_key, or domain) to a tenant id.
 * Returns null when the selector cannot be matched to a tenant row.
 */
function cmsAiCronResolveTenantId(\Ikabud\Kernel\App $app, string $raw): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }

    try {
        $controlDb = $app->controlDb();
    } catch (Throwable $e) {
        $controlDb = null;
    }

    if (ctype_digit($raw) && (int)$raw > 0) {
        $id = (int)$raw;
        if ($controlDb instanceof PDO) {
            try {
                $stmt = $controlDb->prepare('SELECT id FROM kernel_tenants WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $id]);
                return $stmt->fetchColumn() !== false ? $id : null;
            } catch (Throwable $e) {
                // Control DB unreachable — fall through with the numeric id.
            }
        }
        return $id;
    }

    if ($controlDb instanceof PDO) {
        try {
            $stmt = $controlDb->prepare('SELECT id FROM kernel_tenants WHERE tenant_key = :k LIMIT 1');
            $stmt->execute([':k' => $raw]);
            $byKey = $stmt->fetchColumn();
            if ($byKey !== false) {
                return (int)$byKey;
            }
        } catch (Throwable $e) {
            // fall through to domain lookup
        }

        $host = preg_replace('#^https?://#i', '', $raw) ?? $raw;
        $host = preg_replace('#/.*$#', '', $host) ?? $host;
        $host = strtolower(preg_replace('/:\d+$/', '', $host) ?? $host);

        try {
            $stmt = $controlDb->prepare('SELECT tenant_id FROM kernel_tenant_domains WHERE domain = :d LIMIT 1');
            $stmt->execute([':d' => $host]);
            $byDomain = $stmt->fetchColumn();
            if ($byDomain !== false) {
                return (int)$byDomain;
            }
        } catch (Throwable $e) {
            // try canonical_domain below
        }

        try {
            $stmt = $controlDb->prepare('SELECT id FROM kernel_tenants WHERE canonical_domain = :d LIMIT 1');
            $stmt->execute([':d' => $host]);
            $byCanonical = $stmt->fetchColumn();
            if ($byCanonical !== false) {
                return (int)$byCanonical;
            }
        } catch (Throwable $e) {
            // no match
        }
    }

    return null;
}

$tenantId = 0;
if ($tenantArg !== '') {
    $resolved = cmsAiCronResolveTenantId($app, $tenantArg);
    if ($resolved === null || $resolved <= 0) {
        fwrite(STDERR, "Tenant not found: {$tenantArg}\n");
        exit(2);
    }
    $tenantId = $resolved;
    $app->tenant()->setTenantId($tenantId);
    $app->setUser([
        'id' => 0,
        'name' => 'CMS AI Automation Scheduler',
        'username' => 'cms-ai-scheduler',
        'role' => 'administrator',
        'source' => 'system',
    ]);
}

try {
    require_once $basePath . '/src/helpers/module-manager.php';
    require_once $basePath . '/modules/cms/helpers.php';
    require_once $basePath . '/modules/cms/handlers.php';
    kernelCliRequireFunctions(['cmsAiAutomationExecuteDuePlans']);
} catch (Throwable $e) {
    fwrite(STDERR, 'Bootstrap failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$now = date('Y-m-d H:i:s');

if ($dryRun) {
    $provider = '';
    $credentialConfigured = false;
    try {
        if (!function_exists('aiResolvedSettings') && is_file($basePath . '/modules/ai/helpers.php')) {
            require_once $basePath . '/modules/ai/helpers.php';
        }
        if (function_exists('aiResolvedSettings')) {
            $resolvedSettings = aiResolvedSettings();
            $provider = trim((string)($resolvedSettings['provider'] ?? ''));
            if ($provider === 'chatgpt') {
                $credentialConfigured = trim((string)($resolvedSettings['chatgpt_bridge_token'] ?? '')) !== ''
                    && trim((string)($resolvedSettings['chatgpt_bridge_url'] ?? '')) !== '';
            } else {
                $keySetting = $provider === 'ollama' ? '' : ($provider . '_api_key');
                $credentialConfigured = $keySetting !== '' && trim((string)($resolvedSettings[$keySetting] ?? '')) !== '';
            }
        }
    } catch (Throwable $e) {
        $credentialConfigured = false;
    }

    echo json_encode([
        'ok' => true,
        'dry_run' => true,
        'tenant_id' => $tenantId > 0 ? $tenantId : null,
        'multi_tenant' => $multiTenant,
        'ai_provider' => $provider,
        'ai_credential_configured' => $credentialConfigured,
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

echo "[{$now}] CMS AI content automation check starting...\n";

$pushedContext = false;
try {
    if (function_exists('modulePushContext') && modulePushContext('cms') !== null) {
        $pushedContext = true;
    }

    $results = cmsAiAutomationExecuteDuePlans(10);
    if ($results === []) {
        echo "[{$now}] No due AI content plans found.\n";
        exit(0);
    }

    $failures = 0;
    foreach ($results as $result) {
        if (!empty($result['ok'])) {
            echo '  Generated content ' . (int)($result['content_id'] ?? 0) . ' from run ' . (int)($result['run_id'] ?? 0) . "\n";
            continue;
        }

        $failures++;
        echo '  FAILED run ' . (int)($result['run_id'] ?? 0) . ': ' . (string)($result['error'] ?? 'Unknown error') . "\n";
    }

    echo "[{$now}] Done. Processed " . count($results) . ' plan(s); failures=' . $failures . ".\n";
    exit($failures > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "[{$now}] FATAL: {$e->getMessage()}\n");
    write_log('CMS AI automation cron fatal error: ' . $e->getMessage(), 'critical', [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    exit(1);
} finally {
    if ($pushedContext && function_exists('modulePopContext')) {
        modulePopContext();
    }
}