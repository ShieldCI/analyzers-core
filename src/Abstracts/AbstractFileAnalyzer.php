<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Abstracts;

use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ShieldCI\AnalyzersCore\Contracts\RecordsPathGapsInterface;
use ShieldCI\AnalyzersCore\Support\PathHelper;
use ShieldCI\AnalyzersCore\Support\QuietProbe;
use ShieldCI\AnalyzersCore\Support\RegularFile;
use SplFileInfo;

/**
 * Base class for analyzers that scan files.
 * Provides file filtering and iteration utilities.
 */
abstract class AbstractFileAnalyzer extends AbstractAnalyzer implements RecordsPathGapsInterface
{
    /**
     * The ASCII characters a canonical singleton normalises to, each mapped
     * to that singleton: KELVIN SIGN, GREEK QUESTION MARK and GREEK VARIA
     * (#114). Unicode never changes a decomposition once published, and
     * canonicalSources() is checked against this in the tests.
     */
    private const ASCII_SINGLETONS = ['K' => "\u{212A}", ';' => "\u{037E}", '`' => "\u{1FEF}"];

    /**
     * The blocks holding every code point that NFC does not keep as it is
     * (canonical singletons and composition exclusions), as [first, last].
     * Scanned once per process by canonicalSources(); a test scans every
     * code point to keep this complete.
     */
    private const CANONICAL_SOURCE_BLOCKS = [[0x0340, 0x0FFF], [0x1F00, 0x2FFF], [0xF900, 0xFB4F], [0x1D100, 0x1D1FF], [0x2F800, 0x2FA1F]];

    /**
     * A character class holding the first character of every key of
     * canonicalSources() that is its own NFD: a name without one holds no
     * such key, so canonicalAlternative() never builds the table for it
     * ('привет', NFC 'café' on ext4, '2024–25', '€', '…', '’').
     *
     * It lists those first characters and nothing more (#156), but for the
     * CJK ideographs: it took whole blocks before - U+2000-2AFF, where the
     * keys begin only with U+2002, U+2003 and U+2ADD, and U+3000-303F, which
     * has only U+3008-3009 - so a name with an EN DASH or a curly quote
     * built the 1,020-key table once per process for nothing. A key that
     * is not its own NFD (U+00C5, the precomposed Greek accented letters)
     * is left out: canonicalAlternative() is asked only for a name in both
     * normal forms, which holds no character NFD decomposes, and so no such
     * key.
     *
     * The ideographs, U+3400-9FFF and U+20000-2FFFF, stay whole on purpose:
     * their keys are about 900 code points scattered in over 860 runs, the
     * targets of the CJK compatibility ideographs, so listing them would
     * make a pattern of some ten kilobytes for little - a CJK name holding
     * an ideograph, which nearly every one does, builds the table at most
     * once per process. A test checks the class against the table both
     * ways: every key matches it, and outside the two ideograph ranges no
     * other code point does.
     */
    private const CANONICAL_TARGET_CHARS = '/[K;`\x{00B4}\x{00B7}\x{02B9}\x{0300}-\x{0301}\x{0308}\x{0313}\x{03A9}\x{03B9}\x{05D0}-\x{05D6}\x{05D8}-\x{05DC}\x{05DE}\x{05E0}-\x{05E1}\x{05E3}-\x{05E4}\x{05E6}-\x{05EA}\x{05F2}\x{0915}-\x{0917}\x{091C}\x{0921}-\x{0922}\x{092B}\x{092F}\x{09A1}-\x{09A2}\x{09AF}\x{0A16}-\x{0A17}\x{0A1C}\x{0A2B}\x{0A32}\x{0A38}\x{0B21}-\x{0B22}\x{0F40}\x{0F42}\x{0F4C}\x{0F51}\x{0F56}\x{0F5B}\x{0F71}\x{0F90}\x{0F92}\x{0F9C}\x{0FA1}\x{0FA6}\x{0FAB}\x{0FB2}-\x{0FB3}\x{2002}-\x{2003}\x{2ADD}\x{3008}-\x{3009}\x{3400}-\x{9FFF}\x{1D157}-\x{1D158}\x{1D1B9}-\x{1D1BA}\x{20000}-\x{2FFFF}]/u';

    /**
     * The BMP blocks whose code points HFS+ never decomposes, as [first,
     * last], by its specification (U+2F800-2FAFF, the third, lies above the
     * BMP, all of which HFS+ leaves alone). See hfsForm() (#114).
     */
    private const HFS_KEPT_BLOCKS = [[0x2000, 0x2FFF], [0xF900, 0xFAFF]];

    /**
     * Capitals of Unicode 2.1 or earlier whose lowercase HFS+'s case table
     * (Technical Note TN1150) leaves out, so case-insensitive HFS+ keeps
     * each apart from its lowercase: 'U+04D8 .php' and its hard link
     * 'U+04D9 .php' were two names on an HFS+ image (link() succeeded for
     * both), and so were U+01A6/U+0280, U+04D4/U+04D5, U+04E0/U+04E1 and
     * U+04E8/U+04E9 (#194). U+04DA and U+04EA, whose lowercases HFS+ also
     * keeps apart, decompose onto U+04D8 and U+04E8 in hfsForm(), so they
     * need no entry. caseForm() never lowercases these. Grouping every
     * BMP code point by caseForm() and linking every name of each group on
     * an HFS+ image found no other pair HFS+ keeps apart.
     */
    private const HFS_CASE_KEPT = [0x01A6, 0x04D4, 0x04D8, 0x04E0, 0x04E8];

    /**
     * The most of .env envFileAppEnv() reads looking for APP_ENV: 64 KiB,
     * far beyond any real .env, so a .env linked to an endless stream
     * (/dev/zero) or grown huge cannot exhaust memory_limit - a fatal no
     * handler can turn into a result (#119). An APP_ENV past it, or on a
     * line it cuts in two, goes unread and the file is no answer; a line
     * that ends exactly at it is whole and is read. envFileAppEnv() reads
     * one byte more to tell the two apart.
     */
    private const ENV_FILE_READ_LIMIT = 65536;

    /**
     * The bytes a .env variable name is made of, as phpdotenv's isValidName()
     * and Resolver read them (#174). phpdotenv also takes Unicode letters in
     * a name, but such a name is neither APP_ENV nor one a ${NAME} reference
     * can reach, so an entry named so is skipped here.
     */
    private const DOTENV_NAME_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.';

    /**
     * What phpdotenv trims from around a .env name and value: PHP's trim()
     * default, which leaves out "\f" (#174).
     */
    private const DOTENV_TRIMMED = " \n\r\t\0\x0B";

    /**
     * The bytes phpdotenv takes for whitespace: what PCRE's \s matches with
     * its default tables. Spelled out, not ctype_space(), which follows
     * LC_CTYPE: under a UTF-8 locale it takes 0xA0 for a space, the second
     * byte of 'Р' (D0 A0) and of many other characters, and so ended an
     * unquoted value in the middle of one (#174).
     */
    private const DOTENV_WHITESPACE = " \t\n\v\f\r";

    /**
     * The escapes a double-quoted .env value takes besides \", \\ and \$;
     * any other makes phpdotenv reject the entry (#174).
     */
    private const DOTENV_ESCAPES = ['f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v"];

    /**
     * canonicalSources(), once built.
     *
     * @var array<string, string>|null
     */
    private static ?array $canonicalSources = null;

    /**
     * Base path for analysis.
     */
    protected string $basePath = '';

    /**
     * Paths to analyze.
     *
     * @var array<string>
     */
    protected array $paths = [];

    /**
     * Patterns to exclude.
     *
     * @var array<string>
     */
    protected array $excludePatterns = [];

    /**
     * Pre-compiled regex patterns built from $excludePatterns.
     * Populated by setExcludePatterns() to avoid per-file glob→regex compilation.
     *
     * @var array<string>
     */
    private array $compiledExcludePatterns = [];

    /**
     * The patterns $compiledExcludePatterns was built from, which the walk
     * respells (#113). Not $excludePatterns: a subclass that writes that
     * property directly gets none of its patterns compiled, and respelling
     * them would honour a miscased one while the correctly cased one stayed
     * ignored.
     *
     * @var array<string>
     */
    private array $compiledExcludeSources = [];

    /**
     * Directories the latest walk skipped because they could not be opened.
     *
     * @var list<string>
     */
    private array $unreadablePaths = [];

    /**
     * pathKey() of each recorded unreadable directory, so one spelled two ways
     * on Windows is recorded once.
     *
     * @var array<string, true>
     */
    private array $unreadableKeys = [];

    /**
     * Configured entries the latest walk found naming nothing.
     *
     * @var list<string>
     */
    private array $missingPaths = [];

    /**
     * Directory listings segmentSpelling() has read while the walk respells
     * its roots and excludes, keyed by the directory with a trailing '/', so
     * entries sharing a parent list it once (#104). Only directories holding
     * a name the volume may fold are listed (probedSpelling(), #114). An
     * unlistable directory is kept as []. Released as soon as every root
     * and exclude is spelled: AnalyzerManager
     * caches analyzer instances, and a listing kept past that is a whole
     * directory held for the life of the process.
     *
     * @var array<string, list<string>>
     */
    private array $listings = [];

    /**
     * For each directory segmentSpelling() found unlistable, or
     * probedSpelling() did not list, the spellings the walk reached each
     * file in it under, keyed by the directory with a trailing '/' and then
     * by lstat() dev and inode (#112, #114). Released with $listings, for
     * the same reason.
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $unlistedSpellings = [];

    /**
     * Whether an entry took over the spelling an earlier entry recorded in
     * $unlistedSpellings (unlistedSpelling(), #128), so the earlier entries
     * must be spelled again. Only resolveRoots() reads and resets it.
     */
    private bool $unlistedRespelled = false;

    /**
     * NFC forms of the non-ASCII names in each listing listedSpelling() got
     * as far as normalising (normalForms()), keyed like $listings, so one
     * directory is normalised once per walk however many segments are
     * matched in it (#113). Released with $listings, for the same reason;
     * what outlives the walk is kept in $keptForms instead (#197).
     *
     * Under the same key with a NUL byte after the '/', the caseless forms
     * of those names, for a listing listedSpelling() got as far as case
     * folding (caselessForms(), #153), so a directory is folded once per
     * walk too. No directory's key ends in a NUL byte, and keeping them
     * here has them released, and swapped in by sameName(), with the NFC
     * forms they are made from.
     *
     * @var array<string, array<string, string>>
     */
    private array $normalForms = [];

    /**
     * For each scan root the latest walk respelled (#104), the spellings its
     * entries were typed in, so an exclude written in that spelling still
     * applies (typedSpellings()). It outlives the walk, because subclasses
     * collect the walk and filter it afterwards, but not a reconfiguration:
     * setPaths() and setBasePath() clear it, since it describes roots
     * derived from both.
     *
     * @var array<string, array<string, true>>
     */
    private array $typedRoots = [];

    /**
     * Each exclude pattern respelled to its on-disk names
     * (#113), or written through another spelling of the base rewritten
     * under the base as stored (patternUnderBase(), #132), compiled like
     * $compiledExcludePatterns and matched beside them, so 'App/Http/*'
     * still applies when the entry is typed 'app'.
     * Only a pattern whose new reading differs is kept, so the common case
     * adds no per-file work. Computed by excludeReadings() - by each walk,
     * or by isExcludedPath() on the first judgement since a setter when no
     * walk has run - and cleared by setBasePath(), setPaths() and
     * setExcludePatterns().
     *
     * @var list<string>
     */
    private array $respelledExcludePatterns = [];

    /**
     * Each exclude pattern with a leading '/' read
     * project-relative (projectRelativePattern(), #131), respelled
     * (onDiskPattern()) and compiled bare: '/app/Http/*' as 'app/Http/*'.
     * Matched against the relative path only, never the pathname, so under
     * the relative base 'p' it does not also cover the pathname
     * 'p/app/Http/...' of '<base>/app/Http' one level up, nor, written
     * under the base, the relative path of '<base>/p/app/Http/...' one
     * level down; and it applies on Windows, whose pathnames the iterator
     * separates with '\'. Also what lies below the literal directory a
     * relative pattern ending in '/' names (addPathReadings(), #184),
     * matched against the relative path only for the same reason: under
     * the relative base 'p', 'p/' names '<base>/p', not every pathname
     * 'p/...' under the base. Matched against the relative path
     * excludeRelativePath() answers, outside the base or not, as before
     * #185, and against the path's spelling under the base
     * (baseRelativePath()), so '<cwd>/proj/app/Http/H.php' under the base
     * 'proj' is covered by '/app/Http/*' as the walk's 'proj/app/Http/H.php'
     * is (#246). Computed and cleared with $respelledExcludePatterns.
     *
     * @var list<string>
     */
    private array $projectRelativeExcludePatterns = [];

    /**
     * The bare reading of each pattern with a leading '/' that resolves to
     * somewhere under the base (resolvedPatternReadings(), #185, #186,
     * #187), respelled and compiled like $projectRelativeExcludePatterns:
     * '<T>/httplink/*' through a link to '<base>/app/Http' as 'app/Http/*'.
     * Kept apart from those because it is matched only against a path's
     * spelling under the base (baseRelativePath()): each names something
     * below the base, and '*', the base itself read bare, would otherwise
     * cover every path anywhere. Kept apart, the #131 readings match
     * exactly what they matched before, so these only add exclusions.
     * Computed and cleared with $respelledExcludePatterns.
     *
     * @var list<string>
     */
    private array $resolvedExcludePatterns = [];

    /**
     * Under a relative base, each compiled exclude pattern with a leading
     * '/' and a literal prefix (literalPrefix()) of at least one segment,
     * as written: '<T>/*' and '<T>/pr?j/app/Http/*' under the base 'proj'
     * (#245). Matched only against a path's spelling under the base
     * (baseRelativePath()) joined onto the base resolved ($realBase): the
     * pathname the walk gets under an absolute base spelled as the base's
     * real path, which such a pattern matches as written there, so the
     * answer is always that base's. Its other readings need its literal
     * prefix to spell the whole base, so one stopping above the base, or
     * with a wildcard before or among the base's segments, excluded
     * nothing under a relative base. Beside it, one whose literal prefix
     * leads through a link to a directory above the base (a symlinked
     * working directory) is also kept with that prefix resolved
     * (patternThroughLinkAboveBase(), #303). Nothing else of a pattern is
     * resolved: a '..' in it, or a link in the base or in the working
     * directory ('<base>/up/*' through 'up' to the base's parent), meets no
     * real path, as it meets none of that base's pathnames. A pattern with
     * no literal segment ('/*', '/*' + '/app/*') is left out, as under the
     * base '.' '/*' covers nothing; so is every relative pattern, which
     * never met the working directory's segments under a relative base and
     * still does not. Computed with $resolvedExcludePatterns, so it follows
     * the working directory, and empty under an absolute base, whose
     * pathnames the patterns as written already meet.
     *
     * @var list<string>
     */
    private array $absoluteSpellingExcludePatterns = [];

    /**
     * The base resolved by realpath(), where it is relative and resolves
     * to a path starting with '/', that $absoluteSpellingExcludePatterns is
     * matched against (#245); null otherwise. Computed with them.
     */
    private ?string $realBase = null;

    /**
     * A folded reading of each exclude reading above that has a whole
     * lettered segment with no wildcard after its first '*' or '?' (#133),
     * or, with ext-intl, such a non-ASCII segment (#189) (foldedPattern()),
     * as [the case-insensitive regex or null, the
     * normal reading or null, the pattern's segments,
     * what it is matched against as the reading it came from is: 'path'
     * for the pattern as written or respelled (the pathname and its
     * relative spellings), 'relative' for a #131 reading (the relative
     * path only), 'base' for a reading under the base (the spelling under
     * the base only)]. A segment after a wildcard names no one directory,
     * so it cannot be respelled up front as the literal prefix is; it is
     * folded per file instead, and only on a near miss
     * (matchesExcludePattern()). 'vendor/*', 'tests/*', '*Test.php' and
     * every other pattern with no such segment get none, so they add no
     * per-file work. Computed and cleared with $respelledExcludePatterns.
     *
     * @var list<array{string|null, array{string, bool, list<list<string>>, list<list<string>>, string}|null, list<array{string, string|null, string|null, int|null}>, 'path'|'relative'|'base'}>
     */
    private array $foldedExcludePatterns = [];

    /**
     * The first non-ASCII byte of every case variant (caseVariantNeedles(),
     * #281) of a folding literal in $foldedExcludePatterns, each once: a
     * path holding none of them holds no variant, and is searched for none
     * (matchesExcludePattern()). Added to by foldReading(), cleared by
     * excludeReadings(); one left over from a reading since dropped only
     * costs a search.
     */
    private string $variantLeads = '';

    /**
     * For each directory below the base a folded exclude probed (sameName(),
     * #133), keyed by it with a trailing '/' and then by '<as typed in the
     * pattern>/<as in the path>', whether the two are one on-disk name, so
     * a name is probed once however many files lie under it. Cleared with
     * $respelledExcludePatterns: by every setter that clears it and by each
     * walk.
     *
     * @var array<string, array<string, bool>>
     */
    private array $foldedNames = [];

    /**
     * For a folded exclude whose last segment is nothing but '*', keyed by
     * its regex, what it is matched against, the pathname's directory and
     * the subject's, whether it covers the subjects below that directory
     * (matchesExcludePattern(), #190): such a pattern matches 'D/B' exactly
     * where the rest of it matches a part of 'D' ending at a '/' or at its
     * end, whatever the file name 'B' is (but for a newline in it, which
     * '*' does not read), so the files of one directory are confirmed or
     * refused once, not searched each. Kept to 4096 directories, emptied
     * when full, and cleared with $foldedNames, whose probes it rests on,
     * and whenever the readings are made again.
     *
     * @var array<string, bool>
     */
    private array $foldedVerdicts = [];

    /**
     * The directory listings, and their NFC forms, sameName() read for a
     * hard-linked name (#133), kept like $foldedNames rather than released
     * with the fence: fenced() runs once per near miss, so without them a
     * directory of hard-linked near misses was listed once per file, a
     * whole directory each time. Only directories holding such a name are
     * kept, and only until a setter or the next walk.
     *
     * @var array<string, list<string>>
     */
    private array $foldListings = [];

    /**
     * @var array<string, array<string, string>>
     */
    private array $foldNormalForms = [];

    /**
     * For each directory volumeFoldsCase() searched for a lettered
     * directory entry, keyed like $listings, what that entry said about
     * case folding, or null where it holds none (#280), so a directory of
     * thousands of names is searched once, not once per spelling asked
     * about. Cleared with $foldListings: by every setter that clears it
     * and by each walk.
     *
     * @var array<string, bool|null>
     */
    private array $entryFolds = [];

    /**
     * At most this many lettered names of one directory are lstat()'d in
     * search of a lettered directory entry (directoryEntryFolds(), #280).
     */
    private const ENTRY_PROBES = 64;

    /**
     * At most this many names of a directory the walk did not list are
     * read in that search (firstNames(), #280).
     */
    private const ENTRY_READS = 1024;

    /**
     * At most this many directories are kept in $keptForms (#197).
     */
    private const KEPT_FORMS = 8;

    /**
     * For each directory whose listing listedSpelling() got as far as
     * normalising, the names in that listing that hold a non-ASCII byte,
     * their NFC forms (normalForms()) and, once it got as far as case
     * folding, their caseless forms (caselessForms()), keyed like
     * $listings (#197). Unlike $normalForms these outlive the walk, and a
     * later walk takes them over only while the directory lists exactly
     * the same non-ASCII names; otherwise they are made again from the
     * fresh listing. Both forms depend on nothing but those names (an
     * ASCII name has no form), so a directory of 20,000 non-ASCII names is
     * not normalised and folded again on every walk, which cost more than
     * listing it, and an entry is as large as its forms, not as the
     * directory: one with no non-ASCII name keeps no entry at all.
     *
     * The one exception to releasing what a walk listed ($listings): a
     * directory's forms are worth keeping past the walk, its listing is
     * not, since it is read afresh to validate them anyway. Kept once
     * for the process rather than per instance, because AnalyzerManager
     * caches every analyzer instance, and one copy each of about 5.6 MB
     * for a directory of 20,000 names multiplied by them; analyzers
     * sharing excludes share the forms too. Nothing in an entry depends
     * on the instance, the base path or a setter, only on the names it is
     * checked against, so neither a setter nor a clone needs to drop it.
     * Bounded at KEPT_FORMS directories, the least recently used evicted
     * first, so directories that come and go cannot grow it.
     *
     * @var array<string, array{names: list<string>, forms: array<string, string>, folds?: array<string, string>}>
     */
    private static array $keptForms = [];

    /**
     * caseVariantNeedles() for each folding literal it was asked about
     * (#281), a pure function of the literal, so kept for the process.
     * Dropped once it holds 4096 literals.
     *
     * @var array<string, list<string>>
     */
    private static array $caseVariantNeedles = [];

    /**
     * Whether $respelledExcludePatterns, $projectRelativeExcludePatterns
     * and $resolvedExcludePatterns hold the readings of the current configuration (excludeReadings()).
     * Every setter that clears them clears this too, so isExcludedPath()
     * computes them once, lazily, for a consumer that judges files with no
     * walk, and never per file.
     */
    private bool $excludeReadingsComputed = false;

    /**
     * A relative base made absolute against the working directory, as the
     * readings were computed against it (excludeReadings()), lexically
     * (PathHelper::join()): '<cwd>/proj' for 'proj', '<cwd>' for '.'. Null
     * for an absolute base, or where the working directory cannot be read.
     * baseRelativePath() places an absolute path under a relative base by
     * it, as the walk's spelling of that path is placed (#185 review).
     * Recomputed with the readings, so it never outlives them.
     */
    private ?string $absoluteBase = null;

    /**
     * The base, made absolute against the working directory where it is
     * relative (absoluteBaseOf()), that $resolvedExcludePatterns,
     * $absoluteBase and their folded readings were computed for
     * (resolvedReadings()). A relative base, or the working directory a
     * base never set falls back to, names another directory once the
     * process changes directory, and so do the readings resolved under
     * it: ensureExcludeReadings() computes those again then, and only
     * those. Null where the working directory cannot be read.
     */
    private ?string $resolvedBase = null;

    /**
     * Set the base path.
     *
     * Trims the same charlist as PathHelper, so a Windows base_path() handed in
     * as 'C:\app\' is stored the way every consumer expects to find it. This
     * used to rtrim '/' alone: relativisation still worked, because
     * PathHelper::relativeTo() trims both ends itself, but every path built by
     * concatenating onto the stored value double-separated.
     *
     * A filesystem root stays a root (#237): trimmed, '/' was stored as '',
     * which reads as no base path at all, so getBasePath() answered
     * base_path() or the working directory, and 'C:\' as 'C:', which on
     * Windows is the current directory on drive C. A base of nothing but
     * '/' ('/', '//') is stored as '/', the root PathHelper::join() already
     * anchors such a base at. On POSIX that is the only root: '\' is a
     * filename byte there (#235), so '\' and '/\' are trimmed to '' as
     * before, and so is a drive letter, which names no root ('C:\' is
     * 'C:'). On Windows, where both separate, a base of nothing but '/' and
     * '\' is stored as '/' too: '//' and '\\' open a UNC name, which needs
     * a server and a share after them, so neither alone is one, and '/' is
     * what both trimmed towards. There a drive letter followed by
     * separators keeps the first of them ('C:\', 'C:/'), and so does a drive
     * or volume behind an extended-length or device prefix ('\\?\C:\',
     * '\\?\Volume{...}\', #247), which trimmed names the device
     * (PathHelper::isWindowsVolume()). Only the root is
     * kept: every other base is trimmed as before, 'C:' with nothing after
     * it included, which is drive-relative as typed. Every consumer trims
     * the base again and appends '/' (PathHelper::join(), relativeTo(),
     * onDiskSpelling(), onDiskPattern()), so a root base joins to '/app'
     * and 'C:/app', never '//app'; where one of them reads the trimmed
     * root as a directory of its own, rootedDirectory() puts the root back.
     */
    public function setBasePath(string $path): static
    {
        $this->basePath = self::trimmedBasePath($path);
        $this->typedRoots = [];
        $this->respelledExcludePatterns = [];
        $this->projectRelativeExcludePatterns = [];
        $this->resolvedExcludePatterns = [];
        $this->absoluteSpellingExcludePatterns = [];
        $this->foldedExcludePatterns = [];
        $this->foldedNames = [];
        $this->foldedVerdicts = [];
        $this->foldListings = [];
        $this->foldNormalForms = [];
        $this->entryFolds = [];
        $this->excludeReadingsComputed = false;

        return $this;
    }

    /**
     * $path with its trailing separators trimmed, unless that would leave
     * less than a filesystem root: setBasePath() says which roots are kept
     * and how (#237). Pure string work.
     */
    private static function trimmedBasePath(string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): string
    {
        $trimmed = rtrim($path, '/\\');

        if ($trimmed === $path) {
            return $path;
        }

        if ($trimmed === '') {
            return $windows || strspn($path, '/') === strlen($path) ? '/' : '';
        }

        return $windows && PathHelper::isWindowsVolume($trimmed) ? $trimmed.$path[strlen($trimmed)] : $trimmed;
    }

    /**
     * Whether $dir, a directory probedSpelling() reached a segment in,
     * cannot be listed (0111, #112). A root base is trimmed to '' or 'C:',
     * so it is asked as rootedDirectory() spells it (#237): read as a
     * path, either is a current directory, and is_readable('') is false.
     */
    private static function unreadableDirectory(string $dir): bool
    {
        return ! @is_readable(self::rootedDirectory($dir));
    }

    /**
     * $dir, a directory onDiskSpelling(), onDiskPattern() or foldsOnDisk()
     * built from a base trimmed of its trailing separators, as a path that
     * names it on its own: a root base trims to '' ('/') or to a bare
     * drive or volume ('C:\', '\\?\C:\'), and each of those, read as a path,
     * is a current directory - the process's, or the one on drive C (#237) -
     * or a device (#247). Appending '/' to them, as every path built below
     * them does, names the root again. A bare drive or volume can only come
     * from a Windows base, and on POSIX 'C:/' names the same directory 'C:'
     * does, so this needs no platform test. Pure string work.
     */
    private static function rootedDirectory(string $dir): string
    {
        return $dir === '' || PathHelper::isWindowsVolume($dir) ? $dir.'/' : $dir;
    }

    /**
     * Set paths to analyze.
     *
     * @param array<string> $paths
     */
    public function setPaths(array $paths): static
    {
        $this->paths = $paths;
        $this->typedRoots = [];
        $this->respelledExcludePatterns = [];
        $this->projectRelativeExcludePatterns = [];
        $this->resolvedExcludePatterns = [];
        $this->absoluteSpellingExcludePatterns = [];
        $this->foldedExcludePatterns = [];
        $this->foldedNames = [];
        $this->foldedVerdicts = [];
        $this->foldListings = [];
        $this->foldNormalForms = [];
        $this->entryFolds = [];
        $this->excludeReadingsComputed = false;

        return $this;
    }

    /**
     * Set exclude patterns.
     *
     * Each pattern is compiled as written and, where it holds a '.'
     * segment or a run of '/', without it too (excludeSpellings(), #172,
     * #183), so './routes/*' also reads as 'routes/*' and 'app//Http/*' as
     * 'app/Http/*', as the entries './routes' and 'app//Http' read as
     * 'routes' and 'app/Http'; and, where it ends in '/' or '/.' after a
     * literal directory, as what lies below that directory too
     * (directorySpelling(), #184), so 'app/Http/' also reads as
     * 'app/Http/*'. $excludePatterns keeps them as written.
     *
     * @param array<string> $patterns
     */
    public function setExcludePatterns(array $patterns): static
    {
        $sources = array_merge(...array_map(self::excludeSpellings(...), array_values($patterns)));
        $this->excludePatterns = $patterns;
        $this->compiledExcludePatterns = array_map(self::compileExcludePattern(...), $sources);
        $this->compiledExcludeSources = $sources;
        $this->respelledExcludePatterns = [];
        $this->projectRelativeExcludePatterns = [];
        $this->resolvedExcludePatterns = [];
        $this->absoluteSpellingExcludePatterns = [];
        $this->foldedExcludePatterns = [];
        $this->foldedNames = [];
        $this->foldedVerdicts = [];
        $this->foldListings = [];
        $this->foldNormalForms = [];
        $this->entryFolds = [];
        $this->excludeReadingsComputed = false;

        return $this;
    }

    /**
     * $pattern as written, then without its '.' segments
     * (patternWithoutDotSegments(), #172), then each of those with its runs
     * of '/' folded to one (#183), each kept once: the spellings an exclude
     * is matched in, by the walk and by matchesPattern() alike. The walk
     * never yields a doubled '/' below the base - every entry is folded
     * first (normaliseEntry(), #97) - so 'app//Http/*', '<base>//app/*' and
     * '<link>//app/*' matched nothing; folding after the '.' segments go
     * also reads 'app/.//Http/*' and 'app//./Http/*' as 'app/Http/*'. The
     * written ones stay, because a base stored with a '.' segment ('.',
     * './proj', '/srv/p/.') or a doubled '/' ('/srv//proj') keeps it in every
     * pathname, and only a pattern spelled that way matches those. Unlike
     * normaliseEntry(), a leading '//' folds too. That function keeps the
     * pair because an entry is opened, and '//server/share' is a UNC root
     * on Windows; a pattern is only matched, and since it is still tried as
     * written, a UNC pathname still matches it, so the folded spelling can
     * only add a match, never lose one. Only '/' folds: in a glob on
     * POSIX '\' is a filename byte, as patternWithoutDotSegments() explains.
     *
     * A pattern ending in '/' or '/.' also has a reading as what lies
     * below the directory it names (directorySpelling(), #184), but it is
     * not one of these spellings: it needs the base, to be matched against
     * the relative path only and to name nothing where the directory is
     * the base or above it, so addPathReadings() and matchesPattern() make
     * it. Pure string work.
     *
     * @return list<string>
     */
    private static function excludeSpellings(string $pattern): array
    {
        $plain = self::patternWithoutDotSegments($pattern);

        return array_values(array_unique([
            $pattern,
            $plain,
            (string) preg_replace('#/{2,}#', '/', $pattern),
            (string) preg_replace('#/{2,}#', '/', $plain),
        ]));
    }

    /**
     * The directory $spelling names when it ends in '/' or '/.' (#184),
     * without them, or null when it does not end so or names no one
     * directory below the base. 'app/Http/', 'app/Http//' and 'app/Http/.'
     * name 'app/Http'. Only a literal directory gets one: one holding '*'
     * or '?' ('*' + '/', 'app/H*' + '/', '<T>/pro?/') names no one
     * directory, and read as its contents it covered the base itself
     * ('<base>/R.php' under '/*' + '/', every file under the base '.'), so
     * it excludes nothing, as it always did. Nor does one whose every
     * segment is empty, '.' or '..' ('/', '//', '/.', './', '../',
     * '../../'): it names the base or a directory above it, and read as
     * its contents it would cover every file, where './' and '/' have
     * always covered none. 'app\' ends in a filename byte on POSIX, not a
     * separator, and gets none either. Pure string work.
     */
    private static function directorySpelling(string $spelling): ?string
    {
        $directory = (string) preg_replace('#(?:/+\.?)+\z#', '', $spelling);

        return $directory !== $spelling && strpbrk($directory, '*?') === false && array_diff(explode('/', $directory), ['', '.', '..']) !== [] ? $directory : null;
    }

    /**
     * Whether $directory, an absolute directory an exclude names, is
     * spelled as $basePath or a directory above it, by the string alone:
     * both read without their '.' segments and with their runs of '/'
     * folded, a trailing '/.' included, so '<base>/.', '<base>//' and
     * '<T>/./' count. Read as its
     * contents it would cover every file under the base, where './', '/'
     * and '../' have always excluded nothing (#184). Pure string work.
     */
    private static function namesTheBaseOrAbove(string $directory, string $basePath): bool
    {
        $normalise = static fn (string $path): string => rtrim((string) preg_replace('#/{2,}#', '/', self::patternWithoutDotSegments($path.'/')), '/');
        $directory = $normalise($directory);

        return str_starts_with($normalise($basePath).'/', $directory.'/');
    }

    /**
     * Whether $directory is, on disk, the base or a directory above it: a
     * link to the base, or another spelling of it, that namesTheBaseOrAbove()
     * cannot tell from the string. The base's real path and each of its
     * parents is compared with $directory's, by string and by device and
     * inode (sameDirectory()). A missing $directory, or one holding a NUL
     * byte, for which realpath() throws (#105), is neither. Only under
     * fenced(), once per exclude pattern per configuration or walk.
     */
    private static function reachesTheBaseOrAbove(string $directory, string $basePath): bool
    {
        if (str_contains($directory.$basePath, "\0")) {
            return false;
        }

        $real = @realpath($directory);
        $dir = @realpath($basePath === '' ? '.' : $basePath);

        while ($real !== false && $dir !== false) {
            if ($dir === $real || self::sameDirectory($dir, $real)) {
                return true;
            }

            $parent = dirname($dir);
            $dir = $parent === $dir ? false : $parent;
        }

        return false;
    }

    /**
     * $pattern with its leading and inner '.' segments dropped (#172). The
     * walk never yields an entry's part of a pathname holding one - every
     * entry is cleaned first (normaliseEntry(), #84) - so './routes/*',
     * 'app/./Http/*' and the '/./' of an absolute pattern matched nothing
     * below the base. Leading '.' segments go with the '/' after them,
     * inner ones with the '/' before them, the way PathHelper drops them
     * from an entry. A '.' segment counts only with a '/' after it, so a
     * trailing '/.' is kept: it names a directory, and dropped, a wildcard
     * before it read as every file and 'app/P.php/.' as the file itself;
     * directorySpelling() reads it, after a literal directory, as what
     * lies below that directory instead, 'app/Http/.' as 'app/Http/*'
     * (#184). A lone '.' is kept
     * for the same reason, and so is a '.' followed by a newline, which is a
     * name. '..', '.env' and '.*' are not '.' segments and are kept. Only '/' separates:
     * in a glob on POSIX '\' is a filename byte, and the relative paths
     * patterns are matched against use '/' on every platform. Pure string
     * work, so it needs no walk; wildcards are kept as written.
     */
    private static function patternWithoutDotSegments(string $pattern): string
    {
        $pattern = (string) preg_replace('#^(?:\./+)+#', '', $pattern);

        return (string) preg_replace('#/\.(?=/)#', '', $pattern);
    }

    /**
     * The anchored regex an exclude pattern is matched by: '*' any run of
     * characters but a newline, '/' included, '?' one character but a
     * newline, everything else literal (globBody()).
     */
    private static function compileExcludePattern(string $pattern): string
    {
        return '#^'.self::globBody(self::globUnits($pattern)).'$#';
    }

    /**
     * $text as the units globBody() compiles: each '*' as null, each '?'
     * as '.', and each run of anything else quoted.
     *
     * @return list<array{string, bool}|null>
     */
    private static function globUnits(string $text): array
    {
        $units = [];

        foreach (preg_split('/([*?])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $units[] = match ($part) {
                '*' => null,
                '?' => ['.', true],
                default => [preg_quote($part, '#'), true],
            };
        }

        return $units;
    }

    /**
     * The regex body of a glob given as $units (globUnits()): null for a
     * '*', which reads any run of characters but a newline, as '.*' does,
     * and [regex, bindable] for anything else. Every glob regex is built
     * here, so none backtracks catastrophically (#249, #273).
     *
     * A run of '*' means what one does, and is read as one: a run of '.*'
     * backtracked through every way of sharing the text among them, and
     * ten of them hit PCRE's backtrack limit on one path. Then each piece
     * between two '*' is bound to the earliest place it matches after the
     * piece before, in an atomic group never re-entered: 'A*B*C*Z'
     * compiles to 'A(?>.*?B)(?>.*?C).*Z', so a match costs about the
     * subject's length times the pattern's, where greedy '.*'s tried every
     * placement of every piece and returned false at the limit. Only the
     * last piece is left to backtrack, so it lines up with the end.
     *
     * Where the glob matches, it matches with each such piece at its
     * earliest place too. A piece of fixed width (literals and '?', ASCII
     * case folded or not) placed earlier ends earlier, leaving more text
     * to what follows; the '.*' before it, cut short, holds no newline
     * the longer one did not; and the text it now leaves to the next '.*'
     * is text the longer '.*' or the piece itself covered. That holds no
     * newline either: a piece matching at two overlapping places repeats
     * with the distance between them, so a newline it matched in that
     * text it also matched in the stretch the longer '.*' covered, where
     * there is none. A piece holding a segment read as one whole name
     * between two '/' - any name but one holding a newline ('[^/\n]*'),
     * or one of the segment's spellings (foldedPattern()) - ends at the
     * first '/' after that name's start, so it too ends no later where it
     * starts earlier, and holds no newline. A unit that is not bindable
     * ('[^/]*', a name that may hold a newline) leaves its piece to
     * backtrack as before. The alignment a regex captures (foldsAt()) is
     * so the earliest, where greedy '.*'s captured the latest.
     *
     * @param list<array{string, bool}|null> $units
     */
    private static function globBody(array $units): string
    {
        $pieces = [[]];
        $star = false;

        foreach ($units as $unit) {
            if ($unit === null && ! $star) {
                $pieces[] = [];
            } elseif ($unit !== null) {
                $pieces[count($pieces) - 1][] = $unit;
            }

            $star = $unit === null;
        }

        $last = count($pieces) - 1;
        $body = '';

        foreach ($pieces as $i => $piece) {
            $regex = implode('', array_column($piece, 0));

            $body .= match (true) {
                $i === 0 => $regex,
                $i === $last => '.*'.$regex,
                ! in_array(false, array_column($piece, 1), true) => '(?>.*?'.$regex.')',
                default => '.*?'.$regex,
            };
        }

        return $body;
    }

    /**
     * Get all PHP files to analyze.
     *
     * @return array<string>
     */
    protected function getPhpFiles(): array
    {
        $files = [];

        foreach ($this->getFilesToAnalyze() as $file) {
            if ($this->shouldAnalyzeFile($file)) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Get files to analyze based on configured paths.
     *
     * No configured paths means "scan the base path". That default used to be
     * installed by writing the base path into $this->paths, which the loop below
     * then joined the base path onto a second time - '/app' became '/app//app',
     * which is neither a directory nor a file, so the analyzer scanned nothing
     * and reported a pass. AnalyzerManager always calls setBasePath() but only
     * calls setPaths() when shieldci.paths.analyze is non-empty, so every file
     * analyzer in an app with that key empty or absent took this path silently.
     *
     * '' is the spelling callers already use for the same thing, and it costs
     * nothing here because PathHelper::join() answers the base path for it.
     *
     * The default is no longer written back. AnalyzerManager caches analyzer
     * instances, and FatModelAnalyzer and its siblings branch on
     * empty($this->paths) to install a narrower scan root of their own - a
     * getter that mutates is one reordering away from taking that away.
     *
     * A directory that cannot be opened or entered is skipped and recorded for
     * getUnreadablePaths() rather than thrown (#91). The iterator used to throw
     * out of the walk, and analyze() turned that into an Error result, so one
     * root-owned directory left every readable file unjudged.
     *
     * Each pathname is yielded once, in the order the walk first meets it
     * (#97). Every entry used to be walked on its own, so overlapping entries -
     * ['app', 'app/Http'], 'app' beside base_path('app') or './app', a file
     * beside its directory - yielded the same file twice and every issue in it
     * was reported twice. The dedup lives here rather than in getPhpFiles() so
     * subclasses that iterate this walk directly get it too. It compares
     * pathnames, not realpath(): a symlinked spelling ('applink' for 'app')
     * still yields its own pathnames, which excludes written against it rely
     * on, and so do '..' spellings, which only resolution could match.
     *
     * Case variants are matched before the walk instead (#104). On a
     * case-insensitive filesystem 'app' and 'App' name one directory, but the
     * walk yielded each file under the spelling typed, so ['app', 'App']
     * reported everything twice and an 'app/Http/*' exclude missed the
     * 'App/...' copies. onDiskSpelling() rewrites each scan root's part below
     * the base to the names the directory lists (below one that cannot be
     * listed, to the first spelling the walk reached the same name in,
     * #112), which is the spelling the iterator already yields for
     * everything beneath it, so the pathname dedup applies unchanged.
     * Excludes are matched against the on-disk pathname and against it
     * re-spelled under the entry as typed (isExcludedPath()), so both
     * 'app/Http/*' and an 'App/Http/*' written to match an 'App' entry
     * apply. On a case-sensitive filesystem a typed name that exists is
     * always listed as typed, so nothing changes.
     *
     * Each configured entry is cleaned first (normaliseEntry()): repeated and
     * trailing separators are folded, so 'app//Http' and 'app/Providers/' walk
     * and report as 'app/Http' and 'app/Providers'. Folding only the dedup key
     * would not do - whichever spelling came first would be the one yielded,
     * and 'app//Http/...' slips past an 'app/Http/*' exclude. Only the entry
     * is cleaned, never the base: yielded paths must keep starting with the
     * base as stored, or relativeTo() misses and relative excludes and
     * locations stop applying under a base such as '/srv//p'. The key then
     * folds '\' to '/' on Windows only, where the root is joined with '/' but
     * the iterator appends DIRECTORY_SEPARATOR, so one file reached from 'app'
     * and from 'app/Http' arrives spelled two ways. With a single scan root
     * no pathname can repeat, so nothing is tracked.
     *
     * An entry that is neither a directory nor a file is recorded rather than
     * skipped in silence (#99). A typo ('ap'), an absolute path outside the
     * base, or a path behind a directory the walk cannot enter all used to
     * scan nothing, record nothing, and let the analyzer pass. One the walk
     * cannot reach records the directory in the way (getUnreadablePaths());
     * anything else is missing (getMissingPaths()).
     *
     * @return iterable<SplFileInfo>
     */
    protected function getFilesToAnalyze(): iterable
    {
        // Resolve through getBasePath(), not the raw property: shouldAnalyzeFile()
        // and the inherited getRelativePath() already do, and the scan root was
        // the last reader left that could disagree with them (#58, #62).
        $basePath = $this->getBasePath();
        $paths = $this->paths === [] ? [''] : $this->paths;
        $this->unreadablePaths = [];
        $this->unreadableKeys = [];
        $this->missingPaths = [];
        $this->listings = [];
        $this->unlistedSpellings = [];
        $this->normalForms = [];
        $this->typedRoots = [];
        $this->respelledExcludePatterns = [];
        $this->projectRelativeExcludePatterns = [];
        $this->resolvedExcludePatterns = [];
        $this->absoluteSpellingExcludePatterns = [];
        $this->foldedExcludePatterns = [];
        $this->foldedNames = [];
        $this->foldedVerdicts = [];
        $this->foldListings = [];
        $this->foldNormalForms = [];
        $this->entryFolds = [];
        $this->excludeReadingsComputed = false;
        $track = count($paths) > 1;
        /** @var array<string, true> $yielded */
        $yielded = [];
        /** @var array<string, true> $missingKeys */
        $missingKeys = [];
        /** @var list<string> $entries */
        $entries = [];

        foreach ($paths as $path) {
            $entries[] = self::normaliseEntry($path);
        }

        // Every root is resolved and spelled before the first file is
        // yielded, so the excludes know each entry's typed spelling
        // (typedSpellings()) however the caller consumes the walk.
        $roots = $this->resolveRoots($basePath, $entries);

        foreach ($roots as [$entry, $fullPath]) {
            // Fenced: a root outside open_basedir warns here, even through
            // '@' for a handler that ignores it, and is recorded missing
            // below instead (#106). The fence is down again before any yield.
            $kind = self::quietly(static fn (): ?string => @is_dir($fullPath) ? 'dir' : (@is_file($fullPath) ? 'file' : null));

            if ($kind !== 'dir') {
                if ($kind === 'file') {
                    if (! ($track && self::seenBefore($yielded, $fullPath))) {
                        yield new SplFileInfo($fullPath);
                    }
                } else {
                    $this->recordUnscannableEntry($entry, $fullPath, $missingKeys);
                }

                continue;
            }

            if (! $this->canEnterDirectory($fullPath)) {
                $this->recordUnreadablePath($fullPath);

                continue;
            }

            // The filter checks each directory before the walk descends into it,
            // and keeps only regular files (links to them included) among the
            // rest. CATCH_GET_CHILD is only the backstop for a directory that
            // turns unreadable between that check and the open: it swallows the
            // exception without saying which directory failed, so that skip
            // goes unrecorded.
            //
            // An entry open_basedir refuses - a link out of the allowed
            // directories - makes hasChildren() and is_file() warn, and makes
            // SplFileInfo::isFile() throw a RuntimeException no handler stops,
            // so neither stat is SplFileInfo's own. Both run under the same
            // swallow-all handler as resolveRoots(), not behind '@': a host
            // handler that throws even for a silenced warning would throw from
            // inside the filter, and an exception raised while the iterator
            // moves on is cleared by CATCH_GET_CHILD (it covers the whole
            // move, not only getChildren()), so the refused entry was taken
            // for a leaf and yielded. Here it answers false to both and is
            // dropped unrecorded, as a link to a directory is never followed
            // (#106). Only an accepted entry is asked hasChildren() again by
            // the iterator, and that one is inside open_basedir. The handler
            // is fenced to the two stats, so the caller's own is in charge
            // while files are analysed and directories are judged. The handler
            // is built once per root: the filter runs for every entry.
            $quiet = static fn (): bool => true;
            $iterator = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($fullPath, RecursiveDirectoryIterator::SKIP_DOTS),
                    function (SplFileInfo $current, string $key, RecursiveDirectoryIterator $iterator) use ($quiet): bool {
                        set_error_handler($quiet);

                        try {
                            if (! $iterator->hasChildren()) {
                                return is_file($current->getPathname());
                            }
                        } finally {
                            restore_error_handler();
                        }

                        if (! $this->canEnterDirectory($current->getPathname())) {
                            $this->recordUnreadablePath($current->getPathname());

                            return false;
                        }

                        return true;
                    }
                ),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! ($track && self::seenBefore($yielded, $file->getPathname()))) {
                    yield $file;
                }
            }
        }
    }

    /**
     * Each [entry, scan root]: the entry resolved to where it is walked
     * (scanRoot()), then respelled to its on-disk names (onDiskSpelling(),
     * #104), recording in $typedRoots the typed spelling of every root that
     * changed. Where a later entry re-spelled a file an earlier one reached
     * below a directory that cannot be listed (unlistedSpelling(), #128),
     * every entry is respelled once more, so all of them reach the file
     * under the spelling settled on. Then each exclude pattern
     * setExcludePatterns() compiled is
     * read under the base as an entry is (patternUnderBase(), #132;
     * projectRelativePattern(), #131, kept apart)
     * and respelled the same way
     * (onDiskPattern(), #113), recording in $respelledExcludePatterns every
     * one that changed, so 'App/Http/*' applies to an entry typed 'app' as
     * it does to one typed 'App'. The patterns come after the entries, on
     * the same listings: below a directory that cannot be listed a pattern
     * adopts the spelling an entry already registered for the same name,
     * and an entry never adopts one a pattern registered, so the excludes
     * never change which pathnames the walk yields.
     *
     * The whole step runs under a temporary error handler that swallows
     * every warning, so no host handler sees one. '@' alone does not do
     * that: it only lowers error_reporting(), and a handler that ignores it
     * (one that throws for every warning) still runs. And resolving stats
     * entries open_basedir may refuse ('../shared', an absolute path
     * elsewhere, every entry under a base outside it, #106), while
     * respelling stats and lists directories the walk itself never touches
     * - the base's siblings, a base outside open_basedir, a link out of it -
     * where open_basedir warns on every stat. Guarding each call missed some
     * (a file_exists() guard warns too), so the step is fenced as a whole: a
     * call that warns answers false, a refused entry is walked where it was
     * joined and recorded missing there, and a segment keeps its typed
     * spelling, as when it cannot be matched. Nothing in the step can be
     * overridden, so no subclass warning is swallowed with them. scandir()
     * alone throws a ValueError instead for a path holding a NUL byte, which
     * neither '@' nor a handler stops; listing() catches that one and
     * answers the same way. The handler is installed once per walk and
     * removed before the first file is yielded, so the caller's own handler
     * is in charge while files are analysed. The directory listings are
     * released here too, however the step ends.
     *
     * @param list<string> $entries
     * @return list<array{string, string}>
     */
    private function resolveRoots(string $basePath, array $entries): array
    {
        $roots = $this->fenced(function () use ($basePath, $entries): array {
            $roots = [];
            $typedPaths = array_map(static fn (string $entry): string => self::scanRoot($basePath, $entry), $entries);
            $spell = fn (): array => array_map(fn (string $typed): string => $this->onDiskSpelling($basePath, $typed), $typedPaths);
            $this->unlistedRespelled = false;
            $fullPaths = $spell();

            // A later entry re-spelled a file an earlier one reached below
            // a directory that cannot be listed (#128): spelled again, every
            // entry takes the spelling the record now holds. Their listings
            // and records are kept, so this costs a few lstat() calls.
            if ($this->unlistedRespelled) {
                $fullPaths = $spell();
            }

            foreach ($entries as $i => $entry) {
                $this->typedRoots[$fullPaths[$i]][$typedPaths[$i]] = true;
                $roots[] = [$entry, $fullPaths[$i]];
            }

            $this->excludeReadings($basePath);

            return $roots;
        });

        // Every root is recorded above and the ones spelled as typed are
        // dropped here, rather than recording only the respelled ones: the
        // same result, with no line that only a case-insensitive filesystem
        // reaches. An empty map keeps excludes free of per-file work.
        foreach ($this->typedRoots as $root => $spellings) {
            unset($spellings[$root]);
            $this->typedRoots[$root] = $spellings;
        }

        $this->typedRoots = array_filter($this->typedRoots);

        return $roots;
    }

    /**
     * $step's answer, run under the fence resolveRoots() describes: a
     * temporary handler that swallows every warning, removed again however
     * the step ends, with the directory listings it built released. Shared
     * by the walk and by isExcludedPath()'s readings with no walk
     * (ensureExcludeReadings()), so both probe the filesystem alike.
     *
     * @template T
     *
     * @param \Closure(): T $step
     *
     * @return T
     */
    private function fenced(\Closure $step): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $step();
        } finally {
            restore_error_handler();
            $this->listings = [];
            $this->unlistedSpellings = [];
            $this->normalForms = [];
        }
    }

    /**
     * Compute the readings of every exclude pattern setExcludePatterns()
     * compiled: each one read under the base as an entry is
     * (patternUnderBase(), #132) and respelled to its on-disk names
     * (onDiskPattern(), #113), kept in $respelledExcludePatterns where that
     * changed it; and, for one with a leading '/' that names something
     * under the base, its bare project-relative reading
     * (projectRelativePattern(), #131), respelled the same way, in
     * $projectRelativeExcludePatterns; and beside it, for one with a
     * leading '/' that resolves to somewhere under the base - under a
     * relative base, through a link to a directory below it, through a
     * '..' - its bare reading under the base (resolvedReadings()). Both,
     * not either: a pattern can name
     * something both under the base and as written. Each of those readings,
     * the pattern as written included, that has a whole segment after its
     * first wildcard holding an ASCII letter and no wildcard of its own,
     * or a non-ASCII one with no wildcard of its own (#189), also gets a
     * folded reading in $foldedExcludePatterns (foldedPattern(), #133),
     * matched where it is.
     * Only under fenced().
     */
    private function excludeReadings(string $basePath): void
    {
        $this->respelledExcludePatterns = [];
        $this->projectRelativeExcludePatterns = [];
        $this->foldedExcludePatterns = [];
        $this->variantLeads = '';
        $fold = $this->foldReading(...);

        foreach ($this->compiledExcludeSources as $pattern) {
            $fold($pattern, 'path');
            $this->addPathReadings($basePath, $pattern, $fold);
            $respelled = $this->onDiskPattern($basePath, self::patternUnderBase($basePath, $pattern));

            if ($respelled !== $pattern) {
                $this->respelledExcludePatterns[] = self::compileExcludePattern($respelled);
                $fold($respelled, 'path');
            }

            $relative = self::projectRelativePattern($basePath, $pattern);

            if ($relative !== null) {
                $relative = $this->onDiskPattern($basePath, $relative);
                $this->projectRelativeExcludePatterns[] = self::compileExcludePattern($relative);
                $fold($relative, 'relative');
            }
        }

        $this->resolvedReadings($basePath);
        $this->excludeReadingsComputed = true;
    }

    /**
     * The readings #185, #186 and #187 add, computed apart from the rest of
     * excludeReadings() so they can follow the working directory: for each
     * pattern with a leading '/' that resolves to somewhere under the base,
     * its bare reading (resolvedPatternReadings()), respelled
     * (onDiskPattern()), in $resolvedExcludePatterns unless an identical
     * one is already there, with its folded reading ('base'); the base
     * made absolute ($absoluteBase), which baseRelativePath() places paths
     * by; and the absolute patterns matched against a path spelled under
     * the base resolved ($absoluteSpellingExcludePatterns, $realBase,
     * #245, #303). Each depends on what the base names, which for a relative
     * base, or the working directory a base never set falls back to, changes
     * with the working directory: ensureExcludeReadings() calls this again
     * when it does ($resolvedBase), replacing these readings and nothing
     * else but the names the folded readings probed ($foldedNames and the
     * listings beside it), which are keyed by their directory as spelled,
     * relative under a relative base or '.', and so name other directories
     * after a chdir() (#274). The pattern as written, its respelling and
     * its #131 reading are computed once per configuration or walk,
     * exactly as master computes and keeps them, so a change of directory never loses one. Only
     * under fenced().
     */
    private function resolvedReadings(string $basePath): void
    {
        // Recorded before the probes, so one that throws is not attempted
        // again for every file (ensureExcludeReadings()).
        $this->resolvedBase = self::absoluteBaseOf($basePath);
        $this->absoluteBase = self::isAbsolutePath($basePath) ? null : $this->resolvedBase;
        $this->resolvedExcludePatterns = [];
        $this->absoluteSpellingExcludePatterns = [];
        // The names a folded reading probed are keyed by their directory as
        // spelled, relative under a relative base or '.', so they name other
        // directories once the base does (#274).
        $this->foldedNames = [];
        $this->foldedVerdicts = [];
        $this->foldListings = [];
        $this->foldNormalForms = [];
        $this->foldedExcludePatterns = array_values(array_filter($this->foldedExcludePatterns, static fn (array $folded): bool => $folded[3] !== 'base'));

        $realBase = $this->absoluteBase === null || str_contains($basePath, "\0") ? false : @realpath($basePath);
        $this->realBase = is_string($realBase) && str_starts_with($realBase, '/') ? $realBase : null;

        foreach ($this->compiledExcludeSources as $i => $pattern) {
            if ($this->realBase !== null && str_starts_with($pattern, '/') && self::literalPrefix($pattern) !== '') {
                $this->absoluteSpellingExcludePatterns[] = $this->compiledExcludePatterns[$i];
                $linked = self::patternThroughLinkAboveBase($this->realBase, $pattern);

                if ($linked !== null) {
                    $this->absoluteSpellingExcludePatterns[] = self::compileExcludePattern($linked);
                }
            }

            foreach (self::resolvedPatternReadings($basePath, $pattern) as $resolved) {
                $resolved = $this->onDiskPattern($basePath, $resolved);
                $regex = self::compileExcludePattern($resolved);

                if (! in_array($regex, $this->resolvedExcludePatterns, true)) {
                    $this->resolvedExcludePatterns[] = $regex;
                    $this->foldReading($resolved, 'base');
                }
            }
        }
    }

    /**
     * An exclude pattern with a leading '/' whose literal prefix
     * (literalPrefix()) leads through a link to a directory above
     * $realBase (already resolved), with that prefix resolved and the rest
     * as written: '<T>/link/w/*' as '<T>/real/w/*' where '<T>/link' links
     * to '<T>/real' (#303). Null for any other: one with no link in its
     * prefix is matched as written, and one that reaches the base is read
     * under it (resolvedPatternReadings()).
     *
     * The prefix is resolved a segment at a time. A link in the working
     * directory or below it gives null: a workspace links its packages so
     * ('<cwd>/vendor/x' to '<cwd>/packages'), and '<cwd>/vendor/x/*' would
     * otherwise cover a whole project in 'packages'. So does a prefix that
     * comes back to a directory a link was followed from, or above one:
     * through 'up' to the parent, or 'side' to a directory linking back,
     * '<T>/up/*' would otherwise cover every file. That is asked of each
     * segment after a link, not of links alone, since macOS shows
     * '/private' at '/System/Volumes/Data/private' too. Both are about the
     * links the pattern names: realpath() follows a link to its end, so one
     * outside the working directory whose target goes through a link inside
     * it ('<T>/chain' to '<cwd>/vendor/x') is followed.
     *
     * A prefix or a working directory that cannot be resolved, whether
     * missing or refused by open_basedir, gives null, as do a '..' segment,
     * a NUL byte, for which realpath() throws (#105), and a directory
     * holding '*' or '?', which would match as a wildcard. Only under
     * fenced(), once per absolute pattern per configuration or walk.
     */
    private static function patternThroughLinkAboveBase(string $realBase, string $pattern): ?string
    {
        $literal = self::literalPrefix($pattern);
        $segments = array_diff(explode('/', $literal), ['', '.']);
        $cwd = @realpath('.');

        if ($cwd === false || $literal === $pattern || in_array('..', $segments, true) || str_contains($pattern, "\0")) {
            return null;
        }

        $prefix = '';
        $real = '/';
        // The directories a link was followed from.
        $left = [];

        foreach ($segments as $segment) {
            $from = $real;
            $prefix .= '/'.$segment;
            $real = @realpath($prefix);

            if ($real === false) {
                return null;
            }

            if ($real !== rtrim($from, '/').'/'.$segment) {
                if (self::reachesTheBaseOrAbove($cwd, $from)) {
                    return null;
                }

                $left[] = $from;
            }

            foreach ($left as $directory) {
                if (self::reachesTheBaseOrAbove($real, $directory)) {
                    return null;
                }
            }
        }

        if ($left === []) {
            return null;
        }

        for ($above = dirname($realBase); $above !== $real && ! self::sameDirectory($real, $above); $above = dirname($above)) {
            if ($above === dirname($above)) {
                return null;
            }
        }

        return strpbrk($above, '*?') === false ? $above.substr($pattern, strlen($literal)) : null;
    }

    /**
     * $basePath as an absolute path: as given where it is one, joined onto
     * the working directory (PathHelper::join(), lexically) where it is
     * not, or null where the working directory cannot be read. One
     * getcwd() at most.
     */
    private static function absoluteBaseOf(string $basePath): ?string
    {
        if (self::isAbsolutePath($basePath)) {
            return $basePath;
        }

        $cwd = getcwd();

        return is_string($cwd) ? PathHelper::join($cwd, $basePath) : null;
    }

    /**
     * Keep the folded reading of $reading (foldedPattern(), #133, #189),
     * if it has one, in $foldedExcludePatterns, matched against what
     * $against names there. Only from excludeReadings().
     *
     * @param 'path'|'relative'|'base' $against
     */
    private function foldReading(string $reading, string $against): void
    {
        $folded = self::foldedPattern($reading);

        if ($folded !== null) {
            $this->foldedExcludePatterns[] = [...$folded, $against];

            foreach ($folded[1][2] ?? [] as $spellings) {
                foreach (self::$caseVariantNeedles[$spellings[0]] ??= self::caseVariantNeedles($spellings) as $needle) {
                    // Every variant holds one (caseVariantNeedles()).
                    preg_match('/[\x80-\xff]/', $needle, $lead);
                    $this->variantLeads .= str_contains($this->variantLeads, $lead[0] ?? '') ? '' : ($lead[0] ?? '');
                }
            }
        }
    }

    /**
     * The folded reading of an exclude reading, as [case-insensitive regex
     * or null, normal reading or null, segments], or null when it
     * has none. Pure string work.
     *
     * Only a whole segment after the first one holding '*' or '?' folds
     * its case (#133), and only one with no wildcard of its own and an
     * ASCII letter: 'HTTP' in '?pp/HTTP/*', 'H.PHP' in 'app/?ttp/H.PHP'.
     * The case-insensitive regex compiles each such segment as written
     * with the inline 'i' flag; being whole segments bounded by '/' or an
     * end in the pattern, they are bounded the same way in the path, so
     * 'http' never folds into 'xhttp'. Everything else is compiled as
     * compileExcludePattern() does, case-sensitively: the segments before
     * the first wildcard, which onDiskPattern() already respells, and
     * every segment holding a wildcard, which names no one name -
     * '*Test.php' folded would read 'Latest.php' as 'La' and 'test.php',
     * which the volume confirms as one file, and '*.PHP' would cover every
     * PHP file on macOS and none on Linux. A shell compares such a segment
     * case-sensitively too.
     *
     * With ext-intl ($intl; false in tests only), such a whole segment
     * that holds a non-ASCII byte and is valid UTF-8 also folds its
     * Unicode normalisation (#189): NFC 'café' in '*' + '/café/*' names an
     * NFD 'café' on disk, as the literal prefix already does through
     * onDiskPattern(), and its Unicode case (#281): 'CAFÉ' and NFD
     * 'CAFE' + U+0301 name 'café' where the volume folds them, as the walk
     * and a literal exclude already take them for one name (the filter
     * finds such a name through caseVariantNeedles(), segmentFolds()
     * through caselessAlike()). A segment holding a wildcard is matched
     * byte for byte, in either form, as before: read in a normal form, a glob's
     * alignments multiply with the names it could span. Such a pattern
     * also gets its normal reading (matchesExcludePattern()), as [a filter
     * matched against a path as it is: the case-insensitive regex with
     * each segment's start marked by an empty group and each such segment
     * read as any one name, so no path is normalised to be turned away and
     * its literals still have to be there; whether such a segment holds a
     * character that is in NFC an ASCII one (KELVIN SIGN, GREEK QUESTION
     * MARK), which an ASCII path can then match; for each such segment the
     * byte strings one of which a path must hold for a name of it to read
     * as that segment - the segment as written, in NFC and in NFD, each
     * found with its ASCII case folded (holdsEvery()); each other folding
     * literal, which a path must hold the same way for either regex to
     * match; and the aligner, the filter with each such segment read as
     * one of those byte strings instead of any name, which foldsAt() lines
     * the pattern up by (#272): under a base such as '/srv/zone/T',
     * '*' + '/z*' + '/café/*.php' bound earliest puts 'z*' on 'zone' and
     * the filter's any-name segment on 'T', never on 'café'].
     *
     * Every regex compiles its globs through globBody(), so none
     * backtracks catastrophically (#273) and each lines a piece between
     * two '*' up with its earliest place. The regexes are only filters;
     * foldsOnDisk() decides from the
     * segments, each as [its anchored regex, the literal as written where
     * it folds, its NFC where it folds normalisation, how many names it
     * can span: 1 for a literal, one more per '?' for a segment with no
     * '*', since '?' stands for a '/' too, 0 for one of nothing but '*',
     * null for any other with a '*']. The last segment is '$'-anchored as
     * compileExcludePattern() is and the others 'D', so none matches
     * before a newline. So 'vendor/*', '*Test.php', '*.PHP',
     * 'app/Http/*.PHP', '?pp/HTT?/*', '*' + '/é*' and 'café/*' get none
     * and add no per-file work.
     *
     * @return array{string|null, array{string, bool, list<list<string>>, list<list<string>>, string}|null, list<array{string, string|null, string|null, int|null}>}|null
     */
    private static function foldedPattern(string $pattern, ?bool $intl = null): ?array
    {
        $intl ??= class_exists(\Normalizer::class);
        $cased = [];
        $filter = [];
        $aligner = [];
        $segments = [];
        $wildcard = false;
        $folds = [];
        $needles = [];
        $letters = [];
        $parts = explode('/', $pattern);

        foreach ($parts as $i => $segment) {
            $separator = $i > 0 ? [['/', true]] : [];
            $globbed = strpbrk($segment, '*?') !== false;
            $wildcard = $wildcard || $globbed;
            $whole = $wildcard && ! $globbed;
            $lettered = $whole && preg_match('/[A-Za-z]/', $segment) === 1;
            $forms = $whole && $intl && preg_match('/[\x80-\xff]/', $segment) === 1 && preg_match('//u', $segment) === 1;
            $last = $i === count($parts) - 1;
            $spellings = $forms ? array_values(array_unique([$segment, self::nfc($segment), (string) \Normalizer::normalize($segment, \Normalizer::FORM_D)])) : [];
            $cased = [...$cased, ...$separator, ['()', true], ...($lettered ? [['(?i:'.preg_quote($segment, '#').')', true]] : self::globUnits($segment))];
            // Each segment of every regex starts with an empty group, which
            // foldsAt() reads its place from: a group around a segment
            // holding a '*' would straddle the atomic groups globBody()
            // binds its pieces in. In the filter a
            // segment that folds normalisation is any one name: any run of
            // bytes but '/' and a newline, as a name holding a newline
            // reads as none of its spellings unless the segment holds one
            // too, and then the name cannot be bound earliest (globBody()).
            // In the aligner it is one of its spellings, ASCII case folded.
            // The last segment's name keeps a trailing newline, which its
            // '$' reads.
            $bindable = $last || ! str_contains($segment, "\n");
            $own = $lettered ? [['(?i:'.preg_quote($segment, '#').')', true]] : self::globUnits($segment);
            $filter = [...$filter, ...$separator, ['()', true], ...($forms ? [[$bindable && ! $last ? '[^/\n]*' : '[^/]*', $bindable]] : $own)];
            $aligner = [...$aligner, ...$separator, ['()', true], ...($forms ? [[
                '(?i:'.implode('|', [...array_map(static fn (string $spelling): string => preg_quote($spelling, '#'), $spellings), ...self::caseFormsPattern($segment)]).')'.($last ? '\n?' : ''),
                $bindable,
            ]] : $own)];
            $segments[] = [
                '#^'.self::globBody(self::globUnits($segment)).'$#'.($last ? '' : 'D'),
                $lettered || $forms ? $segment : null,
                $forms ? self::nfc($segment) : null,
                match (true) {
                    ! $globbed => 1,
                    trim($segment, '*') === '' => 0,
                    str_contains($segment, '*') => null,
                    default => 1 + substr_count($segment, '?'),
                },
            ];
            // A character that is in NFC an ASCII one: KELVIN SIGN is 'K'.
            $ascii = $forms && preg_match_all('/[^\x00-\x7f]/u', $segment, $chars) > 0
                && array_filter($chars[0], static fn (string $char): bool => preg_match('/[\x80-\xff]/', self::nfc($char)) !== 1) !== [];
            $folds += array_filter(['cased' => $lettered, 'forms' => $forms, 'ascii' => $ascii]);

            if ($forms) {
                $needles[] = $spellings;
            } elseif ($lettered) {
                $letters[] = [$segment];
            }
        }

        return $folds === [] ? null : [
            isset($folds['cased']) ? '#^'.self::globBody($cased).'$#' : null,
            isset($folds['forms']) ? ['#^'.self::globBody($filter).'$#', isset($folds['ascii']), $needles, $letters, '#^'.self::globBody($aligner).'$#'] : null,
            $segments,
        ];
    }

    /**
     * The aligner's further reading of $segment, a folding literal that
     * holds a non-ASCII byte and is valid UTF-8 (foldedPattern()), as a
     * one-item list: its NFC with each non-ASCII character read as any of
     * its caseForms() (#281), so an on-disk 'Éd' or 'E' + U+0301 'd' lines
     * '*' + '/éd/*' up as 'éd' does, and the file is not confirmed through
     * the search of every alignment, which grows with depth squared (#281
     * review). Only an alignment: segmentFolds() still checks each name,
     * so a name mixing cases no volume folds is turned away there. None
     * where the NFC holds no non-ASCII character (KELVIN SIGN, read as 'K'
     * by its spellings already), or without IntlChar or mbstring ($mbstring
     * is false in tests only).
     *
     * @return list<string>
     */
    private static function caseFormsPattern(string $segment, ?bool $mbstring = null): array
    {
        $nfc = self::nfc($segment);

        if (! class_exists(\IntlChar::class) || ! ($mbstring ?? function_exists('mb_ord')) || preg_match('/[\x80-\xff]/', $nfc) !== 1) {
            return [];
        }

        $pattern = '';

        foreach (preg_split('//u', $nfc, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $pattern .= strlen($char) === 1 ? preg_quote($char, '#') : '(?:'.implode('|', array_map(static fn (string $form): string => preg_quote($form, '#'), self::caseForms($char))).')';
        }

        return [$pattern];
    }

    /**
     * $name in NFC where it is valid UTF-8 (#189), as it is otherwise:
     * Normalizer throws for such a name under intl.use_exceptions. Called
     * only with ext-intl loaded.
     */
    private static function nfc(string $name): string
    {
        return preg_match('/[\x80-\xff]/', $name) === 1 && preg_match('//u', $name) === 1 ? (string) \Normalizer::normalize($name) : $name;
    }

    /**
     * Add the readings of $pattern this class makes beside excludeReadings()'
     * own, each respelled to its on-disk names (onDiskPattern(), #113) and
     * given its case-insensitive reading ($fold, foldedPattern(), #133) as
     * any other reading is:
     *
     * - its reading through its '..' segments (dotDotReading(), #234), in
     *   $respelledExcludePatterns, so 'app/x/../Http/*' applies wherever
     *   'app/Http/*' would;
     * - for a relative one ending in '/' or '/.' after a literal directory,
     *   what lies below that directory (directorySpelling(), #184),
     *   'app/Http/' as 'app/Http/*', in $projectRelativeExcludePatterns:
     *   matched against the relative path only, so under the relative base
     *   'p' the pattern 'p/' names '<base>/p', not the base's own pathname
     *   'p/...'. A directory reached through '..' is also read where it
     *   resolves to, 'app/x/../' as 'app/*', and one that resolves to the
     *   base itself names it as './' does, and excludes nothing;
     * - for an absolute one, addAbsoluteDirectoryReadings().
     *
     * A directory reading ends in its only wildcard, so it has no
     * case-insensitive reading to fold. Called by excludeReadings() for
     * every pattern it reads, so only under fenced().
     *
     * @param \Closure(string, 'path'|'relative'|'base'): void $fold
     */
    private function addPathReadings(string $basePath, string $pattern, \Closure $fold): void
    {
        $reading = self::dotDotReading($basePath, $pattern);

        if ($reading !== null && $reading !== '') {
            $reading = $this->onDiskPattern($basePath, $reading);
            $this->respelledExcludePatterns[] = self::compileExcludePattern($reading);
            $fold($reading, 'path');
        }

        $directory = self::directorySpelling($pattern);

        if ($directory !== null && str_starts_with($directory, '/')) {
            $this->addAbsoluteDirectoryReadings($basePath, $directory);

            return;
        }

        $resolved = $directory === null ? null : self::dotDotReading($basePath, $directory);

        if ($directory === null || $resolved === '') {
            return;
        }

        $readings = [$directory.'/*'];

        if ($resolved !== null) {
            $readings[] = $resolved.'/*';
        }

        foreach ($readings as $reading) {
            foreach (array_unique([$reading, $this->onDiskPattern($basePath, $reading)]) as $spelling) {
                $this->projectRelativeExcludePatterns[] = self::compileExcludePattern($spelling);
            }
        }
    }

    /**
     * The readings of an absolute exclude pattern ending in '/' or '/.',
     * as what lies below $directory, the directory it names (#184), made
     * the way excludeReadings() reads any absolute pattern: as written,
     * under the base as stored (patternUnderBase(), #132), and respelled
     * (onDiskPattern(), #113), in $respelledExcludePatterns; and, where its
     * literal prefix names something under the base (#131), its bare
     * project-relative reading in $projectRelativeExcludePatterns, so
     * '/app/' is '<base>/app/*' where '<base>/app' exists. Where $directory
     * is the base, a link to it, or a directory above it
     * (namesTheBaseOrAbove(), reachesTheBaseOrAbove()), only that
     * project-relative reading is made: read as its contents it would
     * cover every file, where './' and '../' cover none. $directory is
     * literal (directorySpelling()), so the reading's only wildcard is its
     * last segment and it has no case-insensitive reading to fold. Only
     * under fenced(), from addPathReadings().
     */
    private function addAbsoluteDirectoryReadings(string $basePath, string $directory): void
    {
        $reading = $directory.'/*';
        $relative = self::projectRelativePattern($basePath, $reading);

        if ($relative !== null) {
            $this->projectRelativeExcludePatterns[] = self::compileExcludePattern($this->onDiskPattern($basePath, $relative));
        }

        if (self::namesTheBaseOrAbove($directory, $basePath) || self::reachesTheBaseOrAbove($directory, $basePath)) {
            return;
        }

        foreach (array_unique([$reading, $this->onDiskPattern($basePath, self::patternUnderBase($basePath, $reading))]) as $spelling) {
            $this->respelledExcludePatterns[] = self::compileExcludePattern($spelling);
        }
    }

    /**
     * A relative exclude pattern holding a '..' segment before its first
     * wildcard, read with its literal part (literalPrefix()) up to that
     * last segment resolved on disk (#234); '' where that names the base
     * with nothing after it, or null when it has no such segment, or the
     * part names nothing under the base. The walk never yields a '..' below
     * the base, so 'app/../app/Http/*', 'routes/../app/Http/*' and
     * 'app/x/../Http/*' matched nothing as written.
     *
     * Resolved physically, never by collapsing the string, and segment by
     * segment, so only what a '..' follows is resolved. The segments are
     * kept as written on a stack below the base. A '..' after a directory
     * of its own pops the last one, since that directory's '..' is its
     * written parent: 'applink/Http/..' stays 'applink', and is not widened
     * to the files under the link's target. A '..' after a link, or after
     * the base itself, is resolved by realpath(), so 'app/x/..' where
     * 'app/x' links to '<base>/routes/deep' is '<base>/routes', and the
     * stack becomes that on-disk remainder; after a name that is missing
     * or no directory it is nothing, as a shell answers. A '..' that leaves
     * the base continues from the real path outside it, and the literal
     * segments after the last '..' are taken too while it is outside: back
     * at the base itself ('../proj/app/Http/*' under '<T>/proj') the stack
     * restarts empty, and through a '..' at or under it, the remainder.
     * A name outside that only links in, with no '..' after it, stays
     * outside, so '../ext/Http/*' is not read as the files under the link's
     * target. Still outside at the end, it names nothing under the base.
     * What follows is kept as written, wildcards included, less the '/' run
     * joining the two. A remainder holding '*' or '?' is refused, as
     * patternUnderBase() refuses such a base: written into the reading, it
     * would match as a wildcard. A pattern with a leading '/' is left to
     * patternUnderBase() and projectRelativePattern(). On Windows realpath()
     * answers '\', read as '/' as the patterns are. Under fenced() only:
     * open_basedir makes realpath() warn outside it (#106), and a refused
     * path answers null; a NUL byte, for which realpath() throws (#105),
     * never reaches it.
     */
    private static function dotDotReading(string $basePath, string $pattern, bool $windows = DIRECTORY_SEPARATOR === '\\'): ?string
    {
        $segments = explode('/', self::literalPrefix($pattern));
        $last = array_search('..', array_reverse($segments, true), true);
        $join = static fn (array $stack): string => ($basePath === '' ? '.' : rtrim($basePath, '/')).'/'.implode('/', $stack);
        $real = static function (string $path) use ($windows): ?string {
            $resolved = @realpath($path);

            return $resolved === false ? null : ($windows ? str_replace('\\', '/', $resolved) : $resolved);
        };

        if (str_starts_with($pattern, '/') || ! is_int($last) || str_contains($pattern.$basePath, "\0") || ($realBase = $real($join([]))) === null) {
            return null;
        }

        $under = static fn (string $path): ?string => $path === $realBase ? '' : (str_starts_with($path, rtrim($realBase, '/').'/') ? substr($path, strlen(rtrim($realBase, '/')) + 1) : null);
        $stack = [];
        $outside = null;
        $consumed = 0;

        foreach ($segments as $i => $segment) {
            if ($i > $last && $outside === null) {
                break;
            }

            $consumed = $i + 1;

            if ($outside !== null) {
                $outside .= '/'.$segment;
                $resolved = $real($outside);

                if ($resolved === null) {
                    return null;
                }

                $remainder = $under($resolved);

                if ($remainder === '' || ($remainder !== null && $segment === '..')) {
                    $stack = $remainder === '' ? [] : explode('/', $remainder);
                    $outside = null;
                }
            } elseif ($segment === '..') {
                $dir = $join($stack);

                if ($stack !== [] && @is_dir($dir) && ! @is_link($dir)) {
                    array_pop($stack);

                    continue;
                }

                $resolved = $real($dir.'/..');

                if ($resolved === null) {
                    return null;
                }

                $remainder = $under($resolved);
                $outside = $remainder === null ? $resolved : null;
                $stack = $remainder === null || $remainder === '' ? [] : explode('/', $remainder);
            } elseif ($segment !== '' && $segment !== '.') {
                $stack[] = $segment;
            }
        }

        $head = implode('/', $stack);

        if ($outside !== null || strpbrk($head, '*?') !== false) {
            return null;
        }

        $rest = ltrim(substr($pattern, strlen(implode('/', array_slice($segments, 0, $consumed)))), '/');

        return $head === '' || $rest === '' ? $head.$rest : $head.'/'.$rest;
    }

    /**
     * The readings excludeReadings() computes, for isExcludedPath() when no
     * walk has computed them since the last setter: a consumer that judges
     * files of its own (JavaScript, Blade) with no walk, or after
     * reconfiguring, still gets '/app/Http/*' and an absolute pattern
     * through a link to the base. Once per configuration, never per file.
     * The base is resolved outside the fence: getBasePath() may be
     * overridden, and a subclass's warnings must reach the host's handler.
     * The walk recomputes them itself, after its entries are spelled
     * (resolveRoots()).
     *
     * The readings count as computed before they are attempted, so one
     * that throws - a base on a stream wrapper whose url_stat() throws -
     * propagates from the first judgement, as a walk over that base throws,
     * and is not attempted again, a stat per file, until a setter asks.
     *
     * Once computed, only the readings this PR's resolution adds
     * (resolvedReadings()) are computed again, and only when the base made
     * absolute differs from the one they were computed for
     * ($resolvedBase): a relative base, or the working directory a base
     * never set falls back to, names another directory after a chdir().
     * An absolute base is its own absolute form (absoluteBaseOf()), so it
     * never asks for the working directory and never changes.
     *
     * Answers the base it resolved (getBasePath()), which isExcludedPath()
     * judges by rather than resolving it a second time. So a judgement
     * costs at most one getcwd() more than on master: none where the stored
     * base is absolute, as on master; one under a relative base, from
     * absoluteBaseOf() (master: none); one under the working-directory
     * fallback, getBasePath()'s here, as master's own getBasePath() call
     * (excludeRelativePath() is given the base, and asks for none).
     */
    private function ensureExcludeReadings(): string
    {
        $basePath = $this->getBasePath();

        if (! $this->excludeReadingsComputed) {
            $this->excludeReadingsComputed = true;
            $this->fenced(fn () => $this->excludeReadings($basePath));
        } elseif (self::absoluteBaseOf($basePath) !== $this->resolvedBase) {
            $this->fenced(fn () => $this->resolvedReadings($basePath));
        }

        return $basePath;
    }

    /**
     * $probe's answer, with every warning it raises swallowed: the fence
     * resolveRoots() puts round its whole step, for the few root stats the
     * walk makes outside it. Each caller fences only filesystem calls, never
     * an overridable method, so a subclass's own warnings still reach the
     * host's handler; and the handler is gone again before anything is
     * yielded.
     *
     * @template T
     *
     * @param \Closure(): T $probe
     *
     * @return T
     */
    private static function quietly(\Closure $probe): mixed
    {
        return QuietProbe::run($probe);
    }

    /**
     * Whether $path was already in $seen, adding it if not.
     *
     * @param array<string, true> $seen
     */
    private static function seenBefore(array &$seen, string $path): bool
    {
        $key = self::pathKey($path);

        if (isset($seen[$key])) {
            return true;
        }

        $seen[$key] = true;

        return false;
    }

    /**
     * The spelling two pathnames of one file share, for dedup only - what is
     * yielded and recorded keeps its own spelling. On Windows the scan root is
     * joined with '/' and the iterator appends '\', so the separators are
     * folded there. Not on POSIX, where '\' is a filename byte and 'a\b.php'
     * is a different file from 'a/b.php'.
     */
    private static function pathKey(string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): string
    {
        return $windows ? str_replace('\\', '/', $path) : $path;
    }

    /**
     * $fullPath with each segment below $basePath spelled the way its
     * directory lists it (#104), so 'App/http' under '/srv/p' walks as
     * '/srv/p/app/Http' where the disk folds case.
     *
     * Only the part below the base is touched: yielded paths must keep
     * starting with the base exactly as stored, or relativeTo() misses. A path
     * not under it - the base itself, or a scan root that ended up elsewhere -
     * comes back as given. Segments are rewritten left to right through
     * probedSpelling(): each is lstat()ed as typed, and its directory is
     * listed with scandir() and matched by listedSpelling() only where
     * mayBeSpelledOtherwise() says the volume may fold the name (#114). The
     * first one that cannot be matched (it names nothing, or its directory
     * cannot be searched) is kept as typed along with everything after it,
     * which is all a missing or unreachable entry needs - the walk records
     * it from there as before.
     *
     * So an entry typed as on disk, or naming nothing, costs a few lstat()
     * calls per segment and no listing where the volume does not fold its
     * names: ext4; case-sensitive APFS for an ASCII name with no 'K', ';'
     * or '`'; any volume but case-insensitive HFS+ for a name with no
     * letter and no other canonically equivalent spelling ('123', '€4').
     * That holds for a segment whose probes fit in 255 bytes: one longer
     * that lstat() cannot reach lists its directory (#155), as
     * mayBeSpelledOtherwise() says. Case-insensitive HFS+ also ignores
     * zero-width code points, so it lists every directory a probe reaches
     * there. On a case-insensitive
     * volume (default macOS) a lettered segment still lists its directory,
     * once per walk however many entries share it: only a listing tells a
     * name's stored case there. On Windows every segment is listed, as
     * before #114: NTFS also reaches 'name.', 'name ' and an 8.3 short name
     * as 'name', aliases no probe of the typed spelling can see.
     *
     * A directory that can be searched but not listed (0111) lists as [],
     * yet its names can still be stat'ed (#112). A segment there that names
     * something takes an earlier spelling the walk reached the same name in
     * under that directory, or is recorded as typed (unlistedSpelling() says
     * which spellings are one name; probedSpelling() records a segment it
     * keeps unlisted there the same way); so 'app/Providers' and
     * 'app/providers' meet in one root, the pathname dedup and the typed spellings apply as
     * for a listed directory, and the segments after it are respelled from
     * their own listings. The first spelling is not necessarily the on-disk
     * one, which cannot be read.
     *
     * A '.' or '..' segment stops the respelling too: it and everything
     * after it stay as typed, and nothing at or past it is listed, since
     * '<base>/..' may be outside open_basedir. The work is per entry and
     * segment, never per file.
     *
     * Separators are kept where they were typed. On Windows both '/' and '\'
     * separate, as in normaliseEntry(); on POSIX '\' is a filename byte.
     * The walk calls this only inside resolveRoots(), whose temporary error
     * handler keeps every warning these filesystem calls raise from the
     * host's handler; resolveRoots() says why. The calls are '@'-silenced
     * as well, for direct callers.
     */
    private function onDiskSpelling(string $basePath, string $fullPath, bool $windows = DIRECTORY_SEPARATOR === '\\'): string
    {
        $base = rtrim($basePath, '/\\');

        if (! str_starts_with($fullPath, $base.'/')) {
            return $fullPath;
        }

        /** @var list<string> $parts segments at even offsets, the separators between them at odd ones */
        $parts = preg_split($windows ? '#([/\\\\])#' : '#(/)#', substr($fullPath, strlen($base) + 1), -1, PREG_SPLIT_DELIM_CAPTURE);
        $dir = $base;
        $spelled = '';

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $spelled .= $part;

                continue;
            }

            // Nothing at or past a '.' or '..' is listed: '<base>/..' can lie
            // outside open_basedir, where even is_dir() warns.
            $name = $part === '.' || $part === '..' ? null : ($windows ? $this->segmentSpelling($dir, $part, true) : $this->probedSpelling($dir, $part, true));

            if ($name === null) {
                return $base.'/'.$spelled.implode('', array_slice($parts, $i));
            }

            $spelled .= $name;
            $dir .= '/'.$name;
        }

        return $base.'/'.$spelled;
    }

    /**
     * The name $part takes in $dir, listed once per walk: matched against
     * the listing (listedSpelling()), or, where $dir cannot be listed, by
     * what the entries already reached it as (unlistedSpelling(), #112).
     * Null when that cannot be told. Shared by entries and excludes;
     * $entry is true for an entry's segment.
     */
    private function segmentSpelling(string $dir, string $part, bool $entry = false): ?string
    {
        // A listable directory always lists '.' and '..', so [] is one that
        // cannot be listed.
        if (($this->listings[$dir.'/'] ??= self::listing($dir.'/')) === [] && $part !== '' && ($stat = @lstat($dir.'/'.$part)) !== false) {
            return $this->unlistedSpelling($dir, $part, $stat, $entry);
        }

        return self::listedSpelling(
            $part,
            $this->listings[$dir.'/'],
            static fn (string $name): ?string => self::fileIdentity($dir.'/'.$name),
            fn (): array => $this->normalForms[$dir.'/'] ??= $this->keptForms($dir.'/'),
            fn (): array => $this->normalForms[$dir."/\0"] ??= $this->keptForms($dir.'/', true),
            static fn (string $name): bool => self::mayHaveOtherNames($dir.'/'.$name),
            null,
            PHP_OS_FAMILY === 'Darwin' ? static fn (): bool => self::onApfs($dir) : null
        );
    }

    /**
     * The NFC forms of the listing held under $key in $listings, or with
     * $folded their caseless forms, taken from $keptForms while they were
     * made from exactly the same non-ASCII names (#197), and made and kept
     * there otherwise. Those names are compared every time, not only once
     * per walk: sameName() lists a directory at another moment of the
     * walk than the fence does, another instance may have kept the forms,
     * and either may find the directory changed. The entry moves to the
     * end of $keptForms, so the bound evicts the least recently used. A
     * listing with no non-ASCII name has no forms, and nothing is kept
     * for it: a vendor/ of 50,000 ASCII names reached by a KELVIN SIGN
     * segment would otherwise be held past the walk for nothing.
     *
     * @return array<string, string>
     */
    private function keptForms(string $key, bool $folded = false): array
    {
        $names = array_values(preg_grep('/[\x80-\xff]/', $this->listings[$key]) ?: []);
        $kept = self::$keptForms[$key] ?? null;
        unset(self::$keptForms[$key]);

        // Nothing to normalise or fold, so nothing worth keeping.
        if ($names === []) {
            return [];
        }

        if ($kept === null || $kept['names'] !== $names) {
            $kept = ['names' => $names, 'forms' => self::normalForms($names)];
        }

        if ($folded) {
            $kept['folds'] ??= self::caselessForms($kept['forms']);
        }

        self::$keptForms[$key] = $kept;

        if (count(self::$keptForms) > self::KEPT_FORMS) {
            unset(self::$keptForms[array_key_first(self::$keptForms)]);
        }

        return $folded ? $kept['folds'] : $kept['forms'];
    }

    /**
     * The name $segment takes in $dir, as segmentSpelling() answers it, but
     * with $dir listed only for a segment mayBeSpelledOtherwise() says the
     * volume may fold (#113, #114); null when that cannot be told. The gate
     * onDiskSpelling() and onDiskPattern() share.
     *
     * A '.', '..' or empty segment answers null without a stat, as does one
     * lstat() cannot reach: it is not there in any spelling the volume
     * folds to, or its directory cannot be searched (0444). A listing
     * answers no better: it matches nothing that cannot be stat'ed but the
     * name itself, listed in an unsearchable directory, and nothing below
     * that can be listed or stat'ed, so the path came out as typed from
     * there either way.
     *
     * A segment kept as typed in a directory that cannot be read (0111,
     * #112) is recorded under its identity in $unlistedSpellings, as
     * unlistedSpelling() records it there: a later spelling of the same
     * file must fold into this one rather than be walked a second time,
     * and meets the record in mayBeSpelledOtherwise(). is_readable() asks
     * that without a listing. Nothing is recorded for a readable
     * directory, where master recorded nothing either, so no later pattern
     * adopts a spelling the listing would not have given it.
     */
    private function probedSpelling(string $dir, string $segment, bool $entry = false): ?string
    {
        $identity = $segment === '.' || $segment === '..' || $segment === '' ? null : self::fileIdentity($dir.'/'.$segment);

        if ($identity === null) {
            return null;
        }

        if ($this->mayBeSpelledOtherwise($dir, $segment, $identity)) {
            return $this->segmentSpelling($dir, $segment, $entry);
        }

        if (self::unreadableDirectory($dir)) {
            $this->unlistedSpellings[$dir.'/'][$identity] = [$segment];
        }

        return $segment;
    }

    /**
     * $pattern with its literal leading segments spelled the way their
     * directories list them (#113), so the exclude 'App/Http/*' reads
     * 'app/Http/*' where the disk folds case and lists 'app'.
     *
     * Only the segments before the first one holding '*' or '?' are
     * respelled, segment by segment as onDiskSpelling() does, and the rest
     * is kept as written:
     * a wildcard segment names no one directory to list, so the 'HTTP' of
     * '?pp/HTTP/*' is not respelled here. matchesExcludePattern() folds
     * that part per file instead, on a near miss (#133), so the pattern
     * still covers 'Http'. A pattern with no wildcard is respelled in
     * full, as far as it exists. Segments are cut
     * at '/', the separator relative paths are matched with on every
     * platform (getRelativePath()).
     *
     * A relative pattern is read under the base path. An absolute one is
     * read under it only when it starts with the base path exactly as
     * stored and a '/', and only the part after that is respelled; the base
     * part is kept byte for byte. A miscased spelling of the base or a link
     * to it has already been rewritten to the base as stored by then
     * (patternUnderBase(), #132); anything else comes back as written, an
     * absolute pattern under a relative base included. So is whatever
     * cannot be matched ('..', a name that is not there).
     *
     * Each segment goes through probedSpelling(), as an entry's does, so a
     * directory is listed only for a segment mayBeSpelledOtherwise() says
     * the volume may fold: a pattern typed as on disk, or naming nothing,
     * costs a few lstat() calls rather than a listing per directory where
     * the volume does not fold its names, non-ASCII ones included (#114),
     * unless a segment's probe is longer than 255 bytes (#155).
     * On a case-insensitive volume a lettered segment still lists its
     * directory, once per walk, for the reason onDiskSpelling() gives.
     * Called only from excludeReadings(), under fenced(): by the walk after
     * its entries, for the reasons resolveRoots() gives, or once per
     * configuration with no walk (ensureExcludeReadings()).
     */
    private function onDiskPattern(string $basePath, string $pattern): string
    {
        $literal = self::literalPrefix($pattern);
        $root = rtrim($basePath, '/\\');
        $absolute = str_starts_with($literal, '/');

        if ($absolute ? ! str_starts_with($literal, $root.'/') : $literal === '') {
            return $pattern;
        }

        $rest = $absolute ? substr($literal, strlen($root) + 1) : $literal;

        $segments = explode('/', $rest);
        $dir = $root;

        foreach ($segments as $i => $segment) {
            $name = $this->probedSpelling($dir, $segment);

            if ($name === null) {
                break;
            }

            $segments[$i] = $name;
            $dir .= '/'.$name;
        }

        return ($absolute ? $root.'/' : '').implode('/', $segments).substr($pattern, strlen($literal));
    }

    /**
     * The part of $pattern a directory can be looked up for: everything
     * before its first '*' or '?', cut back to the last '/' before it, or
     * the whole pattern when it has no wildcard. '' when the first segment
     * already holds one.
     */
    private static function literalPrefix(string $pattern): string
    {
        $literal = substr($pattern, 0, strcspn($pattern, '*?'));

        if ($literal !== $pattern) {
            $literal = substr($literal, 0, (int) strrpos($literal, '/'));
        }

        return $literal;
    }

    /**
     * The part below the base of an exclude pattern with a leading '/', when
     * it is read project-relative the way a configured path is (scanRoot(),
     * #131), or null when it is not.
     *
     * A leading '/' on an entry means the project ('/app' walks
     * '<base>/app'), but an exclude was only ever matched as written, so
     * '/app/Http/*' covered no file below '<base>/app' beside the entry
     * '/app' or 'app'. As for an entry, the string alone cannot decide:
     * under a Docker-style base '/app', '/app/Http/*' may mean the base's
     * own 'Http' directory. So it reads project-relative only when its
     * literal prefix (literalPrefix()) joined onto the base names something,
     * as scanRoot() lets the join win whenever it exists; otherwise it stays
     * absolute exactly as before. With no literal prefix ('/*.php') there is
     * nothing to look for, and it stays as written.
     *
     * resolveRoots() keeps the part it answers bare, in
     * $projectRelativeExcludePatterns, matched against the relative path
     * alone. Matched against the pathname too, 'x/a/*' under the relative
     * base 'x' would also cover 'x/a/F.php', the base's own 'a' directory;
     * written under the base as stored ('x/x/a/*'), it would also match the
     * relative path of '<base>/x/x/a/...'. Kept bare, the base is never
     * written into a pattern, so a '*' in it cannot act as a wildcard.
     * Called only from excludeReadings(), under fenced(), whose handler
     * swallows the warning open_basedir raises for a probe outside it (#106);
     * file_exists() answers false for a NUL byte. One probe per pattern per
     * walk, or per configuration with no walk (ensureExcludeReadings()),
     * never per file, and none for a relative pattern, so the stock
     * excludes cost nothing.
     */
    private static function projectRelativePattern(string $basePath, string $pattern): ?string
    {
        $literal = self::literalPrefix($pattern);
        $joined = PathHelper::join($basePath, $literal);

        if (! str_starts_with($literal, '/') || $joined === PathHelper::join($basePath, '') || ! @file_exists($joined)) {
            return null;
        }

        return ltrim($pattern, '/');
    }

    /**
     * An absolute exclude pattern written through another spelling of the
     * base (#132), rewritten under the base as stored, for the walk to match
     * beside the pattern as written. Anything else comes back unchanged.
     *
     * '<T>/PROJ/app/Http/*' under the base '<T>/proj' on a case-insensitive
     * volume, the reverse, or '<T>/projlink/app/Http/*' through a link to
     * it. The prefixes of the literal prefix (literalPrefix()), cut at '/',
     * are tried shortest
     * first, and the first that is the base by realpath() or by device and
     * inode (sameDirectory(), as remainderUnderBase() finds an absolute
     * entry's base) is replaced by the base as stored, the rest of the
     * pattern kept byte for byte, wildcard tail included. One whose rest
     * holds a '..' segment does not end the search: '<T>/projlink/../proj'
     * is tried next. This is deliberately not remainderUnderBase(), which
     * the patterns were once routed through and which review reverted: it
     * normalises its remainder and splits on '\' as well, and in a glob on
     * POSIX '\' is a filename byte, so 'projlink\app/*' was read as below the
     * link; and under a relative base it claimed patterns the walk's
     * relative paths could then match one level too deep ('p/app/Http/*'
     * under the base 'p' covered 'p/p/app/Http/...'). So only '/' separates,
     * and a relative base - or a Windows one, whose absolute patterns
     * start with a drive letter onDiskPattern() does not read either - is
     * left alone. So is a base holding '*' or '?': written into the
     * pattern it would match as a wildcard ('<T>/p*q/app/Http/*' covering
     * '<T>/p*q/sub/q/app/Http/...'), and a glob here has no escape. A
     * pattern already starting with the base as stored needs none of this.
     *
     * Called only from excludeReadings(), under fenced(), whose handler
     * swallows every warning the probes raise - open_basedir refuses a realpath() outside
     * it, the base's own included (#106) - so a refused probe answers false
     * and the pattern stays as written. realpath() throws for a NUL byte
     * rather than warn (#105), so such a pattern or base never reaches it.
     * Once per pattern per walk, or per configuration with no walk
     * (ensureExcludeReadings()), never per file, and no probe at all for a
     * relative pattern.
     */
    private static function patternUnderBase(string $basePath, string $pattern): string
    {
        $literal = self::literalPrefix($pattern);
        $root = rtrim($basePath, '/\\');

        if (! str_starts_with($literal, '/') || ! str_starts_with($root, '/') || str_starts_with($literal.'/', $root.'/') || strpbrk($root, '*?') !== false
            || str_contains($pattern, "\0") || str_contains($root, "\0")) {
            return $pattern;
        }

        $realBase = @realpath($root);

        if ($realBase === false) {
            return $pattern;
        }

        preg_match_all('#/#', $literal, $separators, PREG_OFFSET_CAPTURE);

        foreach ([...array_column($separators[0], 1), strlen($literal)] as $offset) {
            $rest = substr($pattern, $offset);
            $realPrefix = $offset > 0 ? @realpath(substr($pattern, 0, $offset)) : false;

            if ($realPrefix !== false && ($realPrefix === $realBase || self::sameDirectory($realPrefix, $realBase))
                && ! in_array('..', explode('/', $rest), true)) {
                return $root.$rest;
            }
        }

        return $pattern;
    }

    /**
     * The bare readings of an exclude pattern with a leading '/' that
     * resolves to somewhere under the base (#185, #186, #187), for
     * $resolvedExcludePatterns: the part of the base its literal
     * prefix (literalPrefix()) names, found by
     * resolvedRemainderUnderBase(), followed by the rest of the pattern
     * byte for byte, wildcard tail included.
     *
     * patternUnderBase() rewrites an absolute pattern only where one of its
     * prefixes is the base itself, and never under a relative base, and
     * projectRelativePattern() keeps a '..' in what it reads. So
     * '<T>/proj/app/Http/*' under the relative base 'proj' (#185),
     * '<T>/httplink/*' through a link to '<base>/app/Http', which the walk
     * reaches as '<base>/app/Http' (scanRoot(), #186), and
     * '<T>/proj/../proj/app/Http/*', '<T>/proj/../projlink/app/Http/*' and
     * the project-relative '/../proj/app/Http/*' (#187) all excluded
     * nothing. Each reads 'app/Http/*' here.
     *
     * Two readings are tried, as a configured path is read both ways: the
     * pattern as absolute, and, where its literal prefix has a '..'
     * segment, as project-relative, joined onto the base. Without a '..'
     * the project-relative reading is projectRelativePattern()'s already.
     * Under an absolute base, a literal prefix that already starts with the
     * base as stored and has no '..' needs no probe: its part below the
     * base is read off the string. The walk's pathnames match the pattern
     * as written, but a consumer's path relative to the base
     * ('app/Http/H.php') only matches a bare reading, and the base as
     * stored must cover at least what a link to it covers (#185 review);
     * under the root base every absolute pattern is such a one.
     *
     * Only additive: excludeReadings() keeps every reading it had, each
     * matched as before, so nothing excluded before stops being excluded.
     * Kept bare, as projectRelativePattern()'s reading is, for its
     * reasons: a relative base never has its name written into a pattern,
     * and a base holding '*' never acts as a wildcard. Unlike that
     * reading, matched only against a path's spelling under the base
     * (baseRelativePath()), never against a path outside it, which
     * excludeRelativePath() answers as given: '<T>/projlink/*' reads '*', which
     * would otherwise cover every path anywhere, and '..' readings would
     * reach above the base. A remainder holding '*' or '?' (an on-disk name reached
     * through a link) is refused for the same reason, since a glob has no
     * escape: 'a*b/*' would also cover 'aXb'. The project-relative reading
     * must name something below the base, never the base itself: '/./*'
     * and '/x/../*' read that way are '*', every file, as
     * projectRelativePattern() refuses for '//*'. The absolute one may name
     * the base, as '<T>/projlink/*' covers every file in it already under
     * an absolute base. A reading that comes out empty - a pattern with no
     * wildcard naming the base - names no file and is dropped.
     *
     * Only '/' separates, as in patternUnderBase(), whose doc comment says
     * why: in a glob on POSIX '\' is a filename byte. On Windows
     * resolvedRemainderUnderBase() answers null, so nothing changes there.
     * Called only from excludeReadings(), under fenced(); two realpath()
     * probes at most per prefix, once per pattern per walk or per
     * configuration, never per file, and none for a relative pattern, so
     * the stock excludes cost nothing.
     *
     * @return list<string>
     */
    private static function resolvedPatternReadings(string $basePath, string $pattern): array
    {
        $literal = self::literalPrefix($pattern);

        if (! str_starts_with($literal, '/')) {
            return [];
        }

        $root = rtrim($basePath, '/\\');
        $tail = substr($pattern, strlen($literal));
        $dotDot = in_array('..', explode('/', $literal), true);
        $remainders = [];

        if (! $dotDot && str_starts_with($basePath, '/') && str_starts_with($literal.'/', $root.'/')) {
            $remainders[] = ltrim(substr($literal, strlen($root)), '/');
        } else {
            $remainders[] = self::resolvedRemainderUnderBase($basePath, $literal);
        }

        if ($dotDot && ($remainder = self::resolvedRemainderUnderBase($basePath, ltrim($literal, '/'))) !== '') {
            $remainders[] = $remainder;
        }

        $readings = [];

        foreach ($remainders as $remainder) {
            if ($remainder === null || strpbrk($remainder, '*?') !== false) {
                continue;
            }

            $reading = $remainder === '' ? ltrim($tail, '/') : $remainder.$tail;

            if ($reading !== '') {
                $readings[] = $reading;
            }
        }

        return array_values(array_unique($readings));
    }

    /**
     * The part of the base that $literalDir names, '' for the base itself,
     * or null when it names nothing, nothing under the base, or cannot be
     * probed. An absolute $literalDir is read as given, a relative one
     * joined onto the base (PathHelper::join()). The base is resolved
     * against the working directory when relative, as the walk resolves it.
     *
     * Its prefixes, cut at '/', are tried shortest first, and the first that
     * is the base - by realpath(), or by device and inode (sameDirectory())
     * on a case-insensitive volume, where realpath() keeps the case it was
     * given - leaving a rest with no '..' segment answers that rest as
     * written (remainderBelow()). Only when none does is the whole of
     * $literalDir resolved, and its real path asked the same way, so the
     * base is found among its ancestors by identity too: under the base
     * '<T>/PROJ' the link '<T>/httplink' resolves to '<T>/proj/app/Http',
     * which no string comparison places under it, and neither does the
     * base '<T>/proj' a link to '<T>/PROJ/app/Http' (#186). Whole segments
     * only, so '<T>/project2' is not under '<T>/proj'.
     * This is the order remainderUnderBase() gives an entry, for its reason:
     * resolving the whole path first resolves every link inside the base
     * too, so '<base>/applink/Http' would come back as 'app/Http' and an
     * exclude written against a link would also cover what it links to.
     *
     * Only '/' separates, as for patternUnderBase(); a real path that does
     * not start with '/' (Windows, 'C:\...') answers null. A path or base
     * holding a NUL byte names nothing, and realpath() throws for it rather
     * than warn (#105), so it answers null before any probe. Every probe is
     * '@'-silenced; callers run it under fenced(), whose handler swallows
     * the warning open_basedir raises for a probe outside it (#106), which
     * then answers null too. Pure in the sense that it keeps nothing, so it
     * can serve any caller with a literal directory to place under the base.
     */
    private static function resolvedRemainderUnderBase(string $basePath, string $literalDir): ?string
    {
        if (str_contains($basePath, "\0") || str_contains($literalDir, "\0")) {
            return null;
        }

        $path = str_starts_with($literalDir, '/') ? $literalDir : PathHelper::join($basePath, $literalDir);
        $realBase = @realpath($basePath);

        if ($realBase === false || ! str_starts_with($realBase, '/')) {
            return null;
        }

        $remainder = self::remainderBelow($path, $realBase);

        if ($remainder !== null) {
            return $remainder;
        }

        $real = @realpath($path);

        return $real === false ? null : self::remainderBelow($real, $realBase);
    }

    /**
     * What follows the first prefix of $path, cut at '/' and tried
     * shortest first, that is the directory $realBase (already resolved) by
     * realpath() or by device and inode (sameDirectory()), provided it
     * holds no '..' segment; null when no prefix is. One realpath() per
     * prefix, and two stat()s for one that is not the base by string.
     * Only for resolvedRemainderUnderBase(), which says why.
     */
    private static function remainderBelow(string $path, string $realBase): ?string
    {
        preg_match_all('#/#', $path, $separators, PREG_OFFSET_CAPTURE);

        foreach ([...array_column($separators[0], 1), strlen($path)] as $offset) {
            $realPrefix = @realpath($offset > 0 ? substr($path, 0, $offset) : '/');
            $rest = ltrim(substr($path, $offset), '/');

            if ($realPrefix !== false && ($realPrefix === $realBase || self::sameDirectory($realPrefix, $realBase))
                && ! in_array('..', explode('/', $rest), true)) {
                return $rest;
            }
        }

        return null;
    }

    /**
     * Whether $segment, a name in $dir with lstat() identity $identity, may
     * be spelled otherwise on disk, so that $dir has to be listed to tell -
     * the test that keeps probedSpelling() from listing directories that
     * cannot change the path. Listing every directory on every entry's path
     * and every pattern's prefix cost a walk a whole directory each, on
     * every filesystem: one file in a 60k-entry 'big' took 0.14-0.5 s per
     * walk, 0.0002 s with ten siblings (#113, #114).
     *
     * The segment is its own on-disk spelling unless a probe finds the
     * volume folding it, or an entry already reached the same file below a
     * directory that cannot be listed under another spelling
     * (unlistedSpelling(), #112). The probes lstat() spellings of the name,
     * never its siblings:
     *
     * - its ASCII case variant (as listedSpelling() tries it). A volume that
     *   folds any case folds ASCII case, so for a name with an ASCII letter
     *   this one probe settles case, Unicode case included;
     * - a non-ASCII name's NFC and NFD forms, where they differ from it. A
     *   normalisation-insensitive volume (APFS, case-sensitive or not)
     *   reaches the same file under every form, so the probe finds it
     *   folding whenever the name is not already in both; NFC 'café' typed
     *   as on disk still lists on APFS, which cannot say whether it stores
     *   the NFC or the NFD bytes, but not on ext4;
     * - its HFS+ form (hfsForm()): HFS+ stores and looks names up in NFD
     *   but keeps some code points as they are, so 'U+F900 U+AC00' is
     *   stored as 'U+F900 U+1100 U+1161', which neither normal form
     *   reaches there;
     * - for a name already in both forms, one other canonically equivalent
     *   spelling (canonicalAlternative()): 'K1' with KELVIN SIGN for
     *   'K1', U+F900 for U+8C48, its combining marks out of order. The
     *   on-disk bytes may be such a spelling, which neither normal form
     *   reaches, and on a normalisation-insensitive volume any equivalent
     *   spelling reaches the file, so one probe tells whether the volume
     *   folds it. An ASCII name has one only for 'K', ';' and '`', so it
     *   needs no ext-intl;
     * - for a non-ASCII name with no ASCII letter whose Unicode case
     *   mbstring can read ('ω1', not '€4'), its Unicode case variants, and
     *   whether the volume folds case at all (foldsCase()): a variant from
     *   mb_strtoupper() is not always the one the volume folds to ('ß'
     *   uppercases to 'SS').
     *
     * Every segment, an entry's or a pattern's, is also probed with ZERO
     * WIDTH NON-JOINER in front: case-insensitive HFS+ ignores the
     * zero-width code points (U+200C-200F, U+202A-202E, U+206A-206F,
     * U+FEFF) in every comparison, so '12' reaches an on-disk '1 U+200C 2'
     * and the probe reaches the file there, and nowhere else. An ASCII
     * pattern segment used to skip it, kept as typed after its case probe
     * (#113), so the exclude 'src/12/*' missed that on-disk name (#157);
     * the probe costs one lstat(), and a listing only on that volume.
     *
     * A probe lstat() cannot reach answers no, unless it is longer than
     * 255 bytes: APFS and HFS+ look up 255 UTF-16 units at most, ext4 255
     * bytes, so such a spelling may fail only for its length - the NFD of
     * a 227-character NFC Hangul name, a 255-unit name with ZERO WIDTH
     * NON-JOINER in front - and the directory is listed to tell, as before
     * #114 (#155). The threshold is in bytes, Linux's NAME_MAX. Only a
     * name near it pays that listing: one past 252 bytes, whose ZERO WIDTH
     * NON-JOINER probe is 3 bytes longer, or one a probe lengthens further
     * - a normal form of a non-ASCII name, or the KELVIN SIGN, GREEK
     * QUESTION MARK and GREEK VARIA spelling of an ASCII one, 3, 2 and 3
     * bytes for each 'K', ';' and '`', so 130 'K's lists.
     *
     * A name with no letter and no other spelling has nothing to fold.
     * Where a form cannot be read - no ext-intl (IntlChar included: a
     * userland Normalizer alone cannot say what HFS+ keeps), no mbstring
     * ($mbstring is false in tests only), a name that is not valid UTF-8 -
     * a non-ASCII name answers yes, as every one did before #114.
     *
     * So on a volume that does not fold the name - ext4, case-sensitive
     * APFS for an ASCII name with no 'K', ';' or '`', any volume but
     * case-insensitive HFS+ for '123' - a segment typed as on disk whose
     * probes fit in 255 bytes costs a few lstat() calls and no listing. On
     * a case-insensitive volume (default macOS, Windows) every lettered
     * segment still lists its directory, once per walk: PHP has no portable
     * way to read a name's stored case but to list it.
     *
     * Below a directory that cannot be listed, the spelling
     * probedSpelling() records folds a later spelling of the same file into
     * the first whatever the probes said. onDiskSpelling() asks none of
     * this on Windows, whose aliases no probe of the typed name sees.
     */
    private function mayBeSpelledOtherwise(string $dir, string $segment, string $identity, ?bool $mbstring = null): bool
    {
        $other = strtolower($segment) !== $segment ? strtolower($segment) : strtoupper($segment);
        // A probe lstat() cannot reach that is longer than 255 bytes may just
        // be too long for the volume to look up, which tells nothing (#155).
        $same = static fn (string|false $name): bool => $name === false
            || ($name !== $segment && (($probed = self::fileIdentity($dir.'/'.$name)) === $identity || ($probed === null && strlen($name) > 255)));

        // ZERO WIDTH NON-JOINER: case-insensitive HFS+ ignores it, and the
        // other zero-width code points, in every name it compares.
        if ($same($other) || $same("\u{200C}".$segment) || array_diff($this->unlistedSpellings[$dir.'/'][$identity] ?? [], [$segment]) !== []) {
            return true;
        }

        if (preg_match('/[\x80-\xff]/', $segment) !== 1) {
            return $same(strtr($segment, self::ASCII_SINGLETONS));
        }

        if (! class_exists(\Normalizer::class) || ! class_exists(\IntlChar::class) || ! ($mbstring ?? function_exists('mb_strtolower')) || preg_match('//u', $segment) !== 1) {
            return true;
        }

        $nfc = \Normalizer::normalize($segment);
        $nfd = \Normalizer::normalize($segment, \Normalizer::FORM_D);
        $cases = array_diff([mb_strtolower($segment, 'UTF-8'), mb_strtoupper($segment, 'UTF-8')], [$segment]);

        return $same($nfc)
            || $same($nfd)
            || $same(self::hfsForm($segment))
            || ($nfc === $segment && $nfd === $segment && $same(self::canonicalAlternative($segment)))
            || ($other === $segment && $cases !== [] && (array_filter($cases, $same) !== [] || $this->volumeFoldsCase($dir)));
    }

    /**
     * A spelling of $segment, a valid UTF-8 name, that is canonically
     * equivalent to it but differs from it, or $segment itself when there
     * is none (#114). Called only with ext-intl loaded.
     *
     * A name both NFC and NFD has another equivalent spelling only where a
     * piece of it is what a canonical singleton or composition exclusion
     * normalises to ('K' for KELVIN SIGN, U+8C48 for U+F900), or where two
     * of its combining marks with different combining classes stand next to
     * each other and can swap. The first such piece is replaced by its
     * source (canonicalSources()), else the first such pair is swapped. A
     * name in neither normal form is already caught by those forms' probes,
     * so mayBeSpelledOtherwise() asks only for one in both; and a name with
     * no character CANONICAL_TARGET_CHARS lists has no piece to replace, so
     * the table is not built for it.
     */
    private static function canonicalAlternative(string $segment): string
    {
        if (preg_match(self::CANONICAL_TARGET_CHARS, $segment) === 1 && ($alternative = strtr($segment, self::canonicalSources())) !== $segment) {
            return $alternative;
        }

        /** @var list<string> $chars */
        $chars = preg_split('//u', $segment, -1, PREG_SPLIT_NO_EMPTY);

        for ($i = 1; $i < count($chars); $i++) {
            // NFD puts two marks in order only where their classes differ
            // and neither is a starter: then the swapped pair is equivalent.
            if ($chars[$i - 1] !== $chars[$i] && \Normalizer::normalize($chars[$i].$chars[$i - 1], \Normalizer::FORM_D) === $chars[$i - 1].$chars[$i]) {
                [$chars[$i - 1], $chars[$i]] = [$chars[$i], $chars[$i - 1]];

                return implode('', $chars);
            }
        }

        return $segment;
    }

    /**
     * $segment, a valid UTF-8 name, in the form HFS+ stores and looks names
     * up in (#114): NFD as HFS+'s table, frozen at Unicode 3.2, computes it.
     * 'U+F900 U+AC00' is stored as 'U+F900 U+1100 U+1161', which neither
     * its NFC nor its NFD reaches there, since both turn U+F900 into U+8C48.
     * Called only with ext-intl loaded.
     *
     * HFS+ never decomposes the blocks HFS_KEPT_BLOCKS lists, nor any code
     * point above the BMP or assigned after Unicode 3.2 (Balinese), and it
     * treats a combining mark from those two last groups as a starter that
     * never moves (U+0656, U+1DC2, U+1D165), as images of both HFS+
     * variants show. Each such code point is kept as it is and cuts the
     * name: every one NFD would decompose is a starter (a test checks it),
     * and NFD never orders marks across a starter, so the pieces between
     * them are normalised on their own and their marks ordered as HFS+
     * orders them, the 3.2 marks in the kept blocks (U+20D7) included.
     * Elsewhere the form is canonically equivalent to the name: it reaches
     * the same file only on a volume that folds normalisation, where the
     * NFD probe already did.
     */
    private static function hfsForm(string $segment): string
    {
        $nfd = static fn (string $piece): string => \Normalizer::normalize($piece, \Normalizer::FORM_D) ?: $piece;
        $form = '';
        $piece = '';

        /** @var list<string> $chars */
        $chars = preg_split('//u', $segment, -1, PREG_SPLIT_NO_EMPTY);

        foreach ($chars as $char) {
            $code = (int) mb_ord($char, 'UTF-8');
            // Unknown to HFS+'s Unicode 3.2 table: decomposed and ordered by
            // it as a starter would be, not at all.
            $unknown = $code >= 0x10000 || version_compare(implode('.', \IntlChar::charAge($code) ?? []), '3.2.0.0', '>');
            $kept = $unknown || array_filter(self::HFS_KEPT_BLOCKS, static fn (array $block): bool => $code >= $block[0] && $code <= $block[1]) !== [];

            if (($kept && $nfd($char) !== $char) || ($unknown && \IntlChar::getCombiningClass($code) !== 0)) {
                $form .= $nfd($piece).$char;
                $piece = '';
            } else {
                $piece .= $char;
            }
        }

        return $form.$nfd($piece);
    }

    /**
     * For each string some code point normalises to under NFC other than
     * itself, one such code point (#114): KELVIN SIGN for 'K', U+F900 for
     * U+8C48, U+0958 for its two-character NFC. Built once per process
     * from CANONICAL_SOURCE_BLOCKS, about 9,000 normalize() calls (tens of
     * milliseconds with ext-intl, several times that with a userland
     * Normalizer), and only for a non-ASCII name the volume was not already
     * found folding, in both normal forms, holding a character
     * CANONICAL_TARGET_CHARS lists. Called only where Normalizer exists.
     *
     * @return array<string, string>
     */
    private static function canonicalSources(): array
    {
        if (self::$canonicalSources === null) {
            self::$canonicalSources = [];

            foreach (self::CANONICAL_SOURCE_BLOCKS as [$first, $last]) {
                for ($code = $first; $code <= $last; $code++) {
                    $char = (string) mb_chr($code, 'UTF-8');
                    $form = \Normalizer::normalize($char);

                    if (is_string($form) && $form !== $char) {
                        self::$canonicalSources[$form] ??= $char;
                    }
                }
            }
        }

        return self::$canonicalSources;
    }

    /**
     * The spelling $segment, a name in $dir that $stat (its lstat()) says
     * exists, takes when $dir cannot be listed (#112): an earlier spelling
     * of the same file under $dir that the filesystem folds it to, or else
     * $segment itself, recorded for the entries after it.
     *
     * A directory has one name and a file with one link has one name, so
     * there the same identity is the same name, however it is folded -
     * Unicode case and normalisation included. A link to a directory counts
     * as a directory, since the walk descends into it. A file with more
     * links may be reached under names the filesystem keeps apart, so it is
     * folded only where unlistedNamesFold() says the two spellings are one
     * name: its own other cases may be further links. That is a spelling
     * differing only in normal form on macOS (#278, #301), or a case variant
     * where the volume folds case - asked of a lettered directory above
     * $dir, or one a listable directory on the volume holds (foldsCase(),
     * #280), or, where neither tells ('/Volumes/ci/123456/2'), of the
     * file's own case spellings (linksFoldCase(), #193).
     *
     * A case variant is an ASCII one or, where ext-intl and mbstring are
     * loaded and both spellings are valid UTF-8, one with the same
     * caseForm() (caseVariants(), #194): 'Éx.php' and 'éx.php', or the NFC
     * and NFD 'café.php'. That takes a volume that folds case to fold
     * Unicode case and normalisation too, as APFS, HFS+ and ext4 casefold
     * do, which only a listing could prove (mayBeSpelledOtherwise() already
     * relies on the same rule); on a volume that keeps case, such as
     * case-sensitive APFS, the spellings stay apart as before but for
     * normal form on macOS. caseForm() folds only what HFS+, the narrowest
     * of them, folds, rather than full case folding (caselessForm()): HFS+
     * keeps 'ς' and 'σ', or 'K' and KELVIN SIGN, apart, so they may be two
     * links. Where $dir is known to be on APFS (onApfs()), full case folding
     * decides, as it does there ('ß' and 'ss', #300); elsewhere, where the
     * volume is not case-insensitive HFS+, simple case folding decides as
     * well (simpleCaseForm(), #279).
     *
     * A file's extension is folded like the rest of its name (#128), so
     * 'views/V.blade.php' and 'views/v.blade.PHP' walk one file once. Since
     * shouldAnalyzeFile() judges the extension byte for byte, and so do
     * consumers that filter the walk by an extension of their own ('js'),
     * the spelling kept has a lowercase extension whenever an entry typed
     * one (lowercaseExtension()): an entry ($entry) whose extension is
     * lowercase takes over from an earlier spelling whose extension is
     * not, in the record too, and sets $unlistedRespelled so resolveRoots()
     * spells the earlier entries again. So 'x.php' after 'X.PHP', or
     * 'app.js' after 'App.JS', is walked as before rather than folded into
     * a name a byte-exact test drops. Otherwise the first spelling is
     * kept. A pattern's segment
     * never takes over: it adopts the entry's spelling, as it does below
     * a listable directory, so an exclude naming the file in either case
     * applies.
     *
     * $folds replaces volumeFoldsCase() in tests only.
     *
     * @param array{dev: int, ino: int, nlink: int} $stat
     * @param (\Closure(string): bool)|null $folds
     */
    private function unlistedSpelling(string $dir, string $segment, array $stat, bool $entry = false, ?\Closure $folds = null): string
    {
        $identity = $stat['dev'].':'.$stat['ino'];
        $isDir = @is_dir($dir.'/'.$segment);

        foreach ($this->unlistedSpellings[$dir.'/'][$identity] ?? [] as $spelling) {
            if ($isDir || $spelling === $segment) {
                return $spelling;
            }

            if ($stat['nlink'] === 1 || self::unlistedNamesFold($dir, $spelling, $segment, $stat, $folds ?? $this->volumeFoldsCase(...))) {
                if ($entry && self::lowercaseExtension($segment) && ! self::lowercaseExtension($spelling)) {
                    $this->unlistedSpellings[$dir.'/'][$identity] = array_map(static fn (string $seen): string => $seen === $spelling ? $segment : $seen, $this->unlistedSpellings[$dir.'/'][$identity]);
                    $this->unlistedRespelled = true;

                    return $segment;
                }

                return $spelling;
            }
        }

        $this->unlistedSpellings[$dir.'/'][$identity][] = $segment;

        return $segment;
    }

    /**
     * Whether $name's extension (SplFileInfo::getExtension()) has no ASCII
     * uppercase letter: the spelling a byte-exact extension test is written
     * in - shouldAnalyzeFile()'s 'php', a consumer's own 'js' (#128). A name
     * with no extension answers yes.
     */
    private static function lowercaseExtension(string $name): bool
    {
        $extension = (new SplFileInfo($name))->getExtension();

        return strtolower($extension) === $extension;
    }

    /**
     * Whether $a and $b, two spellings of one file, differ only in what
     * every case-insensitive volume in scope folds (#194): ASCII case
     * (strcasecmp()), or else the same caseForm(). The case variants
     * unlistedNamesFold() folds below a directory that cannot be listed
     * wherever the volume folds case.
     */
    private static function caseVariants(string $a, string $b): bool
    {
        return strcasecmp($a, $b) === 0 || (($form = self::caseForm($a)) !== null && $form === self::caseForm($b));
    }

    /**
     * Whether $a and $b, two spellings of one file in $dir that $stat (its
     * lstat()) says has more than one link, are one name there, where $dir
     * cannot be listed to tell: what unlistedSpelling() folds for the walk
     * and sameName() for an exclude, so both agree.
     *
     * - Spellings that differ only in normal form, with the same hfsForm()
     *   (NFC and NFD 'café.php'), are one name on macOS ($darwin), case
     *   folding or not (#278): APFS and HFS+, case-sensitive or not, all
     *   fold normal form, so on case-sensitive APFS the two were walked
     *   twice. hfsForm() rather than NFC, since HFS+ keeps KELVIN SIGN and
     *   the rest of HFS_KEPT_BLOCKS apart from what they normalise to;
     *   where $dir is on APFS (onApfs()), which folds those too, the same
     *   NFD is enough (#301).
     *   Elsewhere no volume is known to, so they fold only with case below.
     *   A volume mounted on macOS that keeps normal form apart (a network
     *   share) could hold them as two links of one file; that risk is
     *   accepted, as #194 accepted it for a volume that folds case.
     * - Case variants (caseVariants(): ASCII case, or the same caseForm(),
     *   HFS+'s case table, #194) are one name where the volume folds case:
     *   asked of a lettered directory (foldsCase(), $folds) or, where none
     *   tells, of the file's own case spellings (linksFoldCase(), #193).
     *   Where $dir is on APFS, spellings with the same caselessForm() are
     *   case variants too (#300): case-insensitive APFS folds case fully
     *   ('ß' and 'ss', a ligature and its letters), and takes two names for
     *   one exactly where those forms are equal, as images of it show.
     * - Where it folds case and is not case-insensitive HFS+, spellings with
     *   the same simpleCaseForm() are one name too (#279): a final and a
     *   medial sigma, 'ΆΣ' and 'άς', and Deseret capitals and small letters,
     *   which HFS+'s table keeps apart. This decides only off macOS, and for
     *   a directory there that onApfs() does not recognise.
     *   Case-insensitive HFS+ ignores ZERO WIDTH NON-JOINER in every name
     *   it compares (as mayBeSpelledOtherwise() relies on), and APFS does not,
     *   as images of it show: where the name reaches the file with one in
     *   front, the volume is taken for HFS+, and its table alone decides. An
     *   ext4 casefold directory on a kernel that drops default-ignorable code
     *   points is taken for HFS+ too, which only keeps those pairs apart
     *   there. HFS+'s table also decides where that probe is longer than 255
     *   bytes and reaches nothing, which may be its length alone, as
     *   mayBeSpelledOtherwise() reads it (#155): a 255-unit name on HFS+ has a
     *   256-unit probe, and simple folding walked its two links once. Simple
     *   folding keeps 'ß' and 'ss' apart, so on APFS it is narrower than the
     *   volume, never wider.
     *
     * $folds stands in for volumeFoldsCase(), $apfs for onApfs(), and
     * $mbstring is false in tests only; $darwin is the host's family.
     *
     * @param array{dev: int, ino: int, nlink: int} $stat
     * @param \Closure(string): bool $folds
     */
    private static function unlistedNamesFold(string $dir, string $a, string $b, array $stat, \Closure $folds, bool $darwin = PHP_OS_FAMILY === 'Darwin', ?bool $mbstring = null, ?bool $apfs = null): bool
    {
        $unicode = $darwin && self::unicodeReadable($a, $mbstring) && self::unicodeReadable($b, $mbstring);

        if ($unicode && self::hfsForm($a) === self::hfsForm($b)) {
            return true;
        }

        // One name on case-insensitive APFS: equal NFDs have equal caseless
        // forms, so this covers both questions with one stat().
        $caseless = $unicode && self::caselessForm($a) === self::caselessForm($b) && ($apfs ?? self::onApfs($dir));

        if ($caseless && \Normalizer::normalize($a, \Normalizer::FORM_D) === \Normalizer::normalize($b, \Normalizer::FORM_D)) {
            return true;
        }

        $variants = $caseless || self::caseVariants($a, $b);
        $simple = ! $variants && ($form = self::simpleCaseForm($a, $mbstring)) !== null && $form === self::simpleCaseForm($b);

        if (! $variants && ! $simple) {
            return false;
        }

        if (! $folds($dir) && ! self::linksFoldCase($dir, [$b, $a], $stat)) {
            return false;
        }

        // A probe lstat() cannot reach that is longer than 255 bytes may just
        // be too long for the volume to look up (#155): unsure, so HFS+.
        $probe = "\u{200C}".$a;
        $probed = self::fileIdentity($dir.'/'.$probe);

        return $variants || ($probed !== $stat['dev'].':'.$stat['ino'] && ($probed !== null || strlen($probe) <= 255));
    }

    /**
     * Whether $dir, on a macOS host, is on APFS (#300, #301), told without
     * listing it: APFS gives a directory 32 bytes for each link it counts,
     * and HFS+ 34 for each entry and two more, with no more links than
     * that, so the two never agree there. stat(), so that a linked
     * directory answers for its target; '' is the root. st_nlink stops at
     * 65,535, so a directory of more entries is not recognised: where it
     * cannot be listed, that can only walk a file twice; where it can, the
     * older steps of listedSpelling() answer, and may take another link of
     * the file for the one typed. $stat replaces the stat() in tests only.
     *
     * @param array{nlink: int, size: int}|null $stat
     */
    private static function onApfs(string $dir, ?array $stat = null): bool
    {
        $stat ??= @stat($dir.'/');

        return $stat !== false && $stat['nlink'] > 0 && $stat['size'] === 32 * $stat['nlink'];
    }

    /**
     * Whether ext-intl and mbstring can read $name's Unicode forms
     * (hfsForm(), caseForm(), simpleCaseForm()): both loaded ($mbstring is
     * false in tests only), and $name valid UTF-8.
     */
    private static function unicodeReadable(string $name, ?bool $mbstring = null): bool
    {
        return class_exists(\IntlChar::class) && class_exists(\Normalizer::class) && ($mbstring ?? function_exists('mb_ord')) && preg_match('//u', $name) === 1;
    }

    /**
     * $name, valid UTF-8, with each code point simply case folded
     * (IntlChar::foldCase()) in its NFD, and the result put in NFD again
     * (#279): spellings that share it are one name on case-insensitive
     * APFS, though it folds more (caselessForm()): this leaves out the
     * expansions of full folding ('ß' to 'ss'). Folding the NFD meets an
     * NFC capital with its NFD small letter, and 'İ' with 'i U+0307', never
     * with 'i'. Null where ext-intl or mbstring is missing ($mbstring is false
     * in tests only), or for a name that is not valid UTF-8.
     */
    private static function simpleCaseForm(string $name, ?bool $mbstring = null): ?string
    {
        if (! self::unicodeReadable($name, $mbstring)) {
            return null;
        }

        $nfd = static fn (string $text): string => \Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text;
        $form = '';

        /** @var list<string> $chars */
        $chars = preg_split('//u', $nfd($name), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($chars as $char) {
            // FOLD_CASE_DEFAULT spelled out: PHP 8.1 requires the argument.
            $form .= (string) mb_chr((int) \IntlChar::foldCase((int) mb_ord($char, 'UTF-8'), \IntlChar::FOLD_CASE_DEFAULT), 'UTF-8');
        }

        return $nfd($form);
    }

    /**
     * $name in a form two spellings share only where APFS, HFS+ and ext4
     * casefold all take them for one name once they fold case (#194); null
     * where ext-intl or mbstring is missing ($mbstring is false in tests
     * only), or for a name that is not valid UTF-8: nothing beyond ASCII
     * case is folded there.
     *
     * HFS+ is the narrowest of the three, so the form follows it, and errs
     * toward keeping two spellings apart, which only walks a file twice.
     * Checked on an HFS+ image for every single BMP code point: no two
     * that share a form were two names there (HFS_CASE_KEPT).
     *
     * - normalisation as HFS+ stores names (hfsForm()), so 'café' in NFC
     *   and NFD meet, but KELVIN SIGN, OHM SIGN and the rest of
     *   HFS_KEPT_BLOCKS stay as typed, not 'K' and 'Ω' as NFC makes them:
     *   HFS+ keeps 'K.php' and 'U+212A .php' as two names, which may be two
     *   links of one file;
     * - case one code point at a time (IntlChar::tolower()), never with
     *   context: mb_strtolower() lowercases a final 'Σ' to 'ς' since PHP
     *   8.3, which HFS+ keeps apart from 'σ'. Only a code point both it
     *   and its lowercase assigned by Unicode 2.1, which HFS+'s case table
     *   (Technical Note TN1150) is built on, outside HFS_KEPT_BLOCKS, and
     *   whose simple case folding agrees, and not one of HFS_CASE_KEPT,
     *   capitals that table leaves out: so not 'U+1E9E' (5.1, not 'ß'),
     *   not Georgian capitals, whose lowercase came in 4.1, not 'ς' or
     *   'µ', which fold to 'σ' and 'μ' but lowercase to themselves, and not
     *   'İ' alone, which folds to itself (its NFD 'I U+0307' still meets
     *   'i U+0307').
     */
    private static function caseForm(string $name, ?bool $mbstring = null): ?string
    {
        if (! self::unicodeReadable($name, $mbstring)) {
            return null;
        }

        $old = static fn (int $code): bool => version_compare(implode('.', \IntlChar::charAge($code) ?? []), '2.1.9', '<');
        $form = '';

        /** @var list<string> $chars */
        $chars = preg_split('//u', self::hfsForm($name), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($chars as $char) {
            $code = (int) mb_ord($char, 'UTF-8');
            $lower = (int) \IntlChar::tolower($code);
            $kept = array_filter(self::HFS_KEPT_BLOCKS, static fn (array $block): bool => $code >= $block[0] && $code <= $block[1]) !== [];
            // FOLD_CASE_DEFAULT spelled out: PHP 8.1 requires the argument.
            $form .= $lower !== $code && ! $kept && ! in_array($code, self::HFS_CASE_KEPT, true) && $old($code) && $old($lower) && \IntlChar::foldCase($code, \IntlChar::FOLD_CASE_DEFAULT) === $lower ? (string) mb_chr($lower, 'UTF-8') : $char;
        }

        return $form;
    }

    /**
     * Whether $dir folds case, told by the file $segments name there
     * ($stat, its lstat()) where no directory name can tell (#193):
     * foldsCase() stops at a mount point, so on a case-insensitive volume
     * with no lettered directory below it ('/Volumes/ci/123456/2', or the
     * volume root as the base) it answered no, and hard-linked case
     * variants were walked twice. foldsCase() also asks a lettered
     * directory that a listable directory on the volume holds (#280), so
     * this answers only where there is none either.
     *
     * Every name a directory holds is an entry of its own, and st_nlink
     * counts every entry of the file, in $dir and elsewhere. So where more
     * distinct case spellings of one segment than the file has links all
     * reach it (lstat() dev and inode), two of them are one entry: $dir
     * folds case. The segment itself counts, since $stat is its own.
     *
     * With at most 31 links and enough spellings that is proof. Otherwise
     * it is an inference (#280): 32 spellings are tried, or all the segment
     * has where that is 8 or more, and if every one reaches the file, $dir
     * is taken to fold case. That is wrong on a case-sensitive volume where
     * every spelling tried really is a hard link: there they are walked
     * once, and an exclude of one covers the others. That is accepted;
     * nobody links a file under every case of its name.
     *
     * The other spellings are made by changing the case of its ASCII
     * letters first, then of its other letters, each to every other case
     * of it that is one character with the same lowercase (titlecase 'ǅ'
     * to 'Ǆ' and 'ǆ'; not 'ß' to 'SS'), where mbstring is loaded and the
     * name is valid UTF-8 ($mbstring is false in tests only). Unlike
     * foldsCase() this answers for $dir itself, so a directory folded on
     * its own (ext4 casefold) answers too.
     *
     * A caller passes both spellings of the pair it asks about, and either
     * one telling is enough: the walk asks about a later spelling and
     * an exclude about the walked one, and one spelling may have fewer
     * case variants than the other ('ǅ.php' with 7 more links has 24 to
     * reach 9 with, but before titlecase counted both its other cases, 8
     * against 16 for 'Ǆ.php'), so the walk folded a file its own exclude
     * '*' + '/ǅ.PHP' kept. The answer is the volume's, whichever spelling
     * gives it, so the walk and its excludes agree.
     *
     * No: an inode of 0 (older Windows builds) or no link count, which tell
     * nothing; segments with fewer than 8 spellings and not nlink + 1;
     * and a segment with any spelling that names nothing or another file,
     * as on a case-sensitive volume, where the first changed spelling that
     * is not a further link already answers. Not folding can only walk a
     * file twice.
     *
     * @param list<string> $segments
     * @param array{dev: int, ino: int, nlink: int} $stat
     */
    private static function linksFoldCase(string $dir, array $segments, array $stat, ?bool $mbstring = null): bool
    {
        $links = $stat['nlink'];

        if ($stat['ino'] === 0 || $links < 1) {
            return false;
        }

        foreach ($segments as $segment) {
            if (self::caseSpellingsReach($dir, $segment, $links, $stat['dev'].':'.$stat['ino'], $mbstring)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $links + 1 distinct case spellings of $segment, itself
     * included, all reach the file $identity names in $dir - or 32 of them,
     * or all it has where that is 8 or more (#280): what linksFoldCase()
     * asks of each segment (#193), and why that is enough.
     */
    private static function caseSpellingsReach(string $dir, string $segment, int $links, string $identity, ?bool $mbstring): bool
    {
        $unicode = ($mbstring ?? function_exists('mb_strtolower')) && preg_match('//u', $segment) === 1;
        /** @var list<string> $chars */
        $chars = $unicode ? preg_split('//u', $segment, -1, PREG_SPLIT_NO_EMPTY) : str_split($segment);
        $ascii = [];
        $other = [];

        foreach ($chars as $i => $char) {
            if (preg_match('/^[A-Za-z]$/', $char) === 1) {
                $ascii[$i] = [strtolower($char) === $char ? strtoupper($char) : strtolower($char)];
            } elseif ($unicode && strlen($char) > 1) {
                $lower = mb_strtolower($char, 'UTF-8');
                $cases = array_values(array_unique(array_filter(
                    [$lower, mb_strtoupper($char, 'UTF-8'), mb_convert_case($char, MB_CASE_TITLE, 'UTF-8')],
                    static fn (string $case): bool => $case !== $char && mb_strlen($case, 'UTF-8') === 1 && mb_strtolower($case, 'UTF-8') === $lower
                )));

                if ($cases !== []) {
                    $other[$i] = $cases;
                }
            }
        }

        $toggles = $ascii + $other;
        $count = 1;

        foreach ($toggles as $cases) {
            $count = min($count * (count($cases) + 1), 32);
        }

        if ($count <= $links && $count < 8) {
            return false;
        }

        // Spelling $k is $k in a mixed radix, one digit per changeable
        // letter, ASCII letters lowest: digit 0 keeps the letter as typed.
        for ($k = 1; $k < min($count, $links + 1); $k++) {
            $spelling = $chars;
            $rest = $k;

            foreach ($toggles as $i => $cases) {
                $digit = $rest % (count($cases) + 1);
                $rest = intdiv($rest, count($cases) + 1);

                if ($digit !== 0) {
                    $spelling[$i] = $cases[$digit - 1];
                }
            }

            if (self::fileIdentity($dir.'/'.implode('', $spelling)) !== $identity) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the volume holding $dir folds ASCII case, asked of the
     * nearest directory at or above it whose name has a letter: the same
     * directory reached under that name with its case changed.
     *
     * $dir is resolved first (realpath()), so the question goes to the
     * volume that really holds it: a relative base with no separator
     * ('proj', #127) is read, and a link onto another volume answers for
     * the volume it leads to, not for the one holding its own name (#129).
     * Every segment of the resolved path is a directory, never a link, and
     * a directory cannot be hard-linked, so unlike a file's other cases the
     * answer is never another link. The walk up stops at the first
     * directory whose parent is on another device ($device, stat() dev): a
     * mount point's name is stored on the volume above it, which may fold
     * case where the one below does not, or the reverse (#129). realpath()
     * needs only search permission, so it resolves through a directory
     * that cannot be listed.
     *
     * Where no directory from $dir up to the mount point has a lettered
     * name ('/Volumes/ci/123456/2'), a lettered directory one of them holds
     * is asked instead (#280): the directories that can be listed ($list),
     * nearest first, the mount point and a root base included, are
     * searched for a name with a letter that lstat() shows to be a real
     * directory on the same device - never a file, which may have another
     * link under its other case, nor a link or a mount point, whose name
     * answers for another inode or volume - and the first one found
     * answers as an ancestor would. linksFoldCase() alone can only infer
     * folding for a file with more than 31 links, and tells nothing for a
     * name with few letters and many links. Each directory is read only as
     * far as firstNames() reads it ($list), or searched in the listing the
     * walk already made, and an instance caller keeps each directory's answer
     * in $memo ($entryFolds), so a directory is searched once per walk however
     * often this is asked (volumeFoldsCase()): searching a directory of 20,000
     * lettered files on every case-variant pair or Unicode-case segment cost
     * seconds per walk, and listing it whole once still tripled a walk that
     * never needed it.
     *
     * No lettered name nor lettered directory below the mount point, a
     * path that cannot be resolved or stat'ed (outside open_basedir),
     * answers no: not folding can only walk a file twice, never drop one.
     * $device replaces the stat() in tests only; $list defaults to
     * firstNames().
     *
     * @param (\Closure(string): (int|null))|null $device
     * @param (\Closure(string): list<string>)|null $list
     * @param array<string, bool|null> $memo
     */
    private static function foldsCase(string $dir, ?\Closure $device = null, ?\Closure $list = null, array &$memo = []): bool
    {
        $device ??= static fn (string $path): ?int => ($stat = @stat($path)) === false ? null : $stat['dev'];
        // A root base is trimmed to '' or 'C:' (rootedDirectory(), #237);
        // realpath() of either answers a current directory, whose volume
        // need not be the root's.
        $real = @realpath(self::rootedDirectory($dir));

        if ($real === false) {
            return false;
        }

        $real = str_replace(DIRECTORY_SEPARATOR, '/', $real);
        $volume = $device($real);
        // The directories on the volume, nearest first, keyed as $listings.
        $volumeDirs = [];

        for ($path = $real; ($slash = strrpos($path, '/')) !== false; $path = substr($path, 0, $slash)) {
            $volumeDirs[] = rtrim($path, '/').'/';

            if ($device($slash === 0 ? '/' : substr($path, 0, $slash)) !== $volume) {
                return self::directoryEntryFoldsCase($volumeDirs, $volume, $device, $list ?? self::firstNames(...), $memo);
            }

            $name = substr($path, $slash + 1);
            $other = strtolower($name) !== $name ? strtolower($name) : strtoupper($name);

            if ($other !== $name) {
                $identity = self::fileIdentity($path);

                return $identity !== null && self::fileIdentity(substr($path, 0, $slash + 1).$other) === $identity;
            }
        }

        // Up to the root, which is on the volume too ('/', or 'C:/').
        $volumeDirs[] = rtrim($path, '/').'/';

        return self::directoryEntryFoldsCase(array_values(array_unique($volumeDirs)), $volume, $device, $list ?? self::firstNames(...), $memo);
    }

    /**
     * Whether the volume $volume folds ASCII case, asked of the first
     * lettered directory entry one of $dirs (each with a trailing '/',
     * nearest first) lists: a real directory on $volume, reached under its
     * name with its case changed (#280). foldsCase() asks this where no
     * directory on the path has a lettered name, and says why. A directory
     * $list cannot list ([]) is passed over, and no such entry anywhere
     * answers no. Each directory's own answer, null where it holds no such
     * entry, is kept in $memo under its key, and taken from there the next
     * time.
     *
     * @param list<string> $dirs
     * @param \Closure(string): (int|null) $device
     * @param \Closure(string): list<string> $list
     * @param array<string, bool|null> $memo
     */
    private static function directoryEntryFoldsCase(array $dirs, ?int $volume, \Closure $device, \Closure $list, array &$memo): bool
    {
        foreach ($dirs as $dir) {
            if (! array_key_exists($dir, $memo)) {
                $memo[$dir] = self::directoryEntryFolds($dir, $volume, $device, $list);
            }

            if ($memo[$dir] !== null) {
                return $memo[$dir];
            }
        }

        return false;
    }

    /**
     * What the first lettered real directory on $volume that $dir (with a
     * trailing '/') lists says about case folding, or null where it lists
     * none: directoryEntryFoldsCase()'s question of one directory.
     *
     * Of the names $list gives - at most ENTRY_READS of a directory the
     * walk did not list (firstNames()) - only the first ENTRY_PROBES
     * lettered ones are lstat()'d, those with no '.' first, as directories
     * mostly have none: a directory of 20,000
     * lettered files and no subdirectory cost 20,000 lstat() calls, three
     * times a walk that never needed it. One whose lettered directory lies
     * past them answers null, and linksFoldCase() is asked instead: not
     * folding can only walk a file twice.
     *
     * @param \Closure(string): (int|null) $device
     * @param \Closure(string): list<string> $list
     */
    private static function directoryEntryFolds(string $dir, ?int $volume, \Closure $device, \Closure $list): ?bool
    {
        $lettered = preg_grep('/[A-Za-z]/', $list($dir)) ?: [];
        $names = array_slice([...(preg_grep('/\./', $lettered, PREG_GREP_INVERT) ?: []), ...(preg_grep('/\./', $lettered) ?: [])], 0, self::ENTRY_PROBES);

        foreach ($names as $name) {
            $other = strtolower($name) !== $name ? strtolower($name) : strtoupper($name);

            // A file may be hard-linked under its other case, a link or a
            // mount point answers for another inode or volume.
            if (($stat = @lstat($dir.$name)) === false || ($stat['mode'] & 0170000) !== 0040000 || $stat['ino'] === 0 || $device($dir.$name) !== $volume) {
                continue;
            }

            return self::fileIdentity($dir.$other) === $stat['dev'].':'.$stat['ino'];
        }

        return null;
    }

    /**
     * foldsCase() for $dir, with each directory's answer kept in
     * $entryFolds, so each is read and searched once per walk (#280). A
     * directory the walk already listed is searched in that listing
     * ($listings; sameName() swaps $foldListings in there); any other is
     * read only as far as firstNames() reads it, and not kept, since a
     * partial listing is no listing.
     */
    private function volumeFoldsCase(string $dir): bool
    {
        return self::foldsCase($dir, null, fn (string $key): array => $this->listings[$key] ?? self::firstNames($key), $this->entryFolds);
    }

    /**
     * The name in $listing that $segment reaches, or null when that cannot be
     * told.
     *
     * A segment listed exactly is its own spelling - always so on a
     * case-sensitive filesystem, where a typed 'App' beside an on-disk 'app'
     * names nothing and stays that way. Otherwise the listed names that are
     * the same file as the segment ($identity: lstat() dev and inode, null
     * when it cannot be stat'ed) are the candidates, and exactly one must
     * remain or the segment stays as typed. lstat() rather than stat(), so a
     * link to 'app' named 'applink' is not mistaken for 'app' itself.
     *
     * On APFS ($apfs, onApfs()) the name a hard-linked file is reached by is
     * known without trying further: apfsListedName() answers first there
     * (#300, #301), and the rest applies where it cannot.
     *
     * The ASCII case variants of the segment are tried first, and only they
     * are stat'ed: one miscased segment in a directory of thousands costs two
     * lstat() calls, not one per sibling. That also settles hard links (the
     * case variant is the name meant) and hosts whose lstat() reports no inode
     * (older Windows builds report 0 for every name). Only when no variant is
     * the same file are the names that normalise like it (NFC, ASCII case
     * aside) tried the same way, where ext-intl is loaded (#113). On macOS
     * those of a hard-linked file count only as far as HFS+ takes them for
     * the segment: the one with its hfsForm(), or else those with its
     * caseForm() (#301). Only when
     * none of those is the same file are the names that match it caselessly
     * tried (caselessForm(), #153), where mbstring is loaded too: 'CAFÉ0'
     * over an on-disk 'café0' differs from it in a non-ASCII letter's case,
     * which neither strcasecmp() nor NFC folds, and so stat'ed every name in
     * the directory - 20,002 lstat() calls in one of 20,003 names. Unlike
     * an ASCII case variant, which every case-insensitive volume reaches,
     * the one name this finds answers only when its file has no other name
     * ($linked, mayHaveOtherNames()): a hard link to it could be the name
     * the volume really folds to. Only when
     * none of those is the same file either is every listed name compared
     * by identity, because the filesystem's folding is not exactly any of
     * these (HFS+ folds case by its own table, Technical Note TN1150's, and
     * ignores the zero-width code points besides), and the volume, not the
     * step, has the last word. Each step answers only when exactly one name
     * it tried is the file.
     *
     * But where the full comparison finds several names of a hard-linked
     * file, the caseless step's one name answers if it has the segment's
     * caseForm() (#194): the segment is not listed, so the volume
     * folded it to one of the file's listed names, and 'éx.php' is folded
     * to the listed 'Éx.php' on any volume that folds Unicode case, not to
     * its link 'l1.php'. Before, 'app/Éx.php' and 'app/éx.php' walked the
     * file twice. A name that only fully folds alike ('ς' for a typed 'σ')
     * still leaves it unsure: HFS+ keeps those apart, and may fold the
     * segment to another of the file's names. The same rule settles a
     * caseless step that finds several listed names of the file itself
     * (#282): on HFS+, which keeps 'ß' and 'ss' apart, 'Éß.php' and its
     * link 'ÉSS.php' both fold fully like a typed 'éß.php', which is
     * folded to 'Éß.php', the one with its caseForm(); and 'σa.php' to
     * 'Σa.php', not its link 'ςa.php'. Before, the typed spelling was kept
     * and the file walked twice. Two such names, or none, leave it unsure.
     *
     * $forms answers normalForms() of $listing and $folds caselessForms() of
     * those, so an instance caller can keep them for the walk, and across
     * walks (keptForms(), #197); by default they are built on the spot.
     * $linked answers whether the file a listed name reaches may have
     * other names; by default every one may, so without it the caseless
     * step never answers on its own. $apfs is asked only for a segment that
     * is not listed and whose file may have other names; null is no.
     * $mbstring is false in tests only; $darwin is the host's family.
     *
     * @param array<string> $listing
     * @param callable(string): (string|null) $identity
     * @param (\Closure(): array<string, string>)|null $forms
     * @param (\Closure(): array<string, string>)|null $folds
     * @param (\Closure(string): bool)|null $linked
     * @param (\Closure(): bool)|null $apfs
     */
    private static function listedSpelling(string $segment, array $listing, callable $identity, ?\Closure $forms = null, ?\Closure $folds = null, ?\Closure $linked = null, ?bool $mbstring = null, ?\Closure $apfs = null, bool $darwin = PHP_OS_FAMILY === 'Darwin'): ?string
    {
        if (in_array($segment, $listing, true)) {
            return $segment;
        }

        // An empty segment would stat as its directory and come back as '.'.
        if ($segment === '') {
            return null;
        }

        $typed = $identity($segment);

        if ($typed === null) {
            return null;
        }

        $isTyped = static fn (string $name): bool => $identity($name) === $typed;
        $asked = $forms ?? static fn (): array => self::normalForms($listing);
        $known = null;
        // Asked once, however many steps below read them.
        $forms = static function () use (&$known, $asked): array {
            return $known ??= $asked();
        };
        $folds ??= static fn (): array => self::caselessForms($forms());
        $linked ??= static fn (string $name): bool => true;

        if ($apfs !== null && self::unicodeReadable($segment, $mbstring) && $linked($segment) && $apfs() && ($name = self::apfsListedName($segment, $listing, $isTyped, $forms, $folds)) !== null) {
            return $name;
        }

        $fold = null;
        $variants = preg_grep(self::asciiCaselessPattern($segment), $listing) ?: [];
        $same = array_values(array_filter($variants, $isTyped));

        // Then the names that normalise like the segment, ASCII case aside
        // (#113): NFC 'café' typed for an NFD 'café' stats one name, not the
        // whole directory. ext-intl is optional; without it, for a segment
        // that is not valid UTF-8 (Normalizer throws for one under
        // intl.use_exceptions), and when none of these is the file, the full
        // comparison below still decides. An ASCII name is its own NFC form,
        // so it is compared as listed, and only when the segment's form is
        // ASCII too (KELVIN SIGN normalises to 'K').
        if ($same === [] && class_exists(\Normalizer::class) && preg_match('//u', $segment) === 1 && ($form = \Normalizer::normalize($segment)) !== false) {
            $near = array_keys(preg_grep(self::asciiCaselessPattern($form), $forms()) ?: []);

            if (preg_match('/[\x80-\xff]/', $form) !== 1) {
                $near = [...$near, ...(preg_grep(self::asciiCaselessPattern($form), $listing) ?: [])];
            }

            $same = array_values(array_filter($near, $isTyped));

            // HFS+ keeps some of these apart (HFS_KEPT_BLOCKS, or case), and
            // each may be a link of the file (#301). One it drops here has
            // another caseForm(), so the next step need not see it again.
            if ($same !== [] && $darwin && self::unicodeReadable($segment, $mbstring) && $linked($same[0])) {
                $hfs = array_values(array_filter($same, static fn (string $name): bool => self::hfsForm($name) === self::hfsForm($segment)));
                $same = count($hfs) === 1 ? $hfs : array_values(array_filter($same, static fn (string $name): bool => self::caseForm($name) === self::caseForm($segment)));
            }

            // Then the names that match it caselessly (#153): 'CAFÉ0' for an
            // on-disk 'café0' or 'cafe U+0301 0' stats one name, not the
            // whole directory. A fold that ends in ASCII ('U+017F x' folds
            // to 'sx') reaches the ASCII names too, which normalForms()
            // leaves out; those the step above tried are not stat'ed again.
            if ($same === [] && ($mbstring ?? function_exists('mb_convert_case'))) {
                $caseless = self::caselessForm($form);
                $tried = $near;
                $near = array_keys($folds(), $caseless, true);

                if (preg_match('/[\x80-\xff]/', $caseless) !== 1) {
                    $near = [...$near, ...array_filter($listing, static fn (string $name): bool => strtolower($name) === $caseless)];
                }

                $same = array_values(array_filter(array_diff($near, $tried), $isTyped));

                // Full folding is wider than any volume's (HFS+ keeps 'ς'
                // and 'σ' apart), so a name that only folds alike may be a
                // hard link the typed name does not reach. Where the file
                // may have another name ($linked), the full comparison
                // decides, as before #153; where it finds that name and
                // more, the one with the segment's caseForm() answers
                // (#194). Where this step already found several names of
                // the file, the one of them with the segment's caseForm()
                // answers if it is the only one (#282), with no full
                // comparison, which could only find them again.
                if (count($same) > 1 || ($same !== [] && $linked($same[0]))) {
                    $case = self::caseForm($segment);
                    $cased = $case === null ? [] : array_values(array_filter($same, static fn (string $name): bool => self::caseForm($name) === $case));
                    $fold = count($cased) === 1 ? $cased[0] : null;
                    $same = count($same) > 1 ? $same : [];
                }
            }
        }

        // '.' and '..' are never candidates: neither is a name inside the
        // directory, and stat()ing '<dir>/..' only reaches further out.
        if ($same === []) {
            $same = array_values(array_filter(
                $listing,
                static fn (string $name): bool => $name !== '.' && $name !== '..' && $isTyped($name)
            ));
        }

        return count($same) === 1 ? $same[0] : $fold;
    }

    /**
     * The name in $listing that APFS reaches $segment by, where $segment is
     * valid UTF-8 and not listed (#300, #301): the one with its normal form,
     * which either variant of APFS folds, or else the one with its
     * caselessForm(), as only case-insensitive APFS gets that far. Null
     * where not exactly one such name is the file ($isTyped).
     *
     * An ASCII 'K.php' typed beside a listed KELVIN SIGN name and its link
     * 'k.php' is the first: an ASCII case variant is no nearer than any
     * other link where names keep case. And 'ÉSS.php' is a listed 'Éß.php',
     * not its link 'l1.php'. ASCII names are not in $forms and $folds, so a
     * form that is ASCII is looked for in $listing as well.
     *
     * @param array<string> $listing
     * @param \Closure(string): bool $isTyped
     * @param \Closure(): array<string, string> $forms
     * @param \Closure(): array<string, string> $folds
     */
    private static function apfsListedName(string $segment, array $listing, \Closure $isTyped, \Closure $forms, \Closure $folds): ?string
    {
        $form = \Normalizer::normalize($segment);
        $same = array_filter([...array_keys($forms(), $form, true), ...(in_array($form, $listing, true) ? [$form] : [])], $isTyped);

        if ($same === []) {
            $form = self::caselessForm($segment);
            $ascii = preg_match('/[\x80-\xff]/', $form) === 1 ? [] : (preg_grep(self::asciiCaselessPattern($form), $listing) ?: []);
            $same = array_filter([...array_keys($folds(), $form, true), ...$ascii], $isTyped);
        }

        $same = array_values(array_unique($same));

        return count($same) === 1 ? $same[0] : null;
    }

    /**
     * NFC form of each name in $listing that holds a non-ASCII byte and is
     * valid UTF-8, keyed by the name (#113). ASCII names are their own form
     * and are left out, and so are names that are not UTF-8, which
     * Normalizer throws for under intl.use_exceptions - not a warning, so
     * resolveRoots()' handler would not stop it. Called only with ext-intl
     * loaded. $normalise replaces Normalizer::normalize() in tests only.
     *
     * The names are normalised in one call, joined by NUL bytes, and split
     * again (#197): no name holds one, and NUL is a starter nothing
     * composes or reorders with, so each name comes back as its own form
     * would, at a fraction of the cost of one call per name. The joined
     * string is valid UTF-8 exactly when every name is, so the names are
     * checked one by one only when it is not. Should the call fail or not
     * give back one form per name, each name is normalised alone, as
     * before.
     *
     * @param array<string> $listing
     * @param (\Closure(string): (string|false))|null $normalise
     *
     * @return array<string, string>
     */
    private static function normalForms(array $listing, ?\Closure $normalise = null): array
    {
        $normalise ??= static fn (string $text): string|false => \Normalizer::normalize($text);
        $names = preg_grep('/[\x80-\xff]/', $listing) ?: [];

        if (preg_match('//u', implode("\0", $names)) !== 1) {
            $names = array_filter($names, static fn (string $name): bool => preg_match('//u', $name) === 1);
        }

        if ($names === []) {
            return [];
        }

        $batch = $normalise(implode("\0", $names));
        $batched = $batch === false ? [] : explode("\0", $batch);

        if (count($batched) === count($names)) {
            return array_combine($names, $batched);
        }

        $forms = [];

        foreach ($names as $name) {
            if (($form = $normalise($name)) !== false) {
                $forms[$name] = $form;
            }
        }

        return $forms;
    }

    /**
     * caselessForm() of each NFC form in $forms, normalForms() of a
     * listing, keyed by the name (#153); the NFC form folds as the name
     * does. Called only with ext-intl and mbstring loaded.
     *
     * Folded in one pass over the forms joined by NUL bytes, as
     * normalForms() normalises them (#197): full case folding maps each
     * character on its own, with no context, and neither it nor either
     * normal form touches a NUL byte or moves anything across one. Should
     * a call fail or not give back one fold per form, each form is folded
     * alone. $fold replaces the joined pass in tests only.
     *
     * @param array<string, string> $forms
     * @param (\Closure(string): (string|false))|null $fold
     *
     * @return array<string, string>
     */
    private static function caselessForms(array $forms, ?\Closure $fold = null): array
    {
        if ($forms === []) {
            return [];
        }

        $fold ??= static function (string $text): string|false {
            $nfd = \Normalizer::normalize($text, \Normalizer::FORM_D);

            return $nfd === false ? false : \Normalizer::normalize(mb_convert_case($nfd, MB_CASE_FOLD, 'UTF-8'), \Normalizer::FORM_D);
        };
        $batch = $fold(implode("\0", $forms));
        $folded = $batch === false ? [] : explode("\0", $batch);

        return count($folded) === count($forms) ? array_combine(array_keys($forms), $folded) : array_map(self::caselessForm(...), $forms);
    }

    /**
     * A pattern that matches exactly the strings strcasecmp() finds equal
     * to $text (#197): each ASCII letter in either case, every other byte
     * as itself, the whole string. preg_grep() runs it over a listing in
     * one call, where a closure calling strcasecmp() once per name cost
     * more than the lookup it gated. The letter classes are spelled out
     * rather than left to the /i flag, which follows the locale's
     * character tables once setlocale() has changed LC_CTYPE, as
     * strcasecmp() never does.
     */
    private static function asciiCaselessPattern(string $text): string
    {
        $letters = static fn (array $letter): string => '['.chr(ord($letter[0]) & 0xDF).chr(ord($letter[0]) | 0x20).']';

        return '/\A'.preg_replace_callback('/[A-Za-z]/', $letters, preg_quote($text, '/')).'\z/';
    }

    /**
     * $name, a valid UTF-8 name, as Unicode's canonical caseless match
     * compares it (#153): NFD(caseFold(NFD($name))), definition D145 of
     * the Unicode Standard, so two names match when they differ only in
     * case and normalisation - 'CAFÉ0' and 'café0', in either normal form.
     *
     * Full case folding (MB_CASE_FOLD), not simple, and not mb_strtolower():
     * no one can tell which of these the volume follows - APFS folds by its
     * own reading of Unicode, HFS+ by TN1150's table - and this puts
     * together every two characters either other one does, plus some more
     * ('ß' and 'SS'). Matching more names only costs an lstat() each, and
     * the file's identity still decides. A test checks that against every
     * code point up to U+2FFFF.
     *
     * Both NFDs are needed. Folding the NFC form alone missed eleven Greek
     * letters whose fold decomposes: a typed 'U+03AA U+0301' folds to 'U+03CA
     * U+0301' but the on-disk U+0390 to 'U+03B9 U+0308 U+0301', and
     * folding after NFC never meets it, so such a name stat'ed every
     * sibling still; U+0345 (ypogegrammeni) folds unlike the characters
     * that hold it. The two normalize() calls cost about 40 ms on a
     * directory of 20,000 names one name at a time; caselessForms() makes
     * them once for the whole listing, and keptForms() once for as long as
     * the listing stays the same (#197). Called only with ext-intl and
     * mbstring loaded.
     */
    private static function caselessForm(string $name): string
    {
        $nfd = static fn (string $text): string => \Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text;

        return $nfd(mb_convert_case($nfd($name), MB_CASE_FOLD, 'UTF-8'));
    }

    /**
     * Whether the file $path names may have a name besides it in its
     * directory (#153): not when it is a directory, which has one name, as
     * unlistedSpelling() and sameName() take it (HFS+ hard-links
     * directories only inside Time Machine backups), or a file with one
     * link. An inode of 0 (older Windows builds) tells nothing, and nor
     * does a path lstat() cannot reach, so both answer yes.
     */
    private static function mayHaveOtherNames(string $path): bool
    {
        $stat = @lstat($path);

        return $stat === false || $stat['ino'] === 0 || (($stat['mode'] & 0170000) !== 0040000 && $stat['nlink'] !== 1);
    }

    /**
     * lstat() dev and inode of $path, or null when it cannot be stat'ed:
     * missing, behind a directory that cannot be searched, or outside
     * open_basedir. A dangling link still has an identity, the link's own.
     * Warnings are kept from the host by resolveRoots(). Unlike scandir(),
     * lstat() answers false for a path holding a NUL byte rather than
     * throwing, so nothing needs catching here.
     */
    private static function fileIdentity(string $path): ?string
    {
        $stat = @lstat($path);

        return $stat === false ? null : $stat['dev'].':'.$stat['ino'];
    }

    /**
     * scandir() of $dir, or [] when it cannot be listed: not a directory,
     * unreadable, or outside open_basedir. Warnings are kept from the host
     * by resolveRoots(). A NUL byte in $dir (a base path holding one) makes
     * scandir() throw a ValueError rather than warn; that is caught the same
     * way, and only that - master never called scandir() and passed.
     *
     * @return list<string>
     */
    private static function listing(string $dir): array
    {
        try {
            return @scandir($dir) ?: [];
        } catch (\ValueError) {
            return [];
        }
    }

    /**
     * The first ENTRY_READS names readdir() gives for $dir, in the order
     * it gives them, or [] where it cannot be read, as listing() answers
     * (#280): directoryEntryFolds() needs a few names of a directory, not
     * all 20,000 of a huge one, whose scandir() alone cost three times the
     * walk. Warnings are kept from the host by resolveRoots().
     *
     * @return list<string>
     */
    private static function firstNames(string $dir): array
    {
        try {
            $handle = @opendir($dir);
        } catch (\ValueError) {
            return [];
        }

        $names = [];

        while ($handle !== false && count($names) < self::ENTRY_READS && ($name = readdir($handle)) !== false) {
            $names[] = $name;
        }

        if ($handle !== false) {
            closedir($handle);
        }

        return $names;
    }

    /**
     * Fold repeated separators in a configured entry and trim trailing ones
     * (#97).
     *
     * PathHelper::join() leaves both alone, and the iterator neither keeps a
     * trailing separator nor repeats one, so without this 'app/Providers/'
     * was recorded unreadable beside 'app/Providers', and 'app//Http' yielded
     * a second spelling of every file that relative excludes did not match.
     * The entry is cleaned before it reaches scanRoot(), so the base path is
     * joined on exactly as stored; an absolute entry's remainder comes back
     * from remainderUnderBase() already segment-normalised.
     *
     * Only '/' is a separator on POSIX, where '\' is a filename byte: 'weird\'
     * names its own directory and is left alone. On Windows both are. A
     * leading pair is kept, since '\\server\share' is a UNC root on Windows.
     * The trim never goes past a root: '/', '\' and, on Windows, a drive
     * or volume root such as 'C:\' or '\\?\C:\' stay as they are, since '' and
     * 'C:' name the working directory instead, and '\\?\C:' the device (#247).
     * On POSIX 'C:' is an ordinary name and 'C:/' trims.
     */
    private static function normaliseEntry(string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): string
    {
        $separator = $windows ? '[/\\\\]' : '/';
        $lead = preg_match('#^'.$separator.'{2}#', $path) === 1 ? substr($path, 0, 2) : '';
        $rest = substr($path, strlen($lead));

        if ($lead !== '') {
            $rest = (string) preg_replace('#^'.$separator.'+#', '', $rest);
        }

        $path = $lead.preg_replace('#('.$separator.')'.$separator.'+#', '$1', $rest);
        $trimmed = rtrim($path, $windows ? '/\\' : '/');

        return $trimmed === '' || ($windows && PathHelper::isWindowsVolume($trimmed)) ? $path : $trimmed;
    }

    /**
     * Clear the path-gap records, so they describe this analyze() even when it
     * is skipped without walking, fails before its walk, or never walks (#149).
     *
     * The walk in getFilesToAnalyze() still resets them itself, so a walk
     * called outside analyze(), from shouldRun(), or from an analyze() nested
     * inside runAnalysis() records too.
     */
    protected function beginAnalyzeRun(): void
    {
        parent::beginAnalyzeRun();

        $this->clearPathGaps();
    }

    /**
     * A clone has not walked: it starts with empty path-gap records rather
     * than the original's (#149).
     */
    public function __clone()
    {
        parent::__clone();

        $this->clearPathGaps();
    }

    private function clearPathGaps(): void
    {
        $this->unreadablePaths = [];
        $this->unreadableKeys = [];
        $this->missingPaths = [];
    }

    /**
     * Directories the latest getFilesToAnalyze() walk skipped as unreadable.
     *
     * Spelled like the pathnames of the files the walk yields (so relative when
     * the base path is), each once, in the order the walk met them. A directory
     * in which the exclude patterns would drop every PHP file is skipped
     * silently.
     *
     * The record resets when a walk starts, when analyze() starts
     * (beginAnalyzeRun()) and on clone, so on a cached instance it never
     * carries a directory fixed since the last run, and an analyze() skipped
     * without walking, failing before its walk, or never walking leaves it
     * empty - but it also describes only that walk:
     * read it after the walk you care about, and know that a walk abandoned
     * part-way has recorded only the directories it reached. Subclasses that
     * replace getFilesToAnalyze() record nothing here. Runners read it
     * through unreadablePaths().
     *
     * @return list<string>
     */
    protected function getUnreadablePaths(): array
    {
        return $this->unreadablePaths;
    }

    /**
     * The getUnreadablePaths() record, for a runner (#149).
     *
     * Reads through the protected getter, so a subclass that overrides it is
     * answered here too.
     *
     * @return list<string>
     */
    public function unreadablePaths(): array
    {
        return $this->getUnreadablePaths();
    }

    /**
     * Configured entries the latest getFilesToAnalyze() walk found naming
     * nothing (#99).
     *
     * Spelled as configured once normaliseEntry() has cleaned them, so 'ap/'
     * is recorded as 'ap'; the default scan root is spelled '', as
     * setPaths(['']) is, and is only missing when the base path itself is.
     * Each entry once, in config order, under the first spelling seen; the
     * comparison is the walk's pathname key, so separator, './' and absolute
     * spellings of one location fold together but a '..' spelling does not.
     * So do case variants on a case-insensitive filesystem, as far as the
     * entry exists (#104): 'App/Missing' and 'app/Missing' are recorded once,
     * as 'App/Missing' - the record keeps the configured spelling, since a
     * name that is not on disk has no other.
     * An entry the exclude patterns fully cover - every PHP file under it, or
     * a '.php' entry matched itself - is not recorded, and neither is a
     * directory blocking it (excludesEntry()). An entry the
     * walk cannot reach because a directory above it cannot be entered is not
     * missing either: that directory is recorded in getUnreadablePaths()
     * instead. Nor is one naming something that is neither a file nor a
     * directory (a link to a device, a FIFO). An entry open_basedir refuses
     * is recorded here too: every stat answers false for it, so it cannot be
     * told apart from one that is missing (#106).
     *
     * The record resets when a walk starts, when analyze() starts
     * (beginAnalyzeRun()) and on clone, so on a cached instance it never
     * carries an entry created since the last run, and an analyze() skipped
     * without walking, failing before its walk, or never walking leaves it
     * empty - but it also describes only that walk: read it after the walk
     * you care about, and know that a walk abandoned part-way has recorded
     * only the entries it reached.
     * Subclasses that replace getFilesToAnalyze() record nothing here.
     * Runners read it through missingPaths().
     *
     * @return list<string>
     */
    protected function getMissingPaths(): array
    {
        return $this->missingPaths;
    }

    /**
     * The getMissingPaths() record, for a runner (#149).
     *
     * Reads through the protected getter, so a subclass that overrides it is
     * answered here too.
     *
     * @return list<string>
     */
    public function missingPaths(): array
    {
        return $this->getMissingPaths();
    }

    /**
     * Record a configured entry that is neither a directory nor a file.
     *
     * @param array<string, true> $missingKeys
     */
    private function recordUnscannableEntry(string $entry, string $fullPath, array &$missingKeys): void
    {
        // Fenced like the root stats in getFilesToAnalyze(): under
        // open_basedir every stat outside the allowed list warns, and these
        // can climb above the base path. excludesEntry() stays outside the
        // fence: it reaches isExcludedPath(), which a subclass may override.
        if (self::quietly(static fn (): bool => @file_exists($fullPath)) || $this->excludesEntry($fullPath)) {
            return;
        }

        $blocker = self::quietly(static fn (): ?string => self::blockingDirectory($fullPath));

        if ($blocker !== null) {
            $this->recordUnreadablePath($blocker);

            return;
        }

        if (! self::seenBefore($missingKeys, $fullPath)) {
            $this->missingPaths[] = $entry;
        }
    }

    /**
     * Whether the excludes would drop everything an unscannable entry could
     * yield, so neither it nor the directory blocking it is worth reporting.
     *
     * The entry may be a directory or a file, and it is covered either way:
     * as a directory when the excludes drop every PHP file inside it (the
     * probe), as a file when they match the entry's own path in either
     * spelling. The second applies only to a '.php' entry - only that would
     * be analyzed as a file, and a literal 'lib' excludes no file below a
     * 'lib' directory, the same reason a literal directory exclude does not
     * hide an unreadable directory.
     */
    private function excludesEntry(string $fullPath): bool
    {
        if ($this->excludesEveryPhpFileIn($fullPath)) {
            return true;
        }

        return str_ends_with($fullPath, '.php') && $this->isExcludedPath($fullPath);
    }

    /**
     * The directory that hides $fullPath from the walk, or null when nothing
     * does and $fullPath is simply missing.
     *
     * A path cannot be stat'ed below a directory that cannot be searched, so
     * every ancestor under the blocking one looks missing too: the nearest
     * ancestor that does exist is the one to judge. dirname() stops at '/'
     * (or a drive root) for an absolute path and at '.' for a relative one.
     *
     * Only the search bit blocks a stat, so this is narrower than
     * canEnterDirectory(): under a search-only (0111) directory the entry
     * could be stat'ed and is genuinely missing, while 0444 and 0000 block.
     * Windows has no search bit, so the same split as canEnterDirectory()
     * applies and readability stands in for it there.
     */
    private static function blockingDirectory(string $fullPath): ?string
    {
        $dir = dirname($fullPath);

        while (! @file_exists($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        if (! @is_dir($dir)) {
            return null;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            return is_readable($dir) ? null : $dir; // @codeCoverageIgnore
        }

        return is_executable($dir) ? null : $dir;
    }

    /**
     * Whether the walk can list a directory and stat what is in it.
     *
     * Read permission alone is not enough: a 0444 directory lists its entries
     * but none of them can be stat'ed, so the walk would drop them as non-files
     * without failing. Windows has no search bit and is_executable() answers
     * false for every directory there, so the search check is POSIX-only.
     */
    private function canEnterDirectory(string $dir): bool
    {
        if (! is_readable($dir)) {
            return false;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            return true; // @codeCoverageIgnore
        }

        return is_executable($dir);
    }

    private function recordUnreadablePath(string $path): void
    {
        // The directory is skipped either way; only the report differs.
        if ($this->excludesEveryPhpFileIn($path)) {
            return;
        }

        if (! self::seenBefore($this->unreadableKeys, $path)) {
            $this->unreadablePaths[] = $path;
        }
    }

    /**
     * Whether the excludes would drop a PHP file of any name inside $path.
     * The probe is named with a NUL byte, which no real filename or literal
     * pattern holds, so only a wildcard ('vendor/*', '*.php') can match it.
     * A Windows root ends in a separator of its own ('C:\', #247), which the
     * probe's '/' replaces, so 'C:/*' still covers it.
     */
    private function excludesEveryPhpFileIn(string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): bool
    {
        return $this->isExcludedPath(($windows ? rtrim($path, '/\\') : $path).'/'."\0.php");
    }

    /**
     * Whether the exclude patterns cover $path - the one test every exclude
     * check in this class goes through, for subclasses that judge files
     * shouldAnalyzeFile() declines (it answers false for anything not
     * '.php', JavaScript or Blade sources included).
     *
     * $path is a pathname as getFilesToAnalyze() yields it, or one built the
     * same way (the base path as stored, then the rest). A pattern is a glob
     * where '*' matches any run of characters, '/' included, and '?' one
     * character, anchored at both ends. It matches when it matches $path
     * relative to the base path ('vendor/*') or $path itself, for patterns
     * written against absolute paths - as shouldAnalyzeFile() explains. The
     * extension is not checked.
     *
     * Paths under a scan root the latest walk respelled to its on-disk names
     * (#104) are also tried in each spelling the root's entries were typed
     * in: ['App'] beside 'App/Http/*' excludes the 'app/Http/...' files the
     * walk yields, as it did when the walk yielded 'App/Http/...'. A file
     * under a root reached by several entries is excluded by a pattern in any
     * of their spellings - they all name it.
     *
     * The patterns are tried as written and, where their literal leading
     * segments are found spelled otherwise on disk, as respelled
     * (#113): ['app'] beside 'App/Http/*' or 'app/HTTP/*' excludes the
     * 'app/Http/...' files too, and an NFC 'app/café/*' the NFD directory
     * the disk lists. Only the segments before the first wildcard are
     * respelled; the ASCII case of the text after it is folded per file
     * instead, where the volume says the two spellings are one name
     * (foldsOnDisk(), #133), so '?pp/HTTP/*' covers 'Http' too, and
     * nothing changes on a case-sensitive volume. Only a whole segment with
     * no wildcard of its own is folded (foldedPattern()): one holding a
     * wildcard is matched case-sensitively, as onDiskPattern() and a shell
     * match it, so 'app/Http/*.PHP' still misses 'H.php'. The record paths
     * (excludesEntry(), recordUnreadablePath()) come through here, so a
     * respelled pattern also keeps a missing or unreadable entry it covers
     * out of the records.
     *
     * A pattern is matched without its '.' segments, so './vendor/*' is
     * 'vendor/*' (#172), and with its runs of '/' folded, so 'app//Http/*'
     * is 'app/Http/*' (#183). $path is also tried with its runs of '/'
     * folded (withSlashesFolded()), so a consumer's own
     * '<base>/app//Http/H.php' is covered by 'app/Http/*' as the walk's
     * '<base>/app/Http/H.php' is, relativised against the base folded the
     * same way and never matched as relative where it is not under it
     * (foldedRelativePath()). It is tried after the path as given, which a
     * base stored with '//' keeps in every pathname. Each pattern with a leading '/' is also read the way a configured path is read - as
     * project-relative where its literal prefix exists under the base, #131,
     * matched against the relative path only - and an absolute one written
     * through another spelling of the base under the base as stored (#132);
     * both readings are matched beside the respellings, through the same
     * records. Under the base '.' a path starting './' is tried without it
     * and, by a pattern led by '*', rooted instead (belowTheDotBase()),
     * never as given.
     *
     * A pattern ending in '/' or '/.' after a literal directory also reads
     * as what lies below it, 'app/Http/' as 'app/Http/*' (#184; one with a
     * wildcard in its directory, or naming the base or above it, excludes
     * nothing: directorySpelling()), and a relative one
     * with a '..' segment before its first wildcard as resolved on disk,
     * 'app/x/../Http/*' as 'app/Http/*' where 'app/x' is no link
     * (dotDotReading(), #234). The relative path is cut off the base by
     * excludeRelativePath(), which on POSIX keeps a '\' as the filename
     * byte it is there (#235), so 'w\/Http/*' names a directory 'w\' and
     * 'app/Http/*' no longer covers one named 'app\Http'; reported
     * locations (getRelativePath()) still read it as '/'.
     *
     * The typed spellings reflect the latest walk until setPaths() or
     * setBasePath() is called; with no walk since, only the path as given
     * is tried. The pattern readings do not need a walk: each walk
     * computes them, and when none has since the last setter the first
     * call here does, once (ensureExcludeReadings()), under the walk's
     * warning fence. So a consumer judging files of its own gets
     * '/app/Http/*', 'App/Http/*' and a pattern through a link to the base
     * on a fresh instance too.
     */
    protected function isExcludedPath(string $path): bool
    {
        $basePath = $this->ensureExcludeReadings();

        // excludeRelativePath() answers a path outside the base as given, and the
        // relative spellings keep matching it as they always have; but a
        // reading resolved under the base (#185-#187) is matched only
        // against the path's spelling under the base (baseRelativePath()),
        // or '<link to base>/*', read '*', covered every path anywhere.
        // The base made absolute is lexical, so under a base holding '..'
        // ('../proj') an absolute path is also placed by the base resolved
        // ($realBase), as the walk's spelling of the same file is (#246).
        $underBase = fn (string $spelling, string $base, ?string $absolute): ?string => self::baseRelativePath($spelling, $base, $absolute)
            ?? ($this->realBase === null ? null : self::baseRelativePath($spelling, $base, $this->realBase));

        foreach ([$path, ...$this->typedSpellings($path)] as $spelling) {
            $under = $underBase($spelling, $basePath, $this->absoluteBase);

            if ($this->matchesExcludePattern(ltrim(self::excludeRelativePath($spelling, $basePath), '/'), $spelling, $under, $basePath)) {
                return true;
            }

            // Under the base '.' or an absolute base, a spelling under it
            // that does not start with the base as stored is also judged as
            // the walk spells it, the base and all: 'vendor/V.php' as
            // './vendor/V.php' or '<base>/vendor/V.php', which '*' +
            // '/vendor/*' and '<T>/*' meet as they meet the walk's (#246).
            // Under any other base an absolute spelling is already placed
            // ($absoluteSpellingExcludePatterns) and a relative one is the
            // working directory's.
            $root = rtrim($basePath, '/\\');
            $walked = ($basePath === '.' ? '.' : $root).'/'.$under;

            if ($under !== null && ($basePath === '.' || self::isAbsolutePath($basePath)) && ! self::startsWithBase($spelling, $root)
                && $this->matchesExcludePattern(ltrim(self::excludeRelativePath($walked, $basePath), '/'), $walked, self::baseRelativePath($walked, $basePath, $this->absoluteBase), $basePath)) {
                return true;
            }
        }

        $folded = self::withSlashesFolded($path);

        if ($folded === $path) {
            return false;
        }

        $foldedBase = self::withSlashesFolded($basePath);
        $foldedAbsoluteBase = $this->absoluteBase === null ? null : self::withSlashesFolded($this->absoluteBase);

        foreach ([$folded, ...$this->typedSpellings($folded)] as $spelling) {
            if ($this->matchesExcludePattern(self::foldedRelativePath($spelling, $basePath, $foldedBase), $spelling, $underBase($spelling, $foldedBase, $foldedAbsoluteBase), $basePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $path's spelling under the base, or null where it does not lie under
     * it (#185 review): the one notion of "under the base" the readings
     * this resolves ($resolvedExcludePatterns) are matched by, in both of
     * isExcludedPath()'s passes alike, and so by the walk. The patterns as
     * written and respelled are matched against it too, which only adds:
     * '<cwd>/proj/app/H.php' under the base 'proj' matches 'app/*' as the
     * walk's 'proj/app/H.php' does, and so are the #131 readings, beside
     * the relative path excludeRelativePath() answers (#246).
     *
     * - A path that starts with the base as stored, on a segment boundary,
     *   is the part after it, as the walk's pathnames are. On POSIX the
     *   boundary is a '/' and nothing else (#235): '\' is a filename byte
     *   there, so '<T>/proj\evil/x.php' is a sibling of the base
     *   '<T>/proj', not below it, where relativeTo(), which reads '\' as
     *   '/', would have placed it. The cut is excludeRelativePath()'s, so
     *   the excludes have one rule for it; on Windows, where both separate,
     *   that is relativeTo()'s answer.
     * - A relative path that does not is relative to the base where the
     *   base is absolute - a consumer's 'app/Http/H.php' - and relative to
     *   the working directory where it is not: under the base 'proj',
     *   'other/x.js' is outside, as '<cwd>/other' is. Under the base '.'
     *   or '', which name the working directory, every relative path is
     *   the working directory's, and so the base's; one starting './' is
     *   then spelled without it by matchesExcludePattern()
     *   (belowTheDotBase()), not here.
     * - An absolute path that does not, under a relative base, is placed
     *   by the base made absolute ($absoluteBase): '<cwd>/proj/app/H.php'
     *   under 'proj' is 'app/H.php', the walk's spelling of the same file.
     *   Under an absolute base it is outside.
     * - Whatever it comes to, a path whose segments climb above where they
     *   started ('../x.js', 'app/../../x.js', the walk's
     *   'proj/../shared/...' for the entry '../shared') is outside.
     *
     * Absolute means a leading '/', and on Windows a leading '\' or a drive
     * letter too; on POSIX 'c:/x.php' is a relative path like any other.
     * Pure string work, once per spelling: $absoluteBase is computed with
     * the readings, never per file. The base made absolute is lexical, so
     * under a relative base such as '../p' an absolute path is placed only
     * when spelled through '<cwd>/../p', as relativeTo() places one only
     * when spelled through the base as stored.
     */
    private static function baseRelativePath(string $path, string $basePath, ?string $absoluteBase, bool $windows = DIRECTORY_SEPARATOR === '\\'): ?string
    {
        // The part of $path below $base, cut as excludeRelativePath() cuts
        // it (#235), or null where it is not below it.
        $below = static function (string $base) use ($path, $windows): ?string {
            $relative = self::excludeRelativePath($path, $base, $windows);

            return $relative === $path ? null : $relative;
        };
        $noBase = $basePath === '' || $basePath === '.';

        if (! $noBase && ($stripped = $below($basePath)) !== null) {
            $relative = $stripped;
        } elseif (! self::isAbsolutePath($path, $windows)) {
            $relative = $noBase || self::isAbsolutePath($basePath, $windows) ? $path : null;
        } else {
            $relative = $absoluteBase === null ? null : $below($absoluteBase);
        }

        return $relative === null || self::climbsOut($relative, $windows) ? null : ltrim($relative, '/');
    }

    /**
     * Whether $path names a location of its own rather than one relative to
     * a directory: a leading '/', and on Windows a leading '\' or a drive
     * letter too. On POSIX '\' is a filename byte and 'c:' an ordinary name.
     */
    private static function isAbsolutePath(string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): bool
    {
        return str_starts_with($path, '/') || ($windows && preg_match('#^(?:\\\\|[A-Za-z]:)#', $path) === 1);
    }

    /**
     * Whether the relative $path climbs above the directory it starts from:
     * some '..' segment goes past every name before it. 'app/../x' does
     * not, '../x' and 'app/../../x' do. '.' and empty segments are no
     * level. On Windows '\' separates too.
     */
    private static function climbsOut(string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): bool
    {
        $depth = 0;

        foreach (preg_split($windows ? '#[/\\\\]#' : '#/#', $path) ?: [] as $segment) {
            if ($segment === '..') {
                if (--$depth < 0) {
                    return true;
                }
            } elseif ($segment !== '' && $segment !== '.') {
                $depth++;
            }
        }

        return false;
    }

    /**
     * The relative path of $folded, a pathname with its runs of '/' folded
     * (withSlashesFolded(), #183), against the base folded the same way, or
     * null where it does not lie under it. Never the pathname itself, as
     * getRelativePath() falls back to: under a base stored as '<T>//proj'
     * the folded '<T>/proj/...' is not under the base as stored, and
     * matched as relative, 'var/*' read the first segment of <T> and
     * covered every file. Under the base '' or '.' it is the pathname, as
     * excludeRelativePath() answers for the path as given, and a './' one
     * is spelled below the base by matchesExcludePattern()
     * (belowTheDotBase()). The fold is of the pathname's own '/' bytes,
     * and the path is cut off the base as excludeRelativePath() cuts it, so
     * on POSIX 'app/\Http' stays a directory of its own, not 'app//Http'.
     */
    private static function foldedRelativePath(string $folded, string $basePath, string $foldedBase): ?string
    {
        if ($basePath === '' || $basePath === '.') {
            return $folded;
        }

        $relative = self::excludeRelativePath($folded, $foldedBase);

        return $relative === $folded ? null : ltrim($relative, '/');
    }

    /**
     * $path relative to $basePath, for matching against the excludes only:
     * on Windows getRelativePath()'s answer (PathHelper::relativeTo()),
     * where '\' is a separator; on POSIX the same cut with every '\' kept
     * as the filename byte it is there (#235). relativeTo() reads '\' as '/'
     * on every platform, so on POSIX a directory named 'w\' or '\w' could
     * not be named by an exclude ('w\/Http/*' met 'w//Http/H.php'), and
     * 'app/Http/*' covered a directory named 'app\Http', 'w/Http/*' one
     * named '\w', and 'app//Http/*' one named '\Http' in 'app'. Reported
     * locations still come from getRelativePath() and are unchanged. '' and
     * '.' answer the path as given (relativeTo() strips a leading './' run
     * under '.', as matchesExcludePattern() does for itself through
     * belowTheDotBase()), a path not under the base comes back unchanged,
     * and a leading '/' run left after the base is the caller's to trim;
     * only the base's trailing '/' are trimmed, since on POSIX a trailing
     * '\' is part of its last name.
     */
    private static function excludeRelativePath(string $path, string $basePath, bool $windows = DIRECTORY_SEPARATOR === '\\'): string
    {
        if ($windows) {
            return PathHelper::relativeTo($path, $basePath);
        }

        if ($basePath === '' || $basePath === '.') {
            return $path;
        }

        $base = rtrim($basePath, '/').'/';

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    /**
     * $path re-spelled under the typed spelling of every respelled scan root
     * it lies under - string work only, and none when no entry was miscased,
     * so it costs nothing per file in the common case. The root must end on
     * a segment boundary: '/' or the iterator's DIRECTORY_SEPARATOR.
     *
     * @return list<string>
     */
    private function typedSpellings(string $path): array
    {
        $spellings = [];

        foreach ($this->typedRoots as $root => $typedRoots) {
            $rest = (string) substr($path, strlen($root));

            if (str_starts_with($path, $root) && ($rest === '' || $rest[0] === '/' || $rest[0] === DIRECTORY_SEPARATOR)) {
                foreach (array_keys($typedRoots) as $typed) {
                    $spellings[] = $typed.$rest;
                }
            }
        }

        return $spellings;
    }

    /**
     * Match the compiled exclude patterns, and their on-disk respellings
     * (#113, #132), against both spellings of a path, the
     * relative one and the absolute one, as shouldAnalyzeFile() explains;
     * and their project-relative readings (#131) against the relative
     * one only ($projectRelativeExcludePatterns says why), and the readings
     * under the base (#185-#187) against its spelling under the base only
     * ($resolvedExcludePatterns says why).
     *
     * Only when none of them matches are the folded readings
     * ($foldedExcludePatterns, #133, #189) tried, against the same
     * spellings as the reading each came from, and one whose regex
     * matches - as written but for case, or by its normal reading's filter
     * - still has to be
     * confirmed on disk (foldsOnDisk()): '?pp/Http/H.PHP' covers
     * 'app/Http/H.php' where the volume says 'H.PHP' is 'H.php'. With no
     * such reading - the stock excludes have none - this costs nothing.
     *
     * Under the base '.' (or './') every pathname the walk yields starts
     * './', and both its relative spelling and the pathname itself came
     * here as './app/Http/H.php': no relative pattern matched that, and
     * matched as written its leading '.' segment met '.*', '.*' + '/*' and
     * '?/*', which excluded every file. Such a path (belowTheDotBase()) is
     * matched as its path below the base, 'app/Http/H.php' (and without
     * its inner '.' segments too), in place of both. A pattern led by '*'
     * is also matched against that path rooted, '/app/Http/H.php', in
     * place of the pathname, the way an absolute base's pathname is
     * matched: '*' + '/vendor/*' still covers 'vendor', and no segment of
     * the working directory is ever met. That is the one pattern the
     * rooted spelling is for: a leading '*' that needs a '/' to consume.
     * Any other pattern meets only the path below the base, so '.*'
     * covers only dot-directories, '?/*' nothing, a '?' never stands for
     * the rooted '/' ('?app/*' and '?R.php' cover nothing, as under an
     * absolute base), and a leading '/', which names a place on disk,
     * keeps '/*' covering nothing, as it never met './R.php'; its readings
     * under the base (#131, #185) still apply. A first segment of nothing
     * but wildcards with a '*' ('?*' + '/vendor/*') still meets the './'
     * pathname, which gives it the character before its '/' an absolute
     * base's pathname would (dotBaseSubjects()). The rooted spelling keeps
     * the path's inner '.' segments, so it is a tail of the pathname,
     * which is still what foldsOnDisk() is asked about. A path with no
     * leading './' is matched as before, and so is every path under any
     * other base, against the same subjects as before; './app/Http/*'
     * still matches, through its spelling without '.' segments
     * (excludeSpellings()).
     *
     * A null $relativePath (foldedRelativePath(), #183) is a path with no
     * relative spelling: only the patterns matched against $path are tried.
     * $underBase is $path's spelling under the base (baseRelativePath()),
     * null where it does not lie under it. Only it is matched by the
     * readings under the base ($resolvedExcludePatterns: #185, #186, #187)
     * and their folded readings, and, joined onto the base resolved,
     * by the absolute patterns $absoluteSpellingExcludePatterns holds
     * (#245). The #131 readings and theirs, and the patterns as written and
     * respelled, are matched against both, so the walk's and a consumer's
     * spelling of one file agree (#246). A folded reading's match is asked
     * of the disk for $path, and, where $path does not start with the base
     * as stored, for its spelling under the base as the walk spells it:
     * 'app/Http/H.php' under the base '.' as './app/Http/H.php'.
     */
    private function matchesExcludePattern(?string $relativePath, string $path, ?string $underBase, string $basePath): bool
    {
        $below = self::belowTheDotBase($path, $basePath);
        $relativePaths = match (true) {
            $below !== null => self::belowSpellings($below),
            $relativePath === null => [],
            default => self::relativeSpellings($relativePath),
        };
        $baseRelatives = match (true) {
            $underBase === null => [],
            $below !== null => $relativePaths,
            default => self::relativeSpellings($underBase),
        };
        $everyRelative = array_values(array_unique([...$relativePaths, ...$baseRelatives]));
        // What a pattern as written or respelled is matched against: the
        // pathname, or under the base '.' the spellings dotBaseSubjects()
        // picks for it.
        $asWritten = static fn (string $regex): array => $below === null
            ? [$path, ...$everyRelative]
            : [...self::dotBaseSubjects($regex, $path, $below), ...$everyRelative];

        foreach ([...$this->compiledExcludePatterns, ...$this->respelledExcludePatterns] as $regex) {
            foreach ($asWritten($regex) as $subject) {
                if (preg_match($regex, $subject) === 1) {
                    return true;
                }
            }
        }

        foreach ($this->projectRelativeExcludePatterns as $regex) {
            foreach ($everyRelative as $relative) {
                if (preg_match($regex, $relative) === 1) {
                    return true;
                }
            }
        }

        foreach ($this->resolvedExcludePatterns as $regex) {
            foreach ($baseRelatives as $relative) {
                if (preg_match($regex, $relative) === 1) {
                    return true;
                }
            }
        }

        if ($underBase !== null && $this->realBase !== null && $this->absoluteSpellingExcludePatterns !== []) {
            $absolute = rtrim($this->realBase, '/').'/'.($below ?? $underBase);

            foreach ($this->absoluteSpellingExcludePatterns as $regex) {
                if (preg_match($regex, $absolute) === 1) {
                    return true;
                }
            }
        }

        $subjects = ['relative' => $everyRelative, 'base' => $baseRelatives];
        // $path as the walk spells it below the base, for a spelling of it
        // that does not start with the base as stored (#246): only a path
        // that does can be asked of the disk (foldsOnDisk()), and every
        // subject under the base is a tail of this one.
        $root = rtrim($basePath, '/\\');
        $anchored = $underBase === null || self::startsWithBase($path, $root) ? null : $root.'/'.$underBase;

        // Whether $path holds a non-ASCII byte below the base, where alone
        // a name can fold (foldsOnDisk()): every subject is a tail of it,
        // so where it does not, no name there reads otherwise in NFC, and
        // a normal reading is skipped - unless a character of the pattern
        // is in NFC an ASCII one (KELVIN SIGN), which then decides alike
        // whatever lies above the name. Under a base '/home/José' the
        // walk's ASCII names are not read at all. Asked once, for the
        // first normal reading, so a pattern without one never resolves
        // the base here, and read from the relative path, which is $path
        // below the base, where there is one.
        $nonAscii = null;
        // Whether $path holds a byte a case variant starts its non-ASCII
        // part with ($variantLeads), asked once for every reading.
        $leads = null;
        $belowBase = fn (): bool => $relativePath !== null ? preg_match('/[\x80-\xff]/', $relativePath) === 1 : $this->nonAsciiBelowBase($path);

        foreach ($this->foldedExcludePatterns as $reading => [$cased, $normal, $segments, $against]) {
            $anyName = $normal !== null && $normal[1];

            if ($cased === null && ! $anyName && ! ($nonAscii ??= $belowBase())) {
                continue;
            }

            $starLast = $segments[count($segments) - 1][3] === 0;
            // Whether $path holds the case variants of every folding literal
            // it lacks a spelling of (caseVariantNeedles(), #281): asked once
            // per reading, of $path, which holds every subject's names, and
            // only where $path holds a byte one of them leads with and a
            // non-ASCII byte lies below the base, which every variant holds;
            // then a subject is searched for them only where $path holds
            // them, so a miss costs what it did before.
            $variants = null;

            // The first segment compiled as written, which is all
            // dotBaseSubjects() reads.
            foreach ($against === 'path' ? $asWritten($segments[0][0]) : $subjects[$against] as $subject) {
                // One regex per subject: the normal reading's filter, which
                // matches wherever the case-insensitive one does, where a
                // name may fold its normal form; else that one. A regex
                // that fails (preg_match() false: the backtrack limit, which
                // only a filter piece left to backtrack can reach, globBody())
                // is no answer, so the path is judged in full.
                // The filter reads a segment that folds normalisation as any
                // name, so it is used only for a path holding a spelling of
                // each (holdsEvery()); any other can only match as the
                // case-insensitive regex does.
                if ($normal !== null && ! self::holdsEvery($subject, $normal[3])) {
                    continue;
                }

                $held = $normal !== null && ($anyName || ($nonAscii ??= $belowBase())) && (self::holdsEvery($subject, $normal[2])
                    || (($variants ??= ($leads ??= $this->variantLeads !== '' && strpbrk($path, $this->variantLeads) !== false) && ($nonAscii ??= $belowBase()) && self::holdsEvery($path, $normal[2], true))
                        && self::holdsEvery($subject, $normal[2], true)));
                $filter = $held ? $normal[0] : $cased;

                if ($filter === null || preg_match($filter, $subject) === 0) {
                    continue;
                }

                // Keyed by the reading itself, not its regex, which two
                // letterless excludes ('*' + '/é/*', '*' + '/ñ/*') share; and
                // by $path's own directory too, which the disk was asked
                // about: a relative spelling ('app/Http'), or a subject
                // under the base '.', is the same string for another path
                // elsewhere.
                $cut = $starLast ? strrpos($subject, '/') : false;
                $key = $cut !== false && ! str_contains(substr($subject, $cut), "\n")
                    ? $reading."\0".substr($path, 0, (int) strrpos($path, '/'))."\0".substr($subject, 0, $cut) : null;

                if ($key !== null && isset($this->foldedVerdicts[$key])) {
                    if ($this->foldedVerdicts[$key]) {
                        return true;
                    }

                    continue;
                }

                $covers = $this->foldsOnDisk($path, $subject, $segments, $cased, $normal)
                    || ($anchored !== null && $this->foldsOnDisk($anchored, $subject, $segments, $cased, $normal));

                if ($key !== null) {
                    if (count($this->foldedVerdicts) >= 4096) {
                        $this->foldedVerdicts = [];
                    }

                    $this->foldedVerdicts[$key] = $covers;
                }

                if ($covers) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether $subject holds, for each list in $needles (foldedPattern()),
     * one of its byte strings, ASCII case folded (stripos(), which folds
     * nothing else): a name reads as a segment that folds normalisation
     * only where it holds the segment as written, in NFC or in NFD (#189).
     * So the normal reading's filter, which reads such a segment as any
     * name, and the search behind it, run only for a path that can fold,
     * and no name is normalised for the rest. With $caseless, a list none
     * of whose byte strings is there is still held where the subject holds
     * one of the first one's case variants (caseVariantNeedles(), #281), so
     * an 'Éx.php' reads as 'éx.php'; else a name that is canonically
     * equivalent yet holds none of them is not folded: one stored mixing
     * the two forms ('é' + 'a' + U+0308), one holding a singleton (ANGSTROM
     * SIGN, OHM SIGN), or one with marks out of canonical order.
     *
     * @param list<list<string>> $needles
     */
    private static function holdsEvery(string $subject, array $needles, bool $caseless = false): bool
    {
        foreach ($needles as $spellings) {
            foreach ($spellings as $needle) {
                if (stripos($subject, $needle) !== false) {
                    continue 2;
                }
            }

            if (! $caseless) {
                return false;
            }

            foreach (self::$caseVariantNeedles[$spellings[0]] ??= self::caseVariantNeedles($spellings) as $needle) {
                if (stripos($subject, $needle) !== false) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * The byte strings one of which, ASCII case folded, a name holds that
     * differs from a folding literal holding a non-ASCII byte only in
     * Unicode case and normal form (#281), where it holds none of the
     * literal's $spellings (foldedPattern(), the literal as written
     * first): the first non-ASCII character of the literal's NFC in each
     * of its cases (IntlChar's lowercase, uppercase, titlecase and case
     * fold, one code point each), each in NFC and in NFD, between the
     * ASCII runs on either side of it, less those with no non-ASCII byte,
     * which no folding name is ('Sd' for 'ſd'), and those stripos() would
     * find alike with a spelling or an earlier one. So 'éx.php' gives 'Éx.php'
     * and NFD 'CAFE' + U+0301 '.php' gives 'CAFé.php', which an NFC
     * 'café.php' holds; the filter costs one stripos() more per variant,
     * and a tree of 'Se' + U+0301 + 'rvice1' names under '*' + '/é1/*.php'
     * is still not read for a fold. Only a filter: caselessAlike() and the
     * volume decide (segmentFolds()), and confirm every fold. The needles
     * come from the first non-ASCII character alone, so whether a name
     * reaching the literal's case only through more than one code point
     * folds depends on what that character admits: '*' + '/Éß.php' drops
     * an on-disk 'ÉSS.php', whose 'É' a needle holds, while '*' + '/ßa.php'
     * keeps 'SSa.php' and '*' + '/ÉSS.php' keeps 'Éß.php', which hold none.
     * A name stored mixing the normal forms holds none either and is not
     * folded, as before. None without ext-intl's IntlChar or mbstring
     * ($mbstring is false in tests only). Kept for the process in
     * $caseVariantNeedles.
     *
     * @param list<string> $spellings
     * @return list<string>
     */
    private static function caseVariantNeedles(array $spellings, ?bool $mbstring = null): array
    {
        if (count(self::$caseVariantNeedles) >= 4096) {
            self::$caseVariantNeedles = [];
        }

        if (! class_exists(\IntlChar::class) || ! ($mbstring ?? function_exists('mb_ord')) || preg_match('/^([\x00-\x7f]*)([^\x00-\x7f])([\x00-\x7f]*)/u', self::nfc($spellings[0]), $parts) !== 1) {
            return [];
        }

        $needles = [];

        foreach (self::caseForms($parts[2]) as $form) {
            $needle = $parts[1] . $form . $parts[3];

            // A name with no non-ASCII byte never folds (caselessAlike()).
            if (preg_match('/[\x80-\xff]/', $needle) !== 1) {
                continue;
            }

            foreach ($spellings as $seen) {
                if (strcasecmp($seen, $needle) === 0) {
                    continue 2;
                }
            }

            $needles[] = $needle;
        }

        return $needles;
    }

    /**
     * $char, one code point, in each of its cases (itself, then IntlChar's
     * lowercase, uppercase, titlecase and case fold, one code point each),
     * each in NFC and in NFD, less those strcasecmp() finds alike with an
     * earlier one (#281): 'é' gives 'é', 'e' + U+0301 and 'É'. Only a case
     * whose caselessForm() is the character's own: 'İ' lowercases to an
     * ASCII 'i' one code point at a time, but folds to 'i' + U+0307, so no
     * name folds 'id' into 'İd', and read as one the aligner bound '*' +
     * '/İd/*' earliest on an ASCII 'id' above the real name, sending every
     * file below to the search of every alignment (#281 review); 'ı' keeps
     * no 'I' alike. 'ſ' keeps 's' and 'S', which fold as it does. Called
     * only with ext-intl and mbstring loaded.
     *
     * @return list<string>
     */
    private static function caseForms(string $char): array
    {
        $code = (int) mb_ord($char, 'UTF-8');
        $caseless = self::caselessForm($char);
        $forms = [];

        // FOLD_CASE_DEFAULT spelled out: PHP 8.1 requires the argument.
        foreach ([$code, \IntlChar::tolower($code), \IntlChar::toupper($code), \IntlChar::totitle($code), \IntlChar::foldCase($code, \IntlChar::FOLD_CASE_DEFAULT)] as $case) {
            $cased = (string) mb_chr((int) $case, 'UTF-8');

            if (self::caselessForm($cased) !== $caseless) {
                continue;
            }

            foreach ([$cased, (string) \Normalizer::normalize($cased, \Normalizer::FORM_D)] as $form) {
                foreach ($forms as $seen) {
                    if (strcasecmp($seen, $form) === 0) {
                        continue 2;
                    }
                }

                $forms[] = $form;
            }
        }

        return $forms;
    }

    /**
     * Whether $name and $literal, a folding literal that holds a non-ASCII
     * byte and is valid UTF-8 (foldedPattern()), differ only in Unicode
     * case and normal form (caselessForm(), #281): 'Éx.php' for 'éx.php',
     * NFC 'café.php' for NFD 'CAFE' + U+0301 '.php'. Only from the string,
     * which says no more than that the volume may hold them as one name
     * (segmentFolds()). A name with no non-ASCII byte is left to
     * strcasecmp(), as its NFC is. Only with mbstring loaded.
     */
    private static function caselessAlike(string $literal, string $name): bool
    {
        return preg_match('/[\x80-\xff]/', $name) === 1 && function_exists('mb_convert_case') && preg_match('//u', $name) === 1
            && self::caselessForm($literal) === self::caselessForm($name);
    }

    /**
     * Whether $path starts with the base and holds a non-ASCII byte below
     * it (matchesExcludePattern(), #189).
     */
    private function nonAsciiBelowBase(string $path): bool
    {
        $root = rtrim($this->getBasePath(), '/\\');

        return self::startsWithBase($path, $root) && preg_match('/[\x80-\xff]/', substr($path, strlen($root))) === 1;
    }

    /**
     * Whether $path starts with $root, the base as stored with its trailing
     * separators trimmed, on a segment boundary: where alone a name can be
     * asked of the disk (foldsOnDisk()). Pure string work.
     */
    private static function startsWithBase(string $path, string $root): bool
    {
        return str_starts_with($path, $root) && in_array(substr($path, strlen($root), 1), ['/', DIRECTORY_SEPARATOR], true);
    }

    /**
     * Whether $path, which a folded exclude's regex matched in $subject
     * (its own spelling, or a relative spelling of it, which is always a
     * tail of it), names what the pattern spelled (#133): whether some
     * alignment of the pattern's $segments (foldedPattern()) with
     * $subject's, each pattern segment over a run of one or more subject
     * segments as its regex would line it up, has every pattern segment
     * matched as written, or folded where the volume confirms it
     * (segmentFolds()).
     *
     * A subject ending in a newline is also read without it, as the last
     * segment's '$' reads it, so a fold applies wherever master's did:
     * '*' + '/x.js' to '<base>/app/Lib/X.js' followed by a newline.
     *
     * Only names below the base as a string fold, where the walk's names
     * come from: one of the base's own segments, or a path that does not
     * start with the base, is matched as written and stays a miss, as
     * onDiskPattern() leaves the base alone; matchesExcludePattern() asks
     * again for such a path's spelling under the base (#246). A path that
     * starts with the base and leaves it through '..' ('<base>/../other/Http/O.php', as
     * the walk spells an entry '../other') is asked of the disk like any
     * other, so its segments fold where that volume folds them. The base
     * is resolved here, outside any fence: getBasePath() may be
     * overridden.
     *
     * @param list<array{string, string|null, string|null, int|null}> $segments
     * @param array{string, bool, list<list<string>>, list<list<string>>, string}|null $normal
     */
    private function foldsOnDisk(string $path, string $subject, array $segments, ?string $cased = null, ?array $normal = null): bool
    {
        $root = rtrim($this->getBasePath(), '/\\');
        $at = strlen($path) - strlen($subject);

        // On Windows the relative path reads '\' as '/' (excludeRelativePath()),
        // so the tail is compared that way.
        if (! self::startsWithBase($path, $root) || $at < 0 || str_replace('\\', '/', substr($path, $at)) !== str_replace('\\', '/', $subject)) {
            return false;
        }

        return $this->foldsAt($path, $subject, $at, $segments, $cased, $normal, $root)
            || (str_ends_with($subject, "\n") && $this->foldsAt($path, substr($subject, 0, -1), $at, $segments, $cased, $normal, $root));
    }

    /**
     * foldsOnDisk() for $subject at $at in $path.
     *
     * Every alignment is tried, not only the one a regex picked (#190):
     * a greedy '*' lined '*' + '/HTTP/*' up with the last 'http' of
     * 'app/Http/cs/http/X.php', which a case-sensitive volume linked in at
     * 'cs' keeps apart from 'HTTP', and never asked about 'Http', which the
     * volume holding 'app' folds it to; bound earliest (globBody()), it
     * misses the same way on 'app/http/cs/Http/X.php'. First foldableNames()
     * turns away a subject no name of which can still fold. Then the
     * alignment the case-insensitive regex ($cased) picks is tried, as
     * before #190, and the one the normal reading's aligner ($normal[4])
     * picks, each read from the empty groups that start the segments and
     * every segment checked against $subject itself; each
     * puts a folding segment on the earliest name spelling it. The names
     * already found unable to fold, the base's own 'http' for one, are
     * blanked first, so that the earliest is one that can (#298), but for
     * a name some segment matches as written, which is left for that
     * segment and may still take the second attempt. Where both
     * fail, both are tried on $subject as it is, then with every name that
     * cannot fold blanked (#249 review), each text once. On a volume that
     * folds, one of them is almost always the
     * one (#272). Only where all fail is every alignment
     * searched, and not enumerated: $known says, for each pattern segment
     * and subject segment, whether the pattern from the one matches the
     * subject from the other, filled from the end. A segment that spans a
     * bounded number of names (a literal spans one) costs that many
     * checks per cell, and one of nothing but '*' none, since it covers a
     * run from j exactly where it covers the one from j + 1 or stops at j;
     * only a segment such as '*Test' tries every run, as its regex would.
     * So a near miss costs about the pattern's segments times the
     * subject's, and only such a segment squares the subject's. Each run
     * is cut from $subject at the offsets of its '/'s, never rebuilt. A
     * fold is asked of the disk only where the rest of the pattern already
     * matches what follows it, and each pair of names once per
     * configuration or walk ($foldedNames). The probes run under fenced(),
     * so no probe's warning reaches the host's handler.
     *
     * @param list<array{string, string|null, string|null, int|null}> $segments
     * @param array{string, bool, list<list<string>>, list<list<string>>, string}|null $normal
     */
    private function foldsAt(string $path, string $subject, int $at, array $segments, ?string $cased, ?array $normal, string $root): bool
    {
        // Where each subject segment starts, and one past the end.
        $starts = [0];

        for ($slash = strpos($subject, '/'); $slash !== false; $slash = strpos($subject, '/', $slash + 1)) {
            $starts[] = $slash + 1;
        }

        $names = count($starts);
        $starts[] = strlen($subject) + 1;

        $foldable = $this->foldableNames($path, $subject, $segments, $starts, $root, $at, false);

        if (! in_array(true, $foldable, true)) {
            return false;
        }

        // The subject with each name that cannot fold ($foldable)
        // blanked to NUL bytes, which '*' and '?' still read: lined up in
        // it, a folding segment passes over the base's own 'http' in
        // '/srv/http/proj', and a name already refused, for a later one
        // (#249 review). Its offsets are the subject's, and it only picks
        // an alignment, checked against the subject itself.
        $blank = static function (array $foldable) use ($subject, $starts, $names): string {
            $blanked = $subject;

            foreach ($foldable as $j => $can) {
                $length = $starts[$j + 1] - 1 - $starts[$j];
                $length -= $j === $names - 1 && str_ends_with($subject, "\n") ? 1 : 0;

                if ($can === false) {
                    $blanked = substr_replace($blanked, str_repeat("\0", $length), $starts[$j], $length);
                }
            }

            return $blanked;
        };

        // '*' reads as '.*' does (globBody()), stopping at a newline.
        $newline = str_contains($subject, "\n");

        return $this->fenced(function () use ($segments, $subject, $foldable, $blank, $starts, $names, $newline, $path, $root, $at, $cased, $normal): bool {
            // A name a segment matches as written may be that segment's, as
            // the base's 'http' is the 'h*' of '*' + '/h*' + '/HTTP/*.php'.
            foreach (array_keys($foldable, false, true) as $j) {
                foreach ($segments as [$regex, , , $span]) {
                    if ($span !== 0 && preg_match($regex, substr($subject, $starts[$j], $starts[$j + 1] - 1 - $starts[$j])) === 1) {
                        $foldable[$j] = null;
                    }
                }
            }

            // Each regex marks where every segment starts with an empty
            // group; a segment ends a '/' before the next one starts, the
            // last at the end, a trailing newline its '$' read included.
            // Every segment is then checked against the subject itself, so
            // a blanked name never stands for a literal, a NUL byte one
            // included (#249 review).
            $tried = [];

            foreach ([$blank($foldable), $subject, null] as $read) {
                // Every name is asked about only where the others fail.
                $read ??= $blank($this->foldableNames($path, $subject, $segments, $starts, $root, $at));

                if (in_array($read, $tried, true)) {
                    continue;
                }

                $tried[] = $read;

                foreach ([$cased, $normal === null ? null : $normal[4]] as $regex) {
                    if ($regex === null || preg_match($regex, $read, $match, PREG_OFFSET_CAPTURE) !== 1) {
                        continue;
                    }

                    $aligned = true;

                    foreach ($segments as $g => $segment) {
                        $from = $match[$g + 1][1];
                        $to = isset($match[$g + 2]) ? $match[$g + 2][1] - 1 : strlen($subject);
                        $aligned = $aligned && $this->segmentFolds($segment, substr($subject, $from, $to - $from), $at + $from, $path, $root);
                    }

                    if ($aligned) {
                        return true;
                    }
                }
            }

            $known = [count($segments) => [$names => true]];

            for ($i = count($segments) - 1; $i >= 0; $i--) {
                $span = $segments[$i][3];

                for ($j = $names - 1; $j >= 0; $j--) {
                    // A cell is set only where the pattern matches from it.
                    if ($span === 0 && ! $newline) {
                        if (isset($known[$i + 1][$j + 1]) || isset($known[$i][$j + 1])) {
                            $known[$i][$j] = true;
                        }

                        continue;
                    }

                    $last = $span === null || $span === 0 ? $names : min($names, $j + $span);

                    for ($k = $j + 1; $k <= $last && ! isset($known[$i][$j]); $k++) {
                        if (isset($known[$i + 1][$k]) && $this->segmentFolds($segments[$i], substr($subject, $starts[$j], $starts[$k] - $starts[$j] - 1), $at + $starts[$j], $path, $root)) {
                            $known[$i][$j] = true;
                        }
                    }
                }
            }

            return isset($known[0][0]);
        });
    }

    /**
     * For each name of $subject, at $starts, whether it could still fold
     * to what $segments spell (foldsAt()): null for a name none of the
     * folding literals spells otherwise but for ASCII case, or, where it
     * folds normalisation, for case and normal form, ASCII or Unicode
     * (segmentFolds()); true for such a name below the base ($root) that
     * no earlier probe already found to be
     * another name ($foldedNames); false for any other such name, one of
     * the base's own or one refused. Where no name is true, and the
     * volume keeps 'HTTP' and 'http', or the two forms of 'Café', apart,
     * every file below them costs a string comparison per name rather
     * than a search of every alignment (#190); a false name is passed over
     * when the pattern is lined up (#249 review, #298). Not $whole, the
     * list stops at the first true name.
     *
     * @param list<array{string, string|null, string|null, int|null}> $segments
     * @param list<int> $starts
     * @return list<bool|null>
     */
    private function foldableNames(string $path, string $subject, array $segments, array $starts, string $root, int $at, bool $whole = true): array
    {
        $literals = [];

        foreach ($segments as [, $literal, $nfc]) {
            if ($literal !== null) {
                $literals[$literal] = $nfc;
            }
        }

        $foldable = [];

        foreach (explode('/', $subject) as $j => $name) {
            $offset = $at + $starts[$j];
            $below = $offset > strlen($root);
            $refused = fn (string $typed): bool => ! $below || ($this->foldedNames[rtrim(self::withSlashesFolded(substr($path, 0, $offset - 1)), '/').'/'][$typed.'/'.$name] ?? true) === false;

            // The last name is also read without a trailing newline, as
            // segmentFolds() reads it, the literal then typed with it.
            $bare = $j === count($starts) - 2 && str_ends_with($name, "\n") ? substr($name, 0, -1) : $name;
            $can = null;

            foreach ($literals as $literal => $nfc) {
                foreach (array_unique([$name, $bare]) as $read) {
                    $alike = strcasecmp($literal, $read) === 0 || ($nfc !== null && (strcasecmp($nfc, self::nfc($read)) === 0 || self::caselessAlike($literal, $read)));

                    if ($literal !== $read && $alike) {
                        $can = $can === true || ! $refused($literal.substr($name, strlen($read)));
                    }
                }
            }

            $foldable[] = $can;

            if ($can === true && ! $whole) {
                break;
            }
        }

        return $foldable;
    }

    /**
     * Whether $run, the subject segments one pattern segment lines up with
     * in foldsAt(), starting at $offset in $path, is what $segment names
     * ([regex, literal, its NFC, span], foldedPattern()): matched as
     * written, or else, for a folding literal, spelled as the pattern
     * spells it and confirmed on disk. The regex is one segment's glob
     * compiled by globBody(), which never reaches the backtrack limit.
     *
     * A folding literal spells it as written, where the two differ only in
     * ASCII case (#133; strcasecmp(), which no locale changes) or, where
     * it folds normalisation, in ASCII case and normal form (#189),
     * compared in NFC, or in Unicode case and normal form (#281,
     * caselessAlike()): 'CAFÉ' and NFD 'CAFE' + U+0301 for 'café', as the
     * walk and a literal exclude fold them.
     *
     * The name must lie below the base ($root) and be one on-disk name
     * with the spelling in its directory (sameName()) - never decided from
     * the string, since a case-sensitive volume, or a case-sensitive
     * directory mounted below a case-insensitive one, holds 'Http' and
     * 'HTTP' as two names, ext4 holds the two normal forms of 'café' as
     * two, and a hard link 'foo.php' of 'Foo.php' is a second name. The
     * answers are kept in $foldedNames, keyed by the directory with its
     * runs of '/' folded and no trailing one, so a consumer's
     * '<base>/app//Http/H.php' probes and caches 'app' once, as the walk's
     * spelling does (#183), not as a second directory 'app//'. Only under
     * fenced().
     *
     * @param array{string, string|null, string|null, int|null} $segment
     */
    private function segmentFolds(array $segment, string $run, int $offset, string $path, string $root): bool
    {
        [$regex, $literal, $nfc] = $segment;

        if (preg_match($regex, $run) === 1) {
            return true;
        }

        // The last segment's '$' also reads a run ending in a newline
        // without it: the literal is then typed with the newline put back,
        // as before #190, so an on-disk 'X.js' + newline is asked as that.
        $newline = ! str_ends_with($regex, 'D') && str_ends_with($run, "\n") ? "\n" : '';
        $typed = null;

        foreach (array_unique([$run, substr($run, 0, strlen($run) - strlen($newline))]) as $bare) {
            if ($typed === null && $literal !== null && (strcasecmp($literal, $bare) === 0 || ($nfc !== null && (strcasecmp($nfc, self::nfc($bare)) === 0 || self::caselessAlike($literal, $bare))))) {
                $typed = $literal.($bare === $run ? '' : $newline);
            }
        }

        if ($typed === null || $offset <= strlen($root)) {
            return false;
        }

        // A literal holds no '/', so neither does the run it reads.
        $dir = rtrim(self::withSlashesFolded(substr($path, 0, $offset - 1)), '/');

        return $this->foldedNames[$dir.'/'][$typed.'/'.$run] ??= $this->sameName($dir, $typed, $run);
    }

    /**
     * Whether $typed and $name, variants of each other in ASCII case (#133),
     * Unicode normalisation (#189) or Unicode case (#281), are one name in
     * $dir. They must
     * reach one file by lstat() dev and
     * inode, which a case-sensitive volume answers no to wherever they are
     * two names or one of them is none. A directory, or a file with one
     * link, has one name, so there that settles it, as it does for
     * unlistedSpelling() (#112) - with no listing, so a directory of
     * thousands is not read per file. A file with more links may be
     * reached under names the volume keeps apart, and an inode of 0 (older
     * Windows builds) tells nothing, so there both spellings must come out
     * as one on-disk name from probedSpelling(), the check onDiskPattern()
     * gives the literal prefix, on a listing kept in $foldListings so the
     * directory is listed once. Where $dir cannot be listed (0111), such
     * a file's two spellings are one name exactly where unlistedSpelling()
     * folds the walk's spellings of it (unlistedNamesFold()): they differ
     * only in normal form on macOS (#278, #301), or they are case variants
     * (caseVariants() - ASCII case, or Unicode case and normalisation as
     * HFS+ folds them, #194; as full case folding does on APFS, #300; or as
     * simple case folding does, off case-insensitive HFS+, #279) and the
     * volume really holding $dir folds case (foldsCase(), #129, #280)
     * or the file's own case spellings show $dir does (linksFoldCase(), #193).
     * So an exclude below 0111 drops nothing the walk keeps apart. One with
     * no wildcard also drops whatever the walk folds into one; one with a
     * wildcard only where its segment reads the name in the first place,
     * which '*' + '/ÉSS.php' does not for 'Éß.php'. All this takes a volume
     * that folds case to fold normalisation too, as APFS, HFS+ and ext4
     * casefold do; a volume that folds case and not normalisation (NTFS, ZFS
     * with normalization=none) could hold the NFC and NFD spelling as two
     * links of one file, and there both the walk and an exclude take them for
     * one name. That risk is accepted (#194): only a listing, which 0111
     * refuses, could tell. A directory or a file with one link was settled by
     * its inode above, so '*' + '/café/*' still covers an NFD 'app/café/C.php'
     * below a 0111 'app'. Only under fenced(). $folds replaces
     * volumeFoldsCase() in tests only.
     *
     * @param (\Closure(string): bool)|null $folds
     */
    private function sameName(string $dir, string $typed, string $name, ?\Closure $folds = null): bool
    {
        $typedStat = @lstat($dir.'/'.$typed);
        $stat = @lstat($dir.'/'.$name);

        if ($typedStat === false || $stat === false || $typedStat['dev'] !== $stat['dev'] || $typedStat['ino'] !== $stat['ino']) {
            return false;
        }

        if ($stat['ino'] !== 0 && (($stat['mode'] & 0170000) === 0040000 || $stat['nlink'] === 1)) {
            return true;
        }

        $this->listings = $this->foldListings;
        $this->normalForms = $this->foldNormalForms;

        try {
            // A listable directory always lists '.' and '..', so [] is one
            // that cannot be listed.
            if (($this->listings[$dir.'/'] ??= self::listing($dir.'/')) === []) {
                return self::unlistedNamesFold($dir, $name, $typed, $stat, $folds ?? $this->volumeFoldsCase(...));
            }

            return ($spelling = $this->probedSpelling($dir, $typed)) !== null && $spelling === $this->probedSpelling($dir, $name);
        } finally {
            $this->foldListings = $this->listings;
            $this->foldNormalForms = $this->normalForms;
        }
    }

    /**
     * Where to walk for one configured path.
     *
     * Joined onto the base path first, exactly as before #96. Only when that
     * names nothing is an entry spelling out a location inside the base path -
     * base_path('app') in a config file - rewritten to its remainder. join()
     * strips leading separators, so such an entry used to be appended to the
     * base: '/srv/app' walked '/srv/srv/app', found nothing, and the analyzer
     * passed having read no file (#96).
     *
     * The join wins whenever it exists because the string alone cannot decide.
     * Under a top-level base such as Docker's WORKDIR /app, '/app' is both the
     * base itself and the project-relative 'app' directory, and the latter is
     * what it always meant. This way the fix only changes entries that
     * scanned nothing. The remainder is joined rather than walked raw so that
     * reported paths, '.' collapsing (#84) and exclude matching come out
     * byte-identical to the relative spelling.
     */
    private static function scanRoot(string $basePath, string $path, bool $windows = DIRECTORY_SEPARATOR === '\\'): string
    {
        $fullPath = PathHelper::join($basePath, $path, $windows);

        // Under open_basedir this warns for any path outside the allowed list
        // - an entry such as '../shared', or every entry under a base outside
        // it - and the warning, through a host handler that throws, ended the
        // analysis before any path was walked (#106). The walk calls this
        // only inside resolveRoots(), whose handler swallows it; a refused
        // path answers false and is recorded missing, as it is with no
        // handler. '@' as well, like realpath() in remainderUnderBase().
        if (@file_exists($fullPath)) {
            return $fullPath;
        }

        $remainder = self::remainderUnderBase($path, $basePath, windows: $windows);

        return $remainder === null ? $fullPath : PathHelper::join($basePath, $remainder, $windows);
    }

    /**
     * The part of $path below $basePath, or null when $path is not inside it.
     *
     * Only an entry inside the base path is read as absolute. Anything else -
     * '/', '/app', '\app' on Windows, 'a:/b', an absolute path elsewhere - is joined
     * onto the base exactly as before: a leading separator meaning
     * project-relative is an established convention (Laravel's
     * base_path('/app'), join('/var/www/project', '/src')), and treating '/'
     * as the filesystem root would walk the whole disk. An absolute path
     * outside the base therefore still scans nothing, as it did before #96;
     * that is accepted for now.
     *
     * The comparison is lexical first, against an absolute base only - a
     * relative base such as '0' would otherwise rewrite '0/x' to 'x'. Failing
     * that, an entry with a leading separator is compared by realpath(), so a
     * symlinked spelling of the base (/var vs /private/var on macOS) is still
     * recognised. The realpath branch is limited to such entries because a
     * relative one would resolve against the working directory. No case
     * folding below the drive letter: that would be wrong on case-sensitive
     * filesystems. A miscased spelling of the base is still recognised where
     * the filesystem says it is the same directory (step 2).
     *
     * Order matters, and each step exists because the one after it resolves
     * more than it should:
     * 1. The entry as text against the base as given - cheap, and the common
     *    case.
     * 2. The entry's prefixes, shortest first, until one is the base: its
     *    realpath() equals realpath(base), or failing that it is the same
     *    directory (sameDirectory()). The rest of the entry is the remainder
     *    as typed. This finds the base however it is reached (/var vs
     *    /private/var, a second link to the project) without resolving
     *    anything below it. The identity check is for case-insensitive
     *    filesystems (macOS APFS, Windows NTFS by default), where realpath()
     *    keeps the case it was given: with base '/t/proj', the entry
     *    '/t/PROJ/app' resolved to '/t/PROJ', never matched, and was scanned
     *    as nothing and recorded missing although the directory exists. On a
     *    case-sensitive filesystem '/t/PROJ' is another directory, or none,
     *    so nothing changes there. A prefix that is the base but leaves a
     *    remainder with '..' does not end the walk: '/t/PROJ/../proj/x'
     *    matches at '/t/PROJ', is refused there, and is claimed at
     *    '/t/PROJ/../proj'. Every prefix that matches is the base itself and
     *    a '..' remainder is always refused, so going on cannot claim a path
     *    outside it.
     * 3. realpath() of the whole entry, for a symlink from outside the base
     *    that points into it, where no prefix resolves to the base.
     * Resolving the whole entry any earlier resolves every symlink inside the
     * base too, so 'applink' came back as 'app' and excludes written against
     * 'applink/*' stopped applying.
     *
     * An entry or base holding a NUL byte never reaches steps 2 and 3: it
     * names nothing on any filesystem, and realpath() throws for it (#105).
     *
     * $sameDirectory replaces sameDirectory() in tests only, so the identity
     * branch can be exercised on a case-sensitive filesystem as well.
     *
     * On POSIX an entry that starts with '\' is never inside the base (#242):
     * '\' is a filename byte there, so '\w' is one relative name, and
     * PathHelper::join() keeps it. Read lexically it was '/w', and resolved
     * by realpath() it named '\w' in the working directory, so either could
     * claim a directory the entry does not name. On Windows it is a
     * separator, and such an entry is compared as before.
     *
     * @param (\Closure(string, string): bool)|null $sameDirectory
     */
    private static function remainderUnderBase(string $path, string $basePath, ?\Closure $sameDirectory = null, bool $windows = DIRECTORY_SEPARATOR === '\\'): ?string
    {
        if (! $windows && str_starts_with($path, '\\')) {
            return null;
        }

        if (preg_match('#^(?:[/\\\\]|[A-Za-z]:[/\\\\])#', $basePath) === 1) {
            $remainder = self::relativeRemainder($path, $basePath, $windows);

            if ($remainder !== null) {
                return $remainder;
            }
        }

        if (! str_starts_with($path, '/') && ! str_starts_with($path, '\\')) {
            return null;
        }

        // Every realpath() is silenced, as FileParser silences token_get_all():
        // under open_basedir it warns for any path outside the allowed list,
        // and a host that turns warnings into exceptions (Laravel's
        // HandleExceptions) would fail an analysis that the pre-#96 walk,
        // which never called realpath(), passed. A path holding a NUL byte
        // names nothing, and realpath() throws a ValueError for it rather than
        // warn, which neither '@' nor a handler stops (#105); it is answered
        // before any is called.
        if (str_contains($path, "\0") || str_contains($basePath, "\0")) {
            return null;
        }

        $realBase = @realpath($basePath);

        if ($realBase === false) {
            return null;
        }

        // Shortest prefix first, one realpath() each, stopping at the first
        // that is the base and leaves a remainder without '..'. The rest of
        // the entry is kept as typed.
        preg_match_all('#[/\\\\]+#', $path, $separators, PREG_OFFSET_CAPTURE);
        $sameDirectory ??= self::sameDirectory(...);

        foreach ([...$separators[0], ['', strlen($path)]] as [, $offset]) {
            $realPrefix = $offset > 0 ? @realpath(substr($path, 0, $offset)) : false;

            if ($realPrefix !== false && ($realPrefix === $realBase || $sameDirectory($realPrefix, $realBase))) {
                $remainder = self::relativeRemainder($realBase.'/'.substr($path, $offset), $realBase, $windows);

                if ($remainder !== null) {
                    return $remainder;
                }
            }
        }

        $realPath = @realpath($path);

        return $realPath === false ? null : self::relativeRemainder($realPath, $realBase, $windows);
    }

    /**
     * Whether two paths that realpath() has already resolved name the same
     * directory, by device and inode: on a case-insensitive filesystem
     * '/t/PROJ' and '/t/proj' are one directory that realpath() spells two
     * ways. Only resolved paths are passed, so stat() is never asked about a
     * missing path or one outside open_basedir - realpath() has already
     * answered false for those - and adds no warning the walk did not have.
     * It is silenced all the same, like every realpath() above, for a path
     * removed in between. An inode of 0 means the platform reported none
     * (older Windows builds), and would make every path on a drive the
     * base, so it never matches.
     */
    private static function sameDirectory(string $realPath, string $realBase): bool
    {
        $path = @stat($realPath);
        $base = @stat($realBase);

        return $path !== false && $base !== false && $path['ino'] !== 0
            && $path['dev'] === $base['dev'] && $path['ino'] === $base['ino'];
    }

    /**
     * Strip $basePath off $path on a segment boundary, comparing both with
     * forward slashes, repeated separators collapsed and '.' segments dropped.
     * The boundary is what stops base '/p' from claiming '/proj/x'. On
     * Windows a drive letter is upper-cased, behind a '\\?\' or '\\.\' prefix
     * too (#247), since Windows never tells 'c:' from 'C:': 'c:\proj\app'
     * under base 'C:\proj' used to be refused, and a drive-letter entry never
     * reaches the realpath() steps that could have matched it. Only the
     * letter is folded: the case of the rest of a path is the filesystem's
     * business, not this comparison's. On POSIX 'c:' and 'C:' are two
     * ordinary directories, so nothing is folded there. The POSIX root '/'
     * claims nothing: joining onto it already answers the path itself. A
     * drive root ('C:\') normalises to 'C:' and does claim what lies below
     * it, which joins back to the same path.
     *
     * A remainder with a '..' segment is refused: '/p/..' and
     * '/p/app/../../outside' start with '/p' but resolve outside it, where the
     * anchored excludes cannot reach ('../p/vendor/...' escapes 'vendor/*').
     * That leaves '..' to the realpath() comparison, which resolves it, so an
     * entry that stays inside the base is still claimed.
     */
    private static function relativeRemainder(string $path, string $basePath, bool $windows = DIRECTORY_SEPARATOR === '\\'): ?string
    {
        $normalise = static function (string $value) use ($windows): string {
            $value = str_replace('\\', '/', $value);

            $segments = array_filter(
                explode('/', $value),
                static fn (string $segment): bool => $segment !== '' && $segment !== '.'
            );

            $value = (str_starts_with($value, '/') ? '/' : '').implode('/', $segments);

            // Folded last, so '//?/c:' reads alike however its separators
            // were repeated: here '\\?\' is '/?/', and '\\.\' just '/'.
            if ($windows && preg_match('#^(?:/(?:\?/)?)?[a-z]:#', $value, $drive) === 1) {
                $value = strtoupper($drive[0]).substr($value, strlen($drive[0]));
            }

            return $value;
        };

        $path = $normalise($path);
        $base = $normalise($basePath);

        if ($base === '/' || $base === '') {
            return null;
        }

        if ($path === $base) {
            return '';
        }

        if (! str_starts_with($path, $base.'/')) {
            return null;
        }

        $remainder = substr($path, strlen($base) + 1);

        return in_array('..', explode('/', $remainder), true) ? null : $remainder;
    }

    /**
     * Check if a file should be analyzed.
     */
    protected function shouldAnalyzeFile(SplFileInfo $file): bool
    {
        // Only PHP files
        if ($file->getExtension() !== 'php') {
            return false;
        }

        // Exclude patterns are written relative to the base path ('vendor/*'),
        // so match the relative path; also match the absolute pathname for
        // patterns that relied on it ('*/vendor/*'). isExcludedPath() also tries
        // the spelling of the entry that reached the file (#104).
        return ! $this->isExcludedPath($file->getPathname());
    }

    /**
     * Check if path matches a glob pattern: the glob-to-regex
     * setExcludePatterns() compiles (compileExcludePattern()), tried in
     * each spelling an exclude is matched in (excludeSpellings()) - as
     * written, without its '.' segments (#172), with its runs of '/'
     * folded (#183) and, ending in '/' or '/.', as what lies below the
     * directory it names (directorySpelling(), #184) - so a consumer that
     * runs the raw exclude patterns through here agrees with
     * shouldAnalyzeFile(). Only a literal directory gets that reading
     * (directorySpelling()): one holding '*' or '?' excludes nothing, as it
     * always did. An absolute pattern's is tried only where its directory is not the base or above
     * it, by the string alone (namesTheBaseOrAbove()): '<base>/' covers
     * nothing, as './' does, while '<base>/app/' still covers what is in
     * 'app'. A link to the base is not seen here, as isExcludedPath() sees
     * it (reachesTheBaseOrAbove()): this method reads no disk. The path is tried in
     * its relative spellings (relativeSpellings()), as the walk tries it;
     * under the base '.' a path starting './', as the walk spells it there,
     * is tried as the walk tries it (belowTheDotBase()): without its
     * leading './' and, for a pattern led by '*', rooted, never as given,
     * so './R.php' meets neither '.*' nor '?/*'. It never folds a
     * run of '/' in the path (#183): it is string work on a path that may
     * come from relativeTo(), which answers '/' for '\', so there a '//'
     * can stand for a '\' byte - 'app/\Http/X.php' arrives as
     * 'app//Http/X.php', which isExcludedPath() does not read as
     * 'app/Http/X.php' either, since it folds the raw pathname
     * (foldedRelativePath()). A consumer passing a path holding its own
     * '//' gets the answer master gave. isExcludedPath() matches a relative
     * path that keeps such a '\' on POSIX (excludeRelativePath(), #235), so
     * there 'app//Http/*' covers that file here and not there; this method
     * keeps its answer, since it cannot tell what the path came from. String
     * work only, so the '..' reading (#234) is not tried here: it is
     * given no base, so the filesystem readings isExcludedPath() adds (a
     * leading '/', another spelling of the base, the on-disk case before
     * and after a wildcard: #131, #132, #113, #133) are not tried here, so
     * matchesPattern('app/Http/H.php', '?pp/HTTP/*') is false where
     * isExcludedPath() drops that file on a case-insensitive volume; a
     * consumer that needs them should ask isExcludedPath() with the
     * file's pathname.
     */
    protected function matchesPattern(string $path, string $pattern): bool
    {
        $spellings = self::excludeSpellings($pattern);

        foreach ($spellings as $spelling) {
            $directory = self::directorySpelling($spelling);

            if ($directory !== null && (! str_starts_with($directory, '/') || ! self::namesTheBaseOrAbove($directory, $this->getBasePath()))) {
                $spellings[] = $directory.'/*';
            }
        }

        $below = self::belowTheDotBase($path, $this->getBasePath());

        foreach (array_unique($spellings) as $spelling) {
            $regex = self::compileExcludePattern($spelling);
            $paths = $below === null
                ? self::relativeSpellings($path)
                : [...self::dotBaseSubjects($regex, $path, $below), ...self::belowSpellings($below)];

            foreach ($paths as $relative) {
                if (preg_match($regex, $relative) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The spellings a relative path is matched in: as given, and, for one
     * starting './', without its '.' segments, which a relative pattern
     * written without them matches. Under the base '.' a path starting
     * './' never comes here: belowTheDotBase() spells it instead, since
     * as given its leading '.' met '.*' and '?/*'. It never folds a run of
     * '/' (#183): a relative path from relativeTo() reads '\' as '/', so
     * the fold is made on the raw pathname instead, by isExcludedPath() alone, whose relative path keeps a '\' on POSIX
     * (excludeRelativePath(), #235); matchesPattern() says why it has none.
     *
     * @return list<string>
     */
    private static function relativeSpellings(string $path): array
    {
        return str_starts_with($path, './') ? [$path, self::patternWithoutDotSegments($path)] : [$path];
    }

    /**
     * Under the base '.' (or './', which setBasePath() stores as '.'), the
     * path below the base of a $path that starts './', as every pathname
     * the walk yields there does: without its leading './' run, so
     * './app/P.php', '././app/P.php' and './/app/P.php' are 'app/P.php'.
     * Only that run goes, so the path rooted, '/' + the answer, stays a
     * tail of $path, which foldsOnDisk() needs; belowSpellings() adds the
     * spelling without its inner '.' segments. Null for any other path or
     * base, which are matched as before. matchesExcludePattern() and
     * matchesPattern() match these in place of the './' spelling, which
     * met '.*', '.*' + '/*' and '?/*' through its leading '.' segment, and
     * the rooted spelling for a pattern led by '*' only: it is what an
     * absolute base's pathname gives '*' + '/vendor/*' to match, without
     * the working directory's own segments, and any other pattern would
     * meet its '/' where no '/' is ('?R.php') or read it as a place on
     * disk ('/*'); dotBaseSubjects() keeps the './' pathname for a first
     * segment of nothing but wildcards with a '*'. Only '/' separates, so on POSIX a '\' after the './'
     * stays the filename byte it is (#241, #243). Pure string work.
     */
    private static function belowTheDotBase(string $path, string $basePath): ?string
    {
        return $basePath === '.' && str_starts_with($path, './') ? (string) preg_replace('#^(?:\./+)+#', '', $path) : null;
    }

    /**
     * Under the base '.', the spellings of $path, a './' pathname whose
     * path below the base is $below, that the compiled exclude $regex
     * meets beside belowSpellings():
     *
     * - rooted, '/' + $below, for a pattern led by '*' (belowTheDotBase()
     *   says why only that one);
     * - the pathname itself, './' and all, for a pattern whose first
     *   segment is nothing but wildcards with a '*' among them ('?*' +
     *   '/vendor/*', '*?' + '/*', '?*'): it stands for whatever lies before
     *   its '/', the base included, and needs at least one character
     *   there, which the './' gives it as an absolute base's pathname
     *   does and the rooted '/' does not. It is read from the compiled
     *   regex (globBody()) - a '*' wildcard compiles to '.*', '.*?' or an
     *   atomic group's '(?>.*?' and its ')', and a '?' to '.', while a
     *   literal '.', '*', '?', '(', ')' or '>' is escaped - so the folded
     *   readings, which compile their first segment the same way, are read
     *   alike. '.*', '?' + '/*', '?app/*' and '?R.php' have a literal or no
     *   '*' there, and keep meeting only the path below the base.
     *
     * Both are tails of $path, so foldsOnDisk() can place a match in either.
     *
     * @return list<string>
     */
    private static function dotBaseSubjects(string $regex, string $path, string $below): array
    {
        return [
            ...(preg_match('~^#\^(?:\(\?>)?\.\*~', $regex) === 1 ? ['/'.$below] : []),
            ...(preg_match('~^#\^[.*?()>]*\*[.*?()>]*(?:/|\$#)~', $regex) === 1 ? [$path] : []),
        ];
    }

    /**
     * The spellings a path below the base '.' (belowTheDotBase()) is
     * matched in: as it is, and without its inner '.' segments
     * (patternWithoutDotSegments()), as relativeSpellings() spells a './'
     * path, so 'app/P.php' still covers './app/./P.php'.
     *
     * @return list<string>
     */
    private static function belowSpellings(string $below): array
    {
        return array_values(array_unique([$below, self::patternWithoutDotSegments($below)]));
    }

    /**
     * $path with each run of '/' after its first character folded to one
     * (#183): what the walk would have spelled it, since every entry is
     * folded first (normaliseEntry(), #97). Only for matching, beside the
     * path as given, never in its place: a base stored with '//' keeps it
     * in every pathname, and only that spelling relativises. A leading
     * pair is kept, as normaliseEntry() keeps it: a pathname may be opened
     * (foldsOnDisk() stats it), and '//server/share' is a UNC root on
     * Windows, which '/server/share' is not. Only '/' folds: on POSIX '\'
     * is a filename byte. Costs one str_contains() where there is no '//'.
     */
    private static function withSlashesFolded(string $path): string
    {
        return str_contains($path, '//') ? (string) preg_replace('#(?<!^)/{2,}#', '/', $path) : $path;
    }

    /**
     * Override getBasePath to use explicitly set $basePath property.
     *
     * FileAnalyzers allow setting a custom basePath (primarily for testing).
     * This override ensures that when basePath is explicitly set via setBasePath(),
     * it takes precedence over Laravel's base_path() helper.
     *
     * This is also the single lever for relative-path reporting. getRelativePath()
     * used to be overridden here to read $this->basePath directly, which skipped this
     * fallback chain and the separator normalisation the parent does - so with no base
     * path set, shouldAnalyzeFile() and the inherited createIssueWithSnippet() could
     * disagree about what "relative" meant on the same instance. Resolve through here
     * rather than re-adding that override.
     *
     * @return string The base path (from $basePath property or parent fallback)
     */
    protected function getBasePath(): string
    {
        // Use the explicitly set basePath if available (for testing scenarios)
        if ($this->basePath !== '') {
            return $this->basePath;
        }

        // Otherwise delegate to parent implementation (base_path() or getcwd())
        return parent::getBasePath();
    }

    /**
     * The environment, from the first source that names one (#174):
     *
     * 1. The host's app.env - an injected ConfigRepository, or else
     *    config('app.env') - as configuredEnvironment() reads it.
     * 2. APP_ENV in the process environment: $_SERVER, $_ENV, then getenv(),
     *    as the adapters Laravel builds read it. The first source that
     *    defines it decides, as phpdotenv's MultiReader stops there, and a
     *    defined value keeps the .env's from being applied at all, as its
     *    immutable writer does - even one that is no environment name, which
     *    is then production.
     * 3. APP_ENV in the base path's .env, read as phpdotenv reads it, only
     *    when a base path was explicitly set and no process source defines
     *    APP_ENV.
     * 4. Otherwise production.
     *
     * That is the order Laravel itself settles on: config('app.env') is
     * built from env('APP_ENV'), and phpdotenv's immutable repository lets
     * a variable already in the process environment beat the file's
     * definition of it. The .env used to come first whenever a base path was
     * set, which the laravel host always does, so a leftover APP_ENV=local
     * beat a config or process environment of production and env-gated
     * analyzers ran or skipped on the wrong side.
     *
     * Config that holds no non-empty string is no answer, and the process
     * environment decides. A process or .env value is read as env() hands
     * it on (see hostEnvValue()): one that is true, false, null or empty
     * there is no environment name. Whichever answers, the name is mapped
     * through shieldci.environment_mapping, as parent::getEnvironment()
     * maps it.
     *
     * With no base path, the order is the same minus the .env: the process
     * environment is no less the host's than it is with one.
     *
     * @return string The environment name (e.g., 'local', 'production', 'staging')
     */
    protected function getEnvironment(): string
    {
        $rawEnv = $this->configuredEnvironment();

        if ($rawEnv === null) {
            $processEnv = self::processEnvValue('APP_ENV');

            // A process APP_ENV that is defined keeps the file's from being
            // applied, whatever it holds, as phpdotenv's immutable writer
            // does (#174). One that is no environment name is production.
            $rawEnv = $processEnv !== null ? self::usableEnvValue($processEnv) : $this->envFileAppEnv();
        }

        return $this->applyEnvironmentMapping($rawEnv ?? 'production');
    }

    /**
     * The APP_ENV the base path's .env defines, as env() would hand it on,
     * or null where there is no usable one (#174).
     */
    private function envFileAppEnv(): ?string
    {
        // Deliberately the raw property rather than getBasePath(): this source
        // exists for an explicitly set base path, and resolving through the
        // fallback would read whatever .env sits in the working directory.
        // The guard compares against '' because empty() reads a base path of
        // '0' as no base path at all.
        if ($this->basePath === '') {
            return null;
        }

        $envFile = PathHelper::join($this->basePath, '.env');

        // Fenced: shouldRun() reaches here before analyze()'s try, and a
        // host handler may throw on any warning whatever error_reporting()
        // says - a base outside open_basedir warns on file_exists(), an
        // unreadable .env on the read (#119). Either way the .env
        // goes unread and is no answer. Only a regular file (is_file()
        // follows symlinks) is read: opening a FIFO blocks until a writer
        // comes, and a directory or device is no .env. The read stops at
        // ENV_FILE_READ_LIMIT.
        if (! self::quietly(static fn (): bool => is_file($envFile))) {
            return null;
        }

        // One byte past the limit, to tell a line the limit cuts in two from
        // one that ends exactly there. RegularFile::read() opens without
        // blocking and reads only a regular file, so a .env that becomes a
        // FIFO after the guard (or since a stat the cache still answers it
        // from) is no answer either, rather than a wait for a writer (#238).
        $content = RegularFile::read($envFile, self::ENV_FILE_READ_LIMIT + 1);

        if ($content === null) {
            return null;
        }

        // Past the limit, the content is cut back to it. A last line the next
        // byte continues is dropped, so an APP_ENV cut in two goes unread
        // rather than read as its first bytes. A next byte of "\n" or "\r"
        // ends that line (an LF or CRLF just past the limit, or a CRLF it
        // splits), so it is kept. The cut is at the last line end of either
        // kind, so a CR-only file keeps its whole lines too (#174). With none
        // at all, nothing is left.
        if (strlen($content) > self::ENV_FILE_READ_LIMIT) {
            $next = $content[self::ENV_FILE_READ_LIMIT];
            $content = substr($content, 0, self::ENV_FILE_READ_LIMIT);

            if ($next !== "\n" && $next !== "\r") {
                $content = substr($content, 0, max((int) strrpos($content, "\n"), (int) strrpos($content, "\r")));
            }
        }

        // Read as phpdotenv, the loader Laravel boots with, reads it (#174).
        return self::usableEnvValue(self::dotenvAppEnv($content));
    }

    /**
     * $value as env() hands it on, or null where that is no environment
     * name: unset, or a value env() turns into true, false, null or ''
     * (#174). See hostEnvValue().
     */
    private static function usableEnvValue(?string $value): ?string
    {
        $value = self::hostEnvValue($value);

        return $value === '' ? null : $value;
    }

    /**
     * The APP_ENV a .env file defines, read the way phpdotenv 5 - the loader
     * Laravel boots with - reads it, or null when it defines none (#174).
     *
     * A single regex over the file used to decide, and read it differently:
     * it missed `export APP_ENV=` and an indented line, took the first of two
     * definitions where the last one wins, stopped a quoted value at its
     * first space, left ${VAR} unexpanded, read past neither a BOM nor
     * CR-only line ends, and found an APP_ENV line inside another key's
     * multi-line quoted value. This mirrors phpdotenv's Parser instead: the
     * file is split into lines, lines that open a double-quoted value are
     * joined until it closes (Lines), and each entry is parsed with
     * EntryParser's grammar and loaded in order, ${NAME} expanding from what
     * is defined so far (Loader, Resolver).
     *
     * Two departures. An entry phpdotenv rejects (`APP_ENV=local test`, an
     * unclosed quote, an invalid name) makes it throw for the whole file, and
     * Laravel fails to boot; here only that entry is skipped, so it defines
     * nothing and an earlier APP_ENV stands. And whether the file's APP_ENV
     * applies at all is getEnvironment()'s to decide: it reads the file only
     * when no process source defines APP_ENV, so ${APP_ENV} here expands the
     * file's own earlier definition. For other names the process
     * environment expands ${NAME} ahead of the file's own definition, as
     * phpdotenv's immutable repository puts it.
     *
     * Linear in the content: no regex, every line and character is visited a
     * bounded number of times, and ${NAME} expansion is capped (see
     * resolveDotenvValue()).
     */
    private static function dotenvAppEnv(string $content): ?string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        // Lines::process(): a line that opens a double-quoted value with ="
        // and does not close it is joined, by "\n", with the lines after it
        // up to the one that does. A value still open at the end of the file
        // is dropped, and so is everything it swallowed.
        $entries = [];
        $open = null;

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $content)) as $line) {
            if ($open !== null) {
                $open[] = $line;

                if ($line === '"' || self::dotenvQuoteCount($line) >= 1) {
                    $entries[] = implode("\n", $open);
                    $open = null;
                }

                continue;
            }

            $quote = strpos($line, '="');
            $hash = strpos($line, '#');

            if ($quote !== false && ($hash === false || $hash > $quote) && self::dotenvQuoteCount($line) <= 1) {
                $open = [$line];

                continue;
            }

            $trimmed = trim($line, self::DOTENV_TRIMMED);

            if ($trimmed !== '' && $trimmed[0] !== '#') {
                $entries[] = $line;
            }
        }

        // Loader::load(): entries in order, the last definition winning; a
        // bare name with no '=' clears what came before.
        $defined = [];
        $budget = self::ENV_FILE_READ_LIMIT;

        foreach ($entries as $entry) {
            $parsed = self::parseDotenvEntry($entry);

            if ($parsed === null) {
                continue;
            }

            [$name, $value] = $parsed;

            if ($value === null) {
                unset($defined[$name]);

                continue;
            }

            $resolved = self::resolveDotenvValue($value[0], $value[1], $defined, $budget);

            if ($resolved !== null) {
                $defined[$name] = $resolved;
            }
        }

        return $defined['APP_ENV'] ?? null;
    }

    /**
     * $value as the host's env() hands it on, or null where that is no
     * usable string (#174). config('app.env') is env('APP_ENV', ...), and
     * env() post-processes what the loader read: 'true', 'false', 'null',
     * 'empty' and each in parentheses, in any case, become true, false,
     * null and '' - none of them an environment name (see
     * usableEnvValue() and getEnvironment()) - and one more pair of
     * matching outer quotes is stripped, unless a line end is inside it.
     */
    private static function hostEnvValue(?string $value): ?string
    {
        if ($value === null || in_array(strtolower($value), ['true', '(true)', 'false', '(false)', 'null', '(null)', 'empty', '(empty)'], true)) {
            return null;
        }

        $length = strlen($value);

        if ($length > 1 && ($value[0] === '"' || $value[0] === "'") && $value[$length - 1] === $value[0] && ! str_contains(substr($value, 1, -1), "\n")) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    /**
     * How many '"' in $line follow a character other than a backslash, once
     * every "\\" pair is taken out: what Lines::looksLikeMultilineStop()
     * counts to tell a line that opens a double-quoted value (one: the
     * opening quote) from one that also closes it (#174).
     */
    private static function dotenvQuoteCount(string $line): int
    {
        $line = str_replace('\\\\', '', $line);
        $count = 0;

        for ($i = 1, $length = strlen($line); $i < $length; ++$i) {
            if ($line[$i] === '"' && $line[$i - 1] !== '\\') {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * One .env entry as EntryParser::parse() reads it: [name, value], where
     * the value is null for a bare name and otherwise [text, offsets of each
     * '$' that may start a ${NAME}]; or null for an entry phpdotenv rejects
     * (#174).
     *
     * @return array{string, array{string, list<int>}|null}|null
     */
    private static function parseDotenvEntry(string $entry): ?array
    {
        $parts = explode('=', $entry, 2);

        if (isset($parts[1])) {
            $name = trim($parts[0], self::DOTENV_TRIMMED);
            $value = self::parseDotenvValue(trim($parts[1], self::DOTENV_TRIMMED));

            if ($name === '' || $value === null) {
                return null;
            }
        } else {
            // A bare name is not trimmed, so an indented one is invalid.
            $name = $entry;
            $value = null;
        }

        if (strlen($name) > 6 && str_starts_with($name, 'export') && str_contains(self::DOTENV_WHITESPACE, $name[6])) {
            $name = ltrim(substr($name, 6), " \t\n\r\v\f");
        }

        if (strlen($name) > 2 && ($name[0] === '"' || $name[0] === "'") && $name[-1] === $name[0]) {
            $name = substr($name, 1, -1);
        }

        if (strspn($name, self::DOTENV_NAME_CHARS) !== strlen($name)) {
            return null;
        }

        return [$name, $value];
    }

    /**
     * A trimmed .env value by EntryParser's state machine, one character at
     * a time: [text, offsets of each '$' that may start a ${NAME}], or null
     * where phpdotenv rejects it (#174).
     *
     * Unquoted, the value ends at whitespace, after which only a comment may
     * follow, and '#' starts a comment even with no space before it. Single
     * quotes are literal. Double quotes take the escapes \", \\, \$ and
     * DOTENV_ESCAPES, and may span lines. Only an unquoted or double-quoted
     * '$' can start a ${NAME}.
     *
     * @return array{string, list<int>}|null
     */
    private static function parseDotenvValue(string $value): ?array
    {
        $text = '';
        $vars = [];
        $state = 'initial';

        for ($i = 0, $length = strlen($value); $i < $length; ++$i) {
            $char = $value[$i];

            if ($state === 'initial') {
                if ($char === "'" || $char === '"') {
                    $state = $char;

                    continue;
                }

                $state = 'unquoted';

                // trim() leaves "\f", so a value can start with it, and the
                // lexer hands phpdotenv's first state the whole run of
                // horizontal whitespace it begins as one token, which is kept
                // as text: "\f local" is read as itself, "\f\"local\"" with
                // its quotes (#174).
                if (str_contains(self::DOTENV_WHITESPACE, $char)) {
                    $run = strspn($value, " \t\v\f", $i);
                    $text .= substr($value, $i, $run);
                    $i += $run - 1;

                    continue;
                }
            }

            if ($state === 'unquoted' || $state === '"') {
                if ($state === 'unquoted' && $char === '#') {
                    break;
                }

                if ($state === 'unquoted' && str_contains(self::DOTENV_WHITESPACE, $char)) {
                    $state = 'after';
                } elseif ($state === '"' && $char === '"') {
                    $state = 'after';
                } elseif ($state === '"' && $char === '\\') {
                    $state = 'escape';
                } else {
                    if ($char === '$') {
                        $vars[] = strlen($text);
                    }

                    $text .= $char;
                }
            } elseif ($state === "'") {
                if ($char === "'") {
                    $state = 'after';
                } else {
                    $text .= $char;
                }
            } elseif ($state === 'escape') {
                if ($char === '"' || $char === '\\' || $char === '$') {
                    $text .= $char;
                } elseif (isset(self::DOTENV_ESCAPES[$char])) {
                    $text .= self::DOTENV_ESCAPES[$char];
                } else {
                    return null;
                }

                $state = '"';
            } elseif ($char === '#') {
                // After the value, whitespace and then a comment only.
                break;
            } elseif (! str_contains(self::DOTENV_WHITESPACE, $char)) {
                return null;
            }
        }

        // A quote or escape still open.
        if ($state === "'" || $state === '"' || $state === 'escape') {
            return null;
        }

        return [$text, $vars];
    }

    /**
     * $text with each ${NAME} at an offset in $vars expanded as phpdotenv's
     * Resolver expands it, or null once the expansion would pass $budget
     * (#174).
     *
     * NAME reads the process environment first - $_SERVER, $_ENV, then
     * getenv(), as the adapters Laravel builds read it - and then the file's
     * own earlier definitions in $defined. For APP_ENV that is the file's
     * alone: the file is read for it only when no process source defines
     * APP_ENV (see getEnvironment()). An undefined NAME, or ${NAME:-default},
     * which phpdotenv does not support, stays as written.
     *
     * $budget is what is left of the most text expansion may add across the
     * whole file: a chain of definitions that each double the one before
     * grows without bound, and memory_limit is a fatal no handler can turn
     * into a result. ENV_FILE_READ_LIMIT of it is far beyond any real .env.
     * An entry whose expansion would pass what is left is skipped and spends
     * none of it, so a later, smaller reference still expands. The cost of
     * an entry is summed before any text is built, so a skipped one copies
     * nothing, and everything kept stays within the budget.
     *
     * Each '$' scans only the name after it, which no other '$' can be part
     * of, so the scans together cover $text once.
     *
     * @param list<int> $vars
     * @param array<string, string> $defined
     */
    private static function resolveDotenvValue(string $text, array $vars, array $defined, int &$budget): ?string
    {
        // [offset, length of ${NAME}, value] for each reference that expands.
        $expansions = [];
        $cost = 0;

        foreach ($vars as $at) {
            if (($text[$at + 1] ?? '') !== '{') {
                continue;
            }

            $nameLength = strspn($text, self::DOTENV_NAME_CHARS, $at + 2);

            if ($nameLength === 0 || ($text[$at + 2 + $nameLength] ?? '') !== '}') {
                continue;
            }

            $value = self::dotenvVariable(substr($text, $at + 2, $nameLength), $defined);

            if ($value === null) {
                continue;
            }

            $cost += strlen($value);

            if ($cost > $budget) {
                return null;
            }

            $expansions[] = [$at, $nameLength + 3, $value];
        }

        $budget -= $cost;
        $resolved = '';
        $from = 0;

        foreach ($expansions as [$at, $length, $value]) {
            $resolved .= substr($text, $from, $at - $from) . $value;
            $from = $at + $length;
        }

        return $resolved . substr($text, $from);
    }

    /**
     * The value ${$name} expands to, or null where it is undefined (#174).
     * See resolveDotenvValue().
     *
     * @param array<string, string> $defined
     */
    private static function dotenvVariable(string $name, array $defined): ?string
    {
        return self::processEnvValue($name) ?? $defined[$name] ?? null;
    }

    /**
     * $name in the process environment, or null where it is undefined
     * (#174). $_SERVER, then $_ENV, then getenv(), the first that defines it
     * deciding, as the adapters Laravel builds read it: a null or
     * non-scalar array value defines nothing and the next source is read
     * (ServerConstAdapter and EnvConstAdapter check isset() and
     * is_scalar()), a bool reads as 'true' or 'false', and any other scalar
     * - '' included - is defined.
     */
    private static function processEnvValue(string $name): ?string
    {
        foreach ([$_SERVER, $_ENV] as $source) {
            $value = $source[$name] ?? null;

            if (is_scalar($value)) {
                return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        $value = getenv($name);

        return $value === false ? null : $value;
    }
}
