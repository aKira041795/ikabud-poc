<?php

declare(strict_types=1);

/**
 * CMS Content Audit — Public Polyglot Entity-View Page
 *
 * Proves the Kernel OS polyglot pipeline with a Go runtime:
 *   DiSyL entity lists → CMS bridge → CapabilityBus → ServiceProxy → HTTP → Go → content.audit@1/content.metrics@1
 */

function cmsPublicContentAudit(array $params = []): void
{
    $slug = trim((string) ($_GET['slug'] ?? 'polyglot-glossary'));
    if ($slug === '') {
        $slug = 'polyglot-glossary';
    }

    $pageTitle = 'Content Audit for ' . $slug . ' — Polyglot Demo';
    $publicContext = [];
    if (function_exists('cmsPublicContext')) {
        try {
            $publicContext = cmsPublicContext([
                'page_title' => $pageTitle,
                'page_description' => 'Deterministic content health checks and metrics from the Go content-audit-service rendered through the kernel entity-view pipeline.',
                'slug' => $slug,
                'public_render_origin' => 'cms',
                'public_route_kind' => 'content_audit',
                'public_presentation_mode' => 'traditional',
            ]);
        } catch (\Throwable $e) {
            $publicContext = [];
        }
    }

    echo app()->render('modules/cms/public/content-audit-public.disyl', array_merge($publicContext, [
        'page_title' => $pageTitle,
        'slug' => $slug,
    ]));
}
