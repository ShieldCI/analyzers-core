<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;

/**
 * The open_basedir test helper itself: a child that blocks must fail the test, not hang the
 * suite.
 */
class EvaluatesUnderOpenBasedirTest extends TestCase
{
    use EvaluatesUnderOpenBasedir;

    public function test_a_child_that_blocks_is_killed_and_fails_the_test(): void
    {
        $root = $this->makeOpenBasedirFixture(['in/readable.php' => "<?php\n"]);
        $message = null;
        $started = microtime(true);

        try {
            // Waits for input the test never sends.
            $this->evaluateUnderOpenBasedir(['blocks' => 'fgets(STDIN)'], 'strict', [$root . '/in'], [], 1.0);
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        } finally {
            $this->removeOpenBasedirFixture($root);
        }

        $this->assertNotNull($message, 'a blocking child was reported as finishing');
        $this->assertStringContainsString('the child was still running after 1s and was killed', $message);
        // Killed a second after launch; the bound is loose so only a hang, not a loaded
        // machine, trips it.
        $this->assertLessThan(25.0, microtime(true) - $started);
        $this->assertDirectoryDoesNotExist($root);
    }

    public function test_a_pause_the_test_does_not_answer_fails_without_hanging(): void
    {
        $root = $this->makeOpenBasedirFixture(['in/readable.php' => "<?php\n"]);
        $message = null;

        try {
            $this->evaluateUnderOpenBasedir(['pauses' => '$pause("unknown")'], 'strict', [$root . '/in']);
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        } finally {
            $this->removeOpenBasedirFixture($root);
        }

        $this->assertNotNull($message);
        $this->assertStringContainsString('the child paused for nothing the test does', $message);
        $this->assertDirectoryDoesNotExist($root);
    }
}
