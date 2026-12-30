<?php
/**
 * DiSyL v4 Parser
 *
 * Parses DiSyL template source into an AST that the TemplateCompiler
 * can compile to PHP.  Single-pass recursive-descent over the source string.
 *
 * @package Ikabud\Kernel\DiSyL\v4
 */

namespace Ikabud\Kernel\DiSyL\v4;

use Ikabud\Kernel\DiSyL\v4\AST\AbstractNode;
use Ikabud\Kernel\DiSyL\v4\AST\ArrayNode;
use Ikabud\Kernel\DiSyL\v4\AST\BinaryOpNode;
use Ikabud\Kernel\DiSyL\v4\AST\CommentNode;
use Ikabud\Kernel\DiSyL\v4\AST\ControlNode;
use Ikabud\Kernel\DiSyL\v4\AST\DocumentNode;
use Ikabud\Kernel\DiSyL\v4\AST\ExpressionNode;
use Ikabud\Kernel\DiSyL\v4\AST\FilterChain;
use Ikabud\Kernel\DiSyL\v4\AST\FilterNode;
use Ikabud\Kernel\DiSyL\v4\AST\FunctionCallNode;
use Ikabud\Kernel\DiSyL\v4\AST\IdentifierNode;
use Ikabud\Kernel\DiSyL\v4\AST\IncludeNode;
use Ikabud\Kernel\DiSyL\v4\AST\KeyofNode;
use Ikabud\Kernel\DiSyL\v4\AST\LiteralNode;
use Ikabud\Kernel\DiSyL\v4\AST\MapNode;
use Ikabud\Kernel\DiSyL\v4\AST\PropertyAccessNode;
use Ikabud\Kernel\DiSyL\v4\AST\SlotNode;
use Ikabud\Kernel\DiSyL\v4\AST\TernaryNode;
use Ikabud\Kernel\DiSyL\v4\AST\TextNode;
use Ikabud\Kernel\DiSyL\v4\AST\UnaryOpNode;
use Ikabud\Kernel\DiSyL\Lexer\LexicalContext;

// Self-load the sibling helper. DiSyL class files are also required by hand-written
// harnesses that list files explicitly instead of using the kernel autoloader, so a
// new class would be missing there.
if (!class_exists(\Ikabud\Kernel\DiSyL\ExpressionSource::class, false)) {
    require_once __DIR__ . '/../ExpressionSource.php';
}
if (!class_exists(LexicalContext::class, false)) {
    require_once __DIR__ . '/../Lexer/LexicalContext.php';
}

final class Parser
{
    private string $source;
    private string $name;
    private int $pos;
    private int $len;

    /** Start byte offset of the DiSyL tag currently being parsed. */
    private int $tagStart = 0;

    /** Byte offset of the last successfully read tag's content (after `{`). */
    private int $tagContentStart = 0;

    /**
     * Byte offset of this parser's source within the outer template. Non-zero
     * only for sub-documents (match arm bodies), keeping every span absolute.
     */
    private int $baseOffset = 0;

    /**
     * Span of the expression currently being built, in source byte offsets.
     * Set by buildExpressionNode()/parseTagExpr() and read by the expression
     * parser, which works on substrings and cannot locate source offsets alone.
     */
    private array $exprSpan = [];

    /**
     * Maximum control-structure/expression nesting depth. Guards against
     * stack overflow from malicious or accidental deeply-nested templates
     * (e.g. 1000+ nested {if} blocks or ((((...)))) expression chains).
     */
    private const MAX_PARSE_DEPTH = 256;

    /**
     * Maximum template source size in bytes. Templates larger than this are
     * rejected before parsing to prevent memory exhaustion from a crafted or
     * runaway template file.
     */
    private const MAX_SOURCE_BYTES = 10 * 1024 * 1024; // 10 MB

    /** Current recursion depth (block + expression nesting combined). */
    private int $depth = 0;

    /**
     * Byte ranges of `<script>`/`<style>` body text, computed once per parse.
     * Expressions whose `{` starts inside one of these ranges are marked for
     * script-literal escaping so the compiled pipeline matches the interpreted
     * engine's safe script/style output semantics.
     *
     * @var array<int, array{0:int, 1:int}>  [bodyStart, bodyEnd) offsets
     */
    private array $rawContextRanges = [];

    /**
     * Whether the DiSyL tag currently being parsed starts inside a
     * `<script>`/`<style>` body. Set by parseDisylTag(), consumed by
     * buildExpressionNode()/buildTernary().
     */
    private bool $inRawOutputContext = false;
    private bool $inScriptOutputContext = false;
    private bool $inStyleOutputContext = false;
    private bool $inQuotedRawString = false;

    /** Filters that suppress auto-escaping */
    private const ESCAPE_FILTERS = [
        'raw', 'esc_html', 'esc_attr', 'esc_url', 'esc_js',
        'json', 'url_encode', 'base64', 'nl2br',
    ];

    // ── Public API ──────────────────────────────────────────────

    public function parse(string $source, string $name = 'Anonymous'): DocumentNode
    {
        if (strlen($source) > self::MAX_SOURCE_BYTES) {
            throw new \RuntimeException(
                sprintf(
                    'DiSyL template source exceeds maximum size (%d bytes): %s (%d bytes)',
                    self::MAX_SOURCE_BYTES,
                    $name,
                    strlen($source)
                )
            );
        }

        $this->source = $source;
        $this->name = $name;
        $this->pos = 0;
        $this->len = strlen($source);
        $this->depth = 0;
        $this->rawContextRanges = $this->findRawContextRanges($source);
        $this->inRawOutputContext = false;
        $this->inScriptOutputContext = false;
        $this->inStyleOutputContext = false;
        $this->inQuotedRawString = false;

        $children = $this->parseChildren([]);
        return new DocumentNode(['start' => $this->baseOffset, 'end' => $this->baseOffset + $this->len], $children);
    }

    /**
     * Parse an embedded sub-document whose source starts at $baseOffset in the
     * outer template, so its node spans stay absolute source offsets.
     */
    private function parseSubDocument(string $source, string $name, int $baseOffset): DocumentNode
    {
        $sub = new self();
        $sub->baseOffset = $baseOffset;
        return $sub->parse($source, $name);
    }

    /**
     * Pre-compute the byte ranges of `<script>`/`<style>` body text so the
     * compiled pipeline can classify the same regions as raw output that the
     * interpreted engine's steps 4b/4c treat as script/style bodies.
     *
     * Tag and body boundaries mirror the interpreted extraction, except the
     * opening tag is scanned quote-aware: `>` inside a quoted attribute value
     * does not end the tag. The opening tag (including its attributes) is
     * outside every range, so attribute expressions keep normal escaping.
     *
     * @return array<int, array{0:int, 1:int}>  [bodyStart, bodyEnd) offsets
     */
    private function findRawContextRanges(string $source): array
    {
        // Comments and {verbatim} blocks are inert: the interpreted engine
        // removes/stubs them before extracting script/style bodies, so DiSyL
        // markup or fake <script>/<style> boundaries inside them must not
        // affect raw-context classification. Mask those regions byte-for-byte
        // (equal-length whitespace) so all source offsets stay valid.
        $scannable = $this->maskInertRegions($source);

        $ranges = [];
        $len = strlen($scannable);
        $offset = 0;

        while ($offset < $len) {
            $lt = strpos($scannable, '<', $offset);
            if ($lt === false) {
                break;
            }

            $tag = $this->matchRawTagOpen($scannable, $lt);
            if ($tag === null) {
                $offset = $lt + 1;
                continue;
            }

            // The body begins after the first `>` that is NOT inside a quoted
            // attribute value. Scanning quote-aware here (unlike the older
            // `[^>]*` regex) keeps expressions that live in opening-tag
            // attributes — including attributes whose value contains `>` — on
            // the escaped side of the boundary.
            $bodyStart = $this->findOpeningTagEnd($scannable, $lt + 1 + strlen($tag));
            if ($bodyStart === null) {
                // Unterminated opening tag: skip this `<` and keep scanning so a
                // later well-formed pair is still classified.
                $offset = $lt + 1;
                continue;
            }

            // The interpreted engine's extraction regexes are non-greedy, so
            // the first `</tag>` closes the body.
            $closeTag = '</' . $tag . '>';
            $close = stripos($scannable, $closeTag, $bodyStart);
            if ($close === false) {
                // Without a matching close tag this opening tag forms no body,
                // but a later valid pair still can.
                $offset = $bodyStart;
                continue;
            }

            if ($close > $bodyStart) {
                $ranges[] = [$bodyStart, $close, $tag];
            }
            $offset = $close + strlen($closeTag);
        }

        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return $ranges;
    }

    /**
     * If $lt points at a `<script`/`<style` opening tag, return the lowercase
     * tag name; otherwise null. The trailing check mirrors the `\b` in the
     * interpreted engine's extraction regexes (`/<script\b/`, `/<style\b/`).
     */
    private function matchRawTagOpen(string $source, int $lt): ?string
    {
        foreach (['script', 'style'] as $tag) {
            $nameLen = strlen($tag);
            if (strncasecmp(substr($source, $lt + 1, $nameLen), $tag, $nameLen) !== 0) {
                continue;
            }
            $after = $lt + 1 + $nameLen;
            $len = strlen($source);
            if ($after >= $len) {
                return $tag;
            }
            $boundary = $source[$after];
            if (!(ctype_alnum($boundary) || $boundary === '_')) {
                return $tag;
            }
        }
        return null;
    }

    /**
     * Return the offset just past the first `>` that is not inside a single- or
     * double-quoted attribute value, or null when the opening tag never closes.
     */
    private function findOpeningTagEnd(string $source, int $from): ?int
    {
        $len = strlen($source);
        $quote = null;
        for ($i = $from; $i < $len; $i++) {
            $c = $source[$i];
            if ($quote !== null) {
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
                continue;
            }
            if ($c === '>') {
                return $i + 1;
            }
        }
        return null;
    }

    /**
     * Replace inert regions (comments and {verbatim} bodies) with an
     * equal-length run of spaces so script/style boundaries inside them are
     * invisible to raw-context detection without shifting any byte offset.
     *
     * Verbatim is masked first to mirror TemplateEngine::compile() step 0,
     * which extracts {verbatim} before removing comments; a comment that
     * contains an unmatched {verbatim} therefore cannot hide the comment
     * terminator from the interpreted pipeline either.
     */
    private function maskInertRegions(string $source): string
    {
        $patterns = [
            '/\{verbatim\}.*?\{\/verbatim\}/s',
            '/\{!--.*?--\}/s',
            '/\{\*.*?\*\}/s',
            '/\{#.*?#\}/s',
        ];

        foreach ($patterns as $pattern) {
            $masked = preg_replace_callback(
                $pattern,
                static fn(array $m): string => str_repeat(' ', strlen($m[0])),
                $source
            );
            if ($masked !== null) {
                $source = $masked;
            }
        }

        return $source;
    }

    /**
     * Whether a byte offset falls inside a `<script>`/`<style>` body.
     * Ranges are sorted ascending and non-overlapping in start order, so the
     * scan can stop as soon as it passes the candidate offset.
     */
    private function rawContextAt(int $pos): ?array
    {
        foreach ($this->rawContextRanges as $range) {
            [$start, $end] = $range;
            if ($pos < $start) {
                return null;
            }
            if ($pos < $end) {
                return $range;
            }
        }
        return null;
    }

    private function isInRawOutputContext(int $pos): bool
    {
        return $this->rawContextAt($pos) !== null;
    }

    // ── Block-level parsing ─────────────────────────────────────

    /**
     * Parse child nodes until one of the $stopPatterns is found at position.
     * Each stop pattern is a literal string that must appear at the current
     * position (e.g. "{/if}", "{elseif ", "{else}", "{empty}").
     *
     * When this method returns, $this->pos is at the first character of the
     * matched stop pattern (or at end-of-source).
     *
     * @return AbstractNode[]
     */
    private function parseChildren(array $stopPatterns): array
    {
        if (++$this->depth > self::MAX_PARSE_DEPTH) {
            $this->depth--;
            throw new \RuntimeException(
                sprintf('DiSyL template nesting exceeds max parse depth (%d) in %s', self::MAX_PARSE_DEPTH, $this->name)
            );
        }

        try {
            return $this->parseChildrenInner($stopPatterns);
        } finally {
            $this->depth--;
        }
    }

    private function parseChildrenInner(array $stopPatterns): array
    {
        $children = [];

        while ($this->pos < $this->len) {
            // ── check stop patterns first ──
            if ($this->source[$this->pos] === '{' && $this->isAtStop($stopPatterns)) {
                return $children;
            }

            // ── try to parse a DiSyL construct ──
            if ($this->source[$this->pos] === '{' && $this->looksLikeDisyl()) {
                $node = $this->parseDisylTag();
                if ($node !== null) {
                    $children[] = $node;
                    continue;
                }
            }

            // ── consume plain text ──
            $textStart = $this->pos;
            $text = $this->readPlainText($stopPatterns);
            if ($text !== '') {
                $children[] = new TextNode($this->span($textStart, $this->pos), $text);
            }
        }

        return $children;
    }

    /**
     * Read plain text until the next DiSyL tag or stop pattern.
     */
    private function readPlainText(array $stopPatterns): string
    {
        $start = $this->pos;

        while ($this->pos < $this->len) {
            if ($this->source[$this->pos] === '{') {
                if ($this->isAtStop($stopPatterns)) {
                    break;
                }
                if ($this->looksLikeDisyl()) {
                    break;
                }
            }
            $this->pos++;
        }

        return substr($this->source, $start, $this->pos - $start);
    }

    // ── Tag dispatching ─────────────────────────────────────────

    /**
     * Check whether the current position sits on one of the stop patterns.
     */
    private function isAtStop(array $patterns): bool
    {
        foreach ($patterns as $p) {
            if ($this->lookingAt($p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Peek ahead and decide whether the `{` at $this->pos opens a DiSyL tag.
     */
    private function looksLikeDisyl(): bool
    {
        if ($this->pos + 1 >= $this->len) {
            return false;
        }
        // Skip JS template-literal ${...}
        if ($this->pos > 0 && $this->source[$this->pos - 1] === '$') {
            return false;
        }
        $next = $this->source[$this->pos + 1];
        // Comments  {!-- or {* or {#
        if ($next === '!' || $next === '*' || $next === '#') {
            return true;
        }
        // Closing tags {/...}
        if ($next === '/') {
            return true;
        }
        // Identifiers, keywords, and quoted literal expressions.
        if (ctype_alpha($next) || $next === '_' || $next === "'" || $next === '"') {
            return true;
        }
        // {@var type $name} declaration.
        if ($next === '@') {
            return true;
        }
        // Parenthesized expressions {(a + b) * c}, array literals {[1, 2]},
        // numeric literals {503}, and unary expressions {-5 + 10}.
        if ($next === '(' || $next === '[' || $next === '-' || $next === '!' || ctype_digit($next)) {
            return true;
        }
        return false;
    }

    /**
     * Dispatch the DiSyL tag at the current position.
     */
    private function parseDisylTag(): ?AbstractNode
    {
        $savedPos = $this->pos;
        $this->tagStart = $savedPos;
        $rawContext = $this->rawContextAt($savedPos);
        $this->inRawOutputContext = $rawContext !== null;
        $this->inScriptOutputContext = ($rawContext[2] ?? null) === 'script';
        $this->inStyleOutputContext = ($rawContext[2] ?? null) === 'style';
        $this->inQuotedRawString = $rawContext !== null && LexicalContext::isInsideQuotedString(
            substr($this->source, $rawContext[0], $savedPos - $rawContext[0]),
            $savedPos - $rawContext[0]
        );
        $peek = substr($this->source, $this->pos + 1, 20);

        // Comments
        if (str_starts_with($peek, '!--')) {
            return $this->parseDashComment();
        }
        if (isset($peek[0]) && $peek[0] === '*') {
            return $this->parseStarComment();
        }
        if (isset($peek[0]) && $peek[0] === '#'
            && $this->isHashCommentAt($savedPos)) {
            return $this->parseHashComment();
        }

        // {@var type $name} is a compile-time declaration: the interpreted
        // engine strips it (ExtendsProcessor) and emits nothing. Consume the
        // tag here so the compiled pipeline strips it too instead of echoing
        // the declaration as page text.
        if (preg_match('/^@var(?=[\s}])/', $peek) === 1) {
            $this->readTagContent();
            return new CommentNode($this->span($savedPos), '');
        }

        // Component close tags are consumed by the interpreted component pass.
        // The v4 compiler currently treats component opens as self-closing calls;
        // never leak their structural close marker as page text. Matched against
        // the source at the offset (not the 20-byte $peek) so a long component
        // name still matches in full.
        if (preg_match('/\/ikb_[a-zA-Z0-9_]+\}/A', $this->source, $cm, 0, $savedPos + 1)) {
            $this->pos += strlen($cm[0]) + 1;
            return new CommentNode($this->span($savedPos), '');
        }

        // Raw blocks
        if (str_starts_with($peek, 'verbatim}')) {
            return $this->parseVerbatimBlock();
        }
        if (str_starts_with($peek, 'literal}')) {
            return $this->parseLiteralBlock();
        }

        // Control structures (order matters: foreach before for)
        // Each control block is wrapped in try/catch for per-block error
        // recovery — a single malformed block won't kill the entire template.
        if (preg_match('/^foreach[\s}]/', $peek)) {
            return $this->recoverableParse($this->parseForeach(...), 'foreach', $savedPos);
        }
        if (preg_match('/^for[\s}]/', $peek)) {
            return $this->recoverableParse($this->parseFor(...), 'for', $savedPos);
        }
        if (preg_match('/^each[\s}]/', $peek)) {
            return $this->recoverableParse($this->parseEach(...), 'each', $savedPos);
        }
        if (preg_match('/^if[\s}]/', $peek)) {
            return $this->recoverableParse($this->parseIf(...), 'if', $savedPos);
        }
        if (preg_match('/^while[\s}]/', $peek)) {
            return $this->recoverableParse($this->parseWhile(...), 'while', $savedPos);
        }
        if (preg_match('/^break\s*}/', $peek)) {
            return $this->recoverableParse($this->parseBreak(...), 'break', $savedPos);
        }
        if (preg_match('/^continue\s*}/', $peek)) {
            return $this->recoverableParse($this->parseContinue(...), 'continue', $savedPos);
        }
        if (preg_match('/^match[\s}]/', $peek)) {
            return $this->recoverableParse($this->parseMatch(...), 'match', $savedPos);
        }
        if (preg_match('/^macro\s/', $peek)) {
            return $this->recoverableParse($this->parseMacro(...), 'macro', $savedPos);
        }
        if (preg_match('/^call\s/', $peek)) {
            return $this->recoverableParse($this->parseCall(...), 'call', $savedPos);
        }
        if (preg_match('/^set\s/', $peek)) {
            return $this->recoverableParse($this->parseSetTag(...), 'set', $savedPos);
        }
        if (preg_match('/^math\s/', $peek)) {
            return $this->recoverableParse($this->parseMathTag(...), 'math', $savedPos);
        }
        if (preg_match('/^include\s/', $peek)) {
            return $this->recoverableParse($this->parseIncludeTag(...), 'include', $savedPos);
        }
        if (preg_match('/^extends\s/', $peek)) {
            return $this->recoverableParse($this->parseExtendsTag(...), 'extends', $savedPos);
        }
        if (preg_match('/^block\s/', $peek)) {
            return $this->recoverableParse($this->parseBlockTag(...), 'block', $savedPos);
        }
        // A bare {slot} is a variable path (e.g. a loop variable named slot),
        // not a slot directive. Named slots require an explicit name argument:
        // {slot name="header"} or {slot header}.
        if (preg_match('/^slot\s+/', $peek)) {
            return $this->recoverableParse($this->parseSlotTag(...), 'slot', $savedPos);
        }

        // Expression / variable
        $content = $this->readTagContent();
        if ($content !== null && trim($content) !== '') {
            $trimmed = trim($content);
            if ($this->isProcessableTemplateExpression($trimmed)) {
                return $this->buildExpressionNode($trimmed);
            }

            // Unsupported brace blocks such as Alpine object literals should
            // fall back to raw text so nested inner DiSyL tags can still parse.
            $this->pos = $savedPos + 1;
            return new TextNode($this->span($savedPos, $savedPos + 1), '{');
        }

        // Can't parse — backtrack
        $this->pos = $savedPos;
        $this->pos++; // consume the `{` as text
        return new TextNode($this->span($savedPos, $savedPos + 1), '{');
    }

    private function isProcessableTemplateExpression(string $expr): bool
    {
        if ($expr === '') {
            return false;
        }

        // A structurally malformed expression is never evaluated: the tag stays
        // source text (no partial result), parity with TemplateEngine.
        if (LexicalContext::isMalformedExpression($expr)) {
            return false;
        }

        if (LexicalContext::hasObjectMemberColon($expr)) {
            return false;
        }

        // Null-coalescing is a documented script/style interpolation form as
        // well as an HTML expression (for example {sales_count ?? 0}). Keep it
        // ahead of raw host-language isolation so the compiled path retains
        // parity with processScriptVariables().
        if (str_contains($expr, '??')) {
            return preg_match('/^[a-zA-Z_]\w*(?:(?:\.|\?->)[a-zA-Z_]\w*)*\s*\?\?\s*[^}]+$/', $expr) === 1;
        }

        $parts = $this->splitByPipe($expr);
        $baseExpr = trim($parts[0] ?? '');
        if (preg_match('/^keyof\s+[a-zA-Z_][\w]*(?:\.[a-zA-Z_]\w*)?$/', $baseExpr) === 1) {
            return true;
        }

        // Script/style bodies are host-language text, not general DiSyL
        // expression contexts. Accept only expression-shaped interpolation
        // forms; object/statement brace blocks remain host-language text.
        if ($this->inRawOutputContext) {
            if (preg_match('/^[a-zA-Z_][\w.]*(?:\+\+|--)$/', $expr) === 1) {
                return false;
            }
            $question = LexicalContext::findUnquotedChar($expr, '?');
            $colon = LexicalContext::findUnquotedChar($expr, ':');
            if ($question !== false && $colon !== false && $question < $colon) {
                return preg_match('/^[a-zA-Z_][\w.]*\s*\?.+:.+$/s', $expr) === 1;
            }
            return preg_match('/^[a-zA-Z_][\w.]*(?:(?:\s*\|\s*[^}]+)|(?:\s*(?:[+*\/%~]|-(?!>))\s*[^}]+))?$/', $expr) === 1;
        }

        // JavaScript statement blocks inside quoted HTML attributes are also
        // host-language syntax. In particular, Alpine handlers commonly use
        // `{let ...}` blocks containing + or - operators; those operators must
        // not make the block a DiSyL expression. Keep dotted variables such as
        // {case.status} valid by requiring statement punctuation after the
        // JavaScript keyword.
        if (preg_match('/^(?:let|const|var|function|return|new|typeof|delete|void|yield|debugger|class|import|export|try|catch|finally|throw|switch|case|default|do|if|else|for|while|with|instanceof|in|of|async|await)(?=[\s=(])/', $expr)) {
            return false;
        }

        $qPos = $this->findUnquotedChar($expr, '?');
        if ($qPos !== false) {
            $colonPos = $this->findUnquotedChar($expr, ':', $qPos + 1);
            $pipePos = $this->findUnquotedChar($expr, '|');
            if ($colonPos !== false && ($pipePos === false || $qPos < $pipePos)) {
                return true;
            }
        }

        if ($this->containsArithmeticOperator($expr)) {
            return true;
        }

        if (LexicalContext::hasComparisonOperator($expr)) {
            return true;
        }

        // Array literal expression: {['a','b']} or {['a','b'] | filter}
        if ($baseExpr !== '' && $baseExpr[0] === '[') {
            return true;
        }

        // Bracket notation: {array[key]} or {array[key] | filter}, including a
        // continuation after the bracket ({rows[0].total}). The previous form
        // required the expression to end with `]`, so a continuation was rejected
        // as non-processable and rendered as literal text.
        if ($baseExpr !== '' && preg_match('/^[a-zA-Z_]\w*(?:(?:(?:\.|\?->)[a-zA-Z_]\w*)|(?:\[[^\]]+\]))+$/', $baseExpr)) {
            return true;
        }

        // Quoted literals are expressions in their own right and may be filtered.
        if (preg_match('/^(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')$/', $baseExpr)) {
            return true;
        }

        // Function call: {funcname(args)} or {funcname(args) | filter}
        if (preg_match('/^[a-zA-Z_]\w*\s*\(/', $baseExpr)) {
            return true;
        }

        return preg_match('/^[a-zA-Z_]\w*(?:(?:\.|\?->)[a-zA-Z_]\w*)*$/', $baseExpr) === 1;
    }

    private function containsArithmeticOperator(string $expr): bool
    {
        if (!strpbrk($expr, '+-*/%()') && !str_contains($expr, '~')) {
            return false;
        }

        // String concatenation ~ has same precedence as +/-
        $tildeCheck = $this->findLastBinaryOp($expr, ['~'], true) !== false;

        return $tildeCheck
            || $this->findLastBinaryOp($expr, ['+', '-'], true) !== false
            || $this->findLastBinaryOp($expr, ['*', '/', '%']) !== false
            || str_contains($expr, '**')
            || ($expr[0] ?? '') === '('
            || (($expr[0] ?? '') === '-' && strlen($expr) > 1);
    }

    // ── Specific tag parsers ────────────────────────────────────

    /** {!-- comment --} */
    private function parseDashComment(): CommentNode
    {
        $start = $this->pos;
        $end = strpos($this->source, '--}', $this->pos + 4);
        if ($end === false) {
            // Unterminated — consume to end
            $content = substr($this->source, $this->pos);
            $this->pos = $this->len;
            return new CommentNode($this->span($start), $content);
        }
        $content = substr($this->source, $this->pos + 4, $end - $this->pos - 4);
        $this->pos = $end + 3;
        return new CommentNode($this->span($start), trim($content));
    }

    /** {* comment *} */
    private function parseStarComment(): CommentNode
    {
        $start = $this->pos;
        $end = strpos($this->source, '*}', $this->pos + 2);
        if ($end === false) {
            $content = substr($this->source, $this->pos);
            $this->pos = $this->len;
            return new CommentNode($this->span($start), $content);
        }
        $content = substr($this->source, $this->pos + 2, $end - $this->pos - 2);
        $this->pos = $end + 2;
        return new CommentNode($this->span($start), trim($content));
    }

    /**
     * Whether a {# opener at $start is a real hash comment.
     *
     * Uses the shared LexicalContext brace-depth scanner (comments may contain
     * braces and span lines; a bare `}` before `#}` proves the opener was text,
     * e.g. `<p>{#top}</p>`). Inside a script/style body the terminator must also
     * fall inside that raw range so a CSS `{#id{...}}` selector is never eaten.
     */
    private function isHashCommentAt(int $start): bool
    {
        $end = LexicalContext::matchHashComment($this->source, $start);
        if ($end === null) {
            return false;
        }
        if (!$this->inRawOutputContext) {
            return true;
        }
        foreach ($this->rawContextRanges as [$bodyStart, $bodyEnd]) {
            if ($start < $bodyStart) {
                return false;
            }
            if ($start < $bodyEnd) {
                return $end <= $bodyEnd;
            }
        }

        return false;
    }

    /** {# comment #} (Twig/Jinja-style block comment) */
    private function parseHashComment(): CommentNode
    {
        $start = $this->pos;
        $end = LexicalContext::matchHashComment($this->source, $this->pos);
        if ($end === null) {
            // Defensive: the dispatch guard proved this is a comment.
            $this->pos++;
            return new CommentNode($this->span($start), '');
        }
        $content = substr($this->source, $this->pos + 2, $end - $this->pos - 4);
        $this->pos = $end;
        return new CommentNode($this->span($start), trim($content));
    }

    /** {verbatim}...{/verbatim} */
    private function parseVerbatimBlock(): TextNode
    {
        $start = $this->pos;
        $this->pos += strlen('{verbatim}');
        $end = strpos($this->source, '{/verbatim}', $this->pos);
        if ($end === false) {
            $raw = substr($this->source, $this->pos);
            $this->pos = $this->len;
            return new TextNode($this->span($start), $raw);
        }
        $raw = substr($this->source, $this->pos, $end - $this->pos);
        $this->pos = $end + strlen('{/verbatim}');
        return new TextNode($this->span($start), $raw);
    }

    /** {literal}...{/literal} */
    private function parseLiteralBlock(): TextNode
    {
        $start = $this->pos;
        $this->pos += strlen('{literal}');
        $end = strpos($this->source, '{/literal}', $this->pos);
        if ($end === false) {
            $raw = substr($this->source, $this->pos);
            $this->pos = $this->len;
            return new TextNode($this->span($start), $raw);
        }
        $raw = substr($this->source, $this->pos, $end - $this->pos);
        $this->pos = $end + strlen('{/literal}');
        return new TextNode($this->span($start), $raw);
    }

    /**
     * Per-block error recovery wrapper.
     *
     * Wraps a control-structure parse call so that a single malformed block
     * does not abort the entire template render. On failure the parser
     * advances past the offending block body and emits a comment node with
     * the error message.
     *
     * @param callable $parser      Bound parse* method (e.g. $this->parseIf(...))
     * @param string   $blockName   Human-readable block type for diagnostics
     * @param int      $savedPos    Position before the opening `{` was consumed
     */
    private function recoverableParse(callable $parser, string $blockName, int $savedPos): AbstractNode
    {
        try {
            return $parser();
        } catch (\Throwable $e) {
            // Log the parse error if write_log is available
            if (\function_exists('write_log')) {
                \write_log("DiSyL parse error in {$this->name}: {block}={$blockName} — {$e->getMessage()}", 'warning');
            }

            // Advance past the offending block: consume until a matching close
            // tag (e.g. {/if}, {/for}, {/foreach}, {/block}) or end-of-source.
            $closeTag = match ($blockName) {
                'if' => '{/if}',
                'while' => '{/while}',
                'match' => '{/match}',
                'macro' => '{/macro}',
                'for' => '{/for}',
                'cfor' => '{/for}',
                'foreach' => '{/foreach}',
                'each' => '{/each}',
                'block' => '{/block}',
                'slot' => '{/slot}',
                // {set ...} is inline; malformed input must recover at its
                // first closing brace rather than swallowing trailing source.
                default => null,
            };

            if ($closeTag !== null) {
                $end = strpos($this->source, $closeTag, $savedPos);
                if ($end !== false) {
                    $this->pos = $end + strlen($closeTag);
                } else {
                    $this->pos = $this->len;
                }
            } else {
                // For set/include/extends — consume to end of tag
                $end = strpos($this->source, '}', $savedPos);
                if ($end !== false) {
                    $this->pos = $end + 1;
                } else {
                    $this->pos = $this->len;
                }
            }

            // Emit an HTML comment so developers can spot the failure
            $safeMsg = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
            return new CommentNode($this->span($savedPos), " DiSyL parse error ({$blockName}): {$safeMsg} ");
        }
    }

    /** Parse an {if}/{elseif}/{while} condition; malformed conditions are false. */
    private function parseConditionExpression(string $condition, int $searchFrom): AbstractNode
    {
        if (LexicalContext::isMalformedExpression($condition)) {
            $previous = $this->exprSpan;
            $this->exprSpan = $this->spanOfExpression($condition, $searchFrom);
            try {
                return $this->parseExprValue('false');
            } finally {
                $this->exprSpan = $previous;
            }
        }
        return $this->parseTagExpr($condition, $searchFrom);
    }

    /** {while condition}...{/while} */
    private function parseWhile(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {while} tag');
        }
        $condition = trim(substr($tag, 5));          // strip "while"

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/while}']);
        $bodyEnd = $this->pos;
        $this->consumeExact('{/while}');

        return new ControlNode(
            $this->span($start),
            'while',
            ['condition' => $this->parseConditionExpression($condition, $start + 1 + 5)],
            new DocumentNode($this->span($bodyStart, $bodyEnd), $body),
            null
        );
    }

    /** {break} */
    private function parseBreak(): ControlNode
    {
        $start = $this->pos;
        $this->readTagContent();
        return new ControlNode($this->span($start), 'break', []);
    }

    /** {continue} */
    private function parseContinue(): ControlNode
    {
        $start = $this->pos;
        $this->readTagContent();
        return new ControlNode($this->span($start), 'continue', []);
    }

    /** {if condition}...{elseif condition}...{else if condition}...{else}...{/if} */
    private function parseIf(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();            // "if condition"
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {if} tag');
        }
        $condition = trim(substr($tag, 2));         // strip "if"

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/if}', '{elseif ', '{else if ', '{else}']);
        $bodyEnd = $this->pos;
        $elseDoc = null;

        if ($this->lookingAt('{elseif ') || $this->lookingAt('{else if ')) {
            // Desugar elseif / else if as nested if inside else
            $elseStart = $this->pos;
            $elseNode = $this->parseElseIf();
            $elseDoc = new DocumentNode($this->span($elseStart), [$elseNode]);
        } elseif ($this->lookingAt('{else}')) {
            $elseStart = $this->pos;
            $this->consumeExact('{else}');
            $elseChildren = $this->parseChildren(['{/if}']);
            $elseDoc = new DocumentNode($this->span($elseStart), $elseChildren);
        }

        $this->consumeExact('{/if}');

        return new ControlNode(
            $this->span($start),
            'if',
            ['condition' => $this->parseConditionExpression($condition, $start + 1 + 2)],
            new DocumentNode($this->span($bodyStart, $bodyEnd), $body),
            $elseDoc
        );
    }

    /** Parse an {elseif ...} or {else if ...} as a nested ControlNode('if'). */
    private function parseElseIf(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();             // "elseif condition" or "else if condition"
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {elseif} tag');
        }

        // Handle both {elseif cond} (6-char prefix) and {else if cond} (7-char prefix)
        if (str_starts_with($tag, 'else if ')) {
            $keywordLen = 7;
            $condition = trim(substr($tag, 7));      // strip "else if"
        } else {
            $keywordLen = 6;
            $condition = trim(substr($tag, 6));      // strip "elseif"
        }

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/if}', '{elseif ', '{else if ', '{else}']);
        $bodyEnd = $this->pos;
        $elseDoc = null;

        if ($this->lookingAt('{elseif ') || $this->lookingAt('{else if ')) {
            $elseStart = $this->pos;
            $elseNode = $this->parseElseIf();
            $elseDoc = new DocumentNode($this->span($elseStart), [$elseNode]);
        } elseif ($this->lookingAt('{else}')) {
            $elseStart = $this->pos;
            $this->consumeExact('{else}');
            $elseChildren = $this->parseChildren(['{/if}']);
            $elseDoc = new DocumentNode($this->span($elseStart), $elseChildren);
        }

        // Don't consume {/if} here — the outer parseIf does that.

        return new ControlNode(
            $this->span($start),
            'if',
            ['condition' => $this->parseConditionExpression($condition, $start + 1 + $keywordLen)],
            new DocumentNode($this->span($bodyStart, $bodyEnd), $body),
            $elseDoc
        );
    }

    /** {match expr}{when "val"}...{/when}{else}...{/match} */
    private function parseMatch(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {match} tag');
        }
        $expr = trim(substr($tag, 5));
        $bodyStart = $this->pos;
        $depth = 1;
        $scan = $this->pos;
        $close = false;
        while (preg_match('/\{\/?match(?:\s+[^}]*)?\}/', $this->source, $m, PREG_OFFSET_CAPTURE, $scan)) {
            $token = $m[0][0];
            $at = $m[0][1];
            if (str_starts_with($token, '{/')) {
                if (--$depth === 0) { $close = $at; break; }
            } else {
                $depth++;
            }
            $scan = $at + strlen($token);
        }
        if ($close === false) {
            throw new \RuntimeException('Unclosed {match} block');
        }

        $raw = substr($this->source, $bodyStart, $close - $bodyStart);
        $this->pos = $close + strlen('{/match}');
        $arms = [];
        if (preg_match_all('/\{(when\s+[^}]+|else|default|\/when)\s*\}/', $raw, $markers, PREG_OFFSET_CAPTURE)) {
            $current = null;
            foreach ($markers[0] as $index => $marker) {
                $markerText = $marker[0];
                $markerPos = $marker[1];
                if ($current !== null) {
                    $content = substr($raw, $current['start'], $markerPos - $current['start']);
                    $current['body'] = $this->parseSubDocument($content, $this->name . ':match-arm', $bodyStart + $current['start']);
                    $arms[] = $current;
                    $current = null;
                }
                $inside = $markers[1][$index][0];
                if ($inside === '/when') { continue; }
                if ($inside === 'else' || $inside === 'default') {
                    $current = ['default' => true, 'patterns' => [], 'guard' => null, 'start' => $markerPos + strlen($markerText)];
                    continue;
                }
                $spec = trim(substr($inside, 4));
                $guard = null;
                $armSearchFrom = $bodyStart + $markerPos;
                if (preg_match('/^(.*?)\s+guard\s+(.+)$/s', $spec, $gm)) {
                    $spec = trim($gm[1]);
                    $guard = $this->parseTagExpr(trim($gm[2]), $armSearchFrom);
                }
                $patterns = [];
                foreach ($this->splitCommaTopLevel($spec) as $pattern) {
                    $pattern = trim($pattern);
                    $patterns[] = $pattern === '_' ? null : $this->parseTagExpr($pattern, $armSearchFrom);
                }
                $current = ['default' => false, 'patterns' => $patterns, 'guard' => $guard, 'start' => $markerPos + strlen($markerText)];
            }
            if ($current !== null) {
                $content = substr($raw, $current['start']);
                $current['body'] = $this->parseSubDocument($content, $this->name . ':match-arm', $bodyStart + $current['start']);
                $arms[] = $current;
            }
        }
        foreach ($arms as &$arm) { unset($arm['start']); }
        unset($arm);

        return new ControlNode($this->span($start), 'match', [
            'expression' => $this->parseTagExpr($expr, $start + 1 + 5),
            'arms' => $arms,
        ]);
    }

    /** {macro name(param1, param2 = "default")}...{/macro} */
    private function parseMacro(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {macro} tag');
        }
        $inner = trim(substr($tag, 5));               // strip "macro"

        // Parse "name(param1, param2 = default)"
        if (!preg_match('/^(\w+)\s*\((.*)\)\s*$/s', $inner, $m)) {
            throw new \RuntimeException("Invalid {macro} syntax in '{$inner}'");
        }
        $name = $m[1];
        $paramsRaw = $m[2];

        $signature = $this->parseMacroParams($paramsRaw);
        $params = $signature['params'];
        $paramTypes = $signature['types'];

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/macro}']);
        $bodyEnd = $this->pos;
        $this->consumeExact('{/macro}');

        return new ControlNode(
            $this->span($start),
            'macro',
            ['name' => $name, 'params' => $params, 'param_types' => $paramTypes],
            new DocumentNode($this->span($bodyStart, $bodyEnd), $body),
            null
        );
    }

    /**
     * Parse macro parameter list: "param1: string, param2: number = 1".
     * Types are optional; the parameter name remains the key in $params.
     *
     * @return array{params: array<string, ?string>, types: array<string, string>}
     */
    private function parseMacroParams(string $raw): array
    {
        $params = [];
        $types = [];
        if (trim($raw) === '') {
            return ['params' => $params, 'types' => $types];
        }
        $parts = $this->splitCommaTopLevel($raw);
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') { continue; }
            $default = null;
            $declaration = $part;
            $eqPos = $this->findTopLevelChar($part, '=');
            if ($eqPos !== false) {
                $declaration = trim(substr($part, 0, $eqPos));
                $default = trim(substr($part, $eqPos + 1));
            }
            $type = null;
            $colonPos = $this->findTopLevelChar($declaration, ':');
            if ($colonPos !== false) {
                $type = trim(substr($declaration, $colonPos + 1));
                $declaration = trim(substr($declaration, 0, $colonPos));
            }
            if ($declaration === '') {
                continue;
            }
            $params[$declaration] = $default;
            if ($type !== null && $type !== '') {
                $types[$declaration] = $type;
            }
        }
        return ['params' => $params, 'types' => $types];
    }

    /** Find a character outside quotes/brackets at top level (or false). */
    private function findTopLevelChar(string $str, string $char): int|false
    {
        $len = strlen($str);
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $ch = $str[$i];
            if ($quote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
                continue;
            }
            if ($depth === 0 && $ch === $char) {
                return $i;
            }
        }
        return false;
    }

    /** {call name(arg1, arg2, ...)} */
    private function parseCall(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {call} tag');
        }
        $inner = trim(substr($tag, 4));               // strip "call"

        // Parse "name(arg1, arg2, ...)"
        if (!preg_match('/^(\w+)\s*\((.*)\)\s*$/s', $inner, $m)) {
            // Simple call without parens: {call name}
            if (preg_match('/^(\w+)$/', $inner, $m2)) {
                return new ControlNode(
                    $this->span($start),
                    'call',
                    ['name' => $m2[1], 'args' => []],
                    null, null
                );
            }
            throw new \RuntimeException("Invalid {call} syntax in '{$inner}'");
        }
        $name = $m[1];
        $argsRaw = $m[2];

        $args = $this->parseCallArgs($argsRaw);

        return new ControlNode(
            $this->span($start),
            'call',
            ['name' => $name, 'args' => $args],
            null, null
        );
    }

    /** Parse call arguments: "arg1", expr, 42 */
    private function parseCallArgs(string $raw): array
    {
        $args = [];
        if (trim($raw) === '') {
            return $args;
        }
        $parts = $this->splitCommaTopLevel($raw);
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') { continue; }
            $args[] = $part;
        }
        return $args;
    }

    /** Split on commas not inside quotes or parens. */
    private function splitCommaTopLevel(string $input): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $len = strlen($input);
        for ($i = 0; $i < $len; $i++) {
            $ch = $input[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $buf .= $ch . $input[$i + 1];
                $i++;
                continue;
            }
            if ($ch === "'" && !$inDouble) { $inSingle = !$inSingle; $buf .= $ch; continue; }
            if ($ch === '"' && !$inSingle) { $inDouble = !$inDouble; $buf .= $ch; continue; }
            if (!$inSingle && !$inDouble) {
                if ($ch === '(' || $ch === '[' || $ch === '{') { $depth++; }
                elseif ($ch === ')' || $ch === ']' || $ch === '}') { $depth--; }
                elseif ($ch === ',' && $depth === 0) {
                    $parts[] = trim($buf);
                    $buf = '';
                    continue;
                }
            }
            $buf .= $ch;
        }
        $tail = trim($buf);
        if ($tail !== '') { $parts[] = $tail; }
        return $parts;
    }

    /** {for item in list}...{empty}...{/for}
     *  {for i = 0; i < 10; i++}...{/for} (C-style, semicolons) */
    private function parseFor(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();             // "for item in list" or "for i = 0; i < 10; i++"
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {for} tag');
        }
        $expr = trim(substr($tag, 3));               // strip "for"

        // C-style for: {for init; condition; increment}
        if (substr_count($expr, ';') === 2) {
            $parts = explode(';', $expr);
            // `{for set i = 0; ...}` (the grammar-documented form) carries the
            // set keyword in the init clause; the interpreted engine accepts it
            // and strips it. Strip here too so the compiled init assigns i = 0
            // instead of skipping the first iteration.
            $initExpr = preg_replace('/^set\s+/i', '', trim($parts[0])) ?? trim($parts[0]);
            $condExpr = trim($parts[1]);
            $incExpr  = trim($parts[2]);

            $bodyStart = $this->pos;
            $body = $this->parseChildren(['{/for}']);
            $bodyEnd = $this->pos;
            $this->consumeExact('{/for}');

            return new ControlNode(
                $this->span($start),
                'cfor',
                [
                    'init' => $this->parseTagExpr($initExpr, $start + 1 + 3),
                    'condition' => $this->parseTagExpr($condExpr, $start + 1 + 3),
                    'increment' => $this->parseTagExpr($incExpr, $start + 1 + 3),
                ],
                new DocumentNode($this->span($bodyStart, $bodyEnd), $body),
                null
            );
        }

        // Parse "key, value in iterable"
        if (preg_match('/^(\w+)\s*,\s*(\w+)\s+in\s+(.+)$/s', $expr, $m)) {
            $keyName = $m[1];
            $itemName = $m[2];
            $iterable = trim($m[3]);
        } elseif (preg_match('/^(\w+)\s+in\s+(.+)$/s', $expr, $m)) {
            $itemName = $m[1];
            $iterable = trim($m[2]);
            $keyName = null;
        } else {
            throw new \RuntimeException("Invalid {for} syntax: expected 'item in list' or 'init; condition; increment', got '{$expr}'");
        }

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/for}', '{empty}', '{forelse}', '{else}']);
        $bodyEnd = $this->pos;
        $elseDoc = null;

        if ($this->lookingAt('{empty}') || $this->lookingAt('{forelse}') || $this->lookingAt('{else}')) {
            $elseStart = $this->pos;
            if ($this->lookingAt('{else}')) {
                $this->consumeExact('{else}');
            } else {
                $this->consumeExact($this->lookingAt('{forelse}') ? '{forelse}' : '{empty}');
            }
            $elseChildren = $this->parseChildren(['{/for}']);
            $elseDoc = new DocumentNode($this->span($elseStart), $elseChildren);
        }

        $this->consumeExact('{/for}');

        $attrs = ['item' => $itemName, 'iterable' => $this->parseTagExpr($iterable, $start + 1 + 3)];
        if (isset($keyName)) {
            $attrs['key'] = $keyName;
        }

        return new ControlNode(
            $this->span($start),
            'for',
            $attrs,
            new DocumentNode($this->span($bodyStart, $bodyEnd), $body),
            $elseDoc
        );
    }

    /** {foreach list as [key =>] value}...{empty}...{/foreach} */
    private function parseForeach(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {foreach} tag');
        }
        $expr = trim(substr($tag, 7));               // strip "foreach"

        $itemName = null;
        $keyName = null;
        $iterable = null;

        if (preg_match('/^(.+)\s+as\s+(\w+)\s*=>\s*(\w+)$/s', $expr, $m)) {
            $iterable = trim($m[1]);
            $keyName = $m[2];
            $itemName = $m[3];
        } elseif (preg_match('/^(.+)\s+as\s+(\w+)$/s', $expr, $m)) {
            $iterable = trim($m[1]);
            $itemName = $m[2];
        } else {
            throw new \RuntimeException("Invalid {foreach} syntax: expected 'list as value' or 'list as key => value', got '{$expr}'");
        }

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/foreach}', '{empty}', '{forelse}', '{foreachelse}', '{else}']);
        $bodyEnd = $this->pos;
        $elseDoc = null;

        if ($this->lookingAt('{empty}') || $this->lookingAt('{forelse}') || $this->lookingAt('{foreachelse}') || $this->lookingAt('{else}')) {
            $elseStart = $this->pos;
            if ($this->lookingAt('{else}')) {
                $this->consumeExact('{else}');
            } elseif ($this->lookingAt('{foreachelse}')) {
                $this->consumeExact('{foreachelse}');
            } else {
                $this->consumeExact($this->lookingAt('{forelse}') ? '{forelse}' : '{empty}');
            }
            $elseChildren = $this->parseChildren(['{/foreach}']);
            $elseDoc = new DocumentNode($this->span($elseStart), $elseChildren);
        }

        $this->consumeExact('{/foreach}');

        $attrs = ['item' => $itemName, 'iterable' => $this->parseTagExpr($iterable, $start + 1 + 7)];
        if ($keyName !== null) {
            $attrs['key'] = $keyName;
        }

        return new ControlNode($this->span($start), 'for', $attrs, new DocumentNode($this->span($bodyStart, $bodyEnd), $body), $elseDoc);
    }

    /** {each list as [key =>] value}...{empty}...{/each} */
    private function parseEach(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {each} tag');
        }
        $expr = trim(substr($tag, 4));               // strip "each"

        $itemName = null;
        $keyName = null;
        $iterable = null;

        if (preg_match('/^(.+)\s+as\s+(\w+)\s*=>\s*(\w+)$/s', $expr, $m)) {
            $iterable = trim($m[1]);
            $keyName = $m[2];
            $itemName = $m[3];
        } elseif (preg_match('/^(.+)\s+as\s+(\w+)$/s', $expr, $m)) {
            $iterable = trim($m[1]);
            $itemName = $m[2];
        } else {
            throw new \RuntimeException("Invalid {each} syntax: expected 'list as value' or 'list as key => value', got '{$expr}'");
        }

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/each}', '{empty}', '{forelse}', '{else}']);
        $bodyEnd = $this->pos;
        $elseDoc = null;

        if ($this->lookingAt('{empty}') || $this->lookingAt('{forelse}') || $this->lookingAt('{else}')) {
            $elseStart = $this->pos;
            if ($this->lookingAt('{else}')) {
                $this->consumeExact('{else}');
            } else {
                $this->consumeExact($this->lookingAt('{forelse}') ? '{forelse}' : '{empty}');
            }
            $elseChildren = $this->parseChildren(['{/each}']);
            $elseDoc = new DocumentNode($this->span($elseStart), $elseChildren);
        }

        $this->consumeExact('{/each}');

        $attrs = ['item' => $itemName, 'iterable' => $this->parseTagExpr($iterable, $start + 1 + 4)];
        if ($keyName !== null) {
            $attrs['key'] = $keyName;
        }

        return new ControlNode($this->span($start), 'for', $attrs, new DocumentNode($this->span($bodyStart, $bodyEnd), $body), $elseDoc);
    }

    /** {set name = expr} */
    /** {set name[: type] = expr} */
    private function parseSetTag(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();              // "set name = expr" or "set name: type = expr"
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {set} tag');
        }
        $inner = trim(substr($tag, 3));               // strip "set"

        if (preg_match('/^(\w+)\s*(\+\+|--)$/', $inner, $postfix)) {
            $name = $postfix[1];
            $operator = $postfix[2] === '++' ? '+' : '-';
            $span = $this->span($start);
            return new ControlNode($span, 'set', [
                'name' => $name,
                'type' => null,
                'value' => new BinaryOpNode($span, new IdentifierNode($span, $name), $operator, new LiteralNode($span, 1)),
                'compound' => null,
            ]);
        }

        // Support compound assignment: +=, -=, *=, /=
        $compoundOp = null;
        $eqPos = false;
        foreach (['+=', '-=', '*=', '/='] as $op) {
            $pos = strpos($inner, $op);
            if ($pos !== false && ($pos + strlen($op) < strlen($inner))) {
                $compoundOp = $op;
                $eqPos = $pos + strlen($op) - 1; // position of =
                break;
            }
        }
        if ($eqPos === false) {
            $eqPos = strpos($inner, '=');
        }

        if ($eqPos === false) {
            throw new \RuntimeException("Invalid {set} syntax: missing '=' in '{$inner}'");
        }

        $namePart = trim(substr($inner, 0, $eqPos));
        if ($compoundOp !== null) {
            $namePart = rtrim($namePart, '+-*/'); // strip the operator
        }
        $value = trim(substr($inner, $eqPos + 1));

        // Parse optional type annotation: "name: type" or just "name"
        $varType = null;
        $colonPos = strpos($namePart, ':');
        if ($colonPos !== false) {
            $name = trim(substr($namePart, 0, $colonPos));
            $varType = trim(substr($namePart, $colonPos + 1));
        } else {
            $name = trim($namePart);
        }

        // A malformed value is never partially evaluated. The interpreted
        // engine leaves the variable empty for `{set x = 1 + }` (it does not
        // assign 1); assigning null here matches that outcome.
        if (LexicalContext::isMalformedExpression($value)) {
            return new ControlNode($this->span($start), 'set', [
                'name' => $name,
                'type' => $varType,
                'value' => new LiteralNode($this->span($start), null),
                'compound' => null,
            ]);
        }

        $attrs = [
            'name' => $name,
            'value' => $this->parseTagExpr($value, $start + 1 + (strpos($tag, '=') === false ? 3 : (int)strpos($tag, '=') + 1)),
        ];
        if ($varType !== null) {
            $attrs['type'] = $varType;
        }
        if ($compoundOp !== null) {
            $attrs['compound'] = $compoundOp;
        }

        return new ControlNode($this->span($start), 'set', $attrs);
    }

    /** {math equation="..." [format="decimals"] [assign="var"]} — self-closing math tag. */
    private function parseMathTag(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {math} tag');
        }
        $inner = trim(substr($tag, 4)); // strip "math"

        $attrs = $this->parseMathAttributes($inner);

        $equation = trim((string)($attrs['equation'] ?? ''));
        if ($equation === '') {
            // Missing equation: emit an error-annotated node so the compiled
            // output is a visible marker (never a silent drop). The parser's
            // error recovery would otherwise swallow a thrown exception.
            $node = [
                'equation' => new LiteralNode($this->span($start), ''),
                'error' => 'missing equation attribute',
            ];
            if (isset($attrs['assign']) && trim((string)$attrs['assign']) !== '') {
                $node['assign'] = trim((string)$attrs['assign']);
            }
            return new ControlNode($this->span($start), 'math', $node);
        }

        $node = [
            'equation' => $this->buildExpressionNode($equation),
        ];
        if (isset($attrs['format']) && trim((string)$attrs['format']) !== '') {
            $node['format'] = $this->parseTagExpr(trim((string)$attrs['format']), $start + 1 + 4);
        }
        if (isset($attrs['assign']) && trim((string)$attrs['assign']) !== '') {
            $node['assign'] = trim((string)$attrs['assign']);
        }

        return new ControlNode($this->span($start), 'math', $node);
    }

    /**
     * Parse named attributes from a {math} tag inner body: key="value",
     * key='value', or bare key=value (single token). Returns key => raw value.
     */
    private function parseMathAttributes(string $inner): array
    {
        $attrs = [];
        if (preg_match_all('/([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s]+))/', $inner, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $key = $match[1];
                $val = ($match[2] ?? '') !== '' ? $match[2] : (($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? ''));
                $attrs[$key] = $val;
            }
        }
        return $attrs;
    }

    /** {include "template" [key=val ...]}  —  supports key=value and with {k:v} syntax.
     *  Block form: {include "template" key=val} body {/include}
     *  Self-closing: {include "template" key=val /} or {include "template" key=val} */
    private function parseIncludeTag(): IncludeNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {include} tag');
        }
        $inner = trim(substr($tag, 7));               // strip "include"

        $template = '';
        $variables = [];

        // Extract quoted template path
        if (preg_match('/^["\']([^"\']+)["\']/', $inner, $m)) {
            $template = $m[1];
            $rest = trim(substr($inner, strlen($m[0])));

            // Parse optional "with {key: value, ...}" (legacy syntax)
            if (preg_match('/^with:?\s+\{(.+)\}$/s', $rest, $wm)) {
                $variables = $this->parseInlineObject($wm[1]);
            } else {
                // Parse key=value pairs (preferred syntax)
                $variables = $this->parseIncludeKeyValueParams($rest);
            }
        }

        // Detect block include: {include "..." params} body {/include}
        // Body is everything between the opening } and {/include}, including
        // DiSyL tags that start with {.  Scan ahead for {/include} to decide.
        $body = null;
        if (!$this->lookingAt('/}')) {
            $savedPos = $this->pos;
            // Scan ahead for {/include} to determine if this is a block include
            $scanPos = $this->pos;
            $foundClose = false;
            while ($scanPos < $this->len) {
                if (substr($this->source, $scanPos, 10) === '{/include}') {
                    $foundClose = true;
                    break;
                }
                // Skip past nested {include} blocks to avoid false matches
                if (substr($this->source, $scanPos, 9) === '{include ') {
                    $nestedEnd = strpos($this->source, '{/include}', $scanPos + 9);
                    if ($nestedEnd === false) break;
                    $scanPos = $nestedEnd + 10;
                } else {
                    $scanPos++;
                }
            }
            if ($foundClose) {
                // Block include — parse body content up to {/include}
                $this->pos = $savedPos;
                $bodyStart = $this->pos;
                $bodyChildren = $this->parseChildren(['{/include}']);
                $bodyEnd = $this->pos;
                $this->consumeExact('{/include}');
                if (!empty($bodyChildren)) {
                    $body = new DocumentNode($this->span($bodyStart, $bodyEnd), $bodyChildren);
                }
            }
            // else: self-closing, no body — pos stays at savedPos
        }

        return new IncludeNode($this->span($start), $template, $variables, $body);
    }

    /**
     * Parse key=value include parameters (e.g. shell=shell_ctx).
     * Values can be variable paths (foo.bar), quoted strings ('val'),
     * or numeric literals.
     *
     * @return array<string, AbstractNode>
     */
    private function parseIncludeKeyValueParams(string $str): array
    {
        $result = [];
        if (trim($str) === '') {
            return $result;
        }

        // readTagContent() already consumed the tag's closing brace. Strip only
        // the optional self-closing slash so a trailing braced prop such as
        // note={note} keeps its closing brace.
        $str = preg_replace('/\s*\/\s*$/', '', $str);
        $str = trim($str);
        if ($str === '') {
            return $result;
        }

        // Character scanner: key=value pairs separated by whitespace at
        // bracket depth 0. Values may be quoted strings, paths, filter chains,
        // comparisons, ternaries, arrays, or associative maps; the old regex
        // silently dropped structured values such as metrics=[...].
        $len = strlen($str);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && ctype_space($str[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            if (!preg_match('/[a-zA-Z_][a-zA-Z0-9_]*/A', $str, $km, 0, $i)) {
                break;
            }
            $key = $km[0];
            $i += strlen($key);
            while ($i < $len && ctype_space($str[$i])) {
                $i++;
            }
            if ($i >= $len || $str[$i] !== '=') {
                break;
            }
            $i++;
            while ($i < $len && ctype_space($str[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }

            $valueStart = $i;
            $depth = 0;
            $quote = null;
            while ($i < $len) {
                $ch = $str[$i];
                if ($quote !== null) {
                    if ($ch === '\\' && $i + 1 < $len) {
                        $i += 2;
                        continue;
                    }
                    if ($ch === $quote) {
                        $quote = null;
                    }
                    $i++;
                    continue;
                }
                if ($ch === '"' || $ch === "'") {
                    $quote = $ch;
                    $i++;
                    continue;
                }
                if ($ch === '(' || $ch === '[' || $ch === '{') {
                    $depth++;
                    $i++;
                    continue;
                }
                if ($ch === ')' || $ch === ']' || $ch === '}') {
                    if ($depth > 0) {
                        $depth--;
                        $i++;
                        continue;
                    }
                    break;
                }
                if ($depth === 0 && ctype_space($ch)) {
                    break;
                }
                $i++;
            }
            $rawVal = trim(substr($str, $valueStart, $i - $valueStart));
            if ($rawVal === '') {
                break;
            }
            $previousSpan = $this->exprSpan;
            $this->exprSpan = $this->spanOfExpression($rawVal, $this->tagStart);
            try {
                if (str_starts_with($rawVal, '{') && str_ends_with($rawVal, '}')) {
                    $bracedInner = trim(substr($rawVal, 1, -1));
                    if ($bracedInner === '') {
                        $result[$key] = new LiteralNode($this->exprSpan, '');
                    } elseif (str_contains($bracedInner, ':')) {
                        $entries = [];
                        foreach ($this->parseInlineObject($bracedInner) as $entryKey => $entryValue) {
                            $entries[] = [
                                'key' => new LiteralNode($this->exprSpan, (string)$entryKey),
                                'value' => $entryValue,
                            ];
                        }
                        $result[$key] = new MapNode($this->exprSpan, $entries);
                    } else {
                        $result[$key] = $this->parseExprValue($bracedInner);
                    }
                } else {
                    $result[$key] = $this->parseExprValue($rawVal);
                }
            } finally {
                $this->exprSpan = $previousSpan;
            }
        }

        return $result;
    }

    /**
     * Split an array element on a top-level `=>` (associative entry).
     *
     * @return array{0: string, 1: string}|null
     */
    private function splitTopLevelArrow(string $entry): ?array
    {
        $len = strlen($entry);
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < $len - 1; $i++) {
            $ch = $entry[$i];
            if ($quote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
                continue;
            }
            if ($depth === 0 && $ch === '=' && $entry[$i + 1] === '>') {
                return [substr($entry, 0, $i), substr($entry, $i + 2)];
            }
        }
        return null;
    }

    /**
     * Parse a dot-separated variable path into nested PropertyAccessNode / IdentifierNode.
     */
    private function parseVariablePath(string $path): AbstractNode
    {
        $parts = explode('.', $path);
        $span = $this->span($this->tagStart);
        $node = new IdentifierNode($span, $parts[0]);
        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            $node = new PropertyAccessNode($span, $node, $parts[$i]);
        }
        return $node;
    }

    /**
     * Skip whitespace and newlines at current position.
     */
    private function skipWhitespaceAndNewlines(): void
    {
        while ($this->pos < $this->len &&
               ($this->source[$this->pos] === ' ' ||
                $this->source[$this->pos] === "\t" ||
                $this->source[$this->pos] === "\n" ||
                $this->source[$this->pos] === "\r")) {
            $this->pos++;
        }
    }

    /** {extends "parent"} */
    private function parseExtendsTag(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {extends} tag');
        }
        $inner = trim(substr($tag, 7));               // strip "extends"

        $template = '';
        if (preg_match('/^["\']([^"\']+)["\']/', $inner, $m)) {
            $template = $m[1];
        }

        return new ControlNode($this->span($start), 'extends', ['template' => $template]);
    }

    /** {block name}...{/block} */
    private function parseBlockTag(): ControlNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {block} tag');
        }
        $name = trim(substr($tag, 5));                // strip "block"
        $name = trim($name, '"\' ');                  // strip optional surrounding quotes

        $bodyStart = $this->pos;
        $body = $this->parseChildren(['{/block}']);
        $bodyEnd = $this->pos;
        $this->consumeExact('{/block}');

        return new ControlNode($this->span($start), 'block', ['name' => $name], new DocumentNode($this->span($bodyStart, $bodyEnd), $body));
    }

    /**
     * {slot name="header"}...{/slot}, {slot name="header"}, or {slot header}.
     * A bare {slot} is deliberately NOT matched: it is an ordinary variable
     * reference and the loop variable collision in ecommerce proved why.
     */
    private function parseSlotTag(): SlotNode
    {
        $start = $this->pos;
        $tag = $this->readTagContent();
        if ($tag === null) {
            throw new \RuntimeException('Unterminated {slot} tag');
        }
        $raw = trim(substr($tag, 4));                // strip "slot"
        $raw = preg_replace('/\s*\/?$/', '', $raw) ?? $raw;

        $name = '';
        if (preg_match('/^name\s*=\s*(["\'])([A-Za-z_][A-Za-z0-9_.-]*)\1$/', $raw, $m) === 1
            || preg_match('/^name\s*=\s*([A-Za-z_][A-Za-z0-9_.-]*)$/', $raw, $m) === 1
            || preg_match('/^([A-Za-z_][A-Za-z0-9_.-]*)$/', $raw, $m) === 1
        ) {
            $name = $m[count($m) === 3 ? 2 : 1];
        }
        if ($name === '') {
            throw new \RuntimeException("Invalid {slot} syntax: expected a slot name (name=\"header\" or header), got '" . $raw . "'");
        }

        // Self-closing: {slot name="header"}  (no {/slot} follows)
        // Block: {slot name="header"}default{/slot}
        if ($this->lookingAt('{/slot}')) {
            $this->consumeExact('{/slot}');
            return new SlotNode($this->span($start), $name);
        }

        // Peek ahead for {/slot} to decide if it's a block slot
        $slotEnd = strpos($this->source, '{/slot}', $this->pos);
        if ($slotEnd !== false) {
            $bodyStart = $this->pos;
            $body = $this->parseChildren(['{/slot}']);
            $bodyEnd = $this->pos;
            $this->consumeExact('{/slot}');
            return new SlotNode($this->span($start), $name, new DocumentNode($this->span($bodyStart, $bodyEnd), $body));
        }

        return new SlotNode($this->span($start), $name);
    }

    // ── Expression building ─────────────────────────────────────

    /**
     * Build an ExpressionNode (or ControlNode for ternary) from the raw
     * content between { and }.
     */
    private function buildExpressionNode(string $content): AbstractNode
    {
        $previous = $this->exprSpan;
        $this->exprSpan = $this->spanOfExpression(trim($content), $this->tagContentStart);
        try {
            return $this->buildExpressionNodeInner($content);
        } finally {
            $this->exprSpan = $previous;
        }
    }

    /**
     * Build an ExpressionNode (or ControlNode for ternary) from the raw
     * content between { and }. The caller has set $this->exprSpan.
     */
    private function buildExpressionNodeInner(string $content): AbstractNode
    {
        // Bare postfix is assignment shorthand and produces no output.
        if (preg_match('/^(\w+)\s*(\+\+|--)$/', trim($content), $postfix)) {
            $name = $postfix[1];
            $operator = $postfix[2] === '++' ? '+' : '-';
            return new ControlNode($this->exprSpan, 'set', [
                'name' => $name,
                'type' => null,
                'value' => new BinaryOpNode($this->exprSpan, new IdentifierNode($this->exprSpan, $name), $operator, new LiteralNode($this->exprSpan, 1)),
                'compound' => null,
            ]);
        }

        // ── ternary? ──
        $qPos = $this->findUnquotedChar($content, '?');
        if ($qPos !== false) {
            $colonPos = $this->findTernaryColon($content, $qPos + 1);
            if ($colonPos !== false) {
                return $this->buildTernary($content, $qPos, $colonPos);
            }
        }

        // ── split filters ──
        $parts = $this->splitByPipe($content);
        $baseExpr = trim($parts[0]);

        $filterChain = null;
        // A raw-text body can also contain JavaScript/CSS brace blocks that
        // the permissive parser recovers as expression nodes. Only mark the
        // exact DiSyL value/filter form as interpolation output; otherwise a
        // benign static quote inside a JS block would be rewritten.
        $scriptEscape = $this->inRawOutputContext
            && preg_match('/^[a-zA-Z_][\w.]*(?:(?:\s*\|\s*[^}]+)|(?:\s*(?:\?\?|[+*\/%~]|-(?!>))\s*[^}]+))?$/', trim($content)) === 1;
        $scriptSerialize = $scriptEscape && $this->inScriptOutputContext && !$this->inQuotedRawString;
        $cssEscape = $scriptEscape && $this->inStyleOutputContext;
        $autoEscape = !$this->inRawOutputContext;

        if (count($parts) > 1) {
            $filters = [];
            for ($i = 1; $i < count($parts); $i++) {
                $filter = $this->parseFilterSpec(trim($parts[$i]));
                $filters[] = $filter;
                if (in_array($filter->getName(), self::ESCAPE_FILTERS, true)) {
                    $autoEscape = false;
                    // In raw host-language contexts only sandbox-gated |raw
                    // owns the final output contract. |json emits a complete
                    // JSON literal (HEX flags) and is emitted as-is in script
                    // context; inside a <style> body the JSON HEX flags do NOT
                    // neutralise `;` `{` `}` — CSS value escaping stays on.
                    $keepCssEscape = $this->inStyleOutputContext && $filter->getName() === 'json';
                    if ($filter->getName() === 'json'
                        || !$this->inRawOutputContext
                        || $filter->getName() === 'raw'
                        || $this->inQuotedRawString) {
                        $scriptEscape = false;
                        $scriptSerialize = false;
                        if (!$keepCssEscape) {
                            $cssEscape = false;
                        }
                    }
                }
            }
            $filterChain = new FilterChain($filters);
        }

        $baseNode = $this->parseExprValue($baseExpr);
        if (($baseNode instanceof KeyofNode && $filterChain === null)
            || ($baseNode instanceof LiteralNode && is_string($baseNode->getValue()) && $filterChain === null)) {
            // Source-authored literals and controlled keyof JSON are emitted as
            // template text; escaping is reserved for context-derived values.
            $autoEscape = false;
        }

        return new ExpressionNode(
            $this->exprSpan,
            $baseNode,
            $filterChain,
            $autoEscape,
            $scriptEscape,
            $scriptSerialize,
            $cssEscape
        );
    }

    /**
     * Lower unquoted nullsafe access to ordinary dot access.
     */
    private function normalizeNullsafeAccess(string $expr): string
    {
        $result = '';
        $quote = null;
        $length = strlen($expr);

        for ($i = 0; $i < $length; $i++) {
            $ch = $expr[$i];
            if ($quote !== null) {
                $result .= $ch;
                if ($ch === '\\' && $i + 1 < $length) {
                    $result .= $expr[++$i];
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $result .= $ch;
                continue;
            }
            if ($ch === '?' && substr($expr, $i, 3) === '?->') {
                $result .= '.';
                $i += 2;
                continue;
            }
            $result .= $ch;
        }

        return $result;
    }

    /**
     * Desugar {cond ? trueExpr : falseExpr} into an if/else ControlNode.
     */
    private function buildTernary(string $content, int $qPos, int $colonPos): ControlNode
    {
        $cond = trim(substr($content, 0, $qPos));
        $trueExpr = trim(substr($content, $qPos + 1, $colonPos - $qPos - 1));
        $falseExpr = trim(substr($content, $colonPos + 1));

        // Shorthand ternary "a ?: b" → use condition as true value
        if ($trueExpr === '') {
            $trueExpr = $cond;
        }

        $autoEscape = !$this->inRawOutputContext;
        $scriptEscape = $this->inRawOutputContext;
        $scriptSerialize = $scriptEscape && $this->inScriptOutputContext && !$this->inQuotedRawString;
        $cssEscape = $scriptEscape && $this->inStyleOutputContext;
        $trueNode = new ExpressionNode($this->exprSpan, $this->parseExprValue($trueExpr), null, $autoEscape, $scriptEscape, $scriptSerialize, $cssEscape);
        $falseNode = new ExpressionNode($this->exprSpan, $this->parseExprValue($falseExpr), null, $autoEscape, $scriptEscape, $scriptSerialize, $cssEscape);

        return new ControlNode(
            $this->exprSpan,
            'if',
            ['condition' => $this->parseExprValue($cond)],
            new DocumentNode($this->exprSpan, [$trueNode]),
            new DocumentNode($this->exprSpan, [$falseNode])
        );
    }

    // ── Expression parser (recursive descent on strings) ────────

    /**
     * Parse an expression string into an AST node.
     */
    private function parseExprValue(string $expr): AbstractNode
    {
        $expr = trim($expr);
        if ($expr === '') {
            return new LiteralNode($this->exprSpan, null);
        }

        if (preg_match('/^keyof\s+([a-zA-Z_][\w]*(?:\.[a-zA-Z_]\w*)?)$/', $expr, $keyofMatch) === 1) {
            return new KeyofNode($this->exprSpan, $keyofMatch[1]);
        }

        // Nullsafe access has the same null-tolerant semantics as dot access.
        // Lower it once at expression-parser entry, before postfix, comparison,
        // or arithmetic analysis. Quoted text is preserved by the normalizer.
        $expr = $this->normalizeNullsafeAccess($expr);

        $coalesce = $this->findLastBinaryOp($expr, ['??']);
        if ($coalesce !== false) {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseExprValue(trim($coalesce[1])),
                '??',
                $this->parseExprValue(trim($coalesce[2]))
            );
        }

        // Inline ternary (condition ? whenTrue : whenFalse). Top-level tags are
        // still desugared to if/else by buildExpressionNodeInner; this branch
        // makes ternaries work inside arrays, maps and include parameters.
        $qPos = $this->findUnquotedChar($expr, '?');
        while ($qPos !== false && (substr($expr, $qPos, 2) === '??' || substr($expr, $qPos, 3) === '?->')) {
            $qPos = $this->findUnquotedChar($expr, '?', $qPos + 1);
        }
        if ($qPos !== false) {
            $colonPos = $this->findTernaryColon($expr, $qPos + 1);
            if ($colonPos !== false) {
                return new TernaryNode(
                    $this->exprSpan,
                    $this->parseExprValue(trim(substr($expr, 0, $qPos))),
                    $this->parseExprValue(trim(substr($expr, $qPos + 1, $colonPos - $qPos - 1))),
                    $this->parseExprValue(trim(substr($expr, $colonPos + 1)))
                );
            }
        }

        // `&gt;` / `&lt;` / `&amp;` typed into an expression must not be read as a
        // bitwise `&`. Measured 2026-11-16: `{if notice.finding_count &gt; 1}`
        // compiled to `(finding_count & 'gt; 1')` and threw at run time, silently
        // dropping the whole ledger page onto the interpreted pipeline.
        $expr = \Ikabud\Kernel\DiSyL\ExpressionSource::decodeEntities($expr);

        // Postfix ++ / -- : resolve before binary-op splitting so `i++` is not
        // mis-parsed as `i + '+'` (critical for C-style {for} increments used
        // by the compiled pipeline's loop guard).
        if (str_ends_with($expr, '++') || str_ends_with($expr, '--')) {
            $op = str_ends_with($expr, '++') ? 'postinc' : 'postdec';
            $base = trim(substr($expr, 0, -2));
            if (preg_match('/^[a-zA-Z_][\w.]*$/', $base)) {
                return new UnaryOpNode($this->exprSpan, $op, $this->buildDotPath($base));
            }
        }

        if (++$this->depth > self::MAX_PARSE_DEPTH) {
            $this->depth--;
            throw new \RuntimeException(
                sprintf('DiSyL expression nesting exceeds max parse depth (%d) in %s', self::MAX_PARSE_DEPTH, $this->name)
            );
        }

        try {
            return $this->parseOrExpr($expr);
        } finally {
            $this->depth--;
        }
    }

    private function parseOrExpr(string $expr): AbstractNode
    {
        $split = $this->findLastBinaryOp($expr, [' or ', ' || ']);
        if ($split !== false) {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseOrExpr(trim($split[1])),
                'or',
                $this->parseAndExpr(trim($split[2]))
            );
        }
        return $this->parseAndExpr($expr);
    }

    private function parseAndExpr(string $expr): AbstractNode
    {
        $split = $this->findLastBinaryOp($expr, [' and ', ' && ']);
        if ($split !== false) {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseAndExpr(trim($split[1])),
                'and',
                $this->parseCompExpr(trim($split[2]))
            );
        }
        return $this->parseCompExpr($expr);
    }

    private function parseCompExpr(string $expr): AbstractNode
    {
        // Try longest operators first. Match with or without surrounding spaces.
        $split = $this->findLastBinaryOp($expr, ['===', '!==', '==', '!=', '>=', '<=', '>', '<']);
        if ($split !== false) {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseBitwiseExpr(trim($split[1])),
                trim($split[0]),
                $this->parseBitwiseExpr(trim($split[2]))
            );
        }
        return $this->parseBitwiseExpr($expr);
    }

    private function parseBitwiseExpr(string $expr): AbstractNode
    {
        // PHP precedence, lowest first: ^ then & then << / >> (additive binds
        // tighter than shifts). The previous order split shifts first, so
        // `1 & 3 << 1` compiled as `(1 & 3) << 1` (= 2) while the interpreted
        // evaluator computed `1 & (3 << 1)` (= 0).
        // NOTE: single | is NOT a bitwise OR — it's a filter pipe handled by
        // parsePrimaryExpr() via findOuterSinglePipe().  Only || (double-pipe)
        // is a logical OR, handled by parseOrExpr().
        $split = $this->findLastBinaryOp($expr, ['^']);
        if ($split !== false && trim($split[1]) !== '') {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseBitwiseExpr(trim($split[1])),
                '^',
                $this->parseBitwiseAndExpr(trim($split[2]))
            );
        }
        return $this->parseBitwiseAndExpr($expr);
    }

    private function parseBitwiseAndExpr(string $expr): AbstractNode
    {
        $split = $this->findLastBinaryOp($expr, ['&']);
        if ($split !== false && trim($split[1]) !== '') {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseBitwiseAndExpr(trim($split[1])),
                '&',
                $this->parseShiftExpr(trim($split[2]))
            );
        }
        return $this->parseShiftExpr($expr);
    }

    private function parseShiftExpr(string $expr): AbstractNode
    {
        $split = $this->findLastBinaryOp($expr, ['<<', '>>']);
        if ($split !== false && trim($split[1]) !== '') {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseShiftExpr(trim($split[1])),
                trim($split[0]),
                $this->parseAddExpr(trim($split[2]))
            );
        }
        return $this->parseAddExpr($expr);
    }

    private function parseAddExpr(string $expr): AbstractNode
    {
        // ~ (string concat) has same precedence as +/-
        $split = $this->findLastBinaryOp($expr, ['~', '+', '-'], true);
        if ($split !== false && trim($split[1]) !== '') {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseAddExpr(trim($split[1])),
                trim($split[0]),
                $this->parseMulExpr(trim($split[2]))
            );
        }
        return $this->parseMulExpr($expr);
    }

    private function parseMulExpr(string $expr): AbstractNode
    {
        $split = $this->findLastBinaryOp($expr, ['*', '/', '%']);
        if ($split !== false && trim($split[1]) !== '') {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parseMulExpr(trim($split[1])),
                trim($split[0]),
                $this->parseUnaryExpr(trim($split[2]))
            );
        }
        return $this->parseUnaryExpr($expr);
    }

    private function parsePowerExpr(string $expr): AbstractNode
    {
        // Split at the first top-level power operator so the right operand is
        // recursively parsed as a unary/power expression: 2 ** 3 ** 2 = 512.
        $split = $this->findLastBinaryOp($expr, ['**'], false, true);
        if ($split !== false && trim($split[1]) !== '' && trim($split[2]) !== '') {
            return new BinaryOpNode(
                $this->exprSpan,
                $this->parsePrimaryExpr(trim($split[1])),
                '**',
                $this->parseUnaryExpr(trim($split[2]))
            );
        }
        return $this->parsePrimaryExpr($expr);
    }

    private function parseUnaryExpr(string $expr): AbstractNode
    {
        $expr = trim($expr);
        if ($expr === '') {
            return new LiteralNode($this->exprSpan, null);
        }

        // not keyword
        if (preg_match('/^not\s+(.+)$/is', $expr, $m)) {
            return new UnaryOpNode($this->exprSpan, 'not', $this->parseUnaryExpr($m[1]));
        }
        // ! operator
        if ($expr[0] === '!' && strlen($expr) > 1 && $expr[1] !== '=') {
            return new UnaryOpNode($this->exprSpan, 'not', $this->parseUnaryExpr(ltrim(substr($expr, 1))));
        }
        // Unary minus binds below power but above multiplication.
        if ($expr[0] === '-' && strlen($expr) > 1 && (ctype_alnum($expr[1]) || $expr[1] === '(' || $expr[1] === '-')) {
            return new UnaryOpNode($this->exprSpan, '-', $this->parseUnaryExpr(ltrim(substr($expr, 1))));
        }

        return $this->parsePowerExpr($expr);
    }

    private function parsePrimaryExpr(string $expr): AbstractNode
    {
        $expr = trim($expr);
        if ($expr === '') {
            return new LiteralNode($this->exprSpan, null);
        }

        // Parenthesized expression
        if ($expr[0] === '(') {
            $close = $this->findMatchingParen($expr, 0);
            if ($close === strlen($expr) - 1) {
                return $this->parseExprValue(substr($expr, 1, -1));
            }
        }

        // Quoted string — only when the ENTIRE expression is a single quoted
        // token. A filter chain like 'now'|date:'Y-m-d' starts and ends with a
        // quote too, but must be parsed as a literal piped through filters, not
        // collapsed into one mangled literal.
        if (($expr[0] === '"' || $expr[0] === "'") && strlen($expr) >= 2) {
            $quote = $expr[0];
            $closeQuote = -1;
            for ($qi = 1, $ql = strlen($expr); $qi < $ql; $qi++) {
                if ($expr[$qi] === '\\') { $qi++; continue; }
                if ($expr[$qi] === $quote) { $closeQuote = $qi; break; }
            }
            if ($closeQuote === strlen($expr) - 1) {
                return new LiteralNode($this->exprSpan, stripcslashes(substr($expr, 1, -1)));
            }
        }

        // Boolean / null literals
        $lower = strtolower($expr);
        if ($lower === 'true') {
            return new LiteralNode($this->exprSpan, true);
        }
        if ($lower === 'false') {
            return new LiteralNode($this->exprSpan, false);
        }
        if ($lower === 'null' || $lower === 'none') {
            return new LiteralNode($this->exprSpan, null);
        }

        // Numeric literal
        if (is_numeric($expr)) {
            return new LiteralNode(
                $this->exprSpan,
                str_contains($expr, '.') ? (float)$expr : (int)$expr
            );
        }

        // Function call: funcname(arg1, arg2, ...)
        // Must come before dot-path check so "range(1, n)" is not treated as an identifier.
        if (preg_match('/^([a-zA-Z_]\w*)\s*\(/', $expr, $fcm)) {
            $nameLen    = strlen($fcm[1]);
            $parenStart = strpos($expr, '(', $nameLen);
            if ($parenStart !== false) {
                $parenEnd = $this->findMatchingParen($expr, $parenStart);
                if ($parenEnd === strlen($expr) - 1) {
                    $funcName = $fcm[1];
                    $argsStr  = trim(substr($expr, $parenStart + 1, $parenEnd - $parenStart - 1));
                    $argNodes = [];
                    if ($argsStr !== '') {
                        foreach ($this->parseCallArgList($argsStr) as $argExpr) {
                            $argNodes[] = $this->parseExprValue(trim($argExpr));
                        }
                    }
                    return new FunctionCallNode($this->exprSpan, $funcName, $argNodes);
                }
            }
        }

        // Postfix ++/-- on identifier or property access
        if (str_ends_with($expr, '++') || str_ends_with($expr, '--')) {
            $op = str_ends_with($expr, '++') ? 'postinc' : 'postdec';
            $base = substr($expr, 0, -2);
            if (preg_match('/^[a-zA-Z_][\w.]*$/', $base)) {
                return new UnaryOpNode($this->exprSpan, $op, $this->buildDotPath($base));
            }
        }

        // Dot-path variable (e.g. "user.profile.name")
        if (preg_match('/^[a-zA-Z_]\w*(?:\.[a-zA-Z_]\w*)*$/', $expr)) {
            return $this->buildDotPath($expr);
        }

        // Array or map literal: [element1, element2, ...] or
        // ['label' => 'Total', 'value' => '...'] (associative maps).
        if ($expr[0] === '[') {
            $close = $this->findMatchingBracket($expr, 0);
            if ($close === strlen($expr) - 1) {
                $inner = trim(substr($expr, 1, -1));
                $elements = [];
                $entries = [];
                $hasArrow = false;
                if ($inner !== '') {
                    foreach ($this->splitCommaTopLevel($inner) as $el) {
                        $pair = $this->splitTopLevelArrow($el);
                        if ($pair !== null) {
                            $hasArrow = true;
                            $entries[] = [
                                'key' => $this->parseExprValue(trim($pair[0])),
                                'value' => $this->parseExprValue(trim($pair[1])),
                            ];
                        } else {
                            $entries[] = [
                                'key' => new LiteralNode($this->exprSpan, count($entries)),
                                'value' => $this->parseExprValue(trim($el)),
                            ];
                            $elements[] = $this->parseExprValue(trim($el));
                        }
                    }
                }
                if ($hasArrow) {
                    return new MapNode($this->exprSpan, $entries);
                }
                return new ArrayNode($this->exprSpan, $elements);
            }
        }

        // Continuation after bracket access: rows[0].total, items[0].name.
        // The bracket branches below are anchored with `$`, so they match only
        // expressions that END with `]`; anything following the bracket used to
        // fall through to LiteralNode and be rendered as text.
        if (preg_match('/^[a-zA-Z_]\w*(?:\[[^\]]+\])+\..+$/', $expr)) {
            $chained = $this->buildAccessChain($expr);
            if ($chained !== null) {
                return $chained;
            }
        }

        // Bracket notation for computed property access: expr[key]
        // Must come before bare identifier check so "items[key]" is not treated as literal.
        if (preg_match('/^(.+)\[([^\]]+)\]$/', $expr, $bm)) {
            $baseNode = $this->parsePrimaryExpr($bm[1]);
            $keyNode = $this->parseExprValue(trim($bm[2]));
            return new PropertyAccessNode($this->exprSpan, $baseNode, $keyNode, true);
        }

        // Bracket notation for numeric-index access: expr[0]
        if (preg_match('/^(.+)\[(\d+)\]$/', $expr, $bnm)) {
            $baseNode = $this->parsePrimaryExpr($bnm[1]);
            return new PropertyAccessNode($this->exprSpan, $baseNode, (int)$bnm[2], true);
        }

        // Fallback: bare identifier
        if (preg_match('/^[a-zA-Z_]\w*$/', $expr)) {
            return new IdentifierNode($this->exprSpan, $expr);
        }

        // Filter chain: "base | filter1 | filter2" with a single pipe (not ||) at depth 0.
        // Handles sub-expressions like "items | count" in "items | count > 0".
        $pipePos = $this->findOuterSinglePipe($expr);
        if ($pipePos !== false) {
            $base = trim(substr($expr, 0, $pipePos));
            $filterStr = trim(substr($expr, $pipePos + 1));
            $filterParts = $this->splitByPipe($filterStr);
            $filters = array_map(fn($f) => $this->parseFilterSpec(trim($f)), $filterParts);
            $baseNode = $this->parsePrimaryExpr($base);
            return new ExpressionNode($this->exprSpan, $baseNode, new FilterChain($filters), false);
        }

        // Last resort: treat as string literal
        return new LiteralNode($this->exprSpan, $expr);
    }

    /**
     * Build an access chain from `base` followed by any mix of `.name` and `[key]`.
     * Returns null when the expression is not a pure access chain, so callers can
     * fall through to the other expression branches.
     */
    private function buildAccessChain(string $expr): ?AbstractNode
    {
        if (!preg_match('/^([a-zA-Z_]\w*)/', $expr, $m)) {
            return null;
        }

        $node = new IdentifierNode($this->exprSpan, $m[1]);
        $i = strlen($m[1]);
        $length = strlen($expr);

        while ($i < $length) {
            if ($expr[$i] === '.') {
                $i++;
                if (!preg_match('/^([a-zA-Z_]\w*)/', substr($expr, $i), $pm)) {
                    return null;
                }
                $node = new PropertyAccessNode($this->exprSpan, $node, $pm[1], false);
                $i += strlen($pm[1]);
                continue;
            }

            if ($expr[$i] === '[') {
                $close = $this->findMatchingBracket($expr, $i);
                if ($close === false) {
                    return null;
                }
                $inner = trim(substr($expr, $i + 1, $close - $i - 1));
                if ($inner === '') {
                    return null;
                }
                // Always an AST node: compilePropertyAccess() passes the key to
                // compileExpressionValue(), which rejects a raw scalar.
                $keyNode = $this->parseExprValue($inner);
                $node = new PropertyAccessNode($this->exprSpan, $node, $keyNode, true);
                $i = $close + 1;
                continue;
            }

            return null;
        }

        return $node;
    }

    /**
     * Build a PropertyAccessNode chain from "a.b.c".
     */
    private function buildDotPath(string $path): AbstractNode
    {
        $parts = explode('.', $path);
        $node = new IdentifierNode($this->exprSpan, $parts[0]);
        for ($i = 1, $c = count($parts); $i < $c; $i++) {
            $node = new PropertyAccessNode($this->exprSpan, $node, $parts[$i], false);
        }
        return $node;
    }

    /**
     * Parse "filterName" or "filterName:arg1,arg2" into a FilterNode.
     */
    private function parseFilterSpec(string $spec): FilterNode
    {
        $colonPos = strpos($spec, ':');
        if ($colonPos === false) {
            return new FilterNode($spec);
        }

        $name = substr($spec, 0, $colonPos);
        $argsStr = substr($spec, $colonPos + 1);
        $args = $this->splitFilterArgs($argsStr);

        // Normalize args: strip quotes, convert numbers, resolve variable paths
        $normalized = [];
        foreach ($args as $arg) {
            $arg = trim($arg);
            if ($arg === '') {
                continue;
            }
            if (preg_match('/^["\'](.*)["\']\s*$/', $arg, $m)) {
                // Quoted string literal → plain string (stays a scalar, not a node)
                $normalized[] = $m[1];
            } elseif (is_numeric($arg)) {
                // Numeric literal → scalar
                $normalized[] = str_contains($arg, '.') ? (float)$arg : (int)$arg;
            } elseif (preg_match('/^(\w+)\s*=\s*(.+)$/s', $arg, $named)) {
                $rawValue = trim($named[2]);
                if (preg_match('/^["\'](.*)["\']$/s', $rawValue, $quoted)) {
                    $normalized[$named[1]] = $quoted[1];
                } elseif (is_numeric($rawValue)) {
                    $normalized[$named[1]] = str_contains($rawValue, '.') ? (float)$rawValue : (int)$rawValue;
                } else {
                    $normalized[$named[1]] = $this->parsePrimaryExpr($rawValue);
                }
            } else {
                // Unquoted, non-numeric: parse as an expression so variable paths
                // (e.g. "entity.title", "user.name") become AbstractNode instances
                // that compileFilterChain() will compile to runtime $ctx->get() calls.
                $normalized[] = $this->parsePrimaryExpr($arg);
            }
        }

        return new FilterNode($name, $normalized);
    }

    /**
     * Split comma-separated function call arguments, respecting nested
     * parentheses, brackets, and quoted strings.
     *
     * "1, 2, 3"           → ['1', '2', '3']
     * "1, range(2, 3)"    → ['1', 'range(2, 3)']
     */
    private function parseCallArgList(string $str): array
    {
        $parts     = [];
        $cur       = '';
        $inSingle  = false;
        $inDouble  = false;
        $depth     = 0;

        for ($i = 0, $len = strlen($str); $i < $len; $i++) {
            $ch = $str[$i];
            if ($ch === '\\' && ($inSingle || $inDouble) && $i + 1 < $len) {
                $cur .= $ch . $str[++$i];
                continue;
            }
            if ($ch === "'" && !$inDouble) { $inSingle = !$inSingle; $cur .= $ch; continue; }
            if ($ch === '"' && !$inSingle) { $inDouble = !$inDouble; $cur .= $ch; continue; }
            if ($inSingle || $inDouble)    { $cur .= $ch; continue; }
            if ($ch === '(' || $ch === '[') { $depth++; $cur .= $ch; continue; }
            if ($ch === ')' || $ch === ']') { $depth--; $cur .= $ch; continue; }
            if ($ch === ',' && $depth === 0) {
                $parts[] = trim($cur);
                $cur     = '';
                continue;
            }
            $cur .= $ch;
        }
        if (($trimmed = trim($cur)) !== '') {
            $parts[] = $trimmed;
        }
        return $parts;
    }

    /**
     * Split filter arguments by comma, respecting quotes.
     */
    private function splitFilterArgs(string $str): array
    {
        $parts = [];
        $current = '';
        $inSingle = false;
        $inDouble = false;

        for ($i = 0, $len = strlen($str); $i < $len; $i++) {
            $ch = $str[$i];
            if ($ch === '\\' && ($inSingle || $inDouble) && $i + 1 < $len) {
                $current .= $ch . $str[$i + 1];
                $i++;
                continue;
            }
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
                $current .= $ch;
                continue;
            }
            if ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
                $current .= $ch;
                continue;
            }
            if ($ch === ',' && !$inSingle && !$inDouble) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        if ($current !== '') {
            $parts[] = $current;
        }
        return $parts;
    }

    // ── Inline object parsing ───────────────────────────────────

    /**
     * Parse "key: value, key2: value2" into an associative array of strings.
     */
    private function parseInlineObject(string $str): array
    {
        $result = [];
        $previous = $this->exprSpan;
        $this->exprSpan = $this->span($this->tagStart);
        try {
            $pairs = $this->splitFilterArgs($str); // reuse comma splitting
            foreach ($pairs as $pair) {
                $colonPos = strpos($pair, ':');
                if ($colonPos !== false) {
                    $key = trim(substr($pair, 0, $colonPos));
                    $val = trim(substr($pair, $colonPos + 1));
                    // Parse value as DiSyL expression (supports literals, variables, filters, etc.)
                    $result[$key] = $this->parseExprValue($val);
                }
            }
        } finally {
            $this->exprSpan = $previous;
        }
        return $result;
    }

    // ── Helpers ─────────────────────────────────────────────────

    /**
     * Read the content between { and the matching }.
     * Handles nested braces and quoted strings.
     * Advances $this->pos past the closing }.
     *
     * @return string|null Content between braces, or null on failure.
     */
    private function readTagContent(): ?string
    {
        if ($this->pos >= $this->len || $this->source[$this->pos] !== '{') {
            return null;
        }

        $this->pos++; // skip {
        $start = $this->pos;
        $depth = 1;
        $inSingle = false;
        $inDouble = false;

        while ($this->pos < $this->len && $depth > 0) {
            $ch = $this->source[$this->pos];

            if ($ch === '\\' && ($inSingle || $inDouble)) {
                $this->pos = min($this->pos + 2, $this->len);
                continue;
            }
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
            } elseif (!$inSingle && !$inDouble) {
                if ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                }
            }

            if ($depth > 0) {
                $this->pos++;
            }
        }

        if ($depth !== 0) {
            // A malformed quote/tag must not consume the remainder of source.
            $this->pos = $start - 1;
            return null;
        }

        $content = substr($this->source, $start, $this->pos - $start);
        $this->tagContentStart = $start;
        $this->pos++; // skip closing }
        return $content;
    }

    /**
     * Consume an exact string at current position.
     */
    private function consumeExact(string $str): bool
    {
        // `{else }` with whitespace before `}` is equivalent to `{else}`.
        if ($str === '{else}' && preg_match('/\{else\s*\}/A', $this->source, $m, 0, $this->pos) === 1) {
            $this->pos += strlen($m[0]);
            return true;
        }
        if ($this->lookingAt($str)) {
            $this->pos += strlen($str);
            return true;
        }
        return false;
    }

    /**
     * Check if source at current position matches $str.
     */
    private function lookingAt(string $str): bool
    {
        // `{else }` with whitespace before `}` is equivalent to `{else}`.
        if ($str === '{else}' && preg_match('/\{else\s*\}/A', $this->source, $m, 0, $this->pos) === 1) {
            return true;
        }
        return substr_compare($this->source, $str, $this->pos, strlen($str)) === 0;
    }

    /**
     * Split an expression string by | (pipe) at depth 0, outside quotes.
     *
     * @return string[]
     */
    /**
     * Find the position of the first single pipe (|) at depth 0, outside quotes.
     * Returns false if none exists or if the only pipes are double-pipes (||).
     */
    private function findOuterSinglePipe(string $expr): int|false
    {
        $len = strlen($expr);
        $inSingle = false; $inDouble = false; $depth = 0;
        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($ch === '\\' && ($inSingle || $inDouble) && $i + 1 < $len) { $i++; continue; }
            if ($ch === "'" && !$inDouble) { $inSingle = !$inSingle; continue; }
            if ($ch === '"' && !$inSingle) { $inDouble = !$inDouble; continue; }
            if ($inSingle || $inDouble) continue;
            if ($ch === '(') { $depth++; continue; }
            if ($ch === ')') { $depth--; continue; }
            if ($depth === 0 && $ch === '|') {
                $prev = $i > 0 ? $expr[$i - 1] : '';
                $next = $i + 1 < $len ? $expr[$i + 1] : '';
                if ($prev !== '|' && $next !== '|') {
                    return $i;
                }
            }
        }
        return false;
    }

    private function splitByPipe(string $expr): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $inSingle = false;
        $inDouble = false;

        for ($i = 0, $len = strlen($expr); $i < $len; $i++) {
            $ch = $expr[$i];

            if ($ch === '\\' && ($inSingle || $inDouble) && $i + 1 < $len) {
                $current .= $ch . $expr[$i + 1];
                $i++;
                continue;
            }
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
                $current .= $ch;
                continue;
            }
            if ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
                $current .= $ch;
                continue;
            }

            if (!$inSingle && !$inDouble) {
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')') {
                    $depth--;
                }

                if ($ch === '|' && $depth === 0) {
                    // Skip || (double-pipe used as logical-OR operator)
                    if ($i + 1 < $len && $expr[$i + 1] === '|') {
                        $current .= '||';
                        $i++; // consume both chars
                        continue;
                    }
                    $parts[] = $current;
                    $current = '';
                    continue;
                }
            }

            $current .= $ch;
        }
        if ($current !== '') {
            $parts[] = $current;
        }
        return $parts;
    }

    /**
     * Find the last occurrence of any operator in $ops within $expr,
     * outside quotes and parentheses.
     *
     * @param bool $checkBinaryContext  When true (for +/-), only match
     *                                  when preceded by a value-like character.
     * @return array{0: string, 1: string, 2: string}|false  [op, left, right]
     */
    private function findLastBinaryOp(string $expr, array $ops, bool $checkBinaryContext = false, bool $preferFirst = false): array|false
    {
        // Sort by length descending to prefer longer matches
        usort($ops, fn($a, $b) => strlen($b) - strlen($a));

        $best = false;
        $bestPos = -1;
        $inSingle = false;
        $inDouble = false;
        $parenDepth = 0;
        $bracketDepth = 0;
        $len = strlen($expr);

        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];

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
            if ($inSingle || $inDouble) {
                continue;
            }
            if ($ch === '(') {
                $parenDepth++;
                continue;
            }
            if ($ch === ')') {
                $parenDepth--;
                continue;
            }
            if ($ch === '[' || $ch === '{') {
                $bracketDepth++;
                continue;
            }
            if ($ch === ']' || $ch === '}') {
                if ($bracketDepth > 0) {
                    $bracketDepth--;
                }
                continue;
            }
            if ($parenDepth > 0 || $bracketDepth > 0) {
                continue;
            }

            foreach ($ops as $op) {
                $opLen = strlen($op);
                if ($i + $opLen > $len) {
                    continue;
                }
                if (substr($expr, $i, $opLen) !== $op) {
                    continue;
                }
                // A single multiplication token must not consume either half
                // of the power operator.
                if ($op === '*' && (($expr[$i - 1] ?? '') === '*' || ($expr[$i + 1] ?? '') === '*')) {
                    continue;
                }
                // `<` / `>` must not consume either half of a shift operator
                // (`<<`, `>>`); parseBitwiseExpr handles the shift.
                if (($op === '<' || $op === '>') && (($expr[$i - 1] ?? '') === $op || ($expr[$i + 1] ?? '') === $op)) {
                    continue;
                }
                // `=>` is a map/arrow token, never a `>` comparison.
                if ($op === '>' && $i > 0 && $expr[$i - 1] === '=') {
                    continue;
                }
                // A single `&` must not consume either half of `&&`.
                if ($op === '&' && (($expr[$i - 1] ?? '') === '&' || ($expr[$i + 1] ?? '') === '&')) {
                    continue;
                }

                // For +/- as binary: preceding non-space char must be value-like
                if ($checkBinaryContext) {
                    $prev = $this->lastNonSpaceChar($expr, $i);
                    if ($prev === false) {
                        continue;
                    }
                    if (!ctype_alnum($prev) && $prev !== ')' && $prev !== "'" && $prev !== '"' && $prev !== '_' && $prev !== '.') {
                        continue;
                    }
                }

                if ($best === false || (!$preferFirst && $i >= $bestPos)) {
                    // When a longer operator (e.g. !==) matched earlier, skip
                    // the shorter operator (e.g. ==) embedded within its span.
                    if ($best !== false && $i < $bestPos + strlen($best[0])) {
                        break; // inside current best match — skip
                    }
                    $bestPos = $i;
                    $best = [
                        $op,
                        substr($expr, 0, $i),
                        substr($expr, $i + $opLen),
                    ];
                }
                break; // take first (longest) match at this position
            }
        }

        return $best;
    }

    /**
     * Find first unquoted occurrence of $char in $str starting at $start.
     */
    private function findUnquotedChar(string $str, string $char, int $start = 0): int|false
    {
        $inSingle = false;
        $inDouble = false;
        $depth = 0;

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
            if (!$inSingle && !$inDouble) {
                if ($ch === '(' || $ch === '[' || $ch === '{') {
                    $depth++;
                    continue;
                }
                if ($ch === ')' || $ch === ']' || $ch === '}') {
                    if ($depth > 0) {
                        $depth--;
                    }
                    continue;
                }
                if ($ch === $char && $depth === 0) {
                    // The question mark in nullsafe access is not ternary.
                    if ($char === '?' && substr($str, $i, 3) === '?->') {
                        $i += 2;
                        continue;
                    }
                    if ($char === '?' && substr($str, $i, 2) === '??') {
                        continue;
                    }
                    return $i;
                }
            }
        }

        return false;
    }

    /**
     * Find the unquoted colon that separates true/false branches of a ternary.
     * Skips colons that are filter argument separators (preceded by a word char)
     * to avoid matching filter specs like |default:'val' instead of the ternary :.
     */
    private function findTernaryColon(string $str, int $start = 0): int|false
    {
        $inSingle = false;
        $inDouble = false;
        $depth = 0;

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
            if (!$inSingle && !$inDouble) {
                if ($ch === '(' || $ch === '[' || $ch === '{') {
                    $depth++;
                    continue;
                }
                if ($ch === ')' || $ch === ']' || $ch === '}') {
                    if ($depth > 0) {
                        $depth--;
                    }
                    continue;
                }
                if ($ch === ':' && $depth === 0) {
                    // Skip : that is a filter arg separator (preceded by word char)
                    if ($i > 0 && preg_match('/[a-zA-Z0-9_]/', $str[$i - 1])) {
                        continue;
                    }
                    return $i;
                }
            }
        }
        return false;
    }

    /**
     * Find the position of the matching closing parenthesis.
     */
    private function findMatchingParen(string $str, int $openPos): int
    {
        $depth = 0;
        for ($i = $openPos, $len = strlen($str); $i < $len; $i++) {
            if ($str[$i] === '(') {
                $depth++;
            } elseif ($str[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return -1;
    }

    /**
     * Find the position of the matching closing bracket.
     */
    private function findMatchingBracket(string $str, int $openPos): int
    {
        $depth = 0;
        for ($i = $openPos, $len = strlen($str); $i < $len; $i++) {
            if ($str[$i] === '[') {
                $depth++;
            } elseif ($str[$i] === ']') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return -1;
    }

    /**
     * Return the last non-whitespace character before position $before,
     * or false if there is none.
     */
    private function lastNonSpaceChar(string $str, int $before): string|false
    {
        for ($i = $before - 1; $i >= 0; $i--) {
            if (!ctype_space($str[$i])) {
                return $str[$i];
            }
        }
        return false;
    }

    /**
     * Build a source span for a node. Offsets are byte offsets into the
     * template source; `end` is exclusive.
     *
     * @return array{start:int,end:int}
     */
    private function span(int $start, ?int $end = null): array
    {
        return [
            'start' => $start + $this->baseOffset,
            'end' => ($end ?? $this->pos) + $this->baseOffset,
        ];
    }

    /**
     * Locate $expr in the source at or after $from and return its span.
     * Falls back to the enclosing range when the text cannot be located.
     *
     * @return array{start:int,end:int}
     */
    private function spanOfExpression(string $expr, int $from): array
    {
        if ($expr === '') {
            return $this->span($from);
        }
        $at = strpos($this->source, $expr, $from);
        if ($at === false) {
            return $this->span($from);
        }
        return [
            'start' => $at + $this->baseOffset,
            'end' => $at + strlen($expr) + $this->baseOffset,
        ];
    }

    /**
     * Parse an expression string in the context of the tag currently being
     * parsed, giving the resulting subtree the expression's source span.
     *
     * @param int|null $searchFrom Absolute source offset to search from. Callers
     *                             pass the offset just after the tag keyword so
     *                             `{if i}` cannot match the `i` inside `if`, and
     *                             so the span does not depend on $this->tagStart
     *                             surviving a nested parseChildren() call.
     */
    private function parseTagExpr(string $expr, ?int $searchFrom = null): AbstractNode
    {
        $previous = $this->exprSpan;
        $this->exprSpan = $this->spanOfExpression(trim($expr), $searchFrom ?? $this->tagContentStart);
        try {
            return $this->parseExprValue($expr);
        } finally {
            $this->exprSpan = $previous;
        }
    }

    /**
     * Fallback: emit the original tag text as a TextNode when a tag
     * cannot be parsed.
     */
    private function makeTextFallback(string $text): TextNode
    {
        return new TextNode($this->span($this->pos), $text);
    }
}
