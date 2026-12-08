<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Contracts;

/**
 * An analyzer that keeps a record of the paths its file walk could not cover.
 *
 * A file analyzer that cannot read a directory, or is configured with a path that names
 * nothing, scans less than it was asked to and can still pass. Its result says nothing about
 * that, so a runner holding a list of analyzers needs another way to ask. This is that way:
 * test for it with instanceof after analyze() and report what it holds.
 *
 * Both records describe the latest walk. Each is reset when an outermost analyze() starts
 * and again when a walk starts, so on a reused instance neither carries a problem fixed
 * since the previous run. An outermost run skipped without walking, one that fails before
 * its walk, and one that never walks leave both empty; a run that walks and then fails or
 * is skipped keeps what that walk found (a shouldRun() that walks may skip because of it).
 * An analyze() nested inside another's run does not reset them, so one that does not walk
 * sees the outer run's records. A walk started outside analyze() -- or by a nested
 * analyze() -- resets and fills them too. A walk abandoned part-way
 * records only what it reached, and an implementation that replaces its file walk
 * (AbstractFileAnalyzer::getFilesToAnalyze()) records nothing at all. A clone starts with
 * both empty.
 *
 * So an empty pair does not prove a walk happened: an analyzer that skipped its walk, or has
 * not run yet, answers the same as one that covered every path it was given.
 */
interface RecordsPathGapsInterface
{
    /**
     * Directories the latest walk skipped because it could not read or enter them.
     *
     * Spelled like the pathnames of the files the walk yields, each once, in the order the
     * walk met them.
     *
     * @return list<string>
     */
    public function unreadablePaths(): array;

    /**
     * Configured paths the latest walk found naming nothing it could scan.
     *
     * Mostly paths that do not exist, but an absolute path naming an existing directory
     * outside the base path is listed here too, since the walk scans nothing there.
     *
     * Spelled as configured once cleaned of trailing and repeated inner separators ('ap/' is
     * listed as 'ap'; a leading '//' is kept, as it may name a network share), each once, in config order. The default scan root -- the base path itself,
     * used when no paths are configured -- is spelled '', and is listed only when the base
     * path does not exist. On a case-insensitive filesystem, case variants of one entry fold
     * together as far as the entry exists ('App/Missing' and 'app/Missing' are listed once,
     * under the first spelling), but 'gone', 'Gone' and 'GONE' are three entries. A path
     * open_basedir refuses is listed too, since it cannot be told apart from one that is
     * missing.
     *
     * A path the walk could not reach because a directory above it is unreadable is usually
     * not listed here: that directory is in unreadablePaths() instead. A blocking directory
     * the exclude patterns cover is listed in neither, and a path reached through a symlink
     * is judged by its own spelling, so one whose target sits under an unreadable directory
     * is listed here.
     *
     * @return list<string>
     */
    public function missingPaths(): array;
}
