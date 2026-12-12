<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 before 10.43 (bundled with PHP 8.1 to 8.3, and the system library on some
 * distributions) compiles a lookbehind only when each of its top-level branches has a
 * fixed length: (?<=ab|c) is fine, but alternatives of different lengths inside a
 * nested group, (?<=(?i:ab|c)), or a variable-length item, (?<=a?), (?<=a{1,3}),
 * (?<=\R), fail to compile, so every preg_* call with such a pattern fails. CI links
 * a newer PCRE2, which accepts all of them, so this guard reads the patterns instead
 * of running them. Write (?i:(?<=ab|c)), with the group outside the lookbehind.
 *
 * A lookahead nested in a lookbehind is zero-width and may hold anything. The rule is
 * deliberately stricter than PCRE2 in one place: any alternation inside a nested
 * group is flagged, even (?<=(?:ab|cd)), whose alternatives have equal lengths and
 * which old PCRE2 accepts; spell those as top-level branches instead.
 */
class LookbehindPortabilityTest extends TestCase
{
    private const LOOKBEHIND_NAMES = ['plb', 'positive_lookbehind', 'nlb', 'negative_lookbehind'];

    private const LOOKAHEAD_NAMES = ['pla', 'positive_lookahead', 'nla', 'negative_lookahead', 'napla', 'non_atomic_positive_lookahead'];

    public function testEveryLookbehindInSourceHasFixedLengthTopLevelBranches(): void
    {
        $offenders = [];

        foreach (self::patternTexts() as $where => $text) {
            foreach (self::offendingLookbehinds($text) as $lookbehind) {
                $offenders[] = $where.': '.$lookbehind;
            }
        }

        $this->assertSame([], $offenders, 'PCRE2 < 10.43 cannot compile these lookbehinds: give each top-level branch a fixed length, e.g. (?i:(?<=ab|c)).');
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function detectorCases(): iterable
    {
        $bs = chr(92);

        yield 'flag group inside lookbehind' => ['/x(?<=(?i:pass|pwd|word))/', ['(?<=(?i:pass|pwd|word))']];
        yield 'negative lookbehind' => ['(?<!a(?:bc|d))', ['(?<!a(?:bc|d))']];
        yield 'capturing group inside lookbehind' => ['(?<=(ab|c))', ['(?<=(ab|c))']];
        yield 'deeper nesting' => ['(?<=(?:x(?:ab|c)))', ['(?<=(?:x(?:ab|c)))']];
        yield 'equal-length alternatives (stricter than PCRE2)' => ['(?<=(?:ab|cd))', ['(?<=(?:ab|cd))']];
        yield 'unclosed fragment' => ['(?<=(?i:ab|c', []];
        yield 'flag hoisted out' => ['(?i:(?<=pass|pwd|word))', []];
        yield 'top-level branches' => ['(?<!by|com|tres|sur|over|under)pass', []];
        yield 'lookbehind inside an alternation' => ['(?:(?<![A-Za-z])|(?<=[a-z])(?=[A-Z]))', []];
        yield 'group without alternation' => ['(?<=(?:ab)c)', []];
        yield 'bar in a class' => ['(?<=[a|b])', []];
        yield 'bar and paren in a class after ]' => ['(?<=[]|(])', []];
        yield 'posix class' => ['(?<=[[:alpha:]|])', []];
        yield 'escaped paren and bar' => ['(?<='.$bs.'(a'.$bs.'|b'.$bs.')', []];
        yield 'escape in a class' => ['(?<=[^'.$bs.']|(])', []];
        yield 'verb' => ['(*NO_START_OPT)'.$bs.'G(?<=_A|_BC)', []];
        yield 'verb with a name' => ['(*MARK:a|b)(?<=ab|c)x', []];
        yield 'named group is not a lookbehind' => ['(?<key>(?:ab|c))', []];
        yield 'branch reset group' => ['(?<=(?|ab))x', []];
        yield 'stray close paren' => [')(?<=(?:ab|c))', ['(?<=(?:ab|c))']];
        yield 'alternation after the lookbehind' => ['(?<=a)(?:ab|c)', []];
        yield 'optional item' => ['(?<=a?)x', ['(?<=a?)']];
        yield 'star' => ['(?<=a*)x', ['(?<=a*)']];
        yield 'plus' => ['(?<=a+)x', ['(?<=a+)']];
        yield 'lazy' => ['(?<=a+?)x', ['(?<=a+?)']];
        yield 'possessive' => ['(?<=a?+)x', ['(?<=a?+)']];
        yield 'counted range' => ['(?<=a{1,3})x', ['(?<=a{1,3})']];
        yield 'open count' => ['(?<=a{2,})x', ['(?<=a{2,})']];
        yield 'fixed count' => ['(?<=a{3})x', []];
        yield 'fixed count, lazy' => ['(?<=a{3}?)x', []];
        yield 'fixed range' => ['(?<=a{2,2})x', []];
        yield 'brace that is not a count' => ['(?<=a{,3})x', []];
        yield 'optional group' => ['(?<=a(?:bc)?)x', ['(?<=a(?:bc)?)']];
        yield 'optional class' => ['(?<=[ab]?)x', ['(?<=[ab]?)']];
        yield 'quantified escape' => ['(?<='.$bs.'w+)x', ['(?<='.$bs.'w+)']];
        yield 'braced escape' => ['(?<='.$bs.'x{41}'.$bs.'p{L})x', []];
        yield 'R escape' => ['(?<='.$bs.'R)x', ['(?<='.$bs.'R)']];
        yield 'X escape' => ['(?<='.$bs.'X)x', ['(?<='.$bs.'X)']];
        yield 'top-level branch with optional' => ['(?<=ab|c?)x', ['(?<=ab|c?)']];
        yield 'quantifier outside a lookbehind' => ['a+(?<=a)b?', []];
        yield 'spelled-out positive' => ['(*plb:(?:ab|c))x', ['(*plb:(?:ab|c))']];
        yield 'spelled-out positive, long' => ['(*positive_lookbehind:a?)x', ['(*positive_lookbehind:a?)']];
        yield 'spelled-out negative' => ['(*nlb:a(?:bc|d))x', ['(*nlb:a(?:bc|d))']];
        yield 'spelled-out negative, long' => ['(*negative_lookbehind:a(?:bc|d))x', ['(*negative_lookbehind:a(?:bc|d))']];
        yield 'spelled-out fixed' => ['(*plb:ab|c)x', []];
        yield 'lookahead inside a lookbehind' => ['(?<=x(?!ab|c))y', []];
        yield 'lookahead first inside a lookbehind' => ['(?<=(?=ab|c)x)y', []];
        yield 'variable lookahead inside a lookbehind' => ['(?<=x(?=a+|bc?))y', []];
        yield 'spelled-out lookahead inside a lookbehind' => ['(?<=x(*nla:a+))y', []];
        yield 'variable item beside a lookahead' => ['(?<=(?=a)b+)y', ['(?<=(?=a)b+)']];
        yield 'group in a lookahead in a lookbehind' => ['(?<=x(?=(?:ab|c)+))y', []];
        yield 'lookbehind inside a lookbehind' => ['(?<=a(?<=b+))y', ['(?<=b+)']];
        yield 'comment' => ['(?<=a(?#b|c+))y', []];
        yield 'comment with a paren' => ['(?<=a(?#(b+)c)y', []];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('detectorCases')]
    public function testDetector(string $pattern, array $expected): void
    {
        $this->assertSame($expected, self::offendingLookbehinds($pattern));
    }

    /**
     * Every string literal in src/ (one fragment of a concatenated pattern each), and
     * every string constant as PHP assembles it, so a lookbehind split across
     * fragments is still read whole.
     *
     * @return array<string, string>
     */
    private static function patternTexts(): array
    {
        $root = dirname(__DIR__, 2).'/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $texts = [];

        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $relative = substr($path, strlen($root) + 1);
            $source = (string) file_get_contents($path);

            foreach (token_get_all($source) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $texts[$relative.':'.$token[2].' '.$token[1]] = self::decodeLiteral($token[1]);
                }
            }

            $class = 'ShieldCI\\AnalyzersCore\\'.str_replace('/', '\\', substr($relative, 0, -4));

            if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
                continue;
            }

            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                foreach (self::strings($constant->getValue()) as $index => $string) {
                    $texts[$relative.' '.$constant->getName().'#'.$index] = $string;
                }
            }
        }

        return $texts;
    }

    private static function decodeLiteral(string $literal): string
    {
        $bs = chr(92);
        $inner = substr($literal, 1, -1);

        return $literal[0] === "'" ? strtr($inner, [$bs.$bs => $bs, $bs."'" => "'"]) : stripcslashes($inner);
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $strings = [];

        foreach ($value as $key => $item) {
            array_push($strings, ...self::strings($key), ...self::strings($item));
        }

        return $strings;
    }

    /**
     * Each lookbehind in the pattern (or fragment) with a top-level branch that is not
     * of fixed length: a variable quantifier (?, *, +, {n,}, {n,m}), \R or \X, or a
     * nested group with alternation. Escapes, character classes, comments and verbs
     * are skipped, and so is everything inside a lookahead. A lookbehind that does not
     * close inside the text is not reported.
     *
     * @return list<string>
     */
    private static function offendingLookbehinds(string $pattern): array
    {
        $bs = chr(92);
        $length = strlen($pattern);
        $stack = [];
        $found = [];
        $quantifiable = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            $atom = true;

            if ($char === $bs) {
                $next = $pattern[$i + 1] ?? '';
                $i++;

                if ($next === 'R' || $next === 'X') {
                    self::markVariable($stack);
                } elseif ($next !== '' && str_contains('xopPNgk', $next) && ($pattern[$i + 1] ?? '') === '{') {
                    $close = strpos($pattern, '}', $i);
                    $i = $close === false ? $length : $close;
                }
            } elseif ($char === '[') {
                $i = self::classEnd($pattern, $i);
            } elseif (str_contains('?*+', $char) || ($char === '{' && preg_match('/\G\{(\d+)(?:(,)(\d*))?\}/', $pattern, $count, 0, $i) === 1)) {
                if ($char === '{' && isset($count[0], $count[1])) {
                    $variable = isset($count[2]) && ($count[3] ?? '') !== $count[1];
                    $i += strlen($count[0]) - 1;
                } else {
                    $variable = true;
                }

                if ($quantifiable && $variable) {
                    self::markVariable($stack);
                }

                $atom = false;
            } elseif ($char === '(') {
                $atom = false;

                if (preg_match('/\G\(\*([a-z_]++):/', $pattern, $verb, 0, $i) === 1) {
                    $kind = in_array($verb[1], self::LOOKBEHIND_NAMES, true) ? 'lookbehind' : (in_array($verb[1], self::LOOKAHEAD_NAMES, true) ? 'lookahead' : 'group');
                    $stack[] = ['start' => $i, 'kind' => $kind, 'alternation' => false, 'offending' => false];
                    $i += strlen($verb[0]) - 1;
                } elseif (in_array(substr($pattern, $i + 1, 2), ['?#', '?('], true) || ($pattern[$i + 1] ?? '') === '*') {
                    // A comment or a verb is skipped whole; so is a condition, its group stays open.
                    if (substr($pattern, $i + 1, 2) === '?(') {
                        $stack[] = ['start' => $i, 'kind' => 'group', 'alternation' => false, 'offending' => false];
                        $i += 2;
                    }

                    $close = strpos($pattern, ')', $i + 1);
                    $i = $close === false ? $length : $close;
                } else {
                    $prefix = substr($pattern, $i + 1, 3);
                    $kind = match (true) {
                        in_array($prefix, ['?<=', '?<!'], true) => 'lookbehind',
                        in_array(substr($prefix, 0, 2), ['?=', '?!', '?*'], true) => 'lookahead',
                        default => 'group',
                    };
                    $stack[] = ['start' => $i, 'kind' => $kind, 'alternation' => false, 'offending' => false];
                    $i += $kind === 'lookbehind' ? 3 : (($pattern[$i + 1] ?? '') === '?' ? 2 : 0);
                }
            } elseif ($char === '|') {
                $atom = false;
                $frame = array_pop($stack);

                if ($frame !== null) {
                    $frame['alternation'] = $frame['alternation'] || $frame['kind'] === 'group';
                    $stack[] = $frame;
                }
            } elseif ($char === ')' && ($frame = array_pop($stack)) !== null) {
                $atom = $frame['kind'] === 'group';

                if ($frame['kind'] === 'lookbehind' && $frame['offending']) {
                    $found[] = substr($pattern, $frame['start'], $i - $frame['start'] + 1);
                }

                if ($frame['kind'] === 'group' && $frame['alternation']) {
                    self::markVariable($stack);
                }
            }

            $quantifiable = $atom;
        }

        return $found;
    }

    /**
     * Marks the innermost assertion around the current position as not of fixed
     * length, when that assertion is a lookbehind (a lookahead may hold anything).
     *
     * @param  list<array{start: int, kind: string, alternation: bool, offending: bool}>  $stack
     *
     * @param-out list<array{start: int, kind: string, alternation: bool, offending: bool}>  $stack
     */
    private static function markVariable(array &$stack): void
    {
        for ($index = count($stack) - 1; $index >= 0; $index--) {
            if ($stack[$index]['kind'] === 'lookahead') {
                return;
            }

            if ($stack[$index]['kind'] === 'lookbehind') {
                $stack[$index]['offending'] = true;

                return;
            }
        }
    }

    /** The offset of the ']' that closes the character class opened at $open. */
    private static function classEnd(string $pattern, int $open): int
    {
        $bs = chr(92);
        $length = strlen($pattern);
        $i = $open + 1;

        if (($pattern[$i] ?? '') === '^') {
            $i++;
        }

        if (($pattern[$i] ?? '') === ']') {
            $i++;
        }

        for (; $i < $length; $i++) {
            if ($pattern[$i] === $bs) {
                $i++;
            } elseif (substr($pattern, $i, 2) === '[:' && ($posix = strpos($pattern, ':]', $i + 2)) !== false) {
                $i = $posix + 1;
            } elseif ($pattern[$i] === ']') {
                return $i;
            }
        }

        return $length;
    }
}
