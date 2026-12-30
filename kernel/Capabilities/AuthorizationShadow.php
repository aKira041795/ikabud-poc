<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Capabilities;

/**
 * Log-only evaluation of the per-role grant matrix (docs/architecture/per-role-grant-matrix.md).
 *
 * A policy row makes a capability GOVERNED (CapabilityResolver), so seeding a row is enforcement —
 * there is no inert row. Before anything is seeded the kernel therefore has to answer the question
 * without deciding it: for an ungoverned capability call, what would a declared ceiling answer?
 *
 * This class reads the module descriptor ceilings and records `would_allow` / `would_deny` /
 * `unresolved`. It NEVER changes the outcome of a call, and it is off unless
 * `app.capabilities.authorization_shadow` (or CAPABILITY_AUTHZ_SHADOW=1) is set.
 */
final class AuthorizationShadow
{
    /** @var array<string, array<string, mixed>|null> */
    private static array $descriptorCache = [];

    public static function enabled(): bool
    {
        if ((string) (getenv('CAPABILITY_AUTHZ_SHADOW') ?: '') === '1') {
            return true;
        }
        $config = self::config();
        return !empty($config['authorization_shadow']);
    }

    /** Reset cached descriptors (tests switch the descriptor directory mid-run). */
    public static function flush(): void
    {
        self::$descriptorCache = [];
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        try {
            $config = function_exists('app') ? app()->config('app.capabilities', []) : [];
        } catch (\Throwable $e) {
            $config = [];
        }
        return is_array($config) ? $config : [];
    }

    public static function descriptorsDir(): string
    {
        $config = self::config();
        $dir = isset($config['authorization_shadow_descriptors']) && is_string($config['authorization_shadow_descriptors'])
            ? trim($config['authorization_shadow_descriptors'])
            : '';
        if ($dir === '') {
            $dir = dirname(__DIR__, 2) . '/tools/solution-manifest/descriptors';
        }
        return rtrim($dir, '/');
    }

    /**
     * The ceiling a module declares for one of its capabilities, or null when it declares none.
     *
     * @return list<string>|null
     */
    public static function ceiling(string $providerModule, string $capabilityId): ?array
    {
        if ($providerModule === '' || $capabilityId === '') {
            return null;
        }
        $file = self::descriptorsDir() . '/' . $providerModule . '.json';
        if (!array_key_exists($file, self::$descriptorCache)) {
            $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            self::$descriptorCache[$file] = is_array($decoded) ? $decoded : null;
        }
        $descriptor = self::$descriptorCache[$file];
        if (!is_array($descriptor)) {
            return null;
        }
        // A module-qualified runtime address (daily-ledger.workspace.summary@1) is registered for
        // every workspace contract on top of the shared name, so look the shared name up too.
        $candidates = [$capabilityId];
        if (strpos($capabilityId, $providerModule . '.') === 0) {
            $candidates[] = substr($capabilityId, strlen($providerModule) + 1);
        }
        foreach ($candidates as $candidate) {
            $roles = $descriptor['provides'][$candidate]['allowed_roles'] ?? null;
            if (is_array($roles) && $roles !== []) {
                return array_values(array_map('strval', $roles));
            }
        }
        return null;
    }

    /**
     * What a declared ceiling would decide for this provider and these qualified actor roles.
     *
     * @param list<string> $actorRoles qualified role ids (`<owner>:<role>`)
     * @return array{outcome:string, ceiling:list<string>|null}
     */
    public static function evaluate(string $providerModule, string $capabilityId, array $actorRoles): array
    {
        $ceiling = self::ceiling($providerModule, $capabilityId);
        if ($ceiling === null) {
            return ['outcome' => 'unresolved', 'ceiling' => null];
        }
        foreach ($actorRoles as $role) {
            if (in_array($role, $ceiling, true)) {
                return ['outcome' => 'would_allow', 'ceiling' => $ceiling];
            }
            // `<owner>:*` means any role that owner owns.
            $owner = strstr($role, ':', true);
            if (is_string($owner) && in_array($owner . ':*', $ceiling, true)) {
                return ['outcome' => 'would_allow', 'ceiling' => $ceiling];
            }
        }
        return ['outcome' => 'would_deny', 'ceiling' => $ceiling];
    }

    /**
     * Record the shadow verdict for every eligible provider of an UNGOVERNED call.
     * Never throws and never changes the decision.
     *
     * @param array<string,mixed> $resolution the CapabilityResolver result
     */
    public static function record(array $resolution): void
    {
        try {
            if (($resolution['governed'] ?? false) === true || !self::enabled()) {
                return;
            }
            $capabilityId = (string) ($resolution['resolved_id'] ?? '');
            $actorRoles = $resolution['caller']['actor_roles'] ?? [];
            $actorRoles = is_array($actorRoles) ? array_values(array_map('strval', $actorRoles)) : [];
            foreach ((array) ($resolution['providers'] ?? []) as $entry) {
                if (!is_array($entry) || ($entry['eligible']['state'] ?? false) !== true) {
                    continue;
                }
                $provider = (string) ($entry['provider'] ?? '');
                $verdict = self::evaluate($provider, $capabilityId, $actorRoles);
                if (function_exists('write_log')) {
                    \write_log('capability_authz_shadow', 'info', [
                        'capability_id' => $capabilityId,
                        'provider' => $provider,
                        'caller_module' => (string) ($resolution['caller']['module'] ?? ''),
                        'actor_roles' => $actorRoles,
                        'ceiling' => $verdict['ceiling'],
                        'outcome' => $verdict['outcome'],
                        'tenant_id' => (string) ($resolution['caller']['tenant_id'] ?? ''),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // Shadow is an observation; it must never break a call.
        }
    }
}
