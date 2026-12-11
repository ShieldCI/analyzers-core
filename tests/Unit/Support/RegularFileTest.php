<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\AstParser;
use ShieldCI\AnalyzersCore\Support\FileParser;
use ShieldCI\AnalyzersCore\Support\InlineSuppressionParser;
use ShieldCI\AnalyzersCore\Support\RegularFile;
use ShieldCI\AnalyzersCore\Tests\Support\FileOverrideStreamWrapper;
use ShieldCI\AnalyzersCore\Tests\Support\RunsInChildUntilBlocked;
use ShieldCI\AnalyzersCore\Tests\Support\StrictStreamWrapper;

class RegularFileTest extends TestCase
{
    use RunsInChildUntilBlocked;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        StrictStreamWrapper::unregister();
        FileOverrideStreamWrapper::restore();

        if (in_array('MixCase', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('MixCase');
        }

        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * A regular file reads whole, whatever its size: past any one chunk a read loop might
     * stop at, and empty.
     */
    public function test_read_returns_the_whole_of_a_regular_file(): void
    {
        $large = str_repeat("line of text\r\n", 100_000) . 'no newline';

        $this->assertSame(
            ['', "a\nb", $large],
            [RegularFile::read($this->write('')), RegularFile::read($this->write("a\nb")), RegularFile::read($this->write($large))],
        );
    }

    /**
     * With a limit, at most that many bytes are read, as file_get_contents()'s length does.
     */
    public function test_read_stops_at_the_limit(): void
    {
        $path = $this->write('abcdef');

        $this->assertSame(
            ['a', 'abc', 'abcdef', 'abcdef'],
            [RegularFile::read($path, 1), RegularFile::read($path, 3), RegularFile::read($path, 6), RegularFile::read($path, 100)],
        );
    }

    /**
     * Nothing but a regular file reads: a missing path, a directory, and a character device
     * (which opens without blocking) give null, spelled plain or with file://.
     */
    public function test_read_and_open_return_null_for_what_is_no_regular_file(): void
    {
        $missing = sys_get_temp_dir() . '/regular_file_missing_' . uniqid('', true);
        $answers = [
            RegularFile::read($missing),
            RegularFile::read(sys_get_temp_dir()),
            RegularFile::open($missing),
            RegularFile::open(sys_get_temp_dir()),
        ];

        if (is_readable('/dev/null')) {
            $answers[] = RegularFile::read('/dev/null');
            $answers[] = RegularFile::read('file:///dev/null');
        }

        $this->assertSame(array_fill(0, count($answers), null), $answers);
    }

    public function test_read_takes_a_file_url_to_a_regular_file(): void
    {
        $this->assertSame("a\n", RegularFile::read('file://' . $this->write("a\n")));
    }

    /**
     * A registered wrapper opens with 'rb' and no file-type check, so one as strict about
     * modes as vfsStream, and one whose stream_stat() has no file-type bits, both read - also
     * when the scheme is spelled in another case, which PHP resolves to the same wrapper.
     */
    #[DataProvider('strictWrappers')]
    public function test_read_through_a_strict_user_space_wrapper(bool $strictModes, bool $statWithoutType): void
    {
        StrictStreamWrapper::register($strictModes, $statWithoutType);
        $path = $this->write("a\nb\n");
        $url = StrictStreamWrapper::url($path);

        $this->assertSame(
            ["a\nb\n", 'a', "a\nb\n"],
            [RegularFile::read($url), RegularFile::read($url, 1), RegularFile::read(strtoupper(StrictStreamWrapper::SCHEME) . '://' . $path)],
        );
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function strictWrappers(): array
    {
        return [
            "vfsStream's mode check" => [true, false],
            'stream_stat() without file-type bits' => [false, true],
        ];
    }

    /**
     * A user-space wrapper registered for "file" in place of PHP's own opens plain paths, and
     * is treated as any other wrapper: one that refuses 'rbn' is asked again with 'rb', and
     * what it opens has no file-type check, so one whose stream_stat() has no file-type bits
     * still reads. The readers read through it as they did before RegularFile; a missing
     * path is still none.
     */
    #[DataProvider('strictWrappers')]
    public function test_a_user_space_override_of_the_file_wrapper_still_reads_plain_paths(bool $strictModes, bool $statWithoutType): void
    {
        $path = $this->write("over\n");
        $missing = $path . '.missing';
        // Loaded now: autoloading reads through "file" too.
        FileParser::countLines($path);
        FileParser::getLines($path);
        RegularFile::read($missing);

        FileOverrideStreamWrapper::override($strictModes, $statWithoutType);

        try {
            $answers = [
                RegularFile::read($path),
                RegularFile::read($path, 2),
                FileParser::readFile($path),
                FileParser::getLines($path),
                FileParser::countLines($path),
                RegularFile::read($missing),
            ];
        } finally {
            FileOverrideStreamWrapper::restore();
        }

        $this->assertSame(["over\n", 'ov', "over\n", ["over\n"], 1, null], $answers);
    }

    /**
     * Telling a user-space wrapper's refusal of 'rbn' from any other failed open does not
     * depend on how PHP formats the warning: with html_errors on (the default outside the
     * CLI) it is HTML-escaped, and with a docref_root it carries a manual link too.
     */
    #[DataProvider('errorFormats')]
    public function test_a_strict_file_override_still_reads_however_warnings_are_formatted(string $htmlErrors, string $docrefRoot): void
    {
        $path = $this->write("a\n");
        FileParser::readFile($path);
        FileParser::countLines($path);
        RegularFile::read($path . '.none');
        $previous = [ini_set('html_errors', $htmlErrors), ini_set('docref_root', $docrefRoot)];
        FileOverrideStreamWrapper::override(true, false);

        try {
            $answers = [FileParser::readFile($path), FileParser::countLines($path), RegularFile::read($path . '.none')];
        } finally {
            FileOverrideStreamWrapper::restore();
            ini_set('html_errors', (string) $previous[0]);
            ini_set('docref_root', (string) $previous[1]);
        }

        $this->assertSame(["a\n", 1, null], $answers);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function errorFormats(): array
    {
        return [
            'plain text' => ['0', ''],
            'html_errors' => ['1', ''],
            'html_errors and docref_root' => ['1', 'https://www.php.net/manual/en/'],
        ];
    }

    /**
     * A "file" override that throws on a mode it does not know, rather than failing the open,
     * is asked again with 'rb', as file_get_contents() asks it: PHP's own plain-files wrapper
     * never throws for a FIFO, so this retry is never a blocking open of one.
     */
    public function test_a_file_override_that_throws_on_an_unknown_mode_still_reads(): void
    {
        $path = $this->write("x\n");
        FileParser::readFile($path);
        FileOverrideStreamWrapper::override(true, false, false, true);

        try {
            $answers = [FileParser::readFile($path), file_get_contents($path), RegularFile::read($path . '.none')];
        } finally {
            FileOverrideStreamWrapper::restore();
        }

        $this->assertSame(["x\n", "x\n", null], $answers);
    }

    /**
     * A "file" override that hands back other content for exactly the mode
     * file_get_contents() uses ('rb'), as dg/bypass-finals does for PHP files, gives every
     * reader the content file_get_contents() gets - the "final" gone from the class and
     * from the suppression comment's analyzer list: RegularFile opens through it with 'rb'
     * too.
     */
    public function test_every_reader_sees_through_a_mode_sensitive_file_override_what_file_get_contents_sees(): void
    {
        $path = $this->write("<?php\n// @shieldci-ignore final x\nfinal class A {}\n");
        $parser = new AstParser();
        $parser->parseFile($path);
        $parser->clearCache();
        FileParser::getLines($path);
        FileParser::countLines($path);
        $suppression = new InlineSuppressionParser();
        $finder = new NodeFinder();
        $finder->findFirstInstanceOf([], Class_::class);
        FileOverrideStreamWrapper::override(false, false, mutateOnRb: true);

        try {
            $expected = file_get_contents($path);
            $lines = file($path);
            $answers = [
                RegularFile::read($path),
                FileParser::readFile($path),
                FileParser::getLines($path),
                FileParser::countLines($path),
                $suppression->isLineSuppressed($path, 3, 'x'),
            ];
            $class = $finder->findFirstInstanceOf($parser->parseFile($path), Class_::class);
        } finally {
            FileOverrideStreamWrapper::restore();
        }

        $this->assertSame("<?php\n// @shieldci-ignore x\nclass A {}\n", $expected);
        $this->assertIsArray($lines);
        $this->assertSame([$expected, $expected, $lines, count($lines), true], $answers);
        $this->assertInstanceOf(Class_::class, $class);
        $this->assertFalse($class->isFinal());
    }

    /**
     * A user-space wrapper's stream need not report a file type, but one that does is held to
     * it: a "file" override that passes 'rbn' on to PHP's own open (as BypassFinals does)
     * opens a FIFO at once, and its stat says FIFO, so it is refused.
     */
    public function test_open_through_a_file_override_refuses_a_fifo(): void
    {
        if (! function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available.');
        }

        $fifo = $this->write('');
        unlink($fifo);
        posix_mkfifo($fifo, 0600);
        RegularFile::open($fifo);
        FileOverrideStreamWrapper::override(false, false);

        try {
            $handle = RegularFile::open($fifo);
        } finally {
            FileOverrideStreamWrapper::restore();
        }

        $this->assertNull($handle);
    }

    /**
     * A user-space stream whose stream_stat() throws is still opened, as one that has no
     * stream_stat() at all: the throw is no answer about its type, and open() does not let
     * it out. (Reading it is another matter: stream_get_contents() stats the stream to size
     * its buffer, as file_get_contents() does, so the wrapper's exception reaches the
     * caller of read() as it always has.)
     */
    public function test_open_through_a_file_override_whose_stat_throws_keeps_the_stream(): void
    {
        $path = $this->write("thrown\n");
        RegularFile::open($path);
        FileOverrideStreamWrapper::override(false, false, true);

        try {
            $handle = RegularFile::open($path);
            $contents = is_resource($handle) ? fread($handle, 100) : null;
        } finally {
            FileOverrideStreamWrapper::restore();
        }

        $this->assertSame("thrown\n", $contents);
    }

    /**
     * PHP looks a scheme up as written, then lower-cased. A wrapper registered as "MixCase"
     * serves "MixCase://", but "mixcase://" finds none and is opened as a plain path - a
     * relative one, here a file "f" in a directory "mixcase:".
     */
    public function test_a_scheme_is_a_wrapper_only_as_php_looks_it_up(): void
    {
        stream_wrapper_register('MixCase', StrictStreamWrapper::class);
        $path = $this->write("mixed\n");
        $cwd = getcwd();
        $this->assertIsString($cwd);
        $dir = $path . '.d';
        mkdir($dir . '/mixcase:', 0700, true);
        copy($path, $dir . '/mixcase:/f');
        chdir($dir);

        try {
            $answers = [RegularFile::read('MixCase://' . $path), RegularFile::read('mixcase://f')];
        } finally {
            chdir($cwd);
            unlink($dir . '/mixcase:/f');
            rmdir($dir . '/mixcase:');
            rmdir($dir);
        }

        $this->assertSame(["mixed\n", "mixed\n"], $answers);
    }

    /**
     * So a FIFO at "mixcase://fifo" - the plain-files wrapper's path, however "MixCase" is
     * registered - gives null without blocking.
     */
    public function test_a_scheme_registered_in_another_case_to_a_fifo_gives_null_without_blocking(): void
    {
        $this->assertSame(
            ['RESULT> NULL'],
            $this->runInChildUntilBlocked('', <<<'PHP'
                stream_wrapper_register('MixCase', ShieldCI\AnalyzersCore\Tests\Support\StrictStreamWrapper::class);
                $dir = $path . '.d';
                mkdir($dir . '/mixcase:', 0700, true);
                chdir($dir);
                posix_mkfifo('mixcase:/fifo', 0600);
                ShieldCI\AnalyzersCore\Support\RegularFile::read($path);
                echo "READY\n";
                echo 'RESULT> ', var_export(ShieldCI\AnalyzersCore\Support\RegularFile::read('mixcase://fifo'), true), "\n";
                PHP),
        );
    }

    /**
     * A path that is a FIFO when it is opened gives null at once, from read() and open().
     */
    public function test_a_fifo_gives_null_without_blocking(): void
    {
        $this->assertSame(
            ['RESULT> NULL NULL'],
            $this->runInChildUntilBlocked('', <<<'PHP'
                $fifo = $path . '.fifo';
                posix_mkfifo($fifo, 0600);
                echo "READY\n";
                echo 'RESULT> ', var_export(ShieldCI\AnalyzersCore\Support\RegularFile::read($fifo), true), ' ',
                    var_export(ShieldCI\AnalyzersCore\Support\RegularFile::open($fifo), true), "\n";
                PHP),
        );
    }

    /**
     * A scheme no wrapper is registered for is opened by PHP with the plain-files wrapper - a
     * relative "zz://fifo" is the FIFO "fifo" in a directory "zz:" - so it must not get the
     * blocking open a wrapper gets. LineIndexedFile, which opens through RegularFile, does
     * not block on it either. A regular file under the same kind of name still reads.
     */
    public function test_an_unregistered_scheme_to_a_fifo_gives_null_without_blocking(): void
    {
        $this->assertSame(
            ["RESULT> 'a' NULL NULL"],
            $this->runInChildUntilBlocked('a', <<<'PHP'
                $dir = $path . '.d';
                mkdir($dir . '/zz:', 0700, true);
                chdir($dir);
                posix_mkfifo('zz:/fifo', 0600);
                copy($path, 'zz:/file');
                $openHandle = new ReflectionMethod(ShieldCI\AnalyzersCore\Support\LineIndexedFile::class, 'openHandle');
                echo "READY\n";
                $indexed = var_export($openHandle->invoke(null, 'zz://fifo'), true);
                $file = var_export(ShieldCI\AnalyzersCore\Support\RegularFile::read('zz://file'), true);
                echo 'RESULT> ', $file, ' ', $indexed, ' ', var_export(ShieldCI\AnalyzersCore\Support\RegularFile::read('zz://fifo'), true), "\n";
                PHP),
        );
    }

    /**
     * Each reader guards with is_file(), which answers from PHP's stat cache: if the path was
     * stat()ed and another process has since replaced it with a FIFO, the guard still sees a
     * regular file. The read then refuses the FIFO instead of blocking for a writer (#238),
     * answering as the reader does for a path that is no regular file. The same reader on a
     * regular file (the control, first) still reads it.
     *
     * The child prepares both calls before the stat, so nothing (an autoload, a setBasePath())
     * stats another path between it and the call and evicts it from the one-entry cache, and
     * confirms the cache is stale before the call.
     */
    #[DataProvider('readers')]
    public function test_a_reader_does_not_block_when_another_process_swaps_in_a_fifo_after_a_cached_stat(string $content, string $prepare, string $control, string $answer): void
    {
        $this->assertSame(
            ["RESULT> {$control} | stale {$answer}"],
            $this->runInChildUntilBlocked($content, <<<PHP
                use ShieldCI\\AnalyzersCore\\Support\\AstParser;
                use ShieldCI\\AnalyzersCore\\Support\\FileParser;
                use ShieldCI\\AnalyzersCore\\Support\\InlineSuppressionParser;
                use ShieldCI\\AnalyzersCore\\Support\\PlatformDetector;

                \$prepare = static function (string \$p): Closure {
                    return {$prepare};
                };
                \$answer = static fn (mixed \$value): string => str_replace("\\n", ' ', var_export(\$value, true));

                foreach (['warm', 'race'] as \$name) {
                    mkdir(\$path . '.' . \$name);
                    copy(\$path, \$files[\$name] = \$path . '.' . \$name . '/.env');
                }

                \$warm = \$prepare(\$files['warm']);
                \$race = \$prepare(\$files['race']);
                \$control = \$answer(\$warm());
                clearstatcache();
                is_file(\$files['race']);
                \$swap(\$files['race']);
                \$stale = is_file(\$files['race']) ? 'stale' : 'fresh';
                echo "READY\\n";
                echo 'RESULT> ', \$control, ' | ', \$stale, ' ', \$answer(\$race()), "\\n";
                PHP),
        );
    }

    /**
     * Reader => file content, a PHP expression (given $p, the path) answering a closure that
     * reads $p, what it answers for the regular file, and what for the FIFO - each as the
     * child prints it: var_export() on one line.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function readers(): array
    {
        $env = <<<'PHP'
            (static function () use ($p): Closure {
                $analyzer = new class extends ShieldCI\AnalyzersCore\Abstracts\AbstractFileAnalyzer {
                    protected function metadata(): ShieldCI\AnalyzersCore\ValueObjects\AnalyzerMetadata
                    {
                        throw new LogicException('not run');
                    }

                    protected function runAnalysis(): ShieldCI\AnalyzersCore\Contracts\ResultInterface
                    {
                        throw new LogicException('not run');
                    }

                    public function environment(): string
                    {
                        return $this->getEnvironment();
                    }
                };
                $analyzer->setBasePath(dirname($p));
                putenv('APP_ENV');
                unset($_SERVER['APP_ENV'], $_ENV['APP_ENV']);

                return static fn (): string => $analyzer->environment();
            })()
            PHP;

        $parse = <<<'PHP'
            (static function () use ($p): Closure {
                $parser = new AstParser();

                return static function () use ($parser, $p): array {
                    $ast = $parser->parseFile($p);

                    return [count($ast), array_map(static fn ($failure): string => $failure->cause->name, $parser->failures())];
                };
            })()
            PHP;

        return [
            'FileParser::readFile()' => ["<?php\n", 'static fn () => FileParser::readFile($p)', "'<?php '", 'NULL'],
            'FileParser::getLines()' => ["a\nb", 'static fn () => FileParser::getLines($p)', "array (   0 => 'a ',   1 => 'b', )", 'array ( )'],
            'FileParser::countLines()' => ["a\nb\n", 'static fn () => FileParser::countLines($p)', '2', '0'],
            'AstParser::parseFile()' => ["<?php\n\$x = 1;\n", $parse, 'array (   0 => 1,   1 =>    array (   ), )', "array (   0 => 0,   1 =>    array (     0 => 'Unreadable',   ), )"],
            'InlineSuppressionParser::isLineSuppressed()' => ["<?php\n// @shieldci-ignore\n\$x = 1;\n", 'static fn () => (new InlineSuppressionParser())->isLineSuppressed($p, 3, "any")', 'true', 'false'],
            'AbstractFileAnalyzer .env (getEnvironment())' => ["APP_ENV=local\n", $env, "'local'", "'production'"],
            'PlatformDetector::isDocker() cgroup' => ["0::/docker/abc\n", 'static fn () => PlatformDetector::isDocker($p . ".none", $p, $p . ".none", $p . ".none")', 'true', 'false'],
        ];
    }

    private function write(string $content): string
    {
        $path = sys_get_temp_dir() . '/regular_file_' . uniqid('', true) . '.txt';
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
