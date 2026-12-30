<?php
/**
 * DiSyL v4 Function Registry
 *
 * Provides a safe, whitelisted set of built-in functions that can be called
 * from Disyl templates via the function-call syntax: funcname(arg1, arg2, ...).
 *
 * Only explicitly registered functions are callable. This is a security
 * boundary: arbitrary PHP functions must never become executable merely by
 * appearing in template source.
 *
 * @package Ikabud\Kernel\DiSyL\v4
 */

namespace Ikabud\Kernel\DiSyL\v4;

final class FunctionRegistry
{
    /** @var array<string, callable> */
    private static array $functions = [];

    private static bool $initialized = false;

    /**
     * Return true if $name is an explicitly registered template function.
     */
    public static function has(string $name): bool
    {
        self::init();
        return isset(self::$functions[$name]);
    }

    /**
     * Call the registered function $name with $args.
     * @param mixed[] $args
     */
    public static function call(string $name, array $args): mixed
    {
        self::init();
        if (isset(self::$functions[$name])) {
            return (self::$functions[$name])(...$args);
        }
        return null;
    }

    /**
     * Register an additional user-defined function.
     * Existing registrations are not overwritten; call unregister() first if needed.
     */
    public static function register(string $name, callable $fn): void
    {
        self::init();
        self::$functions[$name] = $fn;
    }

    /**
     * Remove a registered function.
     */
    public static function unregister(string $name): void
    {
        unset(self::$functions[$name]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        self::init();
        return array_keys(self::$functions);
    }

    /**
     * Machine-readable function signatures for disyl:describe.
     *
     * @return array<string, array{signature: string, description: string}>
     */
    public static function contracts(): array
    {
        self::init();
        $known = [
            'range' => ['signature' => 'range(start, end, step = 1)', 'description' => 'Bounded integer sequence (max 100000 items)'],
            'abs' => ['signature' => 'abs(value)', 'description' => 'Absolute number'],
            'round' => ['signature' => 'round(value, precision = 0)', 'description' => 'Round a number'],
            'floor' => ['signature' => 'floor(value)', 'description' => 'Round down'],
            'ceil' => ['signature' => 'ceil(value)', 'description' => 'Round up'],
            'min' => ['signature' => 'min(value, ...values)', 'description' => 'Minimum value'],
            'max' => ['signature' => 'max(value, ...values)', 'description' => 'Maximum value'],
            'count' => ['signature' => 'count(value)', 'description' => 'Count array/Countable elements'],
            'length' => ['signature' => 'length(value)', 'description' => 'String length or array count'],
            'str_pad' => ['signature' => 'str_pad(value, length, pad = " ", type = STR_PAD_RIGHT)', 'description' => 'Pad a string (bounded length)'],
            'str_repeat' => ['signature' => 'str_repeat(value, times)', 'description' => 'Repeat a string (max 10000 repeats)'],
            'str_replace' => ['signature' => 'str_replace(search, replace, subject)', 'description' => 'Replace all occurrences'],
            'strtolower' => ['signature' => 'strtolower(value)', 'description' => 'Lowercase string'],
            'strtoupper' => ['signature' => 'strtoupper(value)', 'description' => 'Uppercase string'],
            'trim' => ['signature' => 'trim(value)', 'description' => 'Trim whitespace'],
            'ltrim' => ['signature' => 'ltrim(value)', 'description' => 'Trim leading whitespace'],
            'rtrim' => ['signature' => 'rtrim(value)', 'description' => 'Trim trailing whitespace'],
            'substr' => ['signature' => 'substr(value, start, length = null)', 'description' => 'Substring'],
            'strlen' => ['signature' => 'strlen(value)', 'description' => 'Byte length'],
            'number_format' => ['signature' => 'number_format(value, decimals = 0, decimal_point = ".", thousands_sep = ",")', 'description' => 'Format a number'],
            'isset' => ['signature' => 'isset(value)', 'description' => 'True when value is not null'],
            'empty' => ['signature' => 'empty(value)', 'description' => 'True when value is empty'],
            'is_array' => ['signature' => 'is_array(value)', 'description' => 'True when value is an array'],
            'eq' => ['signature' => 'eq(a, b)', 'description' => 'Loose equality'],
            'in_array' => ['signature' => 'in_array(needle, haystack, strict = false)', 'description' => 'Membership test for role/enum checks'],
            'lookup' => ['signature' => 'lookup(map, key, default = null)', 'description' => 'Read a key from a map literal/array with fallback'],
            'json_encode' => ['signature' => 'json_encode(value)', 'description' => 'JSON-encode with HTML-safe HEX flags'],
            'json_decode' => ['signature' => 'json_decode(value)', 'description' => 'JSON-decode to an associative array'],
        ];
        $out = [];
        foreach (array_keys(self::$functions) as $name) {
            $out[$name] = $known[$name] ?? ['signature' => $name . '(...)', 'description' => 'Registered DiSyL function'];
        }
        return $out;
    }

    // ── Built-in functions ──────────────────────────────────────────────────

    private static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        self::$functions = [
            // Sequence
            'range' => static function (mixed $start, mixed $end, mixed $step = 1): array {
                $start = (int)$start;
                $end   = (int)$end;
                $step  = (int)($step ?: 1);
                if ($step === 0) {
                    $step = 1;
                }
                // Cap the element count to prevent memory exhaustion (DiSyL hardening):
                // a crafted template must not allocate a billion-element array.
                $span = (int)(abs($end - $start) / abs($step)) + 1;
                if ($span > 100000) {
                    $end = $start + (100000 - 1) * (int)(abs($step) === $step ? $step : -$step);
                }
                return range($start, $end, $step);
            },

            // Math
            'abs'   => static fn(mixed $v): float|int => abs((float)$v),
            'round' => static fn(mixed $v, mixed $p = 0): float => round((float)$v, (int)$p),
            'floor' => static fn(mixed $v): float => floor((float)$v),
            'ceil'  => static fn(mixed $v): float => ceil((float)$v),
            'min'   => static fn(mixed ...$args): mixed => min(...$args),
            'max'   => static fn(mixed ...$args): mixed => max(...$args),

            // Counting / size
            'count'  => static fn(mixed $v): int => is_countable($v) ? count($v) : 0,
            'length' => static fn(mixed $v): int => is_string($v) ? mb_strlen($v) : (is_countable($v) ? count($v) : 0),

            // String helpers
            'str_pad'    => static fn(mixed $v, mixed $len, mixed $pad = ' ', mixed $type = STR_PAD_RIGHT): string
                => str_pad((string)$v, min(max(0, (int)$len), 10000), (string)$pad, (int)$type),
            'str_repeat' => static fn(mixed $v, mixed $n): string
                => str_repeat((string)$v, min(max(0, (int)$n), 10000)),
            'str_replace' => static fn(mixed $search, mixed $replace, mixed $subject): string
                => str_replace((string)$search, (string)$replace, (string)$subject),
            'strtolower' => static fn(mixed $v): string => strtolower((string)$v),
            'strtoupper' => static fn(mixed $v): string => strtoupper((string)$v),
            'trim'       => static fn(mixed $v): string => trim((string)$v),
            'ltrim'      => static fn(mixed $v): string => ltrim((string)$v),
            'rtrim'      => static fn(mixed $v): string => rtrim((string)$v),
            'substr'     => static fn(mixed $v, mixed $start, mixed $len = null): string
                => $len !== null ? substr((string)$v, (int)$start, (int)$len) : substr((string)$v, (int)$start),
            'strlen'     => static fn(mixed $v): int => strlen((string)$v),

            // Number formatting
            'number_format' => static fn(mixed $v, mixed $dec = 0, mixed $dp = '.', mixed $ts = ','): string
                => number_format((float)$v, (int)$dec, (string)$dp, (string)$ts),

            // PHP utility functions — needed by templates that use isset/empty/is_array
            // in conditions (e.g. weather.disyl, entry-module-unavailable.disyl).
            // Note: DiSyL strips $ prefix from variable names before resolution, so
            // {if isset(source_label)} and {if isset($source_label)} both work.
            'isset'    => static fn(mixed $var): bool => $var !== null,
            'empty'    => static fn(mixed $var): bool => empty($var),
            'is_array' => static fn(mixed $var): bool => is_array($var),

            // String equality — used extensively in WMS templates for <option selected> logic:
            //   {eq($_GET['type'] ?? '', 'receipt') ? 'selected' : ''}
            'eq' => static fn(mixed $a, mixed $b): bool => $a == $b,

            // Membership / map lookup — reduces long equality-OR chains and
            // status/tone lookup tables without adding template map access.
            'in_array' => static function (mixed $needle, mixed $haystack, mixed $strict = false): bool {
                return is_array($haystack) && in_array($needle, $haystack, (bool)$strict);
            },
            'lookup' => static function (mixed $map, mixed $key, mixed $default = null): mixed {
                if (is_array($map)) {
                    $keyString = is_scalar($key) ? (string)$key : '';
                    return array_key_exists($keyString, $map) ? $map[$keyString] : $default;
                }
                if (is_object($map)) {
                    $keyString = is_scalar($key) ? (string)$key : '';
                    return property_exists($map, $keyString) ? $map->{$keyString} : $default;
                }
                return $default;
            },

            // JSON serialization / parsing — used by templates that embed data in
            // Alpine attributes or JS, e.g. {json_encode(data) | raw}. Mirrors the
            // existing |json filter flags so output is stable across both forms.
            'json_encode' => static fn(mixed $v): string => json_encode(
                $v,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ),
            'json_decode' => static fn(mixed $v): mixed => json_decode((string)$v, true),
        ];
    }
}
