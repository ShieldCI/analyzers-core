<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Abstracts;

use ShieldCI\AnalyzersCore\Contracts\{AnalyzerInterface, ResultInterface};
use ShieldCI\AnalyzersCore\Enums\Severity;
use ShieldCI\AnalyzersCore\Results\AnalysisResult;
use ShieldCI\AnalyzersCore\Support\{LineIndexedFile, MessageHelper, PathHelper, TraceHelper};
use ShieldCI\AnalyzersCore\ValueObjects\{AnalyzerMetadata, CodeSnippet, Issue, Location};
use Throwable;

/**
 * Base class for all analyzers.
 * Provides common functionality like timing, error handling, and helper methods.
 */
abstract class AbstractAnalyzer implements AnalyzerInterface
{
    /**
     * How much of a caught exception's message survives into the error result.
     *
     * MessageHelper defaults to 200, which suits the short recommendation strings it
     * was written for. Analyzer exceptions - PDO, php-parser, filesystem - routinely
     * run longer, and this message is the half the platform actually persists, so it
     * is worth keeping readable.
     */
    private const ERROR_MESSAGE_LENGTH = 500;

    /**
     * Determine whether the analyzer should be run in CI mode.
     *
     * Analyzers that check runtime state (caching, database connections, etc.)
     * should set this to false since they're not applicable in CI environments.
     *
     * @var bool
     */
    public static bool $runInCI = true;

    /**
     * Environments where this analyzer is relevant.
     *
     * Override in child classes to specify which environments this analyzer should run in.
     * Default is all environments (null = no environment filtering).
     *
     * Use standard environment names only:
     * - 'local': Local development (developer machines)
     * - 'development': Development server environment
     * - 'staging': Pre-production/staging environment
     * - 'production': Live production environment
     * - 'testing': Automated testing environment (PHPUnit, CI/CD tests)
     *
     * Custom environment names are automatically mapped via config/shieldci.php:
     * - APP_ENV=production-us → Maps to 'production'
     * - APP_ENV=staging-preview → Maps to 'staging'
     *
     * Examples:
     * - ['production', 'staging'] - Production and staging environments only
     * - ['production'] - Production environments only
     * - ['local', 'development', 'testing'] - Development environments only
     * - null - Run in all environments (default)
     *
     * How environment mapping works:
     * 1. Analyzer declares: protected ?array $relevantEnvironments = ['production', 'staging'];
     * 2. User configures mapping: 'production-us' => 'production'
     * 3. When APP_ENV=production-us, it maps to 'production' and analyzer runs
     * 4. When APP_ENV=local, no mapping, analyzer skips
     *
     * @var array<string>|null
     */
    protected ?array $relevantEnvironments = null;

    /**
     * Optional ConfigRepository for testability.
     * Child classes that inject ConfigRepository should set this property
     * in their constructor to enable testable environment detection.
     *
     * This property is intentionally untyped to avoid Laravel dependencies
     * in the core package. In Laravel implementations, this will be an
     * instance of \Illuminate\Contracts\Config\Repository.
     *
     * @var mixed
     */
    protected $configRepository = null;

    private float $startTime = 0.0;

    /**
     * The default configuredEnvironment() hands the get() of an injected
     * repository without has(), to tell an unset app.env from one set to
     * production (#174). The NUL keeps it from being any environment name a
     * configuration holds.
     */
    private const CONFIG_UNSET = "\0" . self::CONFIG_UNSET_MARKER;

    /**
     * What an answer still carries, in any case, when a repository handed
     * back CONFIG_UNSET transformed - trimmed, upper-cased or suffixed.
     */
    private const CONFIG_UNSET_MARKER = 'shieldci-app-env-unset';

    /**
     * How many indexed files a run keeps for createIssueWithSnippet().
     *
     * An index costs one int per 32 lines plus a few small line blocks, so a handful covers an
     * analyzer interleaving issues across several files without holding much memory (#92).
     */
    private const SNIPPET_CACHE_FILES = 8;

    /**
     * How many analyze() calls on this instance are in progress.
     *
     * The snippet cache is used only while this is above zero, and is emptied when the
     * outermost run ends. A counter rather than a flag, so an analyze() nested inside
     * runAnalysis() does not switch the cache off for the rest of the outer run. Outside a
     * run - a direct call from a test or another caller - every snippet reads its file fresh.
     */
    private int $runDepth = 0;

    /**
     * Indexed files by path, least recently used first. Each entry is checked against the
     * file's size, mtime and inode before use, and re-indexed if the file has changed.
     *
     * @var array<string, LineIndexedFile>
     */
    private array $snippetFiles = [];

    /**
     * A clone starts outside any run with no cached files of its own.
     *
     * Without this a clone made inside runAnalysis() would share this instance's open files -
     * closing them when its own cache evicted one - and stay "mid-run" forever.
     */
    public function __clone()
    {
        $this->runDepth = 0;
        $this->snippetFiles = [];
    }

    /**
     * Run the actual analysis logic.
     * This method should be implemented by concrete analyzers.
     */
    abstract protected function runAnalysis(): ResultInterface;

    /**
     * Define analyzer metadata.
     * This method should be implemented by concrete analyzers.
     */
    abstract protected function metadata(): AnalyzerMetadata;

    /**
     * Run the analysis with timing and error handling.
     */
    final public function analyze(): ResultInterface
    {
        // Before shouldRun(), so a run that is skipped still starts clean; only
        // the outermost run, so an analyze() nested inside runAnalysis() does
        // not reset the outer run's state here (it may still replace it by
        // doing work of its own, such as walking files).
        if ($this->runDepth === 0) {
            $this->beginAnalyzeRun();
        }

        if (! $this->shouldRun()) {
            // getSkipReason() is on AnalyzerInterface and implemented below, so it is
            // always callable here — the old method_exists() guard was unreachable.
            return $this->skipped($this->getSkipReason());
        }

        $this->startTimer();
        $this->runDepth++;

        try {
            $result = $this->runAnalysis();

            return new AnalysisResult(
                analyzerId: $result->getAnalyzerId(),
                status: $result->getStatus(),
                message: $result->getMessage(),
                issues: $result->getIssues(),
                executionTime: $this->getExecutionTime(),
                metadata: $result->getMetadata(),
            );
        } catch (Throwable $e) {
            // getTraceAsString() renders every frame's arguments, truncating strings at
            // 15 characters, so a credential shorter than that rode along in full - into
            // the JSON report written to disk and into the /api/reports body (#64).
            // TraceHelper builds the frame list from four named keys instead, and
            // MessageHelper redacts what a message can still carry. getBasePath() is
            // called unguarded here, as createIssueWithSnippet() already does on the
            // happy path; a nested try would add a branch the suite cannot reach.
            return $this->error(
                'Analysis failed: '.MessageHelper::sanitizeErrorMessage($e->getMessage(), self::ERROR_MESSAGE_LENGTH),
                [
                    'exception' => get_class($e),
                    'trace' => TraceHelper::frames($e, $this->getBasePath()),
                ]
            );
        } finally {
            if (--$this->runDepth === 0) {
                $this->clearSnippetFiles();
            }
        }
    }

    /**
     * Called once at the start of each outermost analyze(), before shouldRun().
     *
     * A place to reset state that describes a single run, so a run that is
     * skipped, or fails or ends before reaching the code that would refill it,
     * does not leave the previous run's state behind. Not called for an
     * analyze() nested inside runAnalysis() - though work the nested run does
     * may still replace that state - nor for anything called outside analyze().
     * Does nothing here; a subclass that overrides it must call
     * parent::beginAnalyzeRun().
     */
    protected function beginAnalyzeRun(): void
    {
    }

    public function getMetadata(): AnalyzerMetadata
    {
        return $this->metadata();
    }

    public function getId(): string
    {
        return $this->getMetadata()->id;
    }

    public function shouldRun(): bool
    {
        return true;
    }

    public function getSkipReason(): string
    {
        return 'Not applicable in current environment or configuration';
    }

    /**
     * Create a passed result.
     *
     * @param array<string, mixed> $metadata
     */
    protected function passed(string $message, array $metadata = []): ResultInterface
    {
        return AnalysisResult::passed(
            $this->getId(),
            $message,
            $this->getExecutionTime(),
            $metadata
        );
    }

    /**
     * Create a failed result.
     *
     * @param array<Issue> $issues
     * @param array<string, mixed> $metadata
     */
    protected function failed(string $message, array $issues = [], array $metadata = []): ResultInterface
    {
        return AnalysisResult::failed(
            $this->getId(),
            $message,
            $issues,
            $this->getExecutionTime(),
            $metadata
        );
    }

    /**
     * Create a warning result.
     *
     * @param array<Issue> $issues
     * @param array<string, mixed> $metadata
     */
    protected function warning(string $message, array $issues = [], array $metadata = []): ResultInterface
    {
        return AnalysisResult::warning(
            $this->getId(),
            $message,
            $issues,
            $this->getExecutionTime(),
            $metadata
        );
    }

    /**
     * Create a skipped result.
     *
     * @param array<string, mixed> $metadata
     */
    protected function skipped(string $message, array $metadata = []): ResultInterface
    {
        return AnalysisResult::skipped(
            $this->getId(),
            $message,
            $this->getExecutionTime(),
            $metadata
        );
    }

    /**
     * Create an error result.
     *
     * @param array<string, mixed> $metadata
     */
    protected function error(string $message, array $metadata = []): ResultInterface
    {
        return AnalysisResult::error(
            $this->getId(),
            $message,
            $this->getExecutionTime(),
            $metadata
        );
    }

    /**
     * Create a result based on issue severity levels.
     *
     * This helper method standardizes the pattern of returning different result types
     * based on the severity of issues found during analysis:
     * - Returns failed() for High or Critical severity issues
     * - Returns warning() for Medium or Low severity issues
     * - Returns passed() when no issues are found
     *
     * This ensures consistent severity handling across all analyzers and prevents
     * critical issues from being downgraded to warnings.
     *
     * @param string $message Summary message describing the issues found
     * @param array<Issue> $issues Array of issues found during analysis
     * @param array<string, mixed> $metadata Optional metadata to include in the result
     * @return ResultInterface The appropriate result type based on issue severity
     */
    protected function resultBySeverity(string $message, array $issues, array $metadata = []): ResultInterface
    {
        if (empty($issues)) {
            return $this->passed($message, $metadata);
        }

        // Check if any issue has High or Critical severity
        $hasHighSeverityIssue = false;
        foreach ($issues as $issue) {
            if ($issue->severity->level() >= Severity::High->level()) {
                $hasHighSeverityIssue = true;

                break;
            }
        }

        // Return failed for High/Critical issues, warning for Low/Medium issues
        if ($hasHighSeverityIssue) {
            return $this->failed($message, $issues, $metadata);
        }

        return $this->warning($message, $issues, $metadata);
    }

    /**
     * Create an issue.
     *
     * @param array<string, mixed> $metadata
     */
    protected function createIssue(
        string $message,
        ?Location $location,
        Severity $severity,
        string $recommendation,
        array $metadata = []
    ): Issue {
        return new Issue(
            message: $message,
            location: $location,
            severity: $severity,
            recommendation: $recommendation,
            metadata: $metadata
        );
    }

    /**
     * Create an issue with code snippet.
     *
     * This helper method creates an issue and automatically generates a code snippet
     * from the file if code snippets are enabled in the configuration.
     *
     * Note: This method always creates issues WITH a location (file + line).
     * For application-wide issues without a file, use createIssue() with null location.
     *
     * @param string $message The issue message
     * @param string $filePath Absolute path to the file
     * @param int|null $lineNumber The line number where the issue occurs
     * @param Severity $severity The severity level
     * @param string $recommendation How to fix the issue
     * @param int|null $column Optional column number
     * @param int|null $contextLines Number of lines to show before/after (null = use config default)
     * @param array<string, mixed> $metadata Additional metadata
     * @return Issue
     */
    protected function createIssueWithSnippet(
        string $message,
        string $filePath,
        ?int $lineNumber,
        Severity $severity,
        string $recommendation,
        ?int $column = null,
        ?int $contextLines = null,
        array $metadata = []
    ): Issue {
        $location = new Location(
            file: $this->getRelativePath($filePath),
            line: $lineNumber,
            column: $column
        );

        // Only generate code snippet if enabled in config
        $codeSnippet = null;
        if (function_exists('config') && ! is_null($lineNumber)) {
            try {
                $showSnippets = config('shieldci.report.show_code_snippets', true);
                if ($showSnippets) {
                    $snippetLines = $contextLines ?? self::configContextLines(config('shieldci.report.snippet_context_lines', 8));
                    $codeSnippet = $this->runDepth === 0
                        ? CodeSnippet::fromFile($filePath, $lineNumber, $snippetLines)
                        : $this->snippetFromCache($filePath, $lineNumber, $snippetLines);
                }
            } catch (\Throwable $e) { // @codeCoverageIgnore
                // Silently fail if code snippet generation fails
                // This prevents analyzer errors from breaking the analysis
                $codeSnippet = null; // @codeCoverageIgnore
            }
        }

        return new Issue(
            message: $message,
            location: $location,
            severity: $severity,
            recommendation: $recommendation,
            metadata: $metadata,
            codeSnippet: $codeSnippet
        );
    }

    /**
     * The snippet_context_lines config value as a line count, or the default of 8 if it is invalid.
     *
     * Invalid means non-numeric, negative, or a float an int cannot hold (NAN, INF, beyond
     * PHP_INT_MAX). These are checked before the cast: (int) turns -0.5 and NAN into 0, wraps
     * -1e19 to a huge positive count, and on PHP 8.5 warns for a float it cannot represent.
     */
    private static function configContextLines(mixed $value): int
    {
        if (! is_numeric($value)) {
            return 8;
        }

        $number = +$value;

        if (is_float($number) && (! is_finite($number) || $number >= PHP_INT_MAX)) {
            return 8;
        }

        return $number >= 0 ? (int) $number : 8;
    }

    /**
     * A snippet from the run's cache of indexed files, indexing $filePath if needed.
     *
     * The file is indexed once per run (and again only if it changes on disk), so N issues in
     * one file cost one read of it plus the few lines each snippet shows.
     */
    private function snippetFromCache(string $filePath, int $lineNumber, int $contextLines): ?CodeSnippet
    {
        $file = $this->snippetFiles[$filePath] ?? null;
        unset($this->snippetFiles[$filePath]);

        if ($file === null || ! $file->isCurrent()) {
            $file?->close();
            $file = LineIndexedFile::open($filePath);
        }

        // Missing or unreadable: nothing to cache, and the next lookup checks again.
        if ($file === null) {
            return null;
        }

        if (count($this->snippetFiles) >= self::SNIPPET_CACHE_FILES) {
            $evicted = array_key_first($this->snippetFiles);
            $this->snippetFiles[$evicted]->close();
            unset($this->snippetFiles[$evicted]);
        }

        $this->snippetFiles[$filePath] = $file;

        return CodeSnippet::fromIndexedFile($filePath, $file, $lineNumber, $contextLines);
    }

    private function clearSnippetFiles(): void
    {
        foreach ($this->snippetFiles as $file) {
            $file->close();
        }

        $this->snippetFiles = [];
    }

    /**
     * Start the execution timer.
     */
    private function startTimer(): void
    {
        $this->startTime = microtime(true);
    }

    /**
     * Get execution time in seconds.
     */
    protected function getExecutionTime(): float
    {
        if ($this->startTime === 0.0) {
            return 0.0;
        }

        return round(microtime(true) - $this->startTime, 4);
    }

    /**
     * Get the base path of the application.
     * Used for constructing config file paths and other file operations.
     *
     * This method attempts to get the base path using Laravel's base_path()
     * helper function, falling back to getcwd() if the helper is not available.
     *
     * Changed from returning empty string to '.' (current directory) as final fallback
     * to prevent invalid paths like '/vendor/autoload.php' when path is concatenated.
     *
     * @return string The base path of the application, never empty (minimum '.')
     */
    protected function getBasePath(): string
    {
        if (function_exists('base_path')) {
            $basePathResult = base_path();
            if (is_string($basePathResult) && $basePathResult !== '') {
                return $basePathResult;
            }
        }

        $cwd = getcwd();
        if (is_string($cwd) && $cwd !== '') {
            return $cwd;
        }

        // Final fallback: current directory (safer than empty string)
        return '.'; // @codeCoverageIgnore
    }

    /**
     * Build a file path from segments, anchored at the application base path.
     *
     * Joins through PathHelper, the same joiner getFilesToAnalyze() and
     * ConfigFileHelper use. It used to concatenate with DIRECTORY_SEPARATOR
     * straight onto getBasePath() without trimming it, so a host base_path()
     * ending in a separator answered '/app//config/app.php' - which then
     * relativised to a leading-slash '/config/app.php' in reported locations.
     * PHP accepts '/' in every filesystem call on Windows, and it is the
     * spelling PathHelper::relativeTo() normalises to anyway.
     *
     * Examples:
     * - $this->buildPath('vendor', 'autoload.php') → '/path/to/project/vendor/autoload.php'
     * - $this->buildPath('config', 'app.php') → '/path/to/project/config/app.php'
     * - $this->buildPath() → '/path/to/project' (base path only)
     *
     * @param  string  ...$segments  Path segments to join
     * @return string The constructed absolute path
     */
    protected function buildPath(string ...$segments): string
    {
        return PathHelper::join($this->getBasePath(), implode('/', $segments));
    }

    /**
     * Get the current environment using Laravel's config helper or injected ConfigRepository.
     *
     * This method prioritizes an injected ConfigRepository (for testability) over the
     * global config() helper function. This allows analyzers to be properly tested
     * with mocked configuration while still working in production.
     *
     * The environment is automatically mapped to standard environment types
     * using the 'shieldci.environment_mapping' configuration.
     *
     * Standard environments: local, development, staging, production, testing
     *
     * Custom environments are mapped via config. For example:
     * - 'production-us' maps to 'production'
     * - 'staging-preview' maps to 'staging'
     *
     * Where the configuration holds no app.env (see configuredEnvironment()),
     * the environment is production. Subclasses can override this method to
     * consult further sources first: AbstractFileAnalyzer reads the process
     * environment and then the base path's .env (#174).
     *
     * @return string The mapped environment name (e.g., 'local', 'production', 'staging')
     */
    protected function getEnvironment(): string
    {
        // Priority 1: use injected ConfigRepository when available (test-friendly).
        // Asked with a default of 'production', as it always was, so a
        // repository that hands its default back transformed reads as before.
        if (is_object($this->configRepository)) {
            $rawEnv = $this->askConfigRepository('get', 'app.env', 'production');

            return $this->applyEnvironmentMapping(is_string($rawEnv) && $rawEnv !== '' ? $rawEnv : 'production');
        }

        // Priority 2: Fall back to global config() helper
        return $this->applyEnvironmentMapping(self::globalConfigEnvironment() ?? 'production');
    }

    /**
     * The app.env the host's configuration holds, unmapped, or null where it
     * holds no non-empty string or leaves it unset (#174). Unlike
     * getEnvironment(), which reads both as production, this tells them
     * apart, for a subclass with other sources to consult when there is no
     * answer.
     *
     * An injected ConfigRepository is asked when there is one, in place of the
     * global config() helper. One with has(), as Laravel's has, is asked
     * whether app.env is set, and get() only when it is. One without is asked
     * get() with a marker string no configuration holds as the default, and
     * any answer that still carries the marker - however the repository
     * transformed its default on the way back - is unset. A string, so a
     * get() that types its default as one is still asked.
     *
     * A repository that cannot be asked, or throws when it is, is no answer
     * (see askConfigRepository()).
     */
    protected function configuredEnvironment(): ?string
    {
        if (! is_object($this->configRepository)) {
            return self::globalConfigEnvironment();
        }

        if ($this->configRepositoryMethod('has') !== null) {
            // Only a has() that answers true says app.env is set: false is
            // unset, and one that throws is no answer, as a get() that does.
            if ($this->askConfigRepository('has', 'app.env') !== true) {
                return null;
            }

            $rawEnv = $this->askConfigRepository('get', 'app.env', 'production');
        } else {
            $rawEnv = $this->askConfigRepository('get', 'app.env', self::CONFIG_UNSET);

            if (is_string($rawEnv) && stripos($rawEnv, self::CONFIG_UNSET_MARKER) !== false) {
                return null;
            }
        }

        return is_string($rawEnv) && $rawEnv !== '' ? $rawEnv : null;
    }

    /**
     * What the injected ConfigRepository's $method answers for $arguments, or
     * null where it has no such method to call (#174).
     *
     * Fenced: shouldRun() reaches here before analyze()'s try, so a call that
     * throws - a store that is down, a default of a type it refuses - would
     * escape analyze(). Whatever it throws, it is no answer: null.
     */
    private function askConfigRepository(string $method, mixed ...$arguments): mixed
    {
        $callback = $this->configRepositoryMethod($method);

        if ($callback === null) {
            return null;
        }

        try {
            return $callback(...$arguments);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The injected ConfigRepository's $method as a callable, or null where
     * there is no repository or no such method that can be called.
     */
    private function configRepositoryMethod(string $method): ?callable
    {
        $configRepo = $this->configRepository;

        if (! is_object($configRepo) || ! method_exists($configRepo, $method)) {
            return null;
        }

        $callback = [$configRepo, $method];

        return is_callable($callback) ? $callback : null;
    }

    /**
     * config('app.env') where the host provides config() and it holds a
     * non-empty string, or null.
     */
    private static function globalConfigEnvironment(): ?string
    {
        if (function_exists('config')) {
            $env = config('app.env');
            if (is_string($env) && $env !== '') {
                return $env;
            }
        }

        return null;
    }

    /**
     * Map a raw environment name through the configured environment_mapping.
     *
     * The mapping comes from user config, so a value may be any type. A non-string
     * (or empty) mapping target is ignored rather than returned, since callers rely
     * on the declared string return.
     */
    protected function applyEnvironmentMapping(string $rawEnv): string
    {
        // config() is a host-provided global. It is absent outside a framework, in
        // which case there is no mapping to apply. Unreachable in the test suite:
        // tests/bootstrap.php defines config() for the whole process and PHP cannot
        // undefine a function, so no test can make function_exists() return false
        // here. Same situation as the getBasePath() fallback below.
        if (! function_exists('config')) {
            return $rawEnv; // @codeCoverageIgnore
        }

        $mapping = config('shieldci.environment_mapping', []);

        if (! is_array($mapping) || ! isset($mapping[$rawEnv])) {
            return $rawEnv;
        }

        $mapped = $mapping[$rawEnv];

        return is_string($mapped) && $mapped !== '' ? $mapped : $rawEnv;
    }

    /**
     * Check if analyzer is relevant for the current environment.
     *
     * This method checks the $relevantEnvironments property to determine
     * if the analyzer should run in the current environment.
     *
     * The environment is automatically resolved using environment mapping,
     * so analyzers only need to specify standard environment names.
     *
     * Example:
     * - Analyzer declares: ['production', 'staging']
     * - APP_ENV=production-us → Maps to 'production' → Matches
     * - APP_ENV=local → No mapping → Doesn't match
     *
     * @return bool True if analyzer should run in current environment
     */
    protected function isRelevantForCurrentEnvironment(): bool
    {
        // If no environment filtering is specified, run in all environments
        if ($this->relevantEnvironments === null) {
            return true;
        }

        $currentEnv = $this->getEnvironment();

        // Check for exact match (case-insensitive)
        foreach ($this->relevantEnvironments as $relevantEnv) {
            if (strcasecmp($currentEnv, $relevantEnv) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get relative path from base path.
     *
     * Deliberately not overridden anywhere. AbstractFileAnalyzer used to carry its own
     * copy that read $this->basePath directly and skipped separator normalisation, so
     * file analyzers reported Windows paths this method would have reported correctly.
     * Both now resolve through getBasePath(), which AbstractFileAnalyzer overrides when
     * a base path was set explicitly.
     */
    protected function getRelativePath(string $file): string
    {
        return PathHelper::relativeTo($file, $this->getBasePath());
    }
}
