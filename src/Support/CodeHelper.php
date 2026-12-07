<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Helper utilities for code analysis.
 */
class CodeHelper
{
    /**
     * Calculate cyclomatic complexity of code.
     *
     * The decision-point patterns run over the code with its comments and string contents
     * blanked (FileParser::stripCommentsAndStrings()), so `// if (x)` or `"a ? b : c"`
     * adds nothing. Accepts a fragment without an opening tag; see stripAsPhp().
     */
    public static function calculateComplexity(string $code): int
    {
        $complexity = 1; // Base complexity
        $code = self::stripAsPhp($code, FileParser::stripCommentsAndStrings(...));

        // Count decision points
        $patterns = [
            '/\bif\s*\(/i', // also the `if` of `else if`
            '/\belseif\s*\(/i',
            '/\bwhile\s*\(/i',
            '/\bfor\s*\(/i',
            '/\bforeach\s*\(/i',
            '/\bcase\s+/i',
            '/\bcatch\s*\(/i',
            '/\?\?/',  // Null coalescing
            '/\?.*:/', // Ternary
            '/&&/',
            '/\|\|/',
        ];

        foreach ($patterns as $pattern) {
            $complexity += preg_match_all($pattern, $code);
        }

        return $complexity;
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
            'camelCase' => (bool) preg_match('/^[a-z][a-zA-Z0-9]*$/', $name),
            'snake_case' => (bool) preg_match('/^[a-z][a-z0-9_]*$/', $name),
            'PascalCase' => (bool) preg_match('/^[A-Z][a-zA-Z0-9]*$/', $name),
            default => false,
        };
    }

    /**
     * Check if class name follows naming convention (PascalCase).
     */
    public static function isValidClassName(string $name): bool
    {
        return (bool) preg_match('/^[A-Z][a-zA-Z0-9]*$/', $name);
    }

    /**
     * Check if method name follows naming convention (camelCase).
     */
    public static function isValidMethodName(string $name): bool
    {
        // Allow magic methods
        if (str_starts_with($name, '__')) {
            return true;
        }

        return (bool) preg_match('/^[a-z][a-zA-Z0-9]*$/', $name);
    }

    /**
     * Calculate code similarity using Levenshtein distance.
     */
    public static function calculateSimilarity(string $code1, string $code2): float
    {
        // Normalize code
        $code1 = self::normalizeCode($code1);
        $code2 = self::normalizeCode($code2);

        $maxLength = max(strlen($code1), strlen($code2));
        if ($maxLength === 0) {
            return 100.0;
        }

        $distance = levenshtein($code1, $code2);

        return round((1 - ($distance / $maxLength)) * 100, 2);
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
