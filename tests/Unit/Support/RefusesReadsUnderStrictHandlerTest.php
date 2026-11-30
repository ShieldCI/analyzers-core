<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Tests\Support\RefusesReadsUnderStrictHandler;

/**
 * The strict-handler test helper itself: however the call ends, the handler that was in
 * charge before it - PHPUnit's own - is in charge again afterwards, so a later test's warning
 * still reaches PHPUnit rather than the helper's throwing handler.
 */
class RefusesReadsUnderStrictHandlerTest extends TestCase
{
    use RefusesReadsUnderStrictHandler;

    public function test_the_previous_handler_is_back_after_a_call_that_returns(): void
    {
        $before = self::currentErrorHandler();

        $this->assertSame(1, $this->underStrictHandlerWithRefusedReads(static fn (): int => 1));

        $this->assertSame($before, self::currentErrorHandler());
    }

    public function test_the_previous_handler_is_back_after_a_call_that_throws(): void
    {
        $before = self::currentErrorHandler();
        $caught = null;

        try {
            $this->underStrictHandlerWithRefusedReads(static function (): int {
                throw new \RuntimeException('call threw');
            });
        } catch (\RuntimeException $e) {
            $caught = $e->getMessage();
        }

        $this->assertSame('call threw', $caught);
        $this->assertSame($before, self::currentErrorHandler());
    }

    /**
     * A call that installs a handler of its own and leaves it fails the check, and the
     * helper still unwinds to the handler that was in charge before it.
     */
    public function test_a_handler_the_call_leaves_behind_fails_and_is_unwound(): void
    {
        $before = self::currentErrorHandler();
        $message = null;

        try {
            $this->underStrictHandlerWithRefusedReads(static function (): int {
                set_error_handler(static fn (): bool => true);

                return 1;
            });
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        }

        $this->assertNotNull($message);
        $this->assertStringContainsString('the host handler was replaced', $message);
        $this->assertSame($before, self::currentErrorHandler());
    }
}
