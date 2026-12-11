<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Opens and reads a path only if what the open itself finds is a regular file, without ever
 * blocking on a FIFO.
 *
 * Every reader here guards with is_file() first, but that guard cannot see what the open
 * finds: it may answer from PHP's stat cache, and the path may change after it anyway. A
 * FIFO that another process swapped in since is opened by file_get_contents() or file()
 * with a blocking open, which waits for a writer forever (#178, #238). Reading through
 * here, such a path fails fast like any other path that is no regular file.
 *
 * @internal Not part of the public API; it may change or go away in any release.
 */
final class RegularFile
{
    /**
     * Open $path for reading as file_get_contents() would, except that PHP's own plain-files
     * wrapper never opens a FIFO blocking: null if it cannot be opened, or if what that
     * wrapper opens is not a regular file.
     *
     * Quietly (QuietProbe::run()): '@' alone leaves a handler that throws on every warning
     * free to throw for a path that now leads outside open_basedir (#121). An exception a
     * user-space wrapper throws from the 'rb' open reaches the caller, as it reaches the
     * caller of file_get_contents().
     *
     * A path with a wrapper's scheme (see isPlainPath()) - built-in or user-space - opens
     * with 'rb' and no file-type check, as file_get_contents() opens it. Such a wrapper may
     * still block on a FIFO it opens underneath, as it always could (compress.zlib://<fifo>,
     * or a user-space wrapper passing through to a path swapped for a FIFO behind a stale
     * stat cache entry).
     *
     * A plain path opens without blocking ('n', O_NONBLOCK: a FIFO opens at once). O_NONBLOCK
     * changes nothing for reads of a regular file. php_stream_parse_fopen_modes()
     * (main/streams/plain_wrapper.c) honours 'n' only `#if defined(O_NONBLOCK)` and
     * otherwise ignores it, so where there is no O_NONBLOCK (Windows) the mode still opens,
     * as 'rb'. Then:
     *
     * - What PHP's own wrapper opens (a 'plainfile' stream) is kept only if fstat() says it
     *   is a regular file. Its failed open is final: it never throws for a FIFO, so a native
     *   plain path never gets a blocking open (#238).
     * - What a user-space wrapper registered for "file" in place of PHP's own opens with
     *   'rbn' is refused if its fstat() reports a file type other than a regular file (a
     *   FIFO, which a pass-through override opened without blocking). A stat with no type
     *   bits, or one that fails or throws, is no answer. Otherwise it is closed and opened
     *   again with 'rb', so the wrapper sees the mode file_get_contents() gives it (a wrapper
     *   such as dg/bypass-finals hands back other content for 'rb' only).
     * - An 'rbn' open such an override refused (its stream_open() failed or threw) is made
     *   again with 'rb', as file_get_contents() makes it.
     *
     * Either 'rb' open through an override can block if the path becomes a FIFO in between,
     * as file_get_contents() through it always could: through a user-space wrapper,
     * everything here behaves as file_get_contents() did.
     *
     * @return resource|null
     */
    public static function open(string $path)
    {
        if (! self::isPlainPath($path)) {
            return self::openAsFileGetContents($path);
        }

        $handle = self::tryOpen($path, 'rbn', $warnings, $threw);

        if ($handle === false) {
            return $threw || self::refusedByUserSpaceWrapper($warnings) ? self::openAsFileGetContents($path) : null;
        }

        $type = self::fileType($handle);

        if (stream_get_meta_data($handle)['wrapper_type'] === 'plainfile') {
            if ($type === 0100000) {
                return $handle;
            }

            fclose($handle);

            return null;
        }

        fclose($handle);

        return $type === null || $type === 0 || $type === 0100000 ? self::openAsFileGetContents($path) : null;
    }

    /**
     * The contents of $path - at most $limit bytes of it, if given - or null if it cannot be
     * opened (see open()) or read. The stand-in for file_get_contents($path) and
     * file_get_contents($path, false, null, 0, $limit) that never blocks on a FIFO.
     *
     * @param  int<1, max>|null  $limit
     */
    public static function read(string $path, ?int $limit = null): ?string
    {
        $handle = self::open($path);

        if ($handle === null) {
            return null;
        }

        try {
            $contents = QuietProbe::run(static fn (): string|false => stream_get_contents($handle, $limit));
        } finally {
            fclose($handle);
        }

        return $contents !== false ? $contents : null;
    }

    /**
     * fopen($path, 'rb') quietly, as file_get_contents() opens $path, or null if it fails.
     *
     * @return resource|null
     */
    private static function openAsFileGetContents(string $path)
    {
        $handle = QuietProbe::run(static fn () => fopen($path, 'rb'));

        return $handle !== false ? $handle : null;
    }

    /**
     * fopen($path, $mode) quietly, or false if it fails - with $warnings the warnings it
     * raised, and $threw whether it threw (a user-space wrapper's stream_open() may).
     *
     * @param  list<string>|null  $warnings
     *
     * @param-out list<string> $warnings
     * @param-out bool $threw
     *
     * @return resource|false
     */
    private static function tryOpen(string $path, string $mode, ?array &$warnings, ?bool &$threw)
    {
        $threw = false;
        $warnings = [];

        try {
            $handle = QuietProbe::run(static fn () => fopen($path, $mode), $warnings);
        } catch (\Throwable) {
            $threw = true;

            return false;
        }

        return $handle;
    }

    /**
     * The file-type bits fstat() reports for $handle (0 for none), or null if it fails -
     * quietly, and also when a user-space wrapper's stream_stat() throws.
     *
     * @param  resource  $handle
     */
    private static function fileType($handle): ?int
    {
        try {
            $stat = QuietProbe::run(static fn (): array|false => fstat($handle));
        } catch (\Throwable) {
            return null;
        }

        return $stat !== false ? $stat['mode'] & 0170000 : null;
    }

    /**
     * Whether PHP opens $path with its plain-files wrapper: no scheme, file://, or a scheme
     * no wrapper is registered for. A scheme is what php_stream_locate_url_wrapper() takes
     * for one: two or more letters, digits, "+", "-" or "." at the start, then "://". It
     * looks the scheme up as written, then lower-cased - so a wrapper registered as
     * "MixCase" serves "MixCase://" but not "mixcase://" - and for a scheme it finds no
     * wrapper for, it warns and opens the whole path with the plain-files wrapper (a
     * relative "zz://fifo" is the file "fifo" in a directory "zz:"). That path is plain too,
     * and a FIFO there must not get a blocking open. "file" is matched in any case, as PHP
     * matches it.
     */
    public static function isPlainPath(string $path): bool
    {
        if (preg_match('#^([a-z0-9+.-]{2,})://#i', $path, $match) !== 1) {
            return true;
        }

        $scheme = $match[1];
        $wrappers = stream_get_wrappers();

        return strtolower($scheme) === 'file'
            || (! in_array($scheme, $wrappers, true) && ! in_array(strtolower($scheme), $wrappers, true));
    }

    /**
     * Whether $warnings, from a failed fopen(), say a user-space wrapper's stream_open()
     * refused it ('Failed to open stream: "Class::stream_open" call failed', from
     * main/streams/userspace.c), rather than PHP's own plain-files wrapper failing. With
     * html_errors on (the default outside the CLI) the message is HTML-escaped, so it is
     * decoded first; a docref_root link goes before the message, never after it.
     *
     * @param  list<string>  $warnings
     */
    private static function refusedByUserSpaceWrapper(array $warnings): bool
    {
        foreach ($warnings as $warning) {
            if (str_ends_with(html_entity_decode($warning, ENT_QUOTES | ENT_HTML401), '::stream_open" call failed')) {
                return true;
            }
        }

        return false;
    }
}
