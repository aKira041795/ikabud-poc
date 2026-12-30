<?php

namespace Ikabud\Kernel\DiSyL\v4;

use Ikabud\Kernel\DiSyL\Security\ContextEscaper;

if (!class_exists(ContextEscaper::class, false)) {
    require_once __DIR__ . '/../Security/ContextEscaper.php';
}

final class FilterRegistry
{
    /** @var array<string, callable> */
    private array $filters = [];

    public function __construct()
    {
        $this->registerDefaults();
    }

    public function register(string $name, callable $filter): void
    {
        $this->filters[$name] = $filter;
    }

    public function get(string $name): callable
    {
        if (!isset($this->filters[$name])) {
            throw new \RuntimeException("Unknown filter: {$name}");
        }
        return $this->filters[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->filters[$name]);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->filters);
    }

    /**
     * Machine-readable filter signatures for disyl:describe.
     *
     * @return array<string, array{signature: string, description: string}>
     */
    public function contracts(): array
    {
        $known = [
            'escape' => ['signature' => 'value|escape[:mode=\'html\']', 'description' => 'Context-aware escape'],
            'esc_html' => ['signature' => 'value|esc_html', 'description' => 'HTML-escape output'],
            'esc_attr' => ['signature' => 'value|esc_attr', 'description' => 'Escape an HTML attribute value'],
            'esc_url' => ['signature' => 'value|esc_url', 'description' => 'Escape a URL'],
            'esc_js' => ['signature' => 'value|esc_js', 'description' => 'Escape JavaScript output'],
            'escape_js' => ['signature' => 'value|escape_js', 'description' => 'Alias of esc_js'],
            'raw' => ['signature' => 'value|raw', 'description' => 'Opt out of output escaping'],
            'upper' => ['signature' => 'value|upper', 'description' => 'Uppercase'],
            'lower' => ['signature' => 'value|lower', 'description' => 'Lowercase'],
            'capitalize' => ['signature' => 'value|capitalize', 'description' => 'Capitalize words'],
            'ucfirst' => ['signature' => 'value|ucfirst', 'description' => 'Capitalize first character'],
            'title' => ['signature' => 'value|title', 'description' => 'Title-case text'],
            'trim' => ['signature' => 'value|trim', 'description' => 'Trim whitespace'],
            'truncate' => ['signature' => 'value|truncate:length[:suffix]', 'description' => 'Truncate text'],
            'nl2br' => ['signature' => 'value|nl2br', 'description' => 'Convert newlines to <br>'],
            'json' => ['signature' => 'value|json', 'description' => 'JSON-encode value'],
            'json_attr' => ['signature' => 'value|json_attr', 'description' => 'JSON-encode for an HTML attribute'],
            'date' => ['signature' => 'value|date[:format]', 'description' => 'Format a date'],
            'date_format' => ['signature' => 'value|date_format:format', 'description' => 'Format a date'],
            'time_format' => ['signature' => 'value|time_format:format', 'description' => 'Format a time'],
            'default' => ['signature' => 'value|default:fallback', 'description' => 'Use fallback when value is empty/null'],
            'count' => ['signature' => 'value|count', 'description' => 'Count array elements'],
            'join' => ['signature' => 'value|join:separator', 'description' => 'Join array values'],
            'first' => ['signature' => 'value|first', 'description' => 'First element/character'],
            'last' => ['signature' => 'value|last', 'description' => 'Last element/character'],
            'keys' => ['signature' => 'value|keys', 'description' => 'Array keys'],
            'values' => ['signature' => 'value|values', 'description' => 'Array values'],
            'number_format' => ['signature' => 'value|number_format:decimals', 'description' => 'Format a number'],
            'abs' => ['signature' => 'value|abs', 'description' => 'Absolute value'],
            'round' => ['signature' => 'value|round[:precision]', 'description' => 'Round a number'],
            'floor' => ['signature' => 'value|floor', 'description' => 'Floor a number'],
            'ceil' => ['signature' => 'value|ceil', 'description' => 'Ceil a number'],
            'length' => ['signature' => 'value|length', 'description' => 'String length or array count'],
            'reverse' => ['signature' => 'value|reverse', 'description' => 'Reverse an array/string'],
            'sort' => ['signature' => 'value|sort', 'description' => 'Sort array values'],
            'unique' => ['signature' => 'value|unique', 'description' => 'Unique array values'],
            'filter' => ['signature' => 'value|filter:predicate', 'description' => 'Filter array with declarative predicate item=>item.field==literal (not a closure)'],
            'where' => ['signature' => 'value|where:predicate', 'description' => 'Alias of filter with the same declarative predicate mini-syntax'],
            'sum' => ['signature' => 'value|sum[:field.path]', 'description' => 'Sum numeric values, optionally reading a field path per item'],
            'slice' => ['signature' => 'value|slice:start[:length]', 'description' => 'Slice an array/string'],
            'split' => ['signature' => 'value|split:separator', 'description' => 'Split a string into an array'],
            'substr' => ['signature' => 'value|substr:start[:length]', 'description' => 'Substring'],
            'strpos' => ['signature' => 'value|strpos:needle', 'description' => 'Find substring position'],
            'replace' => ['signature' => 'value|replace:search:replacement', 'description' => 'Replace text'],
            "replace('_', ' ')" => ['signature' => "value|replace('_', ' ')", 'description' => 'Legacy underscore-to-space replacement'],
            'strip_tags' => ['signature' => 'value|strip_tags', 'description' => 'Strip HTML tags'],
            'url_encode' => ['signature' => 'value|url_encode', 'description' => 'URL-encode'],
            'base64' => ['signature' => 'value|base64', 'description' => 'Base64-encode'],
            'md5' => ['signature' => 'value|md5', 'description' => 'MD5 hash'],
            'pluralize' => ['signature' => 'value|pluralize:singular:plural', 'description' => 'Choose singular/plural form'],
        ];
        $out = [];
        foreach ($this->names() as $name) {
            $out[$name] = $known[$name] ?? ['signature' => 'value|' . $name, 'description' => 'Registered DiSyL filter'];
        }
        return $out;
    }

    public function apply(string $name, mixed $value, array $args = []): mixed
    {
        if (!isset($this->filters[$name])) {
            // Log warning for unknown filters so template bugs don't hide silently
            if (function_exists('write_log')) {
                write_log("disyl.filter.unknown: filter '{$name}' not registered — value passed through unchanged", 'warning');
            }
            return $value;
        }
        // Some filters expect positional and named args separately.
        // Unpack the combined $args into the two arrays.
        $positional = [];
        $named = [];
        foreach ($args as $k => $v) {
            if (is_int($k)) {
                $positional[] = $v;
            } else {
                $named[$k] = $v;
            }
        }
        return ($this->filters[$name])($value, $positional, $named);
    }

    private function registerDefaults(): void
    {
        $predicateFilter = static function ($value, array $positional, array $named = []) {
            $predicate = $positional[0] ?? null;
            if ($predicate === null && count($named) === 1) {
                $variable = (string) array_key_first($named);
                $predicate = $variable . '=' . (string) reset($named);
            }

            $pattern = '/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=>\s*\\1((?:\.[A-Za-z_][A-Za-z0-9_]*)+)\s*(==|!=|<=|>=|<|>)\s*(?:\'([^\']*)\'|"([^"]*)"|(-?(?:\d+(?:\.\d+)?|\.\d+))|(true|false|null))\s*$/sD';
            if (!is_array($value) || !is_string($predicate)
                || preg_match($pattern, $predicate, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                if (function_exists('write_log')) {
                    write_log('disyl.filter.invalid: unsupported predicate passed through unchanged', 'warning');
                }
                return $value;
            }

            if ($match[4] !== null) {
                $literal = $match[4];
            } elseif ($match[5] !== null) {
                $literal = $match[5];
            } elseif ($match[6] !== null) {
                $literal = str_contains($match[6], '.') ? (float) $match[6] : (int) $match[6];
            } else {
                $literal = match ($match[7]) {
                    'true' => true,
                    'false' => false,
                    default => null,
                };
            }

            $path = explode('.', ltrim($match[2], '.'));
            $operator = $match[3];
            $filtered = array_filter($value, static function ($element) use ($path, $operator, $literal): bool {
                $actual = $element;
                foreach ($path as $segment) {
                    if (is_array($actual) && array_key_exists($segment, $actual)) {
                        $actual = $actual[$segment];
                    } elseif (is_object($actual) && property_exists($actual, $segment)) {
                        $actual = $actual->{$segment};
                    } else {
                        return false;
                    }
                }

                return match ($operator) {
                    '==' => $actual == $literal,
                    '!=' => $actual != $literal,
                    '<' => $actual < $literal,
                    '>' => $actual > $literal,
                    '<=' => $actual <= $literal,
                    '>=' => $actual >= $literal,
                };
            });

            return array_values($filtered);
        };

        $this->filters = [
            'escape' => function($v, $args) {
                $mode = $args[0] ?? 'html';
                $filters = [
                    'esc_html' => fn($x) => htmlspecialchars((string) $x, ENT_QUOTES, 'UTF-8'),
                    'esc_attr' => fn($x) => htmlspecialchars((string) $x, ENT_QUOTES, 'UTF-8'),
                    'esc_js' => [ContextEscaper::class, 'js'],
                    'esc_url' => [ContextEscaper::class, 'url'],
                ];
                $target = match($mode) { 'js'=>'esc_js', 'attr'=>'esc_attr', 'url'=>'esc_url', default=>'esc_html' };
                return ($filters[$target])($v);
            },
            'esc_html' => fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'),
            'esc_attr' => fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'),
            'esc_url' => [ContextEscaper::class, 'url'],
            'esc_js' => [ContextEscaper::class, 'js'],
            'escape_js' => [ContextEscaper::class, 'js'],
            'raw' => fn($v) => $v,
            'upper' => fn($v) => strtoupper((string) $v),
            'lower' => fn($v) => strtolower((string) $v),
            'capitalize' => fn($v) => ucfirst((string) $v),
            'ucfirst' => function($v) {
                $value = (string) $v;
                return $value === ''
                    ? ''
                    : mb_strtoupper(mb_substr($value, 0, 1, 'UTF-8'), 'UTF-8')
                        . mb_substr($value, 1, null, 'UTF-8');
            },
            'title' => fn($v) => ucwords(str_replace('_', ' ', (string) $v)),
            'trim' => fn($v) => trim((string) $v),
            'truncate' => fn($v, $a, $n = []) => mb_strlen((string)$v) > (int)($n['length'] ?? ($a[0] ?? 100))
                ? mb_substr((string)$v, 0, (int)($n['length'] ?? ($a[0] ?? 100))) . '...'
                : (string)$v,
            'nl2br' => fn($v) => nl2br((string) $v),
            'json' => fn($v) => json_encode(
                $v,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ),
            'json_attr' => fn($v) => htmlspecialchars(
                json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ENT_QUOTES,
                'UTF-8'
            ),
            'date' => fn($v, $a, $n) => $v ? date($n['format'] ?? ($a[0] ?? 'Y-m-d'), is_numeric($v) ? (int)$v : strtotime((string)$v)) : '',
            'date_format' => fn($v, $a, $n) => $v ? date($n['format'] ?? ($a[0] ?? 'Y-m-d'), is_numeric($v) ? (int)$v : strtotime((string)$v)) : '',
            'time_format' => fn($v, $a, $n) => $v ? date($n['format'] ?? ($a[0] ?? 'g:i A'), is_numeric($v) ? (int)$v : strtotime((string)$v)) : '',
            'default' => fn($v, $a) => ($v !== null && $v !== '') ? $v : ($a[0] ?? ''),
            'count' => fn($v) => is_countable($v) ? count($v) : 0,
            'join' => fn($v, $a) => is_array($v) ? implode($a[0] ?? ', ', $v) : $v,
            'first' => fn($v) => is_array($v) ? reset($v) : (is_string($v) ? mb_substr($v, 0, 1) : $v),
            'last' => fn($v) => is_array($v) ? end($v) : $v,
            'keys' => fn($v) => is_array($v) ? array_keys($v) : [],
            'values' => fn($v) => is_array($v) ? array_values($v) : [],
            'number_format' => fn($v, $a) => number_format((float)$v, (int)($a[0] ?? 0)),
            'abs' => fn($v) => abs((float)$v),
            'round' => fn($v, $a) => round((float)$v, (int)($a[0] ?? 0)),
            'floor' => fn($v) => floor((float)$v),
            'ceil' => fn($v) => ceil((float)$v),
            'length' => fn($v) => is_array($v) ? count($v) : mb_strlen((string)$v),
            'reverse' => fn($v) => is_array($v) ? array_reverse($v) : strrev((string)$v),
            'sort' => function ($v) { if (is_array($v)) { sort($v); return $v; } return $v; },
            'unique' => fn($v) => is_array($v) ? array_unique($v) : $v,
            'filter' => $predicateFilter,
            'where' => $predicateFilter,
            'sum' => function ($v, $a) {
                if (!is_array($v)) {
                    return is_numeric($v) ? $v + 0 : 0;
                }
                $path = isset($a[0]) ? trim((string)$a[0]) : '';
                $segments = $path === '' ? [] : explode('.', $path);
                $total = 0;
                foreach ($v as $item) {
                    $value = $item;
                    foreach ($segments as $segment) {
                        if (is_array($value) && array_key_exists($segment, $value)) {
                            $value = $value[$segment];
                        } elseif (is_object($value) && isset($value->{$segment})) {
                            $value = $value->{$segment};
                        } else {
                            $value = null;
                            break;
                        }
                    }
                    if (is_numeric($value)) {
                        $total += $value + 0;
                    }
                }
                return $total;
            },
            'slice' => fn($v, $a) => is_array($v)
                ? array_slice($v, (int)($a[0] ?? 0), isset($a[1]) ? (int)$a[1] : null)
                : mb_substr((string)$v, (int)($a[0] ?? 0), isset($a[1]) ? (int)$a[1] : null),
            'split' => fn($v, $a) => explode($a[0] ?? ',', (string)$v),
            'substr' => function($v, $a) {
                $args = $a;
                if (!isset($args[1]) && isset($args[0]) && preg_match('/^(-?\d+):(-?\d+)$/', (string) $args[0], $m)) {
                    $args = [$m[1], $m[2]];
                }
                return mb_substr(
                    (string) $v,
                    (int) ($args[0] ?? 0),
                    isset($args[1]) ? (int) $args[1] : null,
                    'UTF-8'
                );
            },
            'strpos' => fn($v, $a) => strpos((string) $v, (string) ($a[0] ?? '')),
            'replace' => function($v, $a) {
                $args = $a;
                if (!isset($args[1]) && isset($args[0])) {
                    $packed = preg_split('/[\'\"]\s*:\s*[\'\"]/', (string) $args[0], 2);
                    if (count($packed) === 2) {
                        $args = $packed;
                    }
                }
                return str_replace($args[0] ?? '', $args[1] ?? '', (string) $v);
            },
            // Compatibility for the legacy call-style spelling still present in the corpus.
            "replace('_', ' ')" => fn($v) => str_replace('_', ' ', (string) $v),
            'strip_tags' => fn($v) => strip_tags((string)$v),
            'url_encode' => fn($v) => urlencode((string)$v),
            'base64' => fn($v) => base64_encode((string)$v),
            'md5' => fn($v) => md5((string)$v),
            'pluralize' => fn($v, $a) => (int)$v === 1 ? ($a[0] ?? '') : ($a[1] ?? (($a[0] ?? '') . 's')),
        ];
    }
}
