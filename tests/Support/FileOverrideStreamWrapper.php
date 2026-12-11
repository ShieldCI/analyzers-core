<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Support;

/**
 * A user-space wrapper registered for "file" in place of PHP's own, so that it opens every
 * plain path, delegating to the native wrapper. Like real user-space wrappers it may be:
 *
 * - $strictModes: as strict about modes as vfsStream 1.6 (strip t, b and +, then require one
 *   of r, w, a, x or c), so 'rbn' fails to open;
 * - $statWithoutType: answering stream_stat() with the size only, no file-type bits;
 * - $statThrows: throwing from stream_stat();
 * - $modeThrows: with $strictModes, throwing on a mode it does not know instead of
 *   failing the open;
 * - $mutateOnRb: as dg/bypass-finals' MutatingWrapper, handing back a file with every
 *   "final " removed when - and only when - it is opened with exactly 'rb'.
 *
 * Load every class a test needs before override(), as autoloading reads through "file" too,
 * and always restore() in a finally.
 */
final class FileOverrideStreamWrapper
{
    public static bool $strictModes = true;

    public static bool $statWithoutType = false;

    public static bool $statThrows = false;

    public static bool $modeThrows = false;

    public static bool $mutateOnRb = false;

    /** @var resource|null Set by PHP on every wrapper instance. */
    public $context;

    /** @var resource|null */
    private $handle;

    public static function override(bool $strictModes, bool $statWithoutType, bool $statThrows = false, bool $modeThrows = false, bool $mutateOnRb = false): void
    {
        self::$mutateOnRb = $mutateOnRb;
        self::$modeThrows = $modeThrows;
        self::$strictModes = $strictModes;
        self::$statWithoutType = $statWithoutType;
        self::$statThrows = $statThrows;
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    public static function restore(): void
    {
        @stream_wrapper_restore('file');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (self::$strictModes && ! in_array(str_replace(['t', 'b', '+'], '', $mode), ['r', 'w', 'a', 'x', 'c'], true)) {
            if (self::$modeThrows) {
                throw new \InvalidArgumentException('unsupported mode ' . $mode);
            }

            return false;
        }

        $handle = self::natively(static fn () => @fopen($path, $mode));

        if ($handle === false) {
            return false;
        }

        if (self::$mutateOnRb && $mode === 'rb') {
            $contents = (string) stream_get_contents($handle);
            fclose($handle);
            $handle = fopen('php://memory', 'w+b');

            if ($handle === false) {
                return false;
            }

            fwrite($handle, str_replace('final ', '', $contents));
            rewind($handle);
        }

        $this->handle = $handle;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return $this->handle === null ? false : fread($this->handle, max(1, $count));
    }

    /**
     * Declined, as PHP's include of a file through the override asks for it.
     */
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return $this->handle === null || feof($this->handle);
    }

    public function stream_close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        if (self::$statThrows) {
            throw new \RuntimeException('stream_stat() refused');
        }

        $stat = $this->handle === null ? false : fstat($this->handle);

        return $stat !== false && self::$statWithoutType ? ['size' => $stat['size']] : $stat;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        return self::natively(static fn (): array|false => @stat($path));
    }

    /**
     * $call's answer with PHP's own "file" wrapper back in place for it.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private static function natively(\Closure $call): mixed
    {
        stream_wrapper_restore('file');

        try {
            return $call();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }
}
