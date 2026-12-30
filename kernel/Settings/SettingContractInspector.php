<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Settings;

/**
 * Read-only, four-layer settings contract diagnostic. It deliberately does not
 * resolve settings unless the consuming module's effective resolver is supplied.
 */
final class SettingContractInspector
{
    /** @var callable(string):?array */
    private $manifestLookup;
    /** @var callable(string,int):array */
    private $storedLookup;
    /** @var null|callable(string,int,array):?array */
    private $consumerResolver;

    public function __construct(
        callable $manifestLookup,
        callable $storedLookup,
        ?callable $consumerResolver = null,
        private readonly ?string $resolverLabel = null
    ) {
        $this->manifestLookup = $manifestLookup;
        $this->storedLookup = $storedLookup;
        $this->consumerResolver = $consumerResolver;
    }

    /** @return array<string,mixed> */
    public function explain(int $tenantId, string $moduleId, string $key): array
    {
        $manifest = ($this->manifestLookup)($moduleId);
        $manifest = is_array($manifest) ? $manifest : [];
        $stored = ($this->storedLookup)($moduleId, $tenantId);
        $stored = is_array($stored) ? $stored : [];
        $field = $this->findField($manifest, $key);
        $declared = $field !== null;
        $field ??= [];
        $secret = $this->isSecret($key, (string)($field['type'] ?? ''));
        $storedPresent = array_key_exists($key, $stored);
        $storedValue = $storedPresent ? $stored[$key] : null;
        $defaultPresent = $declared && array_key_exists('default', $field);
        $default = $defaultPresent ? $field['default'] : null;

        $declaration = [
            'declared' => $declared,
            'type' => $declared ? (string)($field['type'] ?? '') : null,
            'default_present' => $defaultPresent,
            'default' => $defaultPresent ? $this->displayValue($default, $secret) : null,
            'options_present' => $declared && array_key_exists('options', $field),
            'revision' => $declared ? 'sha256:' . hash('sha256', self::stableJson($field)) : null,
            'deprecated_since' => $field['deprecated_since'] ?? null,
            'superseded_by' => $field['superseded_by'] ?? null,
            'migration' => $field['migration'] ?? null,
        ];
        if ($secret && $defaultPresent) {
            $declaration['default_fingerprint'] = $this->fingerprint($default);
        }

        $raw = [
            'state' => $storedPresent ? 'present' : 'absent',
            'value' => $storedPresent ? $this->displayValue($storedValue, $secret) : null,
            'value_type' => $storedPresent ? $this->valueType($storedValue) : null,
            'redacted' => $secret && $storedPresent,
            'fingerprint' => $secret && $storedPresent ? $this->fingerprint($storedValue) : null,
        ];
        $kernel = [
            'stored_present' => $storedPresent,
            'stored_value' => $storedPresent ? $this->displayValue($storedValue, $secret) : null,
            'source' => $storedPresent ? 'tenant-override' : 'absent',
        ];
        if ($secret && $storedPresent) {
            $kernel['fingerprint'] = $this->fingerprint($storedValue);
        }

        $supersededBy = is_string($field['superseded_by'] ?? null) ? trim($field['superseded_by']) : '';
        $renameConflict = $declared && $supersededBy !== '' && $storedPresent && array_key_exists($supersededBy, $stored);
        $rename = null;
        if ($renameConflict) {
            $effective = ['state' => 'conflicted', 'value' => null, 'source' => 'ambiguous', 'reason_code' => 'rename_conflict', 'resolver' => $this->resolverLabel];
            $rename = ['old_key' => $key, 'new_key' => $supersededBy, 'old_present' => true, 'new_present' => true, 'resolution' => 'conflict_reported'];
        } elseif (!$declared || $this->consumerResolver === null) {
            $effective = ['state' => 'unverified', 'value' => null, 'source' => null, 'reason_code' => 'consumer_path_unavailable', 'resolver' => null];
        } else {
            $resolved = ($this->consumerResolver)($moduleId, $tenantId, $manifest);
            if (!is_array($resolved) || !array_key_exists($key, $resolved)) {
                $effective = ['state' => 'unverified', 'value' => null, 'source' => null, 'reason_code' => 'consumer_path_unavailable', 'resolver' => null];
            } else {
                $value = $resolved[$key];
                if ($storedPresent && $value === $storedValue) {
                    [$source, $reason] = ['tenant-override', 'consumer_effective_resolved'];
                } elseif (!$storedPresent && $defaultPresent && $value === $default) {
                    [$source, $reason] = ['manifest-default', 'consumer_effective_resolved'];
                } elseif ($storedPresent && $value !== $storedValue) {
                    [$source, $reason] = ['fallback', 'stored_value_not_effective'];
                } else {
                    [$source, $reason] = ['fallback', 'consumer_effective_resolved'];
                }
                $effective = ['state' => 'resolved', 'value' => $this->displayValue($value, $secret), 'source' => $source, 'reason_code' => $reason, 'resolver' => $this->resolverLabel ?? 'consumer-effective'];
                if ($secret) {
                    $effective['redacted'] = true;
                    $effective['fingerprint'] = $this->fingerprint($value);
                }
            }
        }

        [$valid, $diagnosticState, $diagnosticReason] = $this->diagnostics($declared, $field, $storedPresent, $storedValue, $renameConflict);
        if (!$declared) {
            [$state, $source, $reason] = ['undeclared', $storedPresent ? 'tenant-storage' : 'none', 'unknown_key'];
        } elseif ($renameConflict) {
            [$state, $source, $reason] = ['conflicted', 'ambiguous', 'rename_conflict'];
        } else {
            $state = $effective['state'];
            $source = $effective['source'] ?? ($storedPresent ? 'tenant-storage' : 'manifest-declaration');
            $reason = $effective['reason_code'];
        }

        $answer = [
            'schema_version' => 1,
            'kind' => 'setting',
            'question' => ['tenant_id' => $tenantId, 'module' => $moduleId, 'key' => $key],
            'state' => $state,
            'source' => $source,
            'reason_code' => $reason,
            'declaration' => $declaration,
            'raw' => $raw,
            'kernel' => $kernel,
            'effective' => $effective,
            'diagnostics' => ['valid' => $valid, 'state' => $diagnosticState, 'reason_code' => $diagnosticReason],
        ];
        if ($rename !== null) {
            $answer['rename'] = $rename;
        }
        return $answer;
    }

    /** @return null|array<string,mixed> */
    private function findField(array $manifest, string $key): ?array
    {
        foreach ((array)($manifest['settings_fields'] ?? []) as $candidateKey => $field) {
            if (!is_array($field)) continue;
            $fieldKey = is_string($candidateKey) && !ctype_digit($candidateKey) ? $candidateKey : (string)($field['key'] ?? '');
            if ($fieldKey === $key) return $field;
        }
        return null;
    }

    /** @return array{bool,string,string} */
    private function diagnostics(bool $declared, array $field, bool $present, mixed $value, bool $conflict): array
    {
        if ($conflict) return [false, 'conflicted', 'rename_conflict'];
        if (!$declared) return [false, 'undeclared', 'unknown_key'];
        if ($present && !$this->validType((string)($field['type'] ?? ''), $value)) return [false, 'invalid', 'type_mismatch'];
        if ($present && (string)($field['type'] ?? '') === 'select' && array_key_exists('options', $field) && !$this->inOptions($value, (array)$field['options'])) return [false, 'invalid', 'stale_option'];
        if (isset($field['deprecated_since']) || isset($field['superseded_by'])) return [true, 'deprecated', 'deprecated_key'];
        return [true, 'ok', 'ok'];
    }

    private function validType(string $type, mixed $value): bool
    {
        return match (strtolower($type)) {
            'checkbox', 'bool' => is_bool($value),
            'number', 'int', 'integer' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
            'select', 'text', 'textarea', 'email', 'time', 'password' => is_string($value),
            default => true,
        };
    }

    private function inOptions(mixed $value, array $options): bool
    {
        $list = array_is_list($options);
        foreach ($options as $optionKey => $option) {
            if (is_array($option) && array_key_exists('value', $option) && $value === $option['value']) return true;
            if ($list && !is_array($option) && $value === $option) return true;
            if (!$list && $value === (string)$optionKey) return true;
        }
        return false;
    }

    private function isSecret(string $key, string $type): bool
    {
        return strtolower($type) === 'password' || preg_match('/(?:password|secret|api_key|token|private_key)/i', $key) === 1;
    }

    private function displayValue(mixed $value, bool $secret): mixed { return $secret ? '[REDACTED]' : $value; }
    private function fingerprint(mixed $value): string { return 'sha256:' . hash('sha256', self::stableJson($value)); }
    private function valueType(mixed $value): string
    {
        return match (true) { $value === null => 'null', is_bool($value) => 'boolean', is_int($value) => 'integer', is_float($value) => 'number', is_string($value) => 'string', is_array($value) => array_is_list($value) ? 'array' : 'object', default => gettype($value) };
    }

    public static function stableJson(mixed $value): string
    {
        $canonicalize = static function (mixed $item) use (&$canonicalize): mixed {
            if (!is_array($item)) return $item;
            if (!array_is_list($item)) ksort($item, SORT_STRING);
            foreach ($item as $key => $child) $item[$key] = $canonicalize($child);
            return $item;
        };
        return (string)json_encode($canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
