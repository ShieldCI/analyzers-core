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
     * Words looksLikeSql() never reads as a bare name, uppercased.
     */
    private const SQL_RESERVED = [
        'SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => true, 'FROM' => true,
        'WHERE' => true, 'JOIN' => true, 'STRAIGHT_JOIN' => true, 'SET' => true, 'ON' => true,
        'USING' => true, 'CROSS' => true, 'NATURAL' => true, 'INNER' => true, 'LEFT' => true,
        'RIGHT' => true, 'FULL' => true, 'OUTER' => true, 'INTO' => true, 'AS' => true,
        'AND' => true, 'OR' => true, 'NOT' => true, 'ORDER' => true, 'GROUP' => true,
        'LIMIT' => true, 'HAVING' => true,
    ];

    /**
     * English pronouns and articles looksLikeSql() never reads as a bare name either, so that
     * `where it is null` and `join us on ...` stay prose. A quoted name may still be one.
     */
    private const SQL_PROSE_WORDS = [
        'IT' => true, 'ITS' => true, 'THE' => true, 'AN' => true, 'THIS' => true, 'THAT' => true,
        'THESE' => true, 'THOSE' => true, 'YOU' => true, 'YOUR' => true, 'ME' => true, 'MY' => true,
        'US' => true, 'OUR' => true, 'WE' => true, 'THEY' => true, 'THEM' => true, 'THEIR' => true,
        'HE' => true, 'HIM' => true, 'HIS' => true, 'SHE' => true, 'HER' => true,
    ];

    private const SQL_MEMO_UNKNOWN = 0;

    private const SQL_MEMO_OPEN = 1;

    private const SQL_MEMO_CLOSER = 2;

    private const SQL_MEMO_PENDING = 0x80000000;

    /**
     * Functions whose call may follow LIKE.
     */
    private const SQL_LIKE_FUNCTIONS = [
        'CONCAT' => true, 'CONCAT_WS' => true, 'LOWER' => true, 'UPPER' => true, 'LCASE' => true,
        'UCASE' => true, 'TRIM' => true, 'REPLACE' => true, 'COALESCE' => true,
    ];

    private const SQL_INSERT_MODIFIERS = ['LOW_PRIORITY' => true, 'DELAYED' => true, 'HIGH_PRIORITY' => true, 'IGNORE' => true];

    private const SQL_CONFLICT_ACTIONS = ['IGNORE' => true, 'REPLACE' => true, 'ROLLBACK' => true, 'ABORT' => true, 'FAIL' => true];

    private const SQL_DELETE_MODIFIERS = ['LOW_PRIORITY' => true, 'QUICK' => true, 'IGNORE' => true];

    private const SQL_UPDATE_MODIFIERS = ['LOW_PRIORITY' => true, 'IGNORE' => true, 'ONLY' => true];

    /**
     * What may follow a CROSS or NATURAL JOIN's table; '' is the end of the input.
     */
    private const SQL_JOIN_FOLLOWERS = [
        '' => true, ',' => true, ')' => true, ';' => true, 'ON' => true, 'USING' => true,
        'WHERE' => true, 'ORDER' => true, 'GROUP' => true, 'LIMIT' => true, 'JOIN' => true,
        'INNER' => true, 'LEFT' => true, 'RIGHT' => true, 'FULL' => true, 'CROSS' => true,
        'NATURAL' => true, 'STRAIGHT_JOIN' => true,
    ];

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
     * Check if string is potentially a SQL query: true when it has the shape of a statement or
     * of a WHERE or JOIN clause.
     *
     * The string is read once as a list of tokens (see sqlTokens()): words, variables, quoted
     * names written without whitespace, printf placeholders, numbers, operators and single
     * characters, a quote that does not open such a name included, with SQL comments dropped.
     * So the text inside a longer double-quoted or backticked run, such as a PHP string
     * holding a query, is read like any other text. Keywords are words, matched
     * case-insensitively, so `SELECTION` and `Updated` hold none.
     *
     * A name is one or more parts joined by `.` or written with nothing between them
     * (`{$wpdb->prefix}postmeta`, `%susers`): a word that is neither one of the keywords below
     * (SQL_RESERVED) nor an English pronoun or article (SQL_PROSE_WORDS: it, the, you, us,
     * ...), a quoted name, words in quotes (`"my table"`, `` `my table` ``, `[my table]`), a
     * `$name` variable with any chain of accesses (see sqlMemberChainEnd()), a balanced `{...}`
     * interpolation, a printf placeholder (`sprintf('UPDATE %s SET ...', $t)`), or a PHP
     * concatenation building the string around one (`'UPDATE '.$this->table.' SET ...'`; see
     * sqlConcatenationEnd()), quoted or not (`"UPDATE `" . $table . "` SET ..."`); `*` may
     * follow a `.`. An alias is a name, optionally after AS. The shapes are:
     *  - `SELECT` then, anywhere after it, `FROM` (`select count(*) from t`). A SELECT straight
     *    after `<`, `/` or `>` is an HTML tag or its text and does not count. Prose with both
     *    words in order, `Select a country from the list`, matches; `SELECT 1` does not;
     *  - `INSERT`, any of LOW_PRIORITY, DELAYED, HIGH_PRIORITY, IGNORE, or `OR` IGNORE,
     *    REPLACE, ROLLBACK, ABORT or FAIL, then `INTO`. `Insert into clipboard` matches;
     *  - `DELETE`, any of LOW_PRIORITY, QUICK, IGNORE, optionally comma-separated names
     *    (`DELETE t1.* FROM`), then `FROM`. `Delete from cart` matches;
     *  - `UPDATE`, any of LOW_PRIORITY, IGNORE, ONLY, comma-separated names each with an
     *    optional alias, then `SET <name> =` or `:=`. `Update profile set` and `Update the set
     *    list` do not match;
     *  - `WHERE` then a condition: any run of `(` and NOT, then either `EXISTS (`, or an
     *    operand (a number such as `1` or `1.5`, or a name, called as `LOWER(email)` or not,
     *    then as many `)` as the condition opened, at most) followed by a predicate: `=`, `<>`,
     *    `!=`, `<`, `<=`, `>`, `>=`, `<=>`, `[NOT] IN` then `(`, `?`, `:name`, `$ids`, `%s`,
     *    `{$ids}` or a concatenation, `[NOT] BETWEEN`, `[NOT] REGEXP`/`RLIKE`, `IS [NOT]` NULL,
     *    TRUE, FALSE, UNKNOWN or DISTINCT FROM, or `[NOT] LIKE`/`ILIKE` then a quote, a `?`,
     *    `:name`, `$1`, `%s` or `{$q}` placeholder, or a call to CONCAT, LOWER, UPPER and the
     *    like (SQL_LIKE_FUNCTIONS). A `<` with a letter or `/` straight after it is an HTML tag
     *    (`</td>`), not a comparison, so `WHERE a<b` does not match where `WHERE a < b` does.
     *    After a NOT, the operand alone also does when the clause goes on: AND or OR and a
     *    condition, ORDER BY, GROUP BY, LIMIT and a number or placeholder, or HAVING
     *    (`WHERE NOT deleted AND a = 1`). `where not applicable)`, `where not applicable or
     *    unknown`, `where we meet`, `where it is null` and `Click where you like?` do not match;
     *    `Failed where status=500` and `Pick where x > 5` do;
     *  - `JOIN` or `STRAIGHT_JOIN`, a name, an optional alias, then `ON` and a condition as
     *    above, or `USING (`. `Join us on Discord` and `join me on x = y` do not match;
     *  - `CROSS JOIN` or `NATURAL [INNER|LEFT|RIGHT|FULL] [OUTER] JOIN`, a name, an optional
     *    alias, then the end of the input, `,`, `)`, `;`, or ON, USING, WHERE, ORDER, GROUP,
     *    LIMIT or a join keyword. `Natural join of two tables` does not match; `Cross join
     *    forces` does, being the same shape as `a CROSS JOIN b`.
     *
     * The time is linear in the input, with the PCRE JIT or without. The tokenizer's pattern
     * cannot backtrack (see sqlTokens()). Each shape reads forward from its keyword only over
     * tokens that are not keywords, jumping over a bracketed call, index or interpolation by
     * its matched pair (see sqlCloserOf(), which reads each token once in all), and closes no
     * more `)` than it opened. Memory: 16 bytes per input byte while the tokens are read, then
     * 16 per token, plus about 32 per token whose text is not shared (see sqlTokens()),
     * plus 1 per token for spacing and 4 per token once a call, index or interpolation is
     * searched. The tests hold 3 MB inputs under a 128 MB limit; the highest peak measured is
     * 78 MB, for 750,000 distinct three-letter words, and 77 MB for three million `(` after a
     * name.
     *
     * @throws \RuntimeException When PCRE fails on the string; see sqlTokens().
     */
    public static function looksLikeSql(string $string): bool
    {
        [$tokens, $marks] = self::sqlTokens($string);
        $selectSeen = false;

        foreach ($tokens as $i => $token) {
            $found = match ($token) {
                'SELECT' => false,
                'FROM' => $selectSeen,
                'INSERT' => self::sqlInsertAt($tokens, $i + 1),
                'DELETE' => self::sqlDeleteAt($tokens, $marks, $i + 1),
                'UPDATE' => self::sqlUpdateAt($tokens, $marks, $i + 1),
                'WHERE' => self::sqlConditionAt($tokens, $marks, $i + 1, true),
                'JOIN', 'STRAIGHT_JOIN' => self::sqlJoinAt($tokens, $marks, $i + 1),
                'CROSS', 'NATURAL' => self::sqlBareJoinAt($tokens, $marks, $i),
                default => false,
            };
            if ($found) {
                return true;
            }

            // A SELECT straight after `<`, `/` or `>` is an HTML tag or its text.
            $selectSeen = $selectSeen
                || ($token === 'SELECT' && ! in_array($tokens[$i - 1] ?? '', ['<', '/', '>'], true));
        }

        return false;
    }

    /**
     * The tokens of a string as looksLikeSql() reads them, uppercased, comments dropped.
     *
     * A token is a word (letters, digits and `_`, any byte from 0x80 counting as a letter, so
     * `café` is one word), a `$name` variable, a quoted name written without whitespace
     * (`"users"`, `` `{$this->table}` ``, `[dbo]`), a printf placeholder (`%s`, `%1$d`), a
     * number, one of the operators `->`, `:=`, `<=>`, `<=`, `>=`, `<>`, `!=`, or any other single
     * character, a quote that does not open such a name included. Whitespace, a no-break space
     * (U+00A0) among it, separates tokens.
     *
     * SQL comments are dropped: `/* ... *\/`, and `--` to the end of the line when whitespace or
     * the end of the input follows it, as MySQL requires, unless it is PHP (see
     * isPhpDecrement()). Inside a quoted run neither is a comment: a single or double quote
     * opens a run that the same quote or the end of its line (`\n`, `\r\n` or `\r`) closes,
     * the line end covering a prose apostrophe; the other quote inside it is text.
     *
     * A leading UTF-8 byte order mark is skipped. Tokens are read one at a time with an anchored
     * pattern whose every repetition is possessive and whose adjacent repetitions never match
     * the same character, so no position is read twice. They are kept in a fixed array sized to
     * the input and shrunk to the token count: 16 bytes per input byte while reading, 16 per
     * token after. Texts of up to two characters, keywords, and three-character texts that are
     * not words (`"A"`, `123`) are stored once and shared: few such texts exist. Other texts are
     * kept per token, about 32 bytes each, as a table of millions of distinct words would only
     * add to them.
     *
     * Alongside the tokens comes a string of one byte per token, "\1" where the token follows
     * the one before it with no whitespace or comment between, "\0" elsewhere; the bracket
     * pairs sqlCloserOf() finds are later appended to it.
     *
     * @return array{\SplFixedArray<string>, string}
     *
     * @throws \RuntimeException When PCRE fails on the string, as it does with a
     *                           pcre.backtrack_limit too low for any match; the string is not
     *                           then reported as holding no SQL.
     */
    private static function sqlTokens(string $string): array
    {
        if (str_starts_with($string, "\xEF\xBB\xBF")) {
            $string = substr($string, 3);
        }
        if (str_contains($string, "\xC2\xA0")) {
            $string = str_replace("\xC2\xA0", ' ', $string);
        }

        $word = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+';
        $pattern = '/\G[^\S\r\n]*+('.$word.'|\$'.$word
            .'|"[^"\s]++"|`[^`\s]++`|\[[^\]\s\[]++\]|%(?:\d++\$)?[-+ 0]*+\d*+(?:\.\d++)?[bcdeEfFgGosuxX]'
            .'|--(?=\s|\z)|\/\*|\*\/|->|:=|<=>|<=|>=|<>|!=|[0-9]++|\r\n?|\n|\S)/';

        /** @var \SplFixedArray<string> $tokens */
        $tokens = new \SplFixedArray(strlen($string));
        $count = 0;
        $texts = [];
        $offset = 0;
        $inBlockComment = false;
        $inLineComment = false;
        $quote = '';
        $previous = '';
        $glued = '';
        $previousKept = false;

        while (true) {
            $found = preg_match($pattern, $string, $match, 0, $offset);
            if ($found === false) {
                throw new \RuntimeException('Could not tokenize the string: '.preg_last_error_msg());
            }
            if ($found === 0) {
                break;
            }

            $offset += strlen($match[0]);
            $token = $match[1];
            $kept = false;

            if ($inBlockComment) {
                $inBlockComment = $token !== '*/';
            } elseif ($token[0] === "\r" || $token === "\n") {
                $inLineComment = false;
                $quote = '';
                $previous = $token;
            } elseif ($inLineComment) {
                continue;
            } elseif ($quote === '' && $token === '/*') {
                $inBlockComment = true;
            } elseif ($quote === '' && $token === '--' && ! self::isPhpDecrement($string, $offset, $previous, $match[0] === $token)) {
                $inLineComment = true;
            } else {
                if ($token === "'" || $token === '"') {
                    $quote = match ($quote) {
                        '' => $token,
                        $token => '',
                        default => $quote,
                    };
                }
                // Short texts and keywords recur, and are stored once; a longer one may be one of
                // millions of distinct words, which a table of them would only add to.
                $text = strtoupper($token);
                $tokens[$count++] = strlen($text) <= 2 || isset(self::SQL_RESERVED[$text]) || (strlen($text) === 3 && ! self::isSqlWord($text))
                    ? ($texts[$text] ??= $text)
                    : $text;
                $glued .= $previousKept && $match[0] === $token ? "\1" : "\0";
                $previous = $token;
                $kept = true;
            }
            $previousKept = $kept;
        }

        $tokens->setSize($count);

        return [$tokens, $glued];
    }

    /**
     * Whether the `--` read up to $offset is PHP rather than a SQL comment: straight after a
     * word, a variable, `)` or an index (`$i--`, `$counts[$k]--`), or after a variable, `)` or
     * an index and whitespace when a number follows (`$y -- 1`, subtracting minus one).
     */
    private static function isPhpDecrement(string $string, int $offset, string $previous, bool $adjacent): bool
    {
        $value = $previous === ')' || str_ends_with($previous, ']') || (strlen($previous) > 1 && $previous[0] === '$');
        if ($adjacent) {
            return $value || self::isSqlWord($previous);
        }

        return $value && ctype_digit($string[$offset + strspn($string, " \t", $offset)] ?? '');
    }

    /**
     * The index of the `)`, `}` or `]` matching the `(`, `{` or `[` at $i, or null when none
     * does.
     *
     * Found on first use and remembered in $marks, after its byte per token: four bytes per
     * token, added on the first search (see sqlMemo()), holding for each bracket met its
     * pair's index, or that it is still open at the end of the input. A later search that
     * meets a remembered bracket jumps past its pair, or stops at an open one, as every bracket
     * around it is open too. So each token is read by one search at most, and only brackets
     * after a name are ever searched. The brackets a search has opened and not yet closed are
     * chained through the same bytes, each pointing at the one around it, so no stack is held
     * besides.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlCloserOf(\SplFixedArray $tokens, string &$marks, int $i): ?int
    {
        $count = $tokens->getSize();
        if (strlen($marks) === $count) {
            $marks .= str_repeat("\0", $count << 2);
        }
        $known = self::sqlMemo($marks, $count, $i);
        if ($known !== self::SQL_MEMO_UNKNOWN) {
            return $known === self::SQL_MEMO_OPEN ? null : $known - self::SQL_MEMO_CLOSER;
        }

        $open = $tokens[$i] ?? '';
        $close = ['(' => ')', '{' => '}', '[' => ']'][$open] ?? ')';
        self::sqlRemember($marks, $count, $i, self::SQL_MEMO_PENDING);
        $top = $i;

        for ($k = $i + 1; $k < $count; $k++) {
            $token = $tokens[$k];
            if ($token === $close) {
                $around = (self::sqlMemo($marks, $count, $top) & ~self::SQL_MEMO_PENDING) - 1;
                self::sqlRemember($marks, $count, $top, $k + self::SQL_MEMO_CLOSER);
                if ($around < 0) {
                    return $k;
                }
                $top = $around;
            } elseif ($token === $open) {
                $known = self::sqlMemo($marks, $count, $k);
                if ($known === self::SQL_MEMO_UNKNOWN) {
                    self::sqlRemember($marks, $count, $k, self::SQL_MEMO_PENDING | ($top + 1));
                    $top = $k;
                } elseif ($known === self::SQL_MEMO_OPEN) {
                    break;
                } else {
                    $k = $known - self::SQL_MEMO_CLOSER;
                }
            }
        }

        while ($top >= 0) {
            $around = (self::sqlMemo($marks, $count, $top) & ~self::SQL_MEMO_PENDING) - 1;
            self::sqlRemember($marks, $count, $top, self::SQL_MEMO_OPEN);
            $top = $around;
        }

        return null;
    }

    /**
     * What $marks holds for token $k of $count: SQL_MEMO_UNKNOWN when not yet searched,
     * SQL_MEMO_OPEN when unclosed, SQL_MEMO_PENDING plus one more than the index of the bracket
     * around it while a search has it open, or SQL_MEMO_CLOSER plus its pair's index.
     */
    private static function sqlMemo(string $marks, int $count, int $k): int
    {
        $o = $count + ($k << 2);

        return ord($marks[$o]) | ord($marks[$o + 1]) << 8 | ord($marks[$o + 2]) << 16 | ord($marks[$o + 3]) << 24;
    }

    private static function sqlRemember(string &$marks, int $count, int $k, int $value): void
    {
        $o = $count + ($k << 2);
        $marks[$o] = chr($value & 0xFF);
        $marks[$o + 1] = chr($value >> 8 & 0xFF);
        $marks[$o + 2] = chr($value >> 16 & 0xFF);
        $marks[$o + 3] = chr($value >> 24 & 0xFF);
    }

    /**
     * @param  \SplFixedArray<string>  $tokens
     */
    private static function sqlInsertAt(\SplFixedArray $tokens, int $i): bool
    {
        while (true) {
            if (isset(self::SQL_INSERT_MODIFIERS[$tokens[$i] ?? ''])) {
                $i++;
            } elseif (($tokens[$i] ?? '') === 'OR' && isset(self::SQL_CONFLICT_ACTIONS[$tokens[$i + 1] ?? ''])) {
                $i += 2;
            } else {
                return ($tokens[$i] ?? '') === 'INTO';
            }
        }
    }

    /**
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlDeleteAt(\SplFixedArray $tokens, string &$marks, int $i): bool
    {
        while (isset(self::SQL_DELETE_MODIFIERS[$tokens[$i] ?? ''])) {
            $i++;
        }

        if (($tokens[$i] ?? '') !== 'FROM') {
            $i = self::sqlNameListEnd($tokens, $marks, $i, false);
        }

        return $i >= 0 && ($tokens[$i] ?? '') === 'FROM';
    }

    /**
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlUpdateAt(\SplFixedArray $tokens, string &$marks, int $i): bool
    {
        while (isset(self::SQL_UPDATE_MODIFIERS[$tokens[$i] ?? ''])) {
            $i++;
        }

        $i = self::sqlNameListEnd($tokens, $marks, $i, true);
        if ($i < 0 || ($tokens[$i] ?? '') !== 'SET') {
            return false;
        }

        $i = self::sqlNameEnd($tokens, $marks, $i + 1);

        return $i >= 0 && in_array($tokens[$i] ?? '', ['=', ':='], true);
    }

    /**
     * A condition as WHERE and ON take it; see looksLikeSql().
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlConditionAt(\SplFixedArray $tokens, string &$marks, int $i, bool $allowBareNot): bool
    {
        $not = false;
        $opened = 0;
        while (in_array($tokens[$i] ?? '', ['(', 'NOT'], true)) {
            $not = $not || ($tokens[$i] ?? '') === 'NOT';
            $opened += ($tokens[$i] ?? '') === '(' ? 1 : 0;
            $i++;
        }

        if (($tokens[$i] ?? '') === 'EXISTS') {
            return ($tokens[$i + 1] ?? '') === '(';
        }

        $i = ctype_digit($tokens[$i] ?? '') ? self::sqlNumberEnd($tokens, $i) : self::sqlNameEnd($tokens, $marks, $i);
        if ($i < 0) {
            return false;
        }

        if (($tokens[$i] ?? '') === '(') {
            $i = (self::sqlCloserOf($tokens, $marks, $i) ?? $i - 1) + 1;
        }
        // Close no more parentheses than the condition opened, so nested calls, each with its
        // own WHERE or ON, do not each walk the whole run of `)` that ends them.
        while ($opened > 0 && ($tokens[$i] ?? '') === ')') {
            $opened--;
            $i++;
        }

        return self::sqlPredicateAt($tokens, $marks, $i)
            || ($allowBareNot && $not && self::sqlClauseContinuesAt($tokens, $marks, $i));
    }

    /**
     * The index after a number starting at $i: digits, then `.` and digits if there.
     *
     * @param  \SplFixedArray<string>  $tokens
     */
    private static function sqlNumberEnd(\SplFixedArray $tokens, int $i): int
    {
        return ($tokens[$i + 1] ?? '') === '.' && ctype_digit($tokens[$i + 2] ?? '') ? $i + 3 : $i + 1;
    }

    /**
     * Whether what follows `WHERE NOT <operand>` at $i continues a clause: AND or OR and a
     * condition, ORDER BY, GROUP BY, LIMIT and a number or placeholder, or HAVING.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlClauseContinuesAt(\SplFixedArray $tokens, string &$marks, int $i): bool
    {
        $next = $tokens[$i + 1] ?? '';

        return match ($tokens[$i] ?? '') {
            'AND', 'OR' => self::sqlConditionAt($tokens, $marks, $i + 1, false),
            'ORDER', 'GROUP' => $next === 'BY',
            'LIMIT' => ctype_digit($next) || ($next !== '' && str_contains('?:$%', $next[0])),
            'HAVING' => true,
            default => false,
        };
    }

    /**
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlPredicateAt(\SplFixedArray $tokens, string $marks, int $i): bool
    {
        $token = ($tokens[$i] ?? '');
        if ($token === '<' && self::sqlGluedAt($tokens, $marks, $i + 1)
            && (($tokens[$i + 1] ?? '') === '/' || self::isSqlWord($tokens[$i + 1] ?? ''))) {
            // `<b>`, `</td>`: an HTML tag, not a comparison.
            return false;
        }
        if (in_array($token, ['=', '<>', '!=', '<', '<=', '>', '>=', '<=>'], true)) {
            return true;
        }

        if ($token === 'NOT') {
            $token = ($tokens[++$i] ?? '');
        }
        $next = ($tokens[$i + 1] ?? '');

        return match ($token) {
            'IS' => self::sqlIsOperandAt($tokens, $next === 'NOT' ? $i + 2 : $i + 1),
            'IN' => in_array($next, ['(', '?', ':'], true) || ($next !== '' && str_contains('$%{', $next[0]))
                || (in_array($next, ["'", '"'], true) && ($tokens[$i + 2] ?? '') === '.'),
            'BETWEEN', 'REGEXP', 'RLIKE' => true,
            'LIKE', 'ILIKE' => ($next !== '' && str_contains('\'"?:$%{', $next[0]))
                || (isset(self::SQL_LIKE_FUNCTIONS[$next]) && ($tokens[$i + 2] ?? '') === '('),
            default => false,
        };
    }

    /**
     * Whether what follows IS [NOT] at $i is NULL, TRUE, FALSE, UNKNOWN or DISTINCT FROM.
     *
     * @param  \SplFixedArray<string>  $tokens
     */
    private static function sqlIsOperandAt(\SplFixedArray $tokens, int $i): bool
    {
        $token = $tokens[$i] ?? '';

        return in_array($token, ['NULL', 'TRUE', 'FALSE', 'UNKNOWN'], true)
            || ($token === 'DISTINCT' && ($tokens[$i + 1] ?? '') === 'FROM');
    }

    /**
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlJoinAt(\SplFixedArray $tokens, string &$marks, int $i): bool
    {
        $i = self::sqlNameEnd($tokens, $marks, $i);
        if ($i < 0) {
            return false;
        }

        $i = self::sqlAliasEnd($tokens, $marks, $i);

        return match ($tokens[$i] ?? '') {
            'ON' => self::sqlConditionAt($tokens, $marks, $i + 1, false),
            'USING' => ($tokens[$i + 1] ?? '') === '(',
            default => false,
        };
    }

    /**
     * CROSS JOIN or NATURAL ... JOIN, which take no condition, starting at token $i.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlBareJoinAt(\SplFixedArray $tokens, string &$marks, int $i): bool
    {
        $natural = ($tokens[$i] ?? '') === 'NATURAL';
        $i++;
        if ($natural && in_array($tokens[$i] ?? '', ['INNER', 'LEFT', 'RIGHT', 'FULL'], true)) {
            $i++;
        }
        if ($natural && ($tokens[$i] ?? '') === 'OUTER') {
            $i++;
        }
        if (($tokens[$i] ?? '') !== 'JOIN') {
            return false;
        }

        $i = self::sqlNameEnd($tokens, $marks, $i + 1);

        return $i >= 0 && isset(self::SQL_JOIN_FOLLOWERS[$tokens[self::sqlAliasEnd($tokens, $marks, $i)] ?? '']);
    }

    /**
     * The index after a comma-separated list of names (each with an optional alias when
     * $aliases), or -1 when no name starts at $i or one is missing after a comma.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlNameListEnd(\SplFixedArray $tokens, string &$marks, int $i, bool $aliases): int
    {
        $end = self::sqlNameEnd($tokens, $marks, $i);
        while ($end >= 0) {
            if ($aliases) {
                $end = self::sqlAliasEnd($tokens, $marks, $end);
            }
            if (($tokens[$end] ?? '') !== ',') {
                return $end;
            }
            $end = self::sqlNameEnd($tokens, $marks, $end + 1);
        }

        return -1;
    }

    /**
     * The index after an optional alias (a name, optionally after AS) at $i; $i when none.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlAliasEnd(\SplFixedArray $tokens, string &$marks, int $i): int
    {
        $end = self::sqlNameEnd($tokens, $marks, ($tokens[$i] ?? '') === 'AS' ? $i + 1 : $i);

        return $end < 0 ? $i : $end;
    }

    /**
     * Whether token $k follows the one before it with nothing between; see sqlTokens().
     *
     * @param  \SplFixedArray<string>  $tokens
     */
    private static function sqlGluedAt(\SplFixedArray $tokens, string $marks, int $k): bool
    {
        return $k < $tokens->getSize() && $marks[$k] === "\1";
    }

    /**
     * The index after a name starting at $i (see looksLikeSql()), or -1 when none does. Parts
     * join on a `.`, or with nothing at all between them: `{$wpdb->prefix}postmeta`,
     * `wp_{$suffix}`, `%susers`, `'.$prefix.'users`.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlNameEnd(\SplFixedArray $tokens, string &$marks, int $i): int
    {
        $end = self::sqlNamePartEnd($tokens, $marks, $i, false);
        if ($end < 0) {
            return -1;
        }

        while (true) {
            if (($tokens[$end] ?? '') === '.') {
                $next = self::sqlNamePartEnd($tokens, $marks, $end + 1, true);
            } elseif (self::sqlGluedAt($tokens, $marks, $end)) {
                $next = self::sqlNamePartEnd($tokens, $marks, $end, false);
            } else {
                break;
            }
            if ($next < 0) {
                break;
            }
            $end = $next;
        }

        return $end;
    }

    /**
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlNamePartEnd(\SplFixedArray $tokens, string &$marks, int $i, bool $afterDot): int
    {
        $token = ($tokens[$i] ?? '');

        if ($token === '*') {
            return $afterDot ? $i + 1 : -1;
        }
        if ($token === '{') {
            $closer = self::sqlCloserOf($tokens, $marks, $i);

            return $closer === null ? -1 : $closer + 1;
        }

        if ($token === "'" || $token === '"') {
            $end = self::sqlConcatenationEnd($tokens, $marks, $i);
            if ($end >= 0 || $token === "'") {
                return $end;
            }
        }

        $quote = ['"' => '"', '`' => '`', '[' => ']'][$token[0] ?? ''] ?? null;
        if ($quote !== null) {
            if (strlen($token) > 1) {
                return $i + 1;
            }

            // A quote around a concatenated name: "UPDATE `" . $table . "` SET ...".
            $end = self::sqlConcatenationEnd($tokens, $marks, $i + 1);
            if ($end >= 0) {
                return ($tokens[$end] ?? '') === $quote ? $end + 1 : -1;
            }

            return self::sqlQuotedWordsEnd($tokens, $i + 1, $quote);
        }

        if (strlen($token) > 1 && ($token[0] === '$' || $token[0] === '%')) {
            return $token[0] === '$' ? self::sqlMemberChainEnd($tokens, $marks, $i + 1) : $i + 1;
        }

        return self::isSqlWord($token) && ! isset(self::SQL_RESERVED[$token]) && ! isset(self::SQL_PROSE_WORDS[$token])
            ? $i + 1
            : -1;
    }

    /**
     * The index after any chain of PHP accesses starting at $i: `->name`, `?->name`, `::name`,
     * `::$name`, a call `(...)` and an index, `[...]` or a bracket-quoted token like `['id']`.
     * An unclosed `(` or `[` ends the chain there.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlMemberChainEnd(\SplFixedArray $tokens, string &$marks, int $i): int
    {
        while (true) {
            $token = $tokens[$i] ?? '';
            $next = $tokens[$i + 1] ?? '';
            if ($token === '->' && self::isSqlWord($next)) {
                $i += 2;
            } elseif ($token === '?' && $next === '->' && self::isSqlWord($tokens[$i + 2] ?? '')) {
                $i += 3;
            } elseif ($token === ':' && $next === ':' && self::isPhpName($tokens[$i + 2] ?? '')) {
                $i += 3;
            } elseif ($token === '(' || $token === '[') {
                $closer = self::sqlCloserOf($tokens, $marks, $i);
                if ($closer === null) {
                    return $i;
                }
                $i = $closer + 1;
            } elseif (strlen($token) > 1 && $token[0] === '[') {
                $i++;
            } else {
                return $i;
            }
        }
    }

    /**
     * The index after a PHP concatenation standing for a name in a string being built, as in
     * `'UPDATE '.$this->table.' SET ...'`: the quote at $i closing one string literal, `.`, one
     * operand, `.`, and the same quote opening the next; -1 when not one. The operand is a
     * variable, or a name (a constant, function or class, `\`-qualified or not), with any chain
     * of accesses (see sqlMemberChainEnd()): `$tables['users']`, `self::TABLE`,
     * `Model::query()->getTable()`, `config('db.table')`.
     *
     * @param  \SplFixedArray<string>  $tokens
     * @param  string  $marks
     */
    private static function sqlConcatenationEnd(\SplFixedArray $tokens, string &$marks, int $i): int
    {
        $quote = $tokens[$i] ?? '';
        if (($quote !== "'" && $quote !== '"') || ($tokens[$i + 1] ?? '') !== '.') {
            return -1;
        }

        $i += 2;
        if (($tokens[$i] ?? '') === '\\') {
            $i++;
        }
        if (! self::isPhpName($tokens[$i] ?? '')) {
            return -1;
        }
        $i++;
        while (($tokens[$i] ?? '') === '\\' && self::isSqlWord($tokens[$i + 1] ?? '')) {
            $i += 2;
        }

        $i = self::sqlMemberChainEnd($tokens, $marks, $i);

        return ($tokens[$i] ?? '') === '.' && ($tokens[$i + 1] ?? '') === $quote ? $i + 2 : -1;
    }

    /**
     * The index after a quoted name with spaces in it, `"my table"`, whose words start at $i:
     * one or more words that are not keywords, then the closing quote; -1 when not one.
     *
     * @param  \SplFixedArray<string>  $tokens
     */
    private static function sqlQuotedWordsEnd(\SplFixedArray $tokens, int $i, string $quote): int
    {
        $start = $i;
        while (self::isSqlWord($tokens[$i] ?? '') && ! isset(self::SQL_RESERVED[$tokens[$i] ?? ''])) {
            $i++;
        }

        return $i > $start && ($tokens[$i] ?? '') === $quote ? $i + 1 : -1;
    }

    /**
     * Whether a token is a word or a `$name` variable.
     */
    private static function isPhpName(string $token): bool
    {
        return self::isSqlWord($token) || (strlen($token) > 1 && $token[0] === '$');
    }

    private static function isSqlWord(string $token): bool
    {
        $first = $token[0] ?? '';

        return $first !== '' && (ctype_alpha($first) || $first === '_' || ord($first) >= 0x80);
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
