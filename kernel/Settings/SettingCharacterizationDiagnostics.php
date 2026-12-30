<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Settings;

/** Read-only characterization of the value a real settings consumer observed. */
final class SettingCharacterizationDiagnostics
{
    /** @var callable(string):?array */
    private $manifestLookup;

    public function __construct(callable $manifestLookup, private readonly ?string $resolverLabel = null)
    {
        $this->manifestLookup = $manifestLookup;
    }

    /** @return array<string,mixed> */
    public function diagnose(
        string $moduleId,
        string $key,
        array $storedSettings,
        int $tenantId,
        ?array $effectiveSettings,
        ?string $consumerHelper,
        string $consumerPath
    ): array {
        $inspector = new SettingContractInspector(
            $this->manifestLookup,
            static fn(string $_moduleId, int $_tenantId): array => $storedSettings,
            $effectiveSettings === null ? null : static fn(string $_moduleId, int $_tenantId, array $_manifest): array => $effectiveSettings,
            $this->resolverLabel ?? $consumerHelper
        );
        $base = $inspector->explain($tenantId, $moduleId, $key);
        $manifest = ($this->manifestLookup)($moduleId);
        $field = $this->findField(is_array($manifest) ? $manifest : [], $key);
        $defaultPresent = $field !== null && array_key_exists('default', $field);
        $default = $defaultPresent ? $field['default'] : null;
        $secret = $this->isSecret($key, (string)($field['type'] ?? ''));
        $storedPresent = array_key_exists($key, $storedSettings);
        $stored = $storedPresent ? $storedSettings[$key] : null;

        $declaration = $base['declaration'];
        if (($declaration['type'] ?? null) === 'select') {
            [$shape, $count] = $this->optionsShape($field ?? []);
            $declaration['options_shape'] = $shape;
            if (is_array($field['options'] ?? null)) {
                $declaration['options_count'] = $count;
            }
        }

        $effectivePresent = $effectiveSettings !== null && array_key_exists($key, $effectiveSettings);
        $effectiveValue = $effectivePresent ? $effectiveSettings[$key] : null;
        [$classification, $source, $reason] = $this->classify(
            $effectiveSettings,
            $storedPresent,
            $stored,
            $effectivePresent,
            $effectiveValue,
            $defaultPresent,
            $default
        );

        $effective = [
            'state' => $effectiveSettings === null ? 'unverified' : 'resolved',
            'value_present' => $effectivePresent,
            'value' => $effectivePresent ? $this->displayValue($effectiveValue, $secret) : null,
            'value_type' => $effectivePresent ? $this->valueType($effectiveValue) : null,
            'consumer_helper' => $consumerHelper,
            'consumer_path' => $consumerPath,
            'source' => $source,
            'reason_code' => $reason,
        ];
        if ($secret && $effectivePresent) {
            $effective['redacted'] = true;
            $effective['fingerprint'] = $this->fingerprint($effectiveValue);
        }

        return [
            'schema_version' => 1,
            'kind' => 'setting_characterization',
            'question' => ['module' => $moduleId, 'key' => $key, 'tenant_id' => $tenantId],
            'declaration' => $declaration,
            'raw' => $base['raw'],
            'effective' => $effective,
            'distinctness' => [
                'raw_state' => $storedPresent ? 'present' : 'absent',
                'raw_value_type' => $storedPresent ? $this->valueType($stored) : null,
                'effective_value_present' => $effectivePresent,
                'effective_value_type' => $effectivePresent ? $this->valueType($effectiveValue) : null,
                'classification' => $classification,
                'source' => $source,
                'reason_code' => $reason,
            ],
            'diagnostics' => $base['diagnostics'],
        ];
    }

    /** @return array{string,?string,string} */
    private function classify(?array $effective, bool $storedPresent, mixed $stored, bool $effectivePresent, mixed $value, bool $defaultPresent, mixed $default): array
    {
        if ($effective === null) return ['unverified', null, 'consumer_path_unavailable'];
        if (!$storedPresent) {
            if (!$effectivePresent) return ['absent_no_default', 'none', 'consumer_omits_key'];
            if ($defaultPresent && $value === $default) return ['manifest_default', 'manifest-default', 'consumer_effective_resolved'];
            return ['consumer_fallback', 'fallback', 'consumer_fallback_value'];
        }
        if (!$effectivePresent) return ['override_dropped', 'none', 'consumer_dropped_key'];
        if ($value === $stored) return ['exact_override', 'tenant-override', 'consumer_effective_resolved'];
        if (is_string($stored) && trim($stored) === '' && $defaultPresent && $value === $default) return ['blank_inherited', 'fallback', 'blank_override_inherited'];
        if ($defaultPresent && $value === $default) return ['normalized_to_default', 'fallback', 'consumer_normalized_to_default'];
        return ['normalized', 'tenant-override', 'consumer_normalized'];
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

    /** @return array{string,int} */
    private function optionsShape(array $field): array
    {
        if (!array_key_exists('options', $field)) return ['none', 0];
        if (!is_array($field['options'])) return ['invalid', 0];
        $options = $field['options'];
        if ($options === []) return ['empty', 0];
        if (!array_is_list($options)) return ['map', count($options)];
        $strings = count(array_filter($options, 'is_string'));
        $objects = count(array_filter($options, 'is_array'));
        if ($strings === count($options)) return ['list_of_strings', count($options)];
        if ($objects === count($options)) return ['list_of_objects', count($options)];
        return ['invalid', count($options)];
    }

    private function isSecret(string $key, string $type): bool
    {
        return strtolower($type) === 'password' || preg_match('/(?:password|secret|api_key|token|private_key)/i', $key) === 1;
    }
    private function displayValue(mixed $value, bool $secret): mixed { return $secret ? '[REDACTED]' : $value; }
    private function fingerprint(mixed $value): string { return 'sha256:' . hash('sha256', SettingContractInspector::stableJson($value)); }
    private function valueType(mixed $value): string
    {
        return match (true) {
            $value === null => 'null', is_bool($value) => 'boolean', is_int($value) => 'integer',
            is_float($value) => 'number', is_string($value) => 'string',
            is_array($value) => array_is_list($value) ? 'array' : 'object', default => gettype($value),
        };
    }
}
