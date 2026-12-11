<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Support;

/**
 * Runs a snippet that may block on a FIFO in a child php process, killing the child if it
 * does, so that a call that blocks fails the test instead of hanging the suite (#178, #238).
 *
 * In a child because PHP's stat cache is what lets a FIFO through an is_file() guard, and
 * the suite's own output (any stream write) clears that cache.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait RunsInChildUntilBlocked
{
    /**
     * Run $body in a php subprocess with $path (a file holding $content) and $swap (a closure
     * that replaces a path by a FIFO from another process, returning once it has), and answer
     * its RESULT lines. So that a call blocking on a FIFO fails the test instead of hanging the
     * suite, the body prints READY just before that call, and the child is killed if it has
     * not finished $deadlineSeconds later. The body may create files, and directories of
     * files, named $path plus a suffix; they are removed afterwards. Skipped without posix_mkfifo().
     *
     * @return list<string>
     */
    protected function runInChildUntilBlocked(string $content, string $body, int $deadlineSeconds = 5): array
    {
        if (! function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available.');
        }

        $path = sys_get_temp_dir().'/child_until_blocked_'.uniqid('', true).'.txt';
        file_put_contents($path, $content);

        $script = <<<'PHP'
            [, $autoload, $path] = $argv;
            require $autoload;

            // The swap runs in another php process, which needs nothing on PATH. proc_close()
            // waits for it, so the swap is done when this returns, and nothing in this process
            // has stat()ed the path meanwhile. A swap that failed is a setup failure, not an
            // answer from the code under test.
            $swap = static function (string $path): void {
                $process = proc_open([PHP_BINARY, '-r', 'unlink($argv[1]); exit(posix_mkfifo($argv[1], 0600) ? 0 : 1);', $path], [], $pipes);

                if (! is_resource($process) || proc_close($process) !== 0) {
                    echo "SETUP> the swap to a FIFO failed\n";
                    exit(1);
                }
            };

            PHP . $body;

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'xdebug.mode=off', '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $path],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        // Generous until READY, as a loaded machine can be slow to start php; the call that
        // could block gets only $deadlineSeconds.
        $deadline = microtime(true) + 120;
        $ready = false;

        try {
            while (proc_get_status($process)['running']) {
                $output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

                if (! $ready && str_contains($output, "READY\n")) {
                    $ready = true;
                    $deadline = microtime(true) + $deadlineSeconds;
                }

                if (microtime(true) > $deadline) {
                    proc_terminate($process, 9);
                    $this->fail(($ready ? "The child blocked for more than {$deadlineSeconds}s" : 'The child never got READY') . ":\n" . $output);
                }

                usleep(20_000);
            }

            $output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        } finally {
            proc_close($process);

            // The child's FIFOs, links, directories and temporary names are $path plus a
            // suffix.
            foreach ([$path, ...(glob($path . '.*') ?: [])] as $leftover) {
                self::removeChildLeftover($leftover);
            }
        }

        $this->assertStringNotContainsString('SETUP> ', $output, 'The test setup failed');
        $results = array_values(preg_grep('/^RESULT> /', explode("\n", $output)) ?: []);
        $this->assertNotSame([], $results, $output);

        return $results;
    }

    /**
     * Remove $path, and everything in it if it is a directory (not a link to one).
     */
    private static function removeChildLeftover(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::removeChildLeftover($path . '/' . $entry);
            }

            @rmdir($path);

            return;
        }

        @unlink($path);
    }
}
