<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\QuietProbe;

class QuietProbeTest extends TestCase
{
    /** @var list<string> */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seen = [];

        // A host handler that throws for every warning, '@' or not.
        set_error_handler(function (int $severity, string $message): bool {
            $this->seen[] = $message;

            throw new \ErrorException($message, 0, $severity);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();

        parent::tearDown();
    }

    public function test_it_returns_the_probe_answer_and_reports_no_warning(): void
    {
        $this->assertTrue(QuietProbe::run(static fn (): bool => true, $warnings));
        $this->assertSame([], $warnings);
        $this->assertSame(['size' => 3], QuietProbe::run(static fn (): array => ['size' => 3], $warnings));
        $this->assertSame([], $warnings);
    }

    public function test_a_warning_never_reaches_the_host_handler_and_is_reported(): void
    {
        $answer = QuietProbe::run(static function (): bool {
            trigger_error('first', E_USER_WARNING);
            trigger_error('second', E_USER_NOTICE);

            return false;
        }, $warnings);

        $this->assertFalse($answer);
        $this->assertSame(['first', 'second'], $warnings);
        $this->assertSame([], $this->seen);
    }

    /**
     * Only an open_basedir refusal counts: a path too long to stat warns as well, and says
     * nothing about whether the path may be looked at.
     */
    public function test_refused_recognises_only_an_open_basedir_refusal(): void
    {
        $this->assertTrue(QuietProbe::refused([
            'file_exists(): File name is longer than the maximum allowed path length on this platform (1024): /x',
            'file_exists(): open_basedir restriction in effect. File(/etc/hosts) is not within the allowed path(s): (/srv)',
        ]));
        $this->assertFalse(QuietProbe::refused([
            'file_exists(): File name is longer than the maximum allowed path length on this platform (1024): /x',
        ]));
        $this->assertFalse(QuietProbe::refused([]));
    }

    public function test_the_host_handler_is_restored_and_still_receives_later_warnings(): void
    {
        $before = self::currentErrorHandler();

        QuietProbe::run(static function (): bool {
            trigger_error('refused', E_USER_WARNING);

            return false;
        });

        $after = self::currentErrorHandler();
        $this->assertSame($before, $after);

        try {
            trigger_error('later', E_USER_WARNING);
            $this->fail('the host handler did not see a later warning');
        } catch (\ErrorException $e) {
            $this->assertSame('later', $e->getMessage());
        }

        $this->assertSame(['later'], $this->seen);
    }

    /**
     * An exception from the probe itself - a ValueError, say, which neither '@' nor a handler
     * stops - still leaves the caller's handler in place.
     */
    public function test_the_host_handler_is_restored_when_the_probe_throws(): void
    {
        $before = self::currentErrorHandler();

        $caught = null;

        try {
            QuietProbe::run(static function (): bool {
                throw new \ValueError('probe threw');
            });
        } catch (\ValueError $e) {
            $caught = $e->getMessage();
        }

        $this->assertSame('probe threw', $caught, 'the exception was swallowed');

        $after = self::currentErrorHandler();
        $this->assertSame($before, $after);
    }

    /**
     * The error handler in charge now, read without leaving the handler stack any deeper,
     * so tearDown()'s single restore puts PHPUnit's handler back.
     */
    private static function currentErrorHandler(): ?callable
    {
        $current = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        return $current;
    }
}
