<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Runs a filesystem call without letting a warning it raises reach the host's error handler.
 *
 * A stat on a path outside open_basedir is refused with a warning, and a host handler that
 * throws on warnings turns that into an exception where the caller expected a plain "can't
 * read" answer (#120, #121). '@' alone does not stop it: it only lowers error_reporting(),
 * and a handler that ignores that (one that throws for every warning) still runs. So the
 * call runs under a temporary handler that swallows every warning, and the caller's handler
 * is back in place however the call ends - an exception thrown from it included.
 *
 * @internal Not part of the public API; it may change or go away in any release.
 */
final class QuietProbe
{
    /**
     * Run $probe quietly and return its answer: for PHP's stat and open functions, false
     * when they warn.
     *
     * @template T
     *
     * @param  \Closure(): T  $probe
     * @param  list<string>|null  $warnings  Set to the message of every warning swallowed, in
     *                                       order, so a caller can tell an open_basedir refusal
     *                                       (refused()) from any other failure.
     *
     * @param-out list<string> $warnings
     *
     * @return T
     */
    public static function run(\Closure $probe, ?array &$warnings = null): mixed
    {
        $warnings = [];

        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            return $probe();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether any of $warnings is an open_basedir refusal - a path this process may not look
     * at - as opposed to a warning about the path itself, such as one too long to stat.
     *
     * @param  list<string>  $warnings  As run() collected them
     */
    public static function refused(array $warnings): bool
    {
        foreach ($warnings as $warning) {
            if (str_contains($warning, 'open_basedir restriction in effect')) {
                return true;
            }
        }

        return false;
    }
}
