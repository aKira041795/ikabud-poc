<?php

declare(strict_types=1);

namespace Ikabud\Kernel\DiSyL\Lexer;

/** Shared first-increment host-language lexical state recognizer. */
final class LexicalContext
{
    public static function isInsideQuotedString(string $source, int $offset): bool
    {
        $limit = max(0, min($offset, strlen($source)));
        $quote = null;
        $lineComment = false;
        $blockComment = false;
        $regex = false;
        $regexClass = false;
        $previous = '';
        /** @var list<array{0:?string,1:bool,2:bool}> Saved [quote, regex, regexClass] per open control block */
        $blockStates = [];

        for ($i = 0; $i < $limit; $i++) {
            $ch = $source[$i];
            $next = $i + 1 < $limit ? $source[$i + 1] : '';

            if ($lineComment) {
                if ($ch === "\n" || $ch === "\r") {
                    $lineComment = false;
                }
                continue;
            }
            if ($blockComment) {
                if ($ch === '*' && $next === '/') {
                    $blockComment = false;
                    $i++;
                }
                continue;
            }
            // A control boundary can remove its body at render time. Do not let
            // quote bytes from a completed branch affect later expressions —
            // but the state is BLOCK-SCOPED, not cleared: a control block used
            // inside a host-language string literal (`var x = '{if f}{name}{/if}';`)
            // must restore the enclosing quote so the literal closes where it
            // opened, while a quote opened inside an untaken branch must not
            // leak past {/if}. Measured 2026-12-21: the unconditional reset made
            // the compiled parser lose the quote after a quoted {if} block, so
            // the next quoted interpolation compiled as a JSON literal inside
            // quotes ('"http://…"') — which broke the WMS login page.
            if ($ch === '{' && $next !== '/' && preg_match('/^\{(?:if|foreach|for|each|while|match|macro|block|slot|verbatim|literal|sandbox|cache|trans|parallel|await|suspense|trusted|untrusted)(?=[\s}])/', substr($source, $i), $m)) {
                $blockStates[] = [$quote, $regex, $regexClass];
            }
            if ($ch === '{' && $next === '/' && preg_match('/^\{\/[a-zA-Z_][^}]*\}/', substr($source, $i), $m)) {
                if ($blockStates !== []) {
                    [$quote, $regex, $regexClass] = array_pop($blockStates);
                } else {
                    $quote = null;
                    $regex = false;
                }
                $i += strlen($m[0]) - 1;
                $previous = '}';
                continue;
            }
            if ($regex) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === '[') {
                    $regexClass = true;
                } elseif ($ch === ']') {
                    $regexClass = false;
                } elseif ($ch === '/' && !$regexClass) {
                    $regex = false;
                    $previous = '/';
                }
                continue;
            }
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                    $previous = $ch;
                }
                continue;
            }

            if ($ch === '/' && $next === '/') {
                $lineComment = true;
                $i++;
            } elseif ($ch === '/' && $next === '*') {
                $blockComment = true;
                $i++;
            } elseif ($ch === '/' && self::canStartRegex($previous)) {
                $regex = true;
                $regexClass = false;
            } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif (!ctype_space($ch)) {
                $previous = $ch;
            }
        }

        return $quote !== null;
    }

    /** JavaScript tokens after which `/` starts a regular-expression literal. */
    private static function canStartRegex(string $previous): bool
    {
        return $previous === '' || str_contains('=([{,:;!?&|+-*%^~<>', $previous);
    }

    /**
     * Find the first occurrence of $char outside single/double quotes.
     * The question mark in nullsafe `?->` is never a ternary marker.
     */
    public static function findUnquotedChar(string $str, string $char, int $start = 0): int|false
    {
        $inSingle = false;
        $inDouble = false;

        for ($i = $start, $len = strlen($str); $i < $len; $i++) {
            $ch = $str[$i];
            if ($ch === '\\' && ($inSingle || $inDouble)) {
                $i++;
                continue;
            }
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
                continue;
            }
            if ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
                continue;
            }
            if (!$inSingle && !$inDouble && $ch === $char) {
                if ($char === '?' && substr($str, $i, 3) === '?->') {
                    $i += 2;
                    continue;
                }
                return $i;
            }
        }

        return false;
    }

    /**
     * A colon before any ternary question mark (and before a filter pipe) is an
     * object/CSS member boundary — e.g. Alpine `{url: '/x'}` — not a DiSyL
     * expression. Shared by TemplateEngine and the v4 Parser.
     */
    public static function hasObjectMemberColon(string $expr): bool
    {
        $colon = self::findUnquotedChar($expr, ':');
        if ($colon === false) {
            return false;
        }
        $question = self::findUnquotedChar($expr, '?');
        $pipe = self::findUnquotedChar($expr, '|');

        return ($pipe === false || $colon < $pipe)
            && ($question === false || $colon < $question);
    }

    /** Comparisons make a tag an output expression (false renders empty). */
    public static function hasComparisonOperator(string $expr): bool
    {
        return preg_match('/(?:===|!==|==|!=|<=|>=|<|>)/', $expr) === 1;
    }

    /**
     * Whether an expression is structurally malformed: unterminated string,
     * unbalanced parentheses, an unknown operator sequence (`<>`, `><`), an
     * incomplete ternary, or a dangling operator. Malformed expressions are
     * never evaluated — neither pipeline renders a partial result — and
     * disyl:lint reports DISYL_MALFORMED_EXPRESSION for them.
     */
    public static function isMalformedExpression(string $expr): bool
    {
        $expr = trim($expr);
        if ($expr === '') {
            return false;
        }

        // Mask quoted string literals; an unterminated literal is malformed.
        // Scanned by hand rather than with a PCRE pattern: a 2 MB literal
        // exhausted the JIT stack and preg_replace returned null, which used
        // to read as "well-formed" — a dangling `+` inside the same expression
        // went unreported (measured 2026-12-20). The scanner is linear and
        // cannot fail. The placeholder is a plain word so no quote character
        // survives from a valid literal.
        $masked = '';
        $exprLength = strlen($expr);
        for ($i = 0; $i < $exprLength; $i++) {
            $ch = $expr[$i];
            if ($ch === "'" || $ch === '"') {
                for ($i++; $i < $exprLength; $i++) {
                    if ($expr[$i] === '\\') {
                        $i++;
                        continue;
                    }
                    if ($expr[$i] === $ch) {
                        break;
                    }
                }
                if ($i >= $exprLength) {
                    return true;
                }
                $masked .= 'STR';
                continue;
            }
            $masked .= $ch;
        }

        $trimmed = trim($masked);
        if ($trimmed === '') {
            return false;
        }

        // Balanced parentheses.
        $depth = 0;
        for ($i = 0, $len = strlen($trimmed); $i < $len; $i++) {
            if ($trimmed[$i] === '(') {
                $depth++;
            } elseif ($trimmed[$i] === ')') {
                $depth--;
                if ($depth < 0) {
                    return true;
                }
            }
        }
        if ($depth !== 0) {
            return true;
        }

        // Unknown operator sequences that would otherwise be reinterpreted.
        if (str_contains($trimmed, '<>') || str_contains($trimmed, '><')) {
            return true;
        }

        // Incomplete ternary: a lone `?` with no `:` (ignoring `?->` and `??`).
        $noNullOperators = str_replace(['?->', '??'], '  ', $trimmed);
        if (str_contains($noNullOperators, '?') && !str_contains($noNullOperators, ':')) {
            return true;
        }

        // Dangling leading/trailing binary operator. Postfix `++`/`--` is a
        // valid shorthand statement and is not a dangling operator.
        if (in_array($trimmed[0], ['*', '/', '%', '=', '<', '>', '&', '|', '?', ':'], true)) {
            return true;
        }
        if (preg_match('/(?:\+\+|--)$/', $trimmed) !== 1
            && in_array($trimmed[strlen($trimmed) - 1], ['+', '-', '*', '/', '%', '~', '=', '<', '>', '|', '&', '?', ':', '!'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Match a `{# ... #}` hash comment opening at $offset.
     *
     * The body is scanned with brace-depth tracking so a comment may contain
     * `{...}` and span lines, while a bare `}` before the terminator proves
     * the opener was never a comment (e.g. `<p>{#top}</p>` or a CSS `{#id}`
     * selector). Returns the offset just past the closing `#}`, or null when
     * the opener is not a valid comment.
     *
     * No size cap: a 10,000-byte cap used to turn a long `{# … #}` comment
     * into rendered page text (measured 2026-12-20). The scan is linear and
     * stops at the source end, matching `<!--` and `{!--` handling.
     */
    public static function matchHashComment(string $source, int $offset): ?int
    {
        if (($source[$offset] ?? '') !== '{' || ($source[$offset + 1] ?? '') !== '#') {
            return null;
        }
        $limit = strlen($source);
        $depth = 0;
        for ($i = $offset + 2; $i < $limit; $i++) {
            $ch = $source[$i];
            if ($ch === '#' && ($source[$i + 1] ?? '') === '}' && $depth === 0) {
                return $i + 2;
            }
            if ($ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === '}') {
                if ($depth === 0) {
                    return null;
                }
                $depth--;
            }
        }

        return null;
    }
}
