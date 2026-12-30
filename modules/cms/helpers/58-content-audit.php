<?php

declare(strict_types=1);

/**
 * CMS Content Audit — bridges the Go content-audit-service into the CMS entity-view pipeline.
 *
 * The Go service is stateless: CMS reads the target page's metadata/rendered body, sends it
 * through the capability bus (`content.audit@1` / `content.metrics@1`), and the returned rows
 * render through the declared content_audit views. This bridge is the CMS-side data resolver:
 * it loads the CMS page (CMS owns cms_content) and enriches the governed entity-list payload.
 */

if (\function_exists('app') && ($app = \app()) !== null && method_exists($app, 'entityViews')) {
    $views = $app->entityViews();

    $statusBadge = 'badge:{"pass":"Pass|green","warn":"Warn|amber","fail":"Fail|red"}';

    $views->registerView('content_audit', 'table', [
        'fields' => ['check', 'status', 'value', 'target', 'recommendation'],
        'actions' => [],
        'limit' => 20,
        'sort' => ['field' => 'check', 'direction' => 'asc'],
        'empty_state' => 'No content audit checks returned.',
        'error_state' => 'Content audit service is temporarily unavailable.',
        'renderers' => ['status' => $statusBadge],
        'field_contracts' => [
            'check' => ['label' => 'Check'],
            'status' => ['label' => 'Status'],
            'value' => ['label' => 'Value'],
            'target' => ['label' => 'Target'],
            'recommendation' => ['label' => 'Recommendation'],
        ],
    ], 'cms');

    $views->registerView('content_audit', 'card_grid', [
        'fields' => ['metric', 'value', 'status', 'target'],
        'actions' => [],
        'limit' => 12,
        'sort' => ['field' => 'metric', 'direction' => 'asc'],
        'empty_state' => 'No content metrics returned.',
        'error_state' => 'Content audit service is temporarily unavailable.',
        'renderers' => ['status' => $statusBadge],
        'field_contracts' => [
            'metric' => ['label' => 'Metric'],
            'value' => ['label' => 'Value'],
            'status' => ['label' => 'Status'],
            'target' => ['label' => 'Target'],
        ],
    ], 'cms');
}

if (!function_exists('cmsContentAuditResolveSlug')) {
    /**
     * Resolve the target CMS page slug from the capability payload or ?slug=.
     */
    function cmsContentAuditResolveSlug(mixed $payload): string
    {
        $slug = '';
        if (is_array($payload)) {
            if (!empty($payload['filters']['slug']) && is_string($payload['filters']['slug'])) {
                $slug = $payload['filters']['slug'];
            } elseif (!empty($payload['slug']) && is_string($payload['slug'])) {
                $slug = $payload['slug'];
            } elseif (!empty($payload['entity_id']) && is_string($payload['entity_id'])) {
                $slug = $payload['entity_id'];
            } elseif (!empty($payload['id']) && is_string($payload['id'])) {
                $slug = $payload['id'];
            }
        }
        if (trim($slug) === '' && isset($_GET['slug']) && is_string($_GET['slug'])) {
            $slug = $_GET['slug'];
        }
        $slug = trim($slug);
        if (strlen($slug) > 200) {
            $slug = substr($slug, 0, 200);
        }
        return $slug !== '' ? $slug : 'polyglot-glossary';
    }
}

if (!function_exists('cmsContentAuditLoadPage')) {
    /**
     * Load a published CMS page row for auditing.
     *
     * @return array<string, mixed>|null
     */
    function cmsContentAuditLoadPage(string $slug): ?array
    {
        if ($slug === '' || !function_exists('cmsDb')) {
            return null;
        }
        try {
            $db = cmsDb();
            $stmt = $db->prepare(
                "SELECT id, title, slug, excerpt, body, blocks_json, updated_at
                 FROM cms_content
                 WHERE slug = :slug AND type = 'page' AND deleted_at IS NULL
                 LIMIT 1"
            );
            $stmt->execute([':slug' => $slug]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                \write_log('cms content audit page lookup failed: ' . $e->getMessage(), 'warning', [
                    'slug' => $slug,
                    'source' => 'cms_content_audit',
                ]);
            }
            return null;
        }
    }
}

if (!function_exists('cmsContentAuditBuildPayload')) {
    /**
     * Build the Go service payload from a CMS page row.
     *
     * @param array<string, mixed> $row
     * @return array{slug:string,title:string,meta_description:string,body:string}
     */
    function cmsContentAuditBuildPayload(array $row): array
    {
        static $payloadCache = [];
        $cacheKey = (string) ($row['slug'] ?? '') . '|' . (string) ($row['updated_at'] ?? '');
        if (isset($payloadCache[$cacheKey])) {
            return $payloadCache[$cacheKey];
        }

        $html = '';
        static $rendering = false;
        if (!$rendering && function_exists('cmsContentRenderedHtml')) {
            $rendering = true;
            try {
                $html = (string) cmsContentRenderedHtml($row);
            } catch (\Throwable $e) {
                $html = '';
            } finally {
                $rendering = false;
            }
        }
        if (trim($html) === '') {
            $html = (string) ($row['body'] ?? '');
        }
        // Keep the request well under the service's 1 MiB cap.
        if (strlen($html) > 500000) {
            $html = substr($html, 0, 500000);
        }
        return $payloadCache[$cacheKey] = [
            'slug' => (string) ($row['slug'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'meta_description' => (string) ($row['excerpt'] ?? ''),
            'body' => $html,
        ];
    }
}

if (!function_exists('cmsContentAuditMissingPageRows')) {
    /**
     * Informative deterministic rows when the requested slug does not exist.
     *
     * @return array{rows: list<array<string, string>>, total: int}
     */
    function cmsContentAuditMissingPageRows(string $slug): array
    {
        return [
            'rows' => [[
                'check' => 'Page lookup',
                'status' => 'fail',
                'value' => $slug,
                'target' => 'existing CMS page slug',
                'recommendation' => 'Enter a published CMS page slug (for example polyglot-glossary).',
            ]],
            'total' => 1,
        ];
    }
}

if (!function_exists('cms_cap_entity_list_content_audit')) {
    /**
     * Handle entity.list.content_audit@1 — enrich with the CMS page and call the Go service.
     */
    function cms_cap_entity_list_content_audit(mixed $payload, string $capabilityId = '', string $providerId = ''): mixed
    {
        $slug = cmsContentAuditResolveSlug($payload);
        $page = cmsContentAuditLoadPage($slug);
        if ($page === null) {
            return cmsContentAuditMissingPageRows($slug);
        }

        $qualifier = is_array($payload) ? (string) ($payload['qualifier'] ?? '') : '';
        $view = is_array($payload) ? (string) ($payload['view'] ?? '') : '';
        $goCapability = (stripos($qualifier, 'metrics') !== false || ($view === 'card_grid' && stripos($qualifier, 'checks') === false))
            ? 'content.metrics@1'
            : 'content.audit@1';

        try {
            $result = \app()->cap()->call($goCapability, cmsContentAuditBuildPayload($page), [
                'caller' => ['module' => 'cms'],
                'mode' => 'first',
                'timeout_ms' => 10000,
            ]);
            if (is_array($result)) {
                $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : [];
                $total = isset($result['total']) ? (int) $result['total'] : count($rows);
                return ['rows' => $rows, 'total' => $total];
            }
        } catch (\Throwable $e) {
            if (function_exists('write_log')) {
                \write_log('cms content audit capability failed', 'warning', [
                    'capability' => $goCapability,
                    'slug' => $slug,
                    'error' => $e->getMessage(),
                    'source' => 'cms_content_audit',
                ]);
            }
        }

        return null;
    }
}

$GLOBALS['capability_handlers'] = array_merge(
    $GLOBALS['capability_handlers'] ?? [],
    [
        'entity.list.content_audit@1' => 'cms_cap_entity_list_content_audit',
    ]
);
