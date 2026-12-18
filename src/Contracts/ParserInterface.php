<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Contracts;

use PhpParser\Node;

/**
 * Interface for code parsing operations.
 */
interface ParserInterface
{
    /**
     * Parse a PHP file and return AST.
     *
     * @phpstan-impure An implementation may cache, and a RecordingParserInterface writes its
     *                 failure log here, so state read before the call may not hold after it.
     *
     * @return array<Node>
     */
    public function parseFile(string $filePath): array;

    /**
     * Parse PHP code string and return AST.
     *
     * @phpstan-impure See parseFile().
     *
     * @return array<Node>
     */
    public function parseCode(string $code): array;

    /**
     * Find nodes of specific type.
     *
     * @param array<Node> $ast
     * @param class-string<Node> $nodeType
     * @return array<Node>
     */
    public function findNodes(array $ast, string $nodeType): array;

    /**
     * Find method calls by name, including nullsafe `?->` calls.
     *
     * The name is matched case-insensitively, as PHP resolves method names.
     *
     * @param array<Node> $ast
     * @return array<Node>
     */
    public function findMethodCalls(array $ast, string $methodName): array;

    /**
     * Find static calls by class and method name.
     *
     * Both names are matched case-insensitively, as PHP resolves them.
     *
     * @param array<Node> $ast
     * @return array<Node>
     */
    public function findStaticCalls(array $ast, string $className, string $methodName): array;

    /**
     * Traverse AST with NameResolver to resolve fully qualified class names.
     *
     * Must not throw on a name that parses but would not compile, such as a second import
     * reusing an alias: that name is ignored (the first import wins) and the rest resolves.
     *
     * By default, returns a resolved copy and leaves $ast unchanged. With
     * `['replaceNodes' => false]`, annotates the nodes of $ast in place (the `resolvedName`
     * attribute, the `namespacedName` property) and returns them. In both modes an
     * unqualified function or constant name inside a namespace that no `use function` or
     * `use const` imports stays a plain Name with no `resolvedName`, since PHP may fall back
     * to the global one at run time.
     *
     * @param  array<Node>  $ast
     * @param  array<string, bool>  $options  Options passed to NameResolver
     * @return array<Node>
     */
    public function resolveNames(array $ast, array $options = []): array;

    /**
     * Collect all 1-indexed line numbers that fall inside any string literal node.
     *
     * Returns a hashmap of [lineNumber => true] for O(1) lookup. Use with
     * isset($result[$lineNumber]) to test whether a line is inside a string.
     *
     * @param  array<Node>  $ast
     * @return array<int, true>
     */
    public function collectStringLines(array $ast): array;
}
