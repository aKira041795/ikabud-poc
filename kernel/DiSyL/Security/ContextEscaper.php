<?php

declare(strict_types=1);

namespace Ikabud\Kernel\DiSyL\Security;

/** Canonical escaping for filters whose output crosses a host-language context. */
final class ContextEscaper
{
    public static function url(mixed $value): string
    {
        // Browser URL parsers ignore embedded ASCII whitespace/control bytes.
        // Remove those bytes before every structural check so validation sees
        // the same effective scheme/authority as the browser.
        $url = preg_replace('/[\x00-\x20\x7f]+/', '', trim((string) $value)) ?? '';
        if ($url === '' || preg_match('~^(?://|/\\\\|\\\\)~', $url) === 1) {
            return '#';
        }
        // Derive the scheme from the browser-normalised string. parse_url()
        // can reject malformed ports while PHP_URL_SCHEME still appears null;
        // either parser failure or a non-allowlisted explicit scheme is unsafe.
        if (parse_url($url) === false) {
            return '#';
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $url, $scheme) === 1
            && !in_array(strtolower($scheme[1]), ['http', 'https', 'mailto', 'tel', 'ftp'], true)) {
            return '#';
        }
        return htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function js(mixed $value): string
    {
        $value = (string) $value;
        $out = '';
        for ($i = 0, $len = strlen($value); $i < $len; $i++) {
            $byte = ord($value[$i]);
            $out .= match ($byte) {
                0x26 => '\\x26',
                0x3c => '\\x3C',
                0x3e => '\\x3E',
                // Hex escapes cannot terminate either kind of HTML attribute.
                0x27 => '\\x27',
                0x22 => '\\x22',
                0x60 => '\\x60',
                0x5c => '\\\\',
                0x0a => '\\n',
                0x0d => '\\r',
                default => $value[$i],
            };
        }
        return str_replace(["\xe2\x80\xa8", "\xe2\x80\xa9"], ['\\u2028', '\\u2029'], $out);
    }

    public static function cssValue(mixed $value): string
    {
        // Real CSS escapes (\HH followed by a space terminator). \uXXXX is
        // NOT a CSS escape — it renders as the literal text "u0027".
        // Escaped: the quote/apostrophe/angle/ampersand set, the structural
        // characters that close a declaration or rule (; { }), the comment
        // markers (* neutralises both /* and */), backslash and line breaks.
        $value = (string) $value;
        $out = '';
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            switch ($ch) {
                case '\\': $out .= '\\5C '; continue 2;
                case ';':  $out .= '\\3B '; continue 2;
                case '{':  $out .= '\\7B '; continue 2;
                case '}':  $out .= '\\7D '; continue 2;
                case '&':  $out .= '\\26 '; continue 2;
                case '<':  $out .= '\\3C '; continue 2;
                case '>':  $out .= '\\3E '; continue 2;
                case "'":  $out .= '\\27 '; continue 2;
                case '"':  $out .= '\\22 '; continue 2;
                case '*':  $out .= '\\2A '; continue 2;
                case "\r": $out .= '\\D ';  continue 2;
                case "\n": $out .= '\\A ';  continue 2;
            }
            if ($ch === "\xe2" && ($value[$i + 1] ?? '') === "\x80") {
                $third = $value[$i + 2] ?? '';
                if ($third === "\xa8") { $out .= '\\2028 '; $i += 2; continue; }
                if ($third === "\xa9") { $out .= '\\2029 '; $i += 2; continue; }
            }
            $out .= $ch;
        }
        return $out;
    }
}
