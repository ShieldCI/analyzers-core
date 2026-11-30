<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Support;

/**
 * Evaluates PHP expressions in a child process run under open_basedir, with a host error
 * handler installed, and reports what each one answered.
 *
 * open_basedir can only be narrowed at runtime, never widened, so it cannot be set inside the
 * suite itself. The child allows the repository (for the autoloader) plus $allowed, and
 * installs one of two handlers:
 *
 *  - 'laravel' throws only when error_reporting() covers the warning, as Laravel's does, so
 *    '@' silences it;
 *  - 'strict' throws on every warning, '@' or not;
 *  - 'none' installs nothing, so a warning is printed instead.
 *
 * Each expression runs in its own try, so one that throws does not hide the next. After every
 * expression the child checks the handler it installed is still the one in charge, and after
 * the last it raises a warning of its own to show the handler still receives warnings (#121).
 *
 * An expression can hand control back to the test mid-call: `$pause('label')` in the child
 * waits while the test runs $pauses['label'] - to swap a file the child holds open for a link
 * out of open_basedir, say, which the child itself is not allowed to make.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait EvaluatesUnderOpenBasedir
{
    /**
     * @param  array<string, string>  $cases  Label (no spaces) => PHP expression, evaluated in
     *                                        the child; its value is reported JSON-encoded.
     * @param  'laravel'|'strict'|'none'  $handler
     * @param  list<string>  $allowed  Directories open_basedir allows besides the repository.
     * @param  array<string, \Closure(): void>  $pauses  Label => what the test does while the
     *                                                   child waits in $pause(label).
     * @param  float  $timeout  Seconds the child may run before it is killed and the test
     *                          fails, so a child that blocks cannot hang the suite.
     * @return array<string, string> Label => the JSON-encoded value, or 'threw: <message>';
     *                               plus '(printed)' => every printed line naming open_basedir,
     *                               '' when there is none.
     */
    private function evaluateUnderOpenBasedir(
        array $cases,
        string $handler,
        array $allowed,
        array $pauses = [],
        float $timeout = 30.0,
    ): array {
        $repo = dirname(__DIR__, 2);
        $basedirs = [$repo];

        foreach ($allowed as $dir) {
            // The repository is allowed wholesale for the autoloader: a fixture inside it
            // would make the control cases pass for the wrong reason.
            $this->assertFalse(
                str_starts_with((string) realpath($dir) . '/', (string) realpath($repo) . '/'),
                'the fixture must not sit inside the repository, which open_basedir allows'
            );
            $basedirs[] = $dir;
            $basedirs[] = (string) realpath($dir);
        }

        $script = <<<'PHP'
            [, $repo, $handler, $cases] = $argv;
            require $repo . '/vendor/autoload.php';

            error_reporting(E_ALL);
            $installed = match ($handler) {
                'laravel' => static function (int $severity, string $message): bool {
                    if (error_reporting() & $severity) {
                        throw new ErrorException($message, 0, $severity);
                    }

                    return false;
                },
                'strict' => static function (int $severity, string $message): bool {
                    throw new ErrorException($message, 0, $severity);
                },
                default => null,
            };

            if ($installed !== null) {
                set_error_handler($installed);
            }

            $pause = static function (string $label): void {
                echo "\nPAUSE> ", $label, "\n";
                fgets(STDIN);
            };

            foreach (json_decode($cases, true) as $label => $expression) {
                try {
                    $value = eval('return ' . $expression . ';');
                    echo "\nRESULT> ", $label, ' ', json_encode($value), "\n";
                } catch (Throwable $e) {
                    echo "\nRESULT> ", $label, ' threw: ', $e->getMessage(), "\n";
                }

                $current = set_error_handler(static fn (): bool => false);
                restore_error_handler();
                echo "HANDLER> ", $label, ' ', $current === $installed ? 'kept' : 'changed', "\n";
            }

            try {
                trigger_error('raised after the calls', E_USER_WARNING);
                echo "AFTER> not seen\n";
            } catch (ErrorException $e) {
                echo "AFTER> ", $e->getMessage(), "\n";
            }
            PHP;

        // No shell between the test and the child, so a child that overruns can be killed
        // itself rather than a shell that would leave it running.
        $command = [
            PHP_BINARY,
            '-d', 'open_basedir=' . implode(PATH_SEPARATOR, $basedirs),
            // Every warning and error is printed to the output read below; none is logged.
            '-d', 'display_errors=stdout',
            '-d', 'log_errors=0',
            '-d', 'display_startup_errors=0',
            '-d', 'xdebug.mode=off',
            '-r', $script, $repo, $handler, (string) json_encode($cases),
        ];

        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        [$output, $timedOut] = $this->readChild($process, $pipes[0], $pipes[1], $pauses, $timeout);
        $status = proc_close($process);
        $all = implode("\n", $output);

        if ($timedOut) {
            $this->fail('the child was still running after ' . $timeout . "s and was killed:\n" . $all);
        }

        $this->assertSame(0, $status, $all);

        $answers = [];

        foreach (array_keys($cases) as $label) {
            $results = array_values(preg_grep('/^RESULT> ' . preg_quote($label, '/') . ' /', $output) ?: []);
            $this->assertCount(1, $results, $label . "\n" . $all);
            $answers[$label] = substr($results[0], strlen('RESULT> ' . $label . ' '));

            $this->assertContains(
                'HANDLER> ' . $label . ' kept',
                $output,
                $label . ' replaced the caller\'s error handler: ' . $all
            );
        }

        if ($handler !== 'none') {
            $this->assertContains('AFTER> raised after the calls', $output, 'a later warning no longer reaches the handler: ' . $all);
        }

        $answers['(printed)'] = implode("\n", preg_grep('/^(?!RESULT> ).*open_basedir/', $output) ?: []);

        return $answers;
    }

    /**
     * Collect the child's output lines until it closes its output or $timeout runs out,
     * answering each pause on the way. The child is killed if it is still running when this
     * gives up - on the deadline, or on a failed assertion - and both pipes are closed.
     *
     * @param  resource  $process
     * @param  resource  $stdin
     * @param  resource  $stdout
     * @param  array<string, \Closure(): void>  $pauses
     * @return array{list<string>, bool} The lines, and whether the deadline ran out.
     */
    private function readChild($process, $stdin, $stdout, array $pauses, float $timeout): array
    {
        stream_set_blocking($stdout, false);
        $deadline = microtime(true) + $timeout;
        $output = [];
        $buffer = '';
        $finished = false;

        try {
            while (! feof($stdout)) {
                $remaining = $deadline - microtime(true);

                if ($remaining <= 0) {
                    return [$output, true];
                }

                $read = [$stdout];
                $write = null;
                $except = null;

                if (stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1.0) * 1_000_000)) !== 1) {
                    continue;
                }

                $buffer .= (string) fread($stdout, 8192);

                while (($end = strpos($buffer, "\n")) !== false) {
                    $output[] = $line = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 1);

                    if (str_starts_with($line, 'PAUSE> ')) {
                        $label = substr($line, strlen('PAUSE> '));
                        $this->assertArrayHasKey($label, $pauses, 'the child paused for nothing the test does');
                        $pauses[$label]();
                        fwrite($stdin, "go\n");
                    }
                }
            }

            if ($buffer !== '') {
                $output[] = $buffer;
            }

            $finished = true;

            return [$output, false];
        } finally {
            if (! $finished) {
                proc_terminate($process, 9);
            }

            fclose($stdin);
            fclose($stdout);
        }
    }

    /**
     * Create a fixture root outside the repository holding $files, and return its real path.
     *
     * @param  array<string, string>  $files  Path relative to the root => contents.
     */
    private function makeOpenBasedirFixture(array $files): string
    {
        $root = sys_get_temp_dir() . '/shieldci-open-basedir-' . uniqid();
        mkdir($root);

        foreach ($files as $relative => $contents) {
            $path = $root . '/' . $relative;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }

            file_put_contents($path, $contents);
        }

        return (string) realpath($root);
    }

    private function removeOpenBasedirFixture(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                $this->removeOpenBasedirFixture($path . '/' . $entry);
            }

            rmdir($path);

            return;
        }

        if (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
