<?php

declare(strict_types=1);

if (!function_exists('kernelCapabilityActorContext')) {
    /**
     * Return the trusted identity fields attached to the current capability call.
     * Browser input and capability payloads are deliberately not consulted here.
     *
     * @return array{tenant_id:?int,caller_module:string,actor:?array}
     */
    function kernelCapabilityActorContext(): array
    {
        $context = function_exists('capability_call_context')
            ? capability_call_context()
            : (function_exists('kernel_request_context_get')
                ? kernel_request_context_get('_capability_call_context')
                : null);
        $context = is_array($context) ? $context : [];

        $tenantId = (int)($context['tenant_id'] ?? 0);
        $module = is_string($context['module'] ?? null) ? trim($context['module']) : '';

        return [
            'tenant_id' => $tenantId > 0 ? $tenantId : null,
            'caller_module' => $module,
            'actor' => is_array($context['user'] ?? null) ? $context['user'] : null,
        ];
    }
}

if (!function_exists('kernelCapabilityActor')) {
    /** Return the ambient actor only when it has a usable, sourced identity. */
    function kernelCapabilityActor(): ?array
    {
        $actor = kernelCapabilityActorContext()['actor'];
        if (!is_array($actor)) {
            return null;
        }

        $hasIdentity = (int)($actor['id'] ?? 0) > 0
            || trim((string)($actor['username'] ?? '')) !== '';
        if (!$hasIdentity || trim((string)($actor['source'] ?? '')) === '') {
            return null;
        }

        return $actor;
    }
}

if (!function_exists('kernelCapabilityActorBaseId')) {
    function kernelCapabilityActorBaseId(string $capabilityId): string
    {
        return (string)preg_replace('/@\d+$/', '', trim($capabilityId));
    }
}

if (!function_exists('kernelCapabilityActorRequirements')) {
    /**
     * Return the closed actor-requirement registry for this request.
     *
     * @return array<string,'required'|'none'>
     */
    function kernelCapabilityActorRequirements(): array
    {
        static $cached = null;
        if (is_array($cached)) {
            return $cached;
        }

        $requirements = [
            'workspace.summary@1' => 'required',
            'workspace.handoff@1' => 'required',
            'workspace.connection.record@1' => 'required',
            'workspace.connection.revoke@1' => 'required',
        ];

        $manifests = [];
        if (function_exists('getEnabledModules')) {
            $manifests = getEnabledModules();
        } elseif (function_exists('moduleRegistryRawModuleManifests')) {
            $manifests = moduleRegistryRawModuleManifests();
        } elseif (function_exists('discoverModules')) {
            $manifests = discoverModules();
        }

        foreach ($manifests as $manifest) {
            if (!is_array($manifest)) {
                continue;
            }
            $moduleId = trim((string)($manifest['id'] ?? ''));
            $exposes = $manifest['capabilities']['exposes'] ?? [];
            if (!is_array($exposes)) {
                continue;
            }
            foreach ($exposes as $expose) {
                if (!is_array($expose) || ($expose['requires_actor'] ?? false) !== true) {
                    continue;
                }
                $id = trim((string)($expose['id'] ?? ''));
                if ($id !== '') {
                    $requirements[$id] = 'required';
                    // The runtime also registers a module-qualified address for the workspace
                    // contract family (see module-routes.php). Both addresses must be gated the
                    // same way, or a caller could reach an actor-required capability through the
                    // qualified id with no actor.
                    if ($moduleId !== '') {
                        $requirements[$moduleId . '.' . $id] = 'required';
                    }
                }
            }
        }

        $cached = $requirements;
        return $cached;
    }
}

if (!function_exists('kernelCapabilityActorRequirement')) {
    /** Resolve against the unversioned id; undeclared capabilities remain actor-optional. */
    function kernelCapabilityActorRequirement(string $capabilityId): string
    {
        $baseId = kernelCapabilityActorBaseId($capabilityId);
        foreach (kernelCapabilityActorRequirements() as $declaredId => $requirement) {
            if (kernelCapabilityActorBaseId((string)$declaredId) === $baseId) {
                return $requirement;
            }
        }
        return 'none';
    }
}
