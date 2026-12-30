<?php

declare(strict_types=1);

namespace Ikabud\Kernel\Contracts;

/** Deterministic, ANSI-free serialization shared by CLI and golden tests. */
final class ContractExplanationFormatter
{
    public function json(array $answer): string
    {
        return json_encode($answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    public function text(array $answer): string
    {
        $lines = [
            'Contract explanation',
            'kind: ' . (string)($answer['kind'] ?? ''),
            'state: ' . (string)($answer['state'] ?? ''),
            'source: ' . (($answer['source'] ?? null) === null ? 'null' : (string)$answer['source']),
            'reason_code: ' . (string)($answer['reason_code'] ?? ''),
        ];
        foreach ($answer as $key => $value) {
            if (in_array($key, ['kind', 'state', 'source', 'reason_code'], true)) continue;
            $lines[] = $key . ': ' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        return implode("\n", $lines) . "\n";
    }
}
