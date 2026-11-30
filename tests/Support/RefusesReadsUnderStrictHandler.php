<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Support;

/**
 * Runs a reader against RefusingStreamWrapper under a host handler that throws for every
 * warning, '@' or not: a file that passes the reader's guard and is refused at its read (#121).
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait RefusesReadsUnderStrictHandler
{
    /**
     * Run $call under a host handler that throws for every warning, '@' or not, and with
     * RefusingStreamWrapper registered; the handler is checked to be in place afterwards.
     * However the call ends, the handler stack is unwound to the handler in charge before it
     * - PHPUnit's own - so no later test's warning meets the throwing handler, even when
     * $call pushed a handler of its own and left it.
     *
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function underStrictHandlerWithRefusedReads(\Closure $call): mixed
    {
        RefusingStreamWrapper::register();
        $before = self::currentErrorHandler();
        $handler = static function (int $severity, string $message): bool {
            throw new \ErrorException($message, 0, $severity);
        };
        set_error_handler($handler);

        try {
            $result = $call();
            $this->assertSame($handler, self::currentErrorHandler(), 'the host handler was replaced');

            return $result;
        } finally {
            restore_error_handler();

            for ($i = 0; $i < 100 && self::currentErrorHandler() !== $before; $i++) {
                restore_error_handler();
            }

            RefusingStreamWrapper::unregister();
        }
    }

    /**
     * The error handler in charge now, read without leaving the handler stack any deeper.
     */
    private static function currentErrorHandler(): ?callable
    {
        $current = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        return $current;
    }
}
