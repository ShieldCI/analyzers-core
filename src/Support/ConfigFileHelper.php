<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

use ShieldCI\AnalyzersCore\ValueObjects\Location;

/**
 * Helper utilities for working with Laravel configuration files.
 */
class ConfigFileHelper
{
    /**
     * A key that starts a line, as a top-level key of a config array does.
     */
    private const TOP_LEVEL_KEY = '/^\s*[\'"][a-zA-Z_][a-zA-Z0-9_]*[\'"]\s*=>/';

    /**
     * The last config file read, by contents: its lines with comments stripped and strings
     * kept, the stripped text, and -- once a lookup needed it -- readConfig()'s reading of
     * it. One file at a time, so memory stays flat however many files are looked up, while
     * the several lookups an analyzer makes in one file parse it once.
     *
     * @var array{contents: string, stripped: string, lines: array<int, array{string, string, string}>, read: array{array<int, array{string, string, string}>, array{int, int}|null, bool}|null}|null
     */
    private static ?array $lastRead = null;

    /**
     * The parser readConfig() reads the returned array with, built on first use and kept.
     * Its failure log is read after every parse -- a failure means the file is read as text
     * alone -- and emptied, and it caches nothing, because it is only given code, never a path.
     */
    private static ?AstParser $parser = null;

    /**
     * Get the path to a config file.
     *
     * @param  string  $basePath  Base path of the application
     * @param  string  $file  Config file name (with or without .php extension)
     * @param  callable|null  $fallback  Optional fallback function to get config path (e.g., config_path())
     * @return string
     */
    public static function getConfigPath(string $basePath, string $file, ?callable $fallback = null): string
    {
        // Remove .php extension if present
        $file = preg_replace('/\.php$/', '', $file);

        // If basePath is empty, try fallback. Compared against '' rather than
        // empty(), which reads a base path of '0' as no base path at all.
        if ($basePath === '' && $fallback !== null) {
            $result = $fallback($file.'.php');
            if (is_string($result)) {
                return $result;
            }
        }

        // Construct path from basePath. PathHelper::join() rather than a local
        // rtrim($basePath, '/'), which left a trailing backslash on a Windows
        // base path and answered 'C:\app\/config/cache.php'.
        if ($basePath !== '') {
            return PathHelper::join($basePath, 'config/'.$file.'.php');
        }

        // Last resort: relative path
        return 'config/'.$file.'.php';
    }

    /**
     * Locate a key inside a config file, or report no location when the file is not published.
     *
     * Laravel merges the framework's own config when an application has not published its
     * own copy, so a correct config() value never implies the file is on disk. This tells
     * apart the three cases findKeyLine() collapses onto line 1:
     *
     *  - the file is not there at all           -> null
     *  - the file is there and holds the key    -> relative path plus the real line
     *  - the file is there without the key      -> relative path, no line
     *
     * A file outside open_basedir counts as not there: the check runs quietly
     * (QuietProbe::run()), so the refusal never reaches a host handler that throws on
     * warnings (#121). locateNestedConfigKey() does the same.
     *
     * The config_path() fallback that getConfigPath() accepts is deliberately not exposed
     * here. It is only consulted for an empty base path, which the analyzer base classes
     * cannot produce, and calling it would put a framework global into this package.
     * Callers that genuinely need it should keep using getConfigPath() directly.
     *
     * @param  string  $basePath  Absolute path to the application root
     * @param  string  $file  Config file name, with or without the .php extension
     * @param  string  $key  The key to locate (e.g., 'default', 'mysql')
     * @param  string|null  $parentKey  Optional parent array to search within (e.g., 'connections')
     */
    public static function locateConfigKey(
        string $basePath,
        string $file,
        string $key,
        ?string $parentKey = null
    ): ?Location {
        $configFile = self::getConfigPath($basePath, $file);

        if (! QuietProbe::run(static fn (): bool => is_file($configFile))) {
            return null;
        }

        // getConfigPath() builds "<basePath>/config/<file>.php", so the relative form is
        // the same call with no base path rather than something to strip back off.
        return new Location(
            self::getConfigPath('', $file),
            self::findKeyLineOrNull($configFile, $key, $parentKey)
        );
    }

    /**
     * Locate a key nested inside a named item of a config array, or report no location
     * when the file is not published.
     *
     * The locateConfigKey() of findNestedKeyLine(): same three-way answer, but for the
     * "find 'driver' inside stores.redis" search rather than "find 'driver' after the
     * first 'redis' key". The distinction matters because findKeyLine()'s parent scope
     * only ends at a top-level key, so on a store that does not carry the key it walks
     * into the next store and answers with its line.
     *
     * Argument order mirrors findNestedKeyLine() deliberately. A second ordering for the
     * same search is how a call gets written the wrong way round.
     *
     * @param  string  $basePath  Absolute path to the application root
     * @param  string  $file  Config file name, with or without the .php extension
     * @param  string  $parentKey  Parent array key (e.g., 'stores', 'connections')
     * @param  string  $nestedKey  Nested key to locate (e.g., 'driver')
     * @param  string  $nestedValue  Name of the parent item to search within (e.g., 'redis')
     */
    public static function locateNestedConfigKey(
        string $basePath,
        string $file,
        string $parentKey,
        string $nestedKey,
        string $nestedValue
    ): ?Location {
        $configFile = self::getConfigPath($basePath, $file);

        if (! QuietProbe::run(static fn (): bool => is_file($configFile))) {
            return null;
        }

        return new Location(
            self::getConfigPath('', $file),
            self::findNestedKeyLineOrNull($configFile, $parentKey, $nestedKey, $nestedValue)
        );
    }

    /**
     * Find the line number where a specific key is defined in a config file.
     * Keys inside any kind of comment, block and docblock included, are not matches, and
     * neither is key-like text inside a string value (`'help' => "set 'default' => 'x'"`).
     *
     * A key inside the array the file returns is preferred, as ConfigFileParser reads it, so
     * `'key' => ...` in a closure, function, method or variable above the `return` does not
     * win. With a parent key, the parent has to be inside that array too, and when it is,
     * that array alone answers: a key it lacks is absent. Otherwise -- no parent key and no
     * match in that array, a parent that array does not hold, or a file that does not parse
     * or returns no array literal -- the whole file is read, so a key the config reaches
     * through a variable is still found.
     *
     * The returned array is the one ConfigFileParser reads, so a conditional array return
     * above an always-reached one loses to it, and the line answered is that of the value
     * consumers read.
     *
     * The search follows brackets, whatever the indentation (a bracket inside a string, key
     * or value, is not counted). When the key is written more than once, the first copy
     * inside the fewest brackets answers, so the top-level `'prefix'` beats a store's
     * `'prefix'` written above it, and a key written only nested still answers.
     *
     * With a parent key, the parent's copies are searched a bracket depth at a time, those
     * inside the fewest brackets first, and a deeper copy only when no shallower one holds
     * the key. So `'legacy' => ['connections' => ...]` never answers for a top-level
     * `'connections'` that holds the key, while database.php's top-level `'default' => env(...)`
     * does not hide `redis.default.host`. Among the copies at one depth, the first direct key
     * of one of them answers, as findNestedKeyLine() reads one (an array passed to a call,
     * picked by a ternary or spread counts as the value's own), so a same-named key inside an
     * earlier item of the parent does not. Failing a direct key, the first copy inside the
     * fewest brackets anywhere in those copies' values answers. A value ends at the comma or
     * bracket that closes it, so `'queue' => ['connection' => ...]` after the parent is not a
     * match, and a parent whose value opens no bracket (`'stores' => $stores,`) holds nothing.
     *
     * A file that does not parse is read as plain text: string values are not blanked, the
     * first line holding the key answers, and with a parent the search starts on the line
     * after its first copy and ends just after the next top-level key's line (one at column 4
     * or less, other than the parent or the key itself) is searched, with no later copy
     * looked at, as it always did.
     *
     * Answers 1 both when the file cannot be read and when the key is absent.
     * Use locateConfigKey() when those two need telling apart.
     *
     * @param  string  $configFile  Full path to the config file
     * @param  string  $key  The key to find (e.g., 'default', 'prefix')
     * @param  string|null  $parentKey  Optional parent key to search within (e.g., 'connections', 'stores')
     * @return int  Line number (1-indexed), or 1 if not found
     */
    public static function findKeyLine(string $configFile, string $key, ?string $parentKey = null): int
    {
        return self::findKeyLineOrNull($configFile, $key, $parentKey) ?? 1;
    }

    /**
     * Find the line of a key, or null when the file cannot be read or the key is not there.
     *
     * findKeyLine() collapses both of those onto 1, which callers cannot tell from a key
     * genuinely on line 1. Keeping the honest answer here lets locateConfigKey() report a
     * file without a line instead of inventing one.
     */
    private static function findKeyLineOrNull(string $configFile, string $key, ?string $parentKey = null): ?int
    {
        $read = self::readConfig($configFile, $key);

        if ($read === null) {
            return null;
        }

        [$lines, $range, $parsed] = $read;

        if (! $parsed) {
            return self::scanForKey($lines, $key, $parentKey);
        }

        // A returned array that holds the parent answers for it, also with no match: a parent
        // of the same name above the return is not the config's.
        if ($parentKey !== null && $range !== null
            && preg_grep(self::keyPattern($parentKey), array_column(self::linesWithin($lines, $range), 1)) !== []
        ) {
            return self::walkForKey($lines, $key, $parentKey, $range);
        }

        return self::inRangeFirst($range, static fn (?array $within): ?int => self::walkForKey($lines, $key, $parentKey, $within));
    }

    /**
     * The findKeyLine() search of a file that parsed, over the lines from $within's first to
     * its last, or over the whole file when $within is null.
     *
     * Without a parent, the first copy of the key inside the fewest brackets answers. With
     * one, the parent's copies are taken a bracket depth at a time, the shallowest first, and
     * the first depth at which one holds the key answers (see keyInParents()).
     *
     * @param  array<int, array{string, string, string}>  $lines
     * @param  array{int, int}|null  $within
     */
    private static function walkForKey(array $lines, string $key, ?string $parentKey, ?array $within): ?int
    {
        $lines = self::linesWithin($lines, $within);
        $text = implode("\n", array_column($lines, 1));
        $code = self::shortArrays(implode("\n", array_column($lines, 2)));
        $keys = self::keyOffsets($text, $key);

        if ($parentKey === null) {
            $shallowest = self::shallowest($code, $keys);

            return $shallowest === [] ? null : self::lineAt($lines, $text, reset($shallowest));
        }

        foreach (self::byDepth($code, self::keyOffsets($text, $parentKey)) as $parents) {
            $keyOffset = self::keyInParents($code, array_keys($parents), $keys);

            if ($keyOffset !== null) {
                return self::lineAt($lines, $text, $keyOffset);
            }
        }

        return null;
    }

    /**
     * The offset of the key that answers for the parents whose values start at $parents, all
     * inside the same number of brackets, or null when none of them holds it: the first
     * direct key of one of them, or failing that the first of $keys inside the fewest
     * brackets anywhere in their values.
     *
     * @param  list<int>  $parents
     * @param  array<int, int>  $keys
     */
    private static function keyInParents(string $code, array $parents, array $keys): ?int
    {
        $values = [];

        foreach ($parents as $parentValue) {
            foreach (self::directKeys($code, $parentValue, $keys) as $keyOffset) {
                return $keyOffset;
            }

            $values[$parentValue] = self::valueEnd($code, $parentValue);
        }

        $inside = self::shallowest($code, array_filter($keys, static function (int $offset) use ($values): bool {
            foreach ($values as $from => $to) {
                if ($offset >= $from && $offset < $to) {
                    return true;
                }
            }

            return false;
        }));

        return $inside === [] ? null : reset($inside);
    }

    /**
     * The offset where the value starting at $from ends: the comma or closing bracket after
     * it that no bracket of its own encloses. $code is as directKeys() reads it.
     */
    private static function valueEnd(string $code, int $from): int
    {
        $depth = 0;
        $length = strlen($code);

        for ($i = $from + strcspn($code, '[](){},', $from); $i < $length && ($depth > 0 || ! str_contains('])},', $code[$i])); $i += 1 + strcspn($code, '[](){},', $i + 1)) {
            $depth += str_contains('[({', $code[$i]) ? 1 : ($code[$i] === ',' ? 0 : -1);
        }

        return $i;
    }

    /**
     * The 1-indexed line of the offset $offset in $text, the lines of $lines joined by "\n".
     *
     * @param  array<int, array{string, string, string}>  $lines
     */
    private static function lineAt(array $lines, string $text, int $offset): int
    {
        return (int) array_key_first($lines) + substr_count($text, "\n", 0, $offset) + 1;
    }

    /**
     * The findKeyLine() text scan of a file that did not parse.
     *
     * With a parent, the search starts after its first copy and ends at the first top-level
     * key after it, as it always did: with brackets that cannot be counted, a later copy of
     * the parent cannot be told from a sibling's key.
     *
     * @param  array<int, array{string, string, string}>  $lines
     */
    private static function scanForKey(array $lines, string $key, ?string $parentKey): ?int
    {
        $inParentArray = $parentKey === null;

        foreach ($lines as $lineNumber => [$line, $lineWithoutComments]) {
            // If we have a parent key, detect when we enter that array
            if ($parentKey !== null && ! $inParentArray) {
                $inParentArray = preg_match(self::keyPattern($parentKey), $lineWithoutComments) === 1;

                continue;
            }

            // Look for array key pattern: 'key' => or "key" => or 'key'=> (with optional spaces)
            // This ensures we match actual array keys, not strings in comments or values
            if (preg_match(self::keyPattern($key), $lineWithoutComments) === 1) {
                return $lineNumber + 1;
            }

            // Text alone: a top-level key ends the parent array
            if ($parentKey !== null && self::isTopLevelKey($line, $lineWithoutComments, $parentKey, $key)) {
                break;
            }
        }

        return null;
    }

    /**
     * The bracket depth after $text, starting from $depth.
     */
    private static function countBrackets(string $text, int $depth): int
    {
        $opens = substr_count($text, '[') + substr_count($text, '(') + substr_count($text, '{');
        $closes = substr_count($text, ']') + substr_count($text, ')') + substr_count($text, '}');

        return $depth + $opens - $closes;
    }

    /**
     * Find the line number where a nested key is defined within a parent array.
     * For example, find 'driver' within a specific 'store' in the 'stores' array.
     *
     * Read as findKeyLine() reads: comments and string values are not keys, and the array
     * the file returns is searched first. When it holds the parent, it gives the answer:
     * the key, the named item's own line, or failing both the parent's line there. The whole
     * file is read only when the returned array does not hold the parent.
     *
     * The search follows brackets, whatever the indentation: the item has to be a key of the
     * parent's own array, and the nested key one of the item's, not of an array that is itself
     * an element of either. An array passed to a call, picked by a ternary or spread with
     * `...` counts as the value's own (`array_merge(['driver' => ...], $x)`). An item whose
     * value is no array (`'redis' => $redis,`) answers its own line.
     *
     * When the parent key is written more than once, only the copies inside the fewest
     * brackets count, so `'legacy' => ['stores' => ...]` never answers for `'stores'`. Among
     * those, and among copies of the item in one parent, the first that leads to the nested
     * key answers, then the first copy of the item, then the first of the parent.
     *
     * A file that does not parse is read as plain text: the search starts at the first copy of
     * the parent, the item has to be written `'redis' => [`, its first sub-array ends it, and
     * a top-level key (one at column 4 or less) ends the parent.
     *
     * Answers 1 both when the file cannot be read and when the parent key is absent.
     * Use locateNestedConfigKey() when those two need telling apart.
     *
     * @param  string  $configFile  Full path to the config file
     * @param  string  $parentKey  Parent array key (e.g., 'stores', 'connections')
     * @param  string  $nestedKey  Nested key to find (e.g., 'driver')
     * @param  string  $nestedValue  Value of the parent item to search within (e.g., 'redis', 'mysql')
     * @return int  Line number (1-indexed), or 1 if not found
     */
    public static function findNestedKeyLine(string $configFile, string $parentKey, string $nestedKey, string $nestedValue): int
    {
        return self::findNestedKeyLineOrNull($configFile, $parentKey, $nestedKey, $nestedValue) ?? 1;
    }

    /**
     * Find the line of a nested key, or null when the file cannot be read or the parent
     * key is not in it.
     *
     * The honest twin of findNestedKeyLine(), which collapses both onto 1. A parent array
     * that simply lacks the named item is not one of those cases: that still answers the
     * parent's own line, which is a real place to look.
     */
    private static function findNestedKeyLineOrNull(string $configFile, string $parentKey, string $nestedKey, string $nestedValue): ?int
    {
        // Every answer but null needs the parent key somewhere, so it decides whether the
        // returned array is worth a parse.
        $read = self::readConfig($configFile, $parentKey);

        if ($read === null) {
            return null;
        }

        [$lines, $range, $parsed] = $read;

        if ($parsed) {
            return self::inRangeFirst($range, static fn (?array $within): ?int => self::walkForNestedKey($lines, $parentKey, $nestedKey, $nestedValue, $within));
        }

        // Fallback: the parent key's own line.
        return self::scanForNestedKey($lines, $parentKey, $nestedKey, $nestedValue)
            ?? self::scanForKey($lines, $parentKey, null);
    }

    /**
     * The findNestedKeyLine() search of a file that parsed, over the lines from $within's
     * first to its last, or over the whole file when $within is null. Null when they do not
     * hold the parent.
     *
     * @param  array<int, array{string, string, string}>  $lines
     * @param  array{int, int}|null  $within
     */
    private static function walkForNestedKey(array $lines, string $parentKey, string $nestedKey, string $nestedValue, ?array $within): ?int
    {
        $lines = self::linesWithin($lines, $within);
        $text = implode("\n", array_column($lines, 1));
        $code = self::shortArrays(implode("\n", array_column($lines, 2)));
        $parents = self::shallowest($code, self::keyOffsets($text, $parentKey));

        if ($parents === []) {
            return null;
        }

        $items = self::keyOffsets($text, $nestedValue);
        $keys = self::keyOffsets($text, $nestedKey);
        $firstItem = null;

        foreach (array_keys($parents) as $parentValue) {
            foreach (self::directKeys($code, $parentValue, $items) as $itemValue => $itemOffset) {
                foreach (self::directKeys($code, $itemValue, $keys) as $keyOffset) {
                    return self::lineAt($lines, $text, $keyOffset);
                }

                $firstItem ??= $itemOffset;
            }
        }

        return self::lineAt($lines, $text, $firstItem ?? reset($parents));
    }

    /**
     * The offset of every $key in $text, by the offset just after its arrow, where its value
     * starts.
     *
     * @return array<int, int>
     */
    private static function keyOffsets(string $text, string $key): array
    {
        preg_match_all(self::keyPattern($key), $text, $matches, PREG_OFFSET_CAPTURE);
        $offsets = [];

        foreach ($matches[0] as [$match, $offset]) {
            $offsets[$offset + strlen($match)] = $offset;
        }

        return $offsets;
    }

    /**
     * $code with the `(` of each `array(` turned into a `[`, the length kept. A method named
     * array (`$config->array(...)`) is a call and stays as it is.
     */
    private static function shortArrays(string $code): string
    {
        return preg_replace('/(?:->|::)\s*+array\b(*SKIP)(*FAIL)|(?<![\w\\\\$\x80-\xff])(array\s*+)\(/i', '$1[', $code) ?? $code;
    }

    /**
     * Those of $keys (see keyOffsets()) that are inside the fewest brackets.
     *
     * @param  array<int, int>  $keys
     * @return array<int, int>
     */
    private static function shallowest(string $code, array $keys): array
    {
        $byDepth = self::byDepth($code, $keys);

        return $byDepth === [] ? [] : reset($byDepth);
    }

    /**
     * $keys (see keyOffsets()) grouped by the number of brackets they are inside, the fewest
     * first, each group in the order of $keys.
     *
     * @param  array<int, int>  $keys
     * @return array<int, array<int, int>>
     */
    private static function byDepth(string $code, array $keys): array
    {
        $byDepth = [];
        $depth = 0;
        $from = 0;

        foreach ($keys as $value => $offset) {
            $depth = self::countBrackets(substr($code, $from, $value - $from), $depth);
            $byDepth[$depth][$value] = $offset;
            $from = $value;
        }

        ksort($byDepth);

        return $byDepth;
    }

    /**
     * Those of $keys (see keyOffsets()) that are direct keys of the value starting at $from.
     *
     * A direct key is one of an array the value is made of: the array itself, or one in a
     * call, ternary, closure or match arm (`array_merge([...], $x)`). What an element of such
     * an array holds is not the value's own, unless the element is spread (`...[...]`).
     *
     * $code is shortArrays()'s, with every string blanked, so each bracket and comma in it is
     * code and each array opens with a `[`.
     *
     * @param  array<int, int>  $keys
     * @return \Generator<int, int>
     */
    private static function directKeys(string $code, int $from, array $keys): \Generator
    {
        // For each open bracket, whether the current element of its array is spread, or null
        // when it is no array's. $hidden counts the brackets open in an element that is not.
        $open = [];
        $hidden = 0;
        $length = strlen($code);

        for ($i = $from + strcspn($code, '[](){},=', $from); $i < $length; $i += 1 + strcspn($code, '[](){},=', $i + 1)) {
            $char = $code[$i];
            $spread = $open === [] ? null : $open[count($open) - 1];

            if ($char === '[' || $char === '(' || $char === '{') {
                if ($hidden > 0 || $spread === false) {
                    $hidden++;
                } else {
                    $open[] = $char === '[' ? self::isSpread($code, $i + 1) : null;
                }
            } elseif ($hidden > 0) {
                $hidden -= str_contains('])}', $char) ? 1 : 0;
            } elseif ($char === '=') {
                if ($spread !== null && isset($keys[$i + 2])) {
                    yield $i + 2 => $keys[$i + 2];
                }
            } elseif ($open === []) {
                break;
            } elseif ($char !== ',') {
                array_pop($open);
            } elseif ($spread !== null) {
                $open[count($open) - 1] = self::isSpread($code, $i + 1);
            }
        }
    }

    /**
     * Whether the array element starting at $offset is spread.
     */
    private static function isSpread(string $code, int $offset): bool
    {
        return substr_compare($code, '...', $offset + strspn($code, " \t\r\n", $offset), 3) === 0;
    }

    /**
     * The findNestedKeyLine() text scan of a file that did not parse. Null when the named item
     * was not found.
     *
     * @param  array<int, array{string, string, string}>  $lines
     */
    private static function scanForNestedKey(array $lines, string $parentKey, string $nestedKey, string $nestedValue): ?int
    {
        $inParentArray = false;
        $inNestedArray = false;
        $nestedArrayStartLine = 1; // Default to line 1 (never 0, as line numbers are 1-indexed)

        foreach ($lines as $lineNumber => [$line, $lineWithoutComments]) {
            // Detect when we enter the parent array
            if (! $inParentArray) {
                $inParentArray = preg_match(self::keyPattern($parentKey), $lineWithoutComments) === 1;

                continue;
            }

            // Look for the nested value as an array key (e.g., 'redis' => [)
            if (! $inNestedArray) {
                $nestedPattern = '/[\'"](?:'.preg_quote($nestedValue, '/').')[\'"]\s*=>\s*\[/';
                if (preg_match($nestedPattern, $lineWithoutComments) === 1) {
                    $inNestedArray = true;
                    $nestedArrayStartLine = $lineNumber + 1;

                    // Continue to search for the nested key within this array
                    continue;
                }
            }

            if ($inNestedArray) {
                // Stop if we hit the next nested array (different store) or closing bracket
                $nextNestedPattern = '/[\'"][a-zA-Z_][a-zA-Z0-9_]*[\'"]\s*=>\s*\[/';
                $nextNestedMatch = preg_match($nextNestedPattern, $lineWithoutComments);
                $closingBracketMatch = preg_match('/^\s*\]/', $lineWithoutComments);

                if (($nextNestedMatch === 1 && $lineNumber >= $nestedArrayStartLine) || $closingBracketMatch === 1) {
                    // If we haven't found the nested key yet, return the nested array start line
                    return $nestedArrayStartLine;
                }

                // Look for the nested key (e.g., 'driver' =>)
                if (preg_match(self::keyPattern($nestedKey), $lineWithoutComments) === 1) {
                    return $lineNumber + 1;
                }
            }

            // If we hit another top-level key, we've left the parent array
            if (preg_match(self::TOP_LEVEL_KEY, $lineWithoutComments) === 1 && self::indentOf($line) <= 4) {
                break;
            }
        }

        return null;
    }

    /**
     * Whether a line starts with a top-level key other than the parent or the target.
     *
     * Top-level keys are usually at column 0-4, and the indentation is measured on the line
     * as written, so a comment in front of the key does not shift it.
     */
    private static function isTopLevelKey(string $line, string $lineWithoutComments, string $parentKey, string $key): bool
    {
        return preg_match(self::TOP_LEVEL_KEY, $lineWithoutComments) === 1
            && preg_match('/^\s*[\'"](?:'.preg_quote($parentKey, '/').'|'.preg_quote($key, '/').')[\'"]\s*=>/', $lineWithoutComments) !== 1
            && self::indentOf($line) <= 4;
    }

    private static function indentOf(string $line): int
    {
        return strlen($line) - strlen(ltrim($line));
    }

    /**
     * The pattern of an array key: 'key' => or "key" => or 'key'=> (with optional spaces).
     */
    private static function keyPattern(string $key): string
    {
        return '/[\'"](?:'.preg_quote($key, '/').')[\'"]\s*=>/';
    }

    /**
     * The answer of $scan over the lines of the returned array, or over the whole file when
     * those lines give none or there is no returned array to read.
     *
     * @param  array{int, int}|null  $range
     * @param  callable(array{int, int}|null): ?int  $scan
     */
    private static function inRangeFirst(?array $range, callable $scan): ?int
    {
        return ($range !== null ? $scan($range) : null) ?? $scan(null);
    }

    /**
     * The lines from $within's first to its last, keyed by 0-indexed line number, or every
     * line when $within is null.
     *
     * @param  array<int, array{string, string, string}>  $lines
     * @param  array{int, int}|null  $within
     * @return array<int, array{string, string, string}>
     */
    private static function linesWithin(array $lines, ?array $within): array
    {
        return $within === null ? $lines : array_slice($lines, $within[0] - 1, $within[1] - $within[0] + 1, true);
    }

    /**
     * Read a config file for a lookup of $key, as [lines, range, parsed], or null when the
     * file cannot be read.
     *
     * Lines are pairs of each line as written and the same line with its comments removed.
     * The comments come out of the whole file through the tokenizer rather than line by
     * line, so a key inside a block or docblock comment is hidden too, and a '//' or '#'
     * inside a string is left alone. Line numbering survives because a comment is replaced
     * with as many newlines as it spanned. The line as written is kept for measuring
     * indentation, which a comment in front of a key would otherwise shift.
     *
     * When the file parses, its string values are blanked too (see blankStrings()), so
     * key-like text inside a value, or a heredoc or nowdoc body, is not read as a key, and
     * range is the first and last line of the array it returns, as ConfigFileParser reads
     * it, or null when it returns none. A file that does not parse keeps its strings -- an
     * unbalanced quote would otherwise blank every key after it -- and has no range.
     *
     * When the text does not hold $key as a key even with the strings kept, blanking can only
     * take matches away, so the file is not parsed: the lookup is answered from the lines as
     * they are, with no range. The whole text is matched, not each line, because an arrow may
     * be on the line after its key.
     *
     * @return array{array<int, array{string, string, string}>, array{int, int}|null, bool}|null
     */
    private static function readConfig(string $configFile, string $key): ?array
    {
        $contents = FileParser::readFile($configFile);

        if ($contents === null) {
            return null;
        }

        if (self::$lastRead === null || self::$lastRead['contents'] !== $contents) {
            $stripped = FileParser::stripAllComments($contents);
            self::$lastRead = ['contents' => $contents, 'stripped' => $stripped, 'lines' => self::pairLines($contents, $stripped), 'read' => null];
        }

        $lastRead = self::$lastRead;

        if ($lastRead['read'] !== null) {
            return $lastRead['read'];
        }

        if (preg_match(self::keyPattern($key), $lastRead['stripped']) === 0) {
            return [$lastRead['lines'], null, false];
        }

        return self::$lastRead['read'] = self::readParsed($contents, $lastRead['stripped'], $lastRead['lines']);
    }

    /**
     * readConfig()'s reading of a file it has decided to parse.
     *
     * @param  array<int, array{string, string, string}>  $lines
     * @return array{array<int, array{string, string, string}>, array{int, int}|null, bool}
     */
    private static function readParsed(string $contents, string $stripped, array $lines): array
    {
        $parser = self::$parser ??= new AstParser();

        // The parse runs inside a lookup that never parsed before it learnt which array the
        // file returns, so nothing it raises may reach the host: php-parser releases below the
        // newest raise deprecations on newer PHP, and a host handler that throws on every
        // notice would turn them into a failed lookup. A parser that throws reads as a file
        // that did not parse.
        try {
            $range = QuietProbe::run(static fn (): ?array => (new ConfigFileParser($parser))->returnedArrayLinesInCode($contents));
            $parsed = $parser->failures() === [];
        } catch (\Throwable) {
            $range = null;
            $parsed = false;
        } finally {
            $parser->resetFailures();
        }

        if (! $parsed) {
            return [$lines, null, false];
        }

        // stripAllComments() prepends an open tag when the file has none; the blanking pass
        // decides the same way, on the same contents, so both lex the text alike.
        $needsOpenTag = ! str_contains($contents, '<?php') && ! str_contains($contents, '<?=');

        [$valuesBlanked, $allBlanked] = self::blankStrings($stripped, $needsOpenTag);

        return [self::pairLines($contents, $valuesBlanked, $allBlanked), $range, true];
    }

    /**
     * Each line of $contents with the same line of $stripped, and of $withoutStrings, which
     * defaults to $stripped. All three split where PHP's lexer ends a line (LineEnds), so
     * they stay paired and line N is the AST's line N, a lone "\r" ending one too (#258).
     *
     * @return array<int, array{string, string, string}>
     */
    private static function pairLines(string $contents, string $stripped, ?string $withoutStrings = null): array
    {
        $linesWithoutComments = LineEnds::split($stripped);
        $linesWithoutStrings = LineEnds::split($withoutStrings ?? $stripped);
        $lines = [];

        foreach (LineEnds::split($contents) as $index => $line) {
            $lines[] = [$line, $linesWithoutComments[$index] ?? '', $linesWithoutStrings[$index] ?? ''];
        }

        return $lines;
    }

    /**
     * $code twice: with every string literal that is not an array key blanked, and with
     * every string literal blanked, keys too. Both keep the line ends and the length.
     *
     * Blanked are the inside of a quoted string -- in the first, only one not followed by
     * `=>` (whitespace between allowed) -- and the literal text of an interpolated string,
     * heredoc or nowdoc. A quoted string keeps its quotes, so the last line of a multi-line
     * value does not start with the bracket after it and read as one closing.
     *
     * The first is what the key patterns read: a key is a quoted string followed by `=>`, so
     * every key pattern in this class still matches it, and a value string is the only thing
     * that changes. Nothing here matches a value: findNestedKeyLine()'s named item is a key
     * too (`'redis' => [`). The second is where brackets are counted, so a bracket in a key
     * (`'a['`) is not taken for code.
     *
     * @return array{string, string}
     */
    private static function blankStrings(string $code, bool $needsOpenTag): array
    {
        $tokens = @\PhpToken::tokenize($needsOpenTag ? '<?php '.$code : $code);
        $valuesBlanked = '';
        $allBlanked = '';

        foreach ($tokens as $i => $token) {
            $text = $token->text;
            $blanked = $text;

            if ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                $text = $blanked = self::blank($text);
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $blanked = $text[0].self::blank(substr($text, 1, -1)).substr($text, -1);
                $text = self::isFollowedByArrow($tokens, $i) ? $text : $blanked;
            }

            $valuesBlanked .= $text;
            $allBlanked .= $blanked;
        }

        $openTag = $needsOpenTag ? strlen('<?php ') : 0;

        return [substr($valuesBlanked, $openTag), substr($allBlanked, $openTag)];
    }

    /**
     * $text with every character but a line end turned into a space: a "\n", or a lone "\r",
     * which ends a line too (LineEnds, #258). The "\r" of a "\r\n" is blanked, as it always was.
     */
    private static function blank(string $text): string
    {
        return (string) preg_replace('/[^\r\n]|\r(?=\n)/', ' ', $text);
    }

    /**
     * @param  array<int, \PhpToken>  $tokens
     */
    private static function isFollowedByArrow(array $tokens, int $i): bool
    {
        $next = $i + 1;

        while (isset($tokens[$next]) && $tokens[$next]->isIgnorable()) {
            $next++;
        }

        return isset($tokens[$next]) && $tokens[$next]->is(T_DOUBLE_ARROW);
    }

    /**
     * Find the line of a direct child key within a named top-level array, using an AST parse.
     *
     * @deprecated 2.8.0 Builds a throwaway parser, so a file that would not parse is
     *                   indistinguishable from a key that is absent. Use
     *                   ConfigFileParser::findNestedArrayKeyLine() with a parser you keep.
     *
     * @param  string  $filePath  Full path to the config file
     * @param  string  $parentKey  Top-level array key to search within (e.g. 'channels')
     * @param  string  $childKey  Direct child key to locate (e.g. a channel name)
     * @return int|null 1-indexed line number, or null when absent / unparseable
     */
    public static function findNestedArrayKeyLine(string $filePath, string $parentKey, string $childKey): ?int
    {
        return (new ConfigFileParser(new AstParser()))
            ->findNestedArrayKeyLine($filePath, $parentKey, $childKey);
    }

    /**
     * Parse a PHP config file that returns an array and extract top-level string key-value pairs.
     *
     * @deprecated 2.8.0 Builds a throwaway parser, so a file that would not parse is
     *                   indistinguishable from a config that defines no keys. Use
     *                   ConfigFileParser::parseArray() with a parser you keep.
     *
     * @return array<string, array{value: mixed, line: int, isEnvCall: bool, envDefault: mixed, envHasDefault: bool, isLiteral: bool, envDefaultIsLiteral: bool}>
     */
    public static function parseConfigArray(string $filePath): array
    {
        return (new ConfigFileParser(new AstParser()))->parseArray($filePath);
    }
}
