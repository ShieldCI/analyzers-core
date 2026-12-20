<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

use ShieldCI\AnalyzersCore\ValueObjects\CodeSnippet;

/**
 * Utility for parsing and analyzing file contents.
 */
class FileParser
{
    /**
     * A namespace name: identifier segments joined by backslashes. Matched against token text
     * because a segment may be a reserved word (`namespace Match;`), which lexes as that
     * keyword's token rather than T_STRING.
     */
    private const NAMESPACE_NAME = '/^[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$/';

    /**
     * One member of a normalized import body: an optionally fully qualified name and an
     * optional `as` alias. Group 1 is the name without its leading backslash, group 2 the alias.
     * Neither may be the bare reserved word `as`, `insteadof`, `function` or `const` (any
     * case); a qualified name may still contain one as a segment (`As\Foo`).
     */
    private const IMPORT_MEMBER = '/^\\\\?(?!(?:as|insteadof|function|const)(?: |$))([A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*)(?: as (?!(?:as|insteadof|function|const)$)([A-Za-z_\x80-\xff][\w\x80-\xff]*))?$/i';

    /**
     * Names PHP reserves for its own classes and types, which no import may take as its alias,
     * explicit or implicit (`use X as Self;`, `use A\Int;`: "Cannot use ... because '...' is a
     * special class name"). Compared lowercase.
     */
    private const SPECIAL_CLASS_NAMES = ['bool', 'false', 'float', 'int', 'iterable', 'mixed', 'never', 'null', 'object', 'parent', 'self', 'static', 'string', 'true', 'void'];

    /**
     * Code tokens an import body may hold: names, the group's braces and commas, `as`, and
     * the `function` / `const` of a skipped import or group member. A namespace-relative
     * name (`namespace\Foo`) or any other keyword (`use X as Fn;`) makes the statement one
     * PHP rejects.
     */
    private const IMPORT_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR, T_AS, T_FUNCTION, T_CONST, '{', '}', ','];

    /**
     * A normalized group import body, `Prefix\{members}`. Group 1 is the prefix without its
     * leading backslash, group 2 the members.
     */
    private const IMPORT_GROUP = '/^\\\\?([A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*)\\\\\{(.*)\}$/';

    /**
     * Bytes of source the extractors of `use` statements lex whole, in one call, as fast as
     * ever; longer source is lexed in TokenPieces' windows, so that the tokens of a
     * multi-megabyte classmap are never all held (#323). Their walks cost more per piece than
     * those of declarations, which use TokenPieces' window throughout.
     */
    private const USE_LEXED_WHOLE_UP_TO = 524288;

    /**
     * The keywords declarations() reads. One lookup, as most tokens are none of these.
     */
    private const DECLARATION_KEYWORDS = [
        T_NAMESPACE => 'namespace', T_CLASS => 'class', T_INTERFACE => 'interface', T_TRAIT => 'trait', T_ENUM => 'enum',
    ];

    /**
     * Extract namespace from PHP file.
     *
     * Reads the first named `namespace` declaration from the tokenized source, so the word
     * "namespace" in a comment, string, heredoc or `namespace\relative` name is ignored.
     * Handles `namespace App;`, `namespace App ?>` and the braced `namespace App { ... }`
     * form, including reserved-word names such as `namespace Match;`; a global
     * `namespace { ... }` block declares no name and is skipped.
     */
    public static function extractNamespace(string $filePath): ?string
    {
        return self::findNamespace(self::piecesOfFile($filePath, 'namespace'));
    }

    /**
     * extractNamespace() for source already in hand, which may be a fragment without an open
     * tag (see rawPiecesOfSource()).
     */
    public static function extractNamespaceFromSource(string $code): ?string
    {
        return self::findNamespace(self::piecesOfSource($code, 'namespace'));
    }

    /**
     * Extract class name from PHP file.
     *
     * Returns the name of the first `class` declaration in the tokenized source. The word
     * "class" in a comment, string or heredoc is ignored, as are `Foo::class` and anonymous
     * `new class` expressions. Interfaces, traits and enums are not considered; for every
     * declaration of any kind use extractClassLikes().
     */
    public static function extractClassName(string $filePath): ?string
    {
        return self::className(self::piecesOfFile($filePath, 'class'));
    }

    /**
     * extractClassName() for source already in hand, which may be a fragment without an open
     * tag (see rawPiecesOfSource()).
     */
    public static function extractClassNameFromSource(string $code): ?string
    {
        return self::className(self::piecesOfSource($code, 'class'));
    }

    /**
     * Get fully qualified class name from file.
     *
     * Qualifies the class from extractClassName() with the namespace declaration that encloses
     * it, which in a multi-namespace file need not be the first one; a class inside a global
     * `namespace { ... }` block is returned unqualified.
     */
    public static function extractFullyQualifiedClassName(string $filePath): ?string
    {
        // Any file declaring a class mentions "class".
        return self::fullyQualifiedClassName(self::piecesOfFile($filePath, 'class'));
    }

    /**
     * extractFullyQualifiedClassName() for source already in hand, which may be a fragment
     * without an open tag (see rawPiecesOfSource()).
     */
    public static function extractFullyQualifiedClassNameFromSource(string $code): ?string
    {
        return self::fullyQualifiedClassName(self::piecesOfSource($code, 'class'));
    }

    /**
     * Extract use statements from file.
     *
     * Returns the trimmed source between `use` and `;` (or `?>`) for every import and trait `use`
     * statement, e.g. `Foo\Bar as Baz`, `function Foo\bar`, `Foo\{Bar, Baz}` or
     * `HasFactory`. A trait `use` with a conflict-resolution block stops at its `{`
     * (`use A, B { ... }` gives `A, B`); a rule in the block that starts with a trait method
     * named `use` (`use as protected foo;`) is not read as a statement. Each comment inside a statement
     * becomes a single space. Only a `use` that starts a statement counts (one after a label,
     * `foo: use A\B;`, does), so the word "use" in a comment, string or heredoc, a closure's
     * `use (...)` clause, and `use` as a name (`const USE`, `K::USE`, `foo(use: 1)`,
     * `namespace Use;`) are all ignored.
     *
     * For namespace-level class imports only, resolved to alias => class, use extractImports().
     *
     * @return array<string>
     */
    public static function extractUseStatements(string $filePath): array
    {
        return self::useStatements(self::rawPiecesOfFile($filePath, self::USE_LEXED_WHOLE_UP_TO, 'use'));
    }

    /**
     * extractUseStatements() for source already in hand, which may be a fragment without an
     * open tag (see rawPiecesOfSource()).
     *
     * @return array<string>
     */
    public static function extractUseStatementsFromSource(string $code): array
    {
        return self::useStatements(self::rawPiecesOfSource($code, self::USE_LEXED_WHOLE_UP_TO, 'use'));
    }

    /**
     * Extract the namespace-level class imports of a file, as alias => fully qualified name.
     *
     * Reads every `use` statement outside any class, interface, trait, enum or function body,
     * so trait `use` and a closure's `use (...)` clause are excluded. Comma lists and group
     * imports are expanded (`use App\{Models\User, Http\Kernel as K};` gives
     * `User => App\Models\User` and `K => App\Http\Kernel`), an `as` alias is honoured and the
     * implicit alias is the last name segment. Names carry no leading backslash; comments
     * inside a statement are ignored. `use function` and `use const` statements are skipped,
     * as are the `function` / `const` members of a mixed group.
     *
     * Keys are aliases as written. When two imports claim the same alias case-insensitively,
     * the first one wins, as in AstParser::resolveClassName(). The imports of every namespace
     * in a multi-namespace file are merged in source order under the same first-wins rule, so
     * an alias is not resolved per namespace. A statement that cannot be read whole (a stray
     * token, an unclosed group, no terminating `;` or `?>`) is skipped, as is one PHP rejects:
     * a namespace-relative name (`use namespace\Foo;`), a fully qualified name in a group, a
     * `function` or `const` with no name, a separator spaced from its name (`use A \ B;`), or
     * an alias that is a keyword or a special class name (`as Fn`, `as Self`, `use A\Int;`).
     * Nothing throws.
     *
     * @return array<string, string>
     */
    public static function extractImports(string $filePath): array
    {
        return self::imports(self::rawPiecesOfFile($filePath, self::USE_LEXED_WHOLE_UP_TO, 'use'));
    }

    /**
     * extractImports() for source already in hand, which may be a fragment without an open
     * tag (see rawPiecesOfSource()).
     *
     * @return array<string, string>
     */
    public static function extractImportsFromSource(string $code): array
    {
        return self::imports(self::rawPiecesOfSource($code, self::USE_LEXED_WHOLE_UP_TO, 'use'));
    }

    /**
     * Extract every named class, interface, trait and enum declaration of a file, in source
     * order.
     *
     * Each name is qualified with the namespace declaration that encloses it (no leading
     * backslash); one in the global namespace or a global `namespace { ... }` block is
     * unqualified. Declarations nested in a function, `if`, `switch` or alternative-syntax
     * block are conditional declarations and are included. Modifiers and attributes
     * (`final`, `abstract`, `readonly`, `#[...]`) do not affect the result. Ignored: the
     * words in comments, strings and heredocs, `Foo::class`, anonymous `new class`, and
     * `enum` used as a name (`function enum()`, `$x->enum`, `Enum::X`), which PHP lexes as
     * T_STRING except before a name.
     *
     * @return list<array{name: string, kind: 'class'|'interface'|'trait'|'enum'}>
     */
    public static function extractClassLikes(string $filePath): array
    {
        return self::classLikes(self::piecesOfFile($filePath, 'class', 'interface', 'trait', 'enum'));
    }

    /**
     * extractClassLikes() for source already in hand, which may be a fragment without an open
     * tag (see rawPiecesOfSource()).
     *
     * @return list<array{name: string, kind: 'class'|'interface'|'trait'|'enum'}>
     */
    public static function extractClassLikesFromSource(string $code): array
    {
        return self::classLikes(self::piecesOfSource($code, 'class', 'interface', 'trait', 'enum'));
    }

    /**
     * Name of the first `class` declaration.
     *
     * @param  iterable<list<\PhpToken>>  $pieces
     */
    private static function className(iterable $pieces): ?string
    {
        foreach (self::declarations($pieces) as $declaration) {
            if ($declaration['kind'] === 'class') {
                return $declaration['name'];
            }
        }

        return null;
    }

    /**
     * Name of the first `class` declaration, qualified with its enclosing namespace.
     *
     * @param  iterable<list<\PhpToken>>  $pieces
     */
    private static function fullyQualifiedClassName(iterable $pieces): ?string
    {
        foreach (self::declarations($pieces) as $declaration) {
            if ($declaration['kind'] === 'class') {
                return self::qualified($declaration);
            }
        }

        return null;
    }

    /**
     * @param  \Generator<int, list<\PhpToken>, void, void>  $pieces
     * @return array<string>
     */
    private static function useStatements(\Generator $pieces): array
    {
        $statements = [];
        $tokens = [];
        $i = 0;

        while (($moved = self::nextPiece($pieces, $tokens, $i)) !== null) {
            [$shift, $from] = $moved;
            $horizon = null;

            // Index-based so the walk resumes after each statement it consumed: rescanning those
            // tokens from the next `use` makes malformed input quadratic.
            for ($i -= $shift; isset($tokens[$i]); $i++) {
                if ($tokens[$i]->id !== T_USE || ! self::startsStatement($tokens, $i)) {
                    continue;
                }

                if ($i >= ($horizon ??= self::horizon($pieces, $tokens, $from))) {
                    break;
                }

                if (self::startsConflictRule($tokens, $i)) {
                    continue;
                }

                $body = '';
                $last = null;
                for ($j = $i + 1; ; $j++) {
                    if (! isset($tokens[$j])) {
                        // Unterminated statement at end of file.
                        return $statements;
                    }

                    // The statement ends at `;` or a close tag, or at the `{` opening a trait conflict block.
                    // The `{` of a group import (`use App\{A, B};`) follows a namespace separator.
                    $token = $tokens[$j];
                    if ($token->is([';', T_CLOSE_TAG]) || ($token->is('{') && $last?->is(T_NS_SEPARATOR) !== true)) {
                        break;
                    }

                    $body .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
                    $last = $token->isIgnorable() ? $last : $token;
                }

                $statements[] = trim($body);
                $i = $j;
            }
        }

        return $statements;
    }

    /**
     * Whether the statement-starting `use` at position $i is the trait method named `use` at
     * the start of a conflict rule (`use as protected foo;`) rather than a statement. A `use`
     * statement is followed by a name, `function`, `const` or `(`, never by `as` or
     * `insteadof`, which are reserved and cannot be a name. Deciding per `use` keeps the walk
     * reading a malformed or unclosed conflict block exactly as it reads any other code.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function startsConflictRule(array $tokens, int $i): bool
    {
        $next = self::adjacentIndex($tokens, $i, 1);

        return $next !== null && $tokens[$next]->is([T_AS, T_INSTEADOF]);
    }

    /**
     * Namespace-level class imports. Tracks brace depth so a `use` in a class-like or function
     * body is skipped; the `{` opened by a braced namespace declaration does not count. Every
     * kind of opener counts, including `{$` and `${` inside interpolated strings and heredocs,
     * since each closes with a plain `}`.
     *
     * @param  \Generator<int, list<\PhpToken>, void, void>  $pieces
     * @return array<string, string>
     */
    private static function imports(\Generator $pieces): array
    {
        $imports = [];
        $taken = [];
        $depth = 0;
        // Positions in the whole token list, of which $tokens starts at $offset.
        $namespaceBrace = null;
        $resume = null;
        $offset = 0;
        $tokens = [];
        $i = 0;

        while (($moved = self::nextPiece($pieces, $tokens, $i)) !== null) {
            [$shift, $from] = $moved;
            $offset += $shift;
            $horizon = null;

            for ($i -= $shift; isset($tokens[$i]); $i++) {
                $token = $tokens[$i];

                if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth += $offset + $i === $namespaceBrace ? 0 : 1;

                    continue;
                }

                if ($token->is('}')) {
                    // At depth 0 this closes a braced namespace, or is stray.
                    $depth = max(0, $depth - 1);

                    continue;
                }

                // A namespace declaration is top level in any code that parses, so a brace still
                // open before it was left unclosed and must not hide the imports that follow. One
                // an import missing its `;` ran into ends that import and is read here ($resume).
                // Its declaration is read within the piece: one takes two code tokens after the
                // keyword at most, and a piece cut off before them ends in a `,` or `;` that no
                // declaration starts with.
                if ($token->id === T_NAMESPACE) {
                    if (($offset + $i === $resume || self::startsStatement($tokens, $i)) && self::declaresNamespace($tokens, $i)) {
                        $depth = 0;
                        $brace = self::namespaceBrace($tokens, $i);
                        $namespaceBrace = $brace === null ? null : $offset + $brace;
                    }

                    continue;
                }

                if ($token->id !== T_USE || $depth !== 0 || ! self::startsStatement($tokens, $i)) {
                    continue;
                }

                if ($i >= ($horizon ??= self::horizon($pieces, $tokens, $from))) {
                    break;
                }

                if (self::startsConflictRule($tokens, $i)) {
                    continue;
                }

                [$i, $body] = self::importBody($tokens, $i);
                $resume = $offset + $i + 1;
                foreach ($body === null ? [] : self::parseImportBody($body) as $alias => $name) {
                    $key = strtolower($alias);
                    if (! isset($taken[$key])) {
                        $taken[$key] = true;
                        $imports[$alias] = $name;
                    }
                }
            }
        }

        return $imports;
    }

    /**
     * Moves a walk of the `use` extractors on to its next piece (TokenPieces), so that it never
     * holds every token of a multi-megabyte classmap at once (#323). $tokens keeps what the walk
     * still needs of them: from the last `,` or `;` before position $i, where the walk stopped,
     * at which any look back from there ends (see piecesOfFile()). The piece is appended in
     * place, so a statement held over many pieces costs no more than its own tokens. Returns
     * how far positions in $tokens moved down and where the piece starts in it, or null when
     * there is no piece left.
     *
     * @param  \Generator<int, list<\PhpToken>, void, void>  $pieces
     * @param  list<\PhpToken>  $tokens
     * @return array{int, int}|null
     */
    private static function nextPiece(\Generator $pieces, array &$tokens, int $i): ?array
    {
        if (! $pieces->valid()) {
            return null;
        }

        for ($kept = $i - 1; $kept > 0 && ! $tokens[$kept]->is([',', ';']); $kept--);
        $kept = max(0, $kept);

        if ($kept > 0) {
            $tokens = array_slice($tokens, $kept);
        }

        $from = count($tokens);
        if ($tokens === []) {
            $tokens = $pieces->current();
        } else {
            foreach ($pieces->current() as $token) {
                $tokens[] = $token;
            }
        }
        $pieces->next();

        return [$kept, $from];
    }

    /**
     * Position of the last token from $from on that ends every statement-starting `use`: a `;`,
     * a close tag, or a `{` that opens no group (`use A\{B};`), at which both walks stop; or
     * past every position when no piece follows $tokens. A walk of the `use` extractors stops
     * at a statement-starting `use` at or past it and reads that with the next piece, since
     * whatever it looks ahead at from such a `use` lies before the first of those after it.
     *
     * Only the piece from $from on is searched: before it, none follows the place the walk
     * stopped at, or the walk did not stop.
     *
     * @param  \Generator<int, list<\PhpToken>, void, void>  $pieces
     * @param  list<\PhpToken>  $tokens
     */
    private static function horizon(\Generator $pieces, array $tokens, int $from): int
    {
        if (! $pieces->valid()) {
            return PHP_INT_MAX;
        }

        for ($h = count($tokens) - 1; $h >= $from; $h--) {
            if ($tokens[$h]->is([';', T_CLOSE_TAG])) {
                return $h;
            }

            if ($tokens[$h]->is('{') && ! $tokens[(int) self::adjacentIndex($tokens, $h, -1)]->is(T_NS_SEPARATOR)) {
                return $h;
            }
        }

        return -1;
    }

    /**
     * Read the import `use` statement at position $i. Returns the index of the last token
     * consumed and the statement's code tokens joined by single spaces (comments dropped), or
     * null for the body when the statement does not end at `;` or `?>`. A brace that is not a
     * group import's own is left unconsumed, so the caller's depth count sees it.
     *
     * The body is also null for a statement PHP rejects on its tokens, which the joined text
     * no longer shows: a token outside IMPORT_TOKENS, a fully qualified name or a separator
     * inside a group, and a separator standing alone (`use A \ B;`) other than the one that
     * opens a group after a name (`use A \{B};`), which is joined to that name; a keyword is
     * no group prefix (`use function\{X};`).
     *
     * @param  array<int, \PhpToken>  $tokens
     * @return array{int, ?string}
     */
    private static function importBody(array $tokens, int $i): array
    {
        $parts = [];
        $group = false;
        $last = null;
        $valid = true;

        for ($j = $i + 1; isset($tokens[$j]); $j++) {
            $token = $tokens[$j];
            if ($token->isIgnorable()) {
                continue;
            }

            if ($token->is([';', T_CLOSE_TAG])) {
                return [$j, $valid ? implode(' ', $parts) : null];
            }

            // A namespace declaration never belongs to an import: this one is missing its `;`.
            // Leave the declaration to the caller so it still opens the namespace level.
            if ($token->id === T_NAMESPACE && self::declaresNamespace($tokens, $j)) {
                return [$j - 1, null];
            }

            if ($token->is('{') && ! $group && $last?->is(T_NS_SEPARATOR) === true) {
                $group = true;
            } elseif ($token->is('}') && $group) {
                $group = false;
            } elseif ($token->is(['{', '}', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                return [$j - 1, null];
            }

            if ($token->is(T_NS_SEPARATOR)) {
                $next = self::adjacentIndex($tokens, $j, 1);
                $valid = $valid && ! $group && $next !== null && $tokens[$next]->is('{')
                    && $last?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) === true;
                $parts[] = array_pop($parts).$token->text;
            } else {
                $valid = $valid && $token->is(self::IMPORT_TOKENS) && ! ($group && $token->is(T_NAME_FULLY_QUALIFIED));
                $parts[] = $token->text;
            }

            $last = $token;
        }

        // Unterminated statement at end of input.
        return [$j - 1, null];
    }

    /**
     * Resolve an import body from importBody() to alias => name, or nothing when any member
     * cannot be read.
     *
     * @return array<string, string>
     */
    private static function parseImportBody(string $body): array
    {
        // Tokens were joined by single spaces; drop those around the punctuation. A group's
        // separator is already joined to its prefix, and any other space beside a backslash
        // (`use A \B;`) is one PHP rejects, so it stays and fails to match.
        $body = (string) preg_replace('/ ?([{},]) ?/', '$1', $body);

        if (preg_match('/^(?:function|const) /i', $body) === 1) {
            return [];
        }

        $prefix = '';
        $members = explode(',', $body);
        if (preg_match(self::IMPORT_GROUP, $body, $group) === 1) {
            $prefix = $group[1].'\\';
            $members = explode(',', $group[2]);
            // A group may end with a trailing comma.
            if (end($members) === '') {
                array_pop($members);
            }
        }

        $imports = [];
        foreach ($members as $member) {
            if ($prefix !== '' && preg_match('/^(?:function|const) /i', $member) === 1) {
                continue;
            }

            if (preg_match(self::IMPORT_MEMBER, $member, $match) !== 1) {
                return [];
            }

            $name = $prefix.$match[1];
            $alias = $match[2] ?? substr((string) strrchr('\\'.$name, '\\'), 1);
            if (in_array(strtolower($alias), self::SPECIAL_CLASS_NAMES, true)) {
                return [];
            }

            $imports[$alias] ??= $name;
        }

        return $imports;
    }

    /**
     * Every named class-like declaration, qualified with its enclosing namespace.
     *
     * @param  iterable<list<\PhpToken>>  $pieces
     * @return list<array{name: string, kind: 'class'|'interface'|'trait'|'enum'}>
     */
    private static function classLikes(iterable $pieces): array
    {
        $found = [];

        foreach (self::declarations($pieces) as $declaration) {
            $found[] = ['name' => self::qualified($declaration), 'kind' => $declaration['kind']];
        }

        return $found;
    }

    /**
     * Every named class-like declaration in source order, each found as it is asked for, with
     * the name declared by the nearest namespace declaration before it: null when there is none
     * or it opens a global `namespace { ... }` block.
     *
     * @param  iterable<list<\PhpToken>>  $pieces
     * @return \Generator<int, array{name: string, kind: 'class'|'interface'|'trait'|'enum', namespace: ?string}, void, void>
     */
    private static function declarations(iterable $pieces): \Generator
    {
        $namespace = null;

        foreach ($pieces as $tokens) {
            foreach ($tokens as $i => $token) {
                if (! isset(self::DECLARATION_KEYWORDS[$token->id])) {
                    continue;
                }

                $kind = self::DECLARATION_KEYWORDS[$token->id];

                if ($kind === 'namespace') {
                    if (self::startsStatement($tokens, $i)) {
                        $namespace = self::declaredNamespace($tokens, $i);
                    }
                } elseif (($name = self::declaredName($tokens, $i)) !== null) {
                    yield ['name' => $name, 'kind' => $kind, 'namespace' => $namespace];
                }
            }
        }
    }

    /**
     * @param  array{name: string, namespace: ?string, ...}  $declaration
     */
    private static function qualified(array $declaration): string
    {
        return $declaration['namespace'] === null ? $declaration['name'] : "{$declaration['namespace']}\\{$declaration['name']}";
    }

    /**
     * The first named namespace declaration.
     *
     * @param  iterable<list<\PhpToken>>  $pieces
     */
    private static function findNamespace(iterable $pieces): ?string
    {
        foreach ($pieces as $tokens) {
            foreach ($tokens as $i => $token) {
                if ($token->id === T_NAMESPACE && self::startsStatement($tokens, $i) && ($name = self::declaredNamespace($tokens, $i)) !== null) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * Whether the keyword at position $i starts a statement. Keywords also lex as their own
     * token when used as a name (`const USE`, `K::NAMESPACE`, `function namespace()`,
     * `foo(use: 1)`), and none of those follows a statement boundary.
     *
     * A colon is a boundary only when it ends a label (`foo: use A\B;`): the word before it
     * is a T_STRING that itself starts a statement. That rules out a named argument
     * (`f(bar: ...)`), a ternary (`? B :`) and `case B:`, whose word follows `(`, `?` or
     * `case`, and a return type's or alternative syntax's colon, which follows `)`, `else`
     * or `default`. Alternative-syntax colons do start statements, but `use` and `namespace`
     * declarations are top-level only and cannot follow one, and class-like declarations,
     * which can, are found without this check.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function startsStatement(array $tokens, int $i): bool
    {
        $prev = self::adjacentIndex($tokens, $i, -1);

        // Walk back over labels; each step moves left, so a chain is read once.
        while ($prev !== null && $tokens[$prev]->is(':')) {
            $label = self::adjacentIndex($tokens, $prev, -1);
            if ($label === null || ! $tokens[$label]->is(T_STRING)) {
                return false;
            }

            $prev = self::adjacentIndex($tokens, $label, -1);
        }

        return $prev === null || $tokens[$prev]->is([';', '{', '}', T_CLOSE_TAG, T_INLINE_HTML]);
    }

    /**
     * The name declared by the `namespace` token at position $i, or null when it declares
     * none (a global `namespace { ... }` block).
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function declaredNamespace(array $tokens, int $i): ?string
    {
        $name = self::adjacentIndex($tokens, $i, 1);
        if ($name === null || preg_match(self::NAMESPACE_NAME, $tokens[$name]->text) !== 1) {
            return null;
        }

        $after = self::adjacentIndex($tokens, $name, 1);

        return $after !== null && $tokens[$after]->is([';', '{', T_CLOSE_TAG]) ? $tokens[$name]->text : null;
    }

    /**
     * Whether the `namespace` token at position $i declares a namespace: named
     * (`namespace App;`, `namespace App {`) or a global `namespace { ... }` block.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function declaresNamespace(array $tokens, int $i): bool
    {
        $next = self::adjacentIndex($tokens, $i, 1);

        return ($next !== null && $tokens[$next]->is('{')) || self::declaredNamespace($tokens, $i) !== null;
    }

    /**
     * Index of the `{` opening the block of the namespace declaration at position $i, named
     * (`namespace App {`) or global (`namespace {`), or null for the unbraced form.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function namespaceBrace(array $tokens, int $i): ?int
    {
        $next = (int) self::adjacentIndex($tokens, $i, 1);
        if ($tokens[$next]->is('{')) {
            return $next;
        }

        // A declared name is followed by `;`, `{` or a close tag.
        $after = (int) self::adjacentIndex($tokens, $next, 1);

        return $tokens[$after]->is('{') ? $after : null;
    }

    /**
     * The name declared by the class-like keyword at position $i, or null when it
     * declares none: `Foo::class`, an anonymous class (`new class {`, `new class(...)`,
     * `new class extends ...`), `namespace Class;`, or `enum` lexed as a keyword but used as
     * a name, which is never followed by a T_STRING name.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function declaredName(array $tokens, int $i): ?string
    {
        $prev = self::adjacentIndex($tokens, $i, -1);
        if ($prev !== null && $tokens[$prev]->is(T_DOUBLE_COLON)) {
            return null;
        }

        $next = self::adjacentIndex($tokens, $i, 1);

        return $next !== null && $tokens[$next]->is(T_STRING) ? $tokens[$next]->text : null;
    }

    /**
     * The tokens of a file for the extractors that find declarations, a piece at a time
     * (rawPiecesOfFile()).
     *
     * Each piece is led by the last token of the piece before it, and every check of a keyword
     * can then be made within its piece. That token is a `,` or `;`, and nothing further back
     * matters: a keyword or label starts a statement after a `;` and does not after a `,`.
     * Nothing further on does either: both end what a `class` or `namespace` before them
     * could declare.
     *
     * @return \Generator<int, list<\PhpToken>, void, void>
     */
    private static function piecesOfFile(string $filePath, string ...$keywords): \Generator
    {
        return self::ledByThePieceBefore(self::rawPiecesOfFile($filePath, TokenPieces::WINDOW, ...$keywords));
    }

    /**
     * piecesOfFile() for source passed to a *FromSource() extractor (rawPiecesOfSource()).
     *
     * @return \Generator<int, list<\PhpToken>, void, void>
     */
    private static function piecesOfSource(string $code, string ...$keywords): \Generator
    {
        return self::ledByThePieceBefore(self::rawPiecesOfSource($code, TokenPieces::WINDOW, ...$keywords));
    }

    /**
     * The tokens of a file a piece at a time (TokenPieces), so that a multi-megabyte classmap
     * fits in memory_limit=128M (#314, #323): whole when it is no longer than $wholeUpTo bytes,
     * else in TokenPieces' windows. None when the file cannot be read or mentions none of the
     * keywords.
     *
     * @return \Generator<int, list<\PhpToken>, void, void>
     */
    private static function rawPiecesOfFile(string $filePath, int $wholeUpTo, string ...$keywords): \Generator
    {
        $content = self::readFile($filePath);

        if ($content !== null && self::mentions($content, ...$keywords)) {
            yield from TokenPieces::of($content, self::window($content, $wholeUpTo));
        }
    }

    /**
     * rawPiecesOfFile() for source passed to a *FromSource() extractor, which may be a
     * fragment. The source is lexed as it is; when that yields no open-tag token (`<?php`,
     * `<?=`) it is a tagless fragment, read as PHP code by lexing it again behind `<?php `. The
     * first piece tells: there is no cut outside of code, so it runs to the first open tag and
     * past it, if there is any. Deciding by token rather than by `<?php` appearing in the text
     * means a fragment that mentions `'<?php'` in a string still reads as code. Source that has
     * a real open tag anywhere is read as written, so text before it is inline HTML. A tagless
     * fragment whose string or comment holds an open tag the tokenizer accepts (`'<?php '`,
     * `'<?='`, a docblock reading `Usage: <?php foo();`) is therefore read as a template: what
     * precedes that tag is inline HTML and what follows it is read from inside the string or
     * comment, so declarations after it are missed (a docblock like that before `use A\B;`
     * gives no import).
     *
     * The file-path extractors do not do this: a file with no open tag is inline HTML and
     * declares nothing, as PHP itself would run it.
     *
     * @return \Generator<int, list<\PhpToken>, void, void>
     */
    private static function rawPiecesOfSource(string $code, int $wholeUpTo, string ...$keywords): \Generator
    {
        if (! self::mentions($code, ...$keywords)) {
            return;
        }

        $pieces = TokenPieces::of($code, self::window($code, $wholeUpTo));

        if (self::hasOpenTag($pieces->current())) {
            yield from $pieces;

            return;
        }

        // Not held while the fragment is lexed again: its first piece is a copy of all of it.
        unset($pieces);

        yield from TokenPieces::of('<?php '.$code, self::window('<?php '.$code, $wholeUpTo));
    }

    /**
     * The window to lex $code in: all of it when it is no longer than $wholeUpTo bytes, else
     * TokenPieces' own.
     *
     * @return positive-int
     */
    private static function window(string $code, int $wholeUpTo): int
    {
        return strlen($code) > $wholeUpTo ? TokenPieces::WINDOW : max(TokenPieces::WINDOW, strlen($code));
    }

    /**
     * @param  \Generator<int, list<\PhpToken>, void, void>  $pieces
     * @return \Generator<int, list<\PhpToken>, void, void>
     */
    private static function ledByThePieceBefore(\Generator $pieces): \Generator
    {
        $last = null;

        foreach ($pieces as $tokens) {
            if ($last !== null) {
                array_unshift($tokens, $last);
            }
            $last = $tokens[count($tokens) - 1] ?? null;

            yield $tokens;
        }
    }

    /**
     * Whether $content mentions any of the keywords, in any case. The extractors ask before
     * they tokenize, which costs far more memory and time than a string search, as a file that
     * mentions none cannot match.
     */
    private static function mentions(string $content, string ...$keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (stripos($content, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function hasOpenTag(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Index of the nearest token before ($step = -1) or after ($step = 1) position $i that
     * is not whitespace, a comment or the open tag.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function adjacentIndex(array $tokens, int $i, int $step): ?int
    {
        for ($j = $i + $step; isset($tokens[$j]); $j += $step) {
            if (! $tokens[$j]->isIgnorable()) {
                return $j;
            }
        }

        return null;
    }

    /**
     * Count lines in file.
     *
     * Like every reader here, its guard and its read run quietly (QuietProbe::run()): a
     * path outside open_basedir answers the unreadable value - 0 here - instead of letting
     * the refusal reach a host handler that throws on warnings (#121). The read is fenced as
     * well as the guard because the path can change between the two: a file swapped for a
     * link out of open_basedir passes the guard and is refused at the read. So is one
     * swapped for a FIFO, which the read never blocks on (RegularFile::read(), #238).
     *
     * Lines are counted as PHP's lexer counts them, so the count is the last line number the
     * AST can name: one per line end - "\r\n", a lone "\r" or "\n" (LineEnds, #258) - plus a
     * last line without one.
     */
    public static function countLines(string $filePath): int
    {
        $contents = self::readFile($filePath);

        if ($contents === null || $contents === '') {
            return 0;
        }

        return LineEnds::count($contents) + (str_ends_with($contents, "\n") || str_ends_with($contents, "\r") ? 0 : 1);
    }

    /**
     * Get file size in bytes.
     */
    public static function getFileSize(string $filePath): int
    {
        if (! QuietProbe::run(static fn (): bool => is_file($filePath))) {
            return 0;
        }

        $size = QuietProbe::run(static fn (): int|false => filesize($filePath));

        return $size !== false ? $size : 0;
    }

    /**
     * Read file contents, or null if the path is no regular file or cannot be read.
     *
     * The read never blocks: a path another process replaced by a FIFO after the guard (or
     * since a stat PHP's stat cache still answers the guard from) is refused by the open
     * rather than waited on for a writer (RegularFile::read(), #238).
     */
    public static function readFile(string $filePath): ?string
    {
        if (! self::isReadableFile($filePath)) {
            return null;
        }

        return RegularFile::read($filePath);
    }

    /**
     * Get lines from file, split where PHP's lexer ends a line, so the AST's line N is
     * element N - 1: after each "\r\n", lone "\r" or "\n" (LineEnds, #258), which each line
     * but a last one without it keeps. LF and CRLF files split exactly as file() splits them.
     * An empty file has none. Read as readFile() reads, so a path swapped for a FIFO has none
     * either, rather than blocking (#238).
     *
     * @return array<int, string>
     */
    public static function getLines(string $filePath): array
    {
        $contents = self::readFile($filePath);

        return $contents === null ? [] : LineEnds::splitKeepingEnds($contents);
    }

    /**
     * Whether $filePath is a regular file this process may read, asked quietly so a path
     * outside open_basedir answers false rather than warning (#121).
     */
    private static function isReadableFile(string $filePath): bool
    {
        return QuietProbe::run(static fn (): bool => is_file($filePath) && is_readable($filePath));
    }

    /**
     * Get specific line from file (1-indexed).
     */
    public static function getLine(string $filePath, int $lineNumber): ?string
    {
        $lines = self::getLines($filePath);

        if (! isset($lines[$lineNumber - 1])) {
            return null;
        }

        return $lines[$lineNumber - 1];
    }

    /**
     * Get line range from file (1-indexed, inclusive).
     *
     * The range is clamped to the file's lines, so a bound far past either end costs no more
     * than the file itself.
     *
     * @return array<int, string>
     */
    public static function getLineRange(string $filePath, int $startLine, int $endLine): array
    {
        $lines = self::getLines($filePath);
        $result = [];

        for ($i = max(1, $startLine), $last = min($endLine, count($lines)); $i <= $last; $i++) {
            $result[$i] = $lines[$i - 1];
        }

        return $result;
    }

    /**
     * Check if file contains string.
     */
    public static function contains(string $filePath, string $needle): bool
    {
        $content = self::readFile($filePath);
        if ($content === null) {
            return false;
        }

        return str_contains($content, $needle);
    }

    /**
     * Check if file matches regex pattern.
     */
    public static function matches(string $filePath, string $pattern): bool
    {
        $content = self::readFile($filePath);
        if ($content === null) {
            return false;
        }

        return (bool) preg_match($pattern, $content);
    }

    /**
     * Count occurrences of string in file. An empty needle occurs 0 times.
     */
    public static function countOccurrences(string $filePath, string $needle): int
    {
        $content = self::readFile($filePath);
        if ($content === null || $needle === '') {
            return 0;
        }

        return substr_count($content, $needle);
    }

    /**
     * Strip single-line comments from a line of code.
     * Removes // and # style comments.
     *
     * @param  string  $line
     * @return string
     */
    public static function stripComments(string $line): string
    {
        $lineWithoutComments = preg_replace('/\/\/.*$|#.*$/', '', $line);

        return is_string($lineWithoutComments) ? $lineWithoutComments : $line;
    }

    /**
     * Strip all PHP comments from code using the PHP tokenizer.
     *
     * Uses PHP's tokenizer to correctly distinguish between actual comments
     * and comment-like patterns inside strings (e.g., URLs containing "//").
     * Removes single-line (//, #), multi-line, and docblock comments while
     * preserving line numbering: a comment spanning lines is replaced by one
     * "\n" per line end in it, "\r\n", a lone "\r" or "\n", as PHP's lexer
     * counts them (LineEnds, #258). This is also how every removed span of the
     * other strippers is replaced. Line ends are kept by count, not byte for byte:
     * where a removed span meets a lone "\r", a "\n" after it is written as "\r"
     * so the two do not merge into one "\r\n" (see separateLineEnds()), and so
     * may an original "\n" there. LF and CRLF code strips byte for byte as before.
     * One without a newline is removed, or replaced by a single space
     * where the code either side would otherwise run together (`new`, a comment,
     * `User` gives `new User`, not `newUser`; see commentReplacement()).
     *
     * Unlike stripComments(), which only handles single-line // and # on a
     * per-line basis and breaks on URLs inside strings, this method handles
     * all PHP comment styles and is safe for arbitrary PHP source code.
     *
     * NOTE: String literal content is PRESERVED by design (so URLs containing
     * "//" survive). If the stripped output will be pattern-matched (via
     * str_contains() or preg_match()) to detect code-level anti-patterns,
     * use {@see stripCommentsAndStrings()} instead — otherwise pattern keywords
     * inside string literals like Log::info('Avoid User::all()') will
     * produce false positives.
     *
     * @param  string  $code  PHP source code (with or without opening <?php tag)
     */
    public static function stripAllComments(string $code): string
    {
        $needsPrefix = ! str_contains($code, '<?php') && ! str_contains($code, '<?=');

        if ($needsPrefix) {
            $code = '<?php '.$code;
        }

        $result = self::stripTokens($code, false, false);

        if ($needsPrefix) {
            $result = (string) preg_replace('/^<\?php\s?/', '', $result);
        }

        return $result;
    }

    /**
     * Strip all PHP comments and inline HTML from a whole file, keeping its strings.
     *
     * Reads the file as PHP runs it: unlike stripAllComments(), no open tag is prepended, so a
     * file without one is inline HTML throughout, and the text after a `?>` that ends a `//` or
     * `#` comment is inline HTML up to the next open tag. Inline HTML is replaced by its
     * newlines, comments as in stripAllComments(), and string literals are kept as written.
     *
     * @param  string  $code  The full contents of a PHP file
     */
    public static function stripCommentsAndInlineHtml(string $code): string
    {
        return self::stripTokens($code, false, true);
    }

    /**
     * Strip all PHP comments AND string literal content from code.
     *
     * Intended for analyzers that pattern-match (str_contains / preg_match)
     * the output to detect code-level anti-patterns. Unlike
     * {@see stripAllComments()}, which preserves string content, this method
     * also blanks out literal text inside:
     *   - Single/double-quoted strings without interpolation (T_CONSTANT_ENCAPSED_STRING)
     *   - Text chunks inside interpolated double-quoted strings, heredocs,
     *     nowdocs, and backtick shell-exec (T_ENCAPSED_AND_WHITESPACE)
     *   - Inline HTML outside PHP tags (T_INLINE_HTML)
     *
     * Prevents false positives like:
     *   Log::info('Avoid using User::all() in production');
     *   throw new \Exception('Do not use ->get()->count()');
     * where the pattern keyword is part of a human-readable message.
     *
     * Preserves line numbering so Issue Locations remain accurate — multi-line
     * strings are replaced with quote-wrapped newlines (e.g., 'a\nb\nc'
     * becomes '\n\n').
     *
     * Variables and real code references inside interpolated strings
     * (e.g., {$user->name}) are preserved: they represent actual runtime code.
     *
     * The output is intended for textual pattern matching, not execution —
     * syntactic validity for edge cases (e.g., binary-string prefix `b'...'`)
     * is not guaranteed.
     *
     * @param  string  $code  PHP source code (with or without opening <?php tag)
     */
    public static function stripCommentsAndStrings(string $code): string
    {
        $needsPrefix = ! str_contains($code, '<?php') && ! str_contains($code, '<?=');

        if ($needsPrefix) {
            $code = '<?php '.$code;
        }

        $result = self::stripTokens($code, true, true);

        if ($needsPrefix) {
            $result = (string) preg_replace('/^<\?php\s?/', '', $result);
        }

        return $result;
    }

    /**
     * The tokens of $code put back together for stripAllComments(), stripCommentsAndInlineHtml()
     * ($blankHtml) or stripCommentsAndStrings() ($blankStrings too), each comment replaced by
     * commentReplacement() and every other token by strippedText().
     *
     * Lexed a piece at a time, so that the tokens of a large file are never all held (#292).
     * $before carries over from piece to piece. $run does not, as no run of comments does: a
     * piece ends in a `,` or `;`, see TokenPieces.
     */
    private static function stripTokens(string $code, bool $blankStrings, bool $blankHtml): string
    {
        $result = '';
        $before = ['', ''];

        foreach (TokenPieces::of($code) as $tokens) {
            $run = null;

            foreach ($tokens as $i => $token) {
                $text = $token->id === T_COMMENT || $token->id === T_DOC_COMMENT
                    ? self::commentReplacement($tokens, $i, $before, $blankStrings, $blankHtml, $run)
                    : self::strippedText($token, $blankStrings, $blankHtml);

                if ($text !== '') {
                    $text = self::separateLineEnds($result, $text);
                    $result .= $text;
                    $before = [$before[1], $text];
                }
            }
        }

        return $result;
    }

    /**
     * What is emitted for a token that is not a comment: its text, or with $blankStrings (for
     * string text) or $blankHtml (for inline HTML) the blanked form that keeps only its line
     * count.
     */
    private static function strippedText(\PhpToken $token, bool $blankStrings, bool $blankHtml): string
    {
        if ($token->id === T_YIELD_FROM) {
            return self::yieldFromText($token->text);
        }

        // Strip single/double-quoted strings without interpolation.
        // Preserve closing quote + newline count so line numbers are stable
        // and the surrounding syntax remains roughly intact.
        if ($blankStrings && $token->id === T_CONSTANT_ENCAPSED_STRING) {
            $quote = substr($token->text, -1);

            return $quote.str_repeat("\n", LineEnds::count($token->text)).$quote;
        }

        // Strip literal text chunks inside interpolated strings, heredocs,
        // nowdocs, and backtick exec (variables and code references in these
        // contexts are separate tokens and pass through unchanged), and inline
        // HTML outside PHP open/close tags.
        if (($blankStrings && $token->id === T_ENCAPSED_AND_WHITESPACE) || ($blankHtml && $token->id === T_INLINE_HTML)) {
            return str_repeat("\n", LineEnds::count($token->text));
        }

        return $token->text;
    }

    /**
     * A `yield from` token with the comments between its words stripped. From PHP 8.3 the
     * lexer reads `yield`, any whitespace and comments, and `from` as this one token, where
     * PHP 8.1 and 8.2 give each comment a token of its own; what is emitted is what those
     * versions emit. The words keep their case and the whitespace is kept, each comment
     * becomes its newlines, so line numbers stay put, and where nothing would be left
     * between the words (`yield`, an empty comment, `from`) one space keeps them apart. A
     * plain `yield from`, with only whitespace between, is returned as written.
     */
    private static function yieldFromText(string $text): string
    {
        $middle = substr($text, 5, -4);
        if (ctype_space($middle)) {
            return $text;
        }

        $kept = '';
        foreach (array_slice(\PhpToken::tokenize('<?php '.$middle), 1) as $token) {
            $kept .= self::separateLineEnds($kept, $token->id === T_WHITESPACE ? $token->text : str_repeat("\n", LineEnds::count($token->text)));
        }

        return substr($text, 0, 5).($kept === '' ? ' ' : $kept).substr($text, -4);
    }

    /**
     * What replaces the comment at position $i: one "\n" per line end in it, a lone "\r"
     * counted too as PHP's lexer counts it (LineEnds, #258), so line numbers stay put. A
     * comment with no newline is removed, or becomes one space when removing it would let
     * the code either side lex as one token: `new`, a comment, `User` would read `newUser`,
     * `-`, a comment, `-` would read `--`, and `1`, a comment, `.5` a float. Where it would
     * not (`get()`, `User::all()`, `?:`, `=-1`) nothing is added, as before.
     *
     * The lexer decides, on the last two pieces of text emitted ($before) joined to what is
     * emitted for the first two code tokens after the whole run of comments: a space is
     * needed when no token ends where the two sides meet. Two pieces a side cover the
     * three-character operators built of one-character tokens (`.`, `.`, `.` is `...`) and
     * keep `->` before a property name, which lexes as a plain label. None is needed when a
     * comment in the run holds a newline. The run is decided at its first comment and
     * remembered in $run (index of the token after it), so a long run of comments is scanned
     * once and its later comments become nothing.
     *
     * Where the first of those two code tokens is the `,` or `;` a piece ends in, the second is
     * out of sight, and not needed: a string, heredoc or comment opened by the left side is
     * all that could reach over a `,` or `;`, and does so whatever comes after it.
     *
     * @param  list<\PhpToken>  $tokens  Of one piece, see stripTokens()
     * @param  array{string, string}  $before
     */
    private static function commentReplacement(array $tokens, int $i, array $before, bool $blankStrings, bool $blankHtml, ?int &$run): string
    {
        $newlines = LineEnds::count($tokens[$i]->text);
        if ($newlines > 0) {
            return str_repeat("\n", $newlines);
        }

        if ($run !== null && $run > $i) {
            return '';
        }

        // The run ends at its first code token, at a comment holding a newline, or at the end
        // of input; $run is that index, whatever stopped the scan, so no later comment is
        // taken for part of this run.
        $after = [];
        $run = null;
        for ($j = $i + 1; isset($tokens[$j]) && count($after) < 2; $j++) {
            $token = $tokens[$j];
            if ($token->id === T_COMMENT || $token->id === T_DOC_COMMENT) {
                if (LineEnds::count($token->text) > 0) {
                    break;
                }

                continue;
            }

            $run ??= $j;
            $after[] = self::strippedText($token, $blankStrings, $blankHtml);
        }
        $run ??= $j;

        $last = $before[1];
        $next = $after[0] ?? '';

        // Whitespace on either side already separates, and an open tag or the closing quote
        // of an interpolated string or backtick command ends its own lexeme. Either of those
        // before $last is left out of the probe: on its own, a closing quote would open a
        // string that swallows the junction.
        if ($last === '' || $next === '' || self::endsLexeme($last)
            || ctype_space(substr($last, -1)) || ctype_space($next[0])) {
            return '';
        }

        $left = '<?php '.(self::endsLexeme($before[0]) ? '' : $before[0]).$last;
        $offset = 0;
        foreach (@token_get_all($left.implode('', $after)) as $token) {
            $offset += strlen(is_array($token) ? $token[1] : $token);
            if ($offset >= strlen($left)) {
                return $offset === strlen($left) ? '' : ' ';
            }
        }

        return ''; // @codeCoverageIgnore
    }

    /**
     * $text to append to $result without merging line ends. A removed span leaves one "\n" per
     * line end, and right after a lone "\r" such a "\n" would make the two one "\r\n" (#258),
     * so a run of "\n" opening $text is written as as many "\r" there. Only a file with a lone
     * "\r" gets here: the tokens of LF and CRLF code never end in "\r".
     */
    private static function separateLineEnds(string $result, string $text): string
    {
        if (! str_starts_with($text, "\n") || ! str_ends_with($result, "\r")) {
            return $text;
        }

        $run = strspn($text, "\n");

        return str_repeat("\r", $run).substr($text, $run);
    }

    /**
     * Whether emitted text is an open tag or a lone `"` or backtick, a closing quote by the
     * time a comment follows it.
     */
    private static function endsLexeme(string $text): bool
    {
        return str_starts_with($text, '<?') || $text === '"' || $text === '`';
    }

    /**
     * Get code snippet from file with context lines as a plain string.
     *
     * This method is useful when you need a simple string snippet, such as for
     * the `code` parameter in `createIssue()`. It uses CodeSnippet internally
     * for better performance and features (including smart context expansion),
     * but returns a plain string for backward compatibility.
     *
     * **When to use:**
     * - For simple string snippets (e.g., `code` parameter in `createIssue()`)
     * - When you don't need structured line-by-line data
     * - For backward compatibility with existing code
     *
     * **When to use CodeSnippet::fromFile() instead:**
     * - When you need structured data with line numbers
     * - For `createIssueWithSnippet()` which expects a CodeSnippet object
     * - When you need access to line-by-line data with keys
     *
     * @param  string  $filePath  Path to the file
     * @param  int  $line  Target line number (1-indexed)
     * @param  int  $contextLines  Number of context lines before and after (default: 2); a negative count means 0
     * @return string|null  Code snippet as string with newlines, or null if file cannot be read
     */
    public static function getCodeSnippet(string $filePath, int $line, int $contextLines = 2): ?string
    {
        $codeSnippet = CodeSnippet::fromFile($filePath, $line, $contextLines);

        if ($codeSnippet === null) {
            return null;
        }

        // Convert CodeSnippet object to plain string format (maintaining backward compatibility)
        // Note: CodeSnippet lines are already rtrimmed, so we need to add newlines back
        $lines = $codeSnippet->getLines();
        $result = '';

        foreach ($lines as $lineContent) {
            $result .= $lineContent . "\n";
        }

        return $result;
    }
}
