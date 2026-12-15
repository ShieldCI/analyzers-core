<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\LineIndexedFile;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;
use ShieldCI\AnalyzersCore\Tests\Support\FileOverrideStreamWrapper;
use ShieldCI\AnalyzersCore\Tests\Support\RefusesReadsUnderStrictHandler;
use ShieldCI\AnalyzersCore\Tests\Support\RefusingStreamWrapper;
use ShieldCI\AnalyzersCore\Tests\Support\RunsInChildUntilBlocked;
use ShieldCI\AnalyzersCore\Tests\Support\StrictStreamWrapper;
use ShieldCI\AnalyzersCore\ValueObjects\CodeSnippet;

class LineIndexedFileTest extends TestCase
{
    use EvaluatesUnderOpenBasedir;
    use RefusesReadsUnderStrictHandler;
    use RunsInChildUntilBlocked;

    /** How long the flipping-link race runs: thousands of attempts even on a loaded machine. */
    private const RACE_SECONDS = 2.5;

    /** Fewest clone-and-open attempts that count as exercising the race (thousands is usual). */
    private const RACE_MIN_ATTEMPTS = 100;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        StrictStreamWrapper::unregister();
        FileOverrideStreamWrapper::restore();

        foreach ($this->files as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_open_returns_null_for_missing_path_and_directory(): void
    {
        $this->assertNull(LineIndexedFile::open(sys_get_temp_dir().'/missing_'.uniqid().'.php'));
        $this->assertNull(LineIndexedFile::open(sys_get_temp_dir()));
    }

    /**
     * A path with a NUL byte names no file: open() answers null, as for a missing path, instead
     * of the ValueError clearstatcache() throws for it (#259). A regular file still opens.
     */
    public function test_open_returns_null_for_a_path_containing_a_nul_byte(): void
    {
        $this->assertNull(LineIndexedFile::open(sys_get_temp_dir()."/a\0b"));
        $this->assertSame(2, $this->open("a\nb")->lineCount());
    }

    public function test_counts_lines_as_split_at_each_line_end(): void
    {
        $this->assertSame(1, $this->open('')->lineCount());
        $this->assertSame(2, $this->open("\n")->lineCount());
        $this->assertSame(2, $this->open("a\nb")->lineCount());
        $this->assertSame(3, $this->open("a\nb\n")->lineCount());
        $this->assertSame(3, $this->open("a\r\nb\r\n")->lineCount());
        $this->assertSame(3, $this->open("a\rb\rc")->lineCount());
        $this->assertSame(2, $this->open("\r")->lineCount());
        $this->assertSame(4, $this->open("\r\r\n\n")->lineCount());
    }

    /**
     * PHP's lexer ends a line at "\r\n", at a lone "\r" and at "\n", and so does the index
     * (#258): an AST line number names the same line here. A line keeps the "\r" of a "\r\n"
     * as before; a lone "\r" ends its line and is not part of it.
     */
    public function test_counts_and_reads_lines_as_the_parser_does(): void
    {
        $file = $this->open("<?php\r// @shieldci-ignore\r\$x = 1;\r");

        $this->assertSame(4, $file->lineCount());
        $this->assertSame(['<?php', '// @shieldci-ignore', '$x = 1;', ''], [$file->head(1), $file->head(2), $file->head(3), $file->head(4)]);

        $mixed = $this->open("<?php\r// @shieldci-ignore\n\$x = 1;\r\$y = 2;\n");

        $this->assertSame(5, $mixed->lineCount());
        $this->assertSame(['$x = 1;', '$y = 2;'], [$mixed->head(3), $mixed->head(4)]);

        $crlf = $this->open("<?php\r\n// @shieldci-ignore\r\n\$x = 1;\r\n");

        $this->assertSame(4, $crlf->lineCount());
        $this->assertSame(["<?php\r", "// @shieldci-ignore\r", "\$x = 1;\r", ''], [$crlf->head(1), $crlf->head(2), $crlf->head(3), $crlf->head(4)]);
    }

    /**
     * open() and the block reads stream the file in READ_CHUNK (8192-byte) pieces, so a
     * "\r\n" can arrive split across two of them: it still ends one line, not two, and a lone
     * "\r" ending a piece still ends its line. Each "\r" is put on either side of a piece
     * boundary, both where open() cuts the file (from byte 0) and where a block read cuts it
     * (from the block's first byte, here byte 64), under the default index and a compacted one.
     */
    public function test_a_line_end_split_across_read_chunks_counts_once(): void
    {
        foreach (['', str_repeat("x\r", 40)] as $before) {
            foreach ([8190, 8191, 8192, 64 + 8190, 64 + 8191, 64 + 8192] as $at) {
                foreach (["\r\n", "\r", "\r\r\n", "\r\r"] as $end) {
                    $content = $before.str_repeat('a', $at - strlen($before)).$end."b\rc\r\nd\ne\r";
                    $expected = preg_split('/\n|\r(?!\n)/', $content);
                    $this->assertIsArray($expected);
                    $label = json_encode([strlen($before), $at, $end]);
                    $path = $this->write($content);

                    foreach ([null, 2] as $cap) {
                        $file = $cap === null ? LineIndexedFile::open($path) : LineIndexedFile::open($path, $cap);
                        $this->assertNotNull($file);
                        $this->assertSame(count($expected), $file->lineCount(), "{$label} cap {$cap}");

                        foreach ($expected as $index => $line) {
                            $this->assertSame(substr($line, 0, LineIndexedFile::HEAD_BYTES), $file->head($index + 1), "{$label} cap {$cap} line ".($index + 1));
                        }
                    }
                }
            }
        }
    }

    public function test_head_is_each_line_without_its_newline(): void
    {
        $file = $this->open("one\r\ntwo\n\nfour");

        $this->assertSame(["one\r", 'two', '', 'four'], [$file->head(1), $file->head(2), $file->head(3), $file->head(4)]);
    }

    public function test_head_keeps_only_the_first_bytes_of_a_long_line(): void
    {
        $line = str_repeat('a', 100).str_repeat('b', 100000);
        $file = $this->open($line."\nshort");

        $this->assertSame(substr($line, 0, LineIndexedFile::HEAD_BYTES), $file->head(1));
        $this->assertSame('short', $file->head(2));
    }

    public function test_returns_null_outside_the_file(): void
    {
        $file = $this->open("a\nb");

        foreach ([0, -1, 3] as $number) {
            $this->assertNull($file->head($number));
            $this->assertNull($file->probe($number));
        }
    }

    public function test_reads_every_line_across_blocks_in_any_order(): void
    {
        $lines = array_map(static fn (int $n): string => "line {$n}", range(1, 1000));
        $file = $this->open(implode("\n", $lines));

        $this->assertSame(1000, $file->lineCount());

        foreach ([1000, 1, 500, 32, 33, 64, 65, 999, 2, 700] as $n) {
            $this->assertSame("line {$n}", $file->head($n));
        }

        foreach (range(1, 1000) as $n) {
            $this->assertSame("line {$n}", $file->head($n));
            $this->assertSame("line {$n}", $file->probe($n));
        }
    }

    public function test_final_empty_line_on_a_block_boundary(): void
    {
        // 32 lines each ending "\n": line 33 is empty and starts at the end of the file.
        $file = $this->open(str_repeat("x\n", 32));

        $this->assertSame(33, $file->lineCount());
        $this->assertSame('x', $file->head(32));
        $this->assertSame('', $file->head(33));
    }

    public function test_lines_straddling_read_chunks(): void
    {
        $lines = array_map(static fn (int $n): string => str_repeat((string) ($n % 10), 1000 + $n), range(1, 300));
        $file = $this->open(implode("\n", $lines)."\n");

        $this->assertSame(301, $file->lineCount());

        foreach ([1, 8, 9, 64, 65, 66, 150, 300] as $n) {
            $this->assertSame(substr($lines[$n - 1], 0, LineIndexedFile::HEAD_BYTES), $file->head($n));
        }
        $this->assertSame('', $file->head(301));
    }

    public function test_probe_is_the_exact_trimmed_line_when_short(): void
    {
        $file = $this->open(implode("\n", ['   }   ', "\t};\0\x0B", '', "  \t ", 'x', '  ab  ', str_repeat(' ', 20000).'}'.str_repeat(' ', 20000)]));

        $this->assertSame(['}', '};', '', '', 'x', 'ab', '}'], array_map($file->probe(...), range(1, 7)));
    }

    public function test_probe_collapses_whitespace_runs_in_a_longer_line(): void
    {
        $file = $this->open(implode("\n", [
            "  public   function\t\tfoo()  ",
            str_repeat(' ', 10000)."class\x0B\f".str_repeat(' ', 20000).'Foo'.str_repeat(' ', 10000),
            "}\f\f",
            str_repeat('w', 200),
        ]));

        $this->assertSame('public function foo() ', $file->probe(1));
        $this->assertSame('class Foo ', $file->probe(2));
        // "\f" is PCRE whitespace but not something trim() strips, so this is not a bare "}".
        $this->assertSame('} ', $file->probe(3));
        $this->assertSame(str_repeat('w', 64), $file->probe(4));
    }

    public function test_is_current_until_the_file_changes(): void
    {
        $path = $this->write("<?php\n// a\n");
        touch($path, time() - 100);
        $file = LineIndexedFile::open($path);
        $this->assertNotNull($file);

        $this->assertTrue($file->isCurrent());

        file_put_contents($path, "<?php\n// b\n");
        touch($path, time());
        $this->assertFalse($file->isCurrent(), 'Same size, new mtime');

        unlink($path);
        $this->assertFalse($file->isCurrent(), 'Deleted');
    }

    public function test_file_shrunk_after_indexing_returns_what_is_left(): void
    {
        $path = $this->write(str_repeat("line\n", 100));
        $file = LineIndexedFile::open($path);
        $this->assertNotNull($file);

        file_put_contents($path, "line\nline\n");

        $this->assertSame('line', $file->head(2));
        $this->assertNull($file->head(50));
    }

    public function test_reading_after_close_fails_loudly(): void
    {
        $file = $this->open("a\nb\n");
        $this->assertSame('a', $file->head(1));
        $file->close();
        $file->close();

        $this->assertSame(3, $file->lineCount());
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has been closed');
        $file->head(1);
    }

    public function test_index_memory_stays_bounded_for_a_file_of_many_lines(): void
    {
        // Past the 65536-checkpoint cap at the starting 32 lines per block, so the index has
        // compacted. Only "\n", the cheapest way to get millions of lines (#102).
        $lines = (1 << 21) + (1 << 16);
        $path = $this->write(str_repeat("\n", $lines - 1));

        $before = memory_get_usage();
        $file = LineIndexedFile::open($path);
        $growth = memory_get_usage() - $before;
        $this->assertNotNull($file);

        $this->assertLessThan(640 * 1024, $growth, 'The index is at most 65536 offsets of 8 bytes');
        $this->assertSame($lines, $file->lineCount());

        foreach ([1, 64, 65, 2_097_152, 2_097_153, $lines] as $number) {
            $this->assertSame('', $file->head($number));
            $this->assertSame('', $file->probe($number));
        }
        $this->assertNull($file->head($lines + 1));
    }

    public function test_a_compacted_index_reads_the_same_lines_as_explode(): void
    {
        $lines = array_map(static fn (int $n): string => match ($n % 7) {
            0 => '',
            1 => "  public   function\tf{$n}()  ",
            2 => str_repeat((string) ($n % 10), $n % 100 === 2 ? 9000 + $n : 300),
            3 => "}\r",
            4 => "\t};",
            default => "line {$n}",
        }, range(1, 600));

        $contents = [
            '',
            "\n",
            str_repeat("x\n", 63),
            str_repeat("x\n", 64),
            str_repeat("x\n", 128),
            implode("\n", $lines),
            implode("\n", $lines)."\n",
        ];

        foreach ($contents as $content) {
            $path = $this->write($content);
            $expected = explode("\n", $content);
            $uncompacted = LineIndexedFile::open($path);
            $this->assertNotNull($uncompacted);

            foreach ([2, 3, 5, 8] as $cap) {
                $compacted = LineIndexedFile::open($path, $cap);
                $this->assertNotNull($compacted);
                $this->assertLessThanOrEqual($cap * 8, strlen($this->checkpoints($compacted)));
                $this->assertSame(count($expected), $compacted->lineCount());
                $this->assertSame($uncompacted->lineCount(), $compacted->lineCount());

                // Backwards, so every read after the first goes to an earlier block.
                foreach (array_reverse(array_keys($expected)) as $index) {
                    $number = $index + 1;
                    $this->assertSame(substr($expected[$index], 0, LineIndexedFile::HEAD_BYTES), $compacted->head($number), "cap {$cap}, line {$number}");
                    $this->assertSame($uncompacted->head($number), $compacted->head($number), "cap {$cap}, line {$number}");
                    $this->assertSame($uncompacted->probe($number), $compacted->probe($number), "cap {$cap}, line {$number}");
                }

                $this->assertNull($compacted->head(count($expected) + 1));
            }
        }

        // 601 lines under a cap of 2 leave one checkpoint covering a block of 1024 lines.
        $file = LineIndexedFile::open($path, 2);
        $this->assertNotNull($file);
        $this->assertSame(8, strlen($this->checkpoints($file)));
        $this->assertSame(1024, $this->stride($file));
    }

    public function test_a_file_under_the_cap_keeps_32_lines_per_block(): void
    {
        $file = $this->open(implode("\n", array_map(static fn (int $n): string => "// line {$n}", range(1, 200))));

        $this->assertSame(32, $this->stride($file));
        $this->assertSame(7 * 8, strlen($this->checkpoints($file)));
        $this->assertSame('// line 150', $file->head(150));
    }

    public function test_a_clone_does_not_close_the_original(): void
    {
        $file = $this->open(implode("\n", array_map(static fn (int $n): string => "// line {$n}", range(1, 200))));
        $clone = clone $file;
        unset($clone);

        $this->assertSame('// line 150', $file->head(150));
    }

    public function test_a_clone_reads_on_after_the_original_is_closed(): void
    {
        $file = $this->open(implode("\n", array_map(static fn (int $n): string => "// line {$n}", range(1, 200))));
        $this->assertSame('// line 1', $file->head(1));
        $clone = clone $file;
        $file->close();

        $this->assertSame('// line 1', $clone->head(1));
        $this->assertSame('// line 200', $clone->head(200));
        $this->assertSame(200, $clone->lineCount());
    }

    public function test_a_clone_of_a_closed_file_stays_closed(): void
    {
        $file = $this->open("a\nb\n");
        $file->close();
        $clone = clone $file;

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has been closed');
        $clone->head(1);
    }

    public function test_a_clone_of_a_deleted_file_fails_loudly(): void
    {
        $path = $this->write("a\nb\n");
        $file = LineIndexedFile::open($path);
        $this->assertNotNull($file);
        unlink($path);
        $clone = clone $file;

        $this->assertSame('a', $file->head(1), 'The original keeps its handle on the old file');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has been closed');
        $clone->head(1);
    }

    public function test_a_clone_after_the_path_is_replaced_never_reads_the_new_file(): void
    {
        $path = $this->write(implode("\n", array_map(static fn (int $n): string => sprintf('// line %03d', $n), range(1, 200))));
        $file = LineIndexedFile::open($path);
        $this->assertNotNull($file);
        $replacement = $this->write(implode("\n", array_map(static fn (int $n): string => sprintf('// other %05d', $n), range(1, 200))));
        rename($replacement, $path);
        $clone = clone $file;

        $this->assertSame('// line 150', $file->head(150), 'The original keeps its handle on the indexed file');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has been closed');
        $clone->head(150);
    }

    /**
     * A clone of a file whose path has since become a FIFO reads as closed, like a clone of a
     * deleted file, instead of blocking forever in the reopen waiting for a writer (#178).
     */
    public function test_a_clone_after_the_path_is_replaced_by_a_fifo_reads_as_closed(): void
    {
        $this->assertSame(
            ["RESULT> closed 'a'"],
            $this->runInChildUntilBlocked("a\nb\n", <<<'PHP'
                $file = ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($path);
                unlink($path);
                posix_mkfifo($path, 0600);
                echo "READY\n";
                $clone = clone $file;

                try {
                    $answer = var_export($clone->head(1), true);
                } catch (LogicException $e) {
                    $answer = str_contains($e->getMessage(), 'has been closed') ? 'closed' : $e->getMessage();
                }

                echo 'RESULT> ', $answer, ' ', var_export($file->head(1), true), "\n";
                PHP),
        );
    }

    /**
     * The same when the path was stat()ed after open() and another process then swapped the
     * FIFO in: PHP's stat cache still holds the regular file, so the clone's is_file() guard
     * must not answer from it. The child confirms the cache is stale before cloning.
     */
    public function test_a_clone_reads_as_closed_when_another_process_swaps_in_a_fifo_after_a_cached_stat(): void
    {
        $this->assertSame(
            ["RESULT> stale closed 'a'"],
            $this->runInChildUntilBlocked("a\nb\n", <<<'PHP'
                $file = ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($path);
                is_file($path);
                $swap($path);
                $stale = is_file($path) ? 'stale' : 'fresh';
                echo "READY\n";
                $clone = clone $file;

                try {
                    $answer = var_export($clone->head(1), true);
                } catch (LogicException $e) {
                    $answer = str_contains($e->getMessage(), 'has been closed') ? 'closed' : $e->getMessage();
                }

                echo 'RESULT> ', $stale, ' ', $answer, ' ', var_export($file->head(1), true), "\n";
                PHP),
        );
    }

    /**
     * open() of a path that another process swapped for a FIFO after this one stat()ed it
     * answers null rather than blocking in fopen(), its guard not answering from PHP's stale
     * stat cache. CodeSnippet::fromFile() opens through it.
     */
    public function test_open_returns_null_when_another_process_swaps_in_a_fifo_after_a_cached_stat(): void
    {
        $this->assertSame(
            ['RESULT> stale NULL'],
            $this->runInChildUntilBlocked("a\nb\n", <<<'PHP'
                // Another file opened first, as in a running analyzer, so that every class open()
                // uses is loaded: autoloading one stats its file, which would evict the path
                // from PHP's stat cache.
                ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($autoload);
                clearstatcache();
                is_file($path);
                $swap($path);
                $stale = is_file($path) ? 'stale' : 'fresh';
                echo "READY\n";
                echo 'RESULT> ', $stale, ' ', var_export(ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($path), true), "\n";
                PHP),
        );
    }

    /**
     * The open itself never blocks on a FIFO: a path that is a FIFO when openHandle() opens
     * it gives null at once, whatever any check before it saw.
     */
    public function test_opening_a_path_that_is_a_fifo_at_open_time_returns_null_without_blocking(): void
    {
        $this->assertSame(
            ['RESULT> NULL'],
            $this->runInChildUntilBlocked('', <<<'PHP'
                $fifo = $path . '.fifo';
                posix_mkfifo($fifo, 0600);
                $openHandle = new ReflectionMethod(ShieldCI\AnalyzersCore\Support\LineIndexedFile::class, 'openHandle');
                echo "READY\n";
                echo 'RESULT> ', var_export($openHandle->invoke(null, $fifo), true), "\n";
                PHP),
        );
    }

    /**
     * What the open of a plain path finds is kept only if it is a regular file: a character
     * device, which opens without blocking, gives null and its handle is closed - also
     * spelled with file://, which is the same plain-files wrapper.
     */
    public function test_opening_a_path_that_is_no_regular_file_at_open_time_returns_null(): void
    {
        if (! is_readable('/dev/null')) {
            $this->markTestSkipped('/dev/null is not available.');
        }

        $openHandle = new \ReflectionMethod(LineIndexedFile::class, 'openHandle');

        $this->assertSame([null, null], [$openHandle->invoke(null, '/dev/null'), $openHandle->invoke(null, 'file:///dev/null')]);
    }

    /**
     * A user-space stream wrapper is opened as on master, with mode 'rb' and no file-type
     * check: one that accepts only the modes vfsStream does (no 'n'), and one whose
     * stream_stat() has no file-type bits, both index, read and clone.
     */
    #[DataProvider('strictWrappers')]
    public function test_a_strict_user_space_wrapper_opens_reads_and_clones(bool $strictModes, bool $statWithoutType): void
    {
        StrictStreamWrapper::register($strictModes, $statWithoutType);
        $url = StrictStreamWrapper::url($this->write("a\nb\n"));

        $file = LineIndexedFile::open($url);
        $this->assertNotNull($file);
        $clone = clone $file;

        $this->assertSame(['b', 'b'], [$file->head(2), $clone->head(2)]);
        $this->assertSame('b', CodeSnippet::fromFile($url, 2, 0)?->getLines()[2] ?? null);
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
     * Under a user-space wrapper registered for "file", open() behaves as it always has: a
     * plain path opens with 'rbn' and is kept only if the stream's stat says regular file,
     * with no second try. So an override as strict about modes as vfsStream, and one whose
     * stat has no file-type bits, index nothing, and a pass-through one indexes as PHP's own
     * wrapper does.
     */
    public function test_open_under_a_file_override_is_as_it_always_was(): void
    {
        $path = $this->write("a\nb\n");
        $this->assertSame(3, LineIndexedFile::open($path)?->lineCount());
        $answers = [];

        foreach ([[true, false], [false, true], [false, false]] as [$strictModes, $statWithoutType]) {
            FileOverrideStreamWrapper::override($strictModes, $statWithoutType);

            try {
                $answers[] = LineIndexedFile::open($path)?->lineCount();
            } finally {
                FileOverrideStreamWrapper::restore();
            }
        }

        $this->assertSame([null, null, 3], $answers);
    }

    /**
     * Nor does open() ever block under a pass-through "file" override while another process
     * keeps replacing the path by a regular file and then by a FIFO: a half-finished swap
     * (the path unlinked, the FIFO not yet made) fails the 'rbn' open, which is not tried
     * again, so the FIFO that follows is never opened blocking. The swapping lasts
     * RACE_SECONDS: at least RACE_MIN_ATTEMPTS opens, usually thousands.
     */
    public function test_open_never_blocks_under_a_file_override_while_the_path_swaps_between_a_file_and_a_fifo(): void
    {
        $results = $this->runInChildUntilBlocked("a\nb\n", str_replace('RACE_SECONDS', (string) self::RACE_SECONDS, <<<'PHP'
            $started = $path . '.started';
            ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($path)?->lineCount();

            // Ends by itself, so it never outlives the swapping time even if this child is killed.
            $swapper = proc_open([PHP_BINARY, '-r', <<<'SWAP'
                [, $path, $started, $seconds] = $argv;
                $end = microtime(true) + (float) $seconds;
                touch($started);

                while (microtime(true) < $end) {
                    @unlink($path);
                    file_put_contents($path, "a\n");
                    @unlink($path);
                    posix_mkfifo($path, 0600);
                }
                SWAP, $path, $started, (string) RACE_SECONDS], [], $pipes);

            while (! file_exists($started) && proc_get_status($swapper)['running']) {
                usleep(1000);
                clearstatcache(true, $started);
            }

            echo file_exists($started) ? "READY\n" : "SETUP> the swapper never started\n";
            ShieldCI\AnalyzersCore\Tests\Support\FileOverrideStreamWrapper::override(false, false);
            $attempts = 0;

            try {
                while (proc_get_status($swapper)['running']) {
                    ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($path);
                    $attempts++;
                }
            } finally {
                ShieldCI\AnalyzersCore\Tests\Support\FileOverrideStreamWrapper::restore();
            }

            proc_close($swapper);
            echo "RESULT> finished after {$attempts} attempts\n";
            PHP), (int) ceil(self::RACE_SECONDS) + 15);

        $this->assertCount(1, $results);
        $this->assertMatchesRegularExpression('/^RESULT> finished after [0-9]+ attempts$/', $results[0]);
        $attempts = (int) substr($results[0], strlen('RESULT> finished after '));
        $this->assertGreaterThanOrEqual(self::RACE_MIN_ATTEMPTS, $attempts, 'Too few attempts to exercise the race: ' . $results[0]);
    }

    /**
     * Neither clone nor open() blocks while another process keeps re-pointing a symlink
     * between the indexed file and a FIFO, so that it can be a regular file at the is_file()
     * check and a FIFO at the open. The child races only once the link has flipped, and the
     * flipping lasts RACE_SECONDS: at least RACE_MIN_ATTEMPTS attempts, usually thousands,
     * enough to land in that window many times over.
     */
    public function test_clone_and_open_never_block_while_a_link_flips_between_a_file_and_a_fifo(): void
    {
        $results = $this->runInChildUntilBlocked("a\nb\n", str_replace('RACE_SECONDS', (string) self::RACE_SECONDS, <<<'PHP'
            $fifo = $path . '.fifo';
            $link = $path . '.link';
            $started = $path . '.started';
            posix_mkfifo($fifo, 0600);
            symlink($path, $link);
            $file = ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($link);

            // Ends by itself, so it never outlives the flipping time even if this child is killed.
            $flipper = proc_open([PHP_BINARY, '-r', <<<'FLIP'
                [, $file, $fifo, $link, $started, $seconds] = $argv;
                $end = microtime(true) + (float) $seconds;
                $tmp = $link . '.tmp';

                while (microtime(true) < $end) {
                    foreach ([$fifo, $file] as $target) {
                        symlink($target, $tmp);
                        rename($tmp, $link);
                    }

                    if (! file_exists($started)) {
                        touch($started);
                    }
                }
                FLIP, $path, $fifo, $link, $started, (string) RACE_SECONDS], [], $pipes);

            // Race only once the link is flipping, which a flag beside it (never the link)
            // says.
            while (! file_exists($started) && proc_get_status($flipper)['running']) {
                usleep(1000);
                clearstatcache(true, $started);
            }

            echo file_exists($started) ? "READY\n" : "SETUP> the flipper never started\n";
            $attempts = 0;

            while (proc_get_status($flipper)['running']) {
                $clone = clone $file;
                unset($clone);
                ShieldCI\AnalyzersCore\Support\LineIndexedFile::open($link);
                $attempts++;
            }

            proc_close($flipper);
            echo "RESULT> finished after {$attempts} attempts\n";
            PHP), (int) ceil(self::RACE_SECONDS) + 15);

        $this->assertCount(1, $results);
        $this->assertMatchesRegularExpression('/^RESULT> finished after [0-9]+ attempts$/', $results[0]);
        $attempts = (int) substr($results[0], strlen('RESULT> finished after '));
        $this->assertGreaterThanOrEqual(self::RACE_MIN_ATTEMPTS, $attempts, 'Too few attempts to exercise the race: ' . $results[0]);
    }

    private function checkpoints(LineIndexedFile $file): string
    {
        $checkpoints = (new \ReflectionProperty($file, 'checkpoints'))->getValue($file);
        $this->assertIsString($checkpoints);

        return $checkpoints;
    }

    private function stride(LineIndexedFile $file): int
    {
        $stride = (new \ReflectionProperty($file, 'stride'))->getValue($file);
        $this->assertIsInt($stride);

        return $stride;
    }

    private function open(string $content): LineIndexedFile
    {
        $file = LineIndexedFile::open($this->write($content));
        $this->assertNotNull($file);

        return $file;
    }

    private function write(string $content): string
    {
        $path = sys_get_temp_dir().'/line_indexed_'.uniqid('', true).'.txt';
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    /**
     * A path outside open_basedir cannot be indexed: open() answers null, and so does
     * CodeSnippet::fromFile() on top of it, instead of letting the refusal reach the host's
     * error handler (#121). A readable file inside open_basedir still opens.
     */
    public function test_open_returns_null_for_a_path_outside_open_basedir(): void
    {
        $root = $this->makeOpenBasedirFixture([
            'in/readable.php' => "<?php\n\$in = 1;\n",
            'out/refused.php' => "<?php\n\$out = 1;\n",
        ]);

        try {
            $in = var_export($root . '/in/readable.php', true);
            $out = var_export($root . '/out/refused.php', true);
            $file = '\\' . LineIndexedFile::class;
            $snippet = '\\' . CodeSnippet::class;

            $cases = [
                'open' => "{$file}::open({$out})",
                'fromFile' => "{$snippet}::fromFile({$out}, 1)",
                'readable-open' => "{$file}::open({$in})?->lineCount()",
                'readable-fromFile' => "{$snippet}::fromFile({$in}, 2)?->getTargetLine()",
            ];
            $expected = [
                'open' => 'null',
                'fromFile' => 'null',
                'readable-open' => '3',
                'readable-fromFile' => '2',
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
     * A file swapped, after it was indexed, for a link out of open_basedir is no longer the
     * indexed file: isCurrent() answers false and a clone cannot open it, so the clone reads
     * as closed - rather than the stat() or fopen() refusal reaching a host handler that
     * throws on every warning, '@' or not (#121). The child cannot make that link itself, so
     * the test swaps the file while the child waits.
     */
    public function test_a_file_swapped_for_a_link_out_of_open_basedir_is_not_current(): void
    {
        $root = $this->makeOpenBasedirFixture([
            'in/current.php' => "<?php\n\$in = 1;\n",
            'in/cloned.php' => "<?php\n\$in = 1;\n",
            'out/refused.php' => "<?php\n\$out = 2;\n",
        ]);
        $swap = static function (string $path) use ($root): \Closure {
            return static function () use ($path, $root): void {
                unlink($path);
                symlink($root . '/out/refused.php', $path);
            };
        };

        try {
            $file = '\\' . LineIndexedFile::class;
            $current = $root . '/in/current.php';
            $cloned = $root . '/in/cloned.php';
            $cases = [
                'isCurrent' => '(static function () use ($pause) { $f = ' . $file . '::open(' . var_export($current, true) . '); '
                    . '$pause("isCurrent"); return $f->isCurrent(); })()',
                'clone' => '(static function () use ($pause) { $f = ' . $file . '::open(' . var_export($cloned, true) . '); '
                    . '$pause("clone"); $c = clone $f; '
                    . 'try { return $c->head(1); } catch (\LogicException) { return "closed"; } })()',
            ];
            $expected = ['isCurrent' => 'false', 'clone' => '"closed"', '(printed)' => ''];
            $answers = [];

            foreach (['laravel', 'strict', 'none'] as $handler) {
                foreach ([$current, $cloned] as $path) {
                    $this->removeOpenBasedirFixture($path);
                    file_put_contents($path, "<?php\n\$in = 1;\n");
                }

                $answers[$handler] = $this->evaluateUnderOpenBasedir(
                    $cases,
                    $handler,
                    [$root . '/in'],
                    ['isCurrent' => $swap($current), 'clone' => $swap($cloned)],
                );
            }

            $this->assertSame(['laravel' => $expected, 'strict' => $expected, 'none' => $expected], $answers);
        } finally {
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * A file that passes open()'s guard but is refused when opened - swapped for a link out
     * of open_basedir in between - cannot be indexed: open() answers null, not an exception
     * from a host handler that throws on every warning (#121). Staged with
     * RefusingStreamWrapper, as nothing can pause open() between its guard and its open.
     */
    public function test_open_returns_null_when_the_open_is_refused_after_the_guard(): void
    {
        $file = $this->write("<?php\n\$x = 1;\n");

        $this->assertNull(
            $this->underStrictHandlerWithRefusedReads(static fn (): ?LineIndexedFile => LineIndexedFile::open(RefusingStreamWrapper::url($file)))
        );
    }
}
