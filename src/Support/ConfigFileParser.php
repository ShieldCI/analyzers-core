<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Return_;
use ShieldCI\AnalyzersCore\Contracts\RecordingParserInterface;

/**
 * Reads what a `return [...]` config file actually says, over a parser you keep.
 *
 * Both answers this class gives are absences: no such key, no such nested key. An unparseable
 * file produces the same absence, and a caller that cannot tell the two apart reports a broken
 * config as a config that simply does not set the thing -- which is the quiet version of the
 * bug, because it looks like a finding rather than an error.
 *
 * The parser is a constructor dependency rather than a trailing argument for exactly that
 * reason. An optional parameter makes the evidence opt-in, so the default stays silent and
 * every new method has to remember to offer it again; a constructor makes it the only mode.
 * After a call, ask the parser you passed:
 *
 *     $parser = new AstParser();
 *     $config = (new ConfigFileParser($parser))->parseArray($path);
 *
 *     if ($parser->hasFailure($path)) {
 *         // would not parse -- not "defines no keys"
 *     }
 *
 * Typed to RecordingParserInterface rather than AstParser so a consumer can pass the parser it
 * already holds. It needs parseFile() and a readable failure log, and nothing else.
 *
 * Separate from ConfigFileHelper by subject, not by accident: that class answers path, line and
 * text questions and touches no AST, and this one only ever reads one. Keeping the split means
 * ConfigFileHelper imports no php-parser at all: where its text scan needs to know which array
 * the file returns, it asks returnedArrayLinesInCode() for plain line numbers.
 */
final class ConfigFileParser
{
    public function __construct(private readonly RecordingParserInterface $parser)
    {
    }

    /**
     * Extract top-level string key-value pairs from a config file that returns an array.
     *
     * A value is read only when the file alone decides it: string, int and float literals,
     * true/false/null, concatenation of literal strings, a sign on a literal number, and a
     * (bool)/(int)/(float)/(string) cast of any of those. isLiteral says whether that happened.
     * Anything else -- a constant, a class constant, __DIR__, an interpolated string, a call --
     * gives value null with isLiteral false, so `'key' => null` (isLiteral true) and "not
     * statically known" are different entries. A constant is never read as its own name.
     *
     * An env() call, also one wrapped in casts as Laravel 11+ ships `(bool) env('APP_DEBUG',
     * false)`, sets isEnvCall and is never literal. Its default argument, with the casts
     * applied, is read by the same rules into envDefault, and envDefaultIsLiteral separates
     * `env('X', null)` from a default that could not be read.
     *
     * Keys are read as PHP builds the array, where a later write replaces an earlier one. A
     * key is a quoted string or anything else the rules above read as a string, such as
     * `'sec'.'ure'`; a key read as null is the string key ''. A spread of an array literal,
     * `...['secure' => false]`, is read as if its items were written in its place. Something
     * the file alone cannot say may replace a key written before it -- a spread of anything
     * but an array literal, or a key that is not read, such as `$key` or a constant -- so that
     * key stays, at the line of its last authored copy, with the "not statically known" shape:
     * value null and every flag false. Reporting the earlier literal there would be reporting a
     * value the config may not have. A key written again below it is read as usual, because
     * that copy is the last word.
     *
     * A string key PHP stores as an int, such as '80', comes out under that int, as PHP gives
     * it. A spread appends int keys instead of writing over them, so a spread replaces no such
     * key: neither a '80' written inside a spread array literal nor whatever a spread of a
     * variable brings. A key that is not read outside a spread could be 80, so it still does.
     * An int, bool or float key and an unkeyed item are int keys too, so they replace no key
     * stored as a string. Whether one of them replaces a key such as '80' is not worked out:
     * `['80' => 1, 80 => 2]` reads 1, though PHP gives 2.
     *
     * An empty array means both "defines no string keys" and "would not parse". Ask the parser
     * you constructed this with which one happened.
     *
     * @return array<string, array{value: mixed, line: int, isEnvCall: bool, envDefault: mixed, envHasDefault: bool, isLiteral: bool, envDefaultIsLiteral: bool}>
     */
    public function parseArray(string $filePath): array
    {
        $array = $this->returnedArray($filePath);

        if (! $array instanceof Array_) {
            return [];
        }

        $result = [];

        foreach (self::effectiveItems($array) as $key => [$item, $isRead]) {
            if (! $isRead) {
                $result[$key] = [
                    'value' => null,
                    'line' => $item->getStartLine(),
                    'isEnvCall' => false,
                    'envDefault' => null,
                    'envHasDefault' => false,
                    'isLiteral' => false,
                    'envDefaultIsLiteral' => false,
                ];

                continue;
            }

            $isEnvCall = false;
            $envDefault = null;
            $envHasDefault = false;
            $envDefaultIsLiteral = false;

            // Peel the casts off first: `(bool) env(...)` is a Cast, and the env() call under it
            // is what decides the value at runtime.
            $casts = [];
            $node = $item->value;

            while ($node instanceof Cast) {
                $casts[] = $node;
                $node = $node->expr;
            }

            // Function names are case-insensitive, and env(...) builds a Closure, not a call.
            if ($node instanceof FuncCall
                && $node->name instanceof Name
                && strtolower($node->name->toString()) === 'env'
                && ! $node->isFirstClassCallable()
            ) {
                $isEnvCall = true;
                $isLiteral = false;
                $value = null;
                $arg = self::envDefaultArg($node);

                if ($arg !== null) {
                    $envHasDefault = true;
                    $default = self::readLiteral($arg->value);

                    foreach (array_reverse($casts) as $cast) {
                        $default = self::applyCast($cast, $default);
                    }

                    [$envDefaultIsLiteral, $envDefault] = $default;
                }
            } else {
                [$isLiteral, $value] = self::readLiteral($item->value);
            }

            $result[$key] = [
                'value' => $value,
                'line' => $item->getStartLine(),
                'isEnvCall' => $isEnvCall,
                'envDefault' => $envDefault,
                'envHasDefault' => $envHasDefault,
                'isLiteral' => $isLiteral,
                'envDefaultIsLiteral' => $envDefaultIsLiteral,
            ];
        }

        return $result;
    }

    /**
     * Line of a direct child key inside a top-level array key, or null.
     *
     * Only authored entries are found -- the key has to appear in the file, not merely be
     * present in the merged runtime config -- so callers can tell an entry somebody wrote from
     * one a package injects at runtime and that never appears in the file.
     *
     * Example: findNestedArrayKeyLine('config/logging.php', 'channels', 'single') returns the
     * line of `'single' => [` within `'channels' => [...]`.
     *
     * A key written twice keeps its last value in PHP, as it does in parseArray(), so for a
     * duplicated parent or child key the last copy is the one read. Keys are read as
     * parseArray() reads them, a spread of an array literal included, so a copy written inside
     * `...['channels' => [...]]` counts and can be that last copy. A spread or key the file
     * alone cannot read hides nothing here, unlike in parseArray(): it may change a value, but
     * the key was still written where it was written, and that line is the question.
     *
     * Null means both "no such authored key" and "would not parse". Ask the parser you
     * constructed this with which one happened.
     *
     * The full name is deliberate. ConfigFileHelper::findNestedKeyLine() is a different
     * question answered by scanning text, and the two must not read as variants of each other.
     *
     * @return int|null 1-indexed line number
     */
    public function findNestedArrayKeyLine(string $filePath, string $parentKey, string $childKey): ?int
    {
        $array = $this->returnedArray($filePath);

        if (! $array instanceof Array_) {
            return null;
        }

        $parentArray = self::findArrayItemValue($array, $parentKey);

        if (! $parentArray instanceof Array_) {
            return null;
        }

        $entry = self::effectiveItems($parentArray)[$childKey] ?? null;

        return $entry === null ? null : $entry[0]->getStartLine();
    }

    /**
     * First and last line of the array literal this code returns, by returnedArray()'s
     * reading, or null when there is not one to read.
     *
     * Reads code the caller already holds rather than a path, so nothing is read twice and
     * nothing goes into the parser's per-path AST cache. Null covers the same three
     * situations as returnedArray(); a parse failure is on the parser's failure log.
     *
     * @internal For ConfigFileHelper, whose text scan prefers a key inside these lines over
     *           one in code above the return. Not part of the public API.
     *
     * @return array{int, int}|null
     */
    public function returnedArrayLinesInCode(string $code): ?array
    {
        $array = self::returnedArrayIn($this->parser->parseCode($code));

        return $array instanceof Array_ ? [$array->getStartLine(), $array->getEndLine()] : null;
    }

    /**
     * The array literal a config file returns, or null when there is not one to read.
     *
     * Read in two stages, both confined to the file's own scope. A return inside a closure,
     * arrow function, function, method or class body belongs to that code, not to the file, so
     * neither stage ever looks inside one -- `$fallback = function () { return [...]; };` above
     * the real `return [...]` is not the config.
     *
     * First, the path the file always takes: its top-level statements, in order, and the bodies
     * on that path that always run -- a namespace, a `declare(...) { }` block, a bare `{ }`
     * block, a `do { } while` body no `break` or `continue` can leave, and a `try` body with its
     * `finally` block, where a return in the `finally` replaces one in the `try`. A `catch`
     * runs only on a throw, so it is not on the path. The first return on that path decides,
     * array or not, so a guarded override above the default -- `if (file_exists($local)) {
     * return require $local; } return [...];` -- reads the default.
     *
     * Failing that, the first array return inside the file's top-level control flow -- an
     * `if`/`else`, `try`/`catch`, `switch` or loop -- because PHP returns from the file from
     * there too, and that is the config `require` would give on the path through it.
     *
     * A `throw` is not modelled: both stages treat it as an ordinary statement, so a return
     * after an unconditional throw can still be read.
     *
     * Only an array literal returned in the file's own scope is read. A config built and
     * returned by a call -- `function cfg() { return [...]; } return cfg();`, or
     * `return $build();` -- reads as nothing, because the array is in the function, not in
     * the file.
     *
     * Null covers three different situations on purpose -- the file did not parse, it has no
     * return statement of its own, or its return gives something other than an array --
     * because no caller here can act differently on any of them. The one distinction that does
     * matter, "did not parse" versus "parsed and had nothing", is not made here: it is on the
     * parser's failure log, which outlives this call.
     */
    private function returnedArray(string $filePath): ?Array_
    {
        return self::returnedArrayIn($this->parser->parseFile($filePath));
    }

    /**
     * returnedArray() over a tree already parsed.
     *
     * @param  array<Node>  $ast
     */
    private static function returnedArrayIn(array $ast): ?Array_
    {
        /** @var \SplObjectStorage<Node\Stmt, int> $escapes */
        $escapes = new \SplObjectStorage();
        $returnNode = self::pathEnd($ast, $escapes);

        if ($returnNode !== null) {
            return $returnNode->expr instanceof Array_ ? $returnNode->expr : null;
        }

        return self::firstArrayReturn($ast);
    }

    /**
     * The first return on the path these statements always take, or null when it runs off the
     * end without one.
     *
     * @param  array<Node>  $stmts
     * @param  \SplObjectStorage<Node\Stmt, int>  $escapes  escapeDepth()'s memo
     */
    private static function pathEnd(array $stmts, \SplObjectStorage $escapes): ?Return_
    {
        foreach ($stmts as $stmt) {
            $returnNode = match (true) {
                $stmt instanceof Return_ => $stmt,
                $stmt instanceof Stmt\Namespace_, $stmt instanceof Stmt\Declare_ => self::pathEnd($stmt->stmts ?? [], $escapes),
                $stmt instanceof Stmt\Block => self::pathEnd($stmt->stmts, $escapes),
                // A break or continue that can leave the do body may skip its return, so such
                // a body is not on the path. One that belongs to a nested loop cannot.
                $stmt instanceof Stmt\Do_ => self::escapeDepth($stmt->stmts, $escapes) === 0 ? self::pathEnd($stmt->stmts, $escapes) : null,
                // The finally block runs last, so a return there replaces one in the try body.
                // The catch blocks run only on a throw and are left to stage 2.
                $stmt instanceof Stmt\TryCatch => self::pathEnd($stmt->finally->stmts ?? [], $escapes)
                    ?? self::pathEnd($stmt->stmts, $escapes),
                default => null,
            };

            if ($returnNode !== null) {
                return $returnNode;
            }
        }

        return null;
    }

    /**
     * How many enclosing loops a break or continue among these statements can leave: 0 when
     * none can leave the list they are in.
     *
     * `break` is `break 1`; a loop or switch it sits in takes one level off. A level that is not
     * a literal number could be anything, so it counts as leaving everything. A closure,
     * function or class is code of its own and is not looked into.
     *
     * Each statement is worked out once and kept in $memo, so nested do bodies -- each asked
     * about by pathEnd() -- cost one pass over the file, not one per level of nesting.
     *
     * @param  array<mixed>  $nodes
     * @param  \SplObjectStorage<Node\Stmt, int>  $memo
     */
    private static function escapeDepth(array $nodes, \SplObjectStorage $memo): int
    {
        $depth = 0;

        foreach ($nodes as $node) {
            if (! $node instanceof Node\Stmt || $node instanceof FunctionLike || $node instanceof ClassLike) {
                continue;
            }

            if (! isset($memo[$node])) {
                $memo[$node] = $node instanceof Stmt\Break_ || $node instanceof Stmt\Continue_
                    ? ($node->num === null ? 1 : ($node->num instanceof Node\Scalar\Int_ ? $node->num->value : PHP_INT_MAX))
                    : self::innerEscapeDepth($node, $memo);
            }

            $depth = max($depth, $memo[$node]);
        }

        return $depth;
    }

    /**
     * escapeDepth() of a statement's own children, less the level a loop or switch takes up.
     *
     * @param  \SplObjectStorage<Node\Stmt, int>  $memo
     */
    private static function innerEscapeDepth(Node\Stmt $stmt, \SplObjectStorage $memo): int
    {
        $depth = 0;

        foreach ($stmt->getSubNodeNames() as $name) {
            $depth = max($depth, self::escapeDepth(is_array($stmt->{$name}) ? $stmt->{$name} : [$stmt->{$name}], $memo));
        }

        $takesALevel = $stmt instanceof Stmt\For_ || $stmt instanceof Stmt\Foreach_ || $stmt instanceof Stmt\While_
            || $stmt instanceof Stmt\Do_ || $stmt instanceof Stmt\Switch_;

        return $takesALevel ? max(0, $depth - 1) : $depth;
    }

    /**
     * The array of the first `return [...]` among these nodes, in source order, that the file
     * itself runs.
     *
     * Only statements are walked: a return is a statement, and the only way an expression holds
     * one is a closure or an anonymous class, which is not the file's code. A function, method
     * or class declared as a statement is skipped for the same reason.
     *
     * @param  array<mixed>  $nodes
     */
    private static function firstArrayReturn(array $nodes): ?Array_
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Node\Stmt || $node instanceof FunctionLike || $node instanceof ClassLike) {
                continue;
            }

            if ($node instanceof Return_ && $node->expr instanceof Array_) {
                return $node->expr;
            }

            foreach ($node->getSubNodeNames() as $name) {
                $array = self::firstArrayReturn(is_array($node->{$name}) ? $node->{$name} : [$node->{$name}]);

                if ($array !== null) {
                    return $array;
                }
            }
        }

        return null;
    }

    /**
     * Return the value node of the array item with the given string key, or null.
     *
     * A key written twice keeps its last value in PHP, as it does in parseArray(), so the last
     * copy is the one returned, also when it sits in a spread array literal. A barrier does not
     * hide it: the caller asks where a key was written, not what it holds.
     */
    private static function findArrayItemValue(Array_ $array, string $key): ?Node
    {
        $entry = self::effectiveItems($array)[$key] ?? null;

        return $entry === null ? null : $entry[0]->value;
    }

    /**
     * The keys written as strings in an array literal, as PHP would store them and in order of
     * first write, each with the item of its last authored copy and whether that copy is still
     * the value.
     *
     * PHP stores a string such as '80' as the int key 80, so such a key comes out as an int.
     *
     * A spread of an array literal is read as if its items were written in its place, with one
     * difference PHP makes: a spread appends int keys instead of writing over them, so a key
     * stored as an int inside a spread replaces nothing and is passed over.
     *
     * A key that cannot be read is a barrier: it may replace any key written before it, so
     * those keys are no longer read. A spread of anything but an array literal, or a key that
     * cannot be read inside a spread, is a barrier for keys stored as strings only, because
     * whatever int keys it brings are appended.
     *
     * Rather than revisit every key at each barrier, each write and each barrier take the next
     * number from one counter, and a key is read when its last write came after the last
     * barrier that applies to it -- one pass, however many barriers there are.
     *
     * The int keys a file writes itself, such as `80 => 2`, are not matched against a key
     * stored as an int here, so `['80' => 1, 80 => 2]` still reads 1. That is not handled.
     *
     * @return array<array-key, array{Node\ArrayItem, bool}>
     */
    private static function effectiveItems(Array_ $array): array
    {
        $writes = [];
        $clock = 0;
        $barrier = 0;
        $stringBarrier = 0;

        self::collectItems($array, false, $writes, $clock, $barrier, $stringBarrier);

        $items = [];

        foreach ($writes as $key => [$item, $writtenAt]) {
            $items[$key] = [$item, $writtenAt > $barrier && (is_int($key) || $writtenAt > $stringBarrier)];
        }

        return $items;
    }

    /**
     * effectiveItems()'s walk, into a spread array literal as into the array itself.
     *
     * @param  array<array-key, array{Node\ArrayItem, int}>  $writes  key => [last copy, its clock]
     * @param  int  $barrier  clock of the last barrier for every key
     * @param  int  $stringBarrier  clock of the last barrier for keys stored as strings
     */
    private static function collectItems(Array_ $array, bool $inSpread, array &$writes, int &$clock, int &$barrier, int &$stringBarrier): void
    {
        foreach ($array->items as $item) {
            if ($item->unpack) {
                if ($item->value instanceof Array_) {
                    self::collectItems($item->value, true, $writes, $clock, $barrier, $stringBarrier);
                } else {
                    $stringBarrier = ++$clock;
                }

                continue;
            }

            if ($item->key === null) {
                continue;
            }

            $key = self::readKey($item->key);

            if ($key === null) {
                if ($inSpread) {
                    $stringBarrier = ++$clock;
                } else {
                    $barrier = ++$clock;
                }

                continue;
            }

            if ($key === false) {
                continue;
            }

            // The key PHP stores: '80' becomes 80, which a spread appends instead of writing.
            $stored = array_key_first([$key => true]);

            if (! ($inSpread && is_int($stored))) {
                $writes[$stored] = [$item, ++$clock];
            }
        }
    }

    /**
     * The key an item key gives as read, before PHP turns a numeric string such as '80' into an
     * int; false when the key is an int, a bool or a float; null when the file alone cannot say.
     *
     * Read by readLiteral(): null is the string key ''. The caller makes the int conversion, so
     * '80' comes back as a string here. A key that is an int, a bool or a float never replaces a
     * key PHP stores as a string, so the caller can let it pass; an unread key may be any key,
     * so it cannot.
     */
    private static function readKey(Node\Expr $key): string|false|null
    {
        [$isLiteral, $value] = self::readLiteral($key);

        if (! $isLiteral) {
            return null;
        }

        return match (true) {
            is_string($value) => $value,
            $value === null => '',
            default => false,
        };
    }

    /**
     * The argument env() receives as its `default` parameter, or null when there is none.
     *
     * That is an argument named `default`, or an unnamed second one -- never just whatever sits
     * second, because in `env(default: false, key: 'X')` that is the key.
     */
    private static function envDefaultArg(FuncCall $call): ?Node\Arg
    {
        foreach ($call->getArgs() as $position => $arg) {
            if ($arg->name === null ? $position === 1 : $arg->name->toString() === 'default') {
                return $arg;
            }
        }

        return null;
    }

    /**
     * Read the value an expression has from the file alone, as [isLiteral, value].
     *
     * The flag is the answer and the value only means something when it is true: a literal
     * null and an unread expression both carry null, so a caller that drops the flag is back
     * to not being able to tell them apart.
     *
     * @return array{bool, mixed}
     */
    private static function readLiteral(Node $node): array
    {
        if ($node instanceof Node\Scalar\String_
            || $node instanceof Node\Scalar\LNumber
            || $node instanceof Node\Scalar\DNumber
        ) {
            return [true, $node->value];
        }

        if ($node instanceof ConstFetch) {
            return match (strtolower($node->name->toString())) {
                'true' => [true, true],
                'false' => [true, false],
                'null' => [true, null],
                default => self::unread(),
            };
        }

        if ($node instanceof Concat) {
            [$leftIsLiteral, $left] = self::readLiteral($node->left);
            [$rightIsLiteral, $right] = self::readLiteral($node->right);

            return $leftIsLiteral && $rightIsLiteral && is_string($left) && is_string($right)
                ? [true, $left.$right]
                : self::unread();
        }

        if ($node instanceof UnaryMinus || $node instanceof UnaryPlus) {
            [$isLiteral, $number] = self::readLiteral($node->expr);

            if (! $isLiteral || ! (is_int($number) || is_float($number))) {
                return self::unread();
            }

            return [true, $node instanceof UnaryMinus ? -$number : $number];
        }

        if ($node instanceof Cast) {
            return self::applyCast($node, self::readLiteral($node->expr));
        }

        return self::unread();
    }

    /**
     * Apply a scalar cast to an already-read value, as PHP would at runtime.
     *
     * (array), (object) and (unset) give no scalar, and a cast cannot make an unread value
     * read. An (int) cast of a float with no int value is left unread too: PHP 8.5 warns on
     * it, and an analyzer must not trip a warning over a config file.
     *
     * @param  array{bool, mixed}  $read
     * @return array{bool, mixed}
     */
    private static function applyCast(Cast $cast, array $read): array
    {
        [$isLiteral, $value] = $read;

        if (! $isLiteral || ! ($value === null || is_scalar($value))) {
            return self::unread();
        }

        if ($cast instanceof Cast\Int_
            && is_float($value)
            && ! ($value >= (float) PHP_INT_MIN && $value < (float) PHP_INT_MAX)
        ) {
            return self::unread();
        }

        return match (true) {
            $cast instanceof Cast\Bool_ => [true, (bool) $value],
            $cast instanceof Cast\Int_ => [true, (int) $value],
            $cast instanceof Cast\Double => [true, (float) $value],
            $cast instanceof Cast\String_ => [true, (string) $value],
            default => self::unread(),
        };
    }

    /**
     * @return array{false, null}
     */
    private static function unread(): array
    {
        return [false, null];
    }
}
