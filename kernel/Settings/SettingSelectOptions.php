<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Settings;

final class SettingSelectOptions
{
    /** @return array<string,true> */
    public static function allowedValues(array $options): array
    {
        $allowed = [];
        if (!array_is_list($options)) {
            foreach ($options as $value => $_label) {
                $allowed[(string)$value] = true;
            }
            return $allowed;
        }

        foreach ($options as $option) {
            if (is_string($option)) {
                $allowed[$option] = true;
            } elseif (is_array($option) && array_key_exists('value', $option)) {
                $allowed[(string)$option['value']] = true;
            }
        }
        return $allowed;
    }

    /** @return list<array{value:string,label:string,selected:bool}> */
    public static function choices(array $options, mixed $currentValue): array
    {
        $choices = [];
        if (!array_is_list($options)) {
            foreach ($options as $value => $label) {
                $stringValue = (string)$value;
                $choices[] = [
                    'value' => $stringValue,
                    'label' => is_scalar($label) ? (string)$label : $stringValue,
                    'selected' => (string)$currentValue === $stringValue,
                ];
            }
            return $choices;
        }

        foreach ($options as $option) {
            if (is_string($option)) {
                $choices[] = [
                    'value' => $option,
                    'label' => $option,
                    'selected' => (string)$currentValue === $option,
                ];
            } elseif (is_array($option)) {
                $value = (string)($option['value'] ?? '');
                $choices[] = [
                    'value' => $value,
                    'label' => (string)($option['label'] ?? $option['value'] ?? ''),
                    'selected' => (string)$currentValue === (string)($option['value'] ?? ''),
                ];
            }
        }
        return $choices;
    }
}
