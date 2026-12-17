<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Helper utilities for path handling.
 */
class PathHelper
{
    /**
     * Strip a base path off a file path, answering a forward-slash relative path.
     *
     * Both operands are normalised to forward slashes before comparison. That is not
     * cosmetic: AbstractFileAnalyzer::getFilesToAnalyze() joins the scan root with a
     * literal '/' while SplFileInfo::getPathname() joins with DIRECTORY_SEPARATOR, so
     * on Windows the two halves of the same path arrive spelled differently. Answering
     * forward slashes also keeps reported locations comparable with the relative globs
     * consumers write in excluded_paths ('vendor/*').
     *
     * A file that does not sit under the base path is answered unchanged, in its
     * original spelling - callers tell a hit from a miss by identity, so a miss must
     * not come back normalised.
     *
     * '.' strips only a leading './' run ('./', '././', './/'), which is how the
     * walk spells every path under it (join() drops the '.' segment from the
     * entry, never the base): setBasePath('.') used to report './app/P.php'
     * where any other base reports 'app/P.php'. A path without one, absolute or
     * relative, is answered unchanged, as '.' is also getBasePath()'s
     * last-resort fallback, where relativising an absolute path against the
     * current directory says nothing. A stripped path is normalised as any
     * other hit is. Only '/' ends the run, so a path starting '.\' is answered
     * unchanged: on POSIX that '\' is a filename byte.
     *
     * @param  string  $file  The path to relativise
     * @param  string  $basePath  The root to strip; '' means no root, and '.' strips a leading './' run only
     * @return string The path relative to $basePath, or $file unchanged
     */
    public static function relativeTo(string $file, string $basePath): string
    {
        if ($basePath === '') {
            return $file;
        }

        if ($basePath === '.') {
            $relative = (string) preg_replace('#^(?:\./+)+#', '', $file);

            return $relative === $file ? $file : str_replace('\\', '/', $relative);
        }

        $normalizedFile = str_replace('\\', '/', $file);
        $normalizedBasePath = str_replace('\\', '/', rtrim($basePath, '/\\')).'/';

        if (str_starts_with($normalizedFile, $normalizedBasePath)) {
            return substr($normalizedFile, strlen($normalizedBasePath));
        }

        return $file;
    }

    /**
     * Join a segment onto a base path, answering a forward-slash-joined path.
     *
     * The inverse of relativeTo(), and it trims the same charlist, so a base path
     * one accepts is a base path the other accepts. Before this existed, core held
     * three joins with three sets of rules: "{$basePath}/{$path}" and
     * $basePath.'/.env' in AbstractFileAnalyzer, DIRECTORY_SEPARATOR in
     * buildPath(), and rtrim($basePath, '/').'/config/' in ConfigFileHelper - none
     * of which trimmed a trailing backslash off a Windows base.
     *
     * An empty base answers the segment itself, and an empty segment answers the
     * base. That pairing is what lets getFilesToAnalyze() spell "scan the base path
     * itself" as '' instead of seeding $paths with the base and joining it on twice,
     * which produced '/app//app' and silently scanned nothing (#62).
     *
     * A segment that is exactly '.' collapses, whichever separator follows it: a
     * path of '.' or './' answers the base, leading './' and '.\' segments are
     * dropped, and inner '/./' and '\.\' segments fold away. It used to be kept,
     * and that broke two things (#84). Exclude patterns are anchored relative
     * globs, so a scan root of '/app/.' relativised to './vendor/...', which
     * 'vendor/*' does not match - setPaths(['.']) scanned vendor/, storage/ and
     * tests/ in full. And reported locations, and the fingerprints built from
     * them, changed with how the path was spelled: './app' reported './app/A.php'
     * where 'app' reported 'app/A.php'. '..' is not touched - resolving it needs
     * the filesystem, not string surgery - and neither are dot-files, dot-dirs or
     * names such as 'a.b'. With an empty base there is nothing for '.' to
     * collapse onto, so a segment of nothing but '.' answers '.' rather than ''.
     *
     * Interior '//' is left alone for the same reason relativeTo() leaves it
     * alone: only trailing separators are ours to touch.
     *
     * Only '/' is a leading separator on POSIX, where '\' is an ordinary
     * filename byte (#242): '\w' and '/\w' both name a directory called '\w'
     * under the base, and trimming the '\' joined on 'w' instead, a different
     * directory or none. With no base, the root kept is the leading '/' run.
     * On Windows '\' is a separator too, and the whole run is trimmed as before.
     *
     * An empty segment under a Windows drive or volume root answers the root
     * with its own first separator, 'C:\' for 'C:\' (#247): the 'C:' it trims
     * to is the current directory on that drive. 'C:' as typed stays 'C:'.
     *
     * @param  string  $basePath  The root to join onto; '' means no root
     * @param  string  $path  The segment to append; '' means the base path itself
     * @param  bool  $windows  Whether '\' is a separator and 'C:' a drive; tests pass it
     * @return string The joined path
     */
    public static function join(string $basePath, string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): string
    {
        $lead = strspn($path, $windows ? '/\\' : '/');
        $segment = self::withoutDotSegments(substr($path, $lead), $windows);

        // withoutDotSegments() still folds '\.' as a '.' segment on POSIX, so
        // '\./w' comes back as '/w'. That '/' must not reach the join: it gave
        // 'base//w', a second spelling of 'base/w', and with no base a path
        // rooted at '/'. On Windows the lead already took every separator.
        if (! $windows) {
            $segment = ltrim($segment, '/');
        }

        if ($basePath === '') {
            // No base means the path answers for itself, so its leading
            // separators stay: '/src' must not come back relative.
            $root = substr($path, 0, $lead);

            if ($root === '' && $segment === '' && $path !== '') {
                return '.';
            }

            return $root.$segment;
        }

        $base = rtrim($basePath, '/\\');

        // A base of nothing but separators trims away to nothing. Stay anchored at
        // the root rather than turning an absolute scan root into a relative one.
        if ($base === '') {
            return $segment === '' ? '/' : '/'.$segment;
        }

        if ($segment !== '') {
            return $base.'/'.$segment;
        }

        return $windows && self::isWindowsVolume($base) ? $base.substr($basePath, strlen($base), 1) : $base;
    }

    /**
     * Whether $trimmed, a path without its trailing separators, is what a
     * Windows drive or volume root trims to: 'C:', or 'C:' or 'Volume{GUID}'
     * after '\\?\' or '\\.\' in either separator (#247). Without a separator
     * after it, it names the drive's current directory or the device, not
     * the root. A UNC share names its root without one, so it is not one of
     * these. Ended by \z, as "\n" is a filename byte. Pure string work, with
     * no platform test: on POSIX 'C:' is an ordinary name.
     *
     * @internal
     */
    public static function isWindowsVolume(string $trimmed): bool
    {
        return preg_match('#^(?:[A-Za-z]:|[/\\\\]{2}[?.][/\\\\]+(?:[A-Za-z]:|Volume\{[0-9a-f-]+\}))\z#i', $trimmed) === 1;
    }

    /**
     * Drop every segment that is exactly '.' from a path with no leading separator.
     *
     * Leading '.' segments go with the separators after them, so '././app' and
     * '.\app' answer 'app'. An inner '.' goes with the separator before it, so
     * 'app/./Http' answers 'app/Http' and a trailing 'app/.' answers 'app'. The
     * lookahead is what keeps '..', '.env' and '.github' intact: a '.' only
     * counts as a segment when a separator or the end of the path follows it.
     *
     * On POSIX a leading '.' ended by '/' takes only the '/' run (#242): in
     * './\w' the '\' is a filename byte that starts the name. A '.' followed
     * directly by '\' still reads as a '.' segment, as '.\app' always has.
     * On Windows every separator after the '.' goes, as before.
     */
    private static function withoutDotSegments(string $path, bool $windows): string
    {
        $leading = $windows ? '#^(?:\.(?:[/\\\\]+|$))+#' : '#^(?:\.(?:/+|\\\\[/\\\\]*|$))+#';
        $path = (string) preg_replace($leading, '', $path);

        return (string) preg_replace('#[/\\\\]\.(?=[/\\\\]|$)#', '', $path);
    }
}
