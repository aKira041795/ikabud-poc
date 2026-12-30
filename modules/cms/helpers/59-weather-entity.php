<?php

declare(strict_types=1);

/**
 * CMS Weather Entity Handlers — forwards the entity-view capability calls onto the
 * polyglot weather service through the capability bus.
 *
 * View contracts are NOT declared here. `modules/weather-service/module.json`
 * (`entity_sources.weather`) is the single source of truth for the weather views
 * (fields, field_contracts labels, conditional_classes tones, style_model, limits,
 * empty_state / error_state) and the kernel registers those contracts on boot.
 *
 * What remains in this file is the capability-handler wiring that maps a generic
 * entity-view payload (`filters.city`, `id`, `limit`) onto the weather service's
 * typed capability payload (`city`, `days`) and exposes it under
 * `entity.list.weather@1` / `entity.get.weather@1` (plus the legacy
 * `weather_current` / `weather_forecast` aliases).
 *
 * Registered capabilities:
 *   entity.list.weather_current@1   → current weather for a city (list)
 *   entity.list.weather_forecast@1  → forecast for a city (list)
 *   entity.list.weather@1           → routes to current or forecast by qualifier
 *   entity.get.weather@1            → single weather entity detail
 *   entity.get.weather_current@1    → single current-weather detail
 *
 * Parity note: retiring these explicit handlers in favour of the kernel's
 * auto-generated entity_sources handler needs payload mapping (filters.city / id
 * → city, limit → days) and schema alignment — see
 * docs/engineering/entity-source-parity-weather.md.
 */

// ── Capability Handlers ──

/**
 * Handle entity.list.weather_current@1 — delegates to the Python weather service.
 */
function cms_cap_entity_list_weather_current(mixed $payload, string $capabilityId = '', string $providerId = ''): mixed
{
    $city = cmsWeatherResolveCity($payload);

    try {
        $result = \app()->cap()->call('weather.current@1', ['city' => $city], [
            'caller' => ['module' => 'cms'],
            'mode' => 'first',
            'timeout_ms' => 10000,
        ]);

        if (is_array($result)) {
            return ['rows' => [$result], 'total' => 1];
        }
    } catch (\Throwable $e) {
        return null;
    }

    return null;
}

/**
 * Handle entity.list.weather_forecast@1 — delegates to the Python weather service.
 */
function cms_cap_entity_list_weather_forecast(mixed $payload, string $capabilityId = '', string $providerId = ''): mixed
{
    $city = cmsWeatherResolveCity($payload);
    $days = cmsWeatherResolveDays($payload);

    try {
        $result = \app()->cap()->call('weather.forecast@1', ['city' => $city, 'days' => $days], [
            'caller' => ['module' => 'cms'],
            'mode' => 'first',
            'timeout_ms' => 10000,
        ]);

        if (is_array($result) && isset($result['forecast'])) {
            return ['rows' => $result['forecast'], 'total' => count($result['forecast'])];
        }
    } catch (\Throwable $e) {
        return null;
    }

    return null;
}

/**
 * Handle entity.list.weather@1 — routes to current or forecast based on qualifier.
 *
 * Called when EntityViewResolver resolves source="weather", "weather.current" or
 * "weather.forecast": parseSource() splits at the last dot, so the qualifier is
 * "current" or "forecast" and the entity type is always "weather".
 */
function cms_cap_entity_list_weather(mixed $payload, string $capabilityId = '', string $providerId = ''): mixed
{
    $qualifier = (string)($payload['qualifier'] ?? '');
    if (str_contains($qualifier, 'forecast')) {
        return cms_cap_entity_list_weather_forecast($payload, $capabilityId, $providerId);
    }
    return cms_cap_entity_list_weather_current($payload, $capabilityId, $providerId);
}

/**
 * Handle entity.get.weather@1 — resolves a single weather entity for ikb_entity_detail.
 *
 * The entity_id is interpreted as the city name (or "London" as default).
 */
function cms_cap_entity_get_weather(mixed $payload, string $capabilityId = '', string $providerId = ''): mixed
{
    $city = cmsWeatherResolveCity($payload);

    try {
        $result = \app()->cap()->call('weather.current@1', ['city' => $city], [
            'caller' => ['module' => 'cms'],
            'mode' => 'first',
            'timeout_ms' => 10000,
        ]);

        if (is_array($result)) {
            return $result;
        }
    } catch (\Throwable $e) {
        return null;
    }

    return null;
}

// ── Helpers ──

/**
 * Resolve city from payload filters, entity_id, or direct city key.
 */
function cmsWeatherResolveCity(mixed $payload): string
{
    $city = '';
    if (is_array($payload)) {
        if (!empty($payload['filters']['city']) && is_string($payload['filters']['city'])) {
            $city = $payload['filters']['city'];
        } elseif (!empty($payload['city']) && is_string($payload['city'])) {
            $city = $payload['city'];
        } elseif (!empty($payload['entity_id']) && is_string($payload['entity_id'])) {
            $city = $payload['entity_id'];
        } elseif (!empty($payload['id']) && is_string($payload['id'])) {
            $city = $payload['id'];
        }
    }
    if (trim($city) === '' && isset($_GET['city']) && is_string($_GET['city'])) {
        $city = $_GET['city'];
    }
    $city = trim($city);
    return $city !== '' ? $city : 'London';
}

/**
 * Resolve forecast days from payload, clamped 1-7.
 */
function cmsWeatherResolveDays(mixed $payload): int
{
    $days = 3;
    if (is_array($payload)) {
        if (isset($payload['filters']['days'])) {
            $days = (int)$payload['filters']['days'];
        } elseif (isset($payload['days'])) {
            $days = (int)$payload['days'];
        } elseif (isset($payload['limit'])) {
            $days = (int)$payload['limit'];
        }
    }
    return max(1, min(7, $days));
}

// ── Register capability handlers ──
// Also merged into the global handlers map as a compatibility alias; the
// canonical registration is cms_capability_handlers() in 55-capabilities.php.
// EntityViewResolver parseSource() splits "weather.current"/"weather.forecast"
// into entity type "weather" + qualifier, so entity.list.weather@1 is the
// capability actually called; the *_current/*_forecast ids remain for callers
// that address them directly.

$GLOBALS['capability_handlers'] = array_merge(
    $GLOBALS['capability_handlers'] ?? [],
    [
        'entity.list.weather_current@1'  => 'cms_cap_entity_list_weather_current',
        'entity.list.weather_forecast@1' => 'cms_cap_entity_list_weather_forecast',
        'entity.list.weather@1'          => 'cms_cap_entity_list_weather',
        'entity.get.weather@1'           => 'cms_cap_entity_get_weather',
        'entity.get.weather_current@1'   => 'cms_cap_entity_get_weather',
    ]
);
