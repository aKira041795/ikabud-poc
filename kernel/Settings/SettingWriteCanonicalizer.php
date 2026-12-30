<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Settings;

final class SettingWriteCanonicalizer
{
    /** @return array{action:'store'|'skip',value:mixed,reason:string} */
    public static function canonicalize(array $field, mixed $raw): array
    {
        $type = strtolower(trim((string)($field['type'] ?? 'text')));

        if (in_array($type, ['checkbox', 'bool', 'boolean'], true)) {
            if (is_bool($raw)) {
                return self::store($raw, 'bool_passthrough');
            }
            if (is_int($raw) && ($raw === 0 || $raw === 1)) {
                return self::store($raw === 1, 'bool_int');
            }
            if (is_string($raw)) {
                $token = strtolower(trim($raw));
                if (in_array($token, ['1', 'true', 'yes', 'on'], true)) {
                    return self::store(true, 'bool_string_truthy');
                }
                if (in_array($token, ['0', 'false', 'no', 'off', ''], true)) {
                    return self::store(false, 'bool_string_falsy');
                }
                return self::skip('bool_invalid_string');
            }
            return self::skip('bool_invalid_type');
        }

        if (in_array($type, ['number', 'int', 'integer'], true)) {
            if (is_array($raw) || is_object($raw)) {
                return self::skip('number_invalid_type');
            }
            return self::store((string)(0 + (float)$raw), 'number_legacy_unchanged');
        }

        if ($type === 'select' && is_array($field['options'] ?? null)) {
            if (is_array($raw) || is_object($raw)) {
                return self::skip('select_invalid_type');
            }
            $value = (string)$raw;
            $allowed = SettingSelectOptions::allowedValues($field['options']);
            if ($allowed !== [] && !isset($allowed[$value])) {
                return self::skip('select_invalid_option');
            }
            $reason = !array_is_list($field['options'])
                ? 'select_map_key'
                : ($allowed !== [] ? 'select_list_valid' : 'select_unconstrained');
            return self::store($value, $reason);
        }

        if (is_array($raw) || is_object($raw)) {
            return self::skip('invalid_scalar');
        }
        return self::store(trim((string)$raw), 'text_trim');
    }

    /** @return array{action:'store',value:mixed,reason:string} */
    private static function store(mixed $value, string $reason): array
    {
        return ['action' => 'store', 'value' => $value, 'reason' => $reason];
    }

    /** @return array{action:'skip',value:null,reason:string} */
    private static function skip(string $reason): array
    {
        return ['action' => 'skip', 'value' => null, 'reason' => $reason];
    }
}
