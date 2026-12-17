<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\CodeHelper;
use ShieldCI\AnalyzersCore\Support\FileParser;
use ShieldCI\AnalyzersCore\Support\TokenPieces;

/**
 * TokenPieces, and that its callers answer as if they had all the tokens at once (#292).
 */
class TokenPiecesTest extends TestCase
{
    public function testThePiecesOfEverySourceFileAreItsTokens(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3).'/src', \FilesystemIterator::SKIP_DOTS));
        $count = 0;

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $code = (string) file_get_contents($file->getPathname());
            $this->assertPiecesAreTheTokens($code, 97, $file->getPathname());
            $count++;
        }

        $this->assertGreaterThan(30, $count);
    }

    /**
     * Every window size puts a window's end at every byte of the source in turn.
     */
    #[DataProvider('hostileSources')]
    public function testThePiecesAreTheTokensWhereverAWindowEnds(string $code): void
    {
        for ($window = 1; $window <= strlen($code) + 1; $window++) {
            $this->assertPiecesAreTheTokens($code, $window, "window {$window}");
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileSources(): array
    {
        $tail = "\n\$x = [1, 2]; foo(\$y, 'z'); /* c */ \$z = 3; // d\n";

        return [
            'an empty source' => [''],
            'no code at all' => ['text, with; marks, <b>and; tags</b>'],
            'plain statements' => ['<?php'.$tail.$tail],
            'CRLF and lone CR line ends' => ["<?php\r\n\$a = 1;\r\$b = [2,\r\n3];\n\n\$c;".$tail],
            'single-quoted strings' => ["<?php \$a = ['a, b; c', 'd\\', e;', 'f;'];".$tail],
            'interpolated string' => ['<?php $a = "x, $b; y, {$c[1]}; ${d}, z;";'.$tail],
            'simple offset in a string' => ['<?php $a = "$b[0], $b[c]; $b[$d], ;";'.$tail],
            'string inside an offset' => ['<?php $a = "$b["c, d; e"], f; g";'.$tail],
            'broken offset in a string' => ['<?php $a = "$b[ 0], c; d";'.$tail],
            'brackets in string text and braces' => ['<?php $a = "[x], {y}; $b] {$c[\'d\'][0]} [e, f];";'.$tail],
            'code in the braces of a string' => ['<?php $a = "{$b->map(function ($c) { return [$c, 1]; })}, d;";'.$tail],
            'nested interpolated strings' => ['<?php $a = "a, {$b["c; {$d["e, f"]}, g"]}; h";'.$tail],
            'a close tag in the braces of a string' => ['<?php $a = "{$b ?> x, y; <?php , ; }, c;";'.$tail],
            'backticks' => ['<?php $a = `ls, $b; {$c[0]}, d`;'.$tail],
            'heredoc' => ["<?php \$a = <<<EOT\n  a, \$b; {\$c['d']}, \"e; \$f[0]\n  EOT . 'x';".$tail],
            'a comma in the braces of a backtick command' => ['<?php $a = `x {$b->c(1, 2)} \' y`;'.$tail],
            'a comma in the braces of a heredoc' => ["<?php \$a = <<<E\nx {\$b->c(1, 2)} ' y\nE;".$tail],
            'a closure body, then a string, in the braces of a string' => ['<?php $a = "{$b(function () {}, "c {$d(1, 2)} \' e")} f";'.$tail],
            'nowdoc' => ["<?php \$a = [<<<'EOT'\n  a, \$b; {\$c, \"d;\n  EOT, 2];".$tail],
            'heredoc whose label also starts a line of text' => ["<?php \$a = <<<E\nEa, b; \nE;".$tail],
            'unclosed string' => ['<?php $a = 1; $b = "c, $d; e, f;'.$tail],
            'unclosed single quote' => ["<?php \$a = 1; \$b = 'c, d; e;\n \$f = 1, 2;"],
            'unclosed comment' => ['<?php $a = 1; /* b, c; d'.$tail],
            'unclosed heredoc' => ["<?php \$a = 1; \$b = <<<E\n x, \$y; z".$tail],
            'unclosed brace in a string' => ['<?php $a = 1; $b = "c, {$d; e, f;'.$tail],
            'unmatched closers' => ['<?php } ] ) ; , } $a = "b"; }'.$tail],
            'inline HTML' => ['a, b; <?php $c = 1, 2; ?> d, e; <?= $f, $g; ?> h; <?php $i; ?>'],
            'comments at a cut' => ["<?php f(1, /* a, b; */ 2 /* c */, // d, e;\n 3 # f; ?> g, h; <?php\n , 4); /** i; */ class A {}".$tail],
            'a comment ended by a close tag' => ["<?php \$a; // b, c; ?> d; e, <?php \$f, 1;\n".$tail],
            'attributes' => ["<?php #[A(1, 2), B] #[C]\nfunction f(#[D] \$a, #[E(';')] ?int &...\$b) {}".$tail],
            'halt compiler' => ["<?php \$a; \$b, 1; __halt_compiler ( ) ; x, y; 'z, \"\$a; <?php foo, bar;"],
            'halt compiler in the braces of a string' => ['<?php $a; "{$b; __halt_compiler(); x, y; }"; z, 1;'],
            'enum with its name after a cut-like text' => ["<?php \$a; enum /* x; */ Suit: string { case A = 'a'; }".$tail],
            'enum, the look-ahead past a close tag' => ["<?php \$a; enum //?><?= 1, 2; 3;\nSuit, 4;".$tail],
            'enum, the look-ahead past a # close tag' => ["<?php \$a; enum /* b */ #c ?><?= 1, 2; 3;\nSuit, 4;".$tail],
            'enum, a bare # takes the next line along' => ["<?php \$a; enum #\n1, 2; 3;\nSuit, 4;".$tail],
            'enum, a bare # and a lone CR' => ["<?php \$a; enum #\r1, 2; 3;\nSuit, 4;".$tail],
            'enum, a plain comment' => ["<?php \$a; enum // b, c;\nSuit { case A; } \$d, 1;".$tail],
            'enum as a name' => ['<?php $a->enum; enum(1, 2); $enum; Enum::X, 1;'.$tail],
            'yield from past a close tag' => ["<?php \$a; yield //?><?= 1, 2; 3;\nfrom \$b, 4;".$tail],
            'yield from, a bare #' => ["<?php \$a; yield #\n1, 2; 3;\nfrom \$b, 4;".$tail],
            'yield from, a second from further on' => ["<?php \$a; yield #\nfrom 1, 2; 3;\nfrom \$b, 4;".$tail],
            'yield with comments' => ["<?php \$a; yield // b;\n /* c, */ from \$d; yield 1, 2; yield /* ; */ \$e;".$tail],
            'ampersand past a close tag' => ["<?php \$a; \$b & //?><?= 1, 2; 3;\n\$c, 4;".$tail],
            'ampersand, a bare #' => ["<?php \$a; \$b & #\n1, 2; 3;\n\$c, 4;".$tail],
            'ampersands' => ["<?php function &f(A&B \$a, int &\$b, &...\$c) { return \$a & 1 & // d;\n \$b; }".$tail],
            // Found by the fuzzer; the window that matters is 56.
            'enum at the end of broken code' => ["<?php ##[{\$`\$a(<?=<?php \nE\n;=>enum//\"\$a[?>a(int)*/b\"<?=,b\"\nE\n{\$//)/*?\${;.1/*a<?\""],
        ];
    }

    public function testCutsAfterTheLastCommaOrSemicolonInAWindow(): void
    {
        $this->assertSame(
            ['<?php a;', ' bb, cc;', ' dd, ee'],
            $this->pieces('<?php a; bb, cc; dd, ee', 9)
        );
    }

    public function testAWindowDoubledForALongTokenShrinksBackAfterIt(): void
    {
        $string = "'".str_repeat('a', 20)."'"; // needs a window of 36 bytes

        $this->assertSame(
            ["<?php {$string}, bb,", ' cc, dd,', ' ee, ff,', ' gg, hh'],
            $this->pieces("<?php {$string}, bb, cc, dd, ee, ff, gg, hh", 9)
        );
    }

    /**
     * Source that fits one window is lexed as it always was, and so is source without a cut.
     */
    public function testSourceWithinAWindowOrWithoutACutIsOnePiece(): void
    {
        $this->assertCount(1, $this->pieces('<?php a; b; c; d;', 17));
        $this->assertCount(2, $this->pieces('<?php a; b; c; d;', 16));
        $this->assertCount(1, $this->pieces('<?php "$a, $b; $c, $d; $e, $f"', 4));
        $this->assertCount(1, $this->pieces('', 4));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function callers(): array
    {
        return [
            'calculateComplexity' => ['calculateComplexity'],
            'normalizeCode' => ['normalizeCode'],
            'hasPhpDoc' => ['hasPhpDoc'],
            'stripAllComments' => ['stripAllComments'],
            'stripCommentsAndStrings' => ['stripCommentsAndStrings'],
            'stripCommentsAndInlineHtml' => ['stripCommentsAndInlineHtml'],
        ];
    }

    #[DataProvider('callers')]
    public function testCallersReadAMultiMegabyteClassmapWithinA128MegabyteLimit(string $method): void
    {
        $this->assertSame('as expected', $this->runInASubprocess('128M', 'readClassmap', $method));
    }

    /**
     * 5 MB: a Composer-style classmap, one array, then a decision point, a documented class and
     * a comment. The 8.6 MB files of #292 took up to 320 MB; every caller ran out on this one.
     */
    public static function readClassmap(string $method): string
    {
        $bs = chr(92);
        $entry = "    'Vendor{$bs}{$bs}Pkg{$bs}{$bs}ClassName' => __DIR__ . '/..' . '/vendor/pkg/src/ClassName.php',\n";
        $blanked = "    '' => __DIR__ . '' . '',\n";
        $count = intdiv(5_000_000, strlen($entry));
        $build = static fn (string $entry, string $doc, string $comment): string => "<?php\n\n{$doc}\n\$map = array(\n"
            .str_repeat($entry, $count).");\n\nif (\$a) {}\n\n{$doc}\nclass A {}\n{$comment}";
        $code = $build($entry, '/** D */', '// end');

        $asExpected = match ($method) {
            'calculateComplexity' => CodeHelper::calculateComplexity($code) === 2,
            'normalizeCode' => CodeHelper::normalizeCode($code) === trim((string) preg_replace('/\s+/', ' ', $build($entry, '', ''))),
            'hasPhpDoc' => CodeHelper::hasPhpDoc($code, 'class') && ! CodeHelper::hasPhpDoc($code, 'method'),
            'stripCommentsAndStrings' => FileParser::stripCommentsAndStrings($code) === $build($blanked, '', ''),
            'stripAllComments' => FileParser::stripAllComments($code) === $build($entry, '', ''),
            default => FileParser::stripCommentsAndInlineHtml($code) === $build($entry, '', ''),
        };

        return $asExpected ? 'as expected' : 'something else';
    }

    #[DataProvider('readersOfDeclarations')]
    public function testDeclarationsAroundAMultiMegabyteClassmapAreReadWithinA128MegabyteLimit(string $method): void
    {
        // Made here, as a child that runs out of memory would leave it behind.
        $file = (string) tempnam(sys_get_temp_dir(), 'shieldci');

        try {
            $this->assertSame('as expected', $this->runInASubprocess('128M', 'readDeclarations', "{$method} {$file}"));
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readersOfDeclarations(): array
    {
        return [
            'extractClassName' => ['extractClassName'],
            'extractNamespace' => ['extractNamespace'],
            'extractFullyQualifiedClassName' => ['extractFullyQualifiedClassName'],
            'extractClassLikes' => ['extractClassLikes'],
        ];
    }

    /**
     * 5 MB of one array, with the declarations in front of it and then behind it, as a file, as
     * source and as a fragment without an open tag (#314).
     *
     * @param  string  $methodAndFile  The extractor and a file to write to, with a space between
     */
    public static function readDeclarations(string $methodAndFile): string
    {
        [$method, $file] = explode(' ', $methodAndFile, 2);
        $entries = self::classmapEntries();
        $declarations = 'namespace App\Models; final class A {}';
        $expected = match ($method) {
            'extractClassName' => 'A',
            'extractNamespace' => 'App\Models',
            'extractFullyQualifiedClassName' => 'App\Models\A',
            default => [['name' => 'App\Models\A', 'kind' => 'class']],
        };
        $extract = [FileParser::class, $method];
        $extractFromSource = [FileParser::class, $method.'FromSource'];
        \assert(is_callable($extract) && is_callable($extractFromSource));

        foreach (["{$declarations}\n\$map = array(\n{$entries});", "\$map = array(\n{$entries});\n{$declarations}"] as $code) {
            file_put_contents($file, "<?php\n{$code}");

            if ($extract($file) !== $expected || $extractFromSource("<?php\n{$code}") !== $expected || $extractFromSource($code) !== $expected) {
                return 'something else';
            }
        }

        return 'as expected';
    }

    #[DataProvider('signatures')]
    public function testExtractMethodParametersReadsAMultiMegabyteMethodWithinA128MegabyteLimit(string $where): void
    {
        $this->assertSame('as expected', $this->runInASubprocess('128M', 'readSignature', $where));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function signatures(): array
    {
        return ['a large body' => ['body'], 'a large default' => ['default']];
    }

    public static function readSignature(string $where): string
    {
        $array = "array(\n".self::classmapEntries().')';
        [$signature, $expected] = $where === 'body'
            ? ["function f(int \$a, \$b = [1, 2]) { return {$array}; }", ['int $a', '$b = [1, 2]']]
            : ["function f(int \$a, \$b = {$array}, ...\$c) {}", ['int $a', "\$b = {$array}", '...$c']];

        return CodeHelper::extractMethodParameters($signature) === $expected ? 'as expected' : 'something else';
    }

    private static function classmapEntries(): string
    {
        $bs = chr(92);
        $entry = "    'Vendor{$bs}{$bs}Pkg{$bs}{$bs}ClassName' => __DIR__ . '/..' . '/vendor/pkg/src/ClassName.php',\n";

        return str_repeat($entry, intdiv(5_000_000, strlen($entry)));
    }

    #[DataProvider('differingInputs')]
    public function testCalculateSimilarityComparesMultiMegabyteInputsWithinA128MegabyteLimit(string $shape, string $expected): void
    {
        $this->assertSame($expected, $this->runInASubprocess('128M', 'compareLargeInputs', $shape));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function differingInputs(): array
    {
        return [
            'one statement repeated' => ['repeated', '0'],
            'the shortest statements there are' => ['dense', '0'],
            'two of three statements shared' => ['lines', '66.67'],
            'every statement distinct' => ['distinct', '0'],
            'a short input and a long one, compared in order' => ['lopsided', '0'],
        ];
    }

    /**
     * Up to 5 MB a side (#315): as much as it takes to run out with the statements in lists. Only
     * the last shape fits either way: 1 against 999,999 statements, the most that are still
     * compared in order.
     */
    public static function compareLargeInputs(string $shape): string
    {
        $repeat = static fn (string $text, int $length): string => str_repeat($text, intdiv($length, strlen($text)));
        $distinct = static function (string $name): string {
            $code = '';
            for ($i = 0; strlen($code) < 5_000_000; $i++) {
                $code .= "{$name}{$i}={$i};";
            }

            return $code;
        };

        [$code1, $code2] = match ($shape) {
            'repeated' => [$repeat('$a=1;', 4_000_000), $repeat('$b=1;', 4_000_000)],
            'dense' => [$repeat('a;', 2_000_000), $repeat('b;', 2_000_000)],
            'lines' => [$repeat("if (\$a) { \$s = 'x'; } // c\n", 5_000_000), $repeat("if (\$b) { \$s = 'x'; } // c\n", 5_000_000)],
            'distinct' => [$distinct('$v'), $distinct('$w')],
            default => ['b;', str_repeat('a;', 999_999)],
        };

        return (string) CodeHelper::calculateSimilarity('<?php '.$code1, '<?php '.$code2);
    }

    /**
     * @param  list<array{string, string}>  $classLikes  Names and kinds
     */
    #[DataProvider('snippetsWithDeclarations')]
    public function testTheExtractorsReadDeclarationsAcrossACutAsAWhole(string $snippet, ?string $namespace, ?string $class, array $classLikes): void
    {
        $classes = array_column(array_filter($classLikes, static fn (array $classLike): bool => $classLike[1] === 'class'), 0);
        $classLikes = array_map(static fn (array $classLike): array => ['name' => $classLike[0], 'kind' => $classLike[1]], $classLikes);

        foreach (['<?php ', ''] as $openTag) {
            foreach ($this->straddling($openTag, $snippet) as $at => [, $code]) {
                $this->assertSame($namespace, FileParser::extractNamespaceFromSource($code), "window ending at byte {$at}");
                $this->assertSame($class, FileParser::extractClassNameFromSource($code), "window ending at byte {$at}");
                $this->assertSame($classes[0] ?? null, FileParser::extractFullyQualifiedClassNameFromSource($code), "window ending at byte {$at}");
                $this->assertSame($classLikes, FileParser::extractClassLikesFromSource($code), "window ending at byte {$at}");
            }
        }
    }

    /**
     * @return array<string, array{string, ?string, ?string, list<array{string, string}>}>
     */
    public static function snippetsWithDeclarations(): array
    {
        return [
            'a namespace after labels' => ['$a; b: c: namespace A\B; f(1, 2); final class C {} interface D {}', 'A\B', 'C', [['A\B\C', 'class'], ['A\B\D', 'interface']]],
            'a namespace after what only looks like a label' => ['f(1, a: namespace A; class B {}', null, 'B', [['B', 'class']]],
            'a namespace after a comma' => ['f(1, namespace A; class B {}', null, 'B', [['B', 'class']]],
            'comments around the names' => ['$a; namespace /* b, c; */ A /* d, */ ; class /* e; */ B {}', 'A', 'B', [['A\B', 'class']]],
            'keywords that declare nothing' => ['namespace A; [B::class, B:: /* , ; */ class, new class(1, 2) {}]; namespace\f(1); enum(1, 2); enum C: int {}', 'A', null, [['A\C', 'enum']]],
            'braced and global namespaces' => ['namespace { class A {} } namespace Match { trait B {} f(1, 2); class C {} }', 'Match', 'A', [['A', 'class'], ['Match\B', 'trait'], ['Match\C', 'class']]],
            'a namespace that is not one' => ['namespace A; class B {} namespace C, D; class E {}', 'A', 'B', [['A\B', 'class'], ['E', 'class']]],
            'a namespace run into a class' => ['namespace A; namespace class B {} class C {}', 'A', 'B', [['B', 'class'], ['C', 'class']]],
        ];
    }

    /**
     * Whether source is a fragment is decided by any open tag in it, however far in.
     */
    public function testTheExtractorsTellATemplateFromAFragmentWhateverItsLength(): void
    {
        foreach ([1, 10000] as $times) {
            $html = str_repeat("class H; <b>text, text;</b>\n", $times);
            $this->assertSame('A\B', FileParser::extractFullyQualifiedClassNameFromSource("{$html}<?php namespace A; class B {}"));

            $statements = str_repeat("f(1, 2);\n", $times);
            $this->assertSame('A\B', FileParser::extractFullyQualifiedClassNameFromSource("{$statements}namespace A; class B {}"));
            // An open tag in a string makes it a template, read from that tag on.
            $this->assertSame('C', FileParser::extractFullyQualifiedClassNameFromSource("namespace A; {$statements}\$a = '<?php class C {}'; class B {}"));
        }
    }

    public function testExtractMethodParametersReadsASignatureAcrossACutAsAWhole(): void
    {
        $snippet = '#[A(1, [2])] function f(int $a = [1, 2][0], #[B(3, 4)] $b = "x, {$c[1]}, y", /* $d, */ ...$e) { g($h, 1); }';

        foreach ($this->straddling('', $snippet) as $at => [, $code]) {
            $this->assertSame(
                ['int $a = [1, 2][0]', '#[B(3, 4)] $b = "x, {$c[1]}, y"', '/* $d, */ ...$e'],
                CodeHelper::extractMethodParameters($code),
                "window ending at byte {$at}"
            );
        }
    }

    public function testExtractMethodParametersStopsAtTheEndOfTheListNotOfItsPiece(): void
    {
        // The string puts the second call in a piece of its own.
        $code = 'function f($a, $b) { $q = 1; $p = "'.str_repeat('x', 70000).'"; g($c, $d); }';

        $this->assertSame(['$a', '$b'], CodeHelper::extractMethodParameters($code));
    }

    /**
     * One token for every two bytes: 900 KB of it took calculateComplexity() 102 MB.
     */
    #[DataProvider('openTags')]
    public function testCalculateComplexityReadsDenseStatementsWithinA64MegabyteLimit(string $openTag): void
    {
        $this->assertSame('30001', $this->runInASubprocess('64M', 'readDenseStatements', $openTag));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function openTags(): array
    {
        return ['a file' => ['<?php '], 'a fragment' => ['']];
    }

    public static function readDenseStatements(string $openTag): string
    {
        return (string) CodeHelper::calculateComplexity($openTag.str_repeat("if (\$a) { \$s = 'x'; } // c\n", 30000));
    }

    /**
     * Each snippet is put where a window ends at every byte of it in turn, and must read as it
     * does in a source of one piece.
     */
    #[DataProvider('snippetsForComplexity')]
    public function testCalculateComplexityReadsCodeAcrossACutAsAWhole(string $snippet, int $expected): void
    {
        foreach (['<?php ', ''] as $openTag) {
            foreach ($this->straddling($openTag, $snippet) as $at => [, $code]) {
                $this->assertSame($expected, CodeHelper::calculateComplexity($code), "window ending at byte {$at}");
            }
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function snippetsForComplexity(): array
    {
        return [
            'decision points' => ['if ($a) {} while ($b) {} $c = $d && $e, 1;', 4],
            'match arms' => ['$a = match (true) { $b, $c => [1, 2], $d => 3, default => 4 }; if ($e) {}', 4],
            'enum cases' => ['enum Suit: string { case A = "a"; case B = "b"; } switch ($a) { case 1: ; }', 2],
            'ternaries' => ['f($a ? [1, 2] : 3, $b ?: 4); $c = $d ? 5 : 6;', 4],
            'nullable types' => ['function f(int $a, ?int $b, ?A $c = null, #[B(1, 2)] ?int $d, ?int &$e): ?int {}', 1],
            'nullable by-reference type and its default' => ['class A { function __construct(private(set) ?int &$x = [1, [2, 3]], $y = 1) {} }', 1],
            'ternary that looks like one' => ['$c ? FOO &$b = [1, 2, 3] : 2; $d;', 2],
            'open tags read as code' => ['f($a <?php b(), 1); g($a <?PHP b(), 2); h($a <?= $b, 3); $c < $d ? 4 : 5;', 2],
            'keywords as names' => ['$a->if; f(1, for: 2); A::while; const CASE = 1, IF = 2; class B { use T { a as final for; if as b; } }', 1],
            'comments and strings' => ["f(1, /* if, while; */ 'if; for,', \"if; \$a, for;\"); // if, for;\n \$b;", 1],
        ];
    }

    #[DataProvider('snippetsForPhpDoc')]
    public function testHasPhpDocReadsCodeAcrossACutAsAWhole(string $snippet, string $type, bool $expected): void
    {
        foreach (['<?php ', ''] as $openTag) {
            foreach ($this->straddling($openTag, $snippet) as $at => [, $code]) {
                $this->assertSame($expected, CodeHelper::hasPhpDoc($code, $type), "window ending at byte {$at}");
            }
        }
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function snippetsForPhpDoc(): array
    {
        $attributes = "#[A(1, [2, 3]), B(';', \$a)] /* c, d; */ #[C]\n";

        return [
            'class' => ["\$a, 1; /** D, e; */ final class A {} \$b;", 'class', true],
            'class after attributes' => ["\$a; /** D */ {$attributes} final class A {} \$b, 1;", 'class', true],
            'method after attributes' => ["\$a; /** D */ {$attributes} public static function &list() {} \$b, 1;", 'method', true],
            'property after attributes' => ["\$a; /** D */ {$attributes} private ?int \$x = 1; \$b, 1;", 'property', true],
            'any element' => ['$a, 1; /** D */ $b, 1;', 'anything', true],
            'a doc comment inside an attribute' => ['$a; /** D */ #[A(1, /** E */ 2, 3)] $b = 1; class A {}', 'class', false],
            'a statement between' => ['$a; /** D */ ; class A {} $b, 1;', 'class', false],
            'a comma between' => ['f(1, /** D */ , function a() {}, 2);', 'method', false],
            'an attribute left open' => ['$a; /** D */ #[A(1, 2, 3; class A {}', 'class', false],
            'nothing after it' => ['$a, 1; /** D */', 'class', false],
        ];
    }

    #[DataProvider('snippetsToStrip')]
    public function testTheStrippersReadCodeAcrossACutAsAWhole(string $snippet, string $expected, ?string $blanked = null): void
    {
        foreach ($this->straddling('<?php ', $snippet) as $at => [$pad, $code]) {
            $this->assertSame($pad.$expected, FileParser::stripAllComments($code), "window ending at byte {$at}");
            $this->assertSame($pad.$expected, FileParser::stripCommentsAndInlineHtml($code), "window ending at byte {$at}");
            $this->assertSame("<?php \$p = '';".($blanked ?? $expected), FileParser::stripCommentsAndStrings($code), "window ending at byte {$at}");
            $this->assertSame(trim((string) preg_replace('/\s+/', ' ', $pad.$expected)), CodeHelper::normalizeCode($code), "window ending at byte {$at}");
        }

        foreach ($this->straddling('', $snippet) as $at => [$pad, $code]) {
            $this->assertSame($pad.$expected, FileParser::stripAllComments($code), "window ending at byte {$at}");
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: string}>
     */
    public static function snippetsToStrip(): array
    {
        return [
            'runs of comments before and after a cut' => ['f(1/*a*//*b*/,/*c*//*d*/2/*e*/,/*f*/$x/*g*/);', 'f(1,2,$x);'],
            'comments that keep two tokens apart' => ['$a;new/*a*//*b;*/A;$b,1;1/*c*/.5;$c-/*d,*/-$d;', '$a;new A;$b,1;1 .5;$c- -$d;'],
            'a run of comments followed by two tokens' => ['$a;./*a*/..;./*b*/,.;-/*c*/-,1;', '$a;. ..;.,.;- -,1;'],
            'comments that hold line ends' => ["f(1, /* a;\n b, */ 2, // c;\n 3); # d,\n\$b;", "f(1, \n 2, \n 3); \n\$b;"],
            'a line end after a lone CR' => ["\$a;\r/*\n*/\$b,\r// c\n1;", "\$a;\r\r\$b,\r\r1;"],
            'strings that look like comments' => ["f('// a, b;', \"/* c; \$d, */\"/* e, */, 1);", "f('// a, b;', \"/* c; \$d, */\", 1);", "f('', \"\$d\", 1);"],
            'yield from' => ['$a; yield/*b, c;*/from $d, 1;', '$a; yield from $d, 1;'],
        ];
    }

    /**
     * Which way a tagless input reads is decided by all of it, not by its first piece.
     */
    public function testAFragmentIsReadTheRightWayFromAnyPieceOfIt(): void
    {
        $statements = str_repeat("f(1, 2);\n", 10000);

        // The string ends past the first window, and what follows is code.
        $this->assertSame(2, CodeHelper::calculateComplexity(str_repeat('text if, for; ', 6000)."bar';\n{$statements}if (\$a) {}"));
        // The fragment breaks only past the first window.
        $this->assertSame(1, CodeHelper::calculateComplexity("if while', 1);\n".str_repeat("f('a', 1);\n", 10000)));
        $this->assertTrue(CodeHelper::hasPhpDoc(" * Don't, really;\n */\n{$statements}/** D */\nclass A {}", 'class'));
        // A template whose first tag is past the first window.
        $this->assertSame(2, CodeHelper::calculateComplexity(str_repeat('if for, while; ', 6000).'<?php if ($a) {} ?>'));
    }

    public function testInlineHtmlPastTheFirstWindowIsBlanked(): void
    {
        $php = '<?php '.str_repeat('f(1, 2);', 10000).'?>';
        $html = "\n<b>/* a, b; */\n";

        $this->assertSame($php."\n\n<?php g();", FileParser::stripCommentsAndInlineHtml($php.$html.'<?php g();'));
        $this->assertSame($php."\n\n<?php g();", FileParser::stripCommentsAndStrings($php.$html.'<?php g();'));
        $this->assertSame($php.$html.'<?php g();', FileParser::stripAllComments($php.$html.'<?php g();'));
    }

    private function assertPiecesAreTheTokens(string $code, int $window, string $message): void
    {
        $this->assertGreaterThan(0, $window);
        $pieces = iterator_to_array(TokenPieces::of($code, max(1, $window)), false);

        foreach (array_slice($pieces, 0, -1) as $piece) {
            $this->assertContains($piece[count($piece) - 1]->text, [',', ';'], $message);
        }

        $this->assertSame(
            array_map(self::describe(...), @\PhpToken::tokenize($code)),
            array_map(self::describe(...), array_merge(...$pieces)),
            $message
        );
    }

    /**
     * @return array{int, string, int, int}
     */
    private static function describe(\PhpToken $token): array
    {
        return [$token->id, $token->text, $token->pos, $token->line];
    }

    /**
     * @param  positive-int  $window
     * @return list<string>
     */
    private function pieces(string $code, int $window): array
    {
        $texts = [];
        foreach (TokenPieces::of($code, $window) as $tokens) {
            $texts[] = implode('', array_column($tokens, 'text'));
        }

        return $texts;
    }

    /**
     * $snippet after a statement with one long string, as long as it takes for the first window
     * to end at each byte of the snippet, and once so short that there is one window only (-1).
     *
     * @return \Generator<int, array{string, string}>  What is in front of the snippet, and the source
     */
    private function straddling(string $openTag, string $snippet): \Generator
    {
        // A tagless input is lexed with the open tag its callers put in front of it.
        $around = strlen("<?php \$p = '';");

        for ($at = -1; $at <= strlen($snippet); $at++) {
            $length = $at === -1 ? 1 : TokenPieces::WINDOW - $around - $at;
            $pad = "{$openTag}\$p = '".str_repeat('x', $length)."';";

            yield $at => [$pad, $pad.$snippet];
        }
    }

    private function runInASubprocess(string $memoryLimit, string $function, string $argument): string
    {
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'memory_limit='.$memoryLimit, '-d', 'xdebug.mode=off', '-d', 'display_errors=stderr',
                '-r', 'require $argv[1]; echo "\nRESULT> ", ([$argv[2], $argv[3]])($argv[4]), "\n";',
                dirname(__DIR__, 3).'/vendor/autoload.php', self::class, $function, $argument,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertSame(1, preg_match('/^RESULT> (.*)$/m', $output, $match), $output);

        return $match[1];
    }
}
