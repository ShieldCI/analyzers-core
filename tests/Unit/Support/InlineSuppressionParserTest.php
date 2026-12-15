<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\InlineSuppressionParser;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;
use ShieldCI\AnalyzersCore\Tests\Support\RefusesReadsUnderStrictHandler;
use ShieldCI\AnalyzersCore\Tests\Support\RefusingStreamWrapper;

class InlineSuppressionParserTest extends TestCase
{
    use EvaluatesUnderOpenBasedir;
    use RefusesReadsUnderStrictHandler;

    private InlineSuppressionParser $parser;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->parser = new InlineSuppressionParser();
        $this->tempDir = sys_get_temp_dir().'/shieldci-suppression-test-'.uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tempDir.'/*');
        if ($files !== false) {
            array_map('unlink', $files);
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    private function createTempFile(string $content): string
    {
        $path = $this->tempDir.'/test_'.uniqid().'.php';
        file_put_contents($path, $content);

        return $path;
    }

    // --- Bare @shieldci-ignore ---

    public function testBareIgnoreOnPreviousLineSuppressesAnyAnalyzer(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
// @shieldci-ignore
Route::post('/webhook', [WebhookController::class, 'handle']);
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'authentication-authorization'));
        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
    }

    public function testBareIgnoreOnSameLineSuppressesAnyAnalyzer(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
$result = DB::select("SELECT * FROM users"); // @shieldci-ignore
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 2, 'sql-injection'));
        $this->assertTrue($this->parser->isLineSuppressed($file, 2, 'xss-detection'));
    }

    // --- Specific analyzer ID ---

    public function testSpecificIdOnPreviousLineSuppressesOnlyThatAnalyzer(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
// @shieldci-ignore sql-injection
$result = DB::select("SELECT * FROM users WHERE id = $id");
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
        $this->assertFalse($this->parser->isLineSuppressed($file, 3, 'xss-detection'));
    }

    public function testSpecificIdOnSameLineSuppressesOnlyThatAnalyzer(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
echo $userInput; // @shieldci-ignore xss-detection
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 2, 'xss-detection'));
        $this->assertFalse($this->parser->isLineSuppressed($file, 2, 'sql-injection'));
    }

    // --- Comma-separated IDs ---

    public function testCommaSeparatedIdsSuppressAllListed(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
// @shieldci-ignore sql-injection,xss-detection
echo DB::select("SELECT * FROM users WHERE name = '$name'");
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'xss-detection'));
        $this->assertFalse($this->parser->isLineSuppressed($file, 3, 'authentication-authorization'));
    }

    // --- No suppression ---

    public function testLineWithoutSuppressionIsNotSuppressed(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
// This is a normal comment
$result = DB::select("SELECT * FROM users");
PHP);

        $this->assertFalse($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
    }

    public function testSuppressionOnUnrelatedLineDoesNotAffectOtherLines(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
// @shieldci-ignore sql-injection
$safe = DB::select("SELECT 1");

$unsafe = DB::select("SELECT * FROM users WHERE id = $id");
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
        $this->assertFalse($this->parser->isLineSuppressed($file, 5, 'sql-injection'));
    }

    // --- Comment styles ---

    public function testHashCommentStyleWorks(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
# @shieldci-ignore sql-injection
$result = DB::select("SELECT 1");
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
    }

    public function testBlockCommentStyleWorks(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
/* @shieldci-ignore sql-injection */
$result = DB::select("SELECT 1");
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
    }

    public function testDocblockCommentStyleWorks(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
/** @shieldci-ignore sql-injection */
$result = DB::select("SELECT 1");
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
    }

    public function testMultilineDocblockBareSuppressWorks(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
/**
 * @shieldci-ignore
 */
public function boot(): void {}
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 5, 'sql-injection'));
        $this->assertTrue($this->parser->isLineSuppressed($file, 5, 'xss-detection'));
    }

    public function testMultilineDocblockSpecificIdSuppressesOnlyThatAnalyzer(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
/**
 * @param string $name
 * @return User
 * @shieldci-ignore sql-injection
 */
public function getUser(string $name): User {}
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 7, 'sql-injection'));
        $this->assertFalse($this->parser->isLineSuppressed($file, 7, 'xss-detection'));
    }

    public function testMultilineDocblockWithExtraLinesWorks(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
/**
 * Some description here.
 * @shieldci-ignore xss-detection
 */
echo $userInput;
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 6, 'xss-detection'));
        $this->assertFalse($this->parser->isLineSuppressed($file, 6, 'sql-injection'));
    }

    // --- Edge cases ---

    public function testNonexistentFileReturnsNotSuppressed(): void
    {
        $this->assertFalse($this->parser->isLineSuppressed('/nonexistent/path.php', 1, 'sql-injection'));
    }

    public function testLineZeroReturnsNotSuppressed(): void
    {
        $file = $this->createTempFile("<?php\n// @shieldci-ignore\n\$x = 1;");

        $this->assertFalse($this->parser->isLineSuppressed($file, 0, 'sql-injection'));
    }

    public function testNegativeLineReturnsNotSuppressed(): void
    {
        $file = $this->createTempFile("<?php\n// @shieldci-ignore\n\$x = 1;");

        $this->assertFalse($this->parser->isLineSuppressed($file, -1, 'sql-injection'));
    }

    public function testFirstLineOfFileCanBeSuppressed(): void
    {
        $file = $this->createTempFile('<?php // @shieldci-ignore');

        $this->assertTrue($this->parser->isLineSuppressed($file, 1, 'any-analyzer'));
    }

    public function testCaseInsensitiveMatching(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
// @SHIELDCI-IGNORE sql-injection
$result = DB::select("SELECT 1");
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'sql-injection'));
    }

    public function testFileReadsAreCached(): void
    {
        $file = $this->createTempFile(<<<'PHP'
<?php
// @shieldci-ignore
$a = 1;
$b = 2;
PHP);

        $this->assertTrue($this->parser->isLineSuppressed($file, 3, 'x'));
        $this->assertFalse($this->parser->isLineSuppressed($file, 4, 'x'));
    }

    public function testEmptyFileReturnsNotSuppressed(): void
    {
        $file = $this->createTempFile('');

        $this->assertFalse($this->parser->isLineSuppressed($file, 1, 'sql-injection'));
    }

    public function testLineBeyondFileLengthReturnsNotSuppressed(): void
    {
        $file = $this->createTempFile("<?php\n\$a = 1;\n\$b = 2;");

        $this->assertFalse($this->parser->isLineSuppressed($file, 10, 'sql-injection'));
    }

    // --- Line endings (#258) ---

    /**
     * PHP's lexer ends a line at "\r\n", at a lone "\r" and at "\n", so the AST names the
     * line after a suppression comment by that count. The suppression is found on the line
     * that number names, and the one above it, whatever ends the lines.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lineEndings')]
    public function testSuppressionIsFoundOnTheLineTheParserNumbers(string $content, int $line, int $unsuppressed): void
    {
        $file = $this->createTempFile($content);

        $this->assertTrue($this->parser->isLineSuppressed($file, $line, 'any'));
        $this->assertFalse($this->parser->isLineSuppressed($file, $unsuppressed, 'any'));
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function lineEndings(): array
    {
        return [
            'LF' => ["<?php\n// @shieldci-ignore\n\$x = 1;\n\$y = 2;\n", 3, 4],
            'CRLF' => ["<?php\r\n// @shieldci-ignore\r\n\$x = 1;\r\n\$y = 2;\r\n", 3, 4],
            'lone CR' => ["<?php\r// @shieldci-ignore\r\$x = 1;\r\$y = 2;\r", 3, 4],
            'mixed CR and LF' => ["<?php\r// @shieldci-ignore\n\$x = 1;\r\$y = 2;\n", 3, 4],
            'lone CR, same line' => ["<?php\r\$a = 1;\r\$b = 2;\r\$x = 1; // @shieldci-ignore\r", 4, 2],
            'lone CR, docblock above' => ["<?php\r/**\r * @shieldci-ignore\r * Reason.\r */\r\$x = 1;\r\$y = 2;\r", 6, 7],
        ];
    }

    /**
     * The token's own line number, as the AST reports it, is the one the parser looks up.
     */
    public function testSuppressionMatchesTheTokenLineInALoneCarriageReturnFile(): void
    {
        $content = "<?php\r// @shieldci-ignore\r\$x = 1;\r";
        $file = $this->createTempFile($content);
        $line = null;

        foreach (\PhpToken::tokenize($content) as $token) {
            if ($token->text === '$x') {
                $line = $token->line;
            }
        }

        $this->assertSame(3, $line);
        $this->assertTrue($this->parser->isLineSuppressed($file, $line, 'any'));
    }

    public function testUnreadableFileReturnsNotSuppressed(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('chmod not supported on Windows');
        }

        $file = $this->createTempFile("<?php\n// @shieldci-ignore\n\$x = 1;");
        chmod($file, 0000);

        $this->assertFalse($this->parser->isLineSuppressed($file, 3, 'sql-injection'));

        chmod($file, 0644);
    }

    /**
     * A file outside open_basedir cannot be read, so nothing in it can suppress an issue:
     * isLineSuppressed() answers false instead of letting the refusal reach the host's
     * error handler (#121). The same comment in a readable file still suppresses.
     */
    public function test_a_file_outside_open_basedir_suppresses_nothing(): void
    {
        $source = "<?php\n// @shieldci-ignore\n\$x = 1;\n";
        $root = $this->makeOpenBasedirFixture(['in/readable.php' => $source, 'out/refused.php' => $source]);

        try {
            $in = var_export($root . '/in/readable.php', true);
            $out = var_export($root . '/out/refused.php', true);
            $parser = '(new \\' . InlineSuppressionParser::class . '())';

            $cases = [
                'isLineSuppressed' => "{$parser}->isLineSuppressed({$out}, 3, 'any')",
                'readable-isLineSuppressed' => "{$parser}->isLineSuppressed({$in}, 3, 'any')",
            ];
            $expected = [
                'isLineSuppressed' => 'false',
                'readable-isLineSuppressed' => 'true',
                '(printed)' => '',
            ];
            $answers = [];

            foreach (['laravel', 'strict', 'none'] as $handler) {
                $answers[$handler] = $this->evaluateUnderOpenBasedir($cases, $handler, [$root . '/in']);
            }

            $this->assertSame(['laravel' => $expected, 'strict' => $expected, 'none' => $expected], $answers);
        } finally {
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * A file that passes the guard but is refused at the read - swapped for a link out of
     * open_basedir in between - has no lines, so nothing in it suppresses, rather than an
     * exception from a host handler that throws on every warning (#121). Staged with
     * RefusingStreamWrapper, as nothing can pause the parser between its guard and its read.
     */
    public function test_a_file_refused_at_the_read_after_the_guard_suppresses_nothing(): void
    {
        $file = $this->tempDir . '/swapped.php';
        file_put_contents($file, "<?php\n// @shieldci-ignore\n\$x = 1;\n");
        $url = RefusingStreamWrapper::url($file);
        $parser = new InlineSuppressionParser();

        $this->assertFalse(
            $this->underStrictHandlerWithRefusedReads(static fn (): bool => $parser->isLineSuppressed($url, 3, 'any'))
        );
        $this->assertTrue($parser->isLineSuppressed($file, 3, 'any'));
    }
}
