<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Capabilities;

require_once dirname(__DIR__, 2) . '/src/helpers/capability-actor.php';

use Ikabud\Kernel\Contracts\CapabilityBusContract;

/**
 * Ikabud Kernel — CapabilityBus
 *
 * Central dispatch for capability invocation with policy enforcement,
 * circuit breaking, metrics, and schema validation.
 *
 * NOTE: This class implements CapabilityBusContract (call/flushRuntimeState)
 * and extends the surface with additional public methods (resolveSchemaMode,
 * manualTrip, manualReset, healthForProvider, healthAll) that are NOT part
 * of the contract interface. Consumers depending on CapabilityBusContract
 * must type-narrow to CapabilityBus to access these extras.
 */
final class CapabilityBus implements CapabilityBusContract
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $metricsStateCache = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $breakerStateCache = null;

    /** @var array<string, array{count: int, errors: int, durations: array<int, int>, last_ms: int, max_samples: int}> */
    private array $metricsDeltas = [];

    /** @var array<string, array<int, array{type: string, now?: int, settings?: array}>> */
    private array $breakerOperations = [];

    private bool $runtimeFlushRegistered = false;

    private readonly CapabilityResolver $resolver;

    public function __construct(
        private readonly CapabilityRegistry $registry,
        ?CapabilityResolver $resolver = null
    ) {
        $this->resolver = $resolver ?? new CapabilityResolver($registry);
        $this->registerRuntimeFlush();
    }

    private function registerRuntimeFlush(): void
    {
        if ($this->runtimeFlushRegistered) {
            return;
        }

        register_shutdown_function([$this, 'flushRuntimeState']);
        $this->runtimeFlushRegistered = true;
    }

    public function flushRuntimeState(): void
    {
        $useApcu = function_exists('apcu_enabled') && apcu_enabled();

        if ($this->breakerOperations !== []) {
            $operations = $this->breakerOperations;

            if ($useApcu) {
                $state = $this->breakerStateCache;
                if ($state === null) {
                    $state = $this->loadState('breakers');
                    foreach ($operations as $key => $events) {
                        foreach ($events as $event) {
                            $type = (string)($event['type'] ?? '');
                            if ($type === 'success') {
                                $this->applyBreakerSuccess($state, (string)$key);
                            } elseif ($type === 'failure') {
                                $settings = is_array($event['settings'] ?? null) ? $event['settings'] : [];
                                $now = (int)($event['now'] ?? time());
                                $this->applyBreakerFailure($state, (string)$key, $settings, $now);
                            }
                        }
                    }
                }
                $this->breakerStateCache = $state;
                $this->saveState('breakers', $state);
            } else {
                $this->breakerStateCache = $this->mutateJsonFile($this->breakerFile(), function (array $state) use ($operations): array {
                    foreach ($operations as $key => $events) {
                        foreach ($events as $event) {
                            $type = (string)($event['type'] ?? '');
                            if ($type === 'success') {
                                $this->applyBreakerSuccess($state, (string)$key);
                                continue;
                            }

                            if ($type === 'failure') {
                                $settings = is_array($event['settings'] ?? null) ? $event['settings'] : [];
                                $now = (int)($event['now'] ?? time());
                                $this->applyBreakerFailure($state, (string)$key, $settings, $now);
                            }
                        }
                    }

                    return $state;
                });
            }
            $this->breakerOperations = [];
        }

        if ($this->metricsDeltas !== []) {
            $deltas = $this->metricsDeltas;

            // Closure that merges deltas into the given metrics state.
            $mergeMetrics = function (array $metrics) use ($deltas): array {
                foreach ($deltas as $key => $delta) {
                    $entry = $metrics[$key] ?? [
                        'count' => 0,
                        'errors' => 0,
                        'durations' => [],
                        'p95_ms' => 0,
                        'last_ms' => 0,
                    ];

                    if (!is_array($entry)) {
                        $entry = [
                            'count' => 0,
                            'errors' => 0,
                            'durations' => [],
                            'p95_ms' => 0,
                            'last_ms' => 0,
                        ];
                    }

                    $entry['count'] = (int)($entry['count'] ?? 0) + (int)($delta['count'] ?? 0);
                    $entry['errors'] = (int)($entry['errors'] ?? 0) + (int)($delta['errors'] ?? 0);
                    $entry['last_ms'] = (int)($delta['last_ms'] ?? ($entry['last_ms'] ?? 0));

                    $durations = is_array($entry['durations'] ?? null) ? array_map('intval', $entry['durations']) : [];
                    foreach ((array)($delta['durations'] ?? []) as $duration) {
                        $durations[] = (int)$duration;
                    }

                    $maxSamples = max(1, (int)($delta['max_samples'] ?? 200));
                    if (count($durations) > $maxSamples) {
                        $durations = array_slice($durations, -$maxSamples);
                    }

                    $entry['durations'] = $durations;
                    $entry['p95_ms'] = $this->calculateP95($durations);
                    $metrics[$key] = $entry;
                }

                return $metrics;
            };

            if ($useApcu) {
                $metrics = $this->metricsStateCache ?? $mergeMetrics($this->loadState('metrics'));
                $this->metricsStateCache = $metrics;
                $this->saveState('metrics', $metrics);
            } else {
                $this->metricsStateCache = $this->mutateJsonFile($this->metricsFile(), $mergeMetrics);
            }
            $this->metricsDeltas = [];
        }
    }

    private function traceEnabled(): bool
    {
        $env = $_ENV['APP_CAPABILITY_TRACE_LOGS'] ?? null;
        if (is_string($env) && $env !== '') {
            return filter_var($env, FILTER_VALIDATE_BOOLEAN);
        }

        if (function_exists('config')) {
            return strtolower((string) config('app.env', 'development')) === 'development';
        }

        return false;
    }

    /**
     * Call a capability.
     *
     * Options:
     * - mode: first|pipeline|fanout (default first)
     * - provider: explicit provider id
     * - strict: for fanout, if true then any provider failure throws
     */
    public function call(string $capabilityId, mixed $payload = null, array $options = []): mixed
    {
        $t0 = microtime(true);
        $requestedCapabilityId = $capabilityId;
        $mode = strtolower((string)($options['mode'] ?? 'first'));
        $provider = isset($options['provider']) ? (string)$options['provider'] : null;
        $strict = (bool)($options['strict'] ?? false);

        $caller = $this->resolveCaller($options);
        if (\kernelCapabilityActorRequirement($requestedCapabilityId) === 'required'
            && (!is_array($caller['user'] ?? null) || $caller['user'] === [])) {
            if (function_exists('write_log')) {
                \write_log('capability_actor_required', 'warning', [
                    'capability_id' => $requestedCapabilityId,
                    'caller_module' => $caller['module'] ?? null,
                    'request_id' => $caller['request_id'] ?? null,
                ]);
            }
            throw new CapabilityCallException(
                'Capability requires an authenticated actor: ' . $requestedCapabilityId,
                $requestedCapabilityId,
                null
            );
        }

        $capabilityId = $this->registry->resolve($capabilityId);
        $explicitTransportKeys = array_values(array_intersect(array_keys($options), [
            'timeout_ms',
            'retries',
            'retry_delay_ms',
            'retry_backoff_multiplier',
            'breaker_threshold',
            'breaker_window_sec',
            'breaker_cooldown_sec',
            'metrics_max_samples',
        ]));
        $settings = $this->resolveOptions($options, $capabilityId);
        $callOptions = array_merge($settings, $options);
        $callOptions['_explicit_transport_option_keys'] = $explicitTransportKeys;

        $resolutionOptions = $options;
        $resolutionOptions['tenant_id'] = $this->resolveTenantId($options);
        $resolution = $this->resolver->resolve($requestedCapabilityId, $caller, $resolutionOptions, $provider);
        $this->emitResolutionObservability($capabilityId, $caller, $resolution);
        // Log-only grant-matrix evaluation for UNGOVERNED calls (docs/architecture/per-role-grant-matrix.md).
        // It records what a declared ceiling would decide; it never changes the outcome.
        if (class_exists(AuthorizationShadow::class)) {
            AuthorizationShadow::record($resolution);
        }

        if (($resolution['declared']['state'] ?? false) !== true) {
            throw new CapabilityNotFoundException("Capability not found: {$capabilityId}");
        }
        if (($resolution['eligible']['state'] ?? false) !== true) {
            if ($provider !== null && $provider !== '' && $this->hasExplicitMismatch($resolution)) {
                throw new CapabilityNotFoundException("Capability provider '{$provider}' not found for: {$capabilityId}");
            }
            $this->logDenied($capabilityId, $caller, 'caller_policy');
            throw new CapabilityNotFoundException("No permitted capability providers for: {$capabilityId}");
        }
        if (($resolution['authorized']['reason_code'] ?? '') === 'authorization_registry_unavailable') {
            throw new CapabilityAuthorizationRegistryUnavailableException(
                (string)($resolution['authorization_registry_error'] ?? 'capability authorization registry unavailable')
            );
        }
        if (($resolution['authorized']['state'] ?? false) !== true) {
            $lastDeniedReason = $this->lastAuthorizationReason($resolution);
            throw new CapabilityCallException('Capability authorization denied: ' . $lastDeniedReason, $capabilityId, $provider);
        }

        $providers = $this->providersByIds($capabilityId, (array)($resolution['authorized_provider_ids'] ?? []));

        try {
            $result = match ($mode) {
                'pipeline' => $this->callPipeline($capabilityId, $payload, $providers, $callOptions),
                'fanout' => $this->callFanout($capabilityId, $payload, $providers, $strict, $callOptions),
                'first' => $this->callFirst($capabilityId, $payload, $providers, $callOptions),
                default => throw new CapabilityException("Unknown capability call mode: {$mode}"),
            };

            $usedProviders = $this->providersForMode($providers, $mode);
            $this->trace($capabilityId, $mode, $provider, true, microtime(true) - $t0, null, $caller, $usedProviders, $requestedCapabilityId);
            return $result;
        } catch (\Throwable $e) {
            $usedProviders = $this->providersForMode($providers ?? [], $mode);
            $this->trace($capabilityId, $mode, $provider, false, microtime(true) - $t0, $e->getMessage(), $caller, $usedProviders, $requestedCapabilityId);
            throw $e;
        }
    }

    /**
     * The pre-dispatch decision, as an API.
     *
     * Diagnostics need to ask exactly the question dispatch asks, or they will
     * disagree with it - and introspection that disagrees with dispatch is worse
     * than none. This runs the same two gates `call()` runs, in the same order
     * (caller policy, then the authorization registry), against the same
     * resolved providers, and returns whatever survives.
     *
     * It never invokes a provider, never registers one, and never changes an
     * authorization outcome: an empty return means dispatch would be denied.
     *
     * @param array<string,mixed> $caller   resolved caller identity
     * @param array<string,mixed> $options  dispatch options (tenant scope, etc.)
     * @return array<int, array{provider: string, modes: string[], handler: callable, meta?: array}>
     */
    public function authorizedProviders(string $capabilityId, array $caller, array $options = [], ?string $explicitProvider = null): array
    {
        $options['tenant_id'] = $this->resolveTenantId($options);
        $resolution = $this->resolver->resolve($capabilityId, $caller, $options, $explicitProvider);
        if (($resolution['authorized']['reason_code'] ?? '') === 'authorization_registry_unavailable') {
            throw new CapabilityAuthorizationRegistryUnavailableException(
                (string)($resolution['authorization_registry_error'] ?? 'capability authorization registry unavailable')
            );
        }
        return $this->providersByIds((string)$resolution['resolved_id'], (array)($resolution['authorized_provider_ids'] ?? []));
    }

    /** @return array<string,mixed> */
    public function explainCapability(string $capabilityId, array $options = [], ?string $explicitProvider = null): array
    {
        $caller = $this->resolveCaller($options);
        $explicitProvider ??= isset($options['provider']) ? (string)$options['provider'] : null;
        $options['tenant_id'] = $this->resolveTenantId($options);
        $resolution = $this->resolver->resolve($capabilityId, $caller, $options, $explicitProvider);
        foreach ($resolution['providers'] as &$provider) {
            unset($provider['_authorization_decision']);
        }
        unset($provider, $resolution['authorization_registry_error']);
        return $resolution;
    }

    /**
     * @param array<int, array{provider: string, modes: string[], handler: callable, meta?: array}> $providers
     * @return array<int, array{provider: string, modes: string[], handler: callable, meta?: array}>
     */
    /** @return array<int,array<string,mixed>> */
    private function providersByIds(string $capabilityId, array $ids): array
    {
        $wanted = array_fill_keys(array_map('strval', $ids), true);
        return array_values(array_filter(
            $this->registry->providers($capabilityId),
            static fn(array $provider): bool => isset($wanted[(string)($provider['provider'] ?? '')])
        ));
    }

    private function hasExplicitMismatch(array $resolution): bool
    {
        foreach ((array)($resolution['providers'] ?? []) as $provider) {
            if (($provider['eligible']['reason_code'] ?? '') === 'explicit_provider_mismatch') {
                return true;
            }
        }
        return false;
    }

    private function lastAuthorizationReason(array $resolution): string
    {
        $reason = 'missing_policy_row';
        foreach ((array)($resolution['providers'] ?? []) as $provider) {
            if (($provider['eligible']['state'] ?? false) === true && ($provider['authorization']['allowed'] ?? false) !== true) {
                $reason = (string)($provider['authorization']['reason'] ?? $reason);
            }
        }
        return $reason;
    }

    private function emitResolutionObservability(string $capabilityId, array $caller, array $resolution): void
    {
        $authorizationRegistry = ($resolution['governed'] ?? false) ? new CapabilityAuthorizationRegistry() : null;
        foreach ((array)($resolution['providers'] ?? []) as $provider) {
            $providerId = (string)($provider['provider'] ?? '');
            $reason = (string)($provider['eligible']['reason_code'] ?? '');
            if ($reason === 'provider_inactive' && function_exists('write_log')) {
                write_log("Capability provider '{$providerId}' skipped — module not active for tenant", 'warning', [
                    'capability_id' => $capabilityId,
                    'provider' => $providerId,
                    'caller_module' => (string)($caller['module'] ?? ''),
                ]);
            } elseif ($reason === 'integration_required' && function_exists('write_log')) {
                $callerModule = (string)($caller['module'] ?? '') ?: 'kernel';
                write_log("Capability provider '{$providerId}' skipped — caller '{$callerModule}' has no declared integration for '{$capabilityId}'", 'warning', [
                    'capability_id' => $capabilityId,
                    'provider' => $providerId,
                    'caller_module' => $callerModule,
                ]);
            } elseif ($reason === 'integration_not_enabled' && function_exists('write_log')) {
                $callerModule = (string)($caller['module'] ?? '') ?: 'kernel';
                write_log("Capability provider '{$providerId}' skipped — integration '{$callerModule}' → '{$providerId}' is declared but not enabled for this tenant", 'warning', [
                    'capability_id' => $capabilityId,
                    'provider' => $providerId,
                    'caller_module' => $callerModule,
                ]);
            }

            if ($authorizationRegistry !== null
                && ($provider['eligible']['state'] ?? false) === true
                && is_array($provider['_authorization_decision'] ?? null)
                && ($provider['_authorization_decision']['reason'] ?? '') !== 'authorization_registry_unavailable') {
                $authorizationRegistry->auditDecision($provider['_authorization_decision']);
            }
        }
    }

    private function resolveTenantId(array $options): string
    {
        $tenantId = $options['tenant_id'] ?? kernel_request_context_get('tenant_id') ?? null;
        if ($tenantId === null && function_exists('app')) {
            try {
                $tenantId = app()->tenantId ?? null;
                if ($tenantId === null && method_exists(app(), 'tenant')) {
                    $tenantId = app()->tenant()->current();
                }
            } catch (\Throwable $e) {
                $tenantId = null;
            }
        }

        return trim((string)$tenantId);
    }

    private function trace(
        string $capabilityId,
        string $mode,
        ?string $requestedProvider,
        bool $ok,
        float $durationSec,
        ?string $error,
        array $caller = [],
        array $usedProviders = [],
        ?string $requestedCapabilityId = null
    ): void
    {
        if (!$this->traceEnabled()) {
            return;
        }

        try {
            $requestId = $caller['request_id'] ?? (function_exists('request_id') ? request_id() : null);
            $callerModule = $caller['module'] ?? null;
            $callerUser = $caller['user'] ?? null;
            $callerUserId = is_array($callerUser) ? ($callerUser['id'] ?? $callerUser['sub'] ?? null) : null;
            $callerRole = is_array($callerUser) ? ($callerUser['role'] ?? null) : null;
            $providers = array_values(array_filter($usedProviders, fn($p) => is_string($p) && $p !== ''));

            // app() helper exists in this project via bootstrap.php
            app()->log('capability.call', $ok ? 'info' : 'error', [
                'capability_id' => $capabilityId,
                'requested_capability_id' => $requestedCapabilityId !== $capabilityId ? $requestedCapabilityId : null,
                'mode' => $mode,
                'requested_provider' => $requestedProvider,
                'providers' => $providers,
                'caller_module' => $callerModule,
                'caller_user_id' => $callerUserId,
                'caller_role' => $callerRole,
                'request_id' => $requestId,
                'ok' => $ok,
                'duration_ms' => (int)round($durationSec * 1000),
                'error' => $error,
            ]);
        } catch (\Throwable $e) {
            // Never fail capability calls due to tracing.
        }
    }

    /**
     * @param array<int, array{provider: string, modes: string[], handler: callable}> $providers
     */
    private function callFirst(string $capabilityId, mixed $payload, array $providers, array $options): mixed
    {
        $p = $providers[0];
        if (!$this->supportsMode($p, 'first')) {
            throw new CapabilityCallException("Provider does not support mode 'first'", $capabilityId, (string)$p['provider']);
        }

        return $this->callProvider($capabilityId, $payload, $p, $options);
    }

    /**
     * Pipeline: each provider receives previous output.
     *
     * Convention: a provider can return null to mean "no change" and the pipeline continues.
     * This is important for authenticate() style chains.
     *
     * @param array<int, array{provider: string, modes: string[], handler: callable}> $providers
     */
    private function callPipeline(string $capabilityId, mixed $payload, array $providers, array $options): mixed
    {
        $value = $payload;
        $changed = false;
        $strict = (bool)($options['strict_pipeline'] ?? false);
        $stopOnFirstSuccess = $capabilityId === 'kernel.auth.authenticate@1';
        foreach ($providers as $p) {
            if (!$this->supportsMode($p, 'pipeline')) {
                continue;
            }

            try {
                $out = $this->callProvider($capabilityId, $value, $p, $options);
                if ($out !== null) {
                    $value = $out;
                    $changed = true;
                    if ($stopOnFirstSuccess) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                if ($strict) {
                    throw new CapabilityCallException("Capability pipeline provider failed", $capabilityId, (string)$p['provider'], $e);
                }
                // Non-strict pipeline: a failing provider is treated as "no change".
                // This is important for auth pipelines where some providers may be misconfigured
                // or temporarily unhealthy; we should continue to the next provider.
                continue;
            }
        }
        return $changed ? $value : null;
    }

    /**
     * Fanout: call all providers and return a summary.
     *
     * @param array<int, array{provider: string, modes: string[], handler: callable}> $providers
     */
    private function callFanout(string $capabilityId, mixed $payload, array $providers, bool $strict, array $options): array
    {
        $results = [];
        $errors = [];

        foreach ($providers as $p) {
            if (!$this->supportsMode($p, 'fanout')) {
                continue;
            }

            try {
                $results[(string)$p['provider']] = $this->callProvider($capabilityId, $payload, $p, $options);
            } catch (\Throwable $e) {
                $errors[(string)$p['provider']] = $e->getMessage();
                if ($strict) {
                    throw new CapabilityCallException("Capability fanout provider failed", $capabilityId, (string)$p['provider'], $e);
                }
            }
        }

        return ['results' => $results, 'errors' => $errors];
    }

    private function callProvider(string $capabilityId, mixed $payload, array $provider, array $options): mixed
    {
        $providerId = (string)($provider['provider'] ?? '');
        $settings = $this->resolveProviderOptions($provider, $options);
        $caller = $this->resolveCaller($options);

        $this->assertSchema($capabilityId, $payload, $provider, 'input', $settings);

        if ($this->isBreakerOpen($capabilityId, $providerId)) {
            throw new CapabilityCallException('Capability circuit open', $capabilityId, $providerId);
        }

        // Track probe request in half-open state
        $breakerKey = $this->breakerKey($capabilityId, $providerId);
        $bState = &$this->breakerState();
        if (!empty($bState[$breakerKey]['half_open'] ?? false)) {
            $bState[$breakerKey]['probe_count'] = (int)($bState[$breakerKey]['probe_count'] ?? 0) + 1;
        }

        $attempts = max(1, 1 + max(0, (int)$settings['retries']));
        $lastError = null;
        $tenantId = $this->resolveTenantId($options);

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $t0 = microtime(true);
            $previousContext = \kernel_request_context_get('_capability_call_context');
            \kernel_request_context_set('_capability_call_context', [
                'module' => $caller['module'] ?? 'kernel',
                'user' => $caller['user'] ?? null,
                'request_id' => $caller['request_id'] ?? null,
                'tenant_id' => $tenantId,
                'timeout_ms' => (int)$settings['timeout_ms'],
            ]);

            // F11: Arm pcntl_alarm so SIGALRM interrupts blocking handlers that exceed timeout_ms.
            $timeoutSeconds = (int)ceil((int)$settings['timeout_ms'] / 1000);
            $pcntlAvailable = $timeoutSeconds > 0
                && \function_exists('pcntl_alarm')
                && \function_exists('pcntl_signal')
                && \function_exists('pcntl_async_signals');
            if ($pcntlAvailable) {
                \pcntl_async_signals(true);
                \pcntl_signal(\SIGALRM, static function () use ($capabilityId, $providerId): void {
                    throw new CapabilityCallException('Capability timeout (SIGALRM)', $capabilityId, $providerId);
                });
                \pcntl_alarm($timeoutSeconds);
            }

            try {
                if ($providerId !== '' && $providerId !== 'kernel' && \function_exists('moduleWithContext')) {
                    $result = \moduleWithContext($providerId, static function () use ($provider, $payload, $capabilityId, $providerId): mixed {
                        return ($provider['handler'])($payload, $capabilityId, $providerId);
                    });
                } else {
                    $result = ($provider['handler'])($payload, $capabilityId, $providerId);
                }
                $durationMs = (int)round((microtime(true) - $t0) * 1000);
                if ($durationMs > (int)$settings['timeout_ms']) {
                    throw new CapabilityCallException('Capability call timed out', $capabilityId, $providerId);
                }

                $this->assertSchema($capabilityId, $result, $provider, 'output', $settings);

                $this->recordBreakerSuccess($capabilityId, $providerId);
                $this->updateMetrics($capabilityId, $providerId, $durationMs, true, (int)$settings['metrics_max_samples']);
                return $result;
            } catch (\Throwable $e) {
                $durationMs = (int)round((microtime(true) - $t0) * 1000);
                $this->recordBreakerFailure($capabilityId, $providerId, $settings);
                $this->updateMetrics($capabilityId, $providerId, $durationMs, false, (int)$settings['metrics_max_samples']);

                $lastError = $e instanceof CapabilityCallException
                    ? $e
                    : new CapabilityCallException('Capability call failed', $capabilityId, $providerId, $e);

                if ($attempt < $attempts - 1 && (int)$settings['retry_delay_ms'] > 0) {
                    $delayMs = (int)round(
                        (int)$settings['retry_delay_ms']
                        * ((float)$settings['retry_backoff_multiplier'] ** $attempt)
                    );
                    usleep(max(0, $delayMs) * 1000);
                }
            } finally {
                // F11: Cancel the alarm to avoid spurious SIGALRM on the next attempt or caller.
                if ($pcntlAvailable) {
                    \pcntl_alarm(0);
                }
                if ($previousContext === null) {
                    \kernel_request_context_delete('_capability_call_context');
                } else {
                    \kernel_request_context_set('_capability_call_context', $previousContext);
                }
            }
        }

        if ($lastError instanceof \Throwable) {
            throw $lastError;
        }

        throw new CapabilityCallException('Capability call failed', $capabilityId, $providerId);
    }

    private function assertSchema(string $capabilityId, mixed $value, array $provider, string $direction, array $settings): void
    {
        $meta = is_array($provider['meta'] ?? null) ? $provider['meta'] : [];
        $schema = $this->schemaForDirection(is_array($meta['schema'] ?? null) ? $meta['schema'] : null, $direction);
        if ($schema === null) {
            return;
        }

        $errors = [];
        $rootPath = $direction === 'output' ? 'result' : 'payload';
        if (!$this->validateSchema($value, $schema, $rootPath, $errors)) {
            $this->handleSchemaViolation(
                $capabilityId,
                (string)($provider['provider'] ?? ''),
                $direction,
                $errors,
                $settings
            );
        }
    }

    private function schemaForDirection(?array $schema, string $direction): ?array
    {
        if ($schema === null || $schema === []) {
            return null;
        }

        if (isset($schema['input']) || isset($schema['output'])) {
            $directionSchema = $schema[$direction] ?? null;
            return is_array($directionSchema) ? $directionSchema : null;
        }

        return $direction === 'input' ? $schema : null;
    }

    private function handleSchemaViolation(string $capabilityId, string $providerId, string $direction, array $errors, array $settings): void
    {
        $message = 'Capability ' . $direction . ' schema validation failed: ' . implode('; ', $errors);
        $mode = strtolower((string)($settings['schema_validation_mode'] ?? 'warn'));

        if ($mode === 'enforce') {
            throw new CapabilityCallException($message, $capabilityId, $providerId);
        }

        $this->logSchemaViolation($capabilityId, $providerId, $direction, $errors);
    }

    private function logSchemaViolation(string $capabilityId, string $providerId, string $direction, array $errors): void
    {
        try {
            $ctx = $this->resolveCaller([]);
            app()->log('capability.schema_violation', 'warning', [
                'capability_id' => $capabilityId,
                'provider' => $providerId,
                'direction' => $direction,
                'errors' => array_values($errors),
                'caller_module' => $ctx['module'] ?? null,
                'caller_user_id' => is_array($ctx['user'] ?? null) ? ($ctx['user']['id'] ?? $ctx['user']['sub'] ?? null) : null,
                'request_id' => $ctx['request_id'] ?? (function_exists('request_id') ? request_id() : null),
            ]);
        } catch (\Throwable $e) {
        }
    }

    private function validateSchema(mixed $value, array $schema, string $path, array &$errors): bool
    {
        $type = $schema['type'] ?? null;
        if ($type !== null) {
            $ok = match ($type) {
                'object' => is_array($value),
                'array' => is_array($value),
                'string' => is_string($value),
                'number' => is_int($value) || is_float($value),
                'integer' => is_int($value),
                'boolean' => is_bool($value),
                default => true,
            };
            if (!$ok) {
                $errors[] = "{$path} should be {$type}";
                return false;
            }
        }

        if (($schema['type'] ?? null) === 'object') {
            $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
            foreach ($required as $req) {
                if (is_string($req) && $req !== '' && (!is_array($value) || !array_key_exists($req, $value))) {
                    $errors[] = "{$path}.{$req} is required";
                }
            }

            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            if (is_array($value)) {
                foreach ($properties as $prop => $propSchema) {
                    if (!is_string($prop) || !is_array($propSchema)) {
                        continue;
                    }
                    if (array_key_exists($prop, $value)) {
                        $this->validateSchema($value[$prop], $propSchema, $path . '.' . $prop, $errors);
                    }
                }
            }
        }

        if (($schema['type'] ?? null) === 'array' && is_array($value)) {
            $itemSchema = is_array($schema['items'] ?? null) ? $schema['items'] : null;
            if ($itemSchema) {
                foreach ($value as $idx => $item) {
                    $this->validateSchema($item, $itemSchema, $path . '[' . $idx . ']', $errors);
                }
            }
        }

        return empty($errors);
    }

    public function resolveCaller(array $options): array
    {
        $ctx = function_exists('capability_call_context') ? capability_call_context() : null;
        $ctx = is_array($ctx) ? $ctx : [];
        $explicitCaller = is_array($options['caller'] ?? null) ? $options['caller'] : [];

        $ambientModule = is_string($ctx['module'] ?? null) ? trim($ctx['module']) : '';
        $module = $ambientModule !== ''
            ? $ambientModule
            : ($options['caller_module'] ?? ($explicitCaller['module'] ?? 'kernel'));
        $user = is_array($ctx['user'] ?? null)
            ? $ctx['user']
            : ($options['caller_user'] ?? ($explicitCaller['user'] ?? (function_exists('app') ? app()->user() : null)));
        $requestId = is_string($ctx['request_id'] ?? null)
            ? $ctx['request_id']
            : ($options['request_id'] ?? (function_exists('request_id') ? request_id() : null));

        return [
            'module' => is_string($module) ? $module : 'kernel',
            'user' => is_array($user) ? $user : null,
            'request_id' => is_string($requestId) ? $requestId : null,
        ];
    }

    public function resolveSchemaMode(string $capabilityId): string
    {
        $config = [];
        try {
            $config = app()->config('app.capabilities', []);
        } catch (\Throwable $e) {
            $config = [];
        }

        $perCap = is_array($config['schema_modes'] ?? null) ? $config['schema_modes'] : [];
        if (isset($perCap[$capabilityId]) && is_string($perCap[$capabilityId]) && $perCap[$capabilityId] !== '') {
            return strtolower($perCap[$capabilityId]);
        }

        return strtolower((string)($config['schema_validation_mode'] ?? 'warn'));
    }

    private function resolveOptions(array $options, ?string $capabilityId = null): array
    {
        $config = [];
        try {
            $config = app()->config('app.capabilities', []);
        } catch (\Throwable $e) {
            $config = [];
        }

        $schemaMode = (string)($options['schema_validation_mode'] ?? '');
        if ($schemaMode === '' && $capabilityId !== null) {
            $schemaMode = $this->resolveSchemaMode($capabilityId);
        }
        if ($schemaMode === '') {
            $schemaMode = (string)($config['schema_validation_mode'] ?? 'warn');
        }

        return [
            'timeout_ms' => (int)($options['timeout_ms'] ?? $config['timeout_ms'] ?? 2000),
            'retries' => (int)($options['retries'] ?? $config['retries'] ?? 0),
            'retry_delay_ms' => (int)($options['retry_delay_ms'] ?? $config['retry_delay_ms'] ?? 100),
            'retry_backoff_multiplier' => (float)($options['retry_backoff_multiplier'] ?? $config['retry_backoff_multiplier'] ?? 1.0),
            'breaker_threshold' => (int)($options['breaker_threshold'] ?? $config['breaker_threshold'] ?? 5),
            'breaker_window_sec' => (int)($options['breaker_window_sec'] ?? $config['breaker_window_sec'] ?? 30),
            'breaker_cooldown_sec' => (int)($options['breaker_cooldown_sec'] ?? $config['breaker_cooldown_sec'] ?? 60),
            'metrics_max_samples' => (int)($options['metrics_max_samples'] ?? $config['metrics_max_samples'] ?? 200),
            'schema_validation_mode' => $schemaMode,
        ];
    }

    private function resolveProviderOptions(array $provider, array $options): array
    {
        $meta = is_array($provider['meta'] ?? null) ? $provider['meta'] : [];
        $explicitKeys = is_array($options['_explicit_transport_option_keys'] ?? null)
            ? $options['_explicit_transport_option_keys']
            : [];

        // The auto-entity timeout is a fallback tier, not an explicit caller timeout.
        $autoFallback = (int)($options['_auto_entity_timeout_fallback_ms'] ?? 0);
        if ($autoFallback > 0 && !in_array('timeout_ms', $explicitKeys, true)) {
            $options['timeout_ms'] = $autoFallback;
        }

        $keys = [
            'timeout_ms',
            'retries',
            'retry_delay_ms',
            'retry_backoff_multiplier',
            'breaker_threshold',
            'breaker_window_sec',
            'breaker_cooldown_sec',
            'metrics_max_samples',
        ];

        foreach ($keys as $key) {
            if (array_key_exists($key, $meta) && !in_array($key, $explicitKeys, true)) {
                $options[$key] = $meta[$key];
            }
        }

        return $options;
    }

    private function providersForMode(array $providers, string $mode): array
    {
        if ($mode === 'first') {
            $first = $providers[0] ?? null;
            return $first ? [(string)($first['provider'] ?? '')] : [];
        }

        $list = [];
        foreach ($providers as $p) {
            if ($this->supportsMode($p, $mode)) {
                $list[] = (string)($p['provider'] ?? '');
            }
        }
        return $list;
    }

    private function logDenied(string $capabilityId, array $caller, string $reason): void
    {
        try {
            app()->log('capability.denied', 'warning', [
                'capability_id' => $capabilityId,
                'caller_module' => $caller['module'] ?? null,
                'caller_user_id' => is_array($caller['user'] ?? null) ? ($caller['user']['id'] ?? $caller['user']['sub'] ?? null) : null,
                'reason' => $reason,
                'request_id' => $caller['request_id'] ?? (function_exists('request_id') ? request_id() : null),
            ]);
        } catch (\Throwable $e) {
        }
    }

    private function metricsFile(): string
    {
        if (\function_exists('capability_cache_path')) {
            return \capability_cache_path('capability_metrics.json');
        }

        $storage = app()->config('paths.storage', defined('STORAGE_PATH') ? STORAGE_PATH : __DIR__);
        return rtrim($storage, '/') . '/cache/capability_metrics.json';
    }

    private function breakerFile(): string
    {
        if (\function_exists('capability_cache_path')) {
            return \capability_cache_path('capability_breakers.json');
        }

        $storage = app()->config('paths.storage', defined('STORAGE_PATH') ? STORAGE_PATH : __DIR__);
        return rtrim($storage, '/') . '/cache/capability_breakers.json';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function &metricsState(): array
    {
        if ($this->metricsStateCache === null) {
            $this->metricsStateCache = $this->loadState('metrics');
        }

        return $this->metricsStateCache;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function &breakerState(): array
    {
        if ($this->breakerStateCache === null) {
            $this->breakerStateCache = $this->loadState('breakers');
        }

        return $this->breakerStateCache;
    }

    /**
     * Load breaker/metrics state from APCu (preferred) or file fallback.
     */
    private function loadState(string $kind): array
    {
        $apcuKey = 'ikabud_capbus_' . $kind;
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            $success = false;
            $data = apcu_fetch($apcuKey, $success);
            if ($success && is_array($data)) {
                return $data;
            }
        }
        return $this->loadJsonFile($kind === 'metrics' ? $this->metricsFile() : $this->breakerFile());
    }

    /**
     * Save breaker/metrics state to APCu (preferred) and file fallback.
     */
    private function saveState(string $kind, array $data): void
    {
        $apcuKey = 'ikabud_capbus_' . $kind;
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_store($apcuKey, $data, 3600);
        }

        $path = $kind === 'metrics' ? $this->metricsFile() : $this->breakerFile();
        $this->saveJsonFile($path, $data);
    }

    private function loadJsonFile(string $path): array
    {
        $data = [];
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $decoded = $raw ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
        return $data;
    }

    private function saveJsonFile(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, json_encode($data), LOCK_EX);
    }

    private function mutateJsonFile(string $path, callable $mutator): array
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            $current = $this->loadJsonFile($path);
            $next = $mutator($current);
            if (!is_array($next)) {
                $next = $current;
            }
            $this->saveJsonFile($path, $next);
            return $next;
        }

        $state = [];
        if (@flock($fh, LOCK_EX)) {
            rewind($fh);
            $raw = stream_get_contents($fh);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $state = $decoded;
            }

            $next = $mutator($state);
            if (!is_array($next)) {
                $next = $state;
            }

            $encoded = json_encode($next);
            if (!is_string($encoded)) {
                $encoded = '{}';
            }

            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, $encoded);
            fflush($fh);
            @flock($fh, LOCK_UN);
            fclose($fh);
            return $next;
        }

        fclose($fh);
        $current = $this->loadJsonFile($path);
        $next = $mutator($current);
        if (!is_array($next)) {
            $next = $current;
        }
        $this->saveJsonFile($path, $next);
        return $next;
    }

    private function breakerKey(string $capabilityId, string $providerId): string
    {
        return $capabilityId . '|' . $providerId;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function applyBreakerSuccess(array &$state, string $key): void
    {
        if (isset($state[$key]) && is_array($state[$key])) {
            $state[$key]['failures'] = 0;
            $state[$key]['first_failure'] = 0;
            $state[$key]['open_until'] = 0;
            $state[$key]['half_open'] = false;
            $state[$key]['manual_trip'] = false;
            $state[$key]['probe_count'] = 0;
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function applyBreakerFailure(array &$state, string $key, array $settings, int $now): void
    {
        $entry = $state[$key] ?? [
            'failures' => 0,
            'first_failure' => $now,
            'open_until' => 0,
            'half_open' => false,
            'manual_trip' => false,
            'probe_count' => 0,
        ];

        if (!is_array($entry)) {
            $entry = [
                'failures' => 0,
                'first_failure' => $now,
                'open_until' => 0,
                'half_open' => false,
                'manual_trip' => false,
                'probe_count' => 0,
            ];
        }

        // If currently half-open, a failure means the probe failed — re-open breaker
        if (!empty($entry['half_open'])) {
            $cooldown = max(1, (int)($settings['breaker_cooldown_sec'] ?? 60));
            $entry['open_until'] = $now + $cooldown;
            $entry['half_open'] = false;
            $entry['probe_count'] = 0;
            $state[$key] = $entry;
            return;
        }

        $window = max(1, (int)($settings['breaker_window_sec'] ?? 30));
        if ((int)($entry['first_failure'] ?? 0) + $window < $now) {
            $entry['failures'] = 0;
            $entry['first_failure'] = $now;
        }

        $entry['failures'] = (int)($entry['failures'] ?? 0) + 1;
        $threshold = max(1, (int)($settings['breaker_threshold'] ?? 5));
        if ($entry['failures'] >= $threshold) {
            $cooldown = max(1, (int)($settings['breaker_cooldown_sec'] ?? 60));
            $entry['open_until'] = $now + $cooldown;
        }

        $state[$key] = $entry;
    }

    /**
     * Check if the circuit breaker is open.
     * After cooldown expires the breaker enters half-open state: one probe
     * request is allowed. If that probe fails, the breaker re-opens.
     */
    private function isBreakerOpen(string $capabilityId, string $providerId): bool
    {
        $state = &$this->breakerState();
        $key = $this->breakerKey($capabilityId, $providerId);
        $entry = $state[$key] ?? null;
        if (!is_array($entry)) {
            return false;
        }

        // Manual override — permanently tripped until manual reset
        if (!empty($entry['manual_trip'])) {
            return true;
        }

        $openUntil = (int)($entry['open_until'] ?? 0);
        $now = time();

        if ($openUntil <= 0) {
            return false;
        }

        // Still within cooldown — fully open
        if ($openUntil > $now) {
            return true;
        }

        // Cooldown expired — enter half-open state: allow exactly one probe
        if (empty($entry['half_open'])) {
            $state[$key]['half_open'] = true;
            $state[$key]['probe_count'] = 0;
            $this->fireBreakerEvent('capability.breaker.half_open', $capabilityId, $providerId);
            return false;  // Allow the probe request through
        }

        // Already in half-open and another request arrives — block until probe resolves
        $probeCount = (int)($entry['probe_count'] ?? 0);
        if ($probeCount > 0) {
            return true;  // Only one probe at a time
        }

        return false;
    }

    private function recordBreakerSuccess(string $capabilityId, string $providerId): void
    {
        $key = $this->breakerKey($capabilityId, $providerId);
        $state = &$this->breakerState();
        $wasOpen = $this->breakerWasOpen($state, $key);
        $this->applyBreakerSuccess($state, $key);
        $this->breakerOperations[$key][] = ['type' => 'success'];

        if ($wasOpen) {
            $this->fireBreakerEvent('capability.breaker.closed', $capabilityId, $providerId);
        }
    }

    private function recordBreakerFailure(string $capabilityId, string $providerId, array $settings): void
    {
        $key = $this->breakerKey($capabilityId, $providerId);
        $now = time();

        $state = &$this->breakerState();
        $wasOpen = $this->breakerWasOpen($state, $key);
        $wasHalfOpen = !empty($state[$key]['half_open'] ?? false);
        $this->applyBreakerFailure($state, $key, $settings, $now);
        $this->breakerOperations[$key][] = [
            'type' => 'failure',
            'now' => $now,
            'settings' => $settings,
        ];

        $isNowOpen = $this->breakerWasOpen($state, $key);
        if ($isNowOpen && !$wasOpen) {
            $this->fireBreakerEvent('capability.breaker.opened', $capabilityId, $providerId);
        } elseif ($wasHalfOpen && $isNowOpen) {
            // Half-open probe failed — re-opened
            $this->fireBreakerEvent('capability.breaker.opened', $capabilityId, $providerId);
        }
    }

    /**
     * Manually trip a circuit breaker (admin override). Stays open until manualReset().
     */
    public function manualTrip(string $capabilityId, string $providerId): void
    {
        $key = $this->breakerKey($capabilityId, $providerId);
        $state = &$this->breakerState();
        $entry = $state[$key] ?? [];
        if (!is_array($entry)) {
            $entry = [];
        }
        $entry['manual_trip'] = true;
        $entry['open_until'] = PHP_INT_MAX;
        $entry['half_open'] = false;
        $state[$key] = $entry;
        $this->breakerOperations[$key][] = ['type' => 'manual_trip'];
        $this->fireBreakerEvent('capability.breaker.opened', $capabilityId, $providerId, ['manual' => true]);
    }

    /**
     * Manually reset a circuit breaker (admin override). Clears manual trip and failure state.
     */
    public function manualReset(string $capabilityId, string $providerId): void
    {
        $key = $this->breakerKey($capabilityId, $providerId);
        $state = &$this->breakerState();
        $state[$key] = [
            'failures' => 0,
            'first_failure' => 0,
            'open_until' => 0,
            'half_open' => false,
            'manual_trip' => false,
            'probe_count' => 0,
        ];
        $this->breakerOperations[$key][] = ['type' => 'manual_reset'];
        $this->fireBreakerEvent('capability.breaker.closed', $capabilityId, $providerId, ['manual' => true]);
    }

    private function breakerWasOpen(array $state, string $key): bool
    {
        $entry = $state[$key] ?? null;
        if (!is_array($entry)) {
            return false;
        }
        if (!empty($entry['manual_trip'])) {
            return true;
        }
        return (int)($entry['open_until'] ?? 0) > time();
    }

    private function fireBreakerEvent(string $event, string $capabilityId, string $providerId, array $extra = []): void
    {
        if (!\function_exists('app')) {
            return;
        }
        try {
            app()->events()->fire($event, array_merge([
                'capability_id' => $capabilityId,
                'provider' => $providerId,
                'timestamp' => time(),
            ], $extra));
        } catch (\Throwable $ignored) {
            // Never let event firing break the breaker itself
        }
    }

    private function updateMetrics(string $capabilityId, string $providerId, int $durationMs, bool $ok, int $maxSamples): void
    {
        $key = $this->breakerKey($capabilityId, $providerId);
        $metrics = &$this->metricsState();
        $entry = $metrics[$key] ?? [
            'count' => 0,
            'errors' => 0,
            'durations' => [],
            'p95_ms' => 0,
            'last_ms' => 0,
        ];

        if (!is_array($entry)) {
            $entry = [
                'count' => 0,
                'errors' => 0,
                'durations' => [],
                'p95_ms' => 0,
                'last_ms' => 0,
            ];
        }

        $entry['count'] = (int)$entry['count'] + 1;
        if (!$ok) {
            $entry['errors'] = (int)$entry['errors'] + 1;
        }
        $entry['last_ms'] = $durationMs;
        $durations = is_array($entry['durations'] ?? null) ? array_map('intval', $entry['durations']) : [];
        $durations[] = $durationMs;
        if (count($durations) > $maxSamples) {
            $durations = array_slice($durations, -$maxSamples);
        }
        $entry['durations'] = $durations;
        $entry['p95_ms'] = $this->calculateP95($durations);

        $metrics[$key] = $entry;

        $delta = $this->metricsDeltas[$key] ?? [
            'count' => 0,
            'errors' => 0,
            'durations' => [],
            'last_ms' => 0,
            'max_samples' => $maxSamples,
        ];
        $delta['count']++;
        if (!$ok) {
            $delta['errors']++;
        }
        $delta['last_ms'] = $durationMs;
        $delta['max_samples'] = max((int)$delta['max_samples'], $maxSamples);
        $deltaDurations = is_array($delta['durations'] ?? null) ? $delta['durations'] : [];
        $deltaDurations[] = $durationMs;
        if (count($deltaDurations) > $delta['max_samples']) {
            $deltaDurations = array_slice($deltaDurations, -$delta['max_samples']);
        }
        $delta['durations'] = $deltaDurations;
        $this->metricsDeltas[$key] = $delta;
    }

    private function calculateP95(array $values): int
    {
        if (empty($values)) {
            return 0;
        }
        $values = array_values($values);
        sort($values);
        $idx = (int)floor(0.95 * (count($values) - 1));
        return (int)$values[$idx];
    }

    public function healthForProvider(string $capabilityId, string $providerId): array
    {
        $key = $this->breakerKey($capabilityId, $providerId);
        $metrics = $this->metricsState();
        $breakers = $this->breakerState();

        $m = $metrics[$key] ?? null;
        $b = $breakers[$key] ?? null;
        $now = time();

        return [
            'count' => is_array($m) ? (int)($m['count'] ?? 0) : 0,
            'errors' => is_array($m) ? (int)($m['errors'] ?? 0) : 0,
            'p95_ms' => is_array($m) ? (int)($m['p95_ms'] ?? 0) : 0,
            'last_ms' => is_array($m) ? (int)($m['last_ms'] ?? 0) : 0,
            'breaker_open' => is_array($b) && ((int)($b['open_until'] ?? 0) > $now || !empty($b['manual_trip'])),
            'breaker_half_open' => is_array($b) && !empty($b['half_open']),
            'breaker_manual_trip' => is_array($b) && !empty($b['manual_trip']),
            'breaker_failures' => is_array($b) ? (int)($b['failures'] ?? 0) : 0,
        ];
    }

    public function healthAll(): array
    {
        $metrics = $this->metricsState();
        $breakers = $this->breakerState();
        $now = time();
        $out = [];

        $allKeys = array_unique(array_merge(array_keys($metrics), array_keys($breakers)));
        foreach ($allKeys as $key) {
            if (!is_string($key) || !str_contains($key, '|')) {
                continue;
            }
            [$capId, $providerId] = explode('|', $key, 2);
            $m = $metrics[$key] ?? null;
            $b = $breakers[$key] ?? null;

            $out[] = [
                'capability_id' => $capId,
                'provider' => $providerId,
                'count' => is_array($m) ? (int)($m['count'] ?? 0) : 0,
                'errors' => is_array($m) ? (int)($m['errors'] ?? 0) : 0,
                'p95_ms' => is_array($m) ? (int)($m['p95_ms'] ?? 0) : 0,
                'last_ms' => is_array($m) ? (int)($m['last_ms'] ?? 0) : 0,
                'breaker_open' => is_array($b) && ((int)($b['open_until'] ?? 0) > $now || !empty($b['manual_trip'])),
                'breaker_half_open' => is_array($b) && !empty($b['half_open']),
                'breaker_manual_trip' => is_array($b) && !empty($b['manual_trip']),
                'breaker_failures' => is_array($b) ? (int)($b['failures'] ?? 0) : 0,
            ];
        }

        return $out;
    }

    private function supportsMode(array $provider, string $mode): bool
    {
        $modes = $provider['modes'] ?? [];
        $modes = is_array($modes) ? array_map('strtolower', $modes) : [];
        return in_array(strtolower($mode), $modes, true);
    }
}
