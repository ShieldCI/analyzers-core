<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Support;

/**
 * A stream wrapper over plain files that is as strict as real user-space wrappers are.
 *
 * `strict://<absolute path>` reads the plain file at that path, with two behaviours a reader
 * must tolerate, each switched on by a static flag:
 *
 * - $strictModes: stream_open() checks the mode exactly as vfsStream 1.6's does - strip
 *   t, b and +, then require one of r, w, a, x or c - so a mode with any other letter (such
 *   as 'n') fails to open with "Illegal mode".
 * - $statWithoutType: stream_stat() answers only size, mtime and ino, with no file-type bits
 *   in mode, while url_stat() reports the real file (a regular file).
 *
 * Call register() in setUp and unregister() in tearDown.
 */
final class StrictStreamWrapper
{
    public const SCHEME = 'strict';

    public static bool $strictModes = true;

    public static bool $statWithoutType = false;

    /** @var resource|null Set by PHP on every wrapper instance. */
    public $context;

    /** @var resource|null */
    private $handle;

    public static function register(bool $strictModes = true, bool $statWithoutType = false): void
    {
        self::$strictModes = $strictModes;
        self::$statWithoutType = $statWithoutType;

        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public static function unregister(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }

        self::$strictModes = true;
        self::$statWithoutType = false;
    }

    public static function url(string $realPath): string
    {
        return self::SCHEME . '://' . $realPath;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (self::$strictModes) {
            // vfsStream 1.6 StreamWrapper::stream_open().
            $bare = str_replace(['t', 'b', '+'], '', $mode);

            if (! in_array($bare, ['r', 'w', 'a', 'x', 'c'], true)) {
                if (($options & STREAM_REPORT_ERRORS) === STREAM_REPORT_ERRORS) {
                    trigger_error('Illegal mode ' . $bare . ', use r, w, a, x  or c, flavoured with t, b and/or +', E_USER_WARNING);
                }

                return false;
            }
        }

        $handle = @fopen(self::realPath($path), $mode);

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return $this->handle === null ? false : fread($this->handle, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return $this->handle === null || feof($this->handle);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return $this->handle !== null && fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        $position = $this->handle === null ? false : ftell($this->handle);

        return $position === false ? 0 : $position;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        $stat = $this->handle === null ? false : fstat($this->handle);

        if ($stat === false || ! self::$statWithoutType) {
            return $stat;
        }

        return ['size' => $stat['size'], 'mtime' => $stat['mtime'], 'ino' => $stat['ino']];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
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
    public function url_stat(string $path, int $flags): array|false
    {
        $realPath = self::realPath($path);

        return file_exists($realPath) ? stat($realPath) : false;
    }

    private static function realPath(string $url): string
    {
        // After the scheme, however it is spelled or registered (also under another name).
        return substr($url, (int) strpos($url, '://') + 3);
    }
}
