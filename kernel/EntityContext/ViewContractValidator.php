<?php

declare(strict_types=1);

namespace Ikabud\Kernel\EntityContext;

use Ikabud\Kernel\EntityContext\Renderer\BadgeCellRenderer;

/**
 * Shared validation for PHP and declarative entity view contracts.
 */
final class ViewContractValidator
{
    private const BADGE_SYNTAX = 'expected badge, badge:{"key":"Label|color", ...}, or badge:{key|color|key|color|...}';

    /**
     * @param array<string, mixed> $contract
     * @return string[]
     */
    public static function validate(string $entityType, string $view, array $contract): array
    {
        $issues = [];
        $fields = $contract['fields'] ?? '*';

        if (is_array($fields)) {
            $seen = [];
            foreach ($fields as $field) {
                if (!is_string($field) || trim($field) === '') {
                    $issues[] = self::context($entityType, $view) . ' has an empty or non-string field declaration';
                    continue;
                }
                if (isset($seen[$field])) {
                    $issues[] = self::context($entityType, $view) . ": duplicate field '{$field}' declared multiple times";
                }
                $seen[$field] = true;
            }
        } elseif ($fields !== '*') {
            $issues[] = self::context($entityType, $view) . ": fields must be '*' or an array of field names";
        }

        $renderers = $contract['renderers'] ?? [];
        if (!is_array($renderers)) {
            $issues[] = self::context($entityType, $view) . ': renderers must be a field-to-renderer map';
        } else {
            foreach ($renderers as $field => $renderer) {
                if (!is_string($field) || $field === '' || !is_string($renderer)) {
                    $issues[] = self::context($entityType, $view) . ': renderer declarations require non-empty string fields and renderer specs';
                    continue;
                }
                array_push($issues, ...self::validateRenderer($entityType, $view, $field, $renderer));
            }
        }

        // Declarative parsing retains assignments here so duplicate roles are not
        // hidden by the final role => field map's last-writer-wins semantics.
        $roleAssignments = $contract['_role_assignments'] ?? [];
        if (is_array($roleAssignments)) {
            $seenRoles = [];
            foreach ($roleAssignments as $assignment) {
                if (!is_array($assignment)) {
                    continue;
                }
                $role = (string)($assignment['role'] ?? '');
                $field = (string)($assignment['field'] ?? '');
                if ($role !== '' && isset($seenRoles[$role])) {
                    $issues[] = self::context($entityType, $view) . ": role '{$role}' assigned to both '{$seenRoles[$role]}' and '{$field}' — last definition wins";
                }
                if ($role !== '') {
                    $seenRoles[$role] = $field;
                }
            }
        }

        $actionUrlFields = $contract['action_url_fields'] ?? [];
        if ($actionUrlFields !== [] && !is_array($actionUrlFields)) {
            $issues[] = self::context($entityType, $view) . ': action_url_fields must be an array of field names';
        } elseif (is_array($actionUrlFields)) {
            foreach ($actionUrlFields as $urlField) {
                if (!is_string($urlField) || trim($urlField) === '') {
                    $issues[] = self::context($entityType, $view) . ' has an empty or non-string action_url_fields declaration';
                }
            }
        }

        $actionUrls = $contract['action_urls'] ?? [];
        if (is_array($actionUrls) && is_array($fields)) {
            $fieldSet = array_fill_keys(array_filter($fields, 'is_string'), true);
            // EntityViewResolver always queries the contract's key_field for URL interpolation
            // even when it is not a display column (e.g. {id} in action_urls / row-click), so the
            // key field is a declared row identity and a valid placeholder.
            $keyField = isset($contract['key_field']) && is_string($contract['key_field']) ? trim($contract['key_field']) : 'id';
            if ($keyField !== '') {
                $fieldSet[$keyField] = true;
            }
            // action_url_fields are row fields declared for URL interpolation only; they are
            // added to the capability query and never rendered as columns.
            if (is_array($actionUrlFields)) {
                foreach ($actionUrlFields as $urlField) {
                    if (is_string($urlField) && trim($urlField) !== '') {
                        $fieldSet[trim($urlField)] = true;
                    }
                }
            }
            foreach ($actionUrls as $action => $url) {
                if (!is_string($url) || !preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $url, $matches)) {
                    continue;
                }
                foreach ($matches[1] as $placeholder) {
                    if (!in_array($placeholder, ['base_url', 'current_url', 'request_id'], true) && !isset($fieldSet[$placeholder])) {
                        $issues[] = self::context($entityType, $view) . " action '{$action}': URL placeholder '{{$placeholder}}' not in declared fields — will render as literal";
                    }
                }
            }
        }

        return $issues;
    }

    /** @return string[] */
    public static function validateRenderer(string $entityType, string $view, string $field, string $renderer): array
    {
        if ($renderer === 'badge') {
            return [];
        }
        if (!str_starts_with($renderer, 'badge:')) {
            // Custom renderer names may be registered at runtime. Other built-ins
            // retain their existing arguments, so only badge has strict map grammar.
            return [];
        }

        $arg = html_entity_decode(substr($renderer, 6), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $error = static fn (string $reason): array => [
            self::context($entityType, $view, $field) . " has invalid renderer '{$renderer}': {$reason}; " . self::BADGE_SYNTAX,
        ];

        if (trim($arg) === '') {
            return $error('badge map argument is empty');
        }
        if (str_contains($arg, ';')) {
            return $error('semicolon triple badge syntax is not supported');
        }
        if (!str_starts_with(trim($arg), '{') || !str_ends_with(trim($arg), '}')) {
            return $error('badge map must be enclosed in braces');
        }

        $trimmed = trim($arg);
        if (str_contains($trimmed, ':') || str_contains($trimmed, '"')) {
            try {
                $decoded = json_decode($trimmed, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return $error('invalid JSON map (' . $e->getMessage() . ')');
            }
            if (!is_object($decoded) || get_object_vars($decoded) === []) {
                return $error('JSON map must be a non-empty object');
            }
            foreach (get_object_vars($decoded) as $key => $value) {
                if ($key === '' || !is_string($value) || trim($value) === '') {
                    return $error('JSON keys and values must be non-empty strings');
                }
                $parts = explode('|', $value);
                if (count($parts) > 2 || trim($parts[0]) === '') {
                    return $error("JSON value for key '{$key}' must be Label or Label|color");
                }
                if (isset($parts[1]) && !in_array(trim($parts[1]), BadgeCellRenderer::COLORS, true)) {
                    return $error("unknown badge color '" . trim($parts[1]) . "'");
                }
            }
            return [];
        }

        $inner = trim(substr($trimmed, 1, -1));
        if ($inner === '') {
            return $error('pipe-pair map is empty');
        }
        $parts = array_map('trim', explode('|', $inner));
        if (count($parts) < 2 || count($parts) % 2 !== 0 || in_array('', $parts, true)) {
            return $error('pipe-pair map must contain non-empty alternating key and color pairs');
        }
        for ($i = 1; $i < count($parts); $i += 2) {
            if (!in_array($parts[$i], BadgeCellRenderer::COLORS, true)) {
                return $error("unknown badge color '{$parts[$i]}'");
            }
        }
        return [];
    }

    private static function context(string $entityType, string $view, ?string $field = null): string
    {
        $context = "entity view '{$entityType}/{$view}'";
        return $field === null ? $context : $context . " field '{$field}'";
    }
}
