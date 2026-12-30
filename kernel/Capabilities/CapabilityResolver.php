<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Capabilities;

/**
 * Pure, read-only capability preflight. This class never invokes handlers,
 * probes services, logs decisions, or touches breaker/metrics state.
 */
class CapabilityResolver
{
    public function __construct(
        private readonly CapabilityRegistry $registry,
        private readonly ?CapabilityAuthorizationRegistry $authorizationRegistry = null
    ) {
    }

    /**
     * @param array<string,mixed> $caller
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function resolve(string $capabilityId, array $caller, array $options = [], ?string $explicitProvider = null): array
    {
        $resolvedId = $this->registry->resolve($capabilityId);
        $mode = strtolower((string)($options['mode'] ?? 'first'));
        $tenantId = trim((string)($options['tenant_id'] ?? ''));
        $callerModule = trim((string)($caller['module'] ?? ''));
        $actorRole = is_array($caller['user'] ?? null) ? trim((string)($caller['user']['role'] ?? '')) : '';
        $actorRoles = self::qualifiedActorRoles($caller['user'] ?? null);
        $registered = $this->registry->providers($resolvedId);
        $policy = $this->selectionPolicy($resolvedId, $registered);
        $version = $this->capabilityVersion($resolvedId);
        $governed = false;
        $registryUnavailable = false;
        $registryError = null;
        $working = [];

        foreach ($registered as $provider) {
            $eligibilityReason = $this->eligibilityReason(
                $resolvedId,
                $provider,
                $callerModule,
                $tenantId,
                $explicitProvider,
                $policy
            );
            [$executable, $executionReason, $execution] = $this->executionReadiness($provider);
            $working[] = [
                'provider' => $provider,
                'provider_id' => (string)($provider['provider'] ?? ''),
                'eligibility_reason' => $eligibilityReason,
                'eligible' => $eligibilityReason === 'eligible',
                'executable' => $executable,
                'execution_reason' => $executionReason,
                'execution' => $execution,
            ];
        }

        $eligibleProviders = array_values(array_filter($working, static fn(array $item): bool => $item['eligible'] === true));
        $authRegistry = null;
        if ($eligibleProviders !== []) {
            $authRegistry = $this->authorizationRegistry ?? new CapabilityAuthorizationRegistry();
            try {
                foreach ($eligibleProviders as $item) {
                    if ($this->requiresProtocolV2($item['provider']) || $authRegistry->hasPolicyForReadOnly($resolvedId, null, $item['provider_id'])) {
                        $governed = true;
                        break;
                    }
                }
            } catch (CapabilityAuthorizationRegistryUnavailableException $e) {
                $governed = true;
                $registryUnavailable = true;
                $registryError = $e->getMessage();
            }
        }

        $entries = [];
        $authorizedIds = [];
        foreach ($working as $item) {
            $provider = $item['provider'];
            $providerId = $item['provider_id'];
            $eligibilityReason = $item['eligibility_reason'];
            $eligible = $item['eligible'];
            $executable = $item['executable'];
            $executionReason = $item['execution_reason'];
            $execution = $item['execution'];
            $decision = ['allowed' => false, 'reason' => $eligible ? 'not_governed' : 'not_eligible'];

            if ($eligible) {
                if (!$governed) {
                    $decision = ['allowed' => true, 'reason' => 'not_governed'];
                } elseif ($registryUnavailable) {
                    $decision = ['allowed' => false, 'reason' => 'authorization_registry_unavailable'];
                } else {
                    try {
                        $decision = $authRegistry->evaluate([
                            'capability_id' => $resolvedId,
                            'capability_version' => $version,
                            'provider' => $providerId,
                            'caller_module' => $callerModule,
                            'actor_role' => $actorRole,
                            'actor_roles' => $actorRoles,
                            'tenant_id' => $tenantId,
                            'provider_activation' => true,
                            'explicit_provider' => $explicitProvider,
                        ]);
                    } catch (CapabilityAuthorizationRegistryUnavailableException $e) {
                        $registryUnavailable = true;
                        $registryError = $e->getMessage();
                        $decision = ['allowed' => false, 'reason' => 'authorization_registry_unavailable'];
                    }
                }
            }

            $authorized = $eligible && (($decision['allowed'] ?? false) === true);
            if ($authorized) {
                $authorizedIds[] = $providerId;
            }

            $entries[] = [
                'provider' => $providerId,
                'priority' => (int)($provider['priority'] ?? 0),
                'modes' => array_values(is_array($provider['modes'] ?? null) ? $provider['modes'] : []),
                'declared' => ['state' => true, 'reason_code' => 'declared'],
                'eligible' => ['state' => $eligible, 'reason_code' => $eligibilityReason],
                'executable' => ['state' => $executable, 'reason_code' => $executionReason],
                'execution' => $execution,
                'authorized' => ['state' => $authorized, 'reason_code' => $authorized ? ($governed ? 'authorized' : 'not_governed') : ($eligible ? (($decision['reason'] ?? '') === 'authorization_registry_unavailable' ? 'authorization_registry_unavailable' : 'authorization_denied') : 'not_eligible')],
                'authorization' => ['allowed' => $authorized, 'reason' => (string)($decision['reason'] ?? '')] + (isset($decision['policy_version']) ? ['policy_version' => $decision['policy_version']] : []),
                '_authorization_decision' => $decision,
                'selected' => ['state' => false, 'reason_code' => $eligible ? ($authorized ? 'lower_priority' : 'authorization_denied') : 'not_eligible'],
                'health' => ['state' => 'unobserved', 'probed' => false],
            ];
        }

        if ($registryUnavailable) {
            $authorizedIds = [];
            foreach ($entries as &$entry) {
                if (($entry['eligible']['state'] ?? false) === true) {
                    $entry['authorized'] = ['state' => false, 'reason_code' => 'authorization_registry_unavailable'];
                    $entry['authorization'] = ['allowed' => false, 'reason' => 'authorization_registry_unavailable'];
                    $entry['_authorization_decision'] = ['allowed' => false, 'reason' => 'authorization_registry_unavailable'];
                }
            }
            unset($entry);
        }

        $selectedIds = $this->select($entries, $mode);
        foreach ($entries as &$entry) {
            if (in_array($entry['provider'], $selectedIds, true)) {
                $entry['selected'] = ['state' => true, 'reason_code' => 'selected'];
            }
        }
        unset($entry);

        $declared = $registered !== [];
        $eligible = (bool)array_filter($entries, static fn(array $e): bool => ($e['eligible']['state'] ?? false) === true);
        $executable = (bool)array_filter($entries, static fn(array $e): bool => ($e['eligible']['state'] ?? false) === true && ($e['executable']['state'] ?? false) === true);
        $authorized = $authorizedIds !== [];
        $selectedExecutable = (bool)array_filter($entries, static fn(array $e): bool => ($e['selected']['state'] ?? false) === true && ($e['executable']['state'] ?? false) === true);

        return [
            'requested_id' => $capabilityId,
            'resolved_id' => $resolvedId,
            'mode' => $mode,
            'caller' => ['module' => $callerModule, 'actor_role' => $actorRole, 'actor_roles' => $actorRoles, 'tenant_id' => $tenantId],
            'declared' => ['state' => $declared, 'reason_code' => $declared ? 'declared' : 'capability_not_found'],
            'eligible' => ['state' => $eligible, 'reason_code' => $eligible ? 'eligible' : ($declared ? 'no_eligible_provider' : 'capability_not_found')],
            'executable' => ['state' => $executable, 'reason_code' => $executable ? 'executable' : ($eligible ? 'no_executable_provider' : 'not_eligible')],
            'authorized' => ['state' => $authorized, 'reason_code' => $authorized ? ($governed ? 'authorized' : 'not_governed') : ($registryUnavailable ? 'authorization_registry_unavailable' : ($eligible ? 'authorization_denied' : 'not_eligible'))],
            'selected' => ['state' => $selectedIds !== [], 'reason_code' => $selectedIds === [] ? 'no_selected_provider' : ($selectedExecutable ? 'selected' : 'no_executable_selected_provider')],
            'reason_code' => !$declared ? 'capability_not_found' : (!$eligible ? 'no_eligible_provider' : (!$authorized ? ($registryUnavailable ? 'authorization_registry_unavailable' : 'authorization_denied') : (!$selectedExecutable ? 'no_executable_selected_provider' : 'selected'))),
            'selected_providers' => $selectedIds,
            'authorized_provider_ids' => $authorizedIds,
            'governed' => $governed,
            'authorization_registry_error' => $registryError,
            'providers' => $entries,
        ];
    }

    /**
     * The actor's roles, qualified by the module that owns them (`<owner>:<role>`).
     *
     * Role names collide across modules (`admin` exists in three), so a bare role string does not
     * say whose role it is. The owner is the module whose user table holds the role; a kernel user
     * carries none and is therefore owned by `kernel`. A user may hold several roles (the matrix is
     * evaluated over the set, never over one string).
     *
     * @return list<string>
     */
    private static function qualifiedActorRoles(mixed $user): array
    {
        if (!is_array($user)) {
            return [];
        }
        $owner = isset($user['role_source']) && is_string($user['role_source']) && trim($user['role_source']) !== ''
            ? trim($user['role_source'])
            : 'kernel';
        $roles = [];
        $primary = isset($user['role']) && is_string($user['role']) ? trim($user['role']) : '';
        if ($primary !== '') {
            $roles[] = $owner . ':' . $primary;
        }
        foreach ((is_array($user['roles'] ?? null) ? $user['roles'] : []) as $extra) {
            if (is_string($extra) && trim($extra) !== '') {
                $roles[] = $owner . ':' . trim($extra);
            }
        }
        return array_values(array_unique($roles));
    }

    /** @param array<int,array<string,mixed>> $providers */
    private function selectionPolicy(string $capabilityId, array $providers): array
    {
        $deny = [];
        $allow = null;
        foreach ($providers as $provider) {
            if (($provider['provider'] ?? '') !== 'kernel') {
                continue;
            }
            $policy = is_array($provider['meta']['policy'] ?? null) ? $provider['meta']['policy'] : [];
            $default = is_array($policy['default'] ?? null) ? $policy['default'] : [];
            $perCapability = is_array($policy['capabilities'][$capabilityId] ?? null) ? $policy['capabilities'][$capabilityId] : [];
            foreach (array_merge((array)($default['deny_providers'] ?? []), (array)($perCapability['deny_providers'] ?? [])) as $id) {
                if (is_string($id) && $id !== '') $deny[$id] = true;
            }
            $allowed = array_filter(array_merge((array)($default['allow_providers'] ?? []), (array)($perCapability['allow_providers'] ?? [])), static fn($id): bool => is_string($id) && $id !== '');
            if ($allowed !== []) {
                $allow ??= [];
                foreach ($allowed as $id) $allow[$id] = true;
            }
        }
        return ['deny' => $deny, 'allow' => $allow];
    }

    private function eligibilityReason(string $capabilityId, array $provider, string $callerModule, string $tenantId, ?string $explicitProvider, array $selection): string
    {
        $providerId = (string)($provider['provider'] ?? '');
        $policy = is_array($provider['meta']['policy'] ?? null) ? $provider['meta']['policy'] : [];
        $default = is_array($policy['default'] ?? null) ? $policy['default'] : [];
        $rule = is_array($policy['capabilities'][$capabilityId] ?? null) ? $policy['capabilities'][$capabilityId] : [];
        $deniedCallers = array_merge((array)($default['deny_callers'] ?? []), (array)($rule['deny_callers'] ?? []));
        $allowedCallers = array_values(array_filter(array_merge((array)($default['allow_callers'] ?? []), (array)($rule['allow_callers'] ?? [])), 'is_string'));
        if ($callerModule !== '' && (in_array($callerModule, $deniedCallers, true) || ($allowedCallers !== [] && !in_array($callerModule, $allowedCallers, true)))) return 'caller_policy_denied';

        $tenant = ctype_digit($tenantId) && (int)$tenantId > 0 ? (int)$tenantId : null;
        if ($providerId !== 'kernel' && function_exists('moduleIsActive') && !moduleIsActive($providerId, $tenant)) return 'provider_inactive';
        if (!empty($provider['meta']['require_integration'])) {
            $caller = $callerModule !== '' ? $callerModule : 'kernel';
            if (function_exists('integrationIsDeclared') && !integrationIsDeclared($caller, $providerId, $capabilityId)) return 'integration_required';
            if (function_exists('integrationIsEnabledForTenant') && !integrationIsEnabledForTenant($caller, $providerId, $tenant)) return 'integration_not_enabled';
        }
        if (isset($selection['deny'][$providerId]) || (is_array($selection['allow']) && !isset($selection['allow'][$providerId]))) return 'provider_policy_denied';
        if ($explicitProvider !== null && $explicitProvider !== '' && $explicitProvider !== $providerId) return 'explicit_provider_mismatch';
        return 'eligible';
    }

    /** @return array{0:bool,1:string,2:array<string,mixed>} */
    private function executionReadiness(array $provider): array
    {
        $handler = $provider['handler'] ?? null;
        if ($handler instanceof ServiceProxy) {
            $details = $handler->readiness();
            $reason = !$details['protocol_supported'] ? 'provider_requires_protocol_v2'
                : (!$details['endpoint_configured'] ? 'service_endpoint_missing'
                : (!$details['credential']['present'] ? 'service_auth_token_missing'
                : (!$details['http_transport_available'] ? 'http_transport_unavailable' : 'executable')));
            return [$reason === 'executable', $reason, $details];
        }
        $callable = is_callable($handler);
        return [$callable, $callable ? 'executable' : 'handler_missing', [
            'handler_kind' => $callable ? 'callable' : 'missing',
            'endpoint_configured' => null,
            'credential' => ['required' => false, 'env' => null, 'present' => true],
            'protocol' => null,
            'protocol_supported' => true,
            'http_transport_available' => null,
        ]];
    }

    /** @param array<int,array<string,mixed>> $entries @return string[] */
    private function select(array $entries, string $mode): array
    {
        $eligible = array_values(array_filter($entries, static function (array $entry) use ($mode): bool {
            if (($entry['authorized']['state'] ?? false) !== true) return false;
            return $mode === 'first' || in_array($mode, (array)($entry['modes'] ?? []), true);
        }));
        if ($mode === 'first') return isset($eligible[0]) ? [(string)$eligible[0]['provider']] : [];
        if ($mode === 'pipeline' || $mode === 'fanout') return array_values(array_map(static fn(array $e): string => (string)$e['provider'], $eligible));
        return [];
    }

    private function capabilityVersion(string $capabilityId): string
    {
        return preg_match('/@(\d+)$/', $capabilityId, $matches) === 1 ? (string)$matches[1] : '';
    }

    private function requiresProtocolV2(array $provider): bool
    {
        if (strtolower(trim((string)($provider['meta']['requires_protocol'] ?? ''))) === 'v2') return true;
        $handler = $provider['handler'] ?? null;
        return $handler instanceof ServiceProxy && ServiceProxyV2::requiresProtocolV2($handler->serviceConfig());
    }
}
