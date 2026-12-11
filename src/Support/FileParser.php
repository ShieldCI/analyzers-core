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
        return self::findNamespace(self::tokenizeIfMentions(self::readFile($filePath), 'namespace'));
    }

    /**
     * extractNamespace() for source already in hand, which may be a fragment without an open
     * tag (see tokenizeSource()).
     */
    public static function extractNamespaceFromSource(string $code): ?string
    {
        return self::findNamespace(self::tokenizeSource($code, 'namespace'));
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
        return self::className(self::tokenizeIfMentions(self::readFile($filePath), 'class'));
    }

    /**
     * extractClassName() for source already in hand, which may be a fragment without an open
     * tag (see tokenizeSource()).
     */
    public static function extractClassNameFromSource(string $code): ?string
    {
        return self::className(self::tokenizeSource($code, 'class'));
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
        // Tokenize once for both lookups; any file declaring a class mentions "class".
        return self::fullyQualifiedClassName(self::tokenizeIfMentions(self::readFile($filePath), 'class'));
    }

    /**
     * extractFullyQualifiedClassName() for source already in hand, which may be a fragment
     * without an open tag (see tokenizeSource()).
     */
    public static function extractFullyQualifiedClassNameFromSource(string $code): ?string
    {
        return self::fullyQualifiedClassName(self::tokenizeSource($code, 'class'));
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
        return self::useStatements(self::tokenizeIfMentions(self::readFile($filePath), 'use'));
    }

    /**
     * extractUseStatements() for source already in hand, which may be a fragment without an
     * open tag (see tokenizeSource()).
     *
     * @return array<string>
     */
    public static function extractUseStatementsFromSource(string $code): array
    {
        return self::useStatements(self::tokenizeSource($code, 'use'));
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
        return self::imports(self::tokenizeIfMentions(self::readFile($filePath), 'use'));
    }

    /**
     * extractImports() for source already in hand, which may be a fragment without an open
     * tag (see tokenizeSource()).
     *
     * @return array<string, string>
     */
    public static function extractImportsFromSource(string $code): array
    {
        return self::imports(self::tokenizeSource($code, 'use'));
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
        return self::classLikes(self::tokenizeIfMentions(self::readFile($filePath), 'class', 'interface', 'trait', 'enum'));
    }

    /**
     * extractClassLikes() for source already in hand, which may be a fragment without an open
     * tag (see tokenizeSource()).
     *
     * @return list<array{name: string, kind: 'class'|'interface'|'trait'|'enum'}>
     */
    public static function extractClassLikesFromSource(string $code): array
    {
        return self::classLikes(self::tokenizeSource($code, 'class', 'interface', 'trait', 'enum'));
    }

    /**
     * Name of the first `class` declaration.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function className(array $tokens): ?string
    {
        $name = self::findClassNameIndex($tokens);

        return $name === null ? null : $tokens[$name]->text;
    }

    /**
     * Name of the first `class` declaration, qualified with its enclosing namespace.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function fullyQualifiedClassName(array $tokens): ?string
    {
        $name = self::findClassNameIndex($tokens);
        if ($name === null) {
            return null;
        }

        $className = $tokens[$name]->text;
        $namespace = self::enclosingNamespace($tokens, $name);
        if ($namespace === null) {
            return $className;
        }

        return "{$namespace}\\{$className}";
    }

    /**
     * @param  array<int, \PhpToken>  $tokens
     * @return array<string>
     */
    private static function useStatements(array $tokens): array
    {
        $statements = [];

        // Index-based so the walk resumes after each statement it consumed: rescanning those
        // tokens from the next `use` makes malformed input quadratic.
        for ($i = 0; isset($tokens[$i]); $i++) {
            if ($tokens[$i]->id !== T_USE) {
                continue;
            }

            if (! self::startsStatement($tokens, $i) || self::startsConflictRule($tokens, $i)) {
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
     * @param  array<int, \PhpToken>  $tokens
     * @return array<string, string>
     */
    private static function imports(array $tokens): array
    {
        $imports = [];
        $taken = [];
        $depth = 0;
        $namespaceBrace = null;
        $resume = null;

        for ($i = 0; isset($tokens[$i]); $i++) {
            $token = $tokens[$i];

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth += $i === $namespaceBrace ? 0 : 1;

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
            if ($token->id === T_NAMESPACE) {
                if (($i === $resume || self::startsStatement($tokens, $i)) && self::declaresNamespace($tokens, $i)) {
                    $depth = 0;
                    $namespaceBrace = self::namespaceBrace($tokens, $i);
                }

                continue;
            }

            if ($token->id !== T_USE || $depth !== 0 || ! self::startsStatement($tokens, $i) || self::startsConflictRule($tokens, $i)) {
                continue;
            }

            [$i, $body] = self::importBody($tokens, $i);
            $resume = $i + 1;
            foreach ($body === null ? [] : self::parseImportBody($body) as $alias => $name) {
                $key = strtolower($alias);
                if (! isset($taken[$key])) {
                    $taken[$key] = true;
                    $imports[$alias] = $name;
                }
            }
        }

        return $imports;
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
     * @param  array<int, \PhpToken>  $tokens
     * @return list<array{name: string, kind: 'class'|'interface'|'trait'|'enum'}>
     */
    private static function classLikes(array $tokens): array
    {
        $found = [];
        $namespace = null;

        foreach ($tokens as $i => $token) {
            // The nearest namespace statement so far, as enclosingNamespace() reads it.
            if ($token->id === T_NAMESPACE && self::startsStatement($tokens, $i)) {
                $namespace = self::declaredNamespace($tokens, $i);

                continue;
            }

            $kind = match ($token->id) {
                T_CLASS => 'class',
                T_INTERFACE => 'interface',
                T_TRAIT => 'trait',
                T_ENUM => 'enum',
                default => null,
            };

            $name = $kind === null ? null : self::declaredName($tokens, $i);
            if ($kind === null || $name === null) {
                continue;
            }

            $found[] = [
                'name' => $namespace === null ? $tokens[$name]->text : "{$namespace}\\{$tokens[$name]->text}",
                'kind' => $kind,
            ];
        }

        return $found;
    }

    /**
     * The first named namespace declaration.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function findNamespace(array $tokens): ?string
    {
        foreach ($tokens as $i => $token) {
            if ($token->id === T_NAMESPACE && self::startsStatement($tokens, $i) && ($name = self::declaredNamespace($tokens, $i)) !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The name declared by the nearest namespace declaration before position $i, or null when
     * there is none or it opens a global `namespace { ... }` block.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function enclosingNamespace(array $tokens, int $i): ?string
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($tokens[$j]->id === T_NAMESPACE && self::startsStatement($tokens, $j)) {
                return self::declaredNamespace($tokens, $j);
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
     * Index of the name token of the first `class` declaration.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function findClassNameIndex(array $tokens): ?int
    {
        foreach ($tokens as $i => $token) {
            if ($token->id === T_CLASS && ($name = self::declaredName($tokens, $i)) !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Index of the name declared by the class-like keyword at position $i, or null when it
     * declares none: `Foo::class`, an anonymous class (`new class {`, `new class(...)`,
     * `new class extends ...`), `namespace Class;`, or `enum` lexed as a keyword but used as
     * a name, which is never followed by a T_STRING name.
     *
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function declaredName(array $tokens, int $i): ?int
    {
        $prev = self::adjacentIndex($tokens, $i, -1);
        if ($prev !== null && $tokens[$prev]->is(T_DOUBLE_COLON)) {
            return null;
        }

        $next = self::adjacentIndex($tokens, $i, 1);

        return $next !== null && $tokens[$next]->is(T_STRING) ? $next : null;
    }

    /**
     * Tokenize PHP source, or return no tokens when it is missing or mentions none of the
     * keywords. The case-insensitive pre-check skips the tokenizer, which costs far more
     * memory and time than a string search, for files that cannot match.
     *
     * PhpToken::tokenize() peaks at or below stripAllComments() on real large files (2.2 MB
     * generated class: 189 vs 202 MB; 8.5 MB autoload_static.php: 135 vs 173 MB). On input
     * made almost entirely of one-character tokens it peaks several times higher (1M `;`:
     * 138 vs 18 MB), since each becomes an object rather than a string.
     *
     * @return array<int, \PhpToken>
     */
    private static function tokenizeIfMentions(?string $content, string ...$keywords): array
    {
        if ($content === null) {
            return [];
        }

        foreach ($keywords as $keyword) {
            if (stripos($content, $keyword) !== false) {
                return @\PhpToken::tokenize($content);
            }
        }

        return [];
    }

    /**
     * Tokenize source passed to a *FromSource() extractor, which may be a fragment. The
     * source is tokenized as it is; when that yields no open-tag token (`<?php`, `<?=`) it is
     * a tagless fragment, read as PHP code by tokenizing it again behind `<?php `. Deciding by
     * token rather than by `<?php` appearing in the text means a fragment that mentions
     * `'<?php'` in a string still reads as code. Source that has a real open tag anywhere is
     * read as written, so text before it is inline HTML. A tagless fragment whose string or
     * comment holds an open tag the tokenizer accepts (`'<?php '`, `'<?='`, a docblock reading
     * `Usage: <?php foo();`) is therefore read as a template: what precedes that tag is
     * inline HTML and what follows it is read from inside the string or comment, so
     * declarations after it are missed (a docblock like that before `use A\B;` gives no
     * import).
     *
     * The file-path extractors do not do this: a file with no open tag is inline HTML and
     * declares nothing, as PHP itself would run it.
     *
     * @return array<int, \PhpToken>
     */
    private static function tokenizeSource(string $code, string ...$keywords): array
    {
        $tokens = self::tokenizeIfMentions($code, ...$keywords);
        foreach ($tokens as $token) {
            if ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) {
                return $tokens;
            }
        }

        return $tokens === [] ? [] : @\PhpToken::tokenize('<?php '.$code);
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
     * The count is that of file()'s lines: one per line end (see lineEnd()), plus a last
     * line without one.
     */
    public static function countLines(string $filePath): int
    {
        $contents = self::readFile($filePath);

        if ($contents === null || $contents === '') {
            return 0;
        }

        $end = self::lineEnd($contents);

        return substr_count($contents, $end) + (str_ends_with($contents, $end) ? 0 : 1);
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
     * Get lines from file, as file() splits them: after each line end (see lineEnd()),
     * which each line but a last one without it keeps. An empty file has none. Read as
     * readFile() reads, so a path swapped for a FIFO has none either, rather than blocking
     * (#238).
     *
     * @return array<int, string>
     */
    public static function getLines(string $filePath): array
    {
        $contents = self::readFile($filePath);

        if ($contents === null || $contents === '') {
            return [];
        }

        $end = self::lineEnd($contents);
        $lines = explode($end, $contents);
        $last = array_pop($lines);

        foreach ($lines as $i => $line) {
            $lines[$i] = $line.$end;
        }

        if ($last !== '') {
            $lines[] = $last;
        }

        return $lines;
    }

    /**
     * The line end file() splits $contents at: "\n", unless auto_detect_line_endings is on
     * (deprecated since PHP 8.1, still honoured) and the first "\r" in $contents comes before
     * any "\n" and is not followed by one. Then it is "\r" for the whole file, as
     * php_stream_locate_eol() decides once from the first line end it finds.
     *
     * @return non-empty-string
     */
    private static function lineEnd(string $contents): string
    {
        $setting = ini_get('auto_detect_line_endings');

        if ($setting === false || ! self::iniBoolean($setting)) {
            return "\n";
        }

        $cr = strpos($contents, "\r");
        $lf = strpos($contents, "\n");

        return $cr !== false && $lf !== $cr + 1 && ($lf === false || $lf > $cr) ? "\r" : "\n";
    }

    /**
     * $value as PHP reads an ini boolean (zend_ini_parse_bool()): "true", "yes" or "on" in
     * any case and nothing else, or else whether atoi() reads it as non-zero. atoi() skips
     * leading C whitespace, takes a sign and the digits up to the first non-digit, and is
     * strtol() truncated to a C int: a value past a C long saturates at LONG_MAX (whose low
     * 32 bits are all ones) or LONG_MIN (whose low 32 bits are zero where a long has 64
     * bits), and the int is the low 32 bits.
     */
    private static function iniBoolean(string $value): bool
    {
        if (in_array(strtolower($value), ['true', 'yes', 'on'], true)) {
            return true;
        }

        if (preg_match('/^[ \t\n\x0B\f\r]*([+-]?)0*([0-9]*)/', $value, $match) !== 1 || $match[2] === '') {
            return false;
        }

        $longIs32Bit = PHP_OS_FAMILY === 'Windows' || PHP_INT_SIZE === 4;
        $longMax = $longIs32Bit ? '2147483647' : '9223372036854775807';
        $digits = $match[2];

        if (strlen($digits) > strlen($longMax) || (strlen($digits) === strlen($longMax) && strcmp($digits, $longMax) > 0)) {
            return $match[1] !== '-' || $longIs32Bit;
        }

        return $longIs32Bit || ((int) $digits & 0xFFFFFFFF) !== 0;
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
     * Uses token_get_all() to correctly distinguish between actual comments
     * and comment-like patterns inside strings (e.g., URLs containing "//").
     * Removes single-line (//, #), multi-line, and docblock comments while
     * preserving line numbering: a comment spanning lines is replaced by its
     * newlines. One without a newline is removed, or replaced by a single space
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

        $result = self::stripTokens(@token_get_all($code), false);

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
        $tokens = array_map(
            static fn (array|string $token): array|string => is_array($token) && $token[0] === T_INLINE_HTML
                ? [T_INLINE_HTML, str_repeat("\n", substr_count($token[1], "\n")), $token[2]]
                : $token,
            @token_get_all($code)
        );

        return self::stripTokens($tokens, false);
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

        $result = self::stripTokens(@token_get_all($code), true);

        if ($needsPrefix) {
            $result = (string) preg_replace('/^<\?php\s?/', '', $result);
        }

        return $result;
    }

    /**
     * The tokens of stripAllComments() or stripCommentsAndInlineHtml() ($blankStrings false)
     * or stripCommentsAndStrings() (true) put back together, each comment replaced by
     * commentReplacement() and every other token by strippedText().
     *
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     */
    private static function stripTokens(array $tokens, bool $blankStrings): string
    {
        $result = '';
        $before = ['', ''];
        $run = null;

        foreach ($tokens as $i => $token) {
            $text = is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                ? self::commentReplacement($tokens, $i, $before, $blankStrings, $run)
                : self::strippedText($token, $blankStrings);

            if ($text !== '') {
                $result .= $text;
                $before = [$before[1], $text];
            }
        }

        return $result;
    }

    /**
     * What is emitted for a token that is not a comment: its text, or with $blankStrings the
     * blanked form that keeps only its line count.
     *
     * @param  array{0: int, 1: string, 2: int}|string  $token
     */
    private static function strippedText(array|string $token, bool $blankStrings): string
    {
        if (! is_array($token)) {
            return $token;
        }

        if ($token[0] === T_YIELD_FROM) {
            return self::yieldFromText($token[1]);
        }

        if (! $blankStrings) {
            return $token[1];
        }

        // Strip single/double-quoted strings without interpolation.
        // Preserve closing quote + newline count so line numbers are stable
        // and the surrounding syntax remains roughly intact.
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $quote = substr($token[1], -1);

            return $quote.str_repeat("\n", substr_count($token[1], "\n")).$quote;
        }

        // Strip literal text chunks inside interpolated strings, heredocs,
        // nowdocs, and backtick exec (variables and code references in these
        // contexts are separate tokens and pass through unchanged), and inline
        // HTML outside PHP open/close tags.
        if ($token[0] === T_ENCAPSED_AND_WHITESPACE || $token[0] === T_INLINE_HTML) {
            return str_repeat("\n", substr_count($token[1], "\n"));
        }

        return $token[1];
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
            $kept .= $token->id === T_WHITESPACE ? $token->text : str_repeat("\n", substr_count($token->text, "\n"));
        }

        return substr($text, 0, 5).($kept === '' ? ' ' : $kept).substr($text, -4);
    }

    /**
     * What replaces the comment at position $i: its newlines, so line numbers stay put. A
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
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @param  array{string, string}  $before
     */
    private static function commentReplacement(array $tokens, int $i, array $before, bool $blankStrings, ?int &$run): string
    {
        $comment = $tokens[$i];
        $text = is_array($comment) ? $comment[1] : $comment;
        $newlines = substr_count($text, "\n");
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
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                if (str_contains($token[1], "\n")) {
                    break;
                }

                continue;
            }

            $run ??= $j;
            $after[] = self::strippedText($token, $blankStrings);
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
