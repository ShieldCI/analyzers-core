<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Helper utilities for code analysis.
 */
class CodeHelper
{
    /**
     * PHP's magic methods, lowercased; see isValidMethodName().
     */
    private const MAGIC_METHODS = [
        '__construct', '__destruct', '__call', '__callstatic', '__get', '__set', '__isset',
        '__unset', '__sleep', '__wakeup', '__serialize', '__unserialize', '__tostring',
        '__invoke', '__set_state', '__clone', '__debuginfo',
    ];

    /**
     * Normalized length up to which calculateSimilarity() compares characters; see there.
     */
    private const SIMILARITY_CHARACTER_CAP = 4096;

    /**
     * Statement pairs calculateSimilarity() compares in order at most; see there.
     */
    private const SIMILARITY_STATEMENT_PAIR_BUDGET = 1_000_000;

    /**
     * Calculate cyclomatic complexity of code: 1, plus one per decision point.
     *
     * Counts on the code's PHP tokens, so a comment, a string or inline HTML adds nothing.
     * A decision point is:
     *  - `if`, `elseif` (the `if` of `else if`), `while` (of `do`-`while` too), `for`,
     *    `foreach`, `catch`;
     *  - a switch `case` (an enum's `case` declares a member and is not one; `default` is not);
     *  - a match arm other than `default`, once however many conditions it lists, as `case`;
     *  - `&&`, `||`, `and`, `or` (`xor` evaluates both sides and is not), `??` and `??=`;
     *  - a ternary `?`, the short `?:` included. The `?` of a nullable type (`?int $a`,
     *    `): ?int`) and of `?->` is not.
     * A keyword used as a name (`->for(`, `Foo::match()`, `function if()`, `const CASE`, the
     * named argument `for:`) is not a decision point.
     *
     * Accepts a fragment without an opening tag; see tokenizeAsPhp(). A leading UTF-8 byte
     * order mark is dropped first, and so is a `#!` line followed by an open tag or markup (as
     * isFileOrTemplate() reads a start), as in an executable script; a `#!` line before code
     * without a tag stays a comment. Reads the
     * tokens once.
     */
    public static function calculateComplexity(string $code): int
    {
        $code = (string) preg_replace('/^(?:\xEF\xBB\xBF)?(?:#![^\n]*\n(?=\s*<(?:\?|[a-zA-Z!\/])))?/', '', $code);

        // Literal text in an interpolated string, heredoc, nowdoc or backtick command is dropped
        // with inline HTML: a piece of it can read `?` or `)`, and is() compares text.
        $tokens = array_values(array_filter(
            self::tokenizeAsPhp($code),
            static fn (\PhpToken $token): bool => ! $token->isIgnorable() && ! $token->is([T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE])
        ));

        $complexity = 1; // Base complexity

        // One entry per open bracket (`(`, `[`, `#[`, `{`, `{$`, `${`): 'enum' or 'match' for the
        // body of either, 'attribute' for `#[`, 'other' for the rest. $armDefault is, per open match body,
        // whether its current arm is `default`, or null between an arm's `=>` and its `,`.
        // $owner maps a bracket depth to the construct whose body the next `{` there opens.
        $stack = [];
        $armDefault = [];
        $owner = [];
        $afterAttribute = false; // whether the token just read closed an attribute group

        foreach ($tokens as $i => $token) {
            $depth = count($stack);
            $prevClosedAttribute = $afterAttribute;
            $afterAttribute = false;
            $inMatch = $depth > 0 && $stack[$depth - 1] === 'match';

            if ($inMatch && ! array_key_exists($depth, $armDefault)) {
                // The first token of an arm: its conditions run up to its `=>`.
                $armDefault[$depth] = $token->is(T_DEFAULT);
            }

            if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                // A `{` opens the body of an enum or match declared at this depth; `{$` in a
                // string (T_CURLY_OPEN) has the same text but a different id.
                $opensBody = $token->id === ord('{');
                $stack[] = $opensBody ? ($owner[$depth] ?? 'other') : ($token->is(T_ATTRIBUTE) ? 'attribute' : 'other');

                if ($opensBody) {
                    unset($owner[$depth]);
                }

                continue;
            }

            if ($token->is([')', ']', '}'])) {
                $afterAttribute = array_pop($stack) === 'attribute';
                unset($armDefault[$depth], $owner[$depth]);

                continue;
            }

            if ($inMatch && $token->is([T_DOUBLE_ARROW, ','])) {
                $default = $armDefault[$depth];

                if ($token->text === ',' && $default === null) {
                    unset($armDefault[$depth]);
                } elseif ($token->text === '=>' && $default !== null) {
                    $complexity += $default ? 0 : 1;
                    $armDefault[$depth] = null;
                }

                continue;
            }

            if ($token->text === '?') {
                $complexity += $prevClosedAttribute || self::isMisreadOpenTag($tokens, $i) || self::isNullableTypeMark($tokens, $i) ? 0 : 1;

                continue;
            }

            if (self::isKeywordUsedAsName($tokens, $i)) {
                continue;
            }

            if ($token->is([T_ENUM, T_MATCH])) {
                $owner[$depth] = $token->is(T_ENUM) ? 'enum' : 'match';

                continue;
            }

            if ($token->is(T_CASE)) {
                $complexity += $depth > 0 && $stack[$depth - 1] === 'enum' ? 0 : 1;

                continue;
            }

            $complexity += $token->is([
                T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_CATCH,
                T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR,
                T_COALESCE, T_COALESCE_EQUAL,
            ]) ? 1 : 0;
        }

        return $complexity;
    }

    /**
     * Whether the `?` at $i is part of an open tag read as code: a fragment is lexed after a
     * `<?php ` put in front, so a tag after leading text (`Title <?php`, `Title <?=`) comes out
     * as `<`, `?` and then `php` or `=`. No ternary has a `<` right before its `?`.
     *
     * @param  array<int, \PhpToken>  $tokens  Significant tokens only
     */
    private static function isMisreadOpenTag(array $tokens, int $i): bool
    {
        $next = $tokens[$i + 1] ?? null;

        return ($tokens[$i - 1] ?? null)?->text === '<'
            && $next !== null
            && ($next->text === '=' || ($next->is(T_STRING) && strtolower($next->text) === 'php'));
    }

    /**
     * Whether the `?` at $i marks a nullable type rather than a ternary: it follows `(`, `,`,
     * the `:` of a return type, `const` or a visibility, `readonly` or `var` modifier, none of
     * which can come before a ternary unless it names a constant or property
     * (`Modifiers::PUBLIC ? 1 : 2`), or it is followed by a type name and then a variable or
     * `...`, two operands no ternary can have side by side (`static ?int $a`), or by `&`, an
     * optional `...` and the variable of a parameter (`private(set) ?int &$x)`; PHP before 8.4
     * lexes that visibility as `private ( set )`), see endsAsParameter(). The caller
     * handles a `?` after an attribute group, whose `]` could otherwise close an array index.
     *
     * @param  array<int, \PhpToken>  $tokens  Significant tokens only
     */
    private static function isNullableTypeMark(array $tokens, int $i): bool
    {
        $prev = $tokens[$i - 1] ?? null;
        $member = ($tokens[$i - 2] ?? null)?->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true;

        if ($prev !== null && ! $member && $prev->is(['(', ',', ':', T_CONST, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY, T_VAR])) {
            return true;
        }

        $type = $tokens[$i + 1] ?? null;
        $after = $tokens[$i + 2] ?? null;

        if ($type === null || $after === null
            || ! $type->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC])) {
            return false;
        }

        if ($after->text !== '&') {
            return $after->is([T_VARIABLE, T_ELLIPSIS]);
        }

        // By reference (`private(set) ?int &$x`): up to the variable this reads like the
        // ternary `$c ? FOO &$b : 2`; what follows the variable decides.
        $k = $i + 3 + (($tokens[$i + 3] ?? null)?->is(T_ELLIPSIS) === true ? 1 : 0);

        return ($tokens[$k] ?? null)?->is(T_VARIABLE) === true && self::endsAsParameter($tokens, $k + 1);
    }

    /**
     * Whether the tokens from $k on, after `? Type &$var`, continue a parameter rather than
     * a ternary's middle operand: a property hook's `{` straight after the variable, or a `,`
     * or closing bracket at this depth, or the end of the input, before any `:` that a `?` of
     * its own (a ternary in a default value) does not claim. That `:` means a ternary
     * (`$c ? FOO &$b = 1 : 2`).
     *
     * @param  array<int, \PhpToken>  $tokens  Significant tokens only
     */
    private static function endsAsParameter(array $tokens, int $k): bool
    {
        if (($tokens[$k] ?? null)?->text === '{') {
            return true;
        }

        $count = count($tokens);
        $depth = 0;
        $unclaimed = 0;

        for (; $k < $count; $k++) {
            $token = $tokens[$k];

            if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $depth++;
            } elseif ($token->is([')', ']', '}'])) {
                if ($depth === 0) {
                    return true;
                }

                $depth--;
            } elseif ($depth === 0 && $token->text === ',') {
                return true;
            } elseif ($depth === 0 && $token->text === '?') {
                $unclaimed++;
            } elseif ($depth === 0 && $token->text === ':') {
                if ($unclaimed === 0) {
                    return false;
                }

                $unclaimed--;
            }
        }

        return true;
    }

    /**
     * Whether the keyword at $i is used as a name: after `->`, `?->` or `::`, declared by
     * `function` (`&` allowed between) or `const`, a named argument's label (`f(for: 1)`), a
     * constant or backed enum case given a value (`OR = 'or'`, typed or in a list), a pure enum
     * case (`case MATCH;`, while `case match (...)` in a switch stays a match), or either side
     * of a trait alias's `as`, a modifier allowed between (`T::x as final for`, `if as y`).
     *
     * @param  array<int, \PhpToken>  $tokens  Significant tokens only
     */
    private static function isKeywordUsedAsName(array $tokens, int $i): bool
    {
        $prev = $tokens[$i - 1] ?? null;
        $next = $tokens[$i + 1] ?? null;

        if ($next !== null && ($next->is(['=', T_AS]) || ($next->text === ';' && $prev?->is(T_CASE) === true))) {
            return true;
        }

        if ($prev === null) {
            return false;
        }

        if ($prev->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_AS])) {
            return true;
        }

        if ($prev->text === '&') {
            return ($tokens[$i - 2] ?? null)?->is(T_FUNCTION) === true;
        }

        if ($prev->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_FINAL])) {
            return ($tokens[$i - 2] ?? null)?->is(T_AS) === true;
        }

        return $prev->is(['(', ',']) && $next?->text === ':';
    }

    /**
     * Check if code contains dangerous functions.
     *
     * @return array<string>
     */
    public static function findDangerousFunctions(string $code): array
    {
        $dangerous = [
            'eval', 'exec', 'system', 'passthru', 'shell_exec',
            'assert', 'create_function', 'unserialize',
            'file_get_contents', 'file_put_contents', 'fopen',
            'curl_exec', 'popen', 'proc_open',
        ];

        $found = [];

        foreach ($dangerous as $function) {
            $pattern = '/\b' . preg_quote($function, '/') . '\s*\(/i';
            if (preg_match($pattern, $code)) {
                $found[] = $function;
            }
        }

        return $found;
    }

    /**
     * Check if string is potentially a SQL query.
     */
    public static function looksLikeSql(string $string): bool
    {
        $sqlKeywords = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'FROM', 'WHERE', 'JOIN'];

        $upperString = strtoupper($string);

        foreach ($sqlKeywords as $keyword) {
            if (str_contains($upperString, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract the namespace a file declares, or null when it declares none.
     *
     * A regex over the code, unlike FileParser::extractNamespaceFromSource(), which reads the
     * tokenized source. Requiring namespace-legal characters is what keeps this one correct
     * on a line like `// change namespace to Foo;`: it skips the comment and finds the real
     * declaration further down, where a looser `[^;]+` pattern would yield "to Foo". Do not
     * loosen it. A comment shaped exactly like a declaration (`// namespace Foo;`) still
     * matches here, as does one inside a string, and the braced `namespace App { }` form is
     * missed; FileParser::extractNamespaceFromSource() handles all three, and also takes code,
     * so a caller that already has the file contents in hand can use it without a second read.
     */
    public static function extractNamespace(string $code): ?string
    {
        if (preg_match('/namespace\s+([a-zA-Z0-9_\\\\]+)\s*;/', $code, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Extract string literals from code.
     *
     * @return array<string>
     */
    public static function extractStringLiterals(string $code): array
    {
        $strings = [];

        // Single quoted strings
        preg_match_all("/'([^'\\\\]*(?:\\\\.[^'\\\\]*)*)'/", $code, $matches);
        $strings = array_merge($strings, $matches[1]);

        // Double quoted strings
        preg_match_all('/"([^"\\\\]*(?:\\\\.[^"\\\\]*)*)"/', $code, $matches);
        $strings = array_merge($strings, $matches[1]);

        return $strings;
    }

    /**
     * Check if variable name follows naming convention.
     */
    public static function isValidVariableName(string $name, string $convention = 'camelCase'): bool
    {
        return match ($convention) {
            'camelCase' => (bool) preg_match('/^[a-z][a-zA-Z0-9]*\z/', $name),
            'snake_case' => (bool) preg_match('/^[a-z][a-z0-9_]*\z/', $name),
            'PascalCase' => (bool) preg_match('/^[A-Z][a-zA-Z0-9]*\z/', $name),
            default => false,
        };
    }

    /**
     * Check if class name follows naming convention (PascalCase).
     */
    public static function isValidClassName(string $name): bool
    {
        return (bool) preg_match('/^[A-Z][a-zA-Z0-9]*\z/', $name);
    }

    /**
     * Check if method name follows naming convention (camelCase).
     *
     * PHP's magic methods (`__construct`, `__toString`, `__set_state`, ...) are accepted as
     * well, compared case-insensitively as PHP compares method names; any other name starting
     * with `__` is held to the camelCase rule and so fails it.
     */
    public static function isValidMethodName(string $name): bool
    {
        if (in_array(strtolower($name), self::MAGIC_METHODS, true)) {
            return true;
        }

        return (bool) preg_match('/^[a-z][a-zA-Z0-9]*\z/', $name);
    }

    /**
     * Calculate code similarity, 0 to 100, from the edit distance between the two normalized
     * codes (see normalizeCode()): (1 - distance / longer length) * 100, rounded to 2 places.
     * Codes that normalize to the same string, two empty inputs among them, are 100.0.
     *
     * The distance is levenshtein() over characters whenever the two differ only within a
     * span of at most SIMILARITY_CHARACTER_CAP (4096) bytes: the characters they share at the
     * start and at the end are set aside, which leaves the distance unchanged, and the
     * differing middles are compared. That is every input of up to 4096 bytes, and a large file
     * with a local change, whatever its shape (one long array, plain HTML). levenshtein()'s
     * time grows with the product of the two lengths: about 12 ms at the cap, unloaded,
     * against about 0.3 s at 20 KB; the cap leaves room for a loaded machine to stay well
     * under 50 ms.
     *
     * When the middles are longer, it compares statements instead: the normalized code is cut
     * after each `;`, `{` and `}`, each piece trimmed and empty ones dropped, and the distance
     * is the number of statements inserted, deleted or substituted, over the longer statement
     * count. The normalized code does not depend on line breaks or indentation, so neither
     * does this. A statement that changes by one character counts as a whole miss, so a
     * score can drop where the differing span grows past the cap, and an input that is one
     * long statement scores 0.0 there. See statementEditDistance() for how the work stays
     * bounded.
     */
    public static function calculateSimilarity(string $code1, string $code2): float
    {
        $code1 = self::normalizeCode($code1);
        $code2 = self::normalizeCode($code2);

        if ($code1 === $code2) {
            return 100.0;
        }

        // The edit distance is the same without the characters the two share at the start and
        // at the end, so only the differing middles need to fit under the cap.
        $prefix = strspn($code1 ^ $code2, "\0");
        $rest1 = substr($code1, $prefix);
        $rest2 = substr($code2, $prefix);
        $suffix = strspn(strrev($rest1) ^ strrev($rest2), "\0");
        $middle1 = substr($rest1, 0, strlen($rest1) - $suffix);
        $middle2 = substr($rest2, 0, strlen($rest2) - $suffix);

        $maxLength = max(strlen($code1), strlen($code2));
        if (max(strlen($middle1), strlen($middle2)) <= self::SIMILARITY_CHARACTER_CAP) {
            return round((1 - (levenshtein($middle1, $middle2) / $maxLength)) * 100, 2);
        }

        $statements1 = self::statements($code1);
        $statements2 = self::statements($code2);

        // Above the cap, an input is non-empty normalized code, so this is at least 1.
        $maxStatements = max(count($statements1), count($statements2));

        return round((1 - (self::statementEditDistance($statements1, $statements2) / $maxStatements)) * 100, 2);
    }

    /**
     * Normalized code cut after each `;`, `{` and `}`, each piece trimmed, empty ones dropped.
     *
     * @return list<string>
     */
    private static function statements(string $normalized): array
    {
        $statements = [];
        foreach (preg_split('/(?<=[;{}])/', $normalized) ?: [] as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $statements[] = $statement;
            }
        }

        return $statements;
    }

    /**
     * Edit distance between two lists of statements, counting one inserted, deleted or
     * substituted as 1.
     *
     * Each distinct statement is mapped to an integer, and the statements the two lists share
     * at the start and at the end are set aside, as they add nothing. When what remains is at
     * most SIMILARITY_STATEMENT_PAIR_BUDGET (1,000,000) pairs, as 1000 against 1000, the
     * distance is the exact one, from the usual dynamic programme over those pairs: about 50 ms
     * at the budget on a loaded machine, and 250 ms at twice the budget under heavier load,
     * which is why it is not higher. Beyond it, the order is no longer compared: the distance
     * is the longer remaining count less the statements the two have in common, counted as a
     * multiset. That is never more than the exact distance, equals it when the statements that
     * differ were changed in place, and reads statements that only moved as unchanged.
     *
     * @param  list<string>  $statements1
     * @param  list<string>  $statements2
     */
    private static function statementEditDistance(array $statements1, array $statements2): int
    {
        $ids = [];
        $a = [];
        foreach ($statements1 as $statement) {
            $a[] = $ids[$statement] ??= count($ids);
        }
        $b = [];
        foreach ($statements2 as $statement) {
            $b[] = $ids[$statement] ??= count($ids);
        }

        $start = 0;
        $end1 = count($a);
        $end2 = count($b);
        while ($start < $end1 && $start < $end2 && $a[$start] === $b[$start]) {
            $start++;
        }
        while ($end1 > $start && $end2 > $start && $a[$end1 - 1] === $b[$end2 - 1]) {
            $end1--;
            $end2--;
        }

        $a = array_slice($a, $start, $end1 - $start);
        $b = array_slice($b, $start, $end2 - $start);
        $n = count($a);
        $m = count($b);

        if ($n * $m > self::SIMILARITY_STATEMENT_PAIR_BUDGET) {
            $counts = array_count_values($b);
            $common = 0;
            foreach (array_count_values($a) as $id => $count) {
                $common += min($count, $counts[$id] ?? 0);
            }

            return max($n, $m) - $common;
        }

        $previous = range(0, $m);
        for ($i = 1; $i <= $n; $i++) {
            $current = [$i];
            $statement = $a[$i - 1];
            for ($j = 1; $j <= $m; $j++) {
                $current[$j] = min(
                    $previous[$j - 1] + ($statement === $b[$j - 1] ? 0 : 1),
                    $previous[$j] + 1,
                    $current[$j - 1] + 1,
                );
            }
            $previous = $current;
        }

        return $previous[$m];
    }

    /**
     * Normalize code for comparison: comments removed, whitespace runs collapsed to one space.
     *
     * Comments are removed by the tokenizer (FileParser::stripAllComments()), so `//` or `/*`
     * inside a string literal, as in `"http://a.b"`, is kept along with the code after it.
     * Accepts a fragment without an opening tag; see stripAsPhp().
     */
    public static function normalizeCode(string $code): string
    {
        $code = self::stripAsPhp($code, FileParser::stripAllComments(...));

        // Remove extra whitespace
        $code = preg_replace('/\s+/', ' ', $code) ?? $code;

        return trim($code);
    }

    /**
     * Count TODO/FIXME comments.
     */
    public static function countTodoComments(string $code): int
    {
        return (int) preg_match_all('/@?(TODO|FIXME|HACK|XXX|NOTE)/i', $code);
    }

    /**
     * Extract PHPDoc comments.
     *
     * @return array<string>
     */
    public static function extractPhpDocComments(string $code): array
    {
        preg_match_all('/\/\*\*(.*?)\*\//s', $code, $matches);

        return $matches[0];
    }

    /**
     * Check if code has proper PHPDoc: a doc comment followed by the element. A doc comment is
     * what the lexer reads as one (T_DOC_COMMENT): `/**` then whitespace, so neither the empty
     * `/**` + `*` + `/` nor `/**Doc` + `*` + `/` counts, nor one inside a string or comment.
     *
     * Between the doc comment and the element, whitespace, line and block comments and attribute
     * groups (`#[\Override]`, `#[Route('/x', methods: ['GET'])]`) are skipped, as PHP does when
     * it attaches the doc. Then, with keywords matched case-insensitively as PHP matches them:
     *  - 'class': any of `final`, `abstract`, `readonly`, then `class`, `interface`, `trait` or
     *    `enum` (every class-like counts as a class here) and its name;
     *  - 'method': any of visibility, `static`, `abstract`, `final`, `readonly`, then `function`,
     *    an optional `&`, and a name (a semi-reserved word such as `list` included);
     *  - 'property': any of visibility (including PHP 8.4 asymmetric `private(set)`), `static`,
     *    `readonly`, `var`, `final`, `abstract`, then an optional type made of names, `array`,
     *    `callable`, `static`, `?`, `|`, `&` and DNF parentheses (`?int`, `\Foo\Bar`,
     *    `(A&B)|null`), then the `$name`. A keyword (`return $x`) or a cast (`(int) $y`) is not
     *    a type;
     *  - any other type: any doc comment at all.
     *
     * Reads the tokens once. Input is PHP code unless it is a file or template; see isFileOrTemplate().
     */
    public static function hasPhpDoc(string $code, string $elementType = 'method'): bool
    {
        $tokens = self::tokenizeAsPhp($code);
        $count = count($tokens);
        $i = 0;

        while ($i < $count) {
            if ($tokens[$i]->id !== T_DOC_COMMENT) {
                $i++;

                continue;
            }

            $j = self::skipToDeclaration($tokens, $i + 1);

            $documented = match ($elementType) {
                'class' => self::isClassLikeAt($tokens, $j),
                'method' => self::isMethodAt($tokens, $j),
                'property' => self::isPropertyAt($tokens, $j),
                default => true,
            };

            if ($documented) {
                return true;
            }

            // A doc comment inside a skipped attribute documents nothing; resuming after the
            // skipped run keeps the scan to one pass.
            $i = $j;
        }

        return false;
    }

    /**
     * @return array<int, \PhpToken>
     */
    private static function tokenizeAsPhp(string $code): array
    {
        return @\PhpToken::tokenize(self::isFileOrTemplate($code) ? $code : '<?php '.$code);
    }

    /**
     * The index of the first token from $j on that is not whitespace, a comment or part of an
     * attribute group. Inside a group only `#[`, `[` and `]` count, so a bracket in a string or
     * a comment there is inert.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function skipToDeclaration(array $tokens, int $j): int
    {
        $count = count($tokens);
        $depth = 0;

        for (; $j < $count; $j++) {
            $token = $tokens[$j];

            if ($depth > 0) {
                if ($token->is(T_ATTRIBUTE) || $token->text === '[') {
                    $depth++;
                } elseif ($token->text === ']') {
                    $depth--;
                }
            } elseif ($token->is(T_ATTRIBUTE)) {
                $depth = 1;
            } elseif (! $token->is([T_WHITESPACE, T_COMMENT])) {
                break;
            }
        }

        return $j;
    }

    /**
     * The index of the first token from $j on that is neither whitespace, a comment nor one
     * of $skip.
     *
     * @param  array<int, \PhpToken>  $tokens
     * @param  array<int|string>  $skip  token ids or texts
     */
    private static function skipTokens(array $tokens, int $j, array $skip): int
    {
        $count = count($tokens);
        $skip = [T_WHITESPACE, T_COMMENT, ...$skip];

        while ($j < $count && $tokens[$j]->is($skip)) {
            $j++;
        }

        return $j;
    }

    /**
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function isClassLikeAt(array $tokens, int $j): bool
    {
        $j = self::skipTokens($tokens, $j, [T_FINAL, T_ABSTRACT, T_READONLY]);

        if (! isset($tokens[$j]) || ! $tokens[$j]->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
            return false;
        }

        $j = self::skipTokens($tokens, $j + 1, []);

        return isset($tokens[$j]) && $tokens[$j]->is(T_STRING);
    }

    /**
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function isMethodAt(array $tokens, int $j): bool
    {
        $j = self::skipTokens($tokens, $j, [
            T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY,
        ]);

        if (! isset($tokens[$j]) || ! $tokens[$j]->is(T_FUNCTION)) {
            return false;
        }

        $j = self::skipTokens($tokens, $j + 1, ['&']);

        // A method name may be a semi-reserved word, which lexes as its keyword (`list`).
        return isset($tokens[$j]) && preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $tokens[$j]->text) === 1;
    }

    /**
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function isPropertyAt(array $tokens, int $j): bool
    {
        $modifiers = self::propertyModifiers();

        $typeParts = [
            T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE,
            T_ARRAY, T_CALLABLE, T_STATIC, '?', '|', '&', '(', ')',
        ];

        // The text of the type token before this one, null at the start of the type.
        $previous = null;

        for ($j = self::skipTokens($tokens, $j, $modifiers); isset($tokens[$j]); $j = self::skipTokens($tokens, $j + 1, [])) {
            $token = $tokens[$j];

            if ($token->is(T_VARIABLE)) {
                // A type cannot end in an operator or an open parenthesis.
                return ! in_array($previous, ['?', '|', '&', '('], true);
            }

            // A DNF group opens a type or follows `|`; anywhere else `(` is a call, as in `foo($x)`.
            if (! $token->is($typeParts) || ($token->text === '(' && $previous !== null && $previous !== '|')) {
                return false;
            }

            $previous = $token->text;
        }

        return false;
    }

    /**
     * Extract method parameters: the source text of each one, trimmed (`'$a = 1'`, `'...$args'`).
     *
     * Reads the tokens of the first parenthesised list in the signature that is not inside an
     * attribute (so `#[Route('/x', methods: ['GET'])] public function index(Request $r)` reads
     * `(Request $r)`), and splits it only on commas at its own level, so a comma inside a
     * string, an array or call default, or a parameter attribute (`#[A(1, 2)] $a`) does not
     * split a parameter. A segment holding only whitespace and comments is not a parameter, so
     * a trailing comma or a commented-out parameter is dropped; a parameter keeps any comment
     * inside it. A signature with no `(`, or an empty `()`, has none. An unclosed list is read to the end
     * of the input, as though it closed there.
     *
     * @return array<string>
     */
    public static function extractMethodParameters(string $methodSignature): array
    {
        // `{` covers `{$x}` in a string too (T_CURLY_OPEN); `#[` opens an attribute, `${` an interpolation.
        $openers = ['(', '[', '{', '#[', '${'];
        $closers = [')', ']', '}'];

        $params = [];
        $current = '';
        $hasCode = false;
        $depth = 0;
        $attributeDepth = 0;

        foreach (@\PhpToken::tokenize('<?php '.$methodSignature) as $token) {
            if ($depth === 0) {
                // Skip everything before the list opens, attribute groups included.
                if ($attributeDepth > 0) {
                    if ($token->text === '[' || $token->text === '#[') {
                        $attributeDepth++;
                    } elseif ($token->text === ']') {
                        $attributeDepth--;
                    }
                } elseif ($token->text === '#[') {
                    $attributeDepth = 1;
                } elseif ($token->text === '(') {
                    $depth = 1;
                }

                continue;
            }

            if (in_array($token->text, $openers, true)) {
                $depth++;
            } elseif (in_array($token->text, $closers, true)) {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $token->text === ',') {
                if ($hasCode) {
                    $params[] = trim($current);
                }

                $current = '';
                $hasCode = false;

                continue;
            }

            $current .= $token->text;
            $hasCode = $hasCode || ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]);
        }

        if ($hasCode) {
            $params[] = trim($current);
        }

        return $params;
    }

    /**
     * The token ids of the property modifiers, built once: defined() and constant() cost
     * microseconds each, and hasPhpDoc() asks once per doc comment.
     *
     * @return list<int>
     */
    private static function propertyModifiers(): array
    {
        /** @var list<int>|null $modifiers */
        static $modifiers = null;

        if ($modifiers === null) {
            $modifiers = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_READONLY, T_VAR, T_FINAL, T_ABSTRACT];

            // `private(set)` and friends lex as one token from PHP 8.4; earlier, as `private`
            // followed by `(set)`, which isPropertyAt() reads as part of the type.
            foreach (['T_PUBLIC_SET', 'T_PROTECTED_SET', 'T_PRIVATE_SET'] as $name) {
                if (defined($name)) {
                    $modifiers[] = (int) constant($name);
                }
            }
        }

        return $modifiers;
    }

    /**
     * Whether input is a file or template rather than a tagless PHP fragment, decided from its
     * start only: it is one when it opens (after any leading whitespace) with `<?` (`<?php`,
     * `<?=`, a short tag) or with markup (`<` then a letter, `!` or `/`, as in `<div>` or
     * `<!DOCTYPE html>`). A tag anywhere else, even one starting a line, does not count: in a
     * fragment it is usually inside a string or a heredoc, such as a stub's `<?php` line.
     */
    private static function isFileOrTemplate(string $code): bool
    {
        return preg_match('/^\s*<(?:\?|[a-zA-Z!\/])/', $code) === 1;
    }

    /**
     * Run a FileParser stripper over code that may be a tagless PHP fragment.
     *
     * FileParser decides by its own rule, a tag anywhere means a file, and otherwise puts
     * `<?php ` in front. Both cases below hand it a tag up front so that rule never applies:
     *  - input that opens with `<?` is a file and is passed through as it is;
     *  - other markup (see isFileOrTemplate()) gets `<?php ?>` in front, so it lexes as inline
     *    HTML even with no tag of its own (`<style>#main {}</style>` has no comment in it), and
     *    those characters are taken off the result again;
     *  - anything else is PHP code and gets `<?php ` in front, taken off again; FileParser's
     *    rule would read `if ($a) { $t = '<?php'; }` as inline HTML up to that string.
     *
     * @param  callable(string): string  $strip
     */
    private static function stripAsPhp(string $code, callable $strip): string
    {
        if (preg_match('/^\s*<\?/', $code) === 1) {
            return $strip($code);
        }

        $prefix = self::isFileOrTemplate($code) ? '<?php ?>' : '<?php ';
        $result = $strip($prefix.$code);

        // The stripper keeps an opening and closing tag as they are, so the prefix comes back
        // intact; should it ever not, the result is returned whole rather than cut short.
        return str_starts_with($result, $prefix) ? substr($result, strlen($prefix)) : $result;
    }

    /**
     * Count method parameters.
     */
    public static function countMethodParameters(string $methodSignature): int
    {
        return count(self::extractMethodParameters($methodSignature));
    }
}
