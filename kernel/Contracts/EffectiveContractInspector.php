<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Contracts;

use Ikabud\Kernel\Capabilities\CapabilityBus;
use Ikabud\Kernel\Settings\SettingContractInspector;

/** Builds stable operator-facing answer records without changing runtime state. */
final class EffectiveContractInspector
{
    public function __construct(
        private readonly ?CapabilityBus $capabilityBus = null,
        private readonly ?SettingContractInspector $settingInspector = null
    ) {
    }

    /** @return array<string,mixed> */
    public function explainCapability(int $tenantId, string $callerModule, string $callerRole, string $capabilityId, ?string $provider = null, string $mode = 'first'): array
    {
        if ($this->capabilityBus === null) throw new \LogicException('Capability inspector unavailable');
        $options = [
            'tenant_id' => (string)$tenantId,
            'mode' => $mode,
            'caller_module' => $callerModule,
            'caller' => ['module' => $callerModule, 'user' => ['role' => $callerRole]],
        ];
        if ($provider !== null) $options['provider'] = $provider;
        $resolution = $this->capabilityBus->explainCapability($capabilityId, $options, $provider);
        $reason = (string)($resolution['reason_code'] ?? 'capability_not_found');
        $source = match ($reason) {
            'capability_not_found' => 'capability_registry',
            'no_eligible_provider' => 'provider_policy',
            'authorization_denied', 'authorization_registry_unavailable' => 'authorization_registry',
            'no_executable_selected_provider' => 'execution_readiness',
            default => 'capability_resolver',
        };
        return [
            'schema_version' => 1,
            'kind' => 'capability',
            'question' => [
                'tenant_id' => $tenantId,
                'caller' => ['module' => $callerModule, 'role' => $callerRole],
                'capability_id' => $capabilityId,
                'provider' => $provider,
                'mode' => $mode,
            ],
            'state' => $reason,
            'source' => $source,
            'reason_code' => $reason,
            'selected_providers' => array_values((array)($resolution['selected_providers'] ?? [])),
            'resolution' => $resolution,
        ];
    }

    /** @return array<string,mixed> */
    public function explainSetting(int $tenantId, string $moduleId, string $key): array
    {
        if ($this->settingInspector === null) throw new \LogicException('Setting inspector unavailable');
        return $this->settingInspector->explain($tenantId, $moduleId, $key);
    }
}
