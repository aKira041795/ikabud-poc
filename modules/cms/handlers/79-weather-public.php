<?php

declare(strict_types=1);

/**
 * CMS Weather — Public Polyglot Entity-View Page
 *
 * Proves the full Kernel OS polyglot pipeline:
 *   DiSyL {ikb_entity_detail} → EntityViewResolver → CapabilityBus → ServiceProxy → HTTP → Python → wttr.in
 */

function cmsPublicWeather(array $params = []): void
{
    $city = trim((string)($_GET['city'] ?? 'London'));
    if ($city === '') {
        $city = 'London';
    }

    $pageTitle = 'Weather for ' . $city . ' — Polyglot Demo';
    $publicContext = [];
    if (function_exists('cmsPublicContext')) {
        try {
            $publicContext = cmsPublicContext([
                'page_title' => $pageTitle,
                'page_description' => 'Live weather from the Python weather-service rendered through the kernel entity-view pipeline.',
                'city' => $city,
                'public_render_origin' => 'cms',
                'public_route_kind' => 'weather',
                'public_presentation_mode' => 'traditional',
            ]);
        } catch (\Throwable $e) {
            $publicContext = [];
        }
    }

    echo app()->render('modules/cms/public/weather-public.disyl', array_merge($publicContext, [
        'page_title' => $pageTitle,
        'city' => $city,
    ]));
}
