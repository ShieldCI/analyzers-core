<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Support;

/**
 * A stream wrapper whose files pass every stat but refuse to open, the way a file swapped for
 * a link out of open_basedir between a reader's guard and its read does (#121).
 *
 * `refusing://<absolute path>` stats as the plain file at that path, so is_file(),
 * is_readable() and file_exists() say yes, and filesize()/filemtime() answer. Opening it
 * raises the open_basedir warning such a swap would and fails, after which PHP warns
 * "Failed to open stream" as it does for a refused plain file. That drives the read branch
 * behind a guard deterministically, where a real swap would need a timing race: a reader
 * cannot be paused between its guard and its read. (PHP's stat cache answers filesize() and
 * filemtime() from the guard's own stat of the same path, so only the open can be refused
 * this way - or in a real swap.)
 *
 * Call register() in setUp and unregister() in tearDown.
 */
final class RefusingStreamWrapper
{
    public const SCHEME = 'refusing';

    /** @var resource|null Set by PHP on every wrapper instance. */
    public $context;

    public static function register(): void
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public static function unregister(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public static function url(string $realPath): string
    {
        return self::SCHEME . '://' . $realPath;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        trigger_error(
            'fopen(): open_basedir restriction in effect. File(' . $path . ') is not within the allowed path(s)',
            E_USER_WARNING
        );

        return false;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        return @stat(substr($path, strlen(self::SCHEME . '://')));
    }
}
