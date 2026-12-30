<?php

declare(strict_types=1);

namespace Ikabud\Kernel\DiSyL\v4;

/**
 * Machine-discoverable component contracts for DiSyL templates.
 *
 * Two existing sources are unified:
 *  - Comment directives in a .disyl template:
 *      {# @component workbench:detail_header #}
 *      {# @prop title: string #}
 *      {# @prop subtitle: string? = '' #}
 *      {# @slot header required #}
 *  - ARK application-profile JSON contracts under
 *      storage/application-profiles/<profile>/contracts/*.contract.json
 *
 * The registry is used by `ikabud disyl:lint` and `disyl:describe`. It never
 * executes a template.
 */
final class ComponentContractRegistry
{
    /** @var array<string, array<string, mixed>> realpath => contract */
    private array $byPath = [];

    /** @var array<string, array<string, mixed>> component name => contract */
    private array $byName = [];

    /** @var list<array<string, mixed>> */
    private array $all = [];

    private string $basePath;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/\\');
    }

    public static function discover(string $basePath): self
    {
        $registry = new self($basePath);
        $registry->scanTemplateDirectives();
        $registry->scanProfileJsonContracts();
        return $registry;
    }

    /** @return array<string, mixed> */
    public function findForInclude(string $reference, string $fromFile): ?array
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }
        if (isset($this->byName[$reference])) {
            return $this->byName[$reference];
        }

        $path = $this->resolveReferencePath($reference, $fromFile);
        if ($path !== null) {
            $real = realpath($path) ?: $path;
            if (isset($this->byPath[$real])) {
                return $this->byPath[$real];
            }
            if (isset($this->byPath[$path])) {
                return $this->byPath[$path];
            }
            $normalized = str_replace('\\', '/', $path);
            if (isset($this->byPath[$normalized])) {
                return $this->byPath[$normalized];
            }
        }

        return null;
    }

    public function getByPath(string $path): ?array
    {
        $real = realpath($path) ?: $path;
        return $this->byPath[$real] ?? $this->byPath[$path] ?? null;
    }

    public function getByName(string $name): ?array
    {
        return $this->byName[$name] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        usort($this->all, static fn(array $a, array $b): int => strcmp((string)$a['component'], (string)$b['component']));
        return $this->all;
    }

    public function resolveReferencePath(string $reference, string $fromFile): ?string
    {
        $reference = trim($reference);
        if ($reference === '' || str_contains($reference, '://') || str_starts_with($reference, '/')) {
            return null;
        }
        if (in_array('..', preg_split('~[\\\\/]~', $reference) ?: [], true)) {
            return null;
        }
        if (pathinfo($reference, PATHINFO_EXTENSION) !== 'disyl') {
            $reference .= '.disyl';
        }

        $candidates = [];
        if ($fromFile !== '') {
            $candidates[] = dirname($fromFile) . '/' . $reference;
        }
        $candidates[] = $this->basePath . '/templates/' . $reference;
        $candidates[] = $this->basePath . '/' . ltrim($reference, '/');

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return realpath($candidate) ?: $candidate;
            }
        }
        return null;
    }

    /**
     * Load governed ikb_* component contracts from config JSON.
     *
     * @return array{global_attributes: list<string>, components: array<string, array<string, mixed>>}
     */
    public static function governedContracts(string $basePath): array
    {
        $path = rtrim($basePath, '/\\') . '/config/disyl-governed-components.json';
        $decoded = [];
        if (is_file($path)) {
            $raw = json_decode((string)file_get_contents($path), true);
            if (is_array($raw)) {
                $decoded = $raw;
            }
        }
        $global = array_values(array_map('strval', (array)($decoded['global_attributes'] ?? [])));
        $components = is_array($decoded['components'] ?? null) ? $decoded['components'] : [];

        // Merge the canonical ComponentRegistry attribute schemas so legitimate
        // attributes declared there (e.g. auth-role, action-roles) never fail
        // the lint contract, while config JSON remains authoritative for required
        // attributes and the allowlist stays bounded.
        if (class_exists(\Ikabud\Kernel\DiSyL\ComponentRegistry::class)) {
            foreach (\Ikabud\Kernel\DiSyL\ComponentRegistry::all() as $componentName => $definition) {
                if (!is_string($componentName) || !str_starts_with($componentName, 'ikb_')) {
                    continue;
                }
                $schemaAttrs = array_keys((array)($definition['attributes'] ?? []));
                if (!isset($components[$componentName]) || !is_array($components[$componentName])) {
                    $components[$componentName] = ['attributes' => $schemaAttrs, 'required' => []];
                    continue;
                }
                $merged = array_values(array_unique(array_merge(
                    (array)($components[$componentName]['attributes'] ?? []),
                    $schemaAttrs
                )));
                $components[$componentName]['attributes'] = $merged;
            }
        }

        return ['global_attributes' => $global, 'components' => $components];
    }

    private function scanTemplateDirectives(): void
    {
        foreach ($this->templateRoots() as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || !str_ends_with($fileInfo->getFilename(), '.disyl')) {
                    continue;
                }
                $path = $fileInfo->getPathname();
                $content = @file_get_contents($path);
                if (!is_string($content) || !str_contains($content, '{#')) {
                    continue;
                }
                $contract = $this->parseDirectiveContract($content, $path);
                if ($contract !== null) {
                    $this->addContract($contract, $path);
                }
            }
        }
    }

    /** @return list<string> */
    private function templateRoots(): array
    {
        $roots = [$this->basePath . '/templates'];
        foreach (glob($this->basePath . '/modules/*', GLOB_ONLYDIR) ?: [] as $moduleDir) {
            foreach (['templates', 'public', 'views', 'pages'] as $sub) {
                $candidate = $moduleDir . '/' . $sub;
                if (is_dir($candidate)) {
                    $roots[] = $candidate;
                }
            }
        }
        foreach (glob($this->basePath . '/storage/application-profiles/*/components', GLOB_ONLYDIR) ?: [] as $dir) {
            $roots[] = $dir;
        }
        $seen = [];
        $unique = [];
        foreach ($roots as $root) {
            $real = realpath($root) ?: $root;
            if (!isset($seen[$real])) {
                $seen[$real] = true;
                $unique[] = $root;
            }
        }
        return $unique;
    }

    private function scanProfileJsonContracts(): void
    {
        foreach (glob($this->basePath . '/storage/application-profiles/*/contracts/*.contract.json') ?: [] as $file) {
            $decoded = json_decode((string)@file_get_contents($file), true);
            if (!is_array($decoded) || !isset($decoded['component']) || !is_string($decoded['component'])) {
                continue;
            }
            $props = [];
            foreach ((array)($decoded['inputs'] ?? []) as $name => $spec) {
                if (!is_string($name) || !is_array($spec)) {
                    continue;
                }
                $type = strtolower((string)($spec['type'] ?? 'any'));
                $values = null;
                if ($type === 'enum') {
                    $values = array_values(array_map('strval', (array)($spec['values'] ?? [])));
                    $type = 'string';
                }
                // Existing profile contracts mark only required inputs with
                // "required": true; absent means optional (defaults are optional).
                $required = (bool)($spec['required'] ?? false);
                $props[$name] = [
                    'type' => $type,
                    'required' => $required,
                    'default' => $spec['default'] ?? null,
                    'values' => $values,
                ];
            }
            $slots = [];
            foreach ((array)($decoded['slots'] ?? []) as $slotName => $slotSpec) {
                if (is_string($slotName)) {
                    $slots[$slotName] = ['required' => is_array($slotSpec) ? (bool)($slotSpec['required'] ?? false) : false];
                }
            }
            $contract = [
                'component' => $decoded['component'],
                'source' => realpath($file) ?: $file,
                'origin' => 'json',
                'description' => (string)($decoded['description'] ?? ''),
                'props' => $props,
                'slots' => $slots,
            ];
            $this->addContract($contract, $file);
        }
    }

    private function parseDirectiveContract(string $content, string $path): ?array
    {
        if (preg_match_all('/\{#\s*(@(?:component|prop|slot)\b[^#]*?)#\}/s', $content, $matches, PREG_SET_ORDER) < 1) {
            return null;
        }

        $name = '';
        $description = '';
        $props = [];
        $slots = [];
        $found = false;
        foreach ($matches as $match) {
            $directive = trim($match[1]);
            $found = true;
            if (preg_match('/^@component\s+["\']?([A-Za-z0-9_.:\/-]+)["\']?(?:\s+(.*))?$/s', $directive, $m) === 1) {
                $name = $m[1];
                $description = trim((string)($m[2] ?? ''));
                continue;
            }
            if (preg_match('/^@slot\s+([A-Za-z_][A-Za-z0-9_.-]*)(?:\s+(required|optional))?$/i', $directive, $m) === 1) {
                $slots[$m[1]] = ['required' => strtolower((string)($m[2] ?? '')) === 'required'];
                continue;
            }
            if (preg_match('/^@prop\s+([A-Za-z_][A-Za-z0-9_]*)\s*:\s*([?A-Za-z_][A-Za-z0-9_<>|?]*)(?:\s*=\s*(.+?))?(?:\s+(required|optional))?\s*$/s', $directive, $m) === 1) {
                $type = trim($m[2]);
                $nullable = str_starts_with($type, '?') || str_ends_with($type, '?');
                $type = trim($type, '?');
                $rawDefault = isset($m[3]) ? trim($m[3]) : null;
                $explicit = strtolower((string)($m[4] ?? ''));
                if ($rawDefault === '' ) {
                    $rawDefault = null;
                }
                $required = $explicit === 'required'
                    ? true
                    : ($explicit === 'optional' || $nullable || $rawDefault !== null ? false : true);
                $props[$m[1]] = [
                    'type' => $type === '' ? 'any' : $type,
                    'required' => $required,
                    'default' => $rawDefault === null ? null : self::parseDefaultLiteral($rawDefault),
                    'values' => null,
                ];
            }
        }
        if (!$found) {
            return null;
        }
        if ($name === '') {
            $relative = $path;
            if (str_starts_with($relative, $this->basePath . '/')) {
                $relative = substr($relative, strlen($this->basePath) + 1);
            }
            $name = preg_replace('/\.disyl$/', '', str_replace('\\', '/', $relative)) ?? $relative;
        }

        return [
            'component' => $name,
            'source' => realpath($path) ?: $path,
            'origin' => 'directive',
            'description' => $description,
            'props' => $props,
            'slots' => $slots,
        ];
    }

    private static function parseDefaultLiteral(string $raw): mixed
    {
        $raw = trim($raw);
        if (preg_match('/^["\'](.*)["\']$/s', $raw, $m) === 1) {
            return $m[1];
        }
        if (strcasecmp($raw, 'true') === 0) {
            return true;
        }
        if (strcasecmp($raw, 'false') === 0) {
            return false;
        }
        if (strcasecmp($raw, 'null') === 0) {
            return null;
        }
        if (is_numeric($raw)) {
            return str_contains($raw, '.') ? (float)$raw : (int)$raw;
        }
        if (str_starts_with($raw, '[') && str_ends_with($raw, ']')) {
            return [];
        }
        return $raw;
    }

    /** @param array<string, mixed> $contract */
    private function addContract(array $contract, string $path): void
    {
        $name = (string)($contract['component'] ?? '');
        $source = (string)($contract['source'] ?? $path);
        $realPath = realpath($path) ?: $source;

        if ($name !== '') {
            $existing = $this->byName[$name] ?? null;
            // A profile JSON contract is authoritative for a workbench component
            // that already carries one; a template directive must not shadow it.
            if ($existing === null || ($existing['origin'] ?? '') !== 'json') {
                $this->byName[$name] = $contract;
            }
        }
        if (is_file($realPath)) {
            $this->byPath[$realPath] = $contract;
        }
        foreach ($this->all as $index => $existingContract) {
            if (($existingContract['component'] ?? '') === $name) {
                $this->all[$index] = $contract;
                return;
            }
        }
        $this->all[] = $contract;
    }
}
