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
     * The tokens calculateComplexity() drops: what PhpToken::isIgnorable() ignores (whitespace,
     * comments, doc comments, the open tag), inline HTML and literal string text.
     */
    private const COMPLEXITY_SKIPPED = [
        T_WHITESPACE => true, T_COMMENT => true, T_DOC_COMMENT => true, T_OPEN_TAG => true,
        T_INLINE_HTML => true, T_ENCAPSED_AND_WHITESPACE => true,
    ];

    /**
     * The open brackets calculateComplexity() tracks: `(`, `[`, `{`, `{$`, `${` and `#[`.
     */
    private const COMPLEXITY_OPENERS = [
        40 => true, 91 => true, 123 => true, T_CURLY_OPEN => true, T_DOLLAR_OPEN_CURLY_BRACES => true, T_ATTRIBUTE => true,
    ];

    /**
     * The keywords and operators calculateComplexity() reads past the brackets, `,`, `=>` and
     * `?`: `enum` and `match`, which own the body that follows, and the decision points.
     */
    private const COMPLEXITY_KEYWORDS = [
        T_ENUM => true, T_MATCH => true, T_CASE => true,
        T_IF => true, T_ELSEIF => true, T_WHILE => true, T_FOR => true, T_FOREACH => true, T_CATCH => true,
        T_BOOLEAN_AND => true, T_BOOLEAN_OR => true, T_LOGICAL_AND => true, T_LOGICAL_OR => true,
        T_COALESCE => true, T_COALESCE_EQUAL => true,
    ];

    /**
     * What calculateComplexity() notes for the `php` of an open tag read as code (`<`, `?`,
     * `php`), the one token it must know the text of; no token has this id.
     */
    private const COMPLEXITY_PHP_OF_OPEN_TAG = -1;

    /**
     * The ids of a `&`, whose kind depends on what follows it; plain 38 in a string's offset.
     */
    private const AMPERSANDS = [38, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG];

    /**
     * Keywords (and `#[`) that start a statement, declaration or expression, which no PHP has
     * right after a name, number or variable (a `const` declaration aside), and whether a
     * string may follow them: it may not follow `class`, so the quote of `the class's` does not
     * open one. See 'signAt' in readFragment().
     */
    private const FRAGMENT_KEYWORDS = [
        T_RETURN => true, T_ECHO => true, T_THROW => true, T_CASE => true, T_DO => true, T_ELSE => true,
        T_IF => false, T_FOR => false, T_FOREACH => false, T_WHILE => false, T_SWITCH => false, T_TRY => false,
        T_FUNCTION => false, T_CLASS => false, T_INTERFACE => false, T_TRAIT => false, T_NAMESPACE => false, T_USE => false,
        T_PUBLIC => false, T_PROTECTED => false, T_PRIVATE => false, T_STATIC => false, T_ABSTRACT => false,
        T_FINAL => false, T_READONLY => false, T_VAR => false, T_CONST => false, T_DEFAULT => false,
        T_ATTRIBUTE => false, T_NEW => false, T_ARRAY => false, T_LIST => false, T_ISSET => false, T_EMPTY => false, T_CALLABLE => false,
    ];

    /**
     * What follows the label of a heredoc and seldom a constant that starts a line: a `;` or
     * `)`, or nothing on its line and then a `,`, `)`, `]` or `;`. See heredocPrefix().
     */
    private const HEREDOC_END = ';|[ \t]*+(?:\)|\R\s*+[,)\];])';

    /**
     * What follows the label of a heredoc in a list or an expression, and as often a constant.
     */
    private const HEREDOC_END_IN_LIST = '[ \t]*+[,\].]';

    /**
     * A quote that closes a template's attribute, up to the first markup after its tag, or a
     * string in a Blade echo, up to the echo's end. Not one after whitespace, a `(`, `[`, `,` or
     * `=`, nor one with a string's end after it (the same quote, then a `;`, `,`, `.` or `)`):
     * either opens a string. An apostrophe between letters is text; any other quote, or a
     * character code is likely to hold, ends the text. The groups repeat 100 times at most, so
     * that no input reaches PCRE's limits. See templatePrefixes().
     */
    private const TEMPLATE_QUOTE = <<<'REGEX'
        ~\G(?<![\s(\[,=])(?:'(?![^'\r\n]*+'\h*+[;,.)])|"(?![^"\r\n]*+"\h*+[;,.)]))(?:
            (?:\h++[\w:@][\w:@.-]*+(?:=(?:"[^"\r\n]*+"|'[^'\r\n]*+'))?+){0,100}+ \h*+ /?>
            (?:[^$;{}()<>'"`/\#&|=@]++|(?<=[a-z])'(?=[a-z])){0,100}+
            (?:\{(?:\{|!!)|</?[a-z]|<!--|@(?:if|for|foreach|while|switch)\b)
        |
            [)\]\s]*+ (?:\}\}|!!\})(?!\s*+[;,)\]}])
        )~ix
        REGEX;

    /**
     * A line that may close a heredoc: a label in any case, which may start with a non-ASCII
     * byte, then on its line anything but a letter, digit, quote or the line's end (`;`, `.`,
     * `??`, `::`, `->`, after spaces or not), or nothing more on its line and then, after any
     * whitespace and blank lines, a `;`, `,`, `)`, `]`, `.`, `?`, `->` or `=>`. Text often
     * looks like that too, so this only ever says that a fragment may not be a template. See
     * templatePrefixes().
     */
    private const MAYBE_HEREDOC_END = '/(*ANYCRLF)^[ \t]*+[a-z_\x80-\xff][\w\x80-\xff]*+(?:[ \t]*+[^\w\x80-\xff\'"\s]|[ \t]*+\R\s*+(?:[;,)\].?]|->|=>))/mi';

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
     * Accepts a fragment without an opening tag, text before a template's first tag, and a
     * fragment that starts inside a string, heredoc, backtick command, comment or HTML
     * attribute; see fragmentPrefix(). A leading UTF-8 byte
     * order mark is dropped first, and so is a `#!` line followed by an open tag or markup (as
     * isFileOrTemplate() reads a start), as in an executable script; a `#!` line before code
     * without a tag stays a comment. Reads the
     * tokens once, and holds an int for each rather than the token (#292).
     */
    public static function calculateComplexity(string $code): int
    {
        $code = (string) preg_replace('/^(?:\xEF\xBB\xBF)?(?:#![^\n]*\n(?=\s*<(?:\?|[a-zA-Z!\/])))?/', '', $code);

        // Literal text in an interpolated string, heredoc, nowdoc or backtick command is dropped
        // with inline HTML: none of it is code. Only the ids are kept, 16 bytes a token where
        // the token itself takes ten times that. They are compared in place of PhpToken::is()
        // and isIgnorable() (whitespace, comments, doc comments and the open tag), which cost a
        // method call each per token.
        $ids = [];
        $last = $beforeLast = 0;

        foreach (self::tokenizeAsPhp($code) as $tokens) {
            foreach ($tokens as $token) {
                $id = $token->id;

                if (isset(self::COMPLEXITY_SKIPPED[$id])) {
                    continue;
                }

                if ($last === 63 && $beforeLast === 60 && $id === T_STRING && strtolower($token->text) === 'php') { // `<`, `?`
                    $id = self::COMPLEXITY_PHP_OF_OPEN_TAG;
                }

                $ids[] = $id;
                $beforeLast = $last;
                $last = $id;
            }
        }

        unset($tokens, $token);

        $complexity = 1; // Base complexity

        // One entry per open bracket (`(`, `[`, `#[`, `{`, `{$`, `${`): 'enum' or 'match' for the
        // body of either, 'attribute' for `#[`, 'other' for the rest. $armDefault is, per open match body,
        // whether its current arm is `default`, or null between an arm's `=>` and its `,`.
        // $owner maps a bracket depth to the construct whose body the next `{` there opens.
        $stack = [];
        $armDefault = [];
        $owner = [];
        $afterAttribute = false; // whether the token just read closed an attribute group

        foreach ($ids as $i => $id) {
            $depth = count($stack);
            $prevClosedAttribute = $afterAttribute;
            $afterAttribute = false;
            $inMatch = $depth > 0 && $stack[$depth - 1] === 'match';

            if ($inMatch && ! array_key_exists($depth, $armDefault)) {
                // The first token of an arm: its conditions run up to its `=>`.
                $armDefault[$depth] = $id === T_DEFAULT;
            }

            if (isset(self::COMPLEXITY_OPENERS[$id])) {
                // A `{` opens the body of an enum or match declared at this depth; `{$` in a
                // string (T_CURLY_OPEN) has the same text but a different id.
                $opensBody = $id === 123; // `{`
                $stack[] = $opensBody ? ($owner[$depth] ?? 'other') : ($id === T_ATTRIBUTE ? 'attribute' : 'other');

                if ($opensBody) {
                    unset($owner[$depth]);
                }

                continue;
            }

            if ($id === 41 || $id === 93 || $id === 125) { // `)`, `]`, `}`
                $afterAttribute = array_pop($stack) === 'attribute';
                unset($armDefault[$depth], $owner[$depth]);

                continue;
            }

            if ($inMatch && ($id === T_DOUBLE_ARROW || $id === 44)) { // `,`
                $default = $armDefault[$depth];

                if ($id === 44 && $default === null) {
                    unset($armDefault[$depth]);
                } elseif ($id === T_DOUBLE_ARROW && $default !== null) {
                    $complexity += $default ? 0 : 1;
                    $armDefault[$depth] = null;
                }

                continue;
            }

            if ($id === 63) { // `?`
                $complexity += $prevClosedAttribute || self::isMisreadOpenTag($ids, $i) || self::isNullableTypeMark($ids, $i) ? 0 : 1;

                continue;
            }

            // Any other token adds nothing, and is no keyword to tell from a name.
            if (! isset(self::COMPLEXITY_KEYWORDS[$id]) || self::isKeywordUsedAsName($ids, $i)) {
                continue;
            }

            if ($id === T_ENUM || $id === T_MATCH) {
                $owner[$depth] = $id === T_ENUM ? 'enum' : 'match';

                continue;
            }

            if ($id === T_CASE) {
                $complexity += $depth > 0 && $stack[$depth - 1] === 'enum' ? 0 : 1;

                continue;
            }

            $complexity++;
        }

        return $complexity;
    }

    /**
     * Whether the `?` at $i is part of an open tag read as code: `<`, `?` and then `php` or `=`.
     * fragmentPrefix() reads input with such a tag as a template, but a fragment read as
     * starting inside a string can still bring one out of a string into code. No ternary has
     * a `<` right before its `?`.
     *
     * @param  list<int>  $ids  Of the significant tokens only; see calculateComplexity()
     */
    private static function isMisreadOpenTag(array $ids, int $i): bool
    {
        return ($ids[$i - 1] ?? null) === 60 // `<`
            && in_array($ids[$i + 1] ?? null, [61, self::COMPLEXITY_PHP_OF_OPEN_TAG], true); // `=`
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
     * @param  list<int>  $ids  Of the significant tokens only; see calculateComplexity()
     */
    private static function isNullableTypeMark(array $ids, int $i): bool
    {
        $member = in_array($ids[$i - 2] ?? null, [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);

        // `(`, `,`, `:`
        if (! $member && in_array($ids[$i - 1] ?? null, [40, 44, 58, T_CONST, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY, T_VAR], true)) {
            return true;
        }

        $after = $ids[$i + 2] ?? null;

        if (! in_array($ids[$i + 1] ?? null, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC], true)) {
            return false;
        }

        if (! in_array($after, self::AMPERSANDS, true)) {
            return $after === T_VARIABLE || $after === T_ELLIPSIS;
        }

        // By reference (`private(set) ?int &$x`): up to the variable this reads like the
        // ternary `$c ? FOO &$b : 2`; what follows the variable decides.
        $k = $i + 3 + (($ids[$i + 3] ?? null) === T_ELLIPSIS ? 1 : 0);

        return ($ids[$k] ?? null) === T_VARIABLE && self::endsAsParameter($ids, $k + 1);
    }

    /**
     * Whether the tokens from $k on, after `? Type &$var`, continue a parameter rather than
     * a ternary's middle operand: a property hook's `{` straight after the variable, or a `,`
     * or closing bracket at this depth, or the end of the input, before any `:` that a `?` of
     * its own (a ternary in a default value) does not claim. That `:` means a ternary
     * (`$c ? FOO &$b = 1 : 2`).
     *
     * @param  list<int>  $ids  Of the significant tokens only; see calculateComplexity()
     */
    private static function endsAsParameter(array $ids, int $k): bool
    {
        if (in_array($ids[$k] ?? null, [123, T_CURLY_OPEN], true)) { // `{`
            return true;
        }

        $count = count($ids);
        $depth = 0;
        $unclaimed = 0;

        for (; $k < $count; $k++) {
            $id = $ids[$k];

            if (isset(self::COMPLEXITY_OPENERS[$id])) {
                $depth++;
            } elseif ($id === 41 || $id === 93 || $id === 125) { // `)`, `]`, `}`
                if ($depth === 0) {
                    return true;
                }

                $depth--;
            } elseif ($depth === 0 && $id === 44) { // `,`
                return true;
            } elseif ($depth === 0 && $id === 63) { // `?`
                $unclaimed++;
            } elseif ($depth === 0 && $id === 58) { // `:`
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
     * @param  list<int>  $ids  Of the significant tokens only; see calculateComplexity()
     */
    private static function isKeywordUsedAsName(array $ids, int $i): bool
    {
        $prev = $ids[$i - 1] ?? null;
        $next = $ids[$i + 1] ?? null;

        if ($next === 61 || $next === T_AS || ($next === 59 && $prev === T_CASE)) { // `=`, `;`
            return true;
        }

        if (in_array($prev, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_AS], true)) {
            return true;
        }

        if (in_array($prev, self::AMPERSANDS, true)) {
            return ($ids[$i - 2] ?? null) === T_FUNCTION;
        }

        if (in_array($prev, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_FINAL], true)) {
            return ($ids[$i - 2] ?? null) === T_AS;
        }

        return $next === 58 && ($prev === 40 || $prev === 44); // `:` after a name that follows `(` or `,`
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
     *    `Failed where status=500` and `Pick where x > 5` do. A WHERE straight after `:`, with
     *    no whitespace between (block comments may be), is the CSS pseudo-class and does not
     *    count: `.btn:where(p) > a` and `.btn:/**\/where(p) > a` do not match,
     *    `.btn: where(p) > a` does;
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
                // `:where(` straight after a colon, or after it and comments only, is the CSS
                // pseudo-class (`.btn:where(p) > a`, `.btn:/* x */where(p) > a`).
                'WHERE' => ! ($marks[$i] !== "\0" && $tokens[$i - 1] === ':')
                    && self::sqlConditionAt($tokens, $marks, $i + 1, true),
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
     * the one before it with no whitespace or comment between, "\2" where only block comments
     * come between, with no whitespace outside them (`:/* a *\/where`), "\0" elsewhere; the
     * bracket pairs sqlCloserOf() finds are later appended to it.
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
        // Whether only block comments, and no whitespace outside them, follow the last token kept.
        $joined = false;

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
                $joined = false;
            } elseif ($inLineComment) {
                continue;
            } elseif ($quote === '' && $token === '/*') {
                $inBlockComment = true;
                $joined = $joined && $match[0] === $token;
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
                $glued .= $match[0] !== $token || ! $joined ? "\0" : ($previousKept ? "\1" : "\2");
                $joined = true;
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
     * bounded. The statements are read one at a time and never listed, as the lists of two
     * multi-megabyte inputs do not fit in memory_limit=128M (#315).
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

        unset($rest1, $rest2, $middle1, $middle2); // copies of the input the statements need the room of

        $count1 = iterator_count(self::statements($code1));
        $count2 = iterator_count(self::statements($code2));
        $distance = $count1 < $count2
            ? self::statementEditDistance($code1, $count1, $code2, $count2)
            : self::statementEditDistance($code2, $count2, $code1, $count1);

        // Above the cap, an input is non-empty normalized code, so there is at least 1 statement.
        return round((1 - ($distance / max($count1, $count2))) * 100, 2);
    }

    /**
     * Normalized code cut after each `;`, `{` and `}`, each piece trimmed, empty ones dropped;
     * the statements from number $from on, $count of them at most, numbered from 0.
     *
     * @return \Generator<int, string, void, void>
     */
    private static function statements(string $normalized, int $from = 0, int $count = PHP_INT_MAX): \Generator
    {
        $length = strlen($normalized);
        $number = 0;

        for ($at = 0; $at < $length && $count > 0; $at += $size) {
            $size = strcspn($normalized, ';{}', $at) + 1;
            $statement = trim(substr($normalized, $at, $size));

            if ($statement !== '' && $number++ >= $from) {
                $count--;

                yield $statement;
            }
        }
    }

    /**
     * How many statements two codes share at the end, $limit at most.
     */
    private static function sharedLastStatements(string $code1, string $code2, int $limit): int
    {
        // Backwards, a statement starts with the `;`, `{` or `}` that ends it.
        $code1 = strrev($code1);
        $code2 = strrev($code2);
        $next = static function (string $code, int &$at): string {
            do {
                $size = 1 + strcspn($code, ';{}', $at + 1);
                $statement = trim(substr($code, $at, $size));
                $at += $size;
            } while ($statement === '');

            return $statement;
        };

        $at1 = $at2 = $shared = 0;
        while ($shared < $limit && $next($code1, $at1) === $next($code2, $at2)) {
            $shared++;
        }

        return $shared;
    }

    /**
     * Edit distance between the statements of two normalized codes, counting one inserted,
     * deleted or substituted as 1. $short has no more statements than $long.
     *
     * The statements the two share at the start and at the end are set aside, as they add
     * nothing. When what remains is at most SIMILARITY_STATEMENT_PAIR_BUDGET (1,000,000) pairs,
     * as 1000 against 1000, the distance is the exact one, from the usual dynamic programme
     * over those pairs: about 50 ms at the budget on a loaded machine, and 250 ms at twice the
     * budget under heavier load, which is why it is not higher. Beyond it, the order is no
     * longer compared: the distance is the longer remaining count less the statements the two
     * have in common, counted as a multiset. That is never more than the exact distance, equals
     * it when the statements that differ were changed in place, and reads statements that only
     * moved as unchanged.
     *
     * Either way only the distinct statements of $short are held, and $long is read past them:
     * within the budget $short has 1000 statements left at most.
     */
    private static function statementEditDistance(string $short, int $shortCount, string $long, int $longCount): int
    {
        $start = 0;
        $others = self::statements($long);
        foreach (self::statements($short) as $statement) {
            if ($statement !== $others->current()) {
                break;
            }
            $start++;
            $others->next();
        }

        $end = self::sharedLastStatements($short, $long, $shortCount - $start);
        $n = $shortCount - $start - $end;
        $m = $longCount - $start - $end;

        if ($n === 0) {
            return $m;
        }

        if ($n * $m > self::SIMILARITY_STATEMENT_PAIR_BUDGET) {
            $unmatched = [];
            foreach (self::statements($short, $start, $n) as $statement) {
                $unmatched[$statement] = ($unmatched[$statement] ?? 0) + 1;
            }

            $common = 0;
            foreach (self::statements($long, $start, $m) as $statement) {
                if (($unmatched[$statement] ?? 0) > 0) {
                    $unmatched[$statement]--;
                    $common++;
                }
            }

            return $m - $common;
        }

        // Integers compare faster than statements; one that $short does not have gets -1.
        $ids = [];
        $row = [];
        foreach (self::statements($short, $start, $n) as $statement) {
            $row[] = $ids[$statement] ??= count($ids);
        }

        $previous = range(0, $n);
        $i = 0;
        foreach (self::statements($long, $start, $m) as $statement) {
            $id = $ids[$statement] ?? -1;
            $current = [++$i];
            foreach ($row as $j => $other) {
                $current[] = min($previous[$j] + ($id === $other ? 0 : 1), $previous[$j + 1] + 1, $current[$j] + 1);
            }
            $previous = $current;
        }

        return $previous[count($previous) - 1];
    }

    /**
     * Normalize code for comparison: comments removed, whitespace runs collapsed to one space.
     *
     * Comments are removed by the tokenizer (FileParser::stripAllComments()), so `//` or `/*`
     * inside a string literal, as in `"http://a.b"`, is kept along with the code after it.
     * Accepts a fragment without an opening tag, text before a template's first tag, and a
     * fragment that starts inside a string, heredoc, backtick command or HTML attribute (whose
     * text is kept) or inside a comment (whose text is stripped with the comment); see
     * stripAsPhp() and fragmentPrefix().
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
     * Reads the tokens once, a piece at a time up to the first documented element (#292), and
     * input with no `/**` followed by whitespace not at all: the
     * lexer starts a doc comment only there (`"/**"{WHITESPACE}`, WHITESPACE being
     * `[ \n\r\t]+`), so such input has none however it is read. No prefix fragmentPrefix()
     * puts in front can complete one either: each ends in a space, `>`, a quote, a backtick or
     * a line feed, or opens a `//` comment, and the `/*` of `<?php /* ` is followed by its
     * space. Input is PHP code unless it is a file or
     * template (see isFileOrTemplate()) or has text before its first tag; see fragmentPrefix().
     */
    public static function hasPhpDoc(string $code, string $elementType = 'method'): bool
    {
        if (preg_match('/\/\*\*[ \n\r\t]/', $code) !== 1) {
            return false;
        }

        // The attribute brackets open where a doc comment's declaration is looked for, or null
        // when no doc comment is waiting for one. This alone carries over to the next piece: a
        // piece ends in a `,` or `;`, which outside an attribute settles any declaration.
        $brackets = null;

        foreach (self::tokenizeAsPhp($code) as $tokens) {
            $count = count($tokens);
            $i = 0;

            while ($i < $count) {
                if ($brackets === null) {
                    if ($tokens[$i]->id === T_DOC_COMMENT) {
                        if (! in_array($elementType, ['class', 'method', 'property'], true)) {
                            return true;
                        }

                        $brackets = 0;
                    }

                    $i++;

                    continue;
                }

                $i = self::skipToDeclaration($tokens, $i, $brackets);

                if ($brackets > 0) {
                    break;
                }

                $documented = match ($elementType) {
                    'class' => self::isClassLikeAt($tokens, $i),
                    'method' => self::isMethodAt($tokens, $i),
                    default => self::isPropertyAt($tokens, $i),
                };

                if ($documented) {
                    return true;
                }

                // A doc comment inside a skipped attribute documents nothing; resuming after the
                // skipped run keeps the scan to one pass.
                $brackets = null;
            }
        }

        return false;
    }

    /**
     * The tokens of code as PHP reads it: a file or template (see isFileOrTemplate()) as it is,
     * a tagless input after the prefix fragmentPrefix() picks for it. In pieces, so that the
     * tokens of a large input are never all held; see TokenPieces.
     *
     * @return iterable<list<\PhpToken>>
     */
    private static function tokenizeAsPhp(string $code): iterable
    {
        if (self::isFileOrTemplate($code)) {
            return TokenPieces::of($code);
        }

        $prefix = self::fragmentPrefix($code, $tokens);

        return $tokens === null ? TokenPieces::of($prefix.$code) : [$tokens];
    }

    /**
     * What goes in front of a tagless input (one isFileOrTemplate() does not take for a file or
     * template) so that it lexes as what it most likely is. The tail of a docblock at the start
     * is cut off $code (see below). Lexes the input at most eight times: once as a fragment, once
     * for each of the three starts in 3 and once for each of the four in 4, where every reading
     * but the first stops at the first thing wrong with it. Passes over a reading that cannot win
     * without lexing it (see cannotWin() and textPrefixes()).
     *
     * The input is first read as a PHP fragment, after `<?php `. That reading is broken when it
     * lexes as code something no PHP has (see readFragment()): a `<?` (`<`, `?` side by side),
     * a `*` + `/` whose `/` does not start a comment, a `</` in input that may start inside a
     * quoted HTML attribute (`1"> … </head>`, see startsInAttribute()), or a quote or backtick opening a string or
     * command straight after an operand, whitespace and comments aside: a name, number,
     * variable, string or `]` (not `)`: `if ($a) 'x';` is PHP). That last one is the
     * apostrophe of prose (`Don't`, `It's`) or the closing quote of a string the fragment
     * starts inside (`bar',`).
     *
     *  1. A template, `<?php ?>`, so that the leading text is inline HTML as it is in input that
     *     opens with markup, when the fragment reading lexes a `<?` as code (`Terms and
     *     conditions <?php`, `Title<<?php`, a bare `<?` whatever short_open_tag says), or when
     *     a `//` or `#` comment holding an open tag is ended by its `?>` after text that is no
     *     PHP (`See https://example.com <?php … ?>`, where `See https` is two names side by
     *     side; `$x = 1; // see <?= $y ?>` is PHP and stays a fragment). A bare `<?` then reads
     *     as PHP reads it, a tag only when short_open_tag is on, as it does at the start (see
     *     calculateComplexity()). An open tag inside a string or comment that runs to the end
     *     is text, as in a stub cut off there. Either sign met only after the reading has
     *     already broken may come from a shifted quote instead, and waits for 3.
     *  2. A PHP fragment, `<?php `, when that reading is not broken, a string or comment cut off
     *     at the end included. Except when it has words side by side (see 'words' in
     *     readFragment()) and also leaves something open at the end. Either has other causes,
     *     but a string of plain words the fragment starts inside (`ile was not found.', 404);`)
     *     has both, so `<?php '` or `<?php "` is picked when it reads clean (see
     *     firstCleanPrefix()) and its string closes on the first line. On a later line, the
     *     words may be those of a comment. When that reading is a template's (see
     *     templatePrefixes()), the input is a template instead. And except when a `</` is lexed
     *     as code: the fragment may start inside a heredoc of markup, whose prefix is picked
     *     when it reads clean and the label has HEREDOC_END after it.
     *  3. Otherwise the fragment may start inside a string or comment: `<?php '`, `<?php "`
     *     and `<?php /* ` are tried, each only when the input holds the `'`, `"` or `*` + `/`
     *     that closes it, there with something other than whitespace before a closing quote (a
     *     fragment cut from inside a string has some of it there) and a `;`, `{` or `}` lexed as
     *     code after it (prose with one apostrophe has none). A comment may close at once:
     *     a lone `*` + `/` is the tail of a docblock, unless a `/*` comes before it: then the
     *     closer is that comment's own. A reading that is broken itself, that has two operands
     *     side by side (prose read as code, `The name of`), or whose string or comment never
     *     closes, is out. Of the rest, the one with the fewest line breaks inside
     *     quoted strings that close wins, and on a tie the one that closes first; when that is a
     *     template's (see templatePrefixes()), 4 decides instead, if it is tried. When none is left, a string
     *     opened after an operand that holds an open tag (`Don't panic <?php`,
     *     `It's <?php … ?> That's all`), or a sign from 1 that came after the break, makes a
     *     template, unless the one thing wrong is a keyword cut at the start (`turn '<?php …
     *     ?>';`, see readFragment()). The `/*` has a space after it, so that a head starting
     *     with `*` is not made into a doc comment.
     *  4. Otherwise the fragment may start inside other text: a heredoc, a `//` comment or a
     *     backtick command. The first of textPrefixes() to read clean is picked. When none does,
     *     the input is a template if such a `</` was lexed as code, or if one of the readings in
     *     3 is a template's (see templatePrefixes()). None of these starts is tried, and the
     *     input is no template by this rule, when the one thing wrong is a keyword cut at the
     *     start (`turn 'x';`), or when the input opens with a quote, whatever backslashes are
     *     before it, which opens a string rather than closes one.
     *  5. Otherwise the fragment reading stands.
     *
     * Before 2 and 3, the input may start inside a docblock: its lines up to a `*` + `/` on a
     * line of its own start with `*` (see docblockTailLength()) and a sign that they are no PHP
     * starts among them (see 'signAt' in readFragment()). That tail is cut off and the rest is a
     * PHP fragment, as the text may hold what no prefix reads past (a `/*`, a `**` + `/` glob).
     * Not so when the fragment reading is broken and 3 picks a string that closes after the
     * tail: the tail is then text of that string (`*` + `/5', $x);`).
     *
     * A `#!` line (after any byte order mark) followed by an open tag is the one exception: it
     * stays a fragment, so the `#!` line is a comment as it always was here, and the tag after
     * it does not make the input a template.
     *
     * @param  string  $code  Set to what follows the docblock tail when the input starts with one
     * @param  list<\PhpToken>|null  $tokens  Set to the tokens of the prefix and input when the
     *                                       reading picked was the last one lexed (the fragment
     *                                       reading when no other was) and they are one piece,
     *                                       so the caller need not lex it again; else null
     */
    private static function fragmentPrefix(string &$code, ?array &$tokens = null): string
    {
        $tokens = null;

        if (preg_match('/^(?:\xEF\xBB\xBF)?#![^\n]*\n\s*<\?/', $code) === 1) {
            return '<?php ';
        }

        $fragment = self::readFragment('<?php ', $code);

        if ($fragment['template']) {
            return '<?php ?>';
        }

        $firstLineEnd = strcspn($code, "\r\n");
        $tail = $fragment['signAt'] === PHP_INT_MAX ? 0 : self::docblockTailLength($code);
        $tail = $fragment['signAt'] < $tail ? $tail : 0;

        $templatePrefixes = $tail === 0 && ($fragment['broken'] || ($fragment['words'] && $fragment['unclosed']))
            ? self::templatePrefixes($code, $firstLineEnd) : [];

        if (! $fragment['broken'] && $fragment['words'] && $fragment['unclosed'] && $tail === 0) {
            $fragment['tokens'] = null; // only one token list alive at a time
            $firstLine = substr($code, 0, $firstLineEnd);
            $closers = array_filter(
                ["<?php '" => "'", '<?php "' => '"'],
                static fn (string $closer): bool => ! self::cannotWin($firstLine, $closer, PHP_INT_MAX, PHP_INT_MAX)
            );
            $markupAt = -1;
            $prefix = self::firstCleanPrefix($code, array_keys($closers), $firstLineEnd, $tokens, $markupAt);

            if ($markupAt > $firstLineEnd && in_array($prefix, $templatePrefixes, true)) {
                $tokens = null;

                return '<?php ?>';
            }

            if ($prefix !== null) {
                return $prefix;
            }
        }

        if (! $fragment['broken'] && $fragment['closingTag'] && $tail === 0) {
            $fragment['tokens'] = null;
            $prefix = self::firstCleanPrefix($code, self::heredocPrefix($code, $firstLineEnd, self::HEREDOC_END), PHP_INT_MAX, $tokens);

            if ($prefix !== null) {
                return $prefix;
            }
        }

        if (! $fragment['broken']) {
            $code = substr($code, $tail);
            $tokens = $tail === 0 ? $fragment['tokens'] : null;

            return '<?php ';
        }

        $lateTemplate = $fragment['lateTemplate'];
        $attribute = $fragment['attribute'];
        $cutKeyword = $fragment['cutKeyword'];
        // The tokens of the last reading lexed, kept in case it is the one picked, and dropped
        // before another reading is lexed: only one token list alive at a time.
        $heldPrefix = '<?php ';
        $held = $fragment['tokens'];
        unset($fragment);
        $best = null;
        $bestNewlines = PHP_INT_MAX;
        $bestHead = PHP_INT_MAX;
        $template = []; // the prefixes whose reading is a template's

        foreach (["<?php '" => "'", '<?php "' => '"', '<?php /* ' => '*/'] as $prefix => $closer) {
            if (self::cannotWin($code, $closer, $bestNewlines, $bestHead)) {
                continue;
            }

            // Drop the tokens of the readings lexed before this one.
            $heldPrefix = $held = null;
            unset($reading);
            $reading = self::readFragment($prefix, $code, true);
            $head = $reading['head'];

            if ($reading['markupAt'] > $firstLineEnd && in_array($prefix, $templatePrefixes, true)) {
                $template[] = $prefix;
            }

            if ($head === null || $reading['broken'] || $reading['adjacent']
                || $reading['newlines'] > $bestNewlines || ($reading['newlines'] === $bestNewlines && $head >= $bestHead)
                || ($closer === '*/'
                    ? str_contains(substr($code, 0, $head), '/*')
                    : ! $reading['statement'])) {
                continue;
            }

            $best = $prefix;
            $bestNewlines = $reading['newlines'];
            $bestHead = $head;
            $heldPrefix = $prefix;
            $held = $reading['tokens'];
        }

        if ($tail > 0 && ($best === null || $bestHead <= $tail)) {
            $code = substr($code, $tail);

            return '<?php ';
        }

        $textStep = ! $lateTemplate && ! $cutKeyword && preg_match('/\A\s*+\\\\*+[\'"`]/', $code) !== 1;
        // A template's reading gives way to 4 only when 4 runs; otherwise it stands.
        $best = $textStep && in_array($best, $template, true) ? null : $best;

        if ($best === null && $textStep) {
            $heldPrefix = $held = null;
            unset($reading);
            $prefix = self::firstCleanPrefix($code, self::textPrefixes($code, $firstLineEnd), PHP_INT_MAX, $tokens);

            if ($prefix !== null) {
                return $prefix;
            }

            $lateTemplate = $attribute || $template !== [];
        }

        $picked = $best ?? ($lateTemplate ? '<?php ?>' : '<?php ');
        $tokens = $picked === $heldPrefix ? $held : null;

        return $picked;
    }

    /**
     * The first of $prefixes after which code reads clean, or null when it does after none: the
     * string, comment, heredoc or command the prefix opens closes, within the first $maxHead
     * bytes of code, and what follows is PHP with a statement in it, nothing side by side, no
     * other sign of text and nothing left open at the end (see readFragment()). After a `//`
     * comment there is no markup lexed as code either, as the first line is then a template's
     * text, nor a word of text before a `)` or `]` first thing (`requirement);`), as the first
     * line then goes on into it. A `)` or `]` that closes what the cut started inside is fine
     * after anything else: a comment in an array or a closure is followed by its end.
     *
     * @param  iterable<string>  $prefixes
     * @param  list<\PhpToken>|null  $tokens  Set to the tokens of that prefix and code when they
     *                                       are one piece
     * @param  int  $markupAt  Set to the 'markupAt' of that reading, or -1
     */
    private static function firstCleanPrefix(string $code, iterable $prefixes, int $maxHead, ?array &$tokens, int &$markupAt = -1): ?string
    {
        $markupAt = -1;

        foreach ($prefixes as $prefix) {
            $reading = self::readFragment($prefix, $code, true);

            // Two operands side by side set 'signAt'.
            if (! ($prefix === '<?php //' && ($reading['markupAt'] >= 0 || $reading['cutWord'])) && $reading['head'] !== null && $reading['head'] <= $maxHead && ! $reading['broken']
                && $reading['statement'] && ! $reading['unclosed'] && $reading['signAt'] === PHP_INT_MAX) {
                $tokens = $reading['tokens'];
                $markupAt = $reading['markupAt'];

                return $prefix;
            }

            unset($reading); // only one token list alive at a time
        }

        return null;
    }

    /**
     * The prefixes that start code inside text other than a quoted string or block comment, the
     * likeliest first, each only when code may hold what closes that text:
     *  - a heredoc whose label has HEREDOC_END after it;
     *  - a `//` comment (a `#` one reads the same), when there is a line after the first and no
     *    close tag on the first, which would end the comment. Nor when the first line reads as
     *    code: it opens a heredoc or nowdoc, whose body the next lines are, or ends with a `;`,
     *    `{` or `}`. Nor when the rest is a single word and its `;` (`Relax;`), which is as
     *    likely the end of a sentence as a statement;
     *  - a heredoc whose label has HEREDOC_END_IN_LIST after it;
     *  - a backtick command.
     *
     * @param  int  $firstLineEnd  The offset of the first line end in code, or its length
     * @return \Generator<int, string>
     */
    private static function textPrefixes(string $code, int $firstLineEnd): \Generator
    {
        yield from self::heredocPrefix($code, $firstLineEnd, self::HEREDOC_END);

        $firstLine = rtrim(substr($code, 0, $firstLineEnd));

        if ($firstLineEnd < strlen($code) && ! str_contains($firstLine, '?>')
            && preg_match('/<<<[ \t]*+[\'"]?[a-z_]/i', $firstLine) !== 1 && ! in_array(substr($firstLine, -1), [';', '{', '}'], true)
            && preg_match('/\G\s*+[a-z_]\w*+\s*+;\s*+\z/i', $code, $match, 0, $firstLineEnd) !== 1) {
            yield '<?php //';
        }

        yield from self::heredocPrefix($code, $firstLineEnd, self::HEREDOC_END_IN_LIST);

        if (str_contains($code, '`')) {
            yield '<?php `';
        }
    }

    /**
     * The prefix that starts code inside the heredoc closed by the first line that starts with a
     * label and then what the pattern $after matches, if any. It opens a nowdoc, as the text may
     * hold anything. A label is in capitals here, as `return;` or `null,` on a line of its own is
     * code. It is none, but a constant, when the code before it goes on: after a `,`, `(`, `[`,
     * `|`, `&`, `=`, `=>` or `??`, unless that is on the first line, which may be text. Nor is it
     * one when a heredoc with that label opens earlier in code.
     *
     * @param  int  $firstLineEnd  The offset of the first line end in code, or its length
     * @return list<string>
     */
    private static function heredocPrefix(string $code, int $firstLineEnd, string $after): array
    {
        // (*ANYCRLF) lets `^` match after a lone "\r" too, which ends a line for PHP.
        if (preg_match('/(*ANYCRLF)^[ \t]*+([A-Z_][A-Z0-9_]*+)(?='.$after.')/m', $code, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }

        $label = $match[1][0];
        $before = rtrim(substr($code, 0, $match[0][1]));
        $goesOn = strlen($before) > $firstLineEnd && preg_match('/[,(\[|&=]\z|=>\z|\?\?\z/', substr($before, -2)) === 1;

        return $goesOn || preg_match('/<<<[ \t]*+[\'"]?'.$label.'\b/', $before) === 1 ? [] : ["<?php <<<'{$label}'\n"];
    }

    /**
     * Whether code may start inside a quoted HTML attribute (`1">`): its first line holds a `"`
     * and then a `>` that ends a tag, with no `<` or other `>` before it. The `>` of `->` and
     * `=>` ends none, nor does one that compares: after a `]`, `)` or whitespace, as in
     * `$u["n"] > 1`, or before a `=`. Not when a line closes a heredoc either (see
     * heredocPrefix()): the attribute is then in the heredoc's text, and PHP follows it.
     */
    private static function startsInAttribute(string $code): bool
    {
        if (preg_match('/\A[^<>"\r\n]*+"[^<>\r\n]*+(?<![-=\])\s])>(?!=)/', $code) !== 1) {
            return false;
        }

        $firstLineEnd = strcspn($code, "\r\n");

        return self::heredocPrefix($code, $firstLineEnd, self::HEREDOC_END) === []
            && self::heredocPrefix($code, $firstLineEnd, self::HEREDOC_END_IN_LIST) === [];
    }

    /**
     * Which of the prefixes `<?php '` and `<?php "` may open a string that is really the rest of
     * a template's: of a quoted attribute, whose tag ends on the first line (`btn" id="x" >`)
     * and has text at most before a Blade echo, a tag or a directive such as `@if`; or of a
     * string in a Blade echo, with only `)`, `]` and whitespace before its `}}` or `!!}`
     * (`Save') }}`) and no `;`, `,` or closing bracket after it, as nested matches have. See
     * TEMPLATE_QUOTE. The quote is the first `'` or `"` on the first line that no `\` escapes.
     * PHP may look the same (`"{$a['x']}}"`, a comment that quotes Blade), so the reading after
     * such a prefix is a template's only when it also lexes markup as code after the first
     * line; see fragmentPrefix().
     *
     * None when a line after the first may close a heredoc (see MAYBE_HEREDOC_END): the
     * fragment may then start in the heredoc's text, with PHP after it.
     *
     * @param  int  $firstLineEnd  The offset of the first line end in code, or its length
     * @return list<string>
     */
    private static function templatePrefixes(string $code, int $firstLineEnd): array
    {
        $prefixes = [];

        foreach (["<?php '" => "'", '<?php "' => '"'] as $prefix => $quote) {
            $close = self::quoteEnd($code, $quote);

            if ($close !== null && $close < $firstLineEnd && preg_match(self::TEMPLATE_QUOTE, $code, $match, 0, $close) === 1) {
                $prefixes[] = $prefix;
            }
        }

        return $prefixes === [] || preg_match(self::MAYBE_HEREDOC_END, $code, $match, 0, $firstLineEnd) === 1 ? [] : $prefixes;
    }

    /**
     * The length of the docblock tail code starts with, its closer included, or 0 when it does
     * not start with one. Every line of a tail starts with `*`, and its closer, the first
     * `*` + `/` that is not the end of a `**` + `/` glob (one with more of a path after it), has
     * only `*` before it on its line.
     */
    private static function docblockTailLength(string $code): int
    {
        if (preg_match('/(?<!\*)\*\/|\*\*\/(?![\w*.{\[])/', $code, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return 0;
        }

        $length = $match[0][1] + strlen($match[0][0]);
        $tail = ltrim(substr($code, 0, $length));

        return preg_match('/^(?![ \t]*+\*)/m', $tail) === 0 && preg_match('/^[ \t]*+\*++\/\z/m', $tail) === 1 ? $length : 0;
    }

    /**
     * Whether the start-inside reading whose string or comment $closer closes can be ruled out
     * without lexing it, from facts about it that hold however it lexes, so that fragmentPrefix()
     * picks what it would pick having lexed it:
     *  - the input holds no $closer: the string or comment never closes;
     *  - `'`: the string `<?php '` opens closes at the first `'` that no `\` escapes, or never,
     *    as a single-quoted string reads nothing else; it is out when it never closes or holds
     *    only whitespace;
     *  - `"`: with only whitespace before the first `"` in the input, the string closes there
     *    and is out for the same reason;
     *  - a comment: the one `<?php /* ` opens closes at the first `*` + `/` (the prefix's `/*`
     *    is followed by a space), and is out when a `/*` comes before that closer's end;
     *  - with a reading already chosen that has no line break in its strings ($bestNewlines
     *    0), one whose string or comment closes no sooner ($bestHead) has as many line breaks
     *    at the least and loses: the comment closing as above, a `"` string at a `"` no
     *    sooner than the first in the input.
     */
    private static function cannotWin(string $code, string $closer, int $bestNewlines, int $bestHead): bool
    {
        if ($closer === "'") {
            $close = self::quoteEnd($code, "'");

            // The `'` reading is tried first, while no reading has been chosen.
            return $close === null || trim(substr($code, 0, $close)) === '';
        }

        $at = strpos($code, $closer);

        if ($at === false) {
            return true;
        }

        $head = $at + strlen($closer);

        if ($closer === '*/' ? str_contains(substr($code, 0, $head), '/*') : trim(substr($code, 0, $at)) === '') {
            return true;
        }

        return $bestNewlines === 0 && $head >= $bestHead;
    }

    /**
     * The offset of the $quote (`'` or `"`) that closes a string whose text code starts with: the
     * first one no `\` escapes, a `\` escaping whatever byte follows it. Null when none does.
     */
    private static function quoteEnd(string $code, string $quote): ?int
    {
        $length = strlen($code);

        for ($i = strcspn($code, $quote.'\\'); $i < $length; $i += 2 + strcspn($code, $quote.'\\', min($i + 2, $length))) {
            if ($code[$i] === $quote) {
                return $i;
            }
        }

        return null;
    }

    /**
     * How code reads after $prefix, from one pass over its tokens:
     *  - 'head': the offset in code just past the string, comment, heredoc or backtick command
     *    the prefix opens, or null when there is none or it never closes (a `//` comment ends
     *    with its line);
     *  - 'broken': whether something no PHP has is lexed as code: a `<?` (a `<` or `<<` right
     *    before a token starting with `?`), a `*` + `/` (a `*` or `**` right before a `/` or
     *    `/=`; a `/` that starts a comment is fine), a `</` (likewise) when code may start
     *    inside a quoted HTML attribute (see startsInAttribute()), or a quote or backtick opening a string or
     *    command after an operand (a name, number, variable, string or `]`, with only
     *    whitespace and comments between). Any other `</` may be HTML further on;
     *  - 'closingTag': whether a `</` is lexed as code, a break or not;
     *  - 'attribute': whether one is, and is a break;
     *  - 'markupAt': the offset in code of the last one, or of the last `{{` or `{!!`, which
     *    opens an echo in Blade, or Blade directive alone on its line (see isLoneDirectiveAt()),
     *    or -1 when there is none;
     *  - 'cutWord': whether the code's first token is a name in lower case letters that is no
     *    constant PHP has (`true`, `null`, `self` …), and its second a `)` or `]`: a word of
     *    text, not a constant ending an argument list or array;
     *  - 'template': whether the reading is a template's (see fragmentPrefix()), before it has
     *    broken: a `<?` lexed as code, or a `//` or `#` comment holding an open tag and ended
     *    by a `?>` after two operands side by side. An open tag is `<?php` (any case) before
     *    whitespace or the end, `<?=`, or any `<?` when short_open_tag is on;
     *  - 'lateTemplate': whether a string opened after an operand holds an open tag, or either
     *    sign above (the comment one after a break of any kind) came after the reading broke.
     *    Not when a keyword cut at the start accounts for it;
     *  - 'cutKeyword': whether the one thing wrong is a keyword cut at the start (`turn 'x';`):
     *    a string or backtick command follows the first word, nothing else is broken or side by
     *    side, every string closes and there is a statement, where prose goes on as prose (`It's <?php … ?> That's
     *    all`);
     *  - 'statement': whether a `;`, `{` or `}` is lexed as code, outside any string, after
     *    the head (anywhere in the fragment reading, which has none);
     *  - 'adjacent': whether two operands stand side by side in code (see $adjacent);
     *  - 'words': whether they do other than as the first two tokens, where a keyword cut at
     *    the start leaves a word beside the next one (`eturn foo(`);
     *  - 'unclosed': whether a string, heredoc or backtick command, or a brace in one, is left
     *    open at the end;
     *  - 'signAt': the offset in code of the first sign that the text there is no PHP, or
     *    PHP_INT_MAX when there is none: the token before a break (a `<?` aside), before the
     *    second of two operands side by side, before a `!` or one of FRAGMENT_KEYWORDS right
     *    after an operand, or before a variable after a name after a `*` (`* see $x`); a keyword
     *    no string follows before a quote (`class's`); or a `"`, backtick or heredoc left open
     *    at the end;
     *  - 'newlines': the line breaks inside quoted strings that close (not in one cut off at
     *    the end, nor in heredocs, nowdocs, backtick commands or comments);
     *  - 'tokens': the tokens of prefix and code when they are one piece (see TokenPieces),
     *    else null: more than a piece is never held.
     *
     * With $outOnce, for a start-inside reading, the pass stops as soon as the reading is broken
     * or has two operands side by side: fragmentPrefix() rules it out then whatever the rest
     * holds, so the other entries are left as far as they got.
     *
     * @return array{head: ?int, broken: bool, closingTag: bool, attribute: bool, markupAt: int, cutWord: bool, template: bool, lateTemplate: bool, cutKeyword: bool, statement: bool, adjacent: bool, words: bool, unclosed: bool, signAt: int, newlines: int, tokens: list<\PhpToken>|null}
     */
    private static function readFragment(string $prefix, string $code, bool $outOnce = false): array
    {
        $source = $prefix.$code;
        $onePiece = strlen($source) <= TokenPieces::WINDOW;
        $tokens = [];
        $base = strlen($prefix);
        $openTag = filter_var(ini_get('short_open_tag'), FILTER_VALIDATE_BOOLEAN) ? '/<\?/' : '/<\?(?:=|php(?:\s|$))/i';
        $operands = [
            T_STRING => true, T_NAME_QUALIFIED => true, T_NAME_FULLY_QUALIFIED => true, T_NAME_RELATIVE => true,
            T_LNUMBER => true, T_DNUMBER => true, T_VARIABLE => true, T_CONSTANT_ENCAPSED_STRING => true,
            93 => true, // `]`; not `)`, as `if ($a) 'x';` is PHP
        ];
        $names = [T_STRING => true, T_NAME_QUALIFIED => true, T_NAME_FULLY_QUALIFIED => true, T_NAME_RELATIVE => true];
        $head = null;
        $breaks = 0; // how many times something no PHP has was lexed as code
        $inAttribute = self::startsInAttribute($code);
        $closingTag = false;
        $markupAt = -1; // where the last markup lexed as code starts
        $cutWord = false; // whether code starts with a word in lower case and a `)` or `]`
        $firstWord = ''; // the code's first token, when it is a name
        $template = false;
        $lateTemplate = false;
        $statement = false; // whether a `;`, `{` or `}` is lexed as code, after the head if there is one
        // Whether two operands stand side by side (`See https`), which no PHP has either, but
        // which does not break the fragment reading: it decides whether a close tag ending a
        // line comment makes a template, and rules out a start-inside reading.
        // A name before a variable is a type (`int $a`), a `]` before anything may end an
        // attribute (`#[A] int $a`), and a name may follow a name in a typed constant
        // (`const int A`), up to its `=` or `;`. Only in code: `"$a$b"` is PHP.
        $adjacent = false;
        $sideBySide = false; // whether two do other than as the first two tokens
        // Whether they do, or an operand stands before a `!` or a keyword that starts something
        // (`Done!`, `the class`), or a name between a `*` and a variable (`* see $x`).
        $prose = false;
        $inConst = false;
        $last = 0; // what the last token other than whitespace or a comment was: 1 a name, 2 another operand, 3 `]`, 4 a keyword no string follows, 0 anything else
        $factor = false; // whether it came after a `*`
        $words = -1; // how many tokens other than whitespace and comments came before this one, the open tag aside
        $cut = false; // whether a string or backtick command follows the first word, as after a keyword cut at the start
        $unclosed = false; // whether a `'` string never closes; at the end, whether anything does not
        $lastAt = $base; // where the last token other than whitespace or a comment starts
        $signAt = PHP_INT_MAX; // where the first sign that the text is no PHP starts
        $newlines = 0;
        $newlinesAt = []; // per depth of an open `"`, the line breaks counted before it opened
        // Open strings, heredocs and, inside them, braces, innermost last: each entry is the
        // position it opened at times 4 plus its kind, 0 for `"`, 1 for a backtick, 2 for a
        // heredoc, 3 for a brace. Ints only, to keep a deep stack small.
        $open = [];
        // The depth at which a `"` string opened after an operand sits on $open, or -1.
        $glued = -1;
        $depth = 0;
        $kind = -1; // the kind of the innermost entry on $open, -1 when it is empty
        $prevId = 0;
        $prevEnd = -1; // where the previous token ends, when it is a `<`, `<<`, `*`, `**` or `//` or `#` comment
        $prevText = '';

        foreach (TokenPieces::of($source) as $tokens) {
            foreach ($tokens as $token) {
                if ($outOnce && ($breaks > 0 || $adjacent)) {
                    break 2;
                }

                $id = $token->id;
                $pos = $token->pos;

                if ($prevEnd === $pos) {
                    // Evidence of a template met after the reading has broken may come from a
                    // shifted quote instead, so it only counts when no other reading does.
                    if ($prevId === T_COMMENT) {
                        if (($breaks > 0 || $adjacent) && $id === T_CLOSE_TAG && preg_match($openTag, $prevText) === 1) {
                            $lateTemplate = $lateTemplate || $breaks > 0;
                            $template = $template || $breaks === 0;
                        }
                    } elseif (($prevId === 60 || $prevId === T_SL) && str_starts_with($token->text, '?')) { // `<`
                        $lateTemplate = $lateTemplate || $breaks > 0;
                        $template = $template || $breaks === 0;
                        $breaks++; // a template, or not the first break, so no $signAt
                    } elseif ($id === 47 || $id === T_DIV_EQUAL) { // a `/` after `*`, `**`, `<` or `<<`
                        $html = $prevId === 60 || $prevId === T_SL;
                        $closingTag = $closingTag || $html;
                        $markupAt = $html ? $pos - $base : $markupAt;

                        if (! $html || $inAttribute) {
                            $breaks++;
                            $signAt = min($signAt, $lastAt - $base);
                        }
                    }
                }

                $prevEnd = -1;

                if ($id === T_WHITESPACE) {
                    continue;
                }

                if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                    $text = $token->text;

                    if ($id === T_COMMENT && (str_starts_with($text, '#') || str_starts_with($text, '//'))) {
                        $prevId = T_COMMENT;
                        $prevText = $text;
                        $prevEnd = $pos + strlen($text);
                        $head = $pos < $base ? $prevEnd - $base : $head;
                    } elseif ($pos < $base && $id === T_COMMENT && self::isClosedComment($text) && $pos + strlen($text) > $base) {
                        $head = $pos + strlen($text) - $base;
                    }

                    continue;
                }

                $closesQuote = $id === 34 && $kind === 0;

                if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE || ($id === 34 && ! $closesQuote)) {
                    $text = $token->text;
                    // A piece of string text can be empty (`"$a["b c"]`).
                    $unclosedSingle = $id === T_ENCAPSED_AND_WHITESPACE && $depth === 0 && preg_match('/^b?\'/i', $text) === 1;
                    $opens = $id !== T_ENCAPSED_AND_WHITESPACE || $unclosedSingle;
                    $unclosed = $unclosed || $unclosedSingle;

                    if ($last === 4 && $opens) {
                        $signAt = min($signAt, $lastAt - $base);
                    } elseif ($last !== 0 && $opens) {
                        $breaks++;
                        $signAt = min($signAt, $lastAt - $base);
                        $cut = $cut || ($words === 1 && $last === 1);

                        if ($id === 34) {
                            $glued = $depth + 1;
                        } elseif (preg_match($openTag, $text) === 1) {
                            $lateTemplate = true;
                        }
                    } elseif ($glued !== -1 && $id === T_ENCAPSED_AND_WHITESPACE && $depth >= $glued && preg_match($openTag, $text) === 1) {
                        $lateTemplate = true;
                    }

                    if ($id !== 34 && ! $unclosedSingle && ($opens || $kind === 0)) {
                        $newlines += substr_count($text, "\n");
                    }

                    if ($id === T_CONSTANT_ENCAPSED_STRING && $pos < $base && $pos + strlen($text) > $base) {
                        $head = $pos + strlen($text) - $base;
                    }
                }

                if ($id === 96 && $kind !== 1 && $last !== 0 && $last !== 4) { // a backtick after an operand
                    $breaks++;
                    $signAt = min($signAt, $lastAt - $base);
                    $cut = $cut || ($words === 1 && $last === 1);
                }

                if ($closesQuote || ($id === 96 && $kind === 1)
                    || ($id === T_END_HEREDOC && $kind === 2) || ($id === 125 && $kind === 3)) { // `"`, backtick, `}`
                    $start = array_pop($open) >> 2;
                    $depth--;
                    $head = $start < $base && $id !== 125 ? $pos + strlen($token->text) - $base : $head;
                    $glued = $glued > $depth ? -1 : $glued;
                    $kind = $open === [] ? -1 : $open[count($open) - 1] & 3;
                } elseif ($id === 34 || $id === 96 || $id === T_START_HEREDOC
                    || ($depth > 0 && ($id === 123 || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES))) { // `{`
                    $kind = match ($id) {
                        34 => 0, 96 => 1, T_START_HEREDOC => 2, default => 3
                    };
                    $newlinesAt[$depth] = $newlines;
                    $open[] = $pos << 2 | $kind;
                    $depth++;
                } elseif ($depth === 0 && ($head !== null || ! $outOnce) && ($id === 59 || $id === 123 || $id === 125)) { // `;`, `{`, `}`
                    $statement = true;
                }

                // A word in lower case that closes a bracket first thing (`requirement);`).
                $firstWord = $words === 0 && $id === T_STRING ? $token->text : $firstWord;
                $cutWord = $cutWord || ($words === 1 && ($id === 41 || $id === 93) // `)`, `]`
                    && preg_match('/\A[a-z]++\z/', $firstWord) === 1 && ! in_array($firstWord, ['true', 'false', 'null', 'self', 'parent'], true));

                if (($id === 123 && preg_match('/\G\{(?:\{|!!)/', $source, $match, 0, $pos) === 1)
                    || ($id === 64 && $depth === 0 && self::isLoneDirectiveAt($source, $pos, $base))) { // `{`, `@`
                    $markupAt = $pos - $base;
                }

                $mayPrecedeString = self::FRAGMENT_KEYWORDS[$id] ?? null;

                if (($last === 1 || $last === 2) && ($kind === -1 || $kind === 3)) {
                    $beside = (isset($names[$id]) || $id === T_LNUMBER || $id === T_DNUMBER || $id === T_VARIABLE)
                        && ! ($last === 1 && ($id === T_VARIABLE || ($inConst && isset($names[$id]))));
                    $adjacent = $adjacent || $beside;
                    $sideBySide = $sideBySide || ($beside && $words > 1);

                    if ($beside || $id === 33 || ($factor && $id === T_VARIABLE) || ($mayPrecedeString !== null && ! $inConst)) { // `!`
                        $prose = true;
                        $signAt = min($signAt, $lastAt - $base);
                    }
                }

                $inConst = $id === T_CONST || ($inConst && $id !== 61 && $id !== 59); // up to `=` or `;`
                $last = match (true) {
                    isset($names[$id]) => 1,
                    $id === 93 => 3,
                    isset($operands[$id]) || $closesQuote => 2,
                    $mayPrecedeString === false => 4,
                    default => 0,
                };
                $factor = $prevId === 42 || $prevId === T_POW; // `*`
                $words++;
                $prevId = $id;
                $lastAt = $pos;

                if ($id === 60 || $id === T_SL || $id === 42 || $id === T_POW) {
                    $prevEnd = $pos + strlen($token->text);
                }
            }
        }

        // A `"` string still open at the end is cut off there: what it holds does not count.
        foreach ($open as $i => $entry) {
            if (($entry & 3) === 0) {
                $newlines = $newlinesAt[$i];

                break;
            }
        }

        $unclosed = $unclosed || $open !== [];
        $signAt = min($signAt, $open === [] ? PHP_INT_MAX : ($open[0] >> 2) - $base);
        $cutKeyword = $cut && $breaks === 1 && ! $prose && ! $unclosed && $statement;

        return [
            'head' => $head, 'broken' => $breaks > 0, 'closingTag' => $closingTag, 'attribute' => $closingTag && $inAttribute,
            'markupAt' => $markupAt, 'cutWord' => $cutWord,
            'template' => $template, 'lateTemplate' => $lateTemplate && ! $cutKeyword, 'cutKeyword' => $cutKeyword,
            'statement' => $statement, 'adjacent' => $adjacent, 'words' => $sideBySide, 'unclosed' => $unclosed,
            'signAt' => $signAt, 'newlines' => $newlines, 'tokens' => $onePiece ? $tokens : null,
        ];
    }

    /**
     * Whether the `@` at $pos in source starts a Blade directive with no arguments on a line of
     * its own (`@php`, `@endforeach`): only spaces or tabs stand between it and the line's start
     * (or $base, where code starts) and between its word and the line's end. In PHP an `@`
     * silences an expression, which does not end at a bare word and a line break.
     */
    private static function isLoneDirectiveAt(string $source, int $pos, int $base): bool
    {
        if (preg_match('/\G@[a-z]\w*+[ \t]*+(?:[\r\n]|\z)/i', $source, $match, 0, $pos) !== 1) {
            return false;
        }

        // Back over the spaces and tabs before it, which no other `@` shares.
        $i = $pos - 1;

        while ($i >= $base && ($source[$i] === ' ' || $source[$i] === "\t")) {
            $i--;
        }

        return $i < $base || $source[$i] === "\n" || $source[$i] === "\r";
    }

    /**
     * Whether a block comment's text ends with its closer: `/*` + `/` does not.
     */
    private static function isClosedComment(string $text): bool
    {
        return strlen($text) >= 4 && str_ends_with($text, '*/');
    }

    /**
     * The index of the first token from $j on that is not whitespace, a comment or part of an
     * attribute group. Inside a group only `#[`, `[` and `]` count, so a bracket in a string or
     * a comment there is inert. $depth is how many of them are open, at $j and on return: more
     * than 0 when the tokens end inside a group.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function skipToDeclaration(array $tokens, int $j, int &$depth): int
    {
        $count = count($tokens);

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
     * Only a token that is punctuation counts as a bracket or comma: the literal text of an
     * interpolated string, backtick string or heredoc (`"{$x})"`) is one token whatever it
     * holds, and is kept as part of the parameter.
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

        // Lexed a piece at a time, and no further than the list: a multi-megabyte method does not
        // fit in memory_limit=128M as tokens (#314).
        foreach (TokenPieces::of('<?php '.$methodSignature) as $tokens) {
            foreach ($tokens as $token) {
                // A single character token's id is its byte; string text (T_ENCAPSED_AND_WHITESPACE)
                // and the like are never punctuation, whatever they hold.
                $text = $token->id < 256 || $token->is([T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])
                    ? $token->text
                    : '';

                if ($depth === 0) {
                    // Skip everything before the list opens, attribute groups included.
                    if ($attributeDepth > 0) {
                        if ($text === '[' || $text === '#[') {
                            $attributeDepth++;
                        } elseif ($text === ']') {
                            $attributeDepth--;
                        }
                    } elseif ($text === '#[') {
                        $attributeDepth = 1;
                    } elseif ($text === '(') {
                        $depth = 1;
                    }

                    continue;
                }

                if (in_array($text, $openers, true)) {
                    $depth++;
                } elseif (in_array($text, $closers, true)) {
                    $depth--;

                    if ($depth === 0) {
                        break 2;
                    }
                } elseif ($depth === 1 && $text === ',') {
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
     * start only: it is one when it opens (after a byte order mark and whitespace, either
     * optional) with `<?` (`<?php`,
     * `<?=`, a short tag) or with markup (`<` then a letter, `!` or `/`, as in `<div>` or
     * `<!DOCTYPE html>`). A tag anywhere else, even one starting a line, does not count here:
     * in a fragment it is usually inside a string or a heredoc, such as a stub's `<?php` line.
     * fragmentPrefix() decides how other input reads, and takes it for a template only when a
     * tag in it would be lexed as code, or swallowed by prose: a string opened by an apostrophe
     * or a `//` or `#` comment that the tag's `?>` ends; or when it starts inside a quoted HTML
     * attribute and has a `</` further on (see startsInAttribute()), or inside an attribute or a
     * string in a Blade echo and has markup after its first line (see templatePrefixes()).
     */
    private static function isFileOrTemplate(string $code): bool
    {
        return preg_match('/^(?:\xEF\xBB\xBF)?\s*<(?:\?|[a-zA-Z!\/])/', $code) === 1;
    }

    /**
     * Run a FileParser stripper over code that may be a tagless PHP fragment.
     *
     * FileParser decides by its own rule, a tag anywhere means a file, and otherwise puts
     * `<?php ` in front. The cases below hand it a tag up front so that rule never applies:
     *  - input that opens with `<?` (a byte order mark and whitespace aside) is a file and is
     *    passed through as it is;
     *  - other markup (see isFileOrTemplate()) gets `<?php ?>` in front, so it lexes as inline
     *    HTML even with no tag of its own (`<style>#main {}</style>` has no comment in it), and
     *    those characters are taken off the result again;
     *  - anything else gets the prefix fragmentPrefix() picks, taken off again: `<?php ` for
     *    PHP code, `<?php ?>` for a template with leading text, or `<?php ` and a quote, a
     *    backtick or a heredoc's first line for a fragment that starts inside one. FileParser's
     *    rule would read `if ($a) { $t = '<?php'; }` as inline HTML up to that string. For a
     *    fragment that starts inside a comment, the prefix's `/*` or `//` is stripped with the
     *    rest of the comment, so only its `<?php ` is taken off.
     *
     * @param  callable(string): string  $strip
     */
    private static function stripAsPhp(string $code, callable $strip): string
    {
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*<\?/', $code) === 1) {
            return $strip($code);
        }

        $prefix = self::isFileOrTemplate($code) ? '<?php ?>' : self::fragmentPrefix($code);
        $result = $strip($prefix.$code);
        $kept = $prefix === '<?php /* ' || $prefix === '<?php //' ? '<?php ' : $prefix;

        // The stripper keeps an opening and closing tag and any string as they are, so what is
        // left of the prefix comes back intact; should it ever not, the result is returned
        // whole rather than cut short.
        return str_starts_with($result, $kept) ? substr($result, strlen($kept)) : $result;
    }

    /**
     * Count method parameters.
     */
    public static function countMethodParameters(string $methodSignature): int
    {
        return count(self::extractMethodParameters($methodSignature));
    }
}
