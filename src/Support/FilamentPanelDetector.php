<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use ShieldCI\AnalyzersCore\Contracts\RecordingParserInterface;

/**
 * Whether an application has Filament installed, a panel provider written anywhere under
 * app/Providers, and it registered.
 *
 * All three have to hold, and false says only "not all three". A provider that does not parse is
 * not one of the three: its class name is read straight out of the source instead, because
 * reporting "no panel provider" for an application that plainly has one skips every check gated
 * on this, on a panel that may be unprotected. panelProviders() is the second of the three on
 * its own, for a caller that has to name the providers rather than only know one is there.
 *
 * The verdict is recovered that way, not the file, which is why the parser is a constructor
 * dependency rather than a trailing argument: after the call, the parser you passed says how the
 * answer was reached.
 *
 *     $parser = new AstParser();
 *     $detector = new FilamentPanelDetector($parser);
 *
 *     $configured = $detector->isConfigured($basePath);
 *     $providers = $detector->panelProviders($basePath);   // [['path' => ..., 'class' => ...], ...]
 *
 *     $parser->failures();     // empty => every provider file was read
 *     $parser->recoveries();   // non-empty => a provider came out of a file that would not parse
 *
 * So true with a non-empty recoveries() means "configured, and one of those files is broken" --
 * worth reporting on its own, and not something the verdict alone can say.
 *
 * That visibility is partial by design and the limits are worth stating plainly. A file is only
 * parsed once it contains both 'extends' and 'PanelProvider' (the second in any case, as PHP
 * reads class names), so a provider broken badly enough to lose either string is rejected
 * before the parser ever sees it and leaves no record. And a consumer parser that throws rather
 * than records leaves none either: nothing is on its failure log, recordRecovery() is defined
 * as a no-op without one, and the verdict that comes back from the regex is indistinguishable
 * from one an AST produced. Closing that second gap means a
 * recordFailure() on RecordingParserInterface, which is a wider change than this class.
 *
 * Lives beside PackageDetector rather than inside it because it is the only question there that
 * needs a parser. Folding it back in would put a parser dependency on a class whose other
 * fourteen methods read composer.lock and match strings.
 *
 * @see https://filamentphp.com/docs/4.x/panels/installation
 */
final class FilamentPanelDetector
{
    /**
     * The classes a panel provider extends, as PHP resolves them, lower-cased for PHP's
     * case-insensitive class names. Filament\PanelProvider is the one Filament ships;
     * Filament\Panel\PanelProvider has always been accepted here, and a provider found today
     * must not stop being found.
     */
    private const PANEL_PROVIDER_BASES = ['filament\\panelprovider', 'filament\\panel\\panelprovider'];

    /**
     * The names, as written and lower-cased, that have always made a panel provider wherever the
     * file's own namespace puts them -- but not where an import or a leading backslash sends
     * them somewhere else (#350). See isPanelProviderBase().
     */
    private const LEGACY_PANEL_PROVIDER_NAMES = ['panelprovider', 'filament\\panel\\panelprovider'];

    /**
     * Tokens a statement can follow, by id: `;`, `{`, `}`, `?>` and inline HTML; null for the
     * start of the source.
     */
    private const STATEMENT_BOUNDARIES = [null, 59, 123, 125, T_CLOSE_TAG, T_INLINE_HTML];

    /**
     * Tokens a class-like declaration's keyword can follow, by id: a statement boundary, a
     * modifier, or the `]` closing an attribute. After anything else -- `function`, `const`,
     * `new`, `::`, `->`, `(` -- the keyword is a name, not a declaration.
     */
    private const DECLARATION_LEADS = [...self::STATEMENT_BOUNDARIES, T_ABSTRACT, T_FINAL, T_READONLY, 93];

    /**
     * Tokens PHP allows after a braced namespace's closing brace, by id: another namespace and
     * __halt_compiler(). A `?>` decides nothing on its own, since PHP allows it there only with
     * no output after it, so the token after it decides; the end of the file closes the
     * namespace too. A `}` followed by anything else -- code, a declare, HTML -- did not close it.
     */
    private const AFTER_A_BRACED_NAMESPACE = [T_NAMESPACE, T_HALT_COMPILER];

    /**
     * Tokens an import statement is made of, between its `use` and its `;`: names, `function`,
     * `const`, `as`, and the commas and braces of a list or a group.
     */
    private const IMPORT_TOKENS = [
        T_USE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR, T_FUNCTION, T_CONST, T_AS, ',', '{', '}',
    ];

    /** The kinds of piece declarationPieces() cuts a file into. */
    private const NAMESPACE_PIECE = 'namespace';

    private const IMPORT_PIECE = 'import';

    private const CODE_PIECE = 'code';

    public function __construct(private readonly RecordingParserInterface $parser)
    {
    }

    /**
     * Whether Filament is installed, a panel provider exists, and one is registered.
     *
     * A base or app/Providers this process may not look at - outside open_basedir, or a link
     * out of it - reads as having no panel provider, and is asked quietly so a host handler
     * that throws on warnings gets false rather than an exception (#124).
     */
    public function isConfigured(string $basePath): bool
    {
        // Asked first, so an application without Filament costs no walk
        if (! PackageDetector::hasFilament($basePath)) {
            return false;
        }

        $panelProviders = $this->panelProviders($basePath);

        if ($panelProviders === []) {
            return false;
        }

        return PackageDetector::isServiceProviderRegistered(array_column($panelProviders, 'class'), $basePath);
    }

    /**
     * Every panel provider anywhere under app/Providers, registered or not, in the walk's
     * sorted order: the file as the walk reached it, and the fully qualified class it declares.
     *
     * A question about files, so Filament need not be installed for a provider to be listed:
     * one left behind after Filament was removed is still there to report. isConfigured() is
     * this list with the install and registration checks added.
     *
     * Read exactly as isConfigured() reads them, parser bookkeeping included: a provider that
     * came out of a file that would not parse is on the parser's recoveries() afterwards. An
     * app/Providers this process may not look at lists nothing, and is asked quietly (#124).
     *
     * @return list<array{path: string, class: string}>
     */
    public function panelProviders(string $basePath): array
    {
        $providersBaseDir = $basePath.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Providers';

        if (! QuietProbe::run(static fn (): bool => is_dir($providersBaseDir))) {
            return [];
        }

        $panelProviders = [];

        foreach (self::phpFilesUnder($providersBaseDir, $basePath) as $file) {
            $panelProviderClass = $this->panelProviderClassName($file);

            if ($panelProviderClass !== null) {
                $panelProviders[] = ['path' => $file, 'class' => $panelProviderClass];
            }
        }

        return $panelProviders;
    }

    /**
     * Every .php file anywhere under $directory, sorted, for the project at $basePath.
     *
     * make:filament-panel writes to app/Providers/Filament, and older or hand-written providers
     * sit in app/Providers itself, but nothing keeps an application from grouping its panels
     * deeper -- and a registered provider missed there reads as "Filament not configured". Depth
     * is cheap: panelProviderClassName() rejects most files on a string check before parsing.
     *
     * Links are followed, file and directory alike: a provider kept elsewhere and linked in is
     * still registered. Each directory is entered once by its real path, so a link back up the
     * tree ends the walk instead of extending it, and each file is kept once by its real path,
     * under the first spelling a sorted walk reaches.
     *
     * Directory links are followed wherever they point -- a monorepo links shared panels in from
     * outside the application -- with two exceptions, which mayEnter() states. A linked file is
     * read wherever it points, since one file costs one read. A directory that cannot be listed
     * is skipped, under a handler that swallows the warning so a host handler that throws on every
     * warning cannot turn one locked directory into no verdict at all. The project and app/ are
     * resolved under the same handler. open_basedir can allow app/Providers and refuse the
     * directories above it: app/'s real path is then the parent of app/Providers' and the
     * project's the parent of app/'s, but only where is_link() proves the step is no link. One
     * that may be a link - is_link() is refused for a target open_basedir does not allow -
     * leaves the path unresolved. An unresolved project is compared as spelled for the
     * ancestor checks, but discounts no location of its own: mayEnter() then refuses any
     * directory with a vendor or node_modules segment anywhere in its real path. So a link into
     * vendor/ is refused as it is without open_basedir, and a project that itself lives under
     * vendor/ is walked only where its real path can be had (#124).
     *
     * @return list<string>
     */
    private static function phpFilesUnder(string $directory, string $basePath): array
    {
        /** @var array<string, string> $files */
        $files = [];
        $visited = [];

        set_error_handler(static fn (): bool => true);

        try {
            $appDirectory = $basePath.DIRECTORY_SEPARATOR.'app';
            $realStart = realpath($directory);
            $realApp = realpath($appDirectory);
            $realProject = realpath($basePath);

            // open_basedir can refuse the base, or app/ too, while allowing app/Providers. A real
            // path is then read off the one below it, but only across a step proven not to be a
            // link: taking a link's target for the project would let it into vendor/.
            if ($realApp === false && $realStart !== false && self::isNotLink($directory)) {
                $realApp = dirname($realStart);
            }

            if ($realProject === false && $realApp !== false && self::isNotLink($appDirectory)) {
                $realProject = dirname($realApp);
            }

            $project = self::comparable($realProject ?: $basePath);
            $app = self::comparable($realApp ?: $appDirectory);
            $start = self::comparable($realStart ?: $directory);
            // Only a real project path has a location of its own to discount; '' shares none
            $owned = $realProject !== false ? $project : '';

            self::collectPhpFiles($directory, $project, $owned, $app, $start, $visited, $files);
        } finally {
            restore_error_handler();
        }

        $paths = array_values($files);
        sort($paths);

        return $paths;
    }

    /**
     * Whether $path is proven not to be a link. is_link() answers only for a path whose target
     * open_basedir allows; a refused answer warns, and counts as a possible link.
     */
    private static function isNotLink(string $path): bool
    {
        $isLink = QuietProbe::run(static fn (): bool => is_link($path), $warnings);

        return ! $isLink && $warnings === [];
    }

    /**
     * @param  string  $project  The project's real path, as comparable() spells it.
     * @param  string  $owned  The project's real path when it is known, '' when it is not.
     * @param  string  $app  The real path of the project's app/, as comparable() spells it.
     * @param  string  $start  The real path the walk started from, as comparable() spells it.
     * @param  array<string, true>  $visited  Real paths of the directories already entered.
     * @param  array<string, string>  $files  Real path => the spelling it was first reached by.
     */
    private static function collectPhpFiles(string $directory, string $project, string $owned, string $app, string $start, array &$visited, array &$files): void
    {
        $realDirectory = realpath($directory);

        if ($realDirectory === false || isset($visited[$realDirectory]) || ! self::mayEnter($directory, $realDirectory, $project, $owned, $app, $start)) {
            return;
        }

        $visited[$realDirectory] = true;

        $entries = scandir($directory);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if (is_dir($path)) {
                self::collectPhpFiles($path, $project, $owned, $app, $start, $visited, $files);

                continue;
            }

            $realFile = realpath($path);

            if (str_ends_with($entry, '.php') && is_file($path) && $realFile !== false && ! isset($files[$realFile])) {
                $files[$realFile] = $path;
            }
        }
    }

    /**
     * Whether the walk may enter $directory, really at $realDirectory.
     *
     * Not if it is the project, its app/, app/Providers' parent chain or anything above them: a
     * link to the project root, to app/ or to / brings the whole project or the whole machine
     * into range. app/ is named on its own because once app/Providers is a link out, app/ is no
     * longer above the start.
     * The directory the walk started from is the one exception, unless it is itself the project
     * or above it, in which case there is nothing to walk.
     *
     * Not if it sits in vendor/ or node_modules/ either: dependencies are someone else's panels
     * and a great many files. The leading segments a directory shares with the project's own
     * real path ($owned) do not count, so a project checked out inside someone's vendor/ is still
     * walked, and so are panels kept beside it there; whatever the directory adds below that
     * shared prefix does count. When the project's real path is unknown ($owned is '') nothing
     * is shared: every vendor or node_modules segment of the real directory counts, since a
     * spelling could hide the project's own vendor/ behind a vendor/ of its own (#124). The name
     * the directory was reached by counts too, so a link called vendor is refused wherever it
     * points.
     *
     * Both comparisons ignore case, since realpath() keeps whatever case it was given on a
     * case-insensitive filesystem. On a case-sensitive one that refuses a directory differing
     * from the project only in case, which is a cost worth paying.
     */
    private static function mayEnter(string $directory, string $realDirectory, string $project, string $owned, string $app, string $start): bool
    {
        $real = self::comparable($realDirectory);

        if (self::isSelfOrAncestor($real, $project) || self::isSelfOrAncestor($real, $app)
            || ($real !== $start && self::isSelfOrAncestor($real, $start))) {
            return false;
        }

        $segments = explode(DIRECTORY_SEPARATOR, $real);
        $ownedSegments = explode(DIRECTORY_SEPARATOR, $owned);
        $shared = 0;

        while (isset($segments[$shared], $ownedSegments[$shared]) && $segments[$shared] === $ownedSegments[$shared]) {
            $shared++;
        }

        $segments = array_slice($segments, $shared);
        $segments[] = strtolower(basename($directory));

        return array_intersect($segments, ['vendor', 'node_modules']) === [];
    }

    /**
     * Whether $candidate is $path or a directory above it. Compared by whole segments, so
     * '/app' is not above '/app-other' merely because it is a prefix of it.
     */
    private static function isSelfOrAncestor(string $candidate, string $path): bool
    {
        return $candidate === $path || str_starts_with($path, $candidate.DIRECTORY_SEPARATOR);
    }

    /**
     * $path lower-cased and without a trailing separator, so '/' becomes '' and still prefixes
     * every absolute path once a separator is appended.
     */
    private static function comparable(string $path): string
    {
        return strtolower(rtrim($path, DIRECTORY_SEPARATOR));
    }

    /**
     * Fully qualified class name of the panel provider in $filePath, or null if it is not one.
     */
    private function panelProviderClassName(string $filePath): ?string
    {
        // A file the walk can list but not read is no panel provider anyone can show, and
        // reading it must not warn: a host handler that throws would cost the whole verdict.
        $content = FileParser::readFile($filePath);

        if ($content === null) {
            return null;
        }

        // Cheap gate before paying for a parse. Also the reason failure reporting here is
        // partial: a file rejected on this line is never handed to the parser. The base's name
        // is matched in any case, since PHP matches it so: `extends \FILAMENT\PANELPROVIDER`.
        if (! str_contains($content, 'extends') || stripos($content, 'PanelProvider') === false) {
            return null;
        }

        $className = null;

        try {
            $ast = $this->parser->parseFile($filePath);

            // Annotate rather than replace, so each `extends` keeps the name as written beside
            // the one PHP resolves it to: an alias or a fully qualified spelling of Filament's
            // base is only recognisable resolved, and a bare PanelProvider only as written.
            $this->parser->resolveNames($ast, ['replaceNodes' => false]);

            /** @var array<Class_> $classes */
            $classes = $this->parser->findNodes($ast, Class_::class);

            $className = self::panelProviderClassIn($classes);

            // "No panel provider here" is a real answer, and the recovery below must not
            // second-guess it over every ordinary file in app/Providers. Ask the failure log
            // rather than the AST: a file of nothing but comments parses successfully to no
            // statements, so reading an empty AST as "could not read it" is #76 pointing the
            // other way. Asked only once the AST has come up empty, so a parser that answers
            // this one badly cannot cost a class name already in hand.
            if ($className === null && ! $this->parser->hasFailure($filePath)) {
                return null;
            }
        } catch (\Throwable) {
            // AstParser records rather than throws, so this is unreachable through it. The
            // parameter is an interface, though, and a consumer's own implementation may throw
            // -- from the parse or from the failure log -- and this method still owes its caller
            // a verdict either way. Both land on the recovery below, which is the honest reading
            // of both: the file could not be turned into an answer here.
            $className = null;
        }

        if ($className !== null) {
            // An error-recovering parser rebuilds what it can, drops the broken region and logs
            // the file anyway, so a usable class here may have come out of a file that would not
            // parse. That is a recovery too, and a no-op when it is not.
            $this->recordRecovery($filePath);

            return self::qualify($content, $className);
        }

        return $this->recoverPanelProviderFromSource($filePath, $content);
    }

    /**
     * Name of the first class in $classes that extends PanelProvider, or null for none.
     *
     * Reads the `resolvedName` resolveNames() leaves on each `extends`, and the namespace off
     * the `namespacedName` it leaves on each class; a parser that leaves either out is judged on
     * the name as written alone, as it was before either was read.
     *
     * @param  array<Class_>  $classes
     */
    private static function panelProviderClassIn(array $classes): ?string
    {
        foreach ($classes as $class) {
            if ($class->extends === null || $class->name === null) {
                continue;
            }

            $resolved = $class->extends->getAttribute('resolvedName');
            // The namespace the class is declared in, off the name resolveNames() gives it
            $namespace = isset($class->namespacedName) ? ($class->namespacedName->slice(0, -1)?->toString() ?? '') : null;

            if (self::isPanelProviderBase($class->extends->toString(), $resolved instanceof Name ? $resolved->toString() : null, $namespace)) {
                return $class->name->name;
            }
        }

        return null;
    }

    /**
     * Whether a class extending $written, which PHP resolves to $resolved, is a panel provider.
     *
     * Filament's base is recognised by the name PHP resolves it to: through an import, a
     * leading backslash or the global namespace. The name as written counts too in the forms
     * this has always accepted -- a bare PanelProvider, and Filament\Panel\PanelProvider -- so
     * no provider found before is lost, but only where it resolves against $namespace, the one
     * the class is declared in: $resolved is $namespace, a backslash and $written, or $written
     * alone in the global namespace. So a bare PanelProvider with no import still counts in
     * App\Providers\Filament, while one an import of Acme\PanelProvider or a leading backslash
     * sends elsewhere does not, nor does a Filament\Panel\PanelProvider whose first segment is
     * an alias for another namespace (#350). And a `Filament\PanelProvider` written relative to
     * a namespace of the application's own is not mistaken for Filament's. Case is ignored
     * throughout, as PHP ignores it in a class name.
     *
     * With no $resolved, or no $namespace, there is no telling whether anything redirected the
     * name, and the name as written is judged alone, as it always was.
     *
     * $written is as Name::toString() spells it, which drops a `namespace\` prefix and a leading
     * backslash, or as the recovery reads it, with any leading backslash.
     */
    private static function isPanelProviderBase(string $written, ?string $resolved, ?string $namespace): bool
    {
        if ($resolved !== null && in_array(strtolower($resolved), self::PANEL_PROVIDER_BASES, true)) {
            return true;
        }

        if (! in_array(strtolower(ltrim($written, '\\')), self::LEGACY_PANEL_PROVIDER_NAMES, true)) {
            return false;
        }

        return $resolved === null || $namespace === null
            || strcasecmp($resolved, ltrim($namespace.'\\'.$written, '\\')) === 0;
    }

    /**
     * The class $written means where $namespace and $imports are in effect, resolved the way PHP
     * would, for a file that does not parse: a leading backslash is already fully qualified, a
     * first segment imported takes that import's place (aliases compared case-insensitively),
     * and anything else is read against $namespace.
     *
     * @param  array<string, string>  $imports  Lower-cased alias => fully qualified name.
     */
    private static function resolveFromSource(string $written, ?string $namespace, array $imports): string
    {
        if (str_starts_with($written, '\\')) {
            return ltrim($written, '\\');
        }

        $alias = explode('\\', $written, 2);
        $import = $imports[strtolower($alias[0])] ?? null;

        if ($import !== null) {
            return $import.(isset($alias[1]) ? '\\'.$alias[1] : '');
        }

        return ltrim($namespace.'\\'.$written, '\\');
    }

    /**
     * $content cut into its namespace declarations, its imports and the code around them, in
     * order, each piece marked with which of the three it is. Every piece but the first gets an
     * open tag of its own, so it lexes as the code it was -- closed again at once for one that
     * starts in HTML, after a declaration or an import ended by `?>`, so its HTML is not read
     * as code.
     *
     * Read by the lexer, which needs no parse, once for the whole file and a piece at a time
     * (TokenPieces, #292). A declaration and an import are each cut out whole, so they are
     * small whatever surrounds them: the caller reads them by lexing them, which it could not
     * afford to do to the code between them. Each ends at its `;` or a `?>`, a namespace also
     * at its brace, and either one at the first token it cannot hold, so one left unterminated
     * in broken code does not swallow the code after it.
     *
     * A namespace declaration is the `namespace` keyword followed by a brace or a name, which
     * may be a reserved word the lexer gives a token of its own (`namespace Match;`). The
     * keyword used as a name is followed by neither, or follows `::` (`Foo::NAMESPACE and $x`),
     * and `namespace\Foo` is a single token of its own. An import is a `use` that starts a
     * statement outside any brace but its namespace's own: a trait's `use` sits inside its
     * class, and a closure's follows its parameter list. A label (`foo: use A\B;`) ends a
     * statement as `;` does.
     *
     * Broken code can leave a `}` unmatched, and which one is stray is anyone's guess, so a
     * `use` that looks top level counted forward may yet sit inside a class, as a trait's does
     * (#351). Counted forward, a `}` with no `{` open, other than the one closing a braced
     * namespace, is set aside as stray rather than read as closing anything; a `}` that would
     * close a braced namespace but has anything after it other than another namespace or
     * __halt_compiler(), past any `?>`, is stray too, since PHP allows nothing else there:
     * not a declare, and not HTML.
     *
     * A `use` with a stray `}` after it and no top-level declaration of a class, interface,
     * trait or enum in between, in the same namespace, is read as code rather than as an
     * import: a trait's use is closed by its class's brace before any declaration can follow.
     * One with a declaration in between is an import still, so a spare brace at the end of a
     * file costs nothing. A declaration is the keyword after a statement boundary, a modifier
     * or an attribute, so a member named `class` or `TRAIT` declares nothing.
     *
     * @return list<array{string, self::NAMESPACE_PIECE|self::IMPORT_PIECE|self::CODE_PIECE}>
     */
    private static function declarationPieces(string $content): array
    {
        // Two passes over the tokens, each streamed through TokenPieces: the first finds the
        // stretches a stray `}` turns imports down in, so the second knows at every `use`
        // whether it lies in one, without holding back the pieces in between.
        [, , $strayRanges] = self::declarationCuts($content, []);
        [$cuts, $startsInHtml] = self::declarationCuts($content, $strayRanges);

        $pieces = [];

        foreach ($cuts as $at => [$start, $kind]) {
            $length = isset($cuts[$at + 1]) ? $cuts[$at + 1][0] - $start : null;

            if ($length !== 0) {
                $openTag = $start === 0 ? '' : (($startsInHtml[$start] ?? false) ? '<?php ?>' : '<?php ');
                $pieces[] = [$openTag.substr($content, $start, $length), $kind];
            }
        }

        return $pieces;
    }

    /**
     * Where declarationPieces() cuts $content, the cuts that start in HTML, and one range per
     * stray `}`: from the last top-level class-like declaration before it in its namespace (or
     * the namespace's own declaration, or -1 at the start of the file) to the brace itself.
     *
     * A `use` strictly inside a range is turned down as an import, so the first pass is called
     * with no ranges to find them and the second with what the first found. The ranges come in
     * order of their braces, and so of their starts too, so the second pass walks them with a
     * single cursor. A `use` turned down is still read up to its `;` as an import would be, so
     * both passes count the same braces.
     *
     * @param  list<array{int, int}>  $strayRanges  Start => stray `}` offsets, in order.
     * @return array{list<array{int, self::NAMESPACE_PIECE|self::IMPORT_PIECE|self::CODE_PIECE}>, array<int, bool>, list<array{int, int}>}
     */
    private static function declarationCuts(string $content, array $strayRanges): array
    {
        $cuts = [[0, self::CODE_PIECE]];
        $startsInHtml = [];
        $ranges = [];
        $range = 0;
        $state = self::CODE_PIECE;
        $previous = [null, null];
        $depth = 0;
        $bracedNamespace = false;
        // The offset of a `}` that closes the braced namespace only if what follows may
        $closing = null;
        $lastDeclaration = -1;
        $importBraces = 0;

        foreach (TokenPieces::of($content) as $tokens) {
            foreach ($tokens as $i => $token) {
                if ($token->isIgnorable()) {
                    continue;
                }

                [$beforeThat, $before] = $previous;
                $previous = [$before, $token->id];
                $end = $token->pos + strlen($token->text);

                if ($closing !== null && $token->id !== T_CLOSE_TAG) {
                    // Code after it means the namespace is still open and the brace was stray.
                    // A close tag leaves it to the next token: HTML or code after it is output
                    // PHP refuses there, and an open tag is ignorable.
                    if ($token->is(self::AFTER_A_BRACED_NAMESPACE)) {
                        $bracedNamespace = false;
                    } else {
                        $ranges[] = [$lastDeclaration, $closing];
                    }

                    $closing = null;
                }

                if ($state === self::IMPORT_PIECE) {
                    if ($token->is([';', T_CLOSE_TAG])) {
                        $cuts[] = [$end, $state = self::CODE_PIECE];
                        $startsInHtml[$end] = $token->id === T_CLOSE_TAG;

                        continue;
                    }

                    // A `}` the import opened no brace for is not its own: it ends the import
                    // and is counted below, so a stray one is not swallowed unseen
                    if ($token->is(self::IMPORT_TOKENS) && ($importBraces > 0 || ! $token->is('}'))) {
                        $importBraces += $token->is('{') ? 1 : ($token->is('}') ? -1 : 0);

                        continue;
                    }

                    $cuts[] = [$token->pos, $state = self::CODE_PIECE];
                }

                if ($state === self::NAMESPACE_PIECE) {
                    if ($token->is([';', '{', T_CLOSE_TAG])) {
                        // A braced namespace's own brace is the top level of its imports, and
                        // the first `}` left over closes it
                        $cuts[] = [$end, $state = self::CODE_PIECE];
                        $startsInHtml[$end] = $token->id === T_CLOSE_TAG;
                        $bracedNamespace = $token->is('{');

                        continue;
                    }

                    if ($before === T_NAMESPACE && preg_match('/^[a-z_\x80-\xff]/i', $token->text) === 1) {
                        continue;
                    }

                    $cuts[] = [$token->pos, $state = self::CODE_PIECE];
                }

                if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;

                    continue;
                }

                if ($token->is('}')) {
                    if ($depth > 0) {
                        $depth--;
                    } elseif ($bracedNamespace) {
                        $closing = $token->pos;
                    } else {
                        $ranges[] = [$lastDeclaration, $token->pos];
                    }

                    continue;
                }

                if ($token->is(':') && $depth === 0 && $before === T_STRING && in_array($beforeThat, self::STATEMENT_BOUNDARIES, true)) {
                    // A label: the statement after it starts as one after `;` does
                    $previous = [$before, 59];

                    continue;
                }

                for ($next = $i + 1; isset($tokens[$next]) && $tokens[$next]->isIgnorable(); $next++);

                $next = $tokens[$next] ?? null;

                if ($token->id === T_NAMESPACE && $before !== T_DOUBLE_COLON
                    && $next !== null && ($next->is('{') || preg_match('/^[a-z_\x80-\xff]/i', $next->text) === 1)) {
                    // A namespace is top level in any code that parses, so a brace left open
                    // before it does not hide the imports that follow.
                    $cuts[] = [$token->pos, $state = self::NAMESPACE_PIECE];
                    $depth = 0;
                    $bracedNamespace = false;
                    $lastDeclaration = $token->pos;
                } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $depth === 0 && in_array($before, self::DECLARATION_LEADS, true)) {
                    $lastDeclaration = $token->pos;
                } elseif ($token->id === T_USE && $depth === 0 && in_array($before, self::STATEMENT_BOUNDARIES, true)) {
                    for (; isset($strayRanges[$range]) && $strayRanges[$range][1] < $token->pos; $range++);

                    // Read as an import either way; marked as one only outside every range
                    $inRange = isset($strayRanges[$range]) && $strayRanges[$range][0] < $token->pos;
                    $cuts[] = [$token->pos, $inRange ? self::CODE_PIECE : self::IMPORT_PIECE];
                    $state = self::IMPORT_PIECE;
                    $importBraces = 0;
                }
            }
        }

        return [$cuts, $startsInHtml, $ranges];
    }

    /**
     * Read a panel provider's class name straight out of the source, for a file the parser could
     * not turn into one.
     *
     * Best effort, and better than the alternative: reporting "no panel provider" for an
     * application that plainly has one skips every check gated on it, on a panel that may be
     * unprotected. The match is anchored to the class that extends PanelProvider rather than to
     * the first class in the file that extends anything, so a file holding both names the right
     * one. An anonymous class has no name to capture and is given up on.
     */
    private function recoverPanelProviderFromSource(string $filePath, string $content): ?string
    {
        // Comments and string literals out first, or this is not a syntactic check at all. It is
        // the one match in the package with no syntax tree behind it -- the file is by definition
        // one nobody can parse -- so a commented-out provider or a generator's template reads
        // exactly like a live declaration, and the verdict it produces names a class that does
        // not exist. A lexer does not need the file to parse, which is why this is reachable at
        // all: token_get_all() without TOKEN_PARSE tokenises broken source happily.
        //
        // A base is read against the namespace and the imports in effect where its class is
        // declared, as PHP reads it: the namespace that encloses it, and only the imports of
        // that namespace that come before it. So the file is read a piece at a time, in order,
        // and each piece is lexed a bounded number of times however many classes it declares.
        // Namespace and imports come from the lexer too, off the original source, so an alias
        // for Filament's base counts and one in a comment or a string does not.
        $namespace = null;
        $imports = [];

        foreach (self::declarationPieces($content) as [$piece, $kind]) {
            if ($kind === self::NAMESPACE_PIECE) {
                $namespace = FileParser::extractNamespaceFromSource($piece);
                $imports = [];

                continue;
            }

            if ($kind === self::IMPORT_PIECE) {
                // An alias already taken keeps its first import, as PHP keeps it
                $imports += array_change_key_case(FileParser::extractImportsFromSource($piece));

                continue;
            }

            $source = FileParser::stripCommentsAndStrings($piece);

            if (preg_match_all('/class\s+(\w+)\s+extends\s+(\\\\?\w+(?:\\\\\w+)*)/', $source, $matches, PREG_SET_ORDER) < 1) {
                continue;
            }

            foreach ($matches as [, $className, $extends]) {
                if (! self::isPanelProviderBase($extends, self::resolveFromSource($extends, $namespace, $imports), $namespace ?? '')) {
                    continue;
                }

                // The verdict is recovered, not the file: any failure record stands, and this
                // says the class name came from a regex rather than an AST.
                $this->recordRecovery($filePath);

                // Qualified with the namespace the lexer found enclosing the declaration in the
                // original source, which need not parse
                return ltrim($namespace.'\\'.$className, '\\');
            }
        }

        return null;
    }

    /**
     * Note that the verdict for $filePath was recovered from a file that would not parse.
     *
     * A no-op unless the parser has a failure on file for it. This runs after the answer is
     * already known, so a consumer implementation that throws here costs the log entry and not
     * the verdict -- the caller asked whether Filament is configured, not to handle the parser's
     * bookkeeping.
     */
    private function recordRecovery(string $filePath): void
    {
        try {
            $this->parser->recordRecovery($filePath);
        } catch (\Throwable) {
            // The verdict stands either way.
        }
    }

    /**
     * Qualify $className with the namespace that encloses its declaration in $content.
     *
     * Read by the lexer, so it works on a file that does not parse, takes the braced form and
     * the namespace around this class rather than the file's first one, and ignores a
     * declaration-shaped comment. Falls back to the file's first namespace when the lexer finds
     * no such class, and to the bare name when there is no namespace either.
     */
    private static function qualify(string $content, string $className): string
    {
        $declared = array_values(array_filter(
            FileParser::extractClassLikesFromSource($content),
            fn (array $classLike): bool => $classLike['kind'] === 'class'
                && str_ends_with(strtolower('\\'.$classLike['name']), strtolower('\\'.$className))
        ));

        return $declared[0]['name'] ?? ltrim(FileParser::extractNamespaceFromSource($content).'\\'.$className, '\\');
    }
}
