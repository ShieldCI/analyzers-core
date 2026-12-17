<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Abstracts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Abstracts\AbstractFileAnalyzer;
use ShieldCI\AnalyzersCore\Contracts\AnalyzerInterface;
use ShieldCI\AnalyzersCore\Contracts\RecordsPathGapsInterface;
use ShieldCI\AnalyzersCore\Contracts\ResultInterface;
use ShieldCI\AnalyzersCore\Enums\{Category, Severity, Status};
use ShieldCI\AnalyzersCore\Support\FileParser;
use ShieldCI\AnalyzersCore\ValueObjects\AnalyzerMetadata;

class AbstractFileAnalyzerTest extends TestCase
{
    /**
     * How long analyzeEnvGatedInSubprocess() waits before it kills the child
     * and fails. Generous, since the suite can run on a heavily loaded
     * machine; a green run never waits for it, only a read that hangs does.
     */
    private const SUBPROCESS_DEADLINE_SECONDS = 300;

    private string $testDir = '';

    /**
     * Directories a test chmod'ed shut, reopened in tearDown() so cleanup can
     * descend into them.
     *
     * @var list<string>
     */
    private array $lockedDirs = [];

    /**
     * APP_ENV as the process held it before the test - [$_SERVER, $_ENV,
     * getenv()], null where a source had none - restored in tearDown().
     * Cleared for each test, so a shell or CI that exports APP_ENV cannot
     * decide the environment ahead of a fixture .env (#174).
     *
     * @var array{0: mixed, 1: mixed, 2: string|false}|null
     */
    private ?array $savedAppEnv = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedAppEnv = [
            array_key_exists('APP_ENV', $_SERVER) ? $_SERVER['APP_ENV'] : null,
            array_key_exists('APP_ENV', $_ENV) ? $_ENV['APP_ENV'] : null,
            getenv('APP_ENV'),
        ];
        $this->clearProcessAppEnv();
        $GLOBALS['__shieldci_test_config'] = [];
        // The forms kept for the process (#197) start empty in every test.
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'keptForms'))->setValue(null, []);

        // Create temporary test directory structure
        $this->testDir = sys_get_temp_dir() . '/shield-ci-test-' . uniqid();
        mkdir($this->testDir);
        mkdir($this->testDir . '/src');
        mkdir($this->testDir . '/tests');
        mkdir($this->testDir . '/vendor');

        // Create test files
        file_put_contents($this->testDir . '/src/File1.php', "<?php\nclass File1 {}\n");
        file_put_contents($this->testDir . '/src/File2.php', "<?php\nclass File2 {}\n");
        file_put_contents($this->testDir . '/tests/Test1.php', "<?php\nclass Test1 {}\n");
        file_put_contents($this->testDir . '/vendor/Package.php', "<?php\nclass Package {}\n");
        file_put_contents($this->testDir . '/README.md', "# README");
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->clearProcessAppEnv();

        if ($this->savedAppEnv !== null) {
            [$server, $env, $getenv] = $this->savedAppEnv;

            if ($server !== null) {
                $_SERVER['APP_ENV'] = $server;
            }

            if ($env !== null) {
                $_ENV['APP_ENV'] = $env;
            }

            if ($getenv !== false) {
                putenv('APP_ENV=' . $getenv);
            }
        }
        $GLOBALS['__shieldci_test_config'] = [];

        foreach ($this->lockedDirs as $dir) {
            chmod($dir, 0755);
        }
        $this->lockedDirs = [];

        // Clean up test directory
        if (is_dir($this->testDir)) {
            $this->recursiveDelete($this->testDir);
        }
    }

    private function clearProcessAppEnv(): void
    {
        unset($_SERVER['APP_ENV'], $_ENV['APP_ENV']);
        putenv('APP_ENV');
    }

    private function recursiveDelete(string $dir): void
    {
        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            // A link is removed, never descended into: '<T>/httplink' sorts
            // before '<T>/proj', and emptying the link emptied its target.
            is_dir($path) && ! is_link($path) ? $this->recursiveDelete($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function testSetBasePathRemovesTrailingSlash(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('/path/to/project/');

        $reflection = new \ReflectionClass($analyzer);
        $property = $reflection->getProperty('basePath');

        $this->assertEquals('/path/to/project', $property->getValue($analyzer));
    }

    public function testSetBasePathRemovesTrailingBackslash(): void
    {
        // PathHelper::relativeTo() rtrims '/\\', this rtrimmed '/' alone - so a
        // Windows base_path() with a trailing separator relativised correctly
        // but still double-separated on every join built from it (#62).
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('C:\\proj\\app\\');

        $reflection = new \ReflectionClass($analyzer);
        $property = $reflection->getProperty('basePath');

        $this->assertEquals('C:\\proj\\app', $property->getValue($analyzer));
    }

    public function testSetBasePathReturnsFluentInterface(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $result = $analyzer->setBasePath('/path/to/project');

        $this->assertSame($analyzer, $result);
    }

    public function testSetPathsStoresPaths(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $paths = ['src', 'app'];
        $analyzer->setPaths($paths);

        $reflection = new \ReflectionClass($analyzer);
        $property = $reflection->getProperty('paths');

        $this->assertEquals($paths, $property->getValue($analyzer));
    }

    public function testSetPathsReturnsFluentInterface(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $result = $analyzer->setPaths(['src']);

        $this->assertSame($analyzer, $result);
    }

    public function testSetExcludePatternsStoresPatterns(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $patterns = ['*/vendor/*', '*/tests/*'];
        $analyzer->setExcludePatterns($patterns);

        $reflection = new \ReflectionClass($analyzer);
        $property = $reflection->getProperty('excludePatterns');

        $this->assertEquals($patterns, $property->getValue($analyzer));
    }

    public function testSetExcludePatternsReturnsFluentInterface(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $result = $analyzer->setExcludePatterns(['*/vendor/*']);

        $this->assertSame($analyzer, $result);
    }

    public function testGetPhpFilesReturnsOnlyPhpFiles(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['']); // Set to scan the base directory

        $files = $analyzer->getPhpFilesPublic();

        $this->assertCount(4, $files); // src/File1.php, src/File2.php, tests/Test1.php, vendor/Package.php
        foreach ($files as $file) {
            $this->assertStringEndsWith('.php', $file);
        }
    }

    public function testGetPhpFilesExcludesBasedOnPatterns(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['']); // Set to scan the base directory
        $analyzer->setExcludePatterns(['*/vendor/*', '*/tests/*']);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertCount(2, $files); // Only src/File1.php and src/File2.php
        foreach ($files as $file) {
            $this->assertStringContainsString('/src/', $file);
        }
    }

    public function testGetPhpFilesWithSpecificPaths(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['src']);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertCount(2, $files); // Only src/File1.php and src/File2.php
    }

    public function testGetPhpFilesWithSingleFile(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['src/File1.php']);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertCount(1, $files);
        $this->assertStringEndsWith('src/File1.php', $files[0]);
    }

    public function testShouldAnalyzeFileReturnsFalseForNonPhpFiles(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $file = new \SplFileInfo($this->testDir . '/README.md');

        $result = $analyzer->shouldAnalyzeFilePublic($file);

        $this->assertFalse($result);
    }

    public function testShouldAnalyzeFileReturnsTrueForPhpFiles(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $file = new \SplFileInfo($this->testDir . '/src/File1.php');

        $result = $analyzer->shouldAnalyzeFilePublic($file);

        $this->assertTrue($result);
    }

    public function testShouldAnalyzeFileReturnsFalseForExcludedPatterns(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setExcludePatterns(['*/vendor/*']);
        $file = new \SplFileInfo($this->testDir . '/vendor/Package.php');

        $result = $analyzer->shouldAnalyzeFilePublic($file);

        $this->assertFalse($result);
    }

    public function testGetPhpFilesExcludesRelativePatterns(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['']); // Set to scan the base directory
        $analyzer->setExcludePatterns(['vendor/*', 'tests/*']);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertCount(2, $files); // Only src/File1.php and src/File2.php
        foreach ($files as $file) {
            $this->assertStringContainsString('/src/', $file);
        }
    }

    public function testShouldAnalyzeFileExcludesRelativePatternAgainstBasePath(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setExcludePatterns(['vendor/*']);

        // Top-level vendor file and a nested one: the glob's .* crosses directories
        mkdir($this->testDir . '/vendor/sub');
        file_put_contents($this->testDir . '/vendor/sub/Deep.php', "<?php\nclass Deep {}\n");

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($this->testDir . '/vendor/Package.php')));
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($this->testDir . '/vendor/sub/Deep.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($this->testDir . '/src/File1.php')));
    }

    public function testShouldAnalyzeFileStillExcludesAbsoluteStylePatternsWithBasePath(): void
    {
        // Backward compatibility: patterns like '*/vendor/*' matched the absolute
        // pathname before relative matching existed and must keep working.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setExcludePatterns(['*/vendor/*']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($this->testDir . '/vendor/Package.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($this->testDir . '/src/File1.php')));
    }

    public function testMatchesPatternWithSimpleGlob(): void
    {
        $analyzer = new ConcreteFileAnalyzer();

        $this->assertTrue($analyzer->matchesPatternPublic('/path/to/vendor/file.php', '*/vendor/*'));
        $this->assertFalse($analyzer->matchesPatternPublic('/path/to/src/file.php', '*/vendor/*'));
    }

    public function testMatchesPatternWithQuestionMark(): void
    {
        $analyzer = new ConcreteFileAnalyzer();

        $this->assertTrue($analyzer->matchesPatternPublic('/path/test1.php', '/path/test?.php'));
        $this->assertFalse($analyzer->matchesPatternPublic('/path/test12.php', '/path/test?.php'));
    }

    public function testGetCodeSnippetReturnsContextLines(): void
    {
        $file = $this->testDir . '/multi-line.php';
        file_put_contents($file, "<?php\n// Line 2\n// Line 3\n// Line 4\n// Line 5\n// Line 6\n");

        $snippet = FileParser::getCodeSnippet($file, 4, 2);

        $this->assertNotNull($snippet);
        $this->assertStringContainsString('// Line 2', $snippet);
        $this->assertStringContainsString('// Line 3', $snippet);
        $this->assertStringContainsString('// Line 4', $snippet);
        $this->assertStringContainsString('// Line 5', $snippet);
        $this->assertStringContainsString('// Line 6', $snippet);
    }

    public function testGetCodeSnippetWithNegativeContextReturnsTheTargetLine(): void
    {
        $file = $this->testDir . '/negative-context.php';
        file_put_contents($file, "<?php\n// Line 2\n// Line 3\n// Line 4\n// Line 5\n// Line 6\n");

        // Was "" (#101): a negative count is clamped to 0, the target line alone.
        $this->assertSame("// Line 4\n", FileParser::getCodeSnippet($file, 4, -2));
        $this->assertSame("// Line 4\n", FileParser::getCodeSnippet($file, 4, 0));
    }

    public function testGetCodeSnippetReturnsNullForNonExistentFile(): void
    {
        $snippet = FileParser::getCodeSnippet('/non/existent/file.php', 1);

        $this->assertNull($snippet);
    }

    public function testGetCodeSnippetHandlesFileStart(): void
    {
        $file = $this->testDir . '/start.php';
        file_put_contents($file, "<?php\n// Line 2\n// Line 3\n");

        $snippet = FileParser::getCodeSnippet($file, 1, 2);

        $this->assertNotNull($snippet);
        $this->assertStringContainsString('<?php', $snippet);
    }

    public function testGetCodeSnippetHandlesFileEnd(): void
    {
        $file = $this->testDir . '/end.php';
        file_put_contents($file, "<?php\n// Line 2\n// Line 3\n");

        $snippet = FileParser::getCodeSnippet($file, 3, 2);

        $this->assertNotNull($snippet);
        $this->assertStringContainsString('// Line 3', $snippet);
    }

    public function testReadFileReturnsContents(): void
    {
        $file = $this->testDir . '/test.php';
        $content = "<?php\nclass Test {}";
        file_put_contents($file, $content);

        $result = FileParser::readFile($file);

        $this->assertEquals($content, $result);
    }

    public function testReadFileReturnsNullForNonExistentFile(): void
    {
        $result = FileParser::readFile('/non/existent/file.php');

        $this->assertNull($result);
    }

    public function testReadFileReturnsNullForUnreadableFile(): void
    {
        $file = $this->testDir . '/unreadable.php';
        file_put_contents($file, "<?php");
        chmod($file, 0000);

        $result = FileParser::readFile($file);

        $this->assertNull($result);

        // Clean up
        chmod($file, 0644);
    }

    public function testGetRelativePathWithBasePath(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('/project/root');

        $result = $analyzer->getRelativePathPublic('/project/root/src/File.php');

        $this->assertEquals('src/File.php', $result);
    }

    public function testGetRelativePathWithoutBasePathUsesTheHostBasePath(): void
    {
        // #58: with no setBasePath() call, resolution now falls through
        // getBasePath() to the host's base_path() - the same base every other
        // inherited helper already used. Before the override was dropped this
        // answered the absolute path, so shouldAnalyzeFile() and the inherited
        // createIssueWithSnippet() disagreed on the very same instance.
        $analyzer = new ConcreteFileAnalyzer();

        $GLOBALS['__shieldci_test_base_path'] = '/host/app';

        try {
            $this->assertSame('src/File.php', $analyzer->getRelativePathPublic('/host/app/src/File.php'));
        } finally {
            unset($GLOBALS['__shieldci_test_base_path']);
        }
    }

    public function testGetRelativePathWithoutBasePathLeavesPathsOutsideTheHostBaseAlone(): void
    {
        $analyzer = new ConcreteFileAnalyzer();

        $GLOBALS['__shieldci_test_base_path'] = '/host/app';

        try {
            $this->assertSame(
                '/absolute/path/File.php',
                $analyzer->getRelativePathPublic('/absolute/path/File.php')
            );
        } finally {
            unset($GLOBALS['__shieldci_test_base_path']);
        }
    }

    public function testGetRelativePathWhenFileNotInBasePath(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('/project/root');

        $result = $analyzer->getRelativePathPublic('/other/path/File.php');

        $this->assertEquals('/other/path/File.php', $result);
    }

    public function testGetRelativePathNormalisesWindowsSeparators(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('C:\\proj\\app');

        $this->assertSame('src/File.php', $analyzer->getRelativePathPublic('C:\\proj\\app\\src\\File.php'));
    }

    public function testGetRelativePathHandlesTheMixedSeparatorsSplFileInfoProduces(): void
    {
        // getFilesToAnalyze() joins the scan root with a literal '/', while
        // SplFileInfo::getPathname() joins with DIRECTORY_SEPARATOR - so this is
        // the shape a real Windows run actually hands to getRelativePath().
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('C:\\proj\\app');

        $this->assertSame('vendor/a.php', $analyzer->getRelativePathPublic('C:/proj/app\\vendor\\a.php'));
    }

    public function testGetRelativePathHandlesATrailingBackslashInTheBasePath(): void
    {
        // setBasePath() rtrims '/' only, so a Windows trailing separator reaches
        // the relativiser intact.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('C:\\proj\\app\\');

        $this->assertSame('src/File.php', $analyzer->getRelativePathPublic('C:\\proj\\app\\src\\File.php'));
    }

    public function testShouldAnalyzeFileExcludesARelativeGlobOnWindowsPaths(): void
    {
        // #58 regression. setExcludePatterns(['vendor/*']) compiles to
        // '#^vendor/.*$#', which matches neither 'vendor\a.php' nor the absolute
        // pathname - so vendor/ was scanned on Windows, defeating #56.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('C:\\proj\\app');
        $analyzer->setExcludePatterns(['vendor/*']);
        $relative = new \ReflectionMethod(AbstractFileAnalyzer::class, 'excludeRelativePath');

        // The Windows reading, which the walk takes there, runs anywhere.
        $this->assertSame('vendor/a.php', $relative->invoke(null, 'C:\\proj\\app\\vendor\\a.php', 'C:\\proj\\app', true));
        $this->assertTrue($analyzer->matchesPatternPublic('vendor/a.php', 'vendor/*'));

        // On POSIX '\' is a filename byte (#235): 'C:\proj\app\vendor\a.php'
        // is one name, not a file under the directory 'C:\proj\app'.
        $this->assertSame(
            DIRECTORY_SEPARATOR !== '\\',
            $analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('C:\\proj\\app\\vendor\\a.php'))
        );
    }

    public function testShouldAnalyzeFileExcludesARelativeGlobOnPosixPaths(): void
    {
        // The control for the case above: this one already passed.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('/proj/app');
        $analyzer->setExcludePatterns(['vendor/*']);

        $this->assertFalse(
            $analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('/proj/app/vendor/a.php'))
        );
    }

    public function testShouldAnalyzeFileKeepsWindowsPathsOutsideAnExcludedGlob(): void
    {
        // Guards the other direction: normalising must not over-exclude.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('C:\\proj\\app');
        $analyzer->setExcludePatterns(['vendor/*']);

        $this->assertTrue(
            $analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('C:\\proj\\app\\src\\a.php'))
        );
    }

    public function testGetFilesToAnalyzeReturnsIterableOfFiles(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['src']); // Specific directory

        $files = $analyzer->getFilesToAnalyzePublic();

        $this->assertIsIterable($files);
        $fileArray = iterator_to_array($files);
        $this->assertNotEmpty($fileArray);
        $this->assertContainsOnlyInstancesOf(\SplFileInfo::class, $fileArray);
    }

    public function testGetFilesToAnalyzeWithNonExistentDirectory(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['non-existent-dir']);

        $files = iterator_to_array($analyzer->getFilesToAnalyzePublic());

        $this->assertIsArray($files);
        $this->assertEmpty($files);
    }

    public function testGetBasePathUsesExplicitlySetBasePath(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('/custom/base/path');

        $basePath = $analyzer->exposedGetBasePath();

        $this->assertEquals('/custom/base/path', $basePath);
    }

    public function testGetBasePathFallsBackToParentWhenNotSet(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        // Don't set basePath

        $basePath = $analyzer->exposedGetBasePath();

        // Should fall back to parent implementation (getcwd or base_path helper)
        $this->assertNotEmpty($basePath);
        $this->assertIsString($basePath);
    }

    public function testGetEnvironmentReadsFromEnvFileWhenBasePathSet(): void
    {
        // Create .env file
        $envFile = $this->testDir . '/.env';
        file_put_contents($envFile, "APP_ENV=local\nAPP_DEBUG=true");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $environment = $analyzer->exposedGetEnvironment();

        $this->assertEquals('local', $environment);
    }

    public function testGetEnvironmentFallsBackToParentWhenNoEnvFile(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        // No .env file exists

        $environment = $analyzer->exposedGetEnvironment();

        // Should fall back to parent implementation (production by default)
        $this->assertIsString($environment);
        $this->assertEquals('production', $environment);
    }

    public function testGetEnvironmentHandlesInvalidEnvFile(): void
    {
        // Create .env file without APP_ENV
        $envFile = $this->testDir . '/.env';
        file_put_contents($envFile, "APP_DEBUG=true\nOTHER_VAR=value");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $environment = $analyzer->exposedGetEnvironment();

        // Should fall back to parent when APP_ENV not found
        $this->assertIsString($environment);
    }

    public function testGetEnvironmentAppliesMappingFromEnvFile(): void
    {
        $envFile = $this->testDir . '/.env';
        file_put_contents($envFile, "APP_ENV=local-test\nAPP_DEBUG=true");

        config(['shieldci.environment_mapping' => ['local-test' => 'local']]);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $environment = $analyzer->exposedGetEnvironment();

        config(['shieldci.environment_mapping' => []]);

        $this->assertEquals('local', $environment);
    }

    public function testGetEnvironmentReadsHyphenatedEnvFromEnvFile(): void
    {
        $envFile = $this->testDir . '/.env';
        file_put_contents($envFile, "APP_ENV=local-test\nAPP_DEBUG=true");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $environment = $analyzer->exposedGetEnvironment();

        $this->assertEquals('local-test', $environment);
    }

    // =========================================================================
    // Reading .env under a throwing error handler - ShieldCI/analyzers-core#119
    //
    // analyze() calls shouldRun() before its try, so a warning getEnvironment()
    // raised while reading .env escaped analyze() as an exception wherever the
    // host's handler throws on warnings (whatever error_reporting() says).
    // =========================================================================

    /**
     * A base path outside open_basedir: even file_exists() on its .env warns.
     */
    public function testAnEnvGatedAnalyzerUnderABaseOutsideOpenBasedirStillAnswers(): void
    {
        $project = $this->unreadableProject();
        file_put_contents($project . '/.env', "APP_ENV=local\n");

        // Only the repository is allowed: the .env cannot be read, so the
        // analyzer falls back to production and runs.
        $answer = $this->analyzeUnderOpenBasedir($project, [], [], 'strict', ProductionOnlyFileAnalyzer::class);

        $this->assertSame('passed: Analysis completed', $answer['result'], $answer['output']);
    }

    public function testAnEnvGatedAnalyzerWithAnUnreadableEnvFileStillAnswers(): void
    {
        $envFile = $this->testDir . '/.env';
        file_put_contents($envFile, "APP_ENV=local\n");
        chmod($envFile, 0000);
        clearstatcache();

        try {
            if (function_exists('posix_geteuid') && posix_geteuid() === 0 || is_readable($envFile)) {
                $this->markTestSkipped('chmod 0000 does not make a file unreadable here (running as root?)');
            }

            $analyzer = new ProductionOnlyFileAnalyzer();
            $analyzer->setBasePath($this->testDir);

            $this->withThrowingErrorHandler(function () use ($analyzer): void {
                // Unreadable, so the production fallback: the analyzer runs.
                $this->assertSame(Status::Passed, $analyzer->analyze()->getStatus());
            });
        } finally {
            chmod($envFile, 0644);
        }
    }

    public function testAnEnvGatedAnalyzerRunsForAProductionEnvFileUnderAThrowingErrorHandler(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=production\n");

        $analyzer = new ProductionOnlyFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->withThrowingErrorHandler(function () use ($analyzer): void {
            $this->assertSame(Status::Passed, $analyzer->analyze()->getStatus());
        });
    }

    public function testAnEnvGatedAnalyzerSkipsForALocalEnvFileUnderAThrowingErrorHandler(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $analyzer = new ProductionOnlyFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->withThrowingErrorHandler(function () use ($analyzer): void {
            $this->assertSame(Status::Skipped, $analyzer->analyze()->getStatus());
        });
    }

    /**
     * A FIFO for .env: opening it for reading blocks until a writer appears,
     * so an unguarded read hangs analyze() for good and raises nothing.
     */
    public function testAnEnvGatedAnalyzerWithAFifoEnvFileStillAnswers(): void
    {
        if (! function_exists('posix_mkfifo')) {
            $this->markTestSkipped('needs posix_mkfifo()');
        }

        $this->assertTrue(posix_mkfifo($this->testDir . '/.env', 0644));

        $this->assertSame('passed: Analysis completed', $this->analyzeEnvGatedInSubprocess($this->testDir));
    }

    /**
     * A .env linked to an endless stream: an unbounded read exhausts
     * memory_limit, a fatal no handler can turn into a result.
     */
    public function testAnEnvGatedAnalyzerWithAnEndlessEnvFileStillAnswers(): void
    {
        if (! file_exists('/dev/zero')) {
            $this->markTestSkipped('needs /dev/zero');
        }

        symlink('/dev/zero', $this->testDir . '/.env');

        $this->assertSame('passed: Analysis completed', $this->analyzeEnvGatedInSubprocess($this->testDir));
    }

    /**
     * A huge regular .env is read only up to its first 64 KiB: an APP_ENV
     * beyond that goes unread, and the production fallback runs.
     */
    public function testAnEnvGatedAnalyzerReadsOnlyTheHeadOfAHugeEnvFile(): void
    {
        file_put_contents($this->testDir . '/.env', str_repeat("# padding\n", 7000) . "APP_ENV=local\n");

        $analyzer = new ProductionOnlyFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame(Status::Passed, $analyzer->analyze()->getStatus());

        // Within the limit, the same line still decides.
        file_put_contents($this->testDir . '/.env', str_repeat("# padding\n", 6000) . "APP_ENV=local\n");

        $this->assertSame(Status::Skipped, $analyzer->analyze()->getStatus());
    }

    /**
     * An APP_ENV line the 64 KiB limit cuts in two is not read as its first
     * bytes ('pr'): the partial line goes unread, and the parent's answer
     * stands.
     */
    public function testAnAppEnvLineCutByTheReadLimitIsNotReadTruncated(): void
    {
        $pad = str_repeat('#', 65536 - 10 - 1) . "\n";
        file_put_contents($this->testDir . '/.env', $pad . "APP_ENV=production\n");

        $analyzer = new ProductionOnlyFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('production', $analyzer->exposedGetEnvironment());
        $this->assertSame(Status::Passed, $analyzer->analyze()->getStatus());

        // No line end inside the limit at all: the one partial line goes unread.
        file_put_contents($this->testDir . '/.env', 'APP_ENV=local' . str_repeat('x', 70000) . "\n");

        $this->assertSame('production', $analyzer->exposedGetEnvironment());
    }

    /**
     * .env files whose APP_ENV line is complete and ends exactly at the
     * 64 KiB limit.
     *
     * @return array<string, array{string}>
     */
    public static function appEnvLinesEndingAtTheReadLimit(): array
    {
        return [
            // 65536 bytes in all, with no line end after the last line.
            'last line, no trailing newline' => [str_repeat('#', 65536 - 13 - 1) . "\n" . 'APP_ENV=local'],
            // The limit falls between the "\r" and the "\n" of a CRLF.
            'CRLF split by the limit' => [str_repeat('#', 65536 - 14 - 1) . "\n" . "APP_ENV=local\r\n"],
            // The value ends exactly at the limit and the byte past it is the "\r" of a CRLF.
            'CRLF just past the limit' => [str_repeat('#', 65536 - 13 - 2) . "\r\n" . "APP_ENV=local\r\nAPP_DEBUG=true\r\n"],
        ];
    }

    /**
     * A line that ends exactly at the limit is whole, not cut, and is read.
     */
    #[DataProvider('appEnvLinesEndingAtTheReadLimit')]
    public function testAnAppEnvLineEndingAtTheReadLimitIsStillRead(string $env): void
    {
        file_put_contents($this->testDir . '/.env', $env);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    /**
     * The whitespace around '=' used to cross a line end, so an empty
     * APP_ENV read the next line as its value.
     */
    public function testGetEnvironmentEmptyAppEnvDoesNotReadTheNextLine(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_NAME=Laravel\nAPP_ENV=\nAPP_KEY=base64:dummy\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $environment = $analyzer->exposedGetEnvironment();

        $this->assertStringNotContainsString('APP_KEY', $environment);
        $this->assertSame('production', $environment);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function appEnvSpellingsOfLocal(): array
    {
        return [
            'spaces after =' => ["APP_ENV=  local\n"],
            'spaces around =' => ["APP_ENV = local\n"],
            'CRLF line end' => ["APP_NAME=Laravel\r\nAPP_ENV=local\r\nAPP_DEBUG=true\r\n"],
        ];
    }

    #[DataProvider('appEnvSpellingsOfLocal')]
    public function testGetEnvironmentReadsAppEnvAcrossWhitespaceSpellings(string $env): void
    {
        file_put_contents($this->testDir . '/.env', $env);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    // =========================================================================
    // Reading APP_ENV the way phpdotenv does - ShieldCI/analyzers-core#174
    //
    // A single regex over the file read APP_ENV differently from the loader
    // Laravel boots with. Every expectation below is what phpdotenv 5.7
    // (immutable repository, safeLoad) gives the same file; 'production' is
    // the parent's default, so it means "no APP_ENV read from the file".
    // =========================================================================

    /**
     * @return array<string, array{string, string}>
     */
    public static function dotenvFilesAndTheirAppEnv(): array
    {
        $bs = chr(92);
        $ff = chr(12);
        $vt = chr(11);
        $nul = chr(0);

        return [
            // Controls.
            'plain' => ["APP_ENV=local\n", 'local'],
            'single-quoted' => ["APP_ENV='local'\n", 'local'],
            'spaces around =' => ["APP_ENV = local\n", 'local'],
            'CRLF with quoted values' => ["APP_NAME=\"My App\"\r\nAPP_ENV=\"local\"\r\nAPP_DEBUG=true\r\n", 'local'],
            'commented-out line' => ["#APP_ENV=local\nAPP_ENV=staging\n", 'staging'],
            'empty value' => ["APP_ENV=\n", 'production'],
            'empty quoted value' => ["APP_ENV=\"\"\n", 'production'],
            'multi-line value before APP_ENV' => ["KEY=\"a\nb\"\nAPP_ENV=staging\n", 'staging'],
            'undefined variable stays literal' => ["APP_ENV=\${SHIELDCI_174_UNDEFINED}\n", '${SHIELDCI_174_UNDEFINED}'],
            'a bare dollar stays literal' => ["APP_ENV=lo\$cal\$\n", 'lo$cal$'],
            'an empty name stays literal' => ["APP_ENV=\${}x\n", '${}x'],
            'default syntax is not supported' => ["SHIELDCI_174_STAGE=local\nAPP_ENV=\${SHIELDCI_174_STAGE:-x}\n", '${SHIELDCI_174_STAGE:-x}'],

            // The rows of #174.
            'export prefix' => ["export APP_ENV=local\n", 'local'],
            'indented' => ["  APP_ENV=local\n", 'local'],
            'last definition wins' => ["APP_ENV=local\nAPP_ENV=production\n", 'production'],
            'double-quoted with a space' => ["APP_ENV=\"local test\"\n", 'local test'],
            'interpolated' => ["SHIELDCI_174_STAGE=local\nAPP_ENV=\${SHIELDCI_174_STAGE}\n", 'local'],
            'UTF-8 BOM' => ["\xEF\xBB\xBFAPP_ENV=local\n", 'local'],
            'CR-only line ends' => ["APP_DEBUG=true\rAPP_ENV=local\r", 'local'],

            // Comments.
            'comment after a space' => ["APP_ENV=local # comment\n", 'local'],
            'comment with no space' => ["APP_ENV=local#x\n", 'local'],
            'comment after a double-quoted value' => ["APP_ENV=\"local\" # c\n", 'local'],
            'hash inside quotes is no comment' => ["APP_ENV=\"local#x\"\n", 'local#x'],

            // Quotes and escapes.
            'single quotes do not interpolate' => ["SHIELDCI_174_STAGE=local\nAPP_ENV='\${SHIELDCI_174_STAGE}'\n", '${SHIELDCI_174_STAGE}'],
            'single quotes keep backslashes' => ["APP_ENV='lo{$bs}ncal'\n", "lo{$bs}ncal"],
            'double-quoted escapes' => ["APP_ENV=\"lo{$bs}\"c{$bs}{$bs}al{$bs}t\"\n", "lo\"c{$bs}al\t"],
            'escaped dollar does not interpolate' => ["SHIELDCI_174_STAGE=local\nAPP_ENV=\"{$bs}\${SHIELDCI_174_STAGE}\"\n", '${SHIELDCI_174_STAGE}'],
            'quoted name' => ["\"APP_ENV\"=local\n", 'local'],

            // Interpolation.
            'interpolated inside double quotes' => ["SHIELDCI_174_STAGE=local\nAPP_ENV=\"\${SHIELDCI_174_STAGE}-2\"\n", 'local-2'],
            'only earlier definitions interpolate' => ["APP_ENV=\${SHIELDCI_174_STAGE}\nSHIELDCI_174_STAGE=local\n", '${SHIELDCI_174_STAGE}'],
            'a later redefinition does not reach back' => ["SHIELDCI_174_STAGE=staging\nAPP_ENV=\${SHIELDCI_174_STAGE}\nSHIELDCI_174_STAGE=local\n", 'staging'],
            'a cleared variable stays literal' => ["SHIELDCI_174_STAGE=local\nSHIELDCI_174_STAGE\nAPP_ENV=\${SHIELDCI_174_STAGE}\n", '${SHIELDCI_174_STAGE}'],
            'APP_ENV interpolates its own earlier value' => ["APP_ENV=local\nAPP_ENV=\${APP_ENV}-2\n", 'local-2'],

            // Multi-line double-quoted values.
            'APP_ENV inside a multi-line value is no line' => ["KEY=\"a\nAPP_ENV=local\n\"\n", 'production'],
            'APP_ENV inside a multi-line value with escaped quotes' => ["KEY=\"a{$bs}\"\nAPP_ENV=local\nb\"\nAPP_ENV=staging\n", 'staging'],
            'a lone quote closes a multi-line value' => ["KEY=\"a\nAPP_ENV=local\n\"\nAPP_ENV=staging\n", 'staging'],
            'a multi-line value never closed' => ["KEY=\"a\nAPP_ENV=local\n", 'production'],
            'a hash before =" starts no multi-line value' => ["# KEY=\"a\nAPP_ENV=local\n", 'local'],
            'APP_ENV itself multi-line' => ["APP_ENV=\"lo\ncal\"\n", "lo\ncal"],

            // Entries phpdotenv rejects contribute no value (#174).
            'unquoted value with whitespace' => ["APP_ENV=local test\n", 'production'],
            'unquoted value with whitespace after a good one' => ["APP_ENV=staging\nAPP_ENV=local test\n", 'staging'],
            'text after a closing quote' => ["APP_ENV=\"local\"x\n", 'production'],
            'unknown escape' => ["APP_ENV=\"lo{$bs}qcal\"\n", 'production'],
            'unterminated single quote' => ["APP_ENV='local\n", 'production'],
            // A space after '=' starts no multi-line value, so the quote stays open.
            'unterminated double quote' => ["APP_ENV= \"local\n", 'production'],
            'unterminated escape' => ["APP_ENV= \"local{$bs}\n", 'production'],
            'invalid name' => ["APP-ENV=local\nAPP_ENV=staging\n", 'staging'],
            'equals with no name' => ["=local\nAPP_ENV=staging\n", 'staging'],
            'bare APP_ENV clears it' => ["APP_ENV=local\nAPP_ENV\n", 'production'],
            'indented bare name is invalid' => ["APP_ENV=local\n  APP_ENV\n", 'local'],

            // trim() leaves "\f" on a value, and phpdotenv takes a leading
            // run of whitespace as part of it; "\v" and "\0" are trimmed.
            'form feed before the value' => ['APP_ENV=' . $ff . "local\n", $ff . 'local'],
            'form feed alone' => ['APP_ENV=' . $ff . "\n", $ff],
            'form feed before a quote' => ['APP_ENV=' . $ff . "\"local\"\n", $ff . '"local"'],
            'form feed and spaces before the value' => ['APP_ENV=' . $ff . " \tlocal\n", $ff . " \tlocal"],
            'form feed after the value' => ["APP_ENV=local{$ff}\n", 'local'],
            'form feed then a comment' => ['APP_ENV=' . $ff . "# c\n", $ff],
            'vertical tab around the value' => ["APP_ENV={$vt}local{$vt}\n", 'local'],
            'NUL around the value' => ["APP_ENV={$nul}local{$nul}\n", 'local'],
            'NUL inside the value' => ["APP_ENV=lo{$nul}cal\n", "lo{$nul}cal"],

            // The host's env() post-processing: one more pair of matching
            // outer quotes is stripped, and keywords (any case) give no
            // usable string, so the parent's answer stands.
            'single quotes inside double quotes' => ["APP_ENV=\"'local'\"\n", 'local'],
            'double quotes inside single quotes' => ["APP_ENV='\"local\"'\n", 'local'],
            'only one extra pair is stripped' => ["APP_ENV=\"'\\\"local\\\"'\"\n", '"local"'],
            'mismatched extra quotes are kept' => ["APP_ENV=\"'local\\\"\"\n", "'local\""],
            'an extra quote pair around a CR is stripped' => ["APP_ENV=\"'lo{$bs}rcal'\"\n", "lo\rcal"],
            'an extra quote pair around a line end is kept' => ["APP_ENV=\"'lo{$bs}ncal'\"\n", "'lo\ncal'"],
            'an extra pair around nothing' => ["APP_ENV=\"''\"\n", 'production'],
            'null' => ["APP_ENV=local\nAPP_ENV=null\n", 'production'],
            '(null)' => ["APP_ENV=(null)\n", 'production'],
            'NULL' => ["APP_ENV=NULL\n", 'production'],
            'empty' => ["APP_ENV=empty\n", 'production'],
            '(empty)' => ["APP_ENV=(empty)\n", 'production'],
            'true' => ["APP_ENV=true\n", 'production'],
            '(True)' => ["APP_ENV=(True)\n", 'production'],
            'false' => ["APP_ENV=false\n", 'production'],
            '(false)' => ["APP_ENV=(false)\n", 'production'],
            'a keyword inside a word' => ["APP_ENV=nullable\n", 'nullable'],
            'a quoted keyword is still a keyword' => ["APP_ENV=\"null\"\n", 'production'],
            'a keyword inside an extra quote pair is not' => ["APP_ENV=\"'null'\"\n", 'null'],
        ];
    }

    #[DataProvider('dotenvFilesAndTheirAppEnv')]
    public function testGetEnvironmentReadsAppEnvAsPhpdotenvDoes(string $env, string $expected): void
    {
        file_put_contents($this->testDir . '/.env', $env);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame($expected, $analyzer->exposedGetEnvironment());
    }

    public function testGetEnvironmentAppliesMappingToAnAppEnvTheOldRegexMissed(): void
    {
        file_put_contents($this->testDir . '/.env', "export APP_ENV=local-test\n");

        config(['shieldci.environment_mapping' => ['local-test' => 'local']]);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($this->testDir);

            $this->assertSame('local', $analyzer->exposedGetEnvironment());
        } finally {
            $GLOBALS['__shieldci_test_config'] = [];
        }
    }

    /**
     * phpdotenv's repository is immutable: a variable already in the process
     * environment beats the file's own definition of it, so ${VAR} reads the
     * process value - from $_SERVER, $_ENV or getenv(), in that order.
     */
    public function testGetEnvironmentInterpolatesFromTheProcessEnvironmentFirst(): void
    {
        file_put_contents($this->testDir . '/.env', "SHIELDCI_174_STAGE=local\nAPP_ENV=env-\${SHIELDCI_174_STAGE}\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        try {
            $_SERVER['SHIELDCI_174_STAGE'] = 'from-server';
            $_ENV['SHIELDCI_174_STAGE'] = 'from-env';
            putenv('SHIELDCI_174_STAGE=from-getenv');
            $this->assertSame('env-from-server', $analyzer->exposedGetEnvironment());

            unset($_SERVER['SHIELDCI_174_STAGE']);
            $this->assertSame('env-from-env', $analyzer->exposedGetEnvironment());

            unset($_ENV['SHIELDCI_174_STAGE']);
            $this->assertSame('env-from-getenv', $analyzer->exposedGetEnvironment());

            // A scalar that is no string is read as phpdotenv reads it. Prefixed,
            // since a bare 'true' or 'false' is no environment name to env().
            $_SERVER['SHIELDCI_174_STAGE'] = true;
            $this->assertSame('env-true', $analyzer->exposedGetEnvironment());

            $_SERVER['SHIELDCI_174_STAGE'] = false;
            $this->assertSame('env-false', $analyzer->exposedGetEnvironment());

            $_SERVER['SHIELDCI_174_STAGE'] = 7;
            $this->assertSame('env-7', $analyzer->exposedGetEnvironment());

            // A non-scalar is skipped for the next source.
            $_SERVER['SHIELDCI_174_STAGE'] = ['not', 'scalar'];
            $this->assertSame('env-from-getenv', $analyzer->exposedGetEnvironment());
        } finally {
            unset($_SERVER['SHIELDCI_174_STAGE'], $_ENV['SHIELDCI_174_STAGE']);
            putenv('SHIELDCI_174_STAGE');
        }

        // With the process environment clear, the file's own value.
        $this->assertSame('env-local', $analyzer->exposedGetEnvironment());
    }

    // =========================================================================
    // Which source decides APP_ENV - #174
    //
    // The host's config('app.env') first, then the process environment
    // ($_SERVER, $_ENV, getenv(), as Laravel's adapters read it), then the
    // base path's .env, then 'production'. A leftover .env used to beat a
    // config or process environment of production whenever a base path was
    // set, which the laravel host always does.
    // =========================================================================

    public function testConfigAppEnvBeatsTheEnvFile(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        config(['app.env' => 'production']);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('production', $analyzer->exposedGetEnvironment());
    }

    public function testAnInjectedConfigRepositoryAppEnvBeatsTheEnvFile(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $analyzer = new ConfigRepositoryFileAnalyzer(new FileAnalyzerConfigRepository(['app.env' => 'production']));
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('production', $analyzer->exposedGetEnvironment());
    }

    /**
     * An injected repository stands in for config(), as it does for
     * AbstractAnalyzer::getEnvironment().
     */
    public function testAnInjectedConfigRepositoryIsReadInsteadOfConfig(): void
    {
        config(['app.env' => 'local']);

        $analyzer = new ConfigRepositoryFileAnalyzer(new FileAnalyzerConfigRepository(['app.env' => 'staging']));
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function processEnvironmentSources(): array
    {
        return [
            '$_SERVER' => ['server'],
            '$_ENV' => ['env'],
            'getenv()' => ['getenv'],
        ];
    }

    #[DataProvider('processEnvironmentSources')]
    public function testAProcessAppEnvBeatsTheEnvFile(string $source): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->setProcessAppEnv($source, 'staging');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    #[DataProvider('processEnvironmentSources')]
    public function testAProcessAppEnvDecidesWithNoEnvFile(string $source): void
    {
        $this->setProcessAppEnv($source, 'staging');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    public function testTheProcessEnvironmentIsReadServerThenEnvThenGetenv(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->setProcessAppEnv('server', 'from-server');
        $this->setProcessAppEnv('env', 'from-env');
        $this->setProcessAppEnv('getenv', 'from-getenv');
        $this->assertSame('from-server', $analyzer->exposedGetEnvironment());

        unset($_SERVER['APP_ENV']);
        $this->assertSame('from-env', $analyzer->exposedGetEnvironment());

        unset($_ENV['APP_ENV']);
        $this->assertSame('from-getenv', $analyzer->exposedGetEnvironment());

        // A non-scalar is skipped for the next source.
        $_SERVER['APP_ENV'] = ['not', 'scalar'];
        $this->assertSame('from-getenv', $analyzer->exposedGetEnvironment());
    }

    #[DataProvider('processEnvironmentSources')]
    public function testConfigAppEnvBeatsTheProcessEnvironment(string $source): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->setProcessAppEnv($source, 'staging');
        config(['app.env' => 'production']);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $this->assertSame('production', $analyzer->exposedGetEnvironment());

        $injected = new ConfigRepositoryFileAnalyzer(new FileAnalyzerConfigRepository(['app.env' => 'testing']));
        $injected->setBasePath($this->testDir);
        $this->assertSame('testing', $injected->exposedGetEnvironment());
    }

    public function testTheEnvFileDecidesWhenNeitherConfigNorTheProcessEnvironmentDoes(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $this->assertSame('local', $analyzer->exposedGetEnvironment());

        $injected = new ConfigRepositoryFileAnalyzer(new FileAnalyzerConfigRepository([]));
        $injected->setBasePath($this->testDir);
        $this->assertSame('local', $injected->exposedGetEnvironment());
    }

    /**
     * A config value that is no non-empty string is no answer: unset is told
     * apart from production, so the next source decides.
     *
     * @return array<string, array{mixed}>
     */
    public static function configValuesThatAreNoAnswer(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'false' => [false],
            'true' => [true],
            'an int' => [1],
            'an array' => [['production']],
        ];
    }

    #[DataProvider('configValuesThatAreNoAnswer')]
    public function testAConfigValueThatIsNoAnswerFallsThroughToTheProcessEnvironment(mixed $value): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->setProcessAppEnv('server', 'staging');
        config(['app.env' => $value]);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $this->assertSame('staging', $analyzer->exposedGetEnvironment());

        $injected = new ConfigRepositoryFileAnalyzer(new FileAnalyzerConfigRepository(['app.env' => $value]));
        $injected->setBasePath($this->testDir);
        $this->assertSame('staging', $injected->exposedGetEnvironment());
    }

    #[DataProvider('configValuesThatAreNoAnswer')]
    public function testAConfigValueThatIsNoAnswerFallsThroughToTheEnvFile(mixed $value): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        config(['app.env' => $value]);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    /**
     * A repository that cannot be asked is no answer either.
     */
    public function testARepositoryThatCannotBeAskedFallsThroughToTheEnvFile(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $noGet = new ConfigRepositoryFileAnalyzer(new \stdClass());
        $noGet->setBasePath($this->testDir);
        $this->assertSame('local', $noGet->exposedGetEnvironment());

        $privateGet = new ConfigRepositoryFileAnalyzer(new FileAnalyzerPrivateGetConfigRepository());
        $privateGet->setBasePath($this->testDir);
        $this->assertSame('local', $privateGet->exposedGetEnvironment());
    }

    /**
     * A process APP_ENV that phpdotenv's readers call defined keeps the
     * file's from being applied, as its immutable writer does, even when
     * env() then turns it into true, false, null or ''. That is no
     * environment name, so the environment is production, not the file's.
     *
     * @return array<string, array{string, string}>
     */
    public static function processValuesThatAreNoAnswer(): array
    {
        $cases = [];

        foreach (['server', 'env', 'getenv'] as $source) {
            foreach (['', 'null', '(null)', 'empty', 'true', 'FALSE', '""', "''"] as $value) {
                $cases["{$source} '{$value}'"] = [$source, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('processValuesThatAreNoAnswer')]
    public function testADefinedProcessValueThatIsNoAnswerKeepsTheEnvFileOut(string $source, string $value): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->setProcessAppEnv($source, $value);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('production', $analyzer->exposedGetEnvironment());
    }

    /**
     * ServerConstAdapter and EnvConstAdapter read a bool as 'true' or
     * 'false': defined, and no environment name.
     */
    public function testABooleanServerAppEnvKeepsTheEnvFileOut(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $_SERVER['APP_ENV'] = true;
        $this->assertSame('production', $analyzer->exposedGetEnvironment());

        $_SERVER['APP_ENV'] = false;
        $this->assertSame('production', $analyzer->exposedGetEnvironment());
    }

    /**
     * phpdotenv's MultiReader stops at the first source that defines
     * APP_ENV, even an empty one: a later source's value is never read.
     */
    public function testTheFirstProcessSourceThatDefinesAppEnvDecides(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $_SERVER['APP_ENV'] = '';
        $_ENV['APP_ENV'] = 'staging';
        $this->assertSame('production', $analyzer->exposedGetEnvironment());

        unset($_SERVER['APP_ENV']);
        $_ENV['APP_ENV'] = 'null';
        putenv('APP_ENV=staging');
        $this->assertSame('production', $analyzer->exposedGetEnvironment());
    }

    /**
     * What phpdotenv's readers skip defines nothing: a null or non-scalar
     * $_SERVER or $_ENV value (isset() and is_scalar() fail), and a
     * getenv() with no such variable. The next source, then the file,
     * decides.
     */
    public function testAProcessValueThePhpdotenvReadersSkipDefinesNothing(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $_SERVER['APP_ENV'] = null;
        $_ENV['APP_ENV'] = ['not', 'scalar'];
        $this->assertSame('local', $analyzer->exposedGetEnvironment());

        putenv('APP_ENV=staging');
        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    public function testAQuotedProcessAppEnvLosesItsQuotes(): void
    {
        $this->setProcessAppEnv('server', '"staging"');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    public function testMappingAppliesToTheConfigAnswer(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        config(['app.env' => 'production-us', 'shieldci.environment_mapping' => ['production-us' => 'production']]);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $this->assertSame('production', $analyzer->exposedGetEnvironment());

        $injected = new ConfigRepositoryFileAnalyzer(new FileAnalyzerConfigRepository(['app.env' => 'production-us']));
        $injected->setBasePath($this->testDir);
        $this->assertSame('production', $injected->exposedGetEnvironment());
    }

    #[DataProvider('processEnvironmentSources')]
    public function testMappingAppliesToTheProcessAnswer(string $source): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->setProcessAppEnv($source, 'staging-preview');
        config(['shieldci.environment_mapping' => ['staging-preview' => 'staging']]);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    public function testMappingAppliesToTheEnvFileAnswer(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local-test\n");
        config(['shieldci.environment_mapping' => ['local-test' => 'local']]);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    public function testMappingAppliesToTheProductionDefault(): void
    {
        config(['shieldci.environment_mapping' => ['production' => 'staging']]);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    /**
     * With no base path there is no .env to read, but the order is
     * otherwise the same: config, then the process environment, then
     * production.
     */
    #[DataProvider('processEnvironmentSources')]
    public function testWithNoBasePathTheProcessEnvironmentStillDecides(string $source): void
    {
        $this->setProcessAppEnv($source, 'staging');

        $this->assertSame('staging', (new ConcreteFileAnalyzer())->exposedGetEnvironment());
    }

    public function testWithNoBasePathConfigBeatsTheProcessEnvironment(): void
    {
        $this->setProcessAppEnv('server', 'staging');
        config(['app.env' => 'local']);

        $this->assertSame('local', (new ConcreteFileAnalyzer())->exposedGetEnvironment());
    }

    public function testWithNoBasePathAndNoAnswerTheEnvironmentIsProduction(): void
    {
        $this->assertSame('production', (new ConcreteFileAnalyzer())->exposedGetEnvironment());
    }

    /**
     * The analyzer the bug reached: production-only, under a host whose
     * config says production, with a leftover local .env. It used to skip.
     */
    public function testAProductionOnlyAnalyzerRunsUnderProductionConfigDespiteALocalEnvFile(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        config(['app.env' => 'production']);

        $analyzer = new ProductionOnlyFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame(Status::Passed, $analyzer->analyze()->getStatus());
    }

    /**
     * A process APP_ENV keeps the file's from being applied at all, so the
     * file's ${APP_ENV} is never expanded from it either. With none, the
     * file is read and its ${APP_ENV} reads its own earlier value.
     */
    public function testAProcessAppEnvOverridesTheFile(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\nAPP_ENV=\${APP_ENV}-2\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $_SERVER['APP_ENV'] = 'staging';
        putenv('APP_ENV=staging');
        $this->assertSame('staging', $analyzer->exposedGetEnvironment());

        $_SERVER['APP_ENV'] = 'null';
        putenv('APP_ENV=null');
        $this->assertSame('production', $analyzer->exposedGetEnvironment());

        $this->clearProcessAppEnv();
        $this->assertSame('local-2', $analyzer->exposedGetEnvironment());
    }

    public function testAProcessNullAppEnvIsNotExpandedIntoTheFilesAppEnv(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=\${APP_ENV}\n");
        $this->setProcessAppEnv('server', 'null');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('production', $analyzer->exposedGetEnvironment());
    }

    /**
     * A repository whose get() throws is no answer, not an exception out of
     * analyze(): shouldRun() reads the environment before analyze()'s try.
     */
    public function testAThrowingConfigRepositoryIsNoAnswer(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=production\n");

        $analyzer = new ConfigRepositoryProductionOnlyFileAnalyzer(new ThrowingFileAnalyzerConfigRepository());
        $analyzer->setBasePath($this->testDir);
        $this->assertSame(Status::Passed, $analyzer->analyze()->getStatus());

        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    /**
     * A repository whose get() takes only a string default is asked as
     * before, and an unset app.env is still told apart from production.
     */
    public function testARepositoryWithAStringTypedDefaultIsAsked(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $unset = new ConfigRepositoryProductionOnlyFileAnalyzer(new StringDefaultFileAnalyzerConfigRepository([]));
        $unset->setBasePath($this->testDir);
        $this->assertSame('local', $unset->exposedGetEnvironment());

        $set = new ConfigRepositoryProductionOnlyFileAnalyzer(new StringDefaultFileAnalyzerConfigRepository(['app.env' => 'production']));
        $set->setBasePath($this->testDir);
        $this->assertSame('production', $set->exposedGetEnvironment());
        $this->assertSame(Status::Passed, $set->analyze()->getStatus());
    }

    /**
     * A repository that hands back its default transformed. The marker
     * asked as the default is still read as unset (#174).
     *
     * @return array<string, array{string}>
     */
    public static function defaultTransformingRepositories(): array
    {
        return [
            'strtoupper' => ['upper'],
            'trim' => ['trim'],
            'suffixed' => ['suffix'],
        ];
    }

    #[DataProvider('defaultTransformingRepositories')]
    public function testARepositoryThatTransformsItsDefaultIsReadAsUnset(string $mode): void
    {
        $analyzer = new ConfigRepositoryFileAnalyzer(new DefaultTransformingConfigRepository($mode));
        $analyzer->setBasePath($this->testDir);
        $this->assertSame('production', $analyzer->exposedGetEnvironment());

        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->assertSame('local', $analyzer->exposedGetEnvironment());

        $this->setProcessAppEnv('server', 'staging');
        $this->assertSame('staging', $analyzer->exposedGetEnvironment());
    }

    /**
     * A repository with has(), as Laravel's has, is asked whether app.env is
     * set: has() false is unset, has() true reads get() (#174).
     */
    public function testARepositoryWithHasIsAskedWhetherAppEnvIsSet(): void
    {
        $unset = new ConfigRepositoryFileAnalyzer(new HasCapableConfigRepository([]));
        $unset->setBasePath($this->testDir);
        $this->assertSame('production', $unset->exposedGetEnvironment());

        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");
        $this->assertSame('local', $unset->exposedGetEnvironment());

        $this->setProcessAppEnv('server', 'staging');
        $this->assertSame('staging', $unset->exposedGetEnvironment());

        $set = new ConfigRepositoryFileAnalyzer(new HasCapableConfigRepository(['app.env' => 'testing']));
        $set->setBasePath($this->testDir);
        $this->assertSame('testing', $set->exposedGetEnvironment());
    }

    /**
     * has() true but get() answering no non-empty string, or has() that
     * throws, is no answer.
     */
    public function testARepositoryWithHasThatGivesNoNameIsNoAnswer(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\n");

        $empty = new ConfigRepositoryFileAnalyzer(new HasCapableConfigRepository(['app.env' => '']));
        $empty->setBasePath($this->testDir);
        $this->assertSame('local', $empty->exposedGetEnvironment());

        $throwing = new ConfigRepositoryProductionOnlyFileAnalyzer(new ThrowingHasConfigRepository());
        $throwing->setBasePath($this->testDir);
        $this->assertSame('local', $throwing->exposedGetEnvironment());
    }

    /**
     * Set APP_ENV in one source of the process environment: 'server'
     * ($_SERVER), 'env' ($_ENV) or 'getenv' (putenv()).
     */
    private function setProcessAppEnv(string $source, string $value): void
    {
        if ($source === 'server') {
            $_SERVER['APP_ENV'] = $value;
        } elseif ($source === 'env') {
            $_ENV['APP_ENV'] = $value;
        } else {
            $this->assertSame('getenv', $source);
            putenv('APP_ENV=' . $value);
        }
    }

    /**
     * The entry that would pass the expansion budget is the only one
     * skipped: it spends none of it, so later references still expand.
     */
    public function testABudgetOverrunSkipsOnlyThatEntry(): void
    {
        file_put_contents($this->testDir . '/.env', 'BIG_R174=' . str_repeat('a', 40000) . "\nX_R174=\${BIG_R174}\${BIG_R174}\nS_R174=local\nAPP_ENV=\${S_R174}\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    /**
     * A chain whose every link doubles the one before stops expanding at
     * the budget, and a short reference after it still expands.
     */
    public function testADoublingChainLeavesLaterReferencesExpanding(): void
    {
        $env = "A0_R174=xxxxxxxx\n";

        for ($i = 1; $i <= 19; ++$i) {
            $env .= "A{$i}_R174=\${A" . ($i - 1) . '_R174}${A' . ($i - 1) . "_R174}\n";
        }

        file_put_contents($this->testDir . '/.env', $env . "S_R174=local\nAPP_ENV=\${S_R174}\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    /**
     * phpdotenv splits a value on PCRE's \s, which by default matches the
     * ASCII whitespace bytes only. ctype_space() follows LC_CTYPE, and under
     * a UTF-8 locale takes 0xA0 for a space - the second byte of 'Р' (D0 A0)
     * and of many other characters - which ended an unquoted value there.
     */
    public function testAUtf8CharacterHoldingAnA0ByteDoesNotEndAValue(): void
    {
        $previous = setlocale(LC_CTYPE, '0');
        $locale = setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', 'UTF-8');

        try {
            if ($locale === false || ! ctype_space(chr(0xA0))) {
                $this->markTestSkipped('no locale here makes ctype_space() take 0xA0 for a space');
            }

            file_put_contents($this->testDir . '/.env', "APP_ENV=local\nAPP_ENV=\xD0\xA0rod\nAPP_DEBUG=\xC3\xA0 # c\n");

            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($this->testDir);

            $this->assertSame("\xD0\xA0rod", $analyzer->exposedGetEnvironment());
        } finally {
            setlocale(LC_CTYPE, $previous === false ? 'C' : $previous);
        }
    }

    /**
     * ${VAR} expansion is bounded: values that double through a chain of
     * references would otherwise grow without limit. Past ENV_FILE_READ_LIMIT
     * bytes of substituted text, an entry that needs more goes unread.
     */
    public function testInterpolationThatOutgrowsTheBudgetIsNotRead(): void
    {
        $env = 'SHIELDCI_174_A=' . str_repeat('x', 1000) . "\n"
            . 'SHIELDCI_174_B=' . str_repeat('${SHIELDCI_174_A}', 70) . "\n"
            . "APP_ENV=\${SHIELDCI_174_B}\n";
        file_put_contents($this->testDir . '/.env', $env);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('${SHIELDCI_174_B}', $analyzer->exposedGetEnvironment());
    }

    /**
     * Pathological 64 KiB lines are read in linear time: no backtracking
     * regex, no quadratic re-scan of quotes, '$' or '='.
     *
     * @return array<string, array{string}>
     */
    public static function pathologicalDotenvFiles(): array
    {
        $bs = chr(92);

        return [
            'dollars and braces' => ['APP_ENV=' . str_repeat('${A', 21000) . "\n"],
            'escaped quotes' => ['APP_ENV="' . str_repeat($bs . '"', 32000) . "\n"],
            'equals and quotes' => [str_repeat('="', 32000) . "\n"],
            'an open multi-line value per line' => [str_repeat("K=\"a\n", 13000)],
            'quotes and spaces' => ['APP_ENV=' . str_repeat('" ', 32000) . "\n"],
        ];
    }

    #[DataProvider('pathologicalDotenvFiles')]
    public function testPathologicalDotenvFilesAreReadInLinearTime(string $env): void
    {
        file_put_contents($this->testDir . '/.env', $env);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertIsString($analyzer->exposedGetEnvironment());
    }

    /**
     * A CR-only file over the read limit is cut at its last CR, not emptied
     * for want of an LF.
     */
    public function testACrOnlyEnvFileOverTheReadLimitKeepsItsWholeLines(): void
    {
        file_put_contents($this->testDir . '/.env', "APP_ENV=local\r" . str_repeat("# padding\r", 7000));

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->assertSame('local', $analyzer->exposedGetEnvironment());
    }

    /**
     * A directory named .env exists but is no file: reading it raises an
     * E_NOTICE, which a throwing handler would turn into an exception.
     */
    public function testAnEnvGatedAnalyzerWithADirectoryEnvStillAnswers(): void
    {
        mkdir($this->testDir . '/.env');

        $analyzer = new ProductionOnlyFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $this->withThrowingErrorHandler(function () use ($analyzer): void {
            $this->assertSame(Status::Passed, $analyzer->analyze()->getStatus());
        });
    }

    /**
     * Run ProductionOnlyFileAnalyzer's analyze() over $base in a php
     * subprocess under a handler that throws for every warning, with
     * memory_limit at 64M, and answer '<status>: <message>'. A subprocess
     * so that a read that hangs or exhausts memory fails this test instead
     * of taking the suite with it: the child is killed at a deadline.
     */
    private function analyzeEnvGatedInSubprocess(string $base): string
    {
        $repo = dirname(__DIR__, 3);

        $script = <<<'PHP'
            [, $repo, $base] = $argv;
            require $repo . '/vendor/autoload.php';
            require $repo . '/tests/Unit/Abstracts/AbstractFileAnalyzerTest.php';

            error_reporting(E_ALL);
            set_error_handler(static function (int $severity, string $message): bool {
                throw new ErrorException($message, 0, $severity);
            });

            $analyzer = new ShieldCI\AnalyzersCore\Tests\Unit\Abstracts\ProductionOnlyFileAnalyzer();
            $analyzer->setBasePath($base);
            $result = $analyzer->analyze();
            echo "\nRESULT> ", $result->getStatus()->value, ': ', $result->getMessage(), "\n";
            PHP;

        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', '-d', 'display_startup_errors=0', '-d', 'xdebug.mode=off', '-r', $script, $repo, $base],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + self::SUBPROCESS_DEADLINE_SECONDS;
        $output = '';

        while (proc_get_status($process)['running']) {
            $output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                $this->fail('analyze() did not return within ' . self::SUBPROCESS_DEADLINE_SECONDS . "s:\n" . $output);
            }

            usleep(50_000);
        }

        $output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);

        $lines = array_values(preg_grep('/^RESULT> /', explode("\n", $output)) ?: []);
        $this->assertCount(1, $lines, $output);

        return substr($lines[0], strlen('RESULT> '));
    }

    public function testGetFilesToAnalyzeHandlesSingleFilePath(): void
    {
        $singleFile = $this->testDir . '/src/File1.php';

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['src/File1.php']);

        $files = iterator_to_array($analyzer->getFilesToAnalyzePublic());

        $this->assertCount(1, $files);
        $this->assertEquals($singleFile, $files[0]->getPathname());
    }

    public function testMatchesPatternEscapesRegexCharacters(): void
    {
        $analyzer = new ConcreteFileAnalyzer();

        // Test that regex special chars in pattern are escaped
        $this->assertTrue($analyzer->matchesPatternPublic('/path/[test].php', '/path/[test].php'));
        $this->assertFalse($analyzer->matchesPatternPublic('/path/test.php', '/path/[test].php'));
    }

    public function testShouldAnalyzeFileReturnsTrueWhenNoExcludePatterns(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        // No exclude patterns set
        $file = new \SplFileInfo($this->testDir . '/src/File1.php');

        $result = $analyzer->shouldAnalyzeFilePublic($file);

        $this->assertTrue($result);
    }

    public function testSetExcludePatternsPreCompilesRegexPatterns(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setExcludePatterns(['*/vendor/*', '*/tests/*']);

        // Pattern matching should work correctly via compiled patterns
        $vendorFile = new \SplFileInfo($this->testDir . '/vendor/Package.php');
        $testsFile = new \SplFileInfo($this->testDir . '/tests/Test1.php');
        $srcFile = new \SplFileInfo($this->testDir . '/src/File1.php');

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic($vendorFile));
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic($testsFile));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic($srcFile));
    }

    public function testSetExcludePatternsUpdatesCompiledPatternsOnReset(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setExcludePatterns(['*/vendor/*']);

        $vendorFile = new \SplFileInfo($this->testDir . '/vendor/Package.php');
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic($vendorFile));

        // Reset to empty — vendor file should now be included
        $analyzer->setExcludePatterns([]);
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic($vendorFile));
    }

    public function testGetPhpFilesReturnsEmptyArrayWhenNoPhpFiles(): void
    {
        // Create directory with no PHP files
        $emptyDir = $this->testDir . '/empty';
        mkdir($emptyDir);
        file_put_contents($emptyDir . '/README.md', '# Empty');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);
        $analyzer->setPaths(['empty']);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertEmpty($files);
    }

    // =========================================================================
    // The empty-$paths default - ShieldCI/analyzers-core#62
    //
    // The predecessor of these tests asserted only that $this->paths had been
    // mutated to [$basePath], then closed with assertIsArray($files). Its own
    // comment conceded that the resulting '/app//app' "won't exist" and called
    // that expected. It pinned the mechanism instead of the outcome, so it
    // certified an analyzer that scanned nothing and reported a pass.
    // =========================================================================

    public function testGetPhpFilesScansTheBasePathWhenSetPathsWasNeverCalled(): void
    {
        // AnalyzerManager always calls setBasePath() but only calls setPaths()
        // when shieldci.paths.analyze is non-empty, so this is the shape every
        // file analyzer takes in an app that leaves that config key empty.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertCount(4, $files);
    }

    public function testGetFilesToAnalyzeLeavesThePathsPropertyUntouched(): void
    {
        // The default used to be installed by writing it back to $this->paths.
        // AnalyzerManager caches analyzer instances, and FatModelAnalyzer and
        // friends branch on empty($this->paths) to install a narrower scan root,
        // so a getter that writes is one reordering away from stealing theirs.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        iterator_to_array($analyzer->getFilesToAnalyzePublic());

        $reflection = new \ReflectionClass($analyzer);
        $pathsProperty = $reflection->getProperty('paths');

        $this->assertSame([], $pathsProperty->getValue($analyzer));
    }

    public function testGetFilesToAnalyzeYieldsTheSameFilesOnEveryIteration(): void
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        $first = $this->pathnamesOf($analyzer->getFilesToAnalyzePublic());
        $second = $this->pathnamesOf($analyzer->getFilesToAnalyzePublic());

        $this->assertCount(5, $first); // 4 PHP files plus README.md
        $this->assertSame($first, $second);
    }

    public function testTheEmptyPathIdiomMatchesTheDefaultScanRoot(): void
    {
        // setPaths(['']) is how this suite spells "scan the base directory".
        // The default now produces the identical scan root.
        $explicit = new ConcreteFileAnalyzer();
        $explicit->setBasePath($this->testDir);
        $explicit->setPaths(['']);

        $default = new ConcreteFileAnalyzer();
        $default->setBasePath($this->testDir);

        $this->assertSame($this->sortedPhpFiles($explicit), $this->sortedPhpFiles($default));
    }

    // =========================================================================
    // '.' in the analyzed paths - ShieldCI/analyzers-core#84
    //
    // Excludes are anchored relative globs, so a scan root spelled '/project/.'
    // relativised to './vendor/...' and matched none of them. Every spelling of
    // a directory must now scan and report the same files.
    // =========================================================================

    public function testTheDotPathAppliesExcludePatterns(): void
    {
        $analyzer = $this->dotSegmentAnalyzer(['.']);

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($analyzer));
    }

    public function testADotSlashPathReportsTheCleanLocation(): void
    {
        $analyzer = $this->dotSegmentAnalyzer(['./app']);

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($analyzer));
    }

    public function testAnInnerDotSegmentReportsTheCleanLocation(): void
    {
        $analyzer = $this->dotSegmentAnalyzer(['app/./Http']);

        $this->assertSame(['app/Http/H.php'], $this->relativePhpFiles($analyzer));
    }

    public function testTheDotPathYieldsPathnamesWithoutADotSegment(): void
    {
        $analyzer = $this->dotSegmentAnalyzer(['.']);
        $files = $analyzer->getPhpFilesPublic();
        sort($files);

        $this->assertSame(
            [$this->testDir . '/project/app/A.php', $this->testDir . '/project/app/Http/H.php'],
            $files
        );
    }

    public function testTheDotPathMatchesTheDefaultAndEmptyPathScans(): void
    {
        $dot = $this->relativePhpFiles($this->dotSegmentAnalyzer(['.']));

        $this->assertSame($this->relativePhpFiles($this->dotSegmentAnalyzer([])), $dot);
        $this->assertSame($this->relativePhpFiles($this->dotSegmentAnalyzer([''])), $dot);
    }

    public function testNamedPathsStillScanAsBefore(): void
    {
        $this->assertSame(
            ['app/A.php', 'app/Http/H.php'],
            $this->relativePhpFiles($this->dotSegmentAnalyzer(['app']))
        );
        $this->assertSame(
            ['app/A.php', 'app/Http/H.php'],
            $this->relativePhpFiles($this->dotSegmentAnalyzer(['app', 'vendor']))
        );
    }

    /**
     * The project from the #84 report, under its own base path so the fixture
     * setUp() builds does not leak into the assertions.
     *
     * @param  array<string>  $paths
     */
    private function dotSegmentAnalyzer(array $paths): ConcreteFileAnalyzer
    {
        $project = $this->testDir . '/project';

        if (! is_dir($project)) {
            foreach (['app/Http', 'vendor/acme', 'storage/framework/views', 'tests'] as $dir) {
                mkdir($project . '/' . $dir, 0777, true);
            }

            file_put_contents($project . '/app/A.php', "<?php\n");
            file_put_contents($project . '/app/Http/H.php', "<?php\n");
            file_put_contents($project . '/vendor/acme/B.php', "<?php\n");
            file_put_contents($project . '/storage/framework/views/c.php', "<?php\n");
            file_put_contents($project . '/tests/DTest.php', "<?php\n");
        }

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setExcludePatterns(['vendor/*', 'node_modules/*', 'storage/*', 'bootstrap/cache/*', 'tests/*']);

        if ($paths !== []) {
            $analyzer->setPaths($paths);
        }

        return $analyzer;
    }

    /**
     * @return array<string>
     */
    private function relativePhpFiles(ConcreteFileAnalyzer $analyzer): array
    {
        $files = array_map(
            fn (string $file): string => $analyzer->getRelativePathPublic($file),
            $analyzer->getPhpFilesPublic()
        );
        sort($files);

        return $files;
    }

    // =========================================================================
    // Unreadable directories - ShieldCI/analyzers-core#91
    //
    // One directory the scanner could not open used to throw out of the walk,
    // and AbstractAnalyzer::analyze() turned that into an Error result - the
    // readable files were never judged at all.
    // =========================================================================

    public function testAnUnreadableNestedDirectoryDoesNotFailTheAnalysis(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app']);

        $result = $analyzer->analyze();

        $this->assertSame('passed', $result->getStatus()->value, $result->getMessage());
        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAnUnreadableNestedDirectoryIsSkippedUnderTheDefaultScanRoot(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);

        $result = $analyzer->analyze();

        $this->assertSame('passed', $result->getStatus()->value, $result->getMessage());
        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnUnreadableAnalyzedRootIsSkipped(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers', 'app/Http']);

        $result = $analyzer->analyze();

        $this->assertSame('passed', $result->getStatus()->value, $result->getMessage());
        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testGetUnreadablePathsListsEachSkippedDirectoryOnce(): void
    {
        // 'app' finds app/Providers nested and 'app/Providers' names it as a
        // root; it is one directory and is reported once, absolute.
        $project = $this->unreadableProject();
        mkdir($project . '/app/Http/Locked');
        $this->lock($project . '/app/Http/Locked');
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers', 'app']);

        $analyzer->getPhpFilesPublic();
        $unreadable = $analyzer->getUnreadablePathsPublic();
        sort($unreadable);

        $this->assertSame([$project . '/app/Http/Locked', $project . '/app/Providers'], $unreadable);
    }

    public function testAFullyReadableTreeRecordsNoUnreadablePaths(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app']);

        $files = $analyzer->getPhpFilesPublic();
        sort($files);

        $this->assertSame(
            [$project . '/app/Http/Controllers/C.php', $project . '/app/Providers/P.php'],
            $files
        );
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testTheUnreadableRecordDescribesTheLatestWalkOnly(): void
    {
        // AnalyzerManager caches analyzer instances, so a directory fixed
        // between runs must not stay reported against the next one.
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app']);

        $analyzer->getPhpFilesPublic();
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());

        chmod($project . '/app/Providers', 0755);

        $this->assertCount(2, $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testASearchlessNestedDirectoryIsRecorded(): void
    {
        // 0444 can be listed but not entered: its entries cannot be stat'ed, so
        // the walk used to drop them as non-files and record nothing.
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers', 0444);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testASearchlessAnalyzedRootIsRecorded(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers', 0444);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnUnreadableDirectoryInsideAnExcludedTreeIsNotRecorded(): void
    {
        // Every file under vendor/ would be excluded anyway, so reporting the
        // directory as missed coverage would be a false positive.
        $project = $this->unreadableProject();
        mkdir($project . '/vendor/pkg/locked', 0777, true);
        file_put_contents($project . '/vendor/pkg/locked/V.php', "<?php\n");
        $this->lock($project . '/vendor/pkg/locked');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setExcludePatterns(['vendor/*']);

        $files = $analyzer->getPhpFilesPublic();
        sort($files);

        $this->assertSame(
            [$project . '/app/Http/Controllers/C.php', $project . '/app/Providers/P.php'],
            $files
        );
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnExcludedUnreadableAnalyzedRootIsNotRecorded(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers']);
        $analyzer->setExcludePatterns(['*/Providers/*']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnUnreadableDirectoryOutsideTheExcludesIsStillRecorded(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setExcludePatterns(['vendor/*', '*.blade.php', 'app/Providers']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testADirectoryShapedExcludeDoesNotHideAnUnreadableDirectory(): void
    {
        // 'app/*/' matches the directory spelled with a trailing slash but no
        // file below it - a wildcard directory gets no reading as its
        // contents (#184) - so the files it hides stay unaccounted.
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setExcludePatterns(['app/*/']);

        $analyzer->getPhpFilesPublic();
        $unreadable = $analyzer->getUnreadablePathsPublic();

        chmod($project . '/app/Providers', 0755);
        clearstatcache();

        $this->assertContains($project . '/app/Providers/P.php', $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $unreadable);
    }

    public function testATrailingSlashDirectoryExcludeHidesAnUnreadableDirectory(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);

        foreach (['app/Providers/', 'app/Providers/.'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);
            $analyzer->getPhpFilesPublic();

            $this->assertSame([], $analyzer->getUnreadablePathsPublic(), $pattern);
        }

        // Control: a sibling's trailing slash still leaves it recorded.
        $analyzer->setExcludePatterns(['app/Http/']);
        $analyzer->getPhpFilesPublic();

        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnExcludeOfEveryPhpFileHidesAnUnreadableDirectory(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setExcludePatterns(['*.php']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    // =========================================================================
    // Path gaps a runner can read - ShieldCI/analyzers-core#149
    //
    // The unreadable and missing records were reachable only through protected
    // getters, so a runner holding a list of analyzers could not report them.
    // =========================================================================

    public function testAFileAnalyzerRecordsPathGapsForARunner(): void
    {
        /** @var list<AnalyzerInterface> $analyzers */
        $analyzers = [new ConcreteFileAnalyzer()];

        $this->assertInstanceOf(RecordsPathGapsInterface::class, $analyzers[0]);
    }

    public function testMissingPathsReportsAMissingEntryAfterAnalyze(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'gone']);

        $result = $analyzer->analyze();

        $this->assertSame('passed', $result->getStatus()->value, $result->getMessage());
        $this->assertSame(['gone'], $analyzer->missingPaths());
        $this->assertSame($analyzer->getMissingPathsPublic(), $analyzer->missingPaths());
        $this->assertSame([], $analyzer->unreadablePaths());
    }

    public function testUnreadablePathsReportsALockedDirectoryAfterAnalyze(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app']);

        $result = $analyzer->analyze();

        $this->assertSame('passed', $result->getStatus()->value, $result->getMessage());
        $this->assertSame([$project . '/app/Providers'], $analyzer->unreadablePaths());
        $this->assertSame($analyzer->getUnreadablePathsPublic(), $analyzer->unreadablePaths());
        $this->assertSame([], $analyzer->missingPaths());
    }

    public function testPathGapsAreEmptyBeforeAWalkAndResetOnTheNextOne(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'gone']);

        $this->assertSame([], $analyzer->unreadablePaths());
        $this->assertSame([], $analyzer->missingPaths());

        $analyzer->analyze();

        $this->assertSame([$project . '/app/Providers'], $analyzer->unreadablePaths());
        $this->assertSame(['gone'], $analyzer->missingPaths());

        chmod($project . '/app/Providers', 0755);
        mkdir($project . '/gone');

        $analyzer->analyze();

        $this->assertSame([], $analyzer->unreadablePaths());
        $this->assertSame([], $analyzer->missingPaths());
    }

    public function testPathGapsReflectASubclassOverridingTheProtectedGetters(): void
    {
        // The override keeps the getters protected, as a third-party subclass
        // written before #149 does: loading it at all proves the public pair
        // did not widen them.
        $analyzer = new GapOverridingFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths(['app']);

        $analyzer->analyze();

        $this->assertInstanceOf(RecordsPathGapsInterface::class, $analyzer);
        $this->assertSame(['overridden-unreadable'], $analyzer->unreadablePaths());
        $this->assertSame(['overridden-missing'], $analyzer->missingPaths());
    }

    public function testMissingPathsSpellsEntriesAsNormalisedNotAsConfigured(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['ap/', 'gone//x']);

        $analyzer->analyze();

        $this->assertSame(['ap', 'gone/x'], $analyzer->missingPaths());
    }

    public function testAnExcludedBlockerOfAnEntryIsRecordedInNeitherList(): void
    {
        // The entry cannot be reached, but the directory in the way is
        // excluded, so it is not reported as unreadable - and the entry is
        // not missing either. The interface documents this gap.
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers/Sub']);
        $analyzer->setExcludePatterns(['app/Providers/*']);

        $analyzer->analyze();

        $this->assertSame([], $analyzer->missingPaths());
        $this->assertSame([], $analyzer->unreadablePaths());
    }

    public function testAnEntryBehindALockedDirectoryThroughASymlinkIsRecordedAsMissing(): void
    {
        // Judged by its own spelling: the walk does not follow the link to
        // find the locked directory above its target.
        mkdir($this->testDir . '/locked/inner', 0777, true);

        if (! @symlink($this->testDir . '/locked/inner', $this->testDir . '/intoLocked')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            $this->lock($this->testDir . '/locked');

            $analyzer = new WalkingFileAnalyzer();
            $analyzer->setBasePath($this->testDir);
            $analyzer->setPaths(['intoLocked']);

            $analyzer->analyze();

            $this->assertSame(['intoLocked'], $analyzer->missingPaths());
            $this->assertSame([], $analyzer->unreadablePaths());
        } finally {
            unlink($this->testDir . '/intoLocked');
        }
    }

    public function testAnAnalyzeThatSkipsTheWalkClearsTheRecords(): void
    {
        $analyzer = $this->gappedSwitchableAnalyzer();

        $analyzer->walk = false;
        $analyzer->setPaths(['app']);
        $analyzer->analyze();

        $this->assertSame([], $analyzer->missingPaths());
        $this->assertSame([], $analyzer->unreadablePaths());
    }

    public function testAnAnalyzeThatShouldNotRunClearsTheRecords(): void
    {
        $analyzer = $this->gappedSwitchableAnalyzer();

        $analyzer->run = false;
        $result = $analyzer->analyze();

        $this->assertSame('skipped', $result->getStatus()->value);
        $this->assertSame([], $analyzer->missingPaths());
        $this->assertSame([], $analyzer->unreadablePaths());
    }

    public function testAnAnalyzeThatThrowsBeforeTheWalkClearsTheRecords(): void
    {
        $analyzer = $this->gappedSwitchableAnalyzer();

        $analyzer->throw = true;
        $result = $analyzer->analyze();

        $this->assertSame('error', $result->getStatus()->value);
        $this->assertSame([], $analyzer->missingPaths());
        $this->assertSame([], $analyzer->unreadablePaths());
    }

    public function testANestedAnalyzeDoesNotClearTheOuterRunsRecords(): void
    {
        $analyzer = new SwitchableWalkFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths(['gone']);
        $analyzer->nestOnce = true;

        $analyzer->analyze();

        $this->assertSame(1, $analyzer->nestedRuns);
        $this->assertSame(['gone'], $analyzer->missingPaths());
    }

    public function testADirectWalkOutsideAnalyzeStillRecords(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['gone']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame(['gone'], $analyzer->missingPaths());
    }

    public function testAShouldRunThatWalksKeepsTheRecordOfASkippedRun(): void
    {
        // shouldRun() walks after the run-start reset, so the record explains
        // the skip rather than being cleared by it.
        $analyzer = new SwitchableWalkFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths(['gone']);
        $analyzer->walkInShouldRun = true;

        $result = $analyzer->analyze();

        $this->assertSame('skipped', $result->getStatus()->value);
        $this->assertSame(['gone'], $analyzer->missingPaths());
    }

    public function testARunThatFailsAfterItsWalkKeepsTheRecords(): void
    {
        $analyzer = new SwitchableWalkFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths(['gone']);
        $analyzer->failAfterWalk = true;

        $result = $analyzer->analyze();

        $this->assertSame('failed', $result->getStatus()->value);
        $this->assertSame(['gone'], $analyzer->missingPaths());
    }

    public function testARunThatThrowsAfterItsWalkKeepsTheRecords(): void
    {
        $analyzer = new SwitchableWalkFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths(['gone']);
        $analyzer->throwAfterWalk = true;

        $result = $analyzer->analyze();

        $this->assertSame('error', $result->getStatus()->value);
        $this->assertSame(['gone'], $analyzer->missingPaths());
    }

    public function testCaseVariantsOfAMissingEntryAreEachListedOnACaseInsensitiveFilesystem(): void
    {
        // Variants fold only as far as the entry exists: a name that is not
        // on disk has no canonical spelling to fold onto.
        $t = $this->caseFixture();
        $this->requireCaseInsensitive($t);

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($t . '/proj');
        $analyzer->setPaths(['gone', 'Gone', 'GONE']);

        $analyzer->analyze();

        $this->assertSame(['gone', 'Gone', 'GONE'], $analyzer->missingPaths());
    }

    public function testAMissingBasePathIsListedAsTheEmptyEntry(): void
    {
        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($this->testDir . '/does-not-exist');

        $analyzer->analyze();

        $this->assertSame([''], $analyzer->missingPaths());
        $this->assertSame([], $analyzer->unreadablePaths());
    }

    public function testACloneOfAnAnalyzedInstanceStartsWithEmptyRecords(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'gone']);
        $analyzer->analyze();

        $clone = clone $analyzer;

        $this->assertSame([], $clone->missingPaths());
        $this->assertSame([], $clone->unreadablePaths());
        $this->assertSame(['gone'], $analyzer->missingPaths());
        $this->assertSame([$project . '/app/Providers'], $analyzer->unreadablePaths());

        // The clone's own walk records again, once per directory.
        $clone->analyze();

        $this->assertSame(['gone'], $clone->missingPaths());
        $this->assertSame([$project . '/app/Providers'], $clone->unreadablePaths());
    }

    public function testANestedAnalyzeThatWalksReplacesTheOuterRunsRecords(): void
    {
        $analyzer = new SwitchableWalkFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths(['gone']);
        $analyzer->nestOnce = true;
        $analyzer->nestedWalks = true;
        $analyzer->nestedPaths = ['app'];

        $analyzer->analyze();

        $this->assertSame(1, $analyzer->nestedRuns);
        $this->assertSame([], $analyzer->missingPaths());
    }

    /**
     * An analyzer whose last analyze() walked and recorded a missing entry.
     */
    private function gappedSwitchableAnalyzer(): SwitchableWalkFileAnalyzer
    {
        $analyzer = new SwitchableWalkFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths(['gone']);
        $analyzer->analyze();

        $this->assertSame(['gone'], $analyzer->missingPaths());

        return $analyzer;
    }

    /**
     * The tree from the #91 report, under its own base path so the fixture
     * setUp() builds does not leak into the assertions.
     */
    private function unreadableProject(): string
    {
        $project = $this->testDir . '/unreadable-project';

        mkdir($project . '/app/Http/Controllers', 0777, true);
        mkdir($project . '/app/Providers', 0777, true);
        file_put_contents($project . '/app/Http/Controllers/C.php', "<?php\n");
        file_put_contents($project . '/app/Providers/P.php', "<?php\n");

        return $project;
    }

    /**
     * Take read (0000) or search (0444) permission away from $dir, skipping the
     * test where that changes nothing (root, Windows, some ACL filesystems).
     */
    private function lock(string $dir, int $mode = 0000): void
    {
        chmod($dir, $mode);
        $this->lockedDirs[] = $dir;
        clearstatcache();

        if (is_readable($dir) && is_executable($dir)) {
            $this->markTestSkipped(sprintf('chmod %04o does not lock a directory here (running as root?)', $mode));
        }
    }

    // =========================================================================
    // Configured paths that name nothing - ShieldCI/analyzers-core#99
    //
    // An entry that was neither a directory nor a file was skipped with a bare
    // continue: a typo ('ap'), an absolute path outside the base, or a path
    // behind a directory the walk cannot enter all scanned nothing, recorded
    // nothing, and the analyzer passed.
    // =========================================================================

    public function testATypoedEntryIsRecordedAsMissing(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['ap']);

        $result = $analyzer->analyze();

        $this->assertSame('passed', $result->getStatus()->value, $result->getMessage());
        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame(['ap'], $analyzer->getMissingPathsPublic());
    }

    public function testAnAbsoluteEntryOutsideTheBaseIsRecordedAsMissing(): void
    {
        // Still joined onto the base on purpose (#96), so it names nothing -
        // but now says so, spelled as configured.
        $project = $this->unreadableProject();
        $other = $this->testDir . '/other/app';
        mkdir($other, 0777, true);
        file_put_contents($other . '/O.php', "<?php\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths([$other]);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([$other], $analyzer->getMissingPathsPublic());
    }

    public function testAnEntryBehindASearchlessDirectoryRecordsThatDirectory(): void
    {
        // app/Providers exists, but 0444 on app stops it being stat'ed - it is
        // unreachable, not missing, and app is what to fix.
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0444);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app'], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAnEntryUnderAnUnreadableBaseRecordsTheBase(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingEntryUnderASearchOnlyDirectoryIsMissing(): void
    {
        // 0111 cannot be listed but can be searched, so app/Gone can still be
        // stat'ed: it is not there. A typo, not an unreachable path.
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0111);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Gone']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame(['app/Gone'], $analyzer->getMissingPathsPublic());
    }

    public function testAnEntryBehindAnExcludedUnreadableDirectoryIsNotRecorded(): void
    {
        // Same exclude rule as an unreadable directory met during the walk.
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0444);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers']);
        $analyzer->setExcludePatterns(['app/*']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingEntryIsRecordedOnce(): void
    {
        // Every spelling of one location - repeated, trailing separator,
        // './', absolute inside the base - is one missing entry, recorded in
        // the first spelling met after normalising.
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['ap', 'ap', 'ap/', './ap', $project . '/ap']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame(['ap'], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingEntryIsRecordedWithItsSeparatorsNormalised(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app//Gone/', 'lib']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame(['app/Gone', 'lib'], $analyzer->getMissingPathsPublic());
    }

    public function testTheMissingRecordDescribesTheLatestWalkOnly(): void
    {
        // AnalyzerManager caches analyzer instances: a path created between
        // runs must not stay reported against the next one.
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['lib']);

        $analyzer->getPhpFilesPublic();
        $this->assertSame(['lib'], $analyzer->getMissingPathsPublic());

        mkdir($project . '/lib');
        file_put_contents($project . '/lib/L.php', "<?php\n");

        $this->assertSame([$project . '/lib/L.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAValidEntryBesideAMissingOneStillYieldsItsFiles(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['ap', 'app/Http', 'lib/X.php']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame(['ap', 'lib/X.php'], $analyzer->getMissingPathsPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testValidEntriesRecordNothingMissing(): void
    {
        $project = $this->unreadableProject();

        foreach ([[], [''], ['app'], ['app/Providers/P.php']] as $paths) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($project);
            $analyzer->setPaths($paths);

            $this->assertNotSame([], $analyzer->getPhpFilesPublic(), json_encode($paths) ?: '');
            $this->assertSame([], $analyzer->getMissingPathsPublic(), json_encode($paths) ?: '');
        }
    }

    public function testAnUnreadableSubdirectoryIsStillRecordedAsUnreadableNotMissing(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingBaseRecordsTheDefaultEntryAsMissing(): void
    {
        // The default scan root is spelled '' - the same as setPaths(['']) -
        // and that is what is recorded when the base itself is gone.
        foreach ([[], ['']] as $paths) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($this->testDir . '/no-such-project');
            $analyzer->setPaths($paths);

            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame([''], $analyzer->getMissingPathsPublic(), json_encode($paths) ?: '');
            $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        }
    }

    public function testAMissingEntryUnderAnExcludedTreeIsNotRecorded(): void
    {
        // Every file it could hold would be excluded anyway.
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['vendor/gone', 'lib']);
        $analyzer->setExcludePatterns(['vendor/*']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame(['lib'], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingFileEntryExcludedLiterallyIsNotRecorded(): void
    {
        // The NUL probe only matches wildcards; a literal exclude of the file
        // itself covers the entry just as fully.
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['lib/X.php']);
        $analyzer->setExcludePatterns(['lib/X.php']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingFileEntryExcludedByItsAbsolutePathIsNotRecorded(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['lib/X.php']);
        $analyzer->setExcludePatterns([$project . '/lib/X.php']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testALiteralExcludeOfANonPhpEntryDoesNotHideIt(): void
    {
        // As with an unreadable directory, 'lib' excludes no file below it,
        // so a missing 'lib' is still reported.
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['lib']);
        $analyzer->setExcludePatterns(['lib']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame(['lib'], $analyzer->getMissingPathsPublic());
    }

    public function testABlockedEntryTheExcludesCoverDoesNotReportItsBlocker(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0444);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers']);
        $analyzer->setExcludePatterns(['app/Providers/*']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testABlockedFileEntryExcludedLiterallyDoesNotReportItsBlocker(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0444);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers/P.php']);
        $analyzer->setExcludePatterns(['app/Providers/P.php']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAnEntryUnderAFileIsRecordedAsMissing(): void
    {
        // The nearest existing ancestor is a file, not a directory it cannot
        // enter, so nothing is unreadable.
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers/P.php/x']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame(['app/Providers/P.php/x'], $analyzer->getMissingPathsPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnEntryNamingSomethingOtherThanAFileOrDirectoryIsNotMissing(): void
    {
        // A link to a device names something; it is not a PHP file, but it is
        // not a typo either.
        if (! @symlink('/dev/null', $this->testDir . '/null')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($this->testDir);
            $analyzer->setPaths(['null']);

            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame([], $analyzer->getMissingPathsPublic());
            $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        } finally {
            unlink($this->testDir . '/null');
        }
    }

    public function testADanglingSymlinkEntryIsRecordedAsMissing(): void
    {
        if (! @symlink($this->testDir . '/gone', $this->testDir . '/dangling')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($this->testDir);
            $analyzer->setPaths(['dangling']);

            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame(['dangling'], $analyzer->getMissingPathsPublic());
        } finally {
            unlink($this->testDir . '/dangling');
        }
    }

    public function testAMissingEntryUnderARelativeBaseIsRecorded(): void
    {
        // dirname() of a relative path bottoms out at '.', not '/'.
        $cwd = getcwd();
        $this->assertIsString($cwd);
        chdir($this->testDir);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('src');
            $analyzer->setPaths(['Gone', 'File1.php']);

            $this->assertSame(['src/File1.php'], $analyzer->getPhpFilesPublic());
            $this->assertSame(['Gone'], $analyzer->getMissingPathsPublic());

            $analyzer->setBasePath('no-such-dir/deeper');
            $analyzer->setPaths(['x']);
            $analyzer->getPhpFilesPublic();
            $this->assertSame(['x'], $analyzer->getMissingPathsPublic());
        } finally {
            chdir($cwd);
        }
    }

    // =========================================================================
    // Absolute entries in the analyzed paths - ShieldCI/analyzers-core#96
    //
    // PathHelper::join() strips a segment's leading separators, so an absolute
    // entry such as base_path('app') was appended to the base path: the walk
    // looked for '/project/project/app', found nothing, and the analyzer
    // passed having read no file. An entry inside the base path is now
    // rewritten to its remainder and scanned like the relative spelling;
    // every other entry - '/', '/app', 'a:/b', a path outside the base - is
    // joined exactly as before, because a leading '/' is project-relative by
    // convention (base_path('/app')).
    // =========================================================================

    public function testAnAbsolutePathUnderTheBasePathIsScanned(): void
    {
        $analyzer = $this->dotSegmentAnalyzer([$this->testDir . '/project/app']);

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($analyzer));
    }

    public function testAnAbsolutePathEqualToTheBasePathMatchesTheDefaultScan(): void
    {
        $absolute = $this->relativePhpFiles($this->dotSegmentAnalyzer([$this->testDir . '/project']));

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $absolute);
        $this->assertSame($this->relativePhpFiles($this->dotSegmentAnalyzer([])), $absolute);
    }

    public function testAnAbsolutePathCollapsesDotSegmentsLikeARelativeOne(): void
    {
        // '.' goes through the same PathHelper::join() collapse as a relative
        // entry (#84), so the reported locations come out clean.
        $analyzer = $this->dotSegmentAnalyzer([$this->testDir . '/project/./app/./Http']);

        $this->assertSame(['app/Http/H.php'], $this->relativePhpFiles($analyzer));
    }

    public function testAnAbsolutePathWithADotDotSegmentIsResolvedBeforeItIsClaimed(): void
    {
        // A '..' remainder is never trusted as text - '/p/..' starts with '/p'
        // too. Only the realpath() comparison can claim such an entry, so one
        // that stays inside the base reports the resolved locations rather
        // than the 'app/Http/../A.php' the relative spelling reports.
        $project = $this->testDir . '/project';

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer([$project . '/app/Http/..'])));
        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer([$project . '/../project/app'])));
    }

    public function testAnAbsolutePathThatLeavesTheBaseThroughDotDotScansNothing(): void
    {
        // Lexically these all start with the base, but they resolve outside
        // it, where the anchored excludes cannot reach ('../project/vendor/...'
        // escapes 'vendor/*'). Outside the base scans nothing, as before #96.
        $project = $this->testDir . '/project';
        $this->dotSegmentAnalyzer([]); // builds the fixture
        mkdir($this->testDir . '/project-other/app', 0777, true);
        file_put_contents($this->testDir . '/project-other/app/P.php', "<?php\n");
        mkdir($this->testDir . '/outside');
        file_put_contents($this->testDir . '/outside/O.php', "<?php\n");

        foreach ([$project . '/..', $project . '/../project-other/app', $project . '/app/../../outside'] as $path) {
            $this->assertSame([], $this->dotSegmentAnalyzer([$path])->getPhpFilesPublic(), "setPaths(['{$path}'])");
        }
    }

    public function testAProjectRelativeReadingThatExistsWinsOverTheAbsoluteOne(): void
    {
        // Under a top-level base such as Docker's WORKDIR /app, the entry
        // '/app' is both the base itself and the project-relative 'app' dir.
        // The string cannot decide, so the pre-#96 reading wins whenever it
        // names something: the fix only changes entries that scanned nothing.
        // Reproduced here by nesting a copy of the base's own path inside it.
        $base = $this->testDir . '/dock/app';
        mkdir($base . $base . '/Http', 0777, true);
        mkdir($base . '/Http');
        file_put_contents($base . '/Other.php', "<?php\n");
        file_put_contents($base . '/Http/X.php', "<?php\n");
        file_put_contents($base . $base . '/N.php', "<?php\n");
        file_put_contents($base . $base . '/Http/H.php', "<?php\n");
        $nested = ltrim($base, '/');

        $scan = function (string $path) use ($base): array {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($base);
            $analyzer->setPaths([$path]);

            return $this->relativePhpFiles($analyzer);
        };

        $this->assertSame([$nested . '/Http/H.php', $nested . '/N.php'], $scan($base));
        $this->assertSame([$nested . '/Http/H.php'], $scan($base . '/Http'));
    }

    public function testAnAbsoluteFilePathIsScanned(): void
    {
        $analyzer = $this->dotSegmentAnalyzer([$this->testDir . '/project/app/A.php']);

        $this->assertSame(['app/A.php'], $this->relativePhpFiles($analyzer));
    }

    public function testRelativeAndAbsoluteEntriesScanSideBySide(): void
    {
        $analyzer = $this->dotSegmentAnalyzer(['app/Http', $this->testDir . '/project/app/A.php']);

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($analyzer));
    }

    public function testAnAbsolutePathUnderTheBasePathHonoursRelativeExcludes(): void
    {
        $project = $this->testDir . '/project';
        $this->dotSegmentAnalyzer([]); // builds the fixture
        mkdir($project . '/app/Legacy');
        file_put_contents($project . '/app/Legacy/L.php', "<?php\n");

        $scan = function (array $paths) use ($project): array {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($project);
            $analyzer->setPaths($paths);
            $analyzer->setExcludePatterns(['app/Legacy/*']);

            return $this->relativePhpFiles($analyzer);
        };

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $scan([$project . '/app']));
        $this->assertSame($scan(['app']), $scan([$project . '/app']));
    }

    public function testAnAbsolutePathOutsideTheBasePathStillScansNothing(): void
    {
        // The pre-#96 behaviour, kept on purpose for now: only an entry inside the
        // base path is read as absolute, so one outside it is joined onto the
        // base like any other entry and names nothing. 'project-other' also
        // pins the segment boundary - base '/project' must not claim it.
        $outside = $this->testDir . '/outside';
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/O.php', "<?php\n");
        mkdir($this->testDir . '/project-other/app', 0777, true);
        file_put_contents($this->testDir . '/project-other/app/P.php', "<?php\n");

        $this->assertSame([], $this->dotSegmentAnalyzer([$outside])->getPhpFilesPublic());
        $this->assertSame([], $this->dotSegmentAnalyzer([$this->testDir . '/project-other/app'])->getPhpFilesPublic());
    }

    public function testARootEntryStillScansTheBasePath(): void
    {
        // '/' is not inside the base path, so it is joined as on master and
        // names the base itself - it must never walk the whole filesystem.
        foreach (['/', '/.', '/./'] as $path) {
            $analyzer = $this->dotSegmentAnalyzer([$path]);

            foreach ($analyzer->getFilesToAnalyzePublic() as $first) {
                $this->assertStringStartsWith($this->testDir . '/project/', $first->getPathname(), "setPaths(['{$path}'])");

                break;
            }

            $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($analyzer), "setPaths(['{$path}'])");
        }
    }

    public function testALeadingSeparatorStillMeansProjectRelative(): void
    {
        // base_path('/app') is the Laravel spelling of 'app', and join() keeps
        // '/src' inside the base on purpose. Not inside the base, so joined.
        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer(['/app'])));

        // '\app' is the same spelling on Windows only. On POSIX '\' is a
        // filename byte, so it names a directory called '\app' (#242), and
        // there is none here.
        $analyzer = $this->dotSegmentAnalyzer(['\\app']);

        if (DIRECTORY_SEPARATOR === '\\') {
            $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($analyzer));
        } else {
            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame(['\\app'], $analyzer->getMissingPathsPublic());
        }
    }

    public function testADriveShapedPosixDirectoryIsStillRelative(): void
    {
        $this->dotSegmentAnalyzer([]); // builds the fixture
        mkdir($this->testDir . '/project/a:/b', 0777, true);
        file_put_contents($this->testDir . '/project/a:/b/X.php', "<?php\n");

        $this->assertSame(['a:/b/X.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer(['a:/b'])));
    }

    public function testAnAbsolutePathThroughASymlinkResolvesToTheBaseSpelling(): void
    {
        // /var vs /private/var on macOS is the common case. Matching on the
        // realpaths means the files are reported - and excluded - exactly as
        // the relative spelling would be; vendor/ must stay out.
        $project = $this->testDir . '/project';
        $this->dotSegmentAnalyzer([]); // builds the fixture
        $link = $this->testDir . '/link';
        symlink($project, $link);

        try {
            $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer([$link . '/'])));
            $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer([$link . '/app'])));

            $viaLink = new ConcreteFileAnalyzer();
            $viaLink->setBasePath($link);
            $viaLink->setPaths([$project]);
            $viaLink->setExcludePatterns(['vendor/*', 'storage/*', 'tests/*']);

            $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($viaLink));
        } finally {
            unlink($link);
        }
    }

    public function testASymlinkInsideTheBaseKeepsItsSpellingWhenTheBaseIsSymlinked(): void
    {
        // Base 'link' -> 'proj', and 'proj/applink' -> 'proj/app'. The entry is
        // matched against realpath(base) as text before realpath(entry) is
        // tried, so 'applink' is not resolved away: the same files and
        // locations as the relative 'applink', and its excludes still apply.
        $real = $this->testDir . '/proj';
        mkdir($real . '/app/Legacy', 0777, true);
        file_put_contents($real . '/app/A.php', "<?php\n");
        file_put_contents($real . '/app/Legacy/L.php', "<?php\n");
        symlink($real . '/app', $real . '/applink');
        $link = $this->testDir . '/link';
        symlink($real, $link);

        $scan = function (string $path) use ($link): array {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($link);
            $analyzer->setPaths([$path]);
            $analyzer->setExcludePatterns(['applink/Legacy/*']);

            return $this->relativePhpFiles($analyzer);
        };

        try {
            $this->assertSame(['applink/A.php'], $scan('applink'));
            $this->assertSame(['applink/A.php'], $scan((string) realpath($real) . '/applink'));
        } finally {
            unlink($link);
            unlink($real . '/applink');
        }
    }

    public function testAnEntryThroughAnotherLinkToTheBaseKeepsItsInBaseSymlink(): void
    {
        // The c1 class in other spellings: the entry reaches the base through
        // a link the base itself is not spelled with. The prefix walk finds the
        // shortest prefix that resolves to the base and keeps the rest as
        // typed, so 'applink' is not resolved away and its excludes apply.
        $t = $this->linkFixture();

        try {
            $expected = ['applink/A.php', 'applink/Http/Controllers/C.php'];

            $this->assertSame($expected, $this->linkScan($t . '/proj', 'applink'));
            $this->assertSame($expected, $this->linkScan($t . '/proj', $t . '/link/applink'));
            $this->assertSame($expected, $this->linkScan($t . '/link', $t . '/link2/applink'));
            // /var vs /private/var on macOS; a no-op spelling elsewhere.
            $this->assertSame($expected, $this->linkScan($t . '/proj', (string) realpath($t) . '/link/applink'));
            $this->assertSame($expected, $this->linkScan((string) realpath($t) . '/link', $t . '/link2/applink'));
        } finally {
            $this->removeLinkFixture($t);
        }
    }

    public function testAnEntryThroughASymlinkFromOutsideTheBaseStillResolves(): void
    {
        // No prefix of 'elsewhere/inlink' resolves to the base, so the last
        // resort - realpath() of the whole entry - still claims it.
        $t = $this->linkFixture();

        try {
            $this->assertSame(
                ['app/A.php', 'app/Http/Controllers/C.php', 'app/Legacy/L.php'],
                $this->linkScan($t . '/proj', $t . '/elsewhere/inlink')
            );
            $this->assertSame([], $this->linkScan($t . '/proj', $t . '/missing/applink'));
            $this->assertSame([], $this->linkScan($t . '/link', $t . '/link2/missing'));
        } finally {
            $this->removeLinkFixture($t);
        }
    }

    // =========================================================================
    // A miscased absolute entry on a case-insensitive filesystem
    //
    // realpath() keeps the case it is given, so on macOS APFS (and Windows)
    // the entry '<T>/PROJ/app' under base '<T>/proj' resolved to '<T>/PROJ',
    // never matched realpath(base), and was scanned as nothing and recorded
    // missing although the directory exists. A prefix that is the same
    // directory as the base now counts as the base; the remainder is kept as
    // typed and joined onto the base as stored.
    // =========================================================================

    public function testAMiscasedAbsoluteEntryIsScannedOnACaseInsensitiveFilesystem(): void
    {
        $t = $this->caseFixture();
        $this->requireCaseInsensitive($t);

        foreach ([$t, (string) realpath($t)] as $root) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($root . '/proj');
            $analyzer->setPaths([$root . '/PROJ/app']);

            $files = $analyzer->getPhpFilesPublic();
            sort($files);

            $this->assertSame([$root . '/proj/app/Http/Controllers/C.php', $root . '/proj/app/Providers/P.php'], $files, "base {$root}/proj");
            $this->assertSame([], $analyzer->getMissingPathsPublic(), "base {$root}/proj");
        }
    }

    public function testAMiscasedRemainderIsRespelledToItsOnDiskNames(): void
    {
        // Only the base portion is matched by identity; what follows it is
        // joined on and then respelled to its on-disk names, as for a
        // relative entry (#104).
        $t = $this->caseFixture();
        $this->requireCaseInsensitive($t);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($t . '/proj');
        $analyzer->setPaths([$t . '/PROJ/APP/Providers']);

        $this->assertSame([$t . '/proj/app/Providers/P.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMiscasedAbsoluteEntryBesideItsRelativeSpellingYieldsEachFileOnce(): void
    {
        // On master this also gave each file once - but only because the
        // miscased entry scanned nothing and was recorded missing.
        $t = $this->caseFixture();
        $this->requireCaseInsensitive($t);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($t . '/proj');
        $analyzer->setPaths(['app', $t . '/PROJ/app']);
        $files = $analyzer->getPhpFilesPublic();
        sort($files);

        $this->assertSame([$t . '/proj/app/Http/Controllers/C.php', $t . '/proj/app/Providers/P.php'], $files);
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMiscasedAbsoluteFileEntryIsScanned(): void
    {
        $t = $this->caseFixture();
        $this->requireCaseInsensitive($t);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($t . '/proj');
        $analyzer->setPaths([$t . '/PROJ/app/Providers/P.php']);

        $this->assertSame([$t . '/proj/app/Providers/P.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testADifferentlyCasedDirectoryIsNotTheBaseOnACaseSensitiveFilesystem(): void
    {
        // '<T>/PROJ' here is a directory of its own, with its own file: it
        // must stay outside the base, as any absolute path outside it does.
        $t = $this->caseFixture();

        if (is_dir($t . '/PROJ')) {
            $this->markTestSkipped('The filesystem is case-insensitive: PROJ and proj are one directory.');
        }

        mkdir($t . '/PROJ/app', 0777, true);
        file_put_contents($t . '/PROJ/app/Other.php', "<?php\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($t . '/proj');
        $analyzer->setPaths([$t . '/PROJ/app']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame([$t . '/PROJ/app'], $analyzer->getMissingPathsPublic());
    }

    public function testSameDirectoryComparesByIdentityNotSpelling(): void
    {
        // Reachable on any filesystem: a symlink is a second spelling of one
        // directory, which is all a miscased spelling is on APFS. The caller
        // only ever passes resolved paths; this pins the identity check alone.
        $t = $this->caseFixture();
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'sameDirectory');
        symlink($t . '/proj', $t . '/link');

        try {
            $this->assertTrue($method->invoke(null, $t . '/proj', $t . '/link'));
            $this->assertTrue($method->invoke(null, $t . '/proj', $t . '/proj'));
            $this->assertFalse($method->invoke(null, $t . '/proj/app', $t . '/proj'));
            $this->assertFalse($method->invoke(null, $t . '/gone', $t . '/proj'));
            $this->assertFalse($method->invoke(null, $t . '/proj', $t . '/gone'));
        } finally {
            unlink($t . '/link');
        }
    }

    public function testRelativeRemainderFoldsTheDriveLetterOnWindowsOnly(): void
    {
        // Windows never tells 'c:' from 'C:', and a drive-letter entry never
        // reaches the realpath() steps, so the letter is folded in the text
        // comparison there. Nothing else is: the rest is the filesystem's
        // business. On POSIX 'c:' and 'C:' are two directories, so nothing is.
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'relativeRemainder');

        $cases = [
            ['c:\\proj\\app', 'C:\\proj', 'app', null],
            ['C:\\proj\\app', 'c:\\proj', 'app', null],
            ['c:/proj/app', 'c:\\proj', 'app', 'app'],
            ['c:\\', 'C:\\', '', null],
            ['d:\\proj\\app', 'C:\\proj', null, null],
            ['c:\\PROJ\\app', 'C:\\proj', null, null],
            ['\\\\?\\c:\\app', '\\\\?\\C:\\', 'app', null],
            ['\\\\?\\c:\\proj\\app', '\\\\?\\C:\\proj', 'app', null],
            ['//?/c:/app', '\\\\?\\C:\\', 'app', null],
            ['\\\\.\\c:\\app', '\\\\.\\C:\\', 'app', null],
            ['//?/c:/app', '///?/c:/', 'app', 'app'],
            ['\\\\?\\d:\\app', '\\\\?\\C:\\', null, null],
            ['\\\\?\\c:\\PROJ\\app', '\\\\?\\C:\\proj', null, null],
        ];

        foreach ($cases as [$path, $base, $windows, $posix]) {
            $this->assertSame($windows, $method->invoke(null, $path, $base, true), "Windows: relativeRemainder('{$path}', '{$base}')");
            $this->assertSame($posix, $method->invoke(null, $path, $base, false), "POSIX: relativeRemainder('{$path}', '{$base}')");
        }
    }

    public function testADriveShapedPosixEntryIsNotFoldedOntoADifferentlyCasedBase(): void
    {
        // On POSIX 'c:' and 'C:' are two directories. Folding the letter there
        // walked 'C:/proj/app' for the entry 'c:/proj/app'.
        $t = $this->testDir;
        $cwd = getcwd();
        chdir($t);

        try {
            mkdir('c:/proj/app', 0777, true);

            if (is_dir('C:')) {
                $this->markTestSkipped('The filesystem is case-insensitive: c: and C: are one directory.');
            }

            mkdir('C:/proj/app', 0777, true);
            file_put_contents('c:/proj/app/X.php', "<?php\n");
            file_put_contents('C:/proj/app/Y.php', "<?php\n");

            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('C:/proj');
            $analyzer->setPaths(['c:/proj/app']);

            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame(['c:/proj/app'], $analyzer->getMissingPathsPublic());
        } finally {
            chdir($cwd === false ? $t : $cwd);
        }
    }

    public function testAMiscasedBaseFollowedByDotDotBackIntoTheBaseIsClaimed(): void
    {
        // '<T>/PROJ' is the base by identity, but its remainder
        // '../proj/outlink' is refused. The walk must go on to
        // '<T>/PROJ/../proj', which realpath() matches, rather than stop.
        $t = $this->caseFixture();
        $this->requireCaseInsensitive($t);
        mkdir($t . '/outside');
        file_put_contents($t . '/outside/O.php', "<?php\n");
        symlink($t . '/outside', $t . '/proj/outlink');
        symlink($t . '/proj/app', $t . '/proj/applink');

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($t . '/proj');
            $analyzer->setPaths([$t . '/PROJ/../proj/outlink']);

            $this->assertSame([$t . '/proj/outlink/O.php'], $analyzer->getPhpFilesPublic());
            $this->assertSame([], $analyzer->getMissingPathsPublic());

            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($t . '/proj');
            $analyzer->setPaths([$t . '/PROJ/../proj/applink']);
            $analyzer->setExcludePatterns(['applink/*']);

            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame([], $analyzer->getMissingPathsPublic());
        } finally {
            unlink($t . '/proj/outlink');
            unlink($t . '/proj/applink');
        }
    }

    public function testDotDotSpellingsThroughAMiscasedBaseAreClaimed(): void
    {
        // The lower-case '<T>/proj/app/../app' was already claimed; these
        // spellings of the same directories through '<T>/PROJ' were not.
        $t = $this->caseFixture();
        $this->requireCaseInsensitive($t);
        $appFiles = [$t . '/proj/app/Http/Controllers/C.php', $t . '/proj/app/Providers/P.php'];

        foreach (['/PROJ/app/../app', '/PROJ/app/..', '/proj/../PROJ/app', '/PROJ/../PROJ/app'] as $entry) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($t . '/proj');
            $analyzer->setPaths([$t . $entry]);
            $files = $analyzer->getPhpFilesPublic();
            sort($files);

            $this->assertSame($appFiles, $files, "setPaths(['<T>{$entry}'])");
            $this->assertSame([], $analyzer->getMissingPathsPublic(), "setPaths(['<T>{$entry}'])");
        }
    }

    public function testADotDotEntryLeavingTheBaseIsNeverClaimed(): void
    {
        // A prefix only ever matches the base itself, and a remainder with
        // '..' is refused, so trying longer prefixes cannot let an entry out.
        $t = $this->caseFixture();
        mkdir($t . '/outside');
        file_put_contents($t . '/outside/O.php', "<?php\n");

        foreach (['/proj/../outside', '/PROJ/../outside', '/proj/app/../../outside'] as $entry) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($t . '/proj');
            $analyzer->setPaths([$t . $entry]);

            $this->assertSame([], $analyzer->getPhpFilesPublic(), "setPaths(['<T>{$entry}'])");
            $this->assertSame([$t . $entry], $analyzer->getMissingPathsPublic(), "setPaths(['<T>{$entry}'])");
        }

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($t . '/proj');
        $analyzer->setPaths([$t . '/proj/app/../app']);
        $files = $analyzer->getPhpFilesPublic();
        sort($files);

        $this->assertSame([$t . '/proj/app/Http/Controllers/C.php', $t . '/proj/app/Providers/P.php'], $files);
    }

    public function testRemainderUnderBaseClaimsAPrefixTheFilesystemCallsTheBase(): void
    {
        // Runs on any filesystem: the identity check is injected, standing in
        // for one that folds case, so a case-sensitive CI still fails if the
        // identity branch is removed. '<T>/PROJ' is made a real directory
        // where it is not already the base, since realpath() must resolve it.
        $t = $this->caseFixture();
        mkdir($t . '/outside');

        if (! is_dir($t . '/PROJ')) {
            mkdir($t . '/PROJ/app', 0777, true);
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'remainderUnderBase');
        $foldsCase = static fn (string $path, string $base): bool => strtolower($path) === strtolower($base);
        $never = static fn (string $path, string $base): bool => false;
        $base = $t . '/proj';

        $cases = [
            ['/PROJ/app', 'app'],
            ['/PROJ', ''],
            ['/PROJ/../proj/app', 'app'],
            ['/PROJ/app/../app', 'app'],
            ['/proj/../PROJ/app', 'app'],
            ['/PROJ/../outside', null],
            ['/PROJ/app/../../outside', null],
        ];

        foreach ($cases as [$entry, $expected]) {
            $this->assertSame($expected, $method->invoke(null, $t . $entry, $base, $foldsCase), "remainderUnderBase('<T>{$entry}')");
        }

        if (! is_dir($t . '/PROJ') || realpath($t . '/PROJ') !== realpath($base)) {
            $this->assertNull($method->invoke(null, $t . '/PROJ/app', $base, $never));
        }
    }

    /**
     * Under open_basedir, realpath() warns for every prefix outside the
     * allowed list, and '@' does not stop a handler that ignores
     * error_reporting(). The identity check must not add a warning to those:
     * it only stat()s paths realpath() has already resolved. Run in a plain
     * subprocess (not @runInSeparateProcess, whose child trips open_basedir
     * in tearDown) with a handler that records every warning, whatever
     * error_reporting() says. A handler that throws would stop at the first
     * prefix outside the allowed list ('/usr', '/private') and never reach
     * the identity check at all.
     *
     * The walk now resolves every entry under a handler that swallows those
     * warnings (#106), so the host sees none ('host'); the realpath()
     * warnings are recorded from scanRoot() called directly ('warnings').
     */
    public function testTheIdentityCheckAddsNoWarningUnderOpenBasedir(): void
    {
        $t = $this->caseFixture();
        $probe = $t . '/probe.php';
        file_put_contents($probe, <<<'PHP'
            <?php
            require $argv[1] . '/vendor/autoload.php';

            $probe = new class () extends ShieldCI\AnalyzersCore\Abstracts\AbstractFileAnalyzer {
                protected function metadata(): ShieldCI\AnalyzersCore\ValueObjects\AnalyzerMetadata
                {
                    return new ShieldCI\AnalyzersCore\ValueObjects\AnalyzerMetadata('probe', 'Probe', 'Probe', ShieldCI\AnalyzersCore\Enums\Category::Security, ShieldCI\AnalyzersCore\Enums\Severity::Low);
                }

                protected function runAnalysis(): ShieldCI\AnalyzersCore\Contracts\ResultInterface
                {
                    return $this->passed('ok');
                }

                public function scan(string $base, string $entry): array
                {
                    $this->setBasePath($base);
                    $this->setPaths([$entry]);
                    $files = $this->getPhpFiles();
                    sort($files);

                    return ['files' => $files, 'missing' => $this->getMissingPaths()];
                }
            };

            $warnings = [];
            $out = [];

            set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            });

            $scanRoot = new ReflectionMethod(ShieldCI\AnalyzersCore\Abstracts\AbstractFileAnalyzer::class, 'scanRoot');

            foreach (array_slice($argv, 3) as $entry) {
                $warnings = [];
                $result = $probe->scan($argv[2], $entry) + ['host' => $warnings];
                $warnings = [];
                $scanRoot->invoke(null, $argv[2], $entry);
                $out[] = $result + ['warnings' => $warnings];
            }

            echo 'SHIELDCI-PROBE ' . json_encode($out) . "\n";
            PHP);

        $repo = dirname(__DIR__, 3);
        $tmp = sys_get_temp_dir();
        $base = $t . '/proj';
        $miscased = $t . '/PROJ/app';
        $control = $t . '/nope/app';
        $entries = ['app', $base . '/app', '/usr/lib', $miscased, $control];
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d', 'open_basedir=' . implode(PATH_SEPARATOR, [$repo, $tmp, (string) realpath($tmp)]),
            '-d', 'xdebug.mode=off',
            '-d', 'display_startup_errors=0',
            '-d', 'error_reporting=' . E_ALL,
            $probe, $repo, $base, ...$entries,
        ])) . ' 2>&1';

        exec($command, $lines, $status);
        $marked = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'SHIELDCI-PROBE ')));
        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertCount(1, $marked, implode("\n", $lines));
        /** @var list<array{files: list<string>, missing: list<string>, host: list<string>, warnings: list<string>}> $record */
        $record = json_decode(substr($marked[0], strlen('SHIELDCI-PROBE ')), true);
        $appFiles = [$base . '/app/Http/Controllers/C.php', $base . '/app/Providers/P.php'];

        // The walk lets none of them reach the host's handler.
        foreach ($record as $i => $result) {
            $this->assertSame([], $result['host'], "entry {$entries[$i]}");
            unset($record[$i]['host']);
        }

        // Entries that never reach realpath() raise nothing.
        $this->assertSame(['files' => $appFiles, 'missing' => [], 'warnings' => []], $record[0]);
        $this->assertSame(['files' => $appFiles, 'missing' => [], 'warnings' => []], $record[1]);
        $this->assertNotSame([], $record[2]['warnings']);

        // The miscased entry raises the same warnings as a missing one with
        // the same prefixes, and every warning is realpath()'s own: a stat()
        // of a prefix realpath() refused would add one here.
        $this->assertSame($record[4]['warnings'], $record[3]['warnings']);

        foreach ($record as $i => $result) {
            foreach ($result['warnings'] as $warning) {
                $this->assertStringStartsWith('realpath(): open_basedir restriction in effect', $warning, "entry {$entries[$i]}");
            }
        }

        $this->assertSame(['files' => [], 'missing' => [$control]], array_diff_key($record[4], ['warnings' => true]));
        $this->assertSame(
            is_dir($miscased) ? ['files' => $appFiles, 'missing' => []] : ['files' => [], 'missing' => [$miscased]],
            array_diff_key($record[3], ['warnings' => true])
        );
    }

    /**
     * <T>/proj/app/{Http/Controllers/C.php, Providers/P.php}.
     */
    private function caseFixture(): string
    {
        $t = $this->testDir;
        mkdir($t . '/proj/app/Http/Controllers', 0777, true);
        mkdir($t . '/proj/app/Providers');
        file_put_contents($t . '/proj/app/Http/Controllers/C.php', "<?php\n");
        file_put_contents($t . '/proj/app/Providers/P.php', "<?php\n");

        return $t;
    }

    private function requireCaseInsensitive(string $t): void
    {
        if (! is_dir($t . '/PROJ')) {
            $this->markTestSkipped('The filesystem is case-sensitive: PROJ is not proj.');
        }
    }

    /**
     * open_basedir makes realpath() warn for a path outside it, and Laravel's
     * HandleExceptions turns that warning into an exception that fails the
     * analyzer. The pre-#96 walk never called realpath(), so '/usr/lib' next
     * to 'app' used to pass quietly - it must still.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRealpathStaysQuietUnderOpenBasedir(): void
    {
        $project = $this->testDir . '/project';
        $this->dotSegmentAnalyzer([]); // builds the fixture
        // The temp dir must stay reachable: PHPUnit hands the child's result
        // back through a file there. /usr/lib is outside either way.
        $tmp = sys_get_temp_dir();
        ini_set('open_basedir', implode(PATH_SEPARATOR, [dirname(__DIR__, 3), $tmp, (string) realpath($tmp)]));

        // The isolated child starts with E_WARNING masked out of
        // error_reporting(); a Laravel app runs with E_ALL.
        error_reporting(E_ALL);

        // Shaped like Laravel's HandleExceptions::handleError(): it throws for
        // any warning that error_reporting() still covers, so only an '@'d
        // call - which masks error_reporting() for its duration - gets past.
        set_error_handler(static function (int $severity, string $message): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }

            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $analyzer = $this->dotSegmentAnalyzer(['app/Http', '/usr/lib', '/usr/lib/missing', $project . '/app/A.php']);

            $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($analyzer));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * proj/app/{A.php, Http/Controllers/C.php, Legacy/L.php}, with
     * proj/applink -> proj/app, link and link2 -> proj, and
     * elsewhere/inlink -> proj/app.
     */
    private function linkFixture(): string
    {
        $t = $this->testDir;
        mkdir($t . '/proj/app/Http/Controllers', 0777, true);
        mkdir($t . '/proj/app/Legacy');
        mkdir($t . '/elsewhere');
        file_put_contents($t . '/proj/app/A.php', "<?php\n");
        file_put_contents($t . '/proj/app/Http/Controllers/C.php', "<?php\n");
        file_put_contents($t . '/proj/app/Legacy/L.php', "<?php\n");
        symlink($t . '/proj/app', $t . '/proj/applink');
        symlink($t . '/proj', $t . '/link');
        symlink($t . '/proj', $t . '/link2');
        symlink($t . '/proj/app', $t . '/elsewhere/inlink');

        return $t;
    }

    /**
     * Symlinks must go before tearDown(): its recursive delete follows a
     * directory link and then cannot rmdir() it.
     */
    private function removeLinkFixture(string $t): void
    {
        foreach (['/proj/applink', '/link', '/link2', '/elsewhere/inlink'] as $link) {
            unlink($t . $link);
        }
    }

    /**
     * @return array<string>
     */
    private function linkScan(string $base, string $path): array
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setPaths([$path]);
        $analyzer->setExcludePatterns(['applink/Legacy/*']);

        return $this->relativePhpFiles($analyzer);
    }

    public function testRepeatedSeparatorsInAnAbsolutePathReportCleanLocations(): void
    {
        $project = $this->testDir . '/project';

        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer(['/' . $project . '/app'])));
        $this->assertSame(['app/A.php', 'app/Http/H.php'], $this->relativePhpFiles($this->dotSegmentAnalyzer([$project . '//app'])));
    }

    public function testRemainderUnderBaseComparesOnSegmentBoundaries(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'remainderUnderBase');

        $cases = [
            ['/p/app', '/p', 'app'],
            ['/p', '/p', ''],
            ['/p/', '/p', ''],
            ['/p/./a//b/.', '/p', 'a/b'],
            // '..' is only claimed through realpath(), which these do not resolve.
            ['/p/app/../x', '/p', null],
            ['/p/..', '/p', null],
            ['/proj/x', '/p', null],
            ['/app', '/p', null],
            ['/', '/p', null],
            // A root base claims nothing: joining onto it already answers the path.
            ['/shieldci-missing-96/x', '/', null],
            ['/shieldci-missing-96/x', '/shieldci-missing-base-96', null],
            // A relative base is left alone, or base '0' would rewrite '0/x' to 'x'.
            ['0/x', '0', null],
            // Windows shapes: the same comparison once separators are normalised.
            ['C:\\app\\src', 'C:\\app', 'src'],
            ['C:/app/src', 'C:\\app', 'src'],
            ['C:\\app', 'C:\\app\\', ''],
            ['C:\\application\\src', 'C:\\app', null],
            ['C:app\\src', 'C:\\app', null],
            // A UNC entry starts with '\', a separator on Windows only (#242):
            // see testRemainderUnderBaseReadsALeadingBackslashAsASeparatorOnWindowsOnly.
        ];

        foreach ($cases as [$path, $base, $expected]) {
            $this->assertSame($expected, $method->invoke(null, $path, $base), "remainderUnderBase('{$path}', '{$base}')");
        }
    }

    public function testTreatsZeroAsARealBasePath(): void
    {
        // '0' is falsy, so getFilesToAnalyze()'s `$this->basePath ?` and
        // getEnvironment()'s empty() both read it as "no base path at all".
        $zeroDir = $this->testDir . '/0';
        mkdir($zeroDir);
        file_put_contents($zeroDir . '/Zero.php', "<?php\nclass Zero {}\n");
        file_put_contents($zeroDir . '/.env', "APP_ENV=staging\n");

        $cwd = getcwd();
        chdir($this->testDir);
        $GLOBALS['__shieldci_test_config'] = [];

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('0');

            $this->assertSame(['0/Zero.php'], $analyzer->getPhpFilesPublic());
            $this->assertSame('staging', $analyzer->exposedGetEnvironment());
        } finally {
            unset($GLOBALS['__shieldci_test_config']);
            chdir($cwd === false ? $this->testDir : $cwd);
        }
    }

    // =========================================================================
    // Overlapping analyzed paths - ShieldCI/analyzers-core#97
    //
    // Each setPaths() entry used to be walked on its own, so two entries that
    // reach the same file yielded it twice and every issue in it was reported
    // twice. The walk now yields each pathname once, first-seen order.
    // =========================================================================

    public function testANestedEntryDoesNotYieldItsFilesTwice(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'app/Http']);

        $expected = [$project . '/app/Http/Controllers/C.php', $project . '/app/Providers/P.php'];

        $this->assertSame($expected, $this->sortedPhpFiles($analyzer));
        $this->assertSame($expected, $this->pathnamesOf($analyzer->getFilesToAnalyzePublic()));
    }

    public function testRelativeAndAbsoluteSpellingsOfOneEntryYieldEachFileOnce(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', $project . '/app']);

        $this->assertSame(
            [$project . '/app/Http/Controllers/C.php', $project . '/app/Providers/P.php'],
            $this->sortedPhpFiles($analyzer)
        );
    }

    public function testARepeatedEntryYieldsEachFileOnce(): void
    {
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->overlapAnalyzer(['app', 'app'])));
    }

    public function testATrailingSlashEntryYieldsEachFileOnce(): void
    {
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->overlapAnalyzer(['app/', 'app'])));
    }

    public function testADotSlashEntryYieldsEachFileOnce(): void
    {
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->overlapAnalyzer(['app', './app'])));
    }

    public function testAFileEntryInsideADirectoryEntryYieldsTheFileOnce(): void
    {
        $analyzer = $this->overlapAnalyzer(['app/Http/Controllers/C.php', 'app']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
    }

    public function testOverlappingEntriesKeepFirstSeenOrder(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers', 'app']);

        $this->assertSame(
            [$project . '/app/Providers/P.php', $project . '/app/Http/Controllers/C.php'],
            $analyzer->getPhpFilesPublic()
        );
    }

    public function testAnUnreadableRootGivenWithATrailingSlashIsRecordedOnce(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Providers/', 'app']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testASingleEntryStillYieldsEveryFileOnce(): void
    {
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->overlapAnalyzer(['app'])));
    }

    public function testNonOverlappingEntriesStillYieldBothTrees(): void
    {
        $analyzer = $this->overlapAnalyzer(['app/Http', 'app/Providers']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
    }

    public function testOverlappingEntriesStillHonourExcludes(): void
    {
        $project = $this->unreadableProject();

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'app/Http']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $this->assertSame([$project . '/app/Providers/P.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAnInteriorDoubleSlashEntryYieldsEachFileOnce(): void
    {
        $analyzer = $this->overlapAnalyzer(['app', 'app//Http']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
    }

    public function testAnInteriorDoubleSlashFileEntryYieldsTheFileOnce(): void
    {
        $analyzer = $this->overlapAnalyzer(['app', 'app/Providers//P.php']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
    }

    public function testAnUnreadableRootGivenWithAnInteriorDoubleSlashIsRecordedOnce(): void
    {
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'app//Providers']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnInteriorDoubleSlashEntryHonoursRelativeExcludes(): void
    {
        // Whichever entry comes first, its spelling is the one yielded, so the
        // root itself must be clean: 'app//Http/...' slipped past 'app/Http/*'.
        $project = $this->testDir . '/unreadable-project';

        foreach ([['app', 'app//Http'], ['app//Http', 'app']] as $paths) {
            $analyzer = $this->overlapAnalyzer($paths);
            $analyzer->setExcludePatterns(['app/Http/*']);

            $this->assertSame([$project . '/app/Providers/P.php'], $analyzer->getPhpFilesPublic(), implode(', ', $paths));

            $this->recursiveDelete($project);
        }
    }

    public function testABaseWithAnInteriorDoubleSlashKeepsExcludesAndRelativePaths(): void
    {
        // setBasePath() stores the base as given. Cleaning the joined root
        // folded the base too, so yielded paths stopped starting with it and
        // relative excludes and locations silently stopped applying.
        $project = $this->unreadableProject();
        $base = dirname($project) . '//' . basename($project);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setPaths(['app']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertSame([$base . '/app/Providers/P.php'], $files);
        $this->assertSame('app/Providers/P.php', $analyzer->getRelativePathPublic($files[0]));
    }

    public function testABaseWithAnInteriorDoubleSlashDedupsOverlappingEntries(): void
    {
        $project = $this->unreadableProject();
        $base = dirname($project) . '//' . basename($project);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setPaths(['app', 'app//Http', $base . '/app']);

        $files = $analyzer->getPhpFilesPublic();
        sort($files);

        $this->assertSame([$base . '/app/Http/Controllers/C.php', $base . '/app/Providers/P.php'], $files);
    }

    public function testABaseWithLeadingSeparatorsKeepsExcludesAndRelativePaths(): void
    {
        $project = $this->unreadableProject();
        $base = '//' . $project;

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setPaths(['app']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $files = $analyzer->getPhpFilesPublic();

        $this->assertSame([$base . '/app/Providers/P.php'], $files);
        $this->assertSame('app/Providers/P.php', $analyzer->getRelativePathPublic($files[0]));
    }

    public function testABaseWithAnInteriorDoubleSlashStillHidesAnExcludedUnreadableDirectory(): void
    {
        // recordUnreadablePath() probes the excludes with the relative path,
        // which only exists while the root still starts with the stored base.
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');
        $base = dirname($project) . '//' . basename($project);

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setPaths(['app']);
        $analyzer->setExcludePatterns(['app/Providers/*']);

        $this->assertSame([$base . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testAPosixBackslashDirectoryNameIsStillScanned(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $project = $this->testDir . '/backslash-project';
        mkdir($project . '/weird\\', 0777, true);
        mkdir($project . '/weird');
        file_put_contents($project . '/weird\\/W.php', "<?php\n");
        file_put_contents($project . '/weird/Other.php', "<?php\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['weird\\']);

        $this->assertSame([$project . '/weird\\/W.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAbsoluteEntriesWithStraySeparatorsYieldEachFileOnce(): void
    {
        $project = $this->testDir . '/unreadable-project';

        foreach ([$project . '//app', $project . '/app/', $project . '//app//'] as $entry) {
            $analyzer = $this->overlapAnalyzer(['app', $entry]);

            $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer), $entry);

            $this->recursiveDelete($project);
        }
    }

    public function testAnEntryEndingInSlashNewlineScansTheNewlineDirectory(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A newline is not allowed in a Windows file name.');
        }

        // "app/\n" names the directory "\n" inside app/. A trim anchored with
        // a bare '$' also matched before that newline and walked "app\n".
        $project = $this->testDir . '/newline-project';
        mkdir($project . "/app/\n", 0777, true);
        file_put_contents($project . "/app/\n/N.php", "<?php\n");
        file_put_contents($project . "/app\n", "<?php\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(["app/\n"]);

        $this->assertSame([$project . "/app/\n/N.php"], $this->pathnamesOf($analyzer->getFilesToAnalyzePublic()));
    }

    public function testADriveShapedPosixEntryWithATrailingSlashIsRecordedOnce(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('C:/ is a drive root on Windows.');
        }

        // On POSIX 'C:' is an ordinary directory name, so 'C:/' is trimmed
        // like any other trailing slash.
        $project = $this->unreadableProject();
        mkdir($project . '/C:');
        $this->lock($project . '/C:');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['C:/', 'C:']);

        $analyzer->getPhpFilesPublic();

        $this->assertSame([$project . '/C:'], $analyzer->getUnreadablePathsPublic());
    }

    public function testNormaliseEntryCleansSeparatorsWithoutEmptyingARoot(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'normaliseEntry');

        // [entry, windows, expected]
        $cases = [
            ['app/', false, 'app'],
            ['app', false, 'app'],
            ['/p/app//', false, '/p/app'],
            ['/p//app///Http', false, '/p/app/Http'],
            ['/', false, '/'],
            ['//', false, '//'],
            ['', false, ''],
            // A backslash is a filename byte on POSIX: neither interior nor
            // trailing ones are separators there.
            ['/p/a\\\\b', false, '/p/a\\\\b'],
            ['/p/x\\', false, '/p/x\\'],
            ['weird\\', false, 'weird\\'],
            ['app/\\', false, 'app/\\'],
            // A leading pair is kept (a UNC root on Windows), extra ones folded.
            ['//server//share/', false, '//server/share'],
            ['///p', false, '//p'],
            ['app\\', true, 'app'],
            ['C:\\proj\\app\\', true, 'C:\\proj\\app'],
            ['C:\\proj/\\app//Http', true, 'C:\\proj/app/Http'],
            ['C:/proj/app/\\', true, 'C:/proj/app'],
            ['\\\\server\\\\share\\', true, '\\\\server\\share'],
            ['\\', true, '\\'],
            ['C:\\', true, 'C:\\'],
            ['C:/', true, 'C:/'],
            // An extended-length or device prefix names a root the same way.
            ['\\\\?\\C:\\', true, '\\\\?\\C:\\'],
            ['\\\\?\\c:\\\\', true, '\\\\?\\c:\\'],
            ['//?/C:/', true, '//?/C:/'],
            ['\\\\.\\C:\\', true, '\\\\.\\C:\\'],
            ['\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}\\', true, '\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}\\'],
            ['\\\\?\\C:\\proj\\', true, '\\\\?\\C:\\proj'],
            ['\\\\?\\C:', true, '\\\\?\\C:'],
            ['\\\\server\\share\\', true, '\\\\server\\share'],
            ['\\\\?\\UNC\\server\\share\\', true, '\\\\?\\UNC\\server\\share'],
            ['Volume{b75e2c83-0000-0000-0000-602f00000000}\\', true, 'Volume{b75e2c83-0000-0000-0000-602f00000000}'],
            ["C:\n\\", true, "C:\n"],
            ['\\\\?\\C:\\', false, '\\\\?\\C:\\'],
            ['//?/C:/', false, '//?/C:'],
            // A drive root only exists on Windows: on POSIX 'C:' is a name.
            ['C:/', false, 'C:'],
            ['app/C:/', false, 'app/C:'],
            // '$' would also match before a final newline, which is a
            // filename byte on POSIX.
            ["app/\n", false, "app/\n"],
            ["app//\n", false, "app/\n"],
        ];

        foreach ($cases as [$path, $windows, $expected]) {
            $this->assertSame(
                $expected,
                $method->invoke(null, $path, $windows),
                sprintf("normaliseEntry('%s', %s)", $path, $windows ? 'windows' : 'posix')
            );
        }
    }

    public function testPathKeyFoldsBackslashesOnWindowsOnly(): void
    {
        // RecursiveDirectoryIterator joins with DIRECTORY_SEPARATOR, scan roots
        // are joined with '/': on Windows one file reached from 'app' and from
        // 'app/Http' arrives spelled two ways.
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'pathKey');

        $this->assertSame(
            $method->invoke(null, 'C:\\proj/app\\Http\\Controllers\\C.php', true),
            $method->invoke(null, 'C:\\proj/app/Http\\Controllers\\C.php', true)
        );
        $this->assertSame('C:/proj/app/Http/C.php', $method->invoke(null, 'C:\\proj/app\\Http\\C.php', true));

        // On POSIX 'a\b.php' is one file name and must not collide with 'a/b.php'.
        $this->assertSame('/p/a\\b.php', $method->invoke(null, '/p/a\\b.php', false));
        $this->assertNotSame(
            $method->invoke(null, '/p/a/b.php', false),
            $method->invoke(null, '/p/a\\b.php', false)
        );
    }

    // =========================================================================
    // Entries differing only in case - ShieldCI/analyzers-core#104
    //
    // On a case-insensitive filesystem (APFS, NTFS) 'app' and 'App' name one
    // directory, but each entry was walked under its typed spelling, so every
    // file came out twice and an 'app/Http/*' exclude missed the 'App/...'
    // copies. The cases that need such a filesystem skip elsewhere; CI runs
    // on a case-sensitive one, where the rest still pin the helpers down.
    // =========================================================================

    public function testCaseVariantEntriesYieldEachFileOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['app', 'App']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
        $this->assertSame($this->overlapExpected(), $this->pathnamesOf($analyzer->getFilesToAnalyzePublic()));
    }

    public function testCaseVariantEntriesYieldEachFileOnceWhicheverComesFirst(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->caseAnalyzer(['App', 'app'])));
    }

    public function testANestedCaseVariantEntryYieldsEachFileOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->caseAnalyzer(['app', 'App/Http'])));
    }

    public function testAMiscasedEntryAloneYieldsTheOnDiskSpelling(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->caseAnalyzer(['App'])));
    }

    public function testRelativeExcludesApplyToMiscasedEntries(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $provider = [$this->testDir . '/unreadable-project/app/Providers/P.php'];

        foreach ([['app', 'App'], ['App', 'app'], ['App'], ['APP/http', 'app/providers']] as $paths) {
            $analyzer = $this->caseAnalyzer($paths);
            $analyzer->setExcludePatterns(['app/Http/*']);

            $this->assertSame($provider, $analyzer->getPhpFilesPublic(), implode(', ', $paths));
        }
    }

    public function testAMiscasedFileEntryYieldsTheFileOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['app/Providers/p.php', 'app']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
        $this->assertSame($this->overlapExpected()[1], $analyzer->getPhpFilesPublic()[0]);
    }

    public function testAMiscasedAbsoluteEntryUnderTheBaseYieldsTheOnDiskSpelling(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->testDir . '/unreadable-project';

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->caseAnalyzer([$project . '/App'])));
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->caseAnalyzer([$project . '/App', 'app'])));
    }

    public function testAMiscasedBaseIsKeptAsStored(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $this->unreadableProject();
        // Yielded paths must keep starting with the base as stored, or
        // relativeTo() misses and relative excludes stop applying.
        $base = $this->testDir . '/UNREADABLE-project';

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setPaths(['app', 'App']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $this->assertSame([$base . '/app/Providers/P.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAnUnreadableDirectoryReachedThroughCaseVariantsIsRecordedOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'App/providers']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([$project . '/app/Providers'], $analyzer->getUnreadablePathsPublic());
    }

    public function testCaseVariantsOfAMissingEntryAreRecordedOnceAsFirstConfigured(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['App/Missing', 'app/Missing']);
        $analyzer->getPhpFilesPublic();

        $this->assertSame(['App/Missing'], $analyzer->getMissingPathsPublic());
    }

    public function testAMiscasedFileEntryWithAHardLinkBesideItPicksTheCaseVariant(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $analyzer = $this->caseAnalyzer(['app/Providers/p.php', 'app']);
        $project = $this->testDir . '/unreadable-project';
        // Q.php is the same file as P.php: matching by identity alone finds
        // two names, and only P.php is the typed name in another case.
        link($project . '/app/Providers/P.php', $project . '/app/Providers/Q.php');

        // The file entry is walked first, so its pick is the first path
        // yielded: 'Q.php' here would mean the hard link was chosen.
        $files = $analyzer->getPhpFilesPublic();
        $this->assertSame($project . '/app/Providers/P.php', $files[0]);
        $this->assertSame(
            [$project . '/app/Http/Controllers/C.php', $project . '/app/Providers/P.php', $project . '/app/Providers/Q.php'],
            $this->sortedPhpFiles($analyzer)
        );
    }

    public function testAMiscasedSymlinkEntryKeepsTheLinkSpelling(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        symlink($project . '/app', $project . '/applink');

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($project);
            $analyzer->setPaths(['AppLink', 'applink']);
            $analyzer->setExcludePatterns(['applink/Http/*']);

            $this->assertSame([$project . '/applink/Providers/P.php'], $analyzer->getPhpFilesPublic());
        } finally {
            unlink($project . '/applink');
        }
    }

    public function testCaseVariantDirectoriesStayDistinctOnACaseSensitiveFilesystem(): void
    {
        if ($this->isCaseInsensitiveFilesystem()) {
            $this->markTestSkipped('needs a case-sensitive filesystem, where App and app can sit side by side');
        }

        $project = $this->unreadableProject();
        mkdir($project . '/App');
        file_put_contents($project . '/App/U.php', "<?php\n");

        $both = [$project . '/App/U.php', $project . '/app/Http/Controllers/C.php', $project . '/app/Providers/P.php'];

        $this->assertSame($both, $this->sortedPhpFiles($this->caseAnalyzer(['app', 'App'])));
        $this->assertSame([$project . '/App/U.php'], $this->caseAnalyzer(['App'])->getPhpFilesPublic());
    }

    public function testAMiscasedEntryNamesNothingOnACaseSensitiveFilesystem(): void
    {
        if ($this->isCaseInsensitiveFilesystem()) {
            $this->markTestSkipped('needs a case-sensitive filesystem');
        }

        $analyzer = $this->caseAnalyzer(['App', 'app/providers']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame(['App', 'app/providers'], $analyzer->getMissingPathsPublic());
    }

    public function testOnDiskSpellingLeavesWhatItCannotMatchAsTyped(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $project = $this->unreadableProject();

        // [base, full path, expected]
        $cases = [
            // The base itself, and anything not under it, is never touched.
            [$project, $project, $project],
            [$project, $this->testDir . '/src', $this->testDir . '/src'],
            // Already on-disk spelling.
            [$project, $project . '/app/Http/Controllers', $project . '/app/Http/Controllers'],
            [$project . '/', $project . '/app/Providers/P.php', $project . '/app/Providers/P.php'],
            // A segment that names nothing keeps itself and the rest as typed.
            [$project, $project . '/app/Nope/Deeper', $project . '/app/Nope/Deeper'],
            // A '..' segment stops the respelling: it and the rest stay as typed.
            [$project, $project . '/app/../app/Http', $project . '/app/../app/Http'],
            // A root base: every path is under it.
            ['/', $this->testDir, $this->testDir],
        ];

        foreach ($cases as [$base, $path, $expected]) {
            $this->assertSame($expected, $method->invoke(new ConcreteFileAnalyzer(), $base, $path, false), "onDiskSpelling('{$base}', '{$path}')");
        }
    }

    public function testOnDiskSpellingKeepsTheTypedRestBelowAnUnreadableDirectory(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $project = $this->unreadableProject();
        $this->lock($project . '/app');

        $this->assertSame($project . '/app/providers', $method->invoke(new ConcreteFileAnalyzer(), $project, $project . '/app/providers', false));
    }

    public function testOnDiskSpellingRewritesMiscasedSegments(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $project = $this->unreadableProject();

        $this->assertSame($project . '/app/Http', $method->invoke(new ConcreteFileAnalyzer(), $project, $project . '/APP/hTTP', false));
        $this->assertSame($project . '/app/Nope/x', $method->invoke(new ConcreteFileAnalyzer(), $project, $project . '/App/Nope/x', false));
        // Nothing at or past a '.' or '..' is listed or respelled.
        $this->assertSame($project . '/app/../APP', $method->invoke(new ConcreteFileAnalyzer(), $project, $project . '/App/../APP', false));
        // On Windows '\' separates too, and is kept where it was typed. On
        // POSIX 'App\Http' is one name, which does not exist.
        $this->assertSame($project . '/app\\Http', $method->invoke(new ConcreteFileAnalyzer(), $project, $project . '/App\\HTTP', true));
        $this->assertSame($project . '/App\\HTTP', $method->invoke(new ConcreteFileAnalyzer(), $project, $project . '/App\\HTTP', false));
    }

    public function testListedSpellingPicksTheOneSameFileName(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        // Stands in for lstat(): the name's file identity, null when it
        // cannot be stat'ed. 'APP' and 'app' are one file here, as on a
        // case-insensitive filesystem.
        $identities = ['app' => '1:10', 'APP' => '1:10', 'App' => '1:10', 'P.php' => '1:20', 'p.php' => '1:20', 'Q.php' => '1:20', 'x' => '1:30', 'É' => '1:40', 'é' => '1:40', 'y' => '1:40', 'Ω' => '1:50', 'v' => '1:50', 'w' => '1:50'];
        $identity = static fn (string $name): ?string => $identities[$name] ?? null;
        // A host whose lstat() leaves ino at 0 (older Windows builds): every
        // name looks like the same file, so the name has to decide.
        $blind = static fn (string $name): ?string => in_array(strtolower($name), ['.', '..', 'app', 'apple', 'p.php'], true) ? '1:0' : null;

        // [segment, listing, identity, expected]
        $cases = [
            ['app', ['.', '..', 'app', 'x'], $identity, 'app'],
            // On a case-sensitive filesystem a listed name is never folded.
            ['App', ['.', '..', 'app', 'App'], $identity, 'App'],
            ['APP', ['.', '..', 'app', 'x'], $identity, 'app'],
            // Same file under two names (a hard link): the case variant wins.
            ['p.php', ['.', '..', 'P.php', 'Q.php'], $identity, 'P.php'],
            // Same file under names that are no case variant: unsure.
            ['Ω', ['.', '..', 'v', 'w'], $identity, null],
            // Where one is a Unicode case variant that lowercases alike,
            // it wins (#194): 'É' is not listed, so the volume folded it to
            // one of the file's names, and only 'é' is its case.
            ['É', ['.', '..', 'é', 'y'], $identity, 'é'],
            // Unique by identity even where ASCII folding cannot see it.
            ['É', ['.', '..', 'é', 'x'], $identity, 'é'],
            // The typed name cannot be stat'ed: missing, or behind a
            // directory that cannot be searched.
            ['nope', ['.', '..', 'app'], $identity, null],
            // It can, but no listed name is that file (an unreadable parent
            // lists nothing).
            ['x', [], $identity, null],
            ['APP', ['.', '..', 'P.php'], $identity, null],
            ['APP', ['.', '..', 'app', 'apple'], $blind, 'app'],
            ['p.php', ['.', '..', 'app', 'apple'], $blind, null],
            // An empty segment is never matched, though '.' is its directory.
            ['', ['.', '..', 'app'], static fn (string $name): string => in_array($name, ['', '.'], true) ? '1:1' : '1:2', null],
        ];

        foreach ($cases as $i => [$segment, $listing, $fn, $expected]) {
            $this->assertSame($expected, $method->invoke(null, $segment, $listing, $fn), "case {$i}: listedSpelling('{$segment}')");
        }
    }

    public function testTheIdentityFallbackNeverStatsDotOrDotDot(): void
    {
        // '<dir>/..' may be outside open_basedir, where even file_exists()
        // warns. A stub answering null for them would hide the call, so
        // record every name asked about instead.
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $calls = [];
        $identity = static function (string $name) use (&$calls): string {
            $calls[] = $name;

            return in_array($name, ['Ω', 'x'], true) ? '1:40' : '1:' . crc32($name);
        };

        // 'Ω' has no case variant listed (#153), so only the full
        // comparison finds 'x'.
        $this->assertSame('x', $method->invoke(null, 'Ω', ['.', '..', 'é', 'x'], $identity));
        $this->assertSame(['Ω', 'é', 'x'], $calls);
    }

    public function testListedSpellingStatsOnlyTheCaseVariantsWhenOneIsTheFile(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $listing = ['.', '..', 'Target.php'];

        for ($i = 0; $i < 1000; $i++) {
            $listing[] = "f{$i}.php";
        }

        $calls = [];
        $identity = static function (string $name) use (&$calls): string {
            $calls[] = $name;

            return strcasecmp($name, 'target.php') === 0 ? '1:1' : '1:' . crc32($name);
        };

        // One lstat for the typed name, one for its one case variant - not
        // one per sibling.
        $this->assertSame('Target.php', $method->invoke(null, 'target.php', $listing, $identity));
        $this->assertSame(['target.php', 'Target.php'], $calls);
    }

    public function testFileIdentityAnswersNullOnlyForANameThatIsNotThere(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'fileIdentity');
        $project = $this->unreadableProject();
        symlink($project . '/nowhere', $project . '/dangling');

        try {
            $this->assertNull($method->invoke(null, $project . '/missing'));
            $this->assertNull($method->invoke(null, $project . '/missing/deeper'));

            $stat = lstat($project . '/app');
            $this->assertIsArray($stat);
            $this->assertSame($stat['dev'] . ':' . $stat['ino'], $method->invoke(null, $project . '/app'));
            // A dangling link names something: the link itself.
            $this->assertIsString($method->invoke(null, $project . '/dangling'));
            $this->assertNotSame($method->invoke(null, $project . '/app'), $method->invoke(null, $project . '/dangling'));
        } finally {
            unlink($project . '/dangling');
        }
    }

    public function testExcludesAlsoMatchTheTypedSpellingOfARespelledRoot(): void
    {
        // Set by hand so this runs on a case-sensitive filesystem too, where
        // no walk ever respells a root.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath('/p');
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'typedRoots'))
            ->setValue($analyzer, ['/p/app' => ['/p/App' => true, '/p/APP' => true]]);
        $typedSpellings = new \ReflectionMethod(AbstractFileAnalyzer::class, 'typedSpellings');

        $this->assertSame(['/p/App/Http/C.php', '/p/APP/Http/C.php'], $typedSpellings->invoke($analyzer, '/p/app/Http/C.php'));
        $this->assertSame(['/p/App', '/p/APP'], $typedSpellings->invoke($analyzer, '/p/app'));
        // Only on a segment boundary: 'apple.php' is not under 'app'.
        $this->assertSame([], $typedSpellings->invoke($analyzer, '/p/apple.php'));
        $this->assertSame([], $typedSpellings->invoke($analyzer, '/p/src/A.php'));

        $analyzer->setExcludePatterns(['APP/Http/*']);
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('/p/app/Http/C.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('/p/app/Providers/P.php')));

        $analyzer->setExcludePatterns(['app/Http/*']);
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('/p/app/Http/C.php')));
    }

    public function testAMissingEntryUnderAThrowingErrorHandlerIsStillRecorded(): void
    {
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/A.php', "<?php\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app', 'app/Repositories']);

        $this->withThrowingErrorHandler(function () use ($analyzer, $project): void {
            $this->assertContains($project . '/app/A.php', $analyzer->getPhpFilesPublic());
            $this->assertSame(['app/Repositories'], $analyzer->getMissingPathsPublic());
        });
    }

    public function testAnEntryBehindALockedDirectoryUnderAThrowingErrorHandlerIsStillRecorded(): void
    {
        $project = $this->unreadableProject();
        mkdir($project . '/app/Locked/Sub', 0777, true);
        $this->lock($project . '/app/Locked');

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['app/Locked/Sub']);

        $this->withThrowingErrorHandler(function () use ($analyzer, $project): void {
            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame([$project . '/app/Locked'], $analyzer->getUnreadablePathsPublic());
        });
    }

    public function testAnExcludeSpelledLikeAMiscasedEntryStillApplies(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['App']);
        $analyzer->setExcludePatterns(['App/Http/*']);

        // Excluded under the typed spelling, yielded under the on-disk one.
        $this->assertSame([$this->overlapExpected()[1]], $analyzer->getPhpFilesPublic());
    }

    public function testAnOnDiskExcludeStillAppliesToAMiscasedEntry(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['APP/HTTP', 'App/providers']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $this->assertSame([$this->overlapExpected()[1]], $analyzer->getPhpFilesPublic());
    }

    public function testAMissingMiscasedEntryExcludedInItsOwnSpellingIsNotRecorded(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['App/Missing']);
        $analyzer->setExcludePatterns(['App/Missing/*']);
        $analyzer->getPhpFilesPublic();

        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAnUnreadableDirectoryExcludedInTheEntrysSpellingIsNotRecorded(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = $this->caseAnalyzer(['App']);
        $analyzer->setExcludePatterns(['App/Providers/*']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testAnExcludeTypedInTheEntrysUnicodeNormalisationStillApplies(): void
    {
        // Gated on normalisation folding below, not on case: case-sensitive
        // APFS still folds normalisation, so this respells there too.
        $project = $this->unreadableProject();
        $nfd = "cafe\u{0301}";
        $nfc = "caf\u{00e9}";
        mkdir($project . '/' . $nfd);
        file_put_contents($project . '/' . $nfd . '/X.php', "<?php\n");

        if (! is_dir($project . '/' . $nfc)) {
            $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
        }

        $analyzer = $this->caseAnalyzer([$nfc]);
        $this->assertSame([$project . '/' . $nfd . '/X.php'], $analyzer->getPhpFilesPublic());

        $analyzer->setExcludePatterns([$nfc . '/*']);
        $this->assertSame([], $analyzer->getPhpFilesPublic());
    }

    public function testRespellingListsEachDirectoryOnce(): void
    {
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $project = $this->unreadableProject();
        $analyzer = new ConcreteFileAnalyzer();

        // As on Windows, where every segment is listed: elsewhere names the
        // volume keeps apart are not listed at all (#114).
        foreach (['app/Http', 'app/Providers', 'app/Http/Controllers'] as $entry) {
            $onDiskSpelling->invoke($analyzer, $project, $project . '/' . $entry, true);
        }

        $this->assertSame(
            [$project . '/', $project . '/app/', $project . '/app/Http/'],
            array_keys((array) $listings->getValue($analyzer))
        );
    }

    public function testTheWalkReleasesItsListings(): void
    {
        // AnalyzerManager caches analyzer instances: a listing held past the
        // walk is a whole directory kept in memory for the process's life.
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $analyzer = $this->caseAnalyzer(['app/Http/Controllers/C.php', 'app/Providers/P.php']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
        $this->assertSame([], $listings->getValue($analyzer));
    }

    public function testNothingAtOrPastADotDotSegmentIsListed(): void
    {
        // '<base>/app/..' may lie outside open_basedir, where even is_dir()
        // warns; '..' stays as typed, and so does everything after it.
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $project = $this->unreadableProject();
        $analyzer = new ConcreteFileAnalyzer();

        // As on Windows, where every segment before the '..' is listed;
        // elsewhere a name the volume keeps apart is not listed at all (#114).
        $this->assertSame($project . '/app/../app/Http', $onDiskSpelling->invoke($analyzer, $project, $project . '/app/../app/Http', true));
        $this->assertSame($project . '/./app', $onDiskSpelling->invoke($analyzer, $project, $project . '/./app', true));
        // Only the base, to find 'app': the '..' stops it before 'app/' is read.
        $this->assertSame([$project . '/'], array_keys((array) $listings->getValue($analyzer)));
    }

    /**
     * A '..' entry reaching a sibling of the base that open_basedir allows,
     * under a handler that throws even for '@'-silenced warnings: the base's
     * parent is outside open_basedir, and is_dir() on it warns.
     */
    public function testADotDotEntryStaysQuietUnderOpenBasedir(): void
    {
        $project = $this->testDir . '/proj';
        $other = $this->testDir . '/other';
        mkdir($project . '/app/Http', 0777, true);
        mkdir($other);
        file_put_contents($project . '/app/A.php', "<?php\n");
        file_put_contents($project . '/app/Http/H.php', "<?php\n");
        file_put_contents($other . '/O.php', "<?php\n");

        $this->assertSame(
            'passed: 3 files analyzed',
            $this->analyzeUnderOpenBasedir($project, ['app', '../other'], [$project, $other])['result']
        );
    }

    /**
     * An entry typed in NFC for a directory stored in NFD has no ASCII case
     * variant on disk, so it is matched by file identity - which must not
     * stat '.' or '..': '<base>/..' is outside open_basedir here.
     */
    public function testANormalisationVariantEntryStaysQuietUnderOpenBasedir(): void
    {
        $project = $this->testDir . '/proj';
        mkdir($project . "/cafe\u{0301}", 0777, true);
        file_put_contents($project . "/cafe\u{0301}/X.php", "<?php\n");

        // Gated on normalisation folding, not on case: case-sensitive APFS
        // still folds it.
        if (! is_dir($project . "/caf\u{00e9}")) {
            $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
        }

        foreach (["caf\u{00e9}", "CAF\u{00C9}"] as $entry) {
            if (! is_dir($project . '/' . $entry)) {
                continue; // 'CAFÉ' needs case folding as well
            }

            $this->assertSame('passed: 1 files analyzed', $this->analyzeUnderOpenBasedir($project, [$entry], [$project])['result'], $entry);
        }
    }

    /**
     * Run $analyzer's analyze() over $paths in a php subprocess whose
     * open_basedir allows only the repository and $allowed. Answers the
     * result as '<status>: <message>', the entries that walk recorded
     * missing, the files a second walk under the same handler yields,
     * relative to $base, and the child's whole output.
     *
     * $handler picks the error handler analyze() runs under: 'strict'
     * throws for every warning, '@'-silenced or not; 'laravel' throws only
     * for one error_reporting() lets through, as Laravel's HandleExceptions
     * does; 'none' installs none, so a warning is printed and an SPL method
     * that converts it throws instead.
     *
     * Every run also checks that the walk left nothing behind: no directory
     * listings held, and the child's own handler back in place.
     *
     * A subprocess rather than @runInSeparateProcess: that child also runs
     * tearDown(), which cannot reach the test directory once open_basedir
     * shuts it out, and would leave the fixture behind. Here the child only
     * reads; tearDown() runs in this process as usual. Xdebug is turned off
     * and startup errors kept quiet in the child (both flags are harmless
     * when no such extension is loaded), and each answer is picked out by a
     * marker, so a stray notice cannot break the comparison.
     *
     * @param  array<string>  $paths
     * @param  array<string>  $allowed
     * @param  'strict'|'laravel'|'none'  $handler
     * @param  class-string<ConcreteFileAnalyzer>  $analyzer
     * @param  array<string>  $excludes
     * @return array{result: string, missing: list<string>, files: list<string>, output: string}
     */
    private function analyzeUnderOpenBasedir(
        string $base,
        array $paths,
        array $allowed,
        string $handler = 'strict',
        string $analyzer = WalkingFileAnalyzer::class,
        array $excludes = [],
    ): array {
        $repo = dirname(__DIR__, 3);
        $basedirs = [$repo];

        // The repository is allowed wholesale for the autoloader: a fixture
        // inside it (TMPDIR set under the repo) would make the test a no-op.
        $this->assertFalse(
            str_starts_with((string) realpath($base) . '/', (string) realpath($repo) . '/'),
            'the fixture must not sit inside the repository, which open_basedir allows'
        );

        foreach ($allowed as $dir) {
            $basedirs[] = $dir;
            $basedirs[] = (string) realpath($dir);
        }

        $script = <<<'PHP'
            [, $repo, $base, $paths, $mode, $class, $excludes] = $argv;
            require $repo . '/vendor/autoload.php';
            require $repo . '/tests/Unit/Abstracts/AbstractFileAnalyzerTest.php';

            $analyzer = new $class();
            $analyzer->setBasePath($base);
            $analyzer->setPaths(json_decode($paths, true));
            $analyzer->setExcludePatterns(json_decode($excludes, true));

            error_reporting(E_ALL);
            $handler = match ($mode) {
                'strict' => static function (int $severity, string $message): bool {
                    throw new ErrorException($message, 0, $severity);
                },
                'laravel' => static function (int $severity, string $message): bool {
                    if (error_reporting() & $severity) {
                        throw new ErrorException($message, 0, $severity);
                    }

                    return false;
                },
                'none' => null,
            };

            if ($handler !== null) {
                set_error_handler($handler);
            }

            $result = $analyzer->analyze();
            $listings = (new ReflectionProperty(ShieldCI\AnalyzersCore\Abstracts\AbstractFileAnalyzer::class, 'listings'))->getValue($analyzer);
            echo "\nRESULT> ", $result->getStatus()->value, ': ', $result->getMessage(), "\n";
            echo "MISSING> ", json_encode($analyzer->getMissingPathsPublic()), "\n";
            echo "LISTINGS> ", count($listings), "\n";
            echo "HANDLER> ", set_error_handler(null) === $handler ? 'kept' : 'changed', "\n";
            restore_error_handler();

            try {
                $files = array_map(static fn (string $file): string => substr($file, strlen($base) + 1), $analyzer->getPhpFilesPublic());
                sort($files);
                echo "FILES> ", json_encode($files), "\n";
            } catch (Throwable $e) {
                echo "FILES> ", json_encode(['threw: ' . $e->getMessage()]), "\n";
            }
            PHP;

        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d', 'open_basedir=' . implode(PATH_SEPARATOR, $basedirs),
            '-d', 'display_errors=stderr',
            '-d', 'display_startup_errors=0',
            '-d', 'xdebug.mode=off',
            '-r', $script, $repo, $base, (string) json_encode($paths), $handler, $analyzer, (string) json_encode($excludes),
        ])) . ' 2>&1';

        exec($command, $output, $status);
        $all = implode("\n", $output);
        $this->assertSame(0, $status, $all);

        $answers = [];

        foreach (['RESULT', 'MISSING', 'LISTINGS', 'HANDLER', 'FILES'] as $marker) {
            $lines = array_values(preg_grep('/^' . $marker . '> /', $output) ?: []);
            $this->assertCount(1, $lines, $marker . "\n" . $all);
            $answers[$marker] = substr($lines[0], strlen($marker) + 2);
        }

        $this->assertSame('0', $answers['LISTINGS'], 'directory listings held after the walk: ' . $all);
        $this->assertSame('kept', $answers['HANDLER'], 'the walk replaced the caller\'s error handler');

        /** @var list<string> $files */
        $files = json_decode($answers['FILES'], true);
        /** @var list<string> $missing */
        $missing = json_decode($answers['MISSING'], true);

        return ['result' => $answers['RESULT'], 'missing' => $missing, 'files' => $files, 'output' => $all];
    }

    /**
     * A sibling the respelling compares by identity is a link out of
     * open_basedir: even stat()ing it warns (round 4, R1).
     */
    public function testARespelledEntryBesideALinkOutOfOpenBasedirStaysQuiet(): void
    {
        $project = $this->testDir . '/proj';
        $outside = $this->testDir . '/outside';
        mkdir($project . "/cafe\u{0301}", 0777, true);
        mkdir($outside);
        file_put_contents($project . "/cafe\u{0301}/X.php", "<?php\n");
        symlink($outside, $project . '/ext');

        try {
            if (! is_dir($project . "/caf\u{00e9}")) {
                $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
            }

            $answer = $this->analyzeUnderOpenBasedir($project, ["caf\u{00e9}"], [$project]);

            $this->assertSame('passed: 1 files analyzed', $answer['result']);
            // The one file, under the on-disk (NFD) name.
            $this->assertSame(["cafe\u{0301}/X.php"], $answer['files']);
        } finally {
            unlink($project . '/ext');
        }
    }

    /**
     * Only the analyzed directory is inside open_basedir, not the base: the
     * base cannot even be listed to respell 'app' (R2a). Runs anywhere.
     */
    public function testEntriesUnderABaseOutsideOpenBasedirStayQuiet(): void
    {
        $project = $this->unreadableProject();

        foreach ([['app'], ['app/Http', 'app/Providers']] as $paths) {
            $answer = $this->analyzeUnderOpenBasedir($project, $paths, [$project . '/app']);

            $this->assertSame('passed: 2 files analyzed', $answer['result'], implode(', ', $paths));
            $this->assertSame(['app/Http/Controllers/C.php', 'app/Providers/P.php'], $answer['files']);
        }
    }

    /**
     * An entry through a symlink whose target is only partly inside
     * open_basedir: listing the link's directory warns (R2b). Runs anywhere.
     */
    public function testAnEntryThroughALinkOutOfOpenBasedirStaysQuiet(): void
    {
        $project = $this->testDir . '/proj';
        $outside = $this->testDir . '/outside';
        mkdir($project);
        mkdir($outside . '/lib', 0777, true);
        file_put_contents($outside . '/lib/L.php', "<?php\n");
        symlink($outside, $project . '/shared');

        try {
            $answer = $this->analyzeUnderOpenBasedir($project, ['shared/lib'], [$project, $outside . '/lib']);

            $this->assertSame('passed: 1 files analyzed', $answer['result']);
            $this->assertSame(['shared/lib/L.php'], $answer['files']);
        } finally {
            unlink($project . '/shared');
        }
    }

    // =========================================================================
    // Case variants below a directory that cannot be listed -
    // ShieldCI/analyzers-core#112
    //
    // A directory at 0111 can be entered but not listed, so its names could
    // not be respelled and each variant kept its typed spelling: every file
    // below came out once per spelling, and an exclude written in one missed
    // the other's copies.
    // =========================================================================

    public function testCaseVariantEntriesBelowAnUnlistableDirectoryYieldEachFileOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0111);

        $analyzer = $this->caseAnalyzer(['app/Providers', 'app/providers']);

        $this->assertSame([$project . '/app/Providers/P.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testExcludesInEitherSpellingApplyBelowAnUnlistableDirectory(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0111);

        foreach ([['app/Providers', 'app/providers'], ['app/providers', 'app/Providers']] as $paths) {
            foreach (['app/Providers/*', 'app/providers/*'] as $exclude) {
                $analyzer = $this->caseAnalyzer($paths);
                $analyzer->setExcludePatterns([$exclude]);

                $this->assertSame([], $analyzer->getPhpFilesPublic(), implode(', ', $paths) . ' - ' . $exclude);
            }
        }
    }

    public function testCaseVariantEntriesUnderAnUnlistableBaseYieldEachFileOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project, 0111);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($this->caseAnalyzer(['app', 'App'])));

        // The base cannot be listed, so the on-disk 'app' is never read:
        // the first spelling is the one yielded, still once per file.
        $this->assertSame(
            [$project . '/App/Http/Controllers/C.php', $project . '/App/Providers/P.php'],
            $this->sortedPhpFiles($this->caseAnalyzer(['App', 'app']))
        );
    }

    public function testSegmentsBelowAnUnlistableDirectoryAreStillRespelled(): void
    {
        // Only app is unlistable: Providers lists, so 'sub' is respelled to
        // its on-disk 'Sub' whichever spelling reached Providers.
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        mkdir($project . '/app/Providers/Sub');
        file_put_contents($project . '/app/Providers/Sub/S.php', "<?php\n");
        $this->lock($project . '/app', 0111);
        $expected = [$project . '/app/Providers/Sub/S.php'];

        $this->assertSame($expected, $this->caseAnalyzer(['app/Providers/sub'])->getPhpFilesPublic());
        $this->assertSame($expected, $this->caseAnalyzer(['app/Providers/Sub', 'app/providers/sub'])->getPhpFilesPublic());
    }

    public function testAMissingEntryBesideACaseVariantBelowAnUnlistableDirectoryIsMissing(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0111);

        $analyzer = $this->caseAnalyzer(['app/Gone', 'app/Providers', 'app/providers/Gone', 'app/providers']);

        $this->assertSame([$project . '/app/Providers/P.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame(['app/Gone', 'app/providers/Gone'], $analyzer->getMissingPathsPublic());
    }

    public function testHardLinkedFilesBelowAnUnlistableDirectoryAreEachYielded(): void
    {
        // One inode under two names that are not case variants of each other:
        // two entries, never folded into one. Runs on any filesystem.
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/a.php', "<?php\n");

        if (! @link($project . '/app/a.php', $project . '/app/b.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($project . '/app', 0111);
        $analyzer = $this->caseAnalyzer(['app/a.php', 'app/b.php']);

        $this->assertSame([$project . '/app/a.php', $project . '/app/b.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAFoldBelowAnUnlistableDirectoryKeepsTheAnalysedExtension(): void
    {
        // shouldAnalyzeFile() judges '.php' byte for byte, so folding
        // 'x.php' into an earlier 'X.PHP' would drop the file: the '.php'
        // spelling is the one kept, whichever comes first (#128).
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/x.php', "<?php\n");
        $this->lock($project . '/app', 0111);

        foreach ([['app/X.PHP', 'app/x.php'], ['app/x.php', 'app/X.PHP']] as $paths) {
            $this->assertSame([$project . '/app/x.php'], $this->caseAnalyzer($paths)->getPhpFilesPublic(), implode(', ', $paths));
        }

        // The same extension is still folded: one file, once.
        $this->assertSame([$project . '/app/x.php'], $this->caseAnalyzer(['app/x.php', 'app/X.php'])->getPhpFilesPublic());
    }

    public function testCaseVariantHardLinksBelowAnUnlistableDirectoryAreNotFoldedWhereNamesKeepCase(): void
    {
        // Two names the volume keeps apart, one inode.
        $project = $this->caseSensitiveHardLinks('X.php', 'x.php');

        $this->assertSame(
            [$project . '/app/X.php', $project . '/app/x.php'],
            $this->caseAnalyzer(['app/X.php', 'app/x.php'])->getPhpFilesPublic()
        );
    }

    public function testAnUppercaseExtensionHardLinkBelowAnUnlistableDirectoryDoesNotSwallowItsLowercaseLink(): void
    {
        $project = $this->caseSensitiveHardLinks('Y.PHP', 'y.php');

        $this->assertSame([$project . '/app/y.php'], $this->caseAnalyzer(['app/Y.PHP', 'app/y.php'])->getPhpFilesPublic());
    }

    public function testAThirdCaseVariantHardLinkDoesNotMakeAVolumeLookCaseFolding(): void
    {
        // P.PHP is one more link of the file, not 'P.php' folded.
        $project = $this->caseSensitiveHardLinks('P.php', 'p.php', 'P.PHP');

        $this->assertSame(
            [$project . '/app/P.php', $project . '/app/p.php'],
            $this->caseAnalyzer(['app/P.php', 'app/p.php'])->getPhpFilesPublic()
        );

        $analyzer = $this->caseAnalyzer(['app/P.php', 'app/p.php']);
        $analyzer->setExcludePatterns(['app/P.php']);

        $this->assertSame([$project . '/app/p.php'], $analyzer->getPhpFilesPublic());
    }

    /**
     * $others hard-linked to $first under an app locked at 0111, on a
     * case-sensitive volume only.
     */
    private function caseSensitiveHardLinks(string $first, string ...$others): string
    {
        $this->requireCaseSensitiveFilesystem();
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/' . $first, "<?php\n");

        foreach ($others as $other) {
            if (! @link($project . '/app/' . $first, $project . '/app/' . $other)) {
                $this->markTestSkipped('link() is not available here');
            }
        }

        $this->lock($project . '/app', 0111);

        return $project;
    }

    public function testACaseVariantOfALaterHardLinkBelowAnUnlistableDirectoryIsFolded(): void
    {
        // 'B.php' is 'b.php', not 'a.php', though all three are one inode.
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/a.php', "<?php\n");

        if (! @link($project . '/app/a.php', $project . '/app/b.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($project . '/app', 0111);
        $analyzer = $this->caseAnalyzer(['app/a.php', 'app/b.php', 'app/B.php']);

        $this->assertSame([$project . '/app/a.php', $project . '/app/b.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAHardLinkedFileBelowAnUnlistableDirectoryIsFoldedWhenEveryCaseWasSeen(): void
    {
        // Every case of 'p.php' is typed, and q.php is a second link. On a
        // case-sensitive volume P.PHP and P.php name nothing.
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/p.php', "<?php\n");

        if (! @link($project . '/app/p.php', $project . '/app/q.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($project . '/app', 0111);

        $this->assertSame(
            [$project . '/app/p.php'],
            $this->caseAnalyzer(['app/P.PHP', 'app/p.php', 'app/P.php'])->getPhpFilesPublic()
        );
    }

    public function testCaseVariantsOfALinkToADirectoryBelowAnUnlistableDirectoryYieldEachFileOnce(): void
    {
        // lstat() sees a link, but the walk descends into a directory, so
        // the extension-like '.D' does not keep the spellings apart. On a
        // case-sensitive volume 'lib.d' names nothing.
        $project = $this->unreadableProject();
        mkdir($project . '/real');
        file_put_contents($project . '/real/R.php', "<?php\n");

        if (! @symlink('../real', $project . '/app/Lib.D')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            $this->lock($project . '/app', 0111);

            $this->assertSame(
                [$project . '/app/Lib.D/R.php'],
                $this->caseAnalyzer(['app/Lib.D', 'app/lib.d'])->getPhpFilesPublic()
            );
        } finally {
            // Removed here: the cleanup would follow it into real.
            chmod($project . '/app', 0755);
            unlink($project . '/app/Lib.D');
        }
    }

    public function testAnUnlistedSpellingFoldsByWhatTheNameIs(): void
    {
        // Runs on any volume: each call is handed the stat of a name already
        // seen, as a case-insensitive volume would answer for its variant.
        $dir = $this->testDir . '/src';
        mkdir($dir . '/Sub');
        mkdir($dir . '/Other');
        $spelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'unlistedSpelling');
        $analyzer = new ConcreteFileAnalyzer();
        $stat = static fn (string $name): array => lstat($dir . '/' . $name) ?: [];

        // A directory has one name.
        $this->assertSame('Sub', $spelling->invoke($analyzer, $dir, 'Sub', $stat('Sub')));
        $this->assertSame('Sub', $spelling->invoke($analyzer, $dir, 'Other', $stat('Sub')));

        // So does a file with one link, its extension's case included
        // (#128).
        $this->assertSame('File1.php', $spelling->invoke($analyzer, $dir, 'File1.php', $stat('File1.php')));
        $this->assertSame('File1.php', $spelling->invoke($analyzer, $dir, 'FILE1.php', $stat('File1.php')));
        $this->assertSame('File1.php', $spelling->invoke($analyzer, $dir, 'File1.PHP', $stat('File1.php')));

        // The spelling shouldAnalyzeFile() analyses wins: an entry's '.php'
        // takes over from an earlier entry's '.PHP', for the entries before
        // it too ($unlistedRespelled) and the spellings after it. A pattern
        // never re-spells an entry: it adopts the entry's spelling.
        $entries = new ConcreteFileAnalyzer();
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'unlistedRespelled');
        $this->assertSame('File2.PHP', $spelling->invoke($entries, $dir, 'File2.PHP', $stat('File2.php'), true));
        $this->assertSame('File2.PHP', $spelling->invoke($entries, $dir, 'file2.PHP', $stat('File2.php'), true));
        $this->assertFalse($respelled->getValue($entries));
        $this->assertSame('file2.php', $spelling->invoke($entries, $dir, 'file2.php', $stat('File2.php'), true));
        $this->assertTrue($respelled->getValue($entries));
        $this->assertSame('file2.php', $spelling->invoke($entries, $dir, 'File2.PHP', $stat('File2.php'), true));
        $this->assertSame('file2.php', $spelling->invoke($entries, $dir, 'File2.php', $stat('File2.php'), true));

        // Not only 'php': any lowercase extension takes over, since a
        // consumer's own byte-exact test ('js') is written that way. Two
        // lowercase extensions keep the first.
        file_put_contents($dir . '/app.js', "x\n");
        $js = new ConcreteFileAnalyzer();
        $this->assertSame('App.JS', $spelling->invoke($js, $dir, 'App.JS', $stat('app.js'), true));
        $this->assertSame('app.js', $spelling->invoke($js, $dir, 'app.js', $stat('app.js'), true));
        $this->assertSame('app.js', $spelling->invoke($js, $dir, 'APP.js', $stat('app.js'), true));

        $patterns = new ConcreteFileAnalyzer();
        $this->assertSame('File2.PHP', $spelling->invoke($patterns, $dir, 'File2.PHP', $stat('File2.php'), true));
        $this->assertSame('File2.PHP', $spelling->invoke($patterns, $dir, 'File2.php', $stat('File2.php')));
        $this->assertFalse($respelled->getValue($patterns));

        // A file with more links folds only to a case variant, and only
        // where the volume folds case.
        $this->assertTrue(link($dir . '/File1.php', $dir . '/Link.php'));
        $this->assertSame('Link.php', $spelling->invoke($analyzer, $dir, 'Link.php', $stat('Link.php')));
        $this->assertSame(
            $this->isCaseInsensitiveFilesystem() ? 'Link.php' : 'link.php',
            $spelling->invoke($analyzer, $dir, 'link.php', $stat('Link.php'))
        );
    }

    public function testWhetherAVolumeFoldsCaseIsAskedOfADirectory(): void
    {
        $folds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');

        $this->assertSame($this->isCaseInsensitiveFilesystem(), $folds->invoke(null, $this->testDir . '/src'));
        // The nearest lettered segment answers for those without letters.
        mkdir($this->testDir . '/src/1');
        $this->assertSame($this->isCaseInsensitiveFilesystem(), $folds->invoke(null, $this->testDir . '/src/1'));
        // With no lettered segment there is nothing to ask: no fold.
        $this->assertFalse($folds->invoke(null, '/1/2'));
    }

    public function testNonAsciiVariantsBelowAnUnlistableDirectoryYieldEachFileOnce(): void
    {
        $project = $this->unreadableProject();
        mkdir($project . "/app/\u{00c9}t\u{00e9}");
        file_put_contents($project . "/app/\u{00c9}t\u{00e9}/E.php", "<?php\n");
        mkdir($project . "/app/cafe\u{0301}");
        file_put_contents($project . "/app/cafe\u{0301}/C.php", "<?php\n");

        if (! is_dir($project . "/app/\u{00e9}t\u{00e9}") || ! is_dir($project . "/app/caf\u{00e9}")) {
            $this->markTestSkipped('needs a filesystem that folds Unicode case and normalisation (APFS)');
        }

        $this->lock($project . '/app', 0111);

        $this->assertSame(
            [$project . "/app/\u{00c9}t\u{00e9}/E.php"],
            $this->caseAnalyzer(["app/\u{00c9}t\u{00e9}", "app/\u{00e9}t\u{00e9}"])->getPhpFilesPublic()
        );
        $this->assertSame(
            [$project . "/app/cafe\u{0301}/C.php"],
            $this->caseAnalyzer(["app/cafe\u{0301}", "app/caf\u{00e9}"])->getPhpFilesPublic()
        );
    }

    // =========================================================================
    // Folding below an unlistable directory, continued -
    // ShieldCI/analyzers-core#127, #128, #129
    //
    // Whether two case variants of a hard-linked file are one name was asked
    // of the nearest lettered segment of the path as given: never under a
    // relative base with no separator ('proj'), and of the wrong volume
    // through a link or below a mount point. And a file's extension-only
    // case variants were never folded, so a walk met the file twice.
    // =========================================================================

    public function testHardLinkedCaseVariantsUnderABaseWithNoSeparatorYieldOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $cwd = (string) getcwd();
        $project = $this->testDir . '/proj';
        mkdir($project);
        file_put_contents($project . '/A.php', "<?php\n");

        if (! @link($project . '/A.php', $project . '/twin.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($project, 0111);
        chdir($this->testDir);

        try {
            foreach (['proj', './proj'] as $base) {
                $analyzer = new ConcreteFileAnalyzer();
                $analyzer->setBasePath($base)->setPaths(['A.php', 'a.php']);

                $this->assertSame([$base . '/A.php'], $analyzer->getPhpFilesPublic(), $base);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testCaseVariantHardLinksUnderABaseWithNoSeparatorStayApartWhereNamesKeepCase(): void
    {
        $project = $this->caseSensitiveHardLinks('X.php', 'x.php');
        $cwd = (string) getcwd();
        chdir($project);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('app')->setPaths(['X.php', 'x.php']);

            $this->assertSame(['app/X.php', 'app/x.php'], $analyzer->getPhpFilesPublic());
        } finally {
            chdir($cwd);
        }
    }

    public function testWhetherAVolumeFoldsCaseIsAskedOfARelativeDirectoryWithNoSeparator(): void
    {
        $folds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');
        $cwd = (string) getcwd();
        chdir($this->testDir);

        try {
            $this->assertSame($this->isCaseInsensitiveFilesystem(), $folds->invoke(null, 'src'));
        } finally {
            chdir($cwd);
        }
    }

    public function testWhetherAVolumeFoldsCaseIsAskedOfTheVolumeALinkLeadsTo(): void
    {
        // $device stands in for a mount at '<T>/mnt': it and everything
        // below it on a volume of their own. The name 'mnt' is stored on the
        // volume above, so it cannot answer for the one below, where '1' has
        // no letter. Runs on any volume; folds only where the temp
        // directory folds.
        $folds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');
        $insensitive = $this->isCaseInsensitiveFilesystem();
        mkdir($this->testDir . '/mnt/1', 0777, true);
        mkdir($this->testDir . '/real');

        if (! @symlink($this->testDir . '/mnt/1', $this->testDir . '/app') || ! @symlink($this->testDir . '/real', $this->testDir . '/1')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            $mount = (string) realpath($this->testDir . '/mnt');
            $device = static fn (string $path): int => $path === $mount || str_starts_with($path, $mount . '/') ? 2 : 1;

            $this->assertFalse($folds->invoke(null, $this->testDir . '/mnt/1', $device));
            // The link's own name is on the volume above too.
            $this->assertFalse($folds->invoke(null, $this->testDir . '/app', $device));
            // A link with no letter answers for the lettered directory it
            // leads to.
            $this->assertSame($insensitive, $folds->invoke(null, $this->testDir . '/1', $device));
            // One volume: the nearest lettered segment answers.
            $this->assertSame($insensitive, $folds->invoke(null, $this->testDir . '/app'));
            $this->assertSame($insensitive, $folds->invoke(null, $this->testDir . '/mnt/1'));
            // Nothing to resolve: no fold. The root, with no lettered name
            // of its own, asks a lettered directory it holds (#280), which
            // testTheRootAnswersForItselfWhereNoAncestorHasALetter checks.
            $this->assertFalse($folds->invoke(null, $this->testDir . '/gone'));
        } finally {
            // Removed here: the cleanup would follow them.
            @unlink($this->testDir . '/app');
            @unlink($this->testDir . '/1');
        }
    }

    public function testHardLinksOfALinkDoNotMakeAVolumeLookCaseFolding(): void
    {
        // 'LNK' and 'lnk' are two names of one link on a case-sensitive
        // volume: the directory it leads to answers, and 'real' has no
        // other case there.
        $this->requireCaseSensitiveFilesystem();
        $folds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');
        mkdir($this->testDir . '/real');
        mkdir($this->testDir . '/x');

        if (! @symlink($this->testDir . '/real', $this->testDir . '/x/LNK')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            if (! @link($this->testDir . '/x/LNK', $this->testDir . '/x/lnk') || ! is_link($this->testDir . '/x/lnk')) {
                $this->markTestSkipped('link() does not hard-link a symlink here');
            }

            $this->assertFalse($folds->invoke(null, $this->testDir . '/x/LNK'));
        } finally {
            @unlink($this->testDir . '/x/LNK');
            @unlink($this->testDir . '/x/lnk');
        }
    }

    public function testExtensionCaseVariantsBelowAnUnlistableDirectoryAreWalkedOnce(): void
    {
        // Whichever comes first, the file is walked once, under the
        // spelling shouldAnalyzeFile() analyses.
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->bladeProject();
        $this->lock($project . '/views', 0111);

        foreach ([['views/V.blade.php', 'views/v.blade.PHP'], ['views/v.blade.PHP', 'views/V.blade.php']] as $paths) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($project)->setPaths($paths);
            $label = implode(', ', $paths);

            $this->assertSame([$project . '/views/V.blade.php'], $this->pathnamesOf($analyzer->getFilesToAnalyzePublic()), $label);
            $this->assertSame([$project . '/views/V.blade.php'], $analyzer->getPhpFilesPublic(), $label);
            $this->assertSame([], $analyzer->getMissingPathsPublic(), $label);
            $this->assertSame([], $analyzer->getUnreadablePathsPublic(), $label);
        }

        // Alone, the uppercase extension is walked but not analysed.
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project)->setPaths(['views/v.blade.PHP']);

        $this->assertSame([$project . '/views/v.blade.PHP'], $this->pathnamesOf($analyzer->getFilesToAnalyzePublic()));
        $this->assertSame([], $analyzer->getPhpFilesPublic());
    }

    public function testExtensionCaseVariantsInAListableDirectoryAreWalkedOnce(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->bladeProject();

        foreach ([['views/V.blade.php', 'views/v.blade.PHP'], ['views/v.blade.PHP', 'views/V.blade.php']] as $paths) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($project)->setPaths($paths);

            $this->assertSame([$project . '/views/v.blade.php'], $this->pathnamesOf($analyzer->getFilesToAnalyzePublic()), implode(', ', $paths));
        }
    }

    public function testExcludesInEitherExtensionCaseApplyBelowAnUnlistableDirectoryAsInAListableOne(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->bladeProject();
        $orders = [['views/V.blade.php', 'views/v.blade.PHP'], ['views/v.blade.PHP', 'views/V.blade.php']];
        $patterns = ['views/V.blade.php', 'views/v.blade.PHP', 'views/v.blade.php', 'views/V.BLADE.PHP'];
        $kept = function (array $paths, string $pattern) use ($project): array {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($project)->setPaths($paths)->setExcludePatterns([$pattern]);

            return $analyzer->getPhpFilesPublic();
        };
        $listed = [];

        foreach ($orders as $i => $paths) {
            foreach ($patterns as $pattern) {
                $listed[$i][$pattern] = count($kept($paths, $pattern));
            }
        }

        $this->lock($project . '/views', 0111);

        foreach ($orders as $i => $paths) {
            foreach ($patterns as $pattern) {
                $this->assertSame($listed[$i][$pattern], count($kept($paths, $pattern)), implode(', ', $paths) . ' - ' . $pattern);
            }
        }
    }

    public function testExtensionCaseVariantsBelowAnUnlistableDirectoryKeepALowercaseExtensionForOtherConsumers(): void
    {
        // A consumer that walks the files itself and keeps a lowercase
        // extension byte for byte ('js') still meets the file, whichever
        // entry comes first.
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->testDir . '/js-project';
        mkdir($base . '/js', 0777, true);
        file_put_contents($base . '/js/app.js', "x\n");
        $this->lock($base . '/js', 0111);

        foreach ([['js/App.JS', 'js/app.js'], ['js/app.js', 'js/App.JS']] as $paths) {
            $analyzer = new JavaScriptFileAnalyzer();
            $analyzer->setBasePath($base)->setPaths($paths);

            $this->assertSame([$base . '/js/app.js'], $analyzer->walkedJavaScript(), implode(', ', $paths));
        }
    }

    /**
     * <T>/blade-project/views/v.blade.php.
     */
    private function bladeProject(): string
    {
        $project = $this->testDir . '/blade-project';
        mkdir($project . '/views', 0777, true);
        file_put_contents($project . '/views/v.blade.php', "<?php\n");

        return $project;
    }

    // =========================================================================
    // Excludes miscased against a correctly cased entry -
    // ShieldCI/analyzers-core#113
    //
    // An exclude was matched byte for byte against the on-disk pathname, so
    // one naming the same directory in another case or normalisation missed
    // it unless the entry was typed in that spelling too: ['App'] honoured
    // 'App/Http/*', ['app'] did not.
    // =========================================================================

    public function testAMiscasedExcludeAppliesToACorrectlyCasedEntry(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['App/Http/*']);

        $this->assertSame([$this->overlapExpected()[1]], $analyzer->getPhpFilesPublic());
    }

    public function testAMiscasedSegmentBelowTheRootOfAnExcludeStillApplies(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/HTTP/*']);

        $this->assertSame([$this->overlapExpected()[1]], $analyzer->getPhpFilesPublic());
    }

    public function testAnExcludeCasedAsOnDiskStillAppliesToACorrectlyCasedEntry(): void
    {
        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $this->assertSame([$this->overlapExpected()[1]], $analyzer->getPhpFilesPublic());
    }

    public function testAnExcludeInAnotherUnicodeNormalisationStillApplies(): void
    {
        $project = $this->unreadableProject();
        $nfd = "cafe\u{0301}";
        $nfc = "caf\u{00e9}";
        mkdir($project . '/app/' . $nfd);
        file_put_contents($project . '/app/' . $nfd . '/X.php', "<?php\n");

        // The on-disk spelling applies everywhere.
        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/' . $nfd . '/*']);
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));

        if (! is_dir($project . '/app/' . $nfc)) {
            $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
        }

        $analyzer->setExcludePatterns(['app/' . $nfc . '/*']);
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
    }

    public function testAnOnDiskExcludeAppliesToAMiscasedEntryBelowAnUnlistableDirectory(): void
    {
        // app cannot be listed, so the entry keeps its typed 'providers' and
        // the on-disk 'Providers' cannot be read: the exclude adopts the
        // spelling the entry registered for the same directory.
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0111);

        $analyzer = $this->caseAnalyzer(['app/providers']);
        $analyzer->setExcludePatterns(['app/Providers/*']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
    }

    public function testExcludesNeverChangeTheSpellingTheWalkYields(): void
    {
        // Entries are respelled first: an exclude naming the same directory
        // in another case adopts the entry's spelling, never the reverse.
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app', 0111);

        $analyzer = $this->caseAnalyzer(['app/providers']);
        $analyzer->setExcludePatterns(['app/Providers/Nothing/*']);

        $this->assertSame([$project . '/app/providers/P.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAMiscasedExcludeHidesAnUnreadableDirectoryUnderACorrectlyCasedEntry(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $this->lock($project . '/app/Providers');

        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['App/Providers/*']);

        $this->assertSame([$project . '/app/Http/Controllers/C.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testAMissingEntryUnderAMiscasedExcludeIsNotRecorded(): void
    {
        $this->requireCaseInsensitiveFilesystem();

        $analyzer = $this->caseAnalyzer(['app/Missing']);
        $analyzer->setExcludePatterns(['App/Missing/*']);
        $analyzer->getPhpFilesPublic();

        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMiscasedSegmentAfterAWildcardIsNotRespelledUpFront(): void
    {
        // Only the literal segments before the first wildcard are respelled:
        // 'HTTP' after '*' names no one directory. It is folded per file at
        // match time instead (#133), so on a case-sensitive volume, where
        // 'HTTP' is not 'Http', nothing changes.
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['*/HTTP/*']);

        $this->assertSame(
            $this->isCaseInsensitiveFilesystem() ? [$this->overlapExpected()[1]] : $this->overlapExpected(),
            $this->sortedPhpFiles($analyzer)
        );
        $this->assertSame([], $respelled->getValue($analyzer));
    }

    public function testAnExcludeAlreadySpelledOnDiskAddsNoPattern(): void
    {
        // The common case costs nothing per file.
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/Http/*', 'vendor/*', '*.blade.php']);

        $this->assertSame([$this->overlapExpected()[1]], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $respelled->getValue($analyzer));
    }

    public function testAMiscasedExcludeNamesNothingOnACaseSensitiveFilesystem(): void
    {
        $this->requireCaseSensitiveFilesystem();
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['App/Http/*', 'app/HTTP/*']);

        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
        $this->assertSame([], $respelled->getValue($analyzer));
    }

    public function testWithNoWalkTheRespelledExcludesStillApply(): void
    {
        // Computed lazily on the first judgement since the last setter, so
        // a consumer that judges files of its own needs no walk.
        $this->requireCaseInsensitiveFilesystem();
        $file = new \SplFileInfo($this->overlapExpected()[0]);
        $analyzer = $this->caseAnalyzer(['app']);
        $analyzer->setExcludePatterns(['App/Http/*']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic($file));

        iterator_to_array($analyzer->getFilesToAnalyzePublic(), false);

        // Subclasses collect the walk and filter afterwards.
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic($file));
    }

    public function testReconfiguringForgetsTheRespelledExcludesOfTheLastWalk(): void
    {
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $computed = new \ReflectionProperty(AbstractFileAnalyzer::class, 'excludeReadingsComputed');
        $file = new \SplFileInfo('/p/app/Http/C.php');

        foreach (['setExcludePatterns' => ['App/Http/*'], 'setPaths' => ['app'], 'setBasePath' => '/p'] as $setter => $value) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('/p');
            $analyzer->setExcludePatterns(['App/Http/*']);
            $respelled->setValue($analyzer, ['#^app/Http/.*$#']);
            $computed->setValue($analyzer, true);
            $this->assertFalse($analyzer->shouldAnalyzeFilePublic($file), $setter);

            $analyzer->{$setter}($value);
            $this->assertFalse($computed->getValue($analyzer), $setter);

            $this->assertTrue($analyzer->shouldAnalyzeFilePublic($file), $setter);
            $this->assertSame([], $respelled->getValue($analyzer), $setter);
        }
    }

    public function testOnDiskPatternRespellsOnlyTheLiteralLeadingSegments(): void
    {
        $project = $this->unreadableProject();
        $analyzer = $this->analyzerWithUnlistedSpelling($project, 'PROVIDERS');
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskPattern');

        $respelled = [
            'app/Providers/*' => 'app/PROVIDERS/*',
            'app/Providers' => 'app/PROVIDERS',
            'app/Providers/P.php' => 'app/PROVIDERS/P.php',
            'app/Providers/*/x/Y.php' => 'app/PROVIDERS/*/x/Y.php',
            $project . '/app/Providers/*' => $project . '/app/PROVIDERS/*',
        ];
        $asWritten = [
            'app/Prov*/P.php',
            'app/Pro?iders/*',
            '*/Providers/*',
            'app/../app/Providers/*',
            'app/./Providers/*',
            '/elsewhere/app/Providers/*',
            'app/Gone/*',
            '',
        ];

        foreach ($respelled as $pattern => $expected) {
            $this->assertSame($expected, $method->invoke($analyzer, $project, $pattern), (string) $pattern);
        }

        foreach ($asWritten as $pattern) {
            $this->assertSame($pattern, $method->invoke($analyzer, $project, $pattern), $pattern);
        }
    }

    public function testTheWalkRespellsTheExcludesOnceItsEntriesAreSpelled(): void
    {
        // Runs on any volume, so removing the step fails CI too: the
        // listings resolveRoots() would build are stood in for.
        $project = $this->unreadableProject();
        $resolveRoots = new \ReflectionMethod(AbstractFileAnalyzer::class, 'resolveRoots');
        $analyzer = $this->analyzerWithUnlistedSpelling($project, 'PROVIDERS');
        $analyzer->setExcludePatterns(['app/Providers/*']);
        $file = new \SplFileInfo($project . '/app/PROVIDERS/P.php');
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');

        // Not asked through shouldAnalyzeFile() first: that would compute
        // the readings itself (ensureExcludeReadings()) and release the
        // stand-in listings before the walk's step reads them.
        $this->assertSame([], $respelled->getValue($analyzer));

        $resolveRoots->invoke($analyzer, $project, ['app']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic($file));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($project . '/app/Http/Controllers/C.php')));
        // The record paths go through the same test.
        $this->assertTrue((new \ReflectionMethod(AbstractFileAnalyzer::class, 'excludesEveryPhpFileIn'))->invoke($analyzer, $project . '/app/PROVIDERS'));
    }

    public function testAPatternWrittenStraightToThePropertyIsNotRespelled(): void
    {
        // setExcludePatterns() compiles the patterns; one written to the
        // property directly never applied, and a respelling must not make a
        // miscased one apply where the correctly cased one does not.
        $project = $this->unreadableProject();
        $resolveRoots = new \ReflectionMethod(AbstractFileAnalyzer::class, 'resolveRoots');
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $analyzer = $this->analyzerWithUnlistedSpelling($project, 'PROVIDERS');
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'excludePatterns'))->setValue($analyzer, ['app/Providers/*']);

        $resolveRoots->invoke($analyzer, $project, ['app']);

        $this->assertSame([], $respelled->getValue($analyzer));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($project . '/app/PROVIDERS/P.php')));

        // End to end, as a subclass constructor writing the property would.
        foreach ([['App/Http/*'], ['app/Http/*']] as $patterns) {
            $direct = new DirectExcludeFileAnalyzer($patterns);
            $direct->setBasePath($project);
            $direct->setPaths(['app']);

            $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($direct), $patterns[0]);
        }
    }

    public function testRespellingAPatternListsNothingWhereNoNameCouldFold(): void
    {
        // A name that cannot be stat'ed is not there in any spelling, on any
        // volume; a name with no letter has no case to fold, on any volume
        // but case-insensitive HFS+, where '123' may be an on-disk
        // '1 U+200C 23' (#157). Neither needs a listing there.
        $project = $this->unreadableProject();
        mkdir($project . '/123/456', 0777, true);
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskPattern');
        $analyzer = new ConcreteFileAnalyzer();

        foreach (['gone/*', 'Gone/x/y.php'] as $pattern) {
            $this->assertSame($pattern, $onDiskPattern->invoke($analyzer, $project, $pattern), $pattern);
        }

        $this->assertSame([], $listings->getValue($analyzer));
        $this->skipWhereZeroWidthCodePointsFold();

        foreach (['123/456/*', '123/456', '123/9/*', $project . '/123/*'] as $pattern) {
            $this->assertSame($pattern, $onDiskPattern->invoke($analyzer, $project, $pattern), $pattern);
        }

        $this->assertSame([], $listings->getValue($analyzer));
    }

    public function testRespellingACorrectlySpelledPatternListsNothingWhereNamesKeepCase(): void
    {
        // The reviewer's case, counted rather than timed: a large directory
        // the entries never touch, named by excludes typed as on disk, or
        // miscased so they name nothing. Each used to list every directory
        // on the pattern's literal prefix on every walk.
        $this->requireCaseSensitiveFilesystem();
        $project = $this->unreadableProject();
        $big = $project . '/big';
        mkdir($big . '/sub', 0777, true);
        mkdir($big . "/cafe\u{0301}");
        file_put_contents($big . '/Z.php', "<?php\n");
        $patterns = ['big/sub/*', 'big/Z.php', 'BIG/SUB/*', 'big/SUB/*', $project . '/big/sub/*'];

        for ($i = 0; $i < 50; $i++) {
            mkdir($big . '/sub' . $i);
            $patterns[] = 'big/sub' . $i . '/*';
        }

        // Only where the volume does not fold normalisation, as ext4 does
        // not: there the NFC spelling names nothing.
        if (! is_dir($big . "/caf\u{00e9}")) {
            $patterns[] = "big/caf\u{00e9}/*";
        }

        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskPattern');
        $analyzer = new ConcreteFileAnalyzer();

        foreach ($patterns as $pattern) {
            $this->assertSame($pattern, $onDiskPattern->invoke($analyzer, $project, $pattern), $pattern);
        }

        $this->assertSame([], $listings->getValue($analyzer));

        $walk = $this->caseAnalyzer(['app']);
        $walk->setExcludePatterns($patterns);
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($walk));
    }

    public function testAPatternAdoptsAnUnlistedSpellingOfANameWithNoLetter(): void
    {
        // No case to fold, but an entry already reached '1' below an
        // unlistable base as '01': the pattern follows it, on any volume.
        $project = $this->unreadableProject();
        mkdir($project . '/1');
        $stat = lstat($project . '/1');
        $this->assertNotFalse($stat);
        $analyzer = new ConcreteFileAnalyzer();
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings'))
            ->setValue($analyzer, [$project . '/' => []]);
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'unlistedSpellings'))
            ->setValue($analyzer, [$project . '/' => [$stat['dev'] . ':' . $stat['ino'] => ['01']]]);
        $onDiskPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskPattern');

        $this->assertSame('01/*', $onDiskPattern->invoke($analyzer, $project, '1/*'));
    }

    public function testTheNormalisationFallbackStatsOnlyTheNamesThatNormaliseAlike(): void
    {
        // NFC 'café' typed for an NFD 'café' on disk has no ASCII case
        // variant, and every listed name used to be stat'ed to find it.
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $nfc = "caf\u{00e9}";
        $nfd = "cafe\u{0301}";
        $listing = ['.', '..', $nfd];

        for ($i = 0; $i < 1000; $i++) {
            $listing[] = "f{$i}";
        }

        $calls = [];
        $identity = static function (string $name) use (&$calls, $nfc, $nfd): string {
            $calls[] = $name;

            return in_array($name, [$nfc, $nfd], true) ? '1:1' : '1:' . crc32($name);
        };

        // One lstat for the typed name, one for the one name that
        // normalises alike - not one per sibling.
        $this->assertSame($nfd, $method->invoke(null, $nfc, $listing, $identity));
        $this->assertSame([$nfc, $nfd], $calls);

        // ASCII case is folded too: 'CAFÉ' normalises like 'Café'.
        $calls = [];
        $this->assertSame($nfd, $method->invoke(null, "CAF\u{00e9}", $listing, static function (string $name) use (&$calls): string {
            $calls[] = $name;

            return $name === "CAF\u{00e9}" || $name === "cafe\u{0301}" ? '1:1' : '1:' . crc32($name);
        }));
        $this->assertCount(2, $calls);

        // When none of those is the file, every name is still compared, and
        // exactly one must be the file.
        $other = static fn (string $name): string => in_array($name, [$nfc, 'f7'], true) ? '1:1' : '1:' . crc32($name);
        $this->assertSame('f7', $method->invoke(null, $nfc, $listing, $other));
        $twins = static fn (string $name): string => in_array($name, [$nfc, 'f7', 'f8'], true) ? '1:1' : '1:' . crc32($name);
        $this->assertNull($method->invoke(null, $nfc, $listing, $twins));
    }

    public function testOnlyValidNonAsciiNamesAreNormalised(): void
    {
        // An ASCII name is its own NFC form, and Normalizer throws for
        // invalid UTF-8 under intl.use_exceptions: neither is sent to it.
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $normalForms = new \ReflectionMethod(AbstractFileAnalyzer::class, 'normalForms');
        $nfd = "cafe\u{0301}";
        $listing = ['.', '..', $nfd, "bad\xff", "\u{00f1}"];

        for ($i = 0; $i < 1000; $i++) {
            $listing[] = "f{$i}";
        }

        $calls = [];
        $normalise = static function (string $name) use (&$calls): string|false {
            $calls[] = $name;

            return \Normalizer::normalize($name);
        };

        $this->assertSame([$nfd => "caf\u{00e9}", "\u{00f1}" => "\u{00f1}"], $normalForms->invoke(null, $listing, $normalise));
        // In one call, joined by a NUL byte (#197).
        $this->assertSame([$nfd . "\0\u{00f1}"], $calls);
    }

    public function testListedSpellingAsksForTheNormalFormsOnlyWhenItGetsThatFar(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $asked = [];
        $forms = static function () use (&$asked): array {
            $asked[] = true;

            return [];
        };

        // Settled by an ASCII case variant: never asked.
        $this->assertSame('App', $method->invoke(null, 'app', ['.', '..', 'App'], static fn (string $name): string => '1:1', $forms));
        $this->assertCount(0, $asked);

        // KELVIN SIGN normalises to an ASCII 'K', so the ASCII names are
        // compared too, ASCII case aside; asked once.
        $kelvin = "\u{212a}";
        $identity = static fn (string $name): string => in_array($name, [$kelvin, 'k'], true) ? '1:1' : '1:' . crc32($name);
        $this->assertSame('k', $method->invoke(null, $kelvin, ['.', '..', 'x', 'k'], $identity, $forms));
        $this->assertCount(1, $asked);
    }

    public function testAnInvalidUtf8NameDoesNotThrowUnderIntlExceptions(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $nfc = "caf\u{00e9}";
        $nfd = "cafe\u{0301}";
        $identity = static fn (string $n): string => in_array($n, [$nfc, $nfd], true) ? '1:1' : '1:' . crc32($n);
        $previous = ini_set('intl.use_exceptions', '1');

        try {
            $this->assertSame($nfd, $method->invoke(null, $nfc, ['.', '..', "bad\xff", $nfd], $identity));
            // An invalid segment skips the step; the full comparison decides.
            $this->assertSame($nfd, $method->invoke(null, "bad\xfe", ['.', '..', "bad\xff", $nfd], static fn (string $n): string => in_array($n, ["bad\xfe", $nfd], true) ? '1:1' : '1:' . crc32($n)));
        } finally {
            ini_set('intl.use_exceptions', (string) $previous);
        }
    }

    public function testTheNormalisedListingIsBuiltOncePerDirectoryPerWalk(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        // A file reached as NFC, listed only as its NFD hard link (on a
        // volume that folds normalisation, the NFD name is the same file
        // anyway), so segmentSpelling() gets as far as the normal forms on
        // any volume. The listing is stood in for.
        $dir = $this->testDir . '/src';
        $nfc = "caf\u{00e9}";
        $nfd = "cafe\u{0301}";
        file_put_contents($dir . '/' . $nfc, '');
        @link($dir . '/' . $nfc, $dir . '/' . $nfd);
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $normalForms = new \ReflectionProperty(AbstractFileAnalyzer::class, 'normalForms');
        $segmentSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'segmentSpelling');
        $analyzer = new ConcreteFileAnalyzer();
        $listings->setValue($analyzer, [$dir . '/' => ['.', '..', $nfd]]);

        $this->assertSame($nfd, $segmentSpelling->invoke($analyzer, $dir, $nfc));
        $this->assertSame([$dir . '/' => [$nfd => $nfc]], $normalForms->getValue($analyzer));

        // A later segment in the same directory reuses them.
        $listings->setValue($analyzer, [$dir . '/' => ['.', '..', $nfd, "\u{00f1}"]]);
        $this->assertSame($nfd, $segmentSpelling->invoke($analyzer, $dir, $nfc));
        $this->assertSame([$dir . '/' => [$nfd => $nfc]], $normalForms->getValue($analyzer));

        // And a walk releases them with the listings.
        $walk = $this->caseAnalyzer(['app']);
        $normalForms->setValue($walk, [$dir . '/' => [$nfd => $nfc]]);
        $walk->getPhpFilesPublic();
        $this->assertSame([], $normalForms->getValue($walk));
    }

    // =========================================================================
    // A Unicode-case-only segment stats every sibling - ShieldCI/analyzers-core#153
    //
    // strcasecmp() folds ASCII only, so 'CAFÉ0' over an on-disk 'café0' found
    // no ASCII case variant and no name normalising alike, and fell through
    // to comparing every listed name by identity: 20,002 lstat() calls in a
    // directory of 20,003 names.
    // =========================================================================

    public function testAUnicodeCaseVariantStatsOnlyTheNamesThatFoldAlike(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $nfc = "caf\u{00e9}0";
        $nfdUpper = "CAFE\u{0301}0";
        $listing = ['.', '..'];

        for ($i = 0; $i < 1000; $i++) {
            $listing[] = "caf\u{00e9}" . ($i + 1);
            $listing[] = "f{$i}";
        }

        $listing[] = $nfc;
        $count = count($listing);
        // Every file here has one name (no hard link): the step's one
        // candidate answers on its own.
        $one = static fn (string $name): bool => false;

        foreach (["CAF\u{00C9}0", $nfdUpper, "Caf\u{00C9}0"] as $segment) {
            $calls = [];
            $identity = static function (string $name) use (&$calls, $segment, $nfc): string {
                $calls[] = $name;

                return in_array($name, [$segment, $nfc], true) ? '1:1' : '1:' . crc32($name);
            };

            // One lstat for the typed name, one for the one name that folds
            // alike - not one per sibling.
            $this->assertSame($nfc, $method->invoke(null, $segment, $listing, $identity, null, null, $one), bin2hex($segment));
            $this->assertCount(2, $calls, bin2hex($segment));
            $this->assertSame([$segment, $nfc], $calls, bin2hex($segment));
        }

        // Stored in NFD, reached in uppercase NFC.
        $nfd = "cafe\u{0301}0";
        $calls = [];
        $this->assertSame($nfd, $method->invoke(null, "CAF\u{00C9}0", [...array_slice($listing, 0, -1), $nfd], static function (string $name) use (&$calls, $nfd): string {
            $calls[] = $name;

            return in_array($name, ["CAF\u{00C9}0", $nfd], true) ? '1:1' : '1:' . crc32($name);
        }, null, null, $one));
        $this->assertSame(["CAF\u{00C9}0", $nfd], $calls);

        // A fold that ends in ASCII reaches the ASCII names too: LATIN SMALL
        // LETTER LONG S folds to 's'.
        $calls = [];
        $this->assertSame('SX', $method->invoke(null, "\u{017F}x", ['.', '..', 'SX', 'f1', "\u{00f1}"], static function (string $name) use (&$calls): string {
            $calls[] = $name;

            return in_array($name, ["\u{017F}x", 'SX'], true) ? '1:1' : '1:' . crc32($name);
        }, null, null, $one));
        $this->assertSame(["\u{017F}x", 'SX'], $calls);

        // When none of those is the file, every name is still compared, and
        // exactly one must be the file.
        $other = static fn (string $name): string => in_array($name, ["CAF\u{00C9}0", 'f7'], true) ? '1:1' : '1:' . crc32($name);
        $this->assertSame('f7', $method->invoke(null, "CAF\u{00C9}0", $listing, $other, null, null, $one));
        $twins = static fn (string $name): string => in_array($name, ["CAF\u{00C9}0", 'f7', 'f8'], true) ? '1:1' : '1:' . crc32($name);
        $this->assertNull($method->invoke(null, "CAF\u{00C9}0", $listing, $twins, null, null, $one));

        // Two names that fold alike and are both the file (one hard-linked
        // to the other, on a volume keeping them apart): unsure.
        $this->assertNull($method->invoke(null, "CAF\u{00C9}0", ['.', '..', $nfc, $nfd, 'f1'], static fn (string $name): string => in_array($name, ["CAF\u{00C9}0", $nfc, $nfd], true) ? '1:1' : '1:' . crc32($name), null, null, $one));

        // A candidate whose file may have another name is checked against
        // the whole listing: alone there it still wins, one lstat per name.
        $calls = [];
        $this->assertSame($nfc, $method->invoke(null, "CAF\u{00C9}0", $listing, static function (string $name) use (&$calls, $nfc): string {
            $calls[] = $name;

            return in_array($name, ["CAF\u{00C9}0", $nfc], true) ? '1:1' : '1:' . crc32($name);
        }, null, null, static fn (string $name): bool => $name === $nfc));
        $this->assertCount($count, $calls);

        // Without mbstring the step is skipped and the full comparison
        // still decides, one lstat per name.
        $calls = [];
        $this->assertSame($nfc, $method->invoke(null, "CAF\u{00C9}0", $listing, static function (string $name) use (&$calls, $nfc): string {
            $calls[] = $name;

            return in_array($name, ["CAF\u{00C9}0", $nfc], true) ? '1:1' : '1:' . crc32($name);
        }, null, null, $one, false));
        $this->assertCount($count - 1, $calls);
    }

    public function testTheCaselessListingIsBuiltOncePerDirectoryPerWalk(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        // 'CAFÉ0' reached as itself, listed only as its hard link 'café0'
        // (on a volume that folds Unicode case, one name anyway), so
        // segmentSpelling() gets as far as the case folds on any volume.
        $dir = $this->testDir . '/src';
        $upper = "CAF\u{00C9}0";
        $lower = "caf\u{00e9}0";
        file_put_contents($dir . '/' . $upper, '');
        @link($dir . '/' . $upper, $dir . '/' . $lower);
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $normalForms = new \ReflectionProperty(AbstractFileAnalyzer::class, 'normalForms');
        $segmentSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'segmentSpelling');
        $analyzer = new ConcreteFileAnalyzer();
        $listings->setValue($analyzer, [$dir . '/' => ['.', '..', $lower]]);
        $cached = [$dir . '/' => [$lower => $lower], $dir . "/\0" => [$lower => "cafe\u{0301}0"]];

        $this->assertSame($lower, $segmentSpelling->invoke($analyzer, $dir, $upper));
        $this->assertSame($cached, $normalForms->getValue($analyzer));

        // A later segment in the same directory reuses them.
        $listings->setValue($analyzer, [$dir . '/' => ['.', '..', $lower, "\u{00f1}"]]);
        $this->assertSame($lower, $segmentSpelling->invoke($analyzer, $dir, $upper));
        $this->assertSame($cached, $normalForms->getValue($analyzer));
    }

    public function testTheCaselessFormPutsTogetherWhatTheOtherFoldsDo(): void
    {
        // caselessForm() is Unicode's canonical caseless match, full folding
        // between NFDs: for every code point it must put together whatever
        // simple folding, mb_strtolower() and NFC do, so no fold a volume
        // may follow is split by it (#153).
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caselessForm');
        $first = ['simple' => [], 'lower' => [], 'nfc' => []];
        $split = [];

        for ($code = 0; $code <= 0x2FFFF; $code++) {
            if ($code >= 0xD800 && $code <= 0xDFFF) {
                continue;
            }

            $char = (string) mb_chr($code, 'UTF-8');
            $form = $method->invoke(null, (string) \Normalizer::normalize($char));

            if (! is_string($form)) {
                $split[] = sprintf('U+%04X', $code);

                continue;
            }

            $keys = [
                'simple' => mb_convert_case($char, MB_CASE_FOLD_SIMPLE, 'UTF-8'),
                'lower' => mb_strtolower($char, 'UTF-8'),
                'nfc' => (string) \Normalizer::normalize($char),
            ];

            foreach ($keys as $fold => $key) {
                if (($first[$fold][$key] ??= $form) !== $form) {
                    $split[] = sprintf('%s U+%04X', $fold, $code);
                }
            }
        }

        $this->assertSame([], $split);
        $this->assertSame('ss', $method->invoke(null, "\u{00DF}"));
        $this->assertSame("cafe\u{0301}0", $method->invoke(null, "CAF\u{00C9}0"));

        // Each Greek letter whose fold decomposes meets its uppercase
        // spelling typed with combining marks; folding the NFC form alone
        // missed all eleven.
        foreach ([0x0390, 0x03B0, 0x1FB7, 0x1FC7, 0x1FD2, 0x1FD3, 0x1FD7, 0x1FE2, 0x1FE3, 0x1FE7, 0x1FF7] as $code) {
            $char = (string) mb_chr($code, 'UTF-8');
            $typed = (string) \Normalizer::normalize(mb_strtoupper((string) \Normalizer::normalize($char, \Normalizer::FORM_D), 'UTF-8'));
            $this->assertNotSame($char, $typed);
            $this->assertSame($method->invoke(null, $char), $method->invoke(null, $typed), sprintf('U+%04X', $code));
        }
    }

    public function testHardLinkFoldMatchTheVolumeDoesNotMakeIsAmbiguous(): void
    {
        // 'Σ' folds to 'σ' and to 'ς' in full, but HFS+ folds 'ς' to
        // nothing else and ignores ZERO WIDTH NON-JOINER: there 'Σ' reaches
        // 'U+200C σ', and 'ς' is a hard link to it. The fold step cannot
        // tell, so a file with more names leaves it to the full comparison,
        // which sees both (#153). Without $linked, every file may.
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $m = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $listing = ['.', '..', "\u{200C}\u{03C3}", "\u{03C2}", 'other'];
        $id = static fn (string $n): string => in_array($n, ["\u{03A3}", "\u{200C}\u{03C3}", "\u{03C2}"], true) ? '1:1' : '1:' . crc32($n);
        $this->assertNull($m->invoke(null, "\u{03A3}", $listing, $id));
    }

    public function testGreekDialytikaTonosStatsOnlyTheFoldMatch(): void
    {
        // Typed 'Ϊ́0' folds to 'U+03CA U+0301 0', on-disk 'ΐ0' (U+0390) to
        // 'U+03B9 U+0308 U+0301 0': only NFD around the fold meets them, so
        // folding the NFC form stat'ed every sibling (#153).
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $m = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $disk = "\u{0390}0";
        $typed = "\u{03AA}\u{0301}0";
        $l = ['.', '..'];
        for ($i = 0; $i < 1000; $i++) {
            $l[] = "\u{03B1}{$i}";
            $l[] = "f{$i}";
        }
        $l[] = $disk;
        $calls = [];
        $id = static function (string $n) use (&$calls, $disk, $typed): string {
            $calls[] = $n;

            return in_array($n, [$disk, $typed], true) ? '1:1' : '1:' . crc32($n);
        };
        $this->assertSame($disk, $m->invoke(null, $typed, $l, $id, null, null, static fn (string $n): bool => false));
        $this->assertCount(2, $calls);
    }

    public function testOnlyAFileWithMoreLinksMayHaveOtherNames(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'mayHaveOtherNames');
        $dir = $this->testDir . '/src';
        file_put_contents($dir . '/one.php', '');
        file_put_contents($dir . '/two.php', '');

        $this->assertFalse($method->invoke(null, $dir . '/one.php'));
        // A directory has one name, however many links its subdirectories
        // give it.
        mkdir($dir . '/sub/deeper', 0777, true);
        $this->assertFalse($method->invoke(null, $dir . '/sub'));
        // Not stat'able: nothing can be told.
        $this->assertTrue($method->invoke(null, $dir . '/missing'));

        if (! @link($dir . '/two.php', $dir . '/two-link.php')) {
            $this->markTestSkipped('needs hard links');
        }

        $this->assertTrue($method->invoke(null, $dir . '/two.php'));
    }

    public function testAUnicodeCaseVariantOfAHardLinkedFileTakesItsListedNameOnDisk(): void
    {
        // The walk wires mayHaveOtherNames() in (#153): 'ÉLAN.php' folds to
        // the on-disk 'élan.php', but that file is hard-linked to
        // 'other.php', so the full comparison sees both. 'ÉLAN.php' is not
        // listed, so the volume folded it to one of them, and 'élan.php' is
        // the one it lowercases like (#194).
        $dir = $this->testDir . '/src';
        touch($dir . "/\u{E9}lan.php");

        if (! @link($dir . "/\u{E9}lan.php", $dir . '/other.php') || ! file_exists($dir . "/\u{C9}LAN.php")) {
            $this->markTestSkipped('needs hard links on a volume that folds Unicode case');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'segmentSpelling');
        // As stored: HFS+ keeps the NFD spelling.
        $stored = array_values(array_diff(scandir($dir) ?: [], ['.', '..', 'File1.php', 'File2.php', 'other.php']));
        $this->assertSame($stored, [$method->invoke(new ConcreteFileAnalyzer(), $dir, "\u{C9}LAN.php")]);
    }

    public function testTheCaselessStepAnswersWithoutTheFullComparisonInTheWalk(): void
    {
        // And a file with one name answers from the caseless step alone: a
        // decoy only the full comparison stats reaches the same directory,
        // which would leave it unsure (#153).
        $dir = $this->testDir . '/src';
        mkdir($dir . "/caf\u{E9}0");

        if (! is_dir($dir . "/CAF\u{C9}0")) {
            $this->markTestSkipped('needs a volume that folds Unicode case');
        }

        $analyzer = new ConcreteFileAnalyzer();
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings'))->setValue($analyzer, [$dir . '/' => ['.', '..', "caf\u{E9}0", "../src/caf\u{E9}0"]]);
        $this->assertSame("caf\u{E9}0", (new \ReflectionMethod(AbstractFileAnalyzer::class, 'segmentSpelling'))->invoke($analyzer, $dir, "CAF\u{C9}0"));
    }

    public function testAUnicodeCaseOnlyExcludeStillAppliesOnAVolumeThatFoldsIt(): void
    {
        // The on-disk control: 'big/CAFÉ0/*', in either normal form,
        // excludes what lies under 'big/café0' where the volume folds
        // Unicode case (APFS), and nothing beside it.
        $project = $this->unreadableProject();
        $big = $project . '/big';
        mkdir($big . "/caf\u{00e9}0", 0777, true);
        file_put_contents($big . "/caf\u{00e9}0/X.php", "<?php\n");

        for ($i = 1; $i <= 20; $i++) {
            mkdir($big . "/caf\u{00e9}{$i}");
        }

        file_put_contents($big . "/caf\u{00e9}1/Y.php", "<?php\n");

        if (! is_dir($big . "/CAF\u{00C9}0")) {
            $this->markTestSkipped('needs a filesystem that folds Unicode case (APFS)');
        }

        // As the volume stores them: NFD on HFS+ (#213).
        $x = $big . '/' . $this->onDiskName($big, "caf\u{00e9}0") . '/X.php';
        $y = $big . '/' . $this->onDiskName($big, "caf\u{00e9}1") . '/Y.php';
        $this->assertSame([$x, $y], $this->sortedPhpFiles($this->caseAnalyzer(['big'])));

        foreach (["big/CAF\u{00C9}0/*", "big/CAFE\u{0301}0/*"] as $pattern) {
            $walk = $this->caseAnalyzer(['big']);
            $walk->setExcludePatterns([$pattern]);
            $this->assertSame([$y], $this->sortedPhpFiles($walk), bin2hex($pattern));
        }
    }

    // =========================================================================
    // A Unicode-case-only segment costs more than one typed as on disk -
    // ShieldCI/analyzers-core#197, #198
    //
    // The NFC and caseless forms of a directory's listing were made again on
    // every walk, one name at a time, and the candidates were picked out with
    // a closure per name: in a directory of 20,000 non-ASCII names that cost
    // more than listing it, and more than the lookup of a name typed as on
    // disk. Where the caseless step then deferred to the full comparison
    // (a hard-linked candidate), the walk was slower than before #153.
    // =========================================================================

    public function testTheFormsOfAnUnchangedListingAreKeptAcrossWalks(): void
    {
        if (! class_exists(\Normalizer::class) || ! function_exists('mb_convert_case')) {
            $this->markTestSkipped('needs ext-intl and mbstring');
        }

        // 'CAFÉ0' reached as itself, listed only as its hard link 'café0',
        // so segmentSpelling() gets as far as the case folds on any volume.
        $dir = $this->testDir . '/src';
        $upper = "CAF\u{00C9}0";
        $lower = "caf\u{00e9}0";
        file_put_contents($dir . '/' . $upper, '');
        @link($dir . '/' . $upper, $dir . '/' . $lower);
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $normalForms = new \ReflectionProperty(AbstractFileAnalyzer::class, 'normalForms');
        $kept = new \ReflectionProperty(AbstractFileAnalyzer::class, 'keptForms');
        $segmentSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'segmentSpelling');
        $analyzer = new ConcreteFileAnalyzer();
        $listing = ['.', '..', $lower];
        $listings->setValue($analyzer, [$dir . '/' => $listing]);

        $this->assertSame($lower, $segmentSpelling->invoke($analyzer, $dir, $upper));
        $this->assertSame([$dir . '/' => ['names' => [$lower], 'forms' => [$lower => $lower], 'folds' => [$lower => "cafe\u{0301}0"]]], $kept->getValue());

        // A later walk lists the same names afresh: the kept forms are taken
        // over as they are, not made again. Stand-ins prove which.
        $marked = [$dir . '/' => ['names' => [$lower], 'forms' => [$lower => 'kept-nfc'], 'folds' => [$lower => 'kept-fold']]];
        $kept->setValue(null, $marked);
        $normalForms->setValue($analyzer, []);
        $listings->setValue($analyzer, [$dir . '/' => array_map(static fn (string $name): string => substr($name . ' ', 0, -1), $listing)]);
        $this->assertSame($lower, $segmentSpelling->invoke($analyzer, $dir, $upper));
        $this->assertSame([$dir . '/' => [$lower => 'kept-nfc'], $dir . "/\0" => [$lower => 'kept-fold']], $normalForms->getValue($analyzer));
        $this->assertSame($marked, $kept->getValue());

        // A name added (or renamed) since: both are made again.
        $normalForms->setValue($analyzer, []);
        $changed = ['.', '..', $lower, "\u{00f1}"];
        $listings->setValue($analyzer, [$dir . '/' => $changed]);
        $this->assertSame($lower, $segmentSpelling->invoke($analyzer, $dir, $upper));
        $fresh = ['names' => [$lower, "\u{00f1}"], 'forms' => [$lower => $lower, "\u{00f1}" => "\u{00f1}"], 'folds' => [$lower => "cafe\u{0301}0", "\u{00f1}" => "n\u{0303}"]];
        $this->assertSame([$dir . '/' => $fresh], $kept->getValue());

        // Forms kept without their folds get the folds added, from the kept
        // forms.
        $normalForms->setValue($analyzer, []);
        $kept->setValue(null, [$dir . '/' => ['names' => [$lower, "\u{00f1}"], 'forms' => [$lower => $lower]]]);
        $this->assertSame($lower, $segmentSpelling->invoke($analyzer, $dir, $upper));
        $this->assertSame([$dir . '/' => ['names' => [$lower, "\u{00f1}"], 'forms' => [$lower => $lower], 'folds' => [$lower => "cafe\u{0301}0"]]], $kept->getValue());
    }

    public function testKeptFormsOutliveTheWalkAndASetter(): void
    {
        // On disk, where the volume folds Unicode case (APFS): 'big/É5.php'
        // still excludes 'big/é5.php' on every walk, the forms of 'big' are
        // kept between walks, and only those of a directory that needed
        // them, while the per-walk ones are released as before. They hold
        // nothing a setter changes, so a setter keeps them too.
        $project = $this->unicodeCaseProject();
        $big = $project . '/big';
        $kept = new \ReflectionProperty(AbstractFileAnalyzer::class, 'keptForms');
        $normalForms = new \ReflectionProperty(AbstractFileAnalyzer::class, 'normalForms');
        $expected = $this->withoutFile($big, "\u{00e9}5.php");
        $walk = $this->caseAnalyzer(['big']);
        $walk->setExcludePatterns(["big/\u{00C9}5.php"]);

        $this->assertSame($expected, $this->sortedPhpFiles($walk));
        $first = $kept->getValue();
        $this->assertIsArray($first);
        $this->assertNotSame([], $first);

        foreach ($first as $key => $forms) {
            $this->assertStringEndsWith('/big/', $key);
            $this->assertArrayHasKey('folds', $forms);
        }

        $this->assertSame($expected, $this->sortedPhpFiles($walk));
        $this->assertSame($first, $kept->getValue());
        $this->assertSame([], $normalForms->getValue($walk));

        $walk->setBasePath($project)->setPaths(['big'])->setExcludePatterns(["big/\u{00C9}5.php"]);
        $this->assertSame($first, $kept->getValue());
        $this->assertSame($expected, $this->sortedPhpFiles($walk));
    }

    public function testAnotherInstanceTakesOverTheKeptForms(): void
    {
        // AnalyzerManager keeps every analyzer instance for the process, so
        // the forms are kept once, not once per instance (#197): a second
        // analyzer with the same exclude takes over what the first made.
        // Stand-ins prove it: they are not made again. An analyzer under
        // another base, with a 'big' of other names, still answers for its
        // own names, walk after walk, alternating with the first.
        $project = $this->unicodeCaseProject();
        $big = $project . '/big';
        $kept = new \ReflectionProperty(AbstractFileAnalyzer::class, 'keptForms');
        $expected = $this->withoutFile($big, "\u{00e9}5.php");
        $first = $this->caseAnalyzer(['big']);
        $first->setExcludePatterns(["big/\u{00C9}5.php"]);
        $this->assertSame($expected, $this->sortedPhpFiles($first));

        $marked = $kept->getValue();
        $this->assertIsArray($marked);
        $this->assertCount(1, $marked);

        foreach ($marked as $key => $entry) {
            $marked[$key] = ['names' => $entry['names'], 'forms' => ['x' => 'kept-nfc'], 'folds' => ['x' => 'kept-fold']];
        }

        $kept->setValue(null, $marked);
        $second = $this->caseAnalyzer(['big']);
        $second->setExcludePatterns(["big/\u{00C9}5.php"]);
        // The stand-ins match nothing, so the full comparison settles it.
        $this->assertSame($expected, $this->sortedPhpFiles($second));
        $this->assertSame($marked, $kept->getValue());
        $kept->setValue(null, []);

        $other = $this->testDir . '/other';
        mkdir($other . '/big', 0777, true);

        foreach (["\u{00e9}2.php", "\u{00f1}5.php", 'zz.php'] as $name) {
            file_put_contents($other . '/big/' . $name, "<?php\n");
        }

        $elsewhere = new ConcreteFileAnalyzer();
        $elsewhere->setBasePath($other)->setPaths(['big'])->setExcludePatterns(["big/\u{00C9}5.php", "big/\u{00D1}5.php"]);
        $theirs = [$other . '/big/' . $this->onDiskName($other . '/big', "\u{00e9}2.php"), $other . '/big/zz.php'];
        sort($theirs);

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame($expected, $this->sortedPhpFiles($first), "walk {$i}");
            $this->assertSame($theirs, $this->sortedPhpFiles($elsewhere), "walk {$i}");
        }

        $this->assertCount(2, (array) $kept->getValue());
    }

    public function testKeptFormsAreBoundedLeastRecentlyUsedFirst(): void
    {
        // At most KEPT_FORMS directories are kept (#197); the one used
        // longest ago goes first, and a directory used again counts as new.
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $cap = (new \ReflectionClassConstant(AbstractFileAnalyzer::class, 'KEPT_FORMS'))->getValue();
        $this->assertSame(8, $cap);
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $kept = new \ReflectionProperty(AbstractFileAnalyzer::class, 'keptForms');
        $keptForms = new \ReflectionMethod(AbstractFileAnalyzer::class, 'keptForms');
        $analyzer = new ConcreteFileAnalyzer();
        $use = static function (int $i) use ($listings, $keptForms, $analyzer): void {
            $listings->setValue($analyzer, ["/k{$i}/" => ['.', '..', "\u{00e9}{$i}"]]);
            $keptForms->invoke($analyzer, "/k{$i}/");
        };
        $keys = static fn (): array => array_keys((array) $kept->getValue());

        for ($i = 0; $i < 8; $i++) {
            $use($i);
        }

        $this->assertSame(['/k0/', '/k1/', '/k2/', '/k3/', '/k4/', '/k5/', '/k6/', '/k7/'], $keys());
        $use(0);
        $use(8);
        $this->assertSame(['/k2/', '/k3/', '/k4/', '/k5/', '/k6/', '/k7/', '/k0/', '/k8/'], $keys());
    }

    public function testDirectoriesThatComeAndGoDoNotGrowTheKeptForms(): void
    {
        // A long-lived instance walking directories that come and go: kept
        // per instance until a setter, the forms grew by one directory per
        // walk. Now the latest KEPT_FORMS stay, and the walk still answers.
        if (! class_exists(\Normalizer::class) || ! function_exists('mb_convert_case')) {
            $this->markTestSkipped('needs ext-intl and mbstring');
        }

        $base = $this->testDir . '/churn';
        mkdir($base . '/app', 0777, true);
        file_put_contents($base . '/app/A.php', "<?php\n");
        $kept = new \ReflectionProperty(AbstractFileAnalyzer::class, 'keptForms');
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["app/*/caf\u{00e9}.php"]);
        $counts = [];

        for ($i = 0; $i < 12; $i++) {
            if ($i > 0) {
                $old = $base . '/app/d' . ($i - 1);
                array_map('unlink', glob($old . '/*') ?: []);
                rmdir($old);
            }

            mkdir($base . "/app/d{$i}");
            file_put_contents($base . "/app/d{$i}/cafe\u{0301}.php", "<?php\n");

            if (! @link($base . "/app/d{$i}/cafe\u{0301}.php", $base . "/app/d{$i}/other.php") || ! file_exists($base . "/app/d{$i}/caf\u{00e9}.php")) {
                $this->markTestSkipped('needs hard links on a volume that folds normalisation');
            }

            $this->assertContains($base . "/app/d{$i}/other.php", $analyzer->getPhpFilesPublic());
            $counts[] = count((array) $kept->getValue());
        }

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 8, 8, 8, 8], $counts);
        $keys = array_keys((array) $kept->getValue());
        $this->assertStringEndsWith('/app/d4/', $keys[0]);
        $this->assertStringEndsWith('/app/d11/', $keys[7]);
    }

    /**
     * A project whose 'big' holds 'é0.php' to 'é19.php', skipping the test
     * where the volume does not fold Unicode case (APFS does).
     */
    private function unicodeCaseProject(): string
    {
        if (! class_exists(\Normalizer::class) || ! function_exists('mb_convert_case')) {
            $this->markTestSkipped('needs ext-intl and mbstring');
        }

        $project = $this->unreadableProject();
        mkdir($project . '/big');

        for ($i = 0; $i < 20; $i++) {
            file_put_contents($project . "/big/\u{00e9}{$i}.php", "<?php\n");
        }

        if (! file_exists($project . "/big/\u{00C9}5.php")) {
            $this->markTestSkipped('needs a filesystem that folds Unicode case (APFS)');
        }

        return $project;
    }

    /**
     * Every PHP file in $dir but $name, as the walk reports them.
     *
     * @return list<string>
     */
    private function withoutFile(string $dir, string $name): array
    {
        $all = glob($dir . '/*.php') ?: [];
        sort($all);

        return array_values(array_diff($all, [$dir . '/' . $this->onDiskName($dir, $name)]));
    }

    public function testOnlyTheNonAsciiNamesOfAListingAreKeptAcrossWalks(): void
    {
        // An entry holds what the forms are made of, the names with a
        // non-ASCII byte, and no entry is kept for a listing without one
        // (#197): a vendor/ of ASCII names reached by a KELVIN SIGN segment
        // (APFS folds it to 'K') was held past the walk, listing and all,
        // with no forms to show for it. One 'é' among them keeps one name.
        if (! class_exists(\Normalizer::class) || ! function_exists('mb_convert_case')) {
            $this->markTestSkipped('needs ext-intl and mbstring');
        }

        $base = $this->testDir . '/vendored';
        mkdir($base . '/app', 0777, true);
        mkdir($base . '/vendor');
        file_put_contents($base . '/app/A.php', "<?php\n");

        for ($i = 0; $i < 2000; $i++) {
            touch($base . "/vendor/package-name-{$i}.php");
        }

        $kelvin = "\xE2\x84\xAA";

        if (! file_exists($base . "/vendor/pac{$kelvin}age-name-5.php")) {
            $this->markTestSkipped('needs a filesystem that folds KELVIN SIGN (APFS)');
        }

        $kept = new \ReflectionProperty(AbstractFileAnalyzer::class, 'keptForms');
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["vendor/pac{$kelvin}age-name-5.php"]);
        $this->assertSame([$base . '/app/A.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $kept->getValue());

        $e = "\xC3\xA9";
        touch($base . "/vendor/{$e}.php");
        $this->assertSame([$base . '/app/A.php'], $analyzer->getPhpFilesPublic());
        $name = $this->onDiskName($base . '/vendor', "{$e}.php");
        $this->assertSame([$base . '/vendor/' => ['names' => [$name], 'forms' => [$name => \Normalizer::normalize($name)]]], $kept->getValue());

        // The ASCII names come and go without the forms being made again.
        $marked = [$base . '/vendor/' => ['names' => [$name], 'forms' => ['x' => 'kept-nfc']]];
        $kept->setValue(null, $marked);
        touch($base . '/vendor/another.php');
        $this->assertSame([$base . '/app/A.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame($marked, $kept->getValue());

        // And with the one non-ASCII name gone, its entry goes too.
        unlink($base . '/vendor/' . $name);
        $this->assertSame([$base . '/app/A.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $kept->getValue());
    }

    public function testTheJoinedFormsAreThoseOfEachNameAlone(): void
    {
        // normalForms() and caselessForms() work on the names joined by NUL
        // bytes (#197); each must come back as it would alone, for names
        // that start with a combining mark, decompose when folded, fold to
        // more than one character, or compose across jamo, and around a
        // name that is not UTF-8 and an ASCII one, which are left out.
        if (! class_exists(\Normalizer::class) || ! function_exists('mb_convert_case')) {
            $this->markTestSkipped('needs ext-intl and mbstring');
        }

        $normalForms = new \ReflectionMethod(AbstractFileAnalyzer::class, 'normalForms');
        $caselessForms = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caselessForms');
        $caselessForm = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caselessForm');
        $tricky = [
            "\u{0301}x", "x\u{0301}", "\u{0390}", "\u{03AA}\u{0301}", "\u{0345}", "\u{03B1}\u{0345}\u{0301}", "\u{00DF}", "\u{1E9E}",
            "\u{212A}", "\u{017F}", "\u{017F}x", "\u{FB01}", "\u{FB03}", "\u{1100}", "\u{1161}", "\u{1100}\u{1161}\u{11A8}", "\u{AC00}\u{11A8}",
            "\u{0130}", "I\u{0307}", "cafe\u{0301}", "CAF\u{00C9}0", "\u{03A3}", "\u{03C2}", "\u{200C}\u{03C3}", "\u{0344}", "\u{1FB7}",
        ];

        for ($i = 0; $i < 2000; $i++) {
            $tricky[] = "\u{00e9}{$i}.php";
        }

        foreach ([['.', '..', 'ascii', "bad\xff", ...$tricky], ['.', '..', ...$tricky, 'ascii'], $tricky] as $listing) {
            $alone = [];

            foreach ($tricky as $name) {
                $alone[$name] = \Normalizer::normalize($name);
            }

            $forms = $normalForms->invoke(null, $listing);
            $this->assertSame($alone, $forms);
            $this->assertSame(array_map(static fn (string $form): mixed => $caselessForm->invoke(null, $form), $alone), $caselessForms->invoke(null, $forms));
        }

        // Nothing to normalise or fold: no call is made at all.
        $never = static fn (string $text): string => throw new \LogicException($text);
        $this->assertSame([], $normalForms->invoke(null, ['.', '..', 'ascii', "bad\xff", "\xc3"], $never));
        $this->assertSame([], $caselessForms->invoke(null, [], $never));
    }

    public function testEachNameIsTakenAloneWhenTheJoinedCallFails(): void
    {
        // Should the joined call fail, or not give back one form per name,
        // each name is normalised or folded alone, as before #197.
        if (! class_exists(\Normalizer::class) || ! function_exists('mb_convert_case')) {
            $this->markTestSkipped('needs ext-intl and mbstring');
        }

        $normalForms = new \ReflectionMethod(AbstractFileAnalyzer::class, 'normalForms');
        $caselessForms = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caselessForms');
        $nfd = "cafe\u{0301}";
        $listing = ['.', '..', $nfd, "\u{00f1}", 'ascii'];
        $expected = [$nfd => "caf\u{00e9}", "\u{00f1}" => "\u{00f1}"];
        $folds = [$nfd => "cafe\u{0301}", "\u{00f1}" => "n\u{0303}"];

        $failing = static fn (string $text): string|false => str_contains($text, "\0") ? false : \Normalizer::normalize($text);
        $this->assertSame($expected, $normalForms->invoke(null, $listing, $failing));
        $merging = static fn (string $text): string|false => \Normalizer::normalize(str_replace("\0", '', $text));
        $this->assertSame($expected, $normalForms->invoke(null, $listing, $merging));

        $this->assertSame($folds, $caselessForms->invoke(null, $expected, static fn (string $text): bool => false));
        $this->assertSame($folds, $caselessForms->invoke(null, $expected, static fn (string $text): string => "x\0" . $text));
    }

    public function testTheAsciiCaselessPatternMatchesWhatStrcasecmpDoes(): void
    {
        // preg_grep() with asciiCaselessPattern() replaces a strcasecmp()
        // closure per name (#197): it must match exactly the strings
        // strcasecmp() finds equal, byte for byte, whatever the locale's
        // character tables.
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'asciiCaselessPattern');
        $mismatches = [];

        for ($a = 0; $a < 256; $a++) {
            $pattern = $method->invoke(null, chr($a));
            $this->assertIsString($pattern);
            $matched = preg_grep($pattern, array_map('chr', range(0, 255))) ?: [];

            for ($b = 0; $b < 256; $b++) {
                if (isset($matched[$b]) !== (strcasecmp(chr($a), chr($b)) === 0)) {
                    $mismatches[] = sprintf('%02x/%02x', $a, $b);
                }
            }
        }

        $this->assertSame([], $mismatches);

        $segment = "a.B[1]+(x)\\Z/#\0{2}^\$|?*";
        $candidates = [strtoupper($segment), strtolower($segment), $segment . "\n", "\n" . $segment, $segment . 'y', 'aXb[1]+(x)\\Z/#' . "\0{2}^\$|?*", "A.b[1]+(X)\\z/#\0{2}^\$|?*", substr($segment, 1), "\u{00e9}"];
        $pattern = $method->invoke(null, $segment);
        $this->assertIsString($pattern);

        foreach ($candidates as $candidate) {
            $this->assertSame(strcasecmp($segment, $candidate) === 0, preg_match($pattern, $candidate) === 1, bin2hex($candidate));
        }

        // And in listedSpelling(), only the variants are stat'ed.
        $listedSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $calls = [];
        $identity = static function (string $name) use (&$calls): string {
            $calls[] = $name;

            return in_array($name, ['a.b[1]', 'A.B[1]'], true) ? '1:1' : '1:' . crc32($name);
        };
        $this->assertSame('A.B[1]', $listedSpelling->invoke(null, 'a.b[1]', ['.', '..', 'aXb[1]', "A.B[1]\n", 'A.B[1]', 'A.B[1]x'], $identity));
        $this->assertSame(['a.b[1]', 'A.B[1]'], $calls);
    }

    public function testAnExcludeThroughALinkToABaseNamedWithAStarNeverReadsTheStarAsAWildcard(): void
    {
        // Through the link the pattern is not under the base as stored, so
        // it is not respelled, and the base's '*' is never written into a
        // respelling where it would match as a wildcard (p*q/sub/q/...). It
        // is read bare instead (#185), 'app/Http/*' against the relative
        // path alone, which holds no part of the base: it covers
        // 'app/Http/H.php' and still not 'sub/q/app/Http/S.php'.
        $base = $this->testDir . '/p*q';
        mkdir($base . '/app/Http', 0777, true);
        mkdir($base . '/sub/q/app/Http', 0777, true);
        file_put_contents($base . '/app/K.php', "<?php\n");
        file_put_contents($base . '/app/Http/H.php', "<?php\n");
        file_put_contents($base . '/sub/q/app/Http/S.php', "<?php\n");

        if (! @symlink($base, $this->testDir . '/plink')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($base);
            $analyzer->setPaths(['app', 'sub']);
            $analyzer->setExcludePatterns([$this->testDir . '/plink/app/Http/*']);

            $this->assertSame(
                [$base . '/app/K.php', $base . '/sub/q/app/Http/S.php'],
                $this->sortedPhpFiles($analyzer)
            );
        } finally {
            unlink($this->testDir . '/plink');
        }
    }

    public function testAnAbsoluteExcludeUnderARelativeBaseIsReadBareNotUnderTheBaseAsStored(): void
    {
        // Under the relative base 'p' a respelling would be written 'p/...',
        // which also matches the relative path of 'p/p/app/Http/I.php'. An
        // absolute pattern is respelled only under the base as stored. It is
        // read bare instead (#185), as 'app/Http/*' against the relative
        // path alone, so it covers 'p/app/Http/H.php' and still not
        // 'p/p/app/Http/I.php'.
        $cwd = (string) getcwd();
        $project = $this->testDir . '/p';
        mkdir($project . '/app/Http', 0777, true);
        mkdir($project . '/p/app/Http', 0777, true);
        file_put_contents($project . '/app/Http/H.php', "<?php\n");
        file_put_contents($project . '/p/app/Http/I.php', "<?php\n");
        chdir($this->testDir);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('p');
            $analyzer->setPaths(['']);
            $analyzer->setExcludePatterns([$project . '/app/Http/*']);

            $this->assertSame(['p/p/app/Http/I.php'], $this->sortedPhpFiles($analyzer));
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeKeepsItsBackslashesOnPosix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        // 'a\b' is one name on POSIX: an exclude naming it must not be read
        // as 'a/b', nor a base 'p\q' as 'p/q'.
        $project = $this->testDir . '/p';
        mkdir($project . '/a\b/http', 0777, true);
        mkdir($project . '/a/b/http', 0777, true);
        file_put_contents($project . '/a\b/http/X.php', "<?php\n");
        file_put_contents($project . '/a/b/http/Y.php', "<?php\n");
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['']);
        $analyzer->setExcludePatterns([$project . '/a\b/http/*']);

        $this->assertSame([$project . '/a/b/http/Y.php'], $this->sortedPhpFiles($analyzer));

        $base = $this->testDir . '/p\q';
        mkdir($base . '/app', 0777, true);
        file_put_contents($base . '/app/A.php', "<?php\n");
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns([$this->testDir . '/p/q/app/*']);

        $this->assertSame([$base . '/app/A.php'], $this->sortedPhpFiles($analyzer));
    }

    public function testAPatternListsOnlyTheDirectoriesWhoseNamesMayFold(): void
    {
        // Decided per segment: an ASCII name the volume keeps apart from its
        // case variant needs no listing, before or after a non-ASCII one.
        // The non-ASCII one lists its own directory only where the volume
        // folds normalisation (APFS), whose NFD spelling reaches the same
        // name; on ext4 it lists nothing either (#114).
        $this->requireCaseSensitiveFilesystem();
        $project = $this->unreadableProject();
        mkdir($project . "/big/caf\u{00e9}", 0777, true);
        mkdir($project . "/\u{00f1}/big2/sub", 0777, true);
        $folds = is_dir($project . "/big/cafe\u{0301}");
        // HFS+ stores both names decomposed, and the pattern takes that
        // spelling from the listing.
        $cafe = in_array("cafe\u{0301}", (array) scandir($project . '/big'), true) ? "cafe\u{0301}" : "caf\u{00e9}";
        $enye = in_array("n\u{0303}", (array) scandir($project), true) ? "n\u{0303}" : "\u{00f1}";
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskPattern');

        $analyzer = new ConcreteFileAnalyzer();
        $this->assertSame("big/{$cafe}/*", $onDiskPattern->invoke($analyzer, $project, "big/caf\u{00e9}/*"));
        $this->assertSame($folds ? [$project . '/big/'] : [], array_keys((array) $listings->getValue($analyzer)));

        $analyzer = new ConcreteFileAnalyzer();
        $this->assertSame("{$enye}/big2/sub/*", $onDiskPattern->invoke($analyzer, $project, "\u{00f1}/big2/sub/*"));
        $this->assertSame($folds ? [$project . '/'] : [], array_keys((array) $listings->getValue($analyzer)));
    }

    public function testAnAbsoluteExcludeOutsideTheStoredBaseIsLeftAsWritten(): void
    {
        // Only the base exactly as stored is read: a miscased spelling of
        // it, a link to it, or a path elsewhere comes back as written.
        $project = $this->unreadableProject();
        $onDiskPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskPattern');
        $analyzer = $this->caseAnalyzer(['app']);

        foreach ([$this->testDir . '/src/File1.php', $this->testDir . '/UNREADABLE-PROJECT/app/Http/*', $this->testDir . '/projlink/app/Http/*'] as $pattern) {
            $this->assertSame($pattern, $onDiskPattern->invoke($analyzer, $project, $pattern), $pattern);
        }

        $analyzer->setExcludePatterns([$this->testDir . '/src/*']);
        $this->assertSame($this->overlapExpected(), $this->sortedPhpFiles($analyzer));
    }

    /**
     * An analyzer under $project that takes app as unlistable and app/Providers
     * as already reached under $spelling - what a case-insensitive volume
     * answers below a 0111 app for an entry typed that way - on any volume.
     */
    private function analyzerWithUnlistedSpelling(string $project, string $spelling): ConcreteFileAnalyzer
    {
        $stat = lstat($project . '/app/Providers');
        $this->assertNotFalse($stat);
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings'))
            ->setValue($analyzer, [$project . '/app/' => []]);
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'unlistedSpellings'))
            ->setValue($analyzer, [$project . '/app/' => [$stat['dev'] . ':' . $stat['ino'] => [$spelling]]]);

        return $analyzer;
    }

    // =========================================================================
    // Excludes in another spelling of a project path - ShieldCI/analyzers-core
    // #172, #131 and #132
    //
    // A configured path is read through scanRoot(), which takes './routes',
    // '/app' and an absolute path through another spelling of the base, but
    // an exclude was matched as written: './routes/*' and '/app/Http/*'
    // matched no pathname, and an absolute one applied only when it started
    // with the base exactly as stored.
    // =========================================================================

    public function testADotSlashExcludeAppliesToADotSlashEntry(): void
    {
        $analyzer = $this->spellingAnalyzer(['./routes', 'app']);
        $analyzer->setExcludePatterns(['./routes/*']);

        $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testADotSlashExcludeAppliesToAPlainEntry(): void
    {
        $analyzer = $this->spellingAnalyzer(['routes', 'app']);
        $analyzer->setExcludePatterns(['./routes/*']);

        $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testADotSlashExcludeAppliesUnderTheDotEntry(): void
    {
        $analyzer = $this->spellingAnalyzer(['.']);
        $analyzer->setExcludePatterns(['./vendor/*']);

        $this->assertSame(['app/Http/H.php', 'app/P.php', 'routes/web.php'], $this->spellingFiles($analyzer));
    }

    public function testAnInnerDotSegmentInAnExcludeIsDropped(): void
    {
        $analyzer = $this->spellingAnalyzer(['app']);

        // A trailing '/.' is kept, and names the directory: 'app/Http/.'
        // reads as what lies below it (#184).
        foreach (['app/./Http/*', '././app/Http/./*', 'app/Http/.'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testADotSlashExcludeAppliesWithNoWalk(): void
    {
        // Pure string work, so it needs no walk, unlike a respelling.
        $base = $this->spellingProject();
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns(['./vendor/*']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/vendor/V.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/P.php')));
        // What the caller configured is kept as written.
        $this->assertSame(['./vendor/*'], (new \ReflectionProperty($analyzer, 'excludePatterns'))->getValue($analyzer));
    }

    public function testADotSlashExcludeKeepsCoveredEntriesOutOfTheRecords(): void
    {
        $base = $this->spellingProject();
        $this->lock($base . '/vendor');

        $analyzer = $this->spellingAnalyzer(['.', 'missing']);
        $analyzer->setExcludePatterns(['./vendor/*', './missing/*']);

        $this->assertSame(['app/Http/H.php', 'app/P.php', 'routes/web.php'], $this->spellingFiles($analyzer));
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testALeadingSlashExcludeIsProjectRelativeLikeALeadingSlashEntry(): void
    {
        foreach ([['/app'], ['app']] as $paths) {
            $analyzer = $this->spellingAnalyzer($paths);
            $analyzer->setExcludePatterns(['/app/Http/*']);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $paths[0]);
        }
    }

    public function testALeadingSlashExcludeKeepsAnUnreadableDirectoryOutOfTheRecords(): void
    {
        $base = $this->spellingProject();
        $this->lock($base . '/app/Http');

        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['/app/Http/*']);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
    }

    public function testALeadingSlashExcludeNamingNothingUnderTheBaseStaysAbsolute(): void
    {
        // As a configured path: '/app/Http' joined onto the base names
        // nothing, so the pattern keeps its absolute reading - under a
        // Docker-style base '/app', the base's own 'Http' directory.
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $base = $this->spellingProject();
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['/Http/*', '/elsewhere/app/*', $base . '/app/Http/*']);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
        $this->assertSame([], $respelled->getValue($analyzer));
    }

    public function testALeadingSlashExcludeWithNoLiteralPrefixStaysAsWritten(): void
    {
        // '/*.php' has no literal prefix to look for, and still matches
        // every absolute pathname, as it always did.
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['/*.php']);

        $this->assertSame([], $this->spellingFiles($analyzer));
        $this->assertSame([], $respelled->getValue($analyzer));
    }

    public function testAnAbsoluteExcludeSpelledAsTheBaseStillApplies(): void
    {
        $base = $this->spellingProject();
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns([$base . '/app/Http/*']);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testAnAbsoluteExcludeThroughAMiscasedBaseApplies(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->spellingProject();
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns([$this->testDir . '/PROJ/app/Http/*']);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
        $this->assertSame([$base . '/app/P.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAnAbsoluteExcludeUnderAMiscasedStoredBaseApplies(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $this->spellingProject();
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->testDir . '/PROJ');
        $analyzer->setPaths(['app']);
        $analyzer->setExcludePatterns([$this->testDir . '/proj/app/Http/*']);

        $this->assertSame([$this->testDir . '/PROJ/app/P.php'], $analyzer->getPhpFilesPublic());
    }

    public function testAnAbsoluteExcludeThroughALinkToTheBaseApplies(): void
    {
        $link = $this->spellingLink();
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach ([$link . '/app/Http/*', $link . '/app/Http/H.php', $link . '/../proj/app/Http/*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }

        // The base itself, wildcard tail and all.
        $analyzer->setExcludePatterns([$link . '/*']);
        $this->assertSame([], $this->spellingFiles($analyzer));
    }

    public function testAnAbsoluteExcludeThroughALinkKeepsCoveredEntriesOutOfTheRecords(): void
    {
        $link = $this->spellingLink();
        $this->lock($this->testDir . '/proj/app/Http');

        $analyzer = $this->spellingAnalyzer(['app', 'missing']);
        $analyzer->setExcludePatterns([$link . '/app/Http/*', $link . '/missing/*']);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
        $this->assertSame([], $analyzer->getUnreadablePathsPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testABackslashInAnAbsoluteExcludeIsNotASeparatorOnPosix(): void
    {
        // In a glob '\' is a filename byte on POSIX: 'projlink\app' names no
        // link to the base, and 'app\Http' no directory below it.
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $link = $this->spellingLink();
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach ([$link . '\\app/Http/*', $link . '/app\\Http/*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnAbsoluteExcludeIsNotRewrittenUnderARelativeBase(): void
    {
        // Under the relative base 'proj', writing the pattern under the base
        // as stored ('proj/app/Http/*') would also match the relative path
        // of 'proj/proj/app/Http/X.php'.
        $this->spellingProject();
        mkdir($this->testDir . '/proj/proj/app/Http', 0777, true);
        file_put_contents($this->testDir . '/proj/proj/app/Http/X.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($this->testDir);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('proj');
            $analyzer->setPaths(['proj', 'app']);
            $analyzer->setExcludePatterns([(string) realpath($this->testDir) . '/proj/app/Http/*']);

            $this->assertContains('proj/proj/app/Http/X.php', $analyzer->getPhpFilesPublic());
            $this->assertSame([], (new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns'))->getValue($analyzer));
        } finally {
            chdir($cwd);
        }
    }

    public function testTheStockExcludesAddNoPattern(): void
    {
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'respelledExcludePatterns');
        $compiled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'compiledExcludePatterns');
        $stock = ['vendor/*', 'node_modules/*', 'storage/*', 'bootstrap/cache/*', 'tests/*'];
        $analyzer = $this->spellingAnalyzer(['.']);
        $analyzer->setExcludePatterns($stock);

        $this->assertSame(['app/Http/H.php', 'app/P.php', 'routes/web.php'], $this->spellingFiles($analyzer));
        $this->assertSame([], $respelled->getValue($analyzer));
        $this->assertSame(
            ['#^vendor/.*$#', '#^node_modules/.*$#', '#^storage/.*$#', '#^bootstrap/cache/.*$#', '#^tests/.*$#'],
            $compiled->getValue($analyzer)
        );
    }

    /**
     * Every reading probes the filesystem inside resolveRoots()' fence: the
     * base is outside open_basedir here, so the project-relative probe for
     * '/elsewhere' and every realpath() of the base warn, under a handler
     * that throws for each. A NUL byte would make realpath() throw.
     */
    public function testExcludeReadingsStayQuietUnderOpenBasedir(): void
    {
        $base = $this->spellingProject();
        $link = $this->spellingLink();

        $answer = $this->analyzeUnderOpenBasedir(
            $base,
            ['app'],
            [$base . '/app'],
            excludes: ['/app/Http/*', '/elsewhere/*', $link . '/app/*', "/app\0/*", $link . "\0/*"],
        );

        $this->assertSame('passed: 1 files analyzed', $answer['result'], $answer['output']);
        $this->assertSame(['app/P.php'], $answer['files']);
    }

    public function testADotSlashExcludeStillMatchesUnderABaseOfDot(): void
    {
        // The base is stored as given, so every pathname starts './': the
        // pattern as written is what matches them, and must still apply.
        $base = $this->spellingProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('.');
            $analyzer->setPaths(['./routes', 'app']);
            $analyzer->setExcludePatterns(['./routes/*']);

            $this->assertSame(['./app/Http/H.php', './app/P.php'], $this->sortedPhpFiles($analyzer));
        } finally {
            chdir($cwd);
        }
    }

    public function testADotSlashExcludeStillMatchesUnderADotSlashBase(): void
    {
        $this->spellingProject();
        $cwd = (string) getcwd();
        chdir($this->testDir);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('./proj');
            $analyzer->setPaths(['app']);
            $analyzer->setExcludePatterns(['./proj/app/Http/*']);

            $this->assertSame(['./proj/app/P.php'], $this->sortedPhpFiles($analyzer));
        } finally {
            chdir($cwd);
        }
    }

    public function testAnExcludeWithADotSegmentStillMatchesABaseHoldingOneWithNoWalk(): void
    {
        $base = $this->spellingProject();
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base . '/.');
        $analyzer->setExcludePatterns([$base . '/./app/Http/*']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/./app/Http/H.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/./app/P.php')));
    }

    public function testMatchesPatternAgreesWithTheExcludesOnADotSlashPattern(): void
    {
        $base = $this->spellingProject();
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns(['./routes/*']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/routes/web.php')));
        $this->assertTrue($analyzer->matchesPatternPublic('routes/web.php', './routes/*'));
        // The pattern as written still matches what it always did.
        $this->assertTrue($analyzer->matchesPatternPublic('./routes/web.php', './routes/*'));
        $this->assertFalse($analyzer->matchesPatternPublic('app/P.php', './routes/*'));
    }

    public function testALeadingSlashExcludeUnderARelativeBaseCoversOnlyThatDirectory(): void
    {
        // Read as the bare 'x/a/*' it also matched the pathname 'x/a/F.php'
        // of the base's own 'a' directory; written under the base as
        // stored, it is 'x/x/a/*', which only '<base>/x/a' fills.
        mkdir($this->testDir . '/x/x/a', 0777, true);
        mkdir($this->testDir . '/x/a');
        file_put_contents($this->testDir . '/x/a/F.php', "<?php\n");
        file_put_contents($this->testDir . '/x/x/a/G.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($this->testDir);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('x');
            $analyzer->setPaths(['.']);
            $analyzer->setExcludePatterns(['/x/a/*']);

            $this->assertSame(['x/a/F.php'], $this->sortedPhpFiles($analyzer));
        } finally {
            chdir($cwd);
        }
    }

    public function testALeadingSlashExcludeUnderARelativeBaseDoesNotReachOneLevelDeeper(): void
    {
        // Written under the base as stored, 'proj/app/Http/*' also matched
        // the relative path of '<base>/proj/app/Http/Z.php'.
        $this->spellingProject();
        mkdir($this->testDir . '/proj/proj/app/Http', 0777, true);
        file_put_contents($this->testDir . '/proj/proj/app/Http/Z.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($this->testDir);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('proj')->setPaths(['app', 'proj'])->setExcludePatterns(['/app/Http/*']);
            $files = array_map('basename', $analyzer->getPhpFilesPublic());
            sort($files);

            $this->assertSame(['P.php', 'Z.php'], $files);
        } finally {
            chdir($cwd);
        }
    }

    public function testAProjectRelativeReadingKeepsTheRespellingOfThePatternAsWritten(): void
    {
        // '<B>/HTTP/*' names something under the base ('<B><B>/Http'), so
        // it is also read project-relative; its own respelling to the
        // on-disk '<B>/Http/*' must still apply.
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->testDir . '/b';
        mkdir($base . '/Http', 0777, true);
        mkdir($base . $base . '/Http', 0777, true);
        file_put_contents($base . '/Http/X.php', "<?php\n");
        file_put_contents($base . $base . '/Http/Y.php', "<?php\n");

        $analyzer = (new ConcreteFileAnalyzer())->setBasePath($base)->setPaths(['Http'])->setExcludePatterns([$base . '/HTTP/*']);

        $this->assertSame([], array_map('basename', $analyzer->getPhpFilesPublic()));
    }

    public function testRelativeExcludesApplyUnderABaseOfDot(): void
    {
        // Under the base '.' every pathname keeps its './', which the
        // excludes are matched without (belowTheDotBase()).
        $base = $this->spellingProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            foreach (['.', './'] as $basePath) {
                foreach ([['.'], ['app']] as $paths) {
                    foreach (['app/Http/*', './app/Http/*', '/app/Http/*'] as $pattern) {
                        $analyzer = (new ConcreteFileAnalyzer())->setBasePath($basePath)->setPaths($paths)->setExcludePatterns([$pattern, 'routes/*', 'vendor/*']);

                        $this->assertSame(['./app/P.php'], $analyzer->getPhpFilesPublic(), "{$basePath} {$paths[0]} {$pattern}");
                    }
                }
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testALeadingSlashExcludeUnderABaseNamedWithAStarCoversOnlyThatDirectory(): void
    {
        // The project-relative reading is kept bare, so the base's '*' is
        // never written into it, where it would match as a wildcard and also
        // cover '<T>/p*q/sub/q/app/Http'.
        $base = $this->testDir . '/p*q';
        mkdir($base . '/app/Http', 0777, true);
        mkdir($base . '/sub/q/app/Http', 0777, true);
        file_put_contents($base . '/app/Http/H.php', "<?php\n");
        file_put_contents($base . '/sub/q/app/Http/S.php', "<?php\n");

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setPaths(['app', 'sub']);
        $analyzer->setExcludePatterns(['/app/Http/*']);

        $this->assertSame([$base . '/sub/q/app/Http/S.php'], $this->sortedPhpFiles($analyzer));
    }

    public function testADotSegmentIsOnlyDroppedWhereASeparatorFollows(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'patternWithoutDotSegments');

        // A name ".\n" is not a '.' segment: '$' would match before the newline.
        $this->assertSame("x/.\n", $method->invoke(null, "x/.\n"));
        $this->assertSame(".\n/x", $method->invoke(null, ".\n/x"));
        // A trailing '/.' names a directory, and is kept.
        $this->assertSame('x/.', $method->invoke(null, 'x/.'));
        $this->assertSame('.', $method->invoke(null, '.'));
        $this->assertSame('x/y/.', $method->invoke(null, 'x/./y/.'));
        $this->assertSame('x/*', $method->invoke(null, './x/*'));
    }

    public function testATrailingDotSegmentInAnExcludeIsKept(): void
    {
        // A trailing '/.' names a directory: dropped, '*/.' became '*' and
        // 'app/P.php/.' the file itself, so they matched what they never did.
        $analyzer = $this->spellingAnalyzer(['app']);

        // A wildcard directory gets no reading as its contents either
        // (#184), so '*/.' excludes nothing, never every file.
        foreach (['*/.', 'app/P.php/.', '*.php/.', '/*/H.php/.', 'app/./P.php/.'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer), $pattern);
            $this->assertFalse($analyzer->matchesPatternPublic('app/P.php', $pattern), $pattern);
        }
    }

    public function testALeadingSlashExcludeNamingOnlyTheBaseIsNotProjectRelative(): void
    {
        // '//*' has the literal prefix '/', which joined onto any base names
        // the base itself: read project-relative it was '*', every file.
        $this->spellingProject();
        $cwd = (string) getcwd();

        try {
            chdir($this->testDir);

            foreach (['/*', '//*', '//*.php', '///*.php'] as $pattern) {
                $analyzer = (new ConcreteFileAnalyzer())->setBasePath('proj')->setPaths(['app'])->setExcludePatterns([$pattern]);

                $this->assertSame(['proj/app/Http/H.php', 'proj/app/P.php'], $this->sortedPhpFiles($analyzer), $pattern);
            }

            chdir($this->testDir . '/proj');

            foreach (['.', './'] as $base) {
                $analyzer = (new ConcreteFileAnalyzer())->setBasePath($base)->setPaths(['app'])->setExcludePatterns(['/./*']);

                $this->assertSame(['./app/Http/H.php', './app/P.php'], $this->sortedPhpFiles($analyzer), $base);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testMatchesPatternAgreesWithTheWalkUnderABaseOfDot(): void
    {
        $this->spellingProject();
        $cwd = (string) getcwd();
        chdir($this->testDir . '/proj');

        try {
            $analyzer = (new ConcreteFileAnalyzer())->setBasePath('.')->setPaths(['app'])->setExcludePatterns(['app/Http/*']);

            $this->assertSame(['./app/P.php'], $analyzer->getPhpFilesPublic());
            $this->assertTrue($analyzer->matchesPatternPublic($analyzer->getRelativePathPublic('./app/Http/H.php'), 'app/Http/*'));
            $this->assertFalse($analyzer->matchesPatternPublic($analyzer->getRelativePathPublic('./app/P.php'), 'app/Http/*'));
        } finally {
            chdir($cwd);
        }
    }

    // Under the base '.' every pathname starts './', and that spelling was
    // matched as written, so its leading '.' segment satisfied '.*', '.*/*'
    // and '?/*' and they excluded every file. It is matched as '/' plus the
    // path below the base instead, as an absolute base's pathname is.

    public function testADotStarExcludeUnderABaseOfDotCoversOnlyDotDirectories(): void
    {
        $this->assertDotBaseExcludes(['.*'], ['./R.php', './app/Http/H.php', './app/P.php', './vendor/V.php']);
    }

    public function testADotStarDirectoryExcludeUnderABaseOfDotCoversOnlyDotDirectories(): void
    {
        $this->assertDotBaseExcludes(['.*/*'], ['./R.php', './app/Http/H.php', './app/P.php', './vendor/V.php']);
    }

    public function testAOneCharacterDirectoryExcludeUnderABaseOfDotCoversNothing(): void
    {
        $this->assertDotBaseExcludes(['?/*'], ['./.hidden/D.php', './R.php', './app/Http/H.php', './app/P.php', './vendor/V.php']);
    }

    public function testExcludesUnderABaseOfDotStillCoverWhatTheyDid(): void
    {
        $all = ['./.hidden/D.php', './R.php', './app/Http/H.php', './app/P.php', './vendor/V.php'];
        $cases = [
            '*/vendor/*' => ['./vendor/V.php'],
            'vendor/*' => ['./vendor/V.php'],
            './app/*' => ['./app/Http/H.php', './app/P.php'],
            'app/Http/*' => ['./app/Http/H.php'],
            '*/app/*' => ['./app/Http/H.php', './app/P.php'],
            '*/*' => $all,
            '*' => $all,
            '*.php' => $all,
            '?.php' => ['./R.php'],
            // A leading '/' names a place on disk, so the rooted spelling,
            // which is not where the file is, never meets it; only its
            // reading under the base applies.
            '/*' => [],
            '/*.php' => [],
            '/*/Http/*' => [],
            '/app/Http/*' => ['./app/Http/H.php'],
        ];

        foreach ($cases as $pattern => $excluded) {
            $this->assertDotBaseExcludes([$pattern], array_values(array_diff($all, $excluded)));
        }
    }

    public function testExcludesUnderAnAbsoluteBaseGiveTheAnswersABaseOfDotNowGives(): void
    {
        $base = $this->dotBaseProject();
        $cases = [
            '.*' => ['/R.php', '/app/Http/H.php', '/app/P.php', '/vendor/V.php'],
            '.*/*' => ['/R.php', '/app/Http/H.php', '/app/P.php', '/vendor/V.php'],
            '?/*' => ['/.hidden/D.php', '/R.php', '/app/Http/H.php', '/app/P.php', '/vendor/V.php'],
            '*/vendor/*' => ['/.hidden/D.php', '/R.php', '/app/Http/H.php', '/app/P.php'],
            '*/*' => [],
        ];

        foreach ($cases as $pattern => $kept) {
            foreach ([['.'], ['']] as $paths) {
                $analyzer = (new ConcreteFileAnalyzer())->setBasePath($base)->setPaths($paths)->setExcludePatterns([$pattern]);

                $this->assertSame(array_map(static fn (string $file): string => $base . $file, $kept), $this->sortedPhpFiles($analyzer), $pattern);
            }
        }
    }

    public function testALeadingQuestionMarkExcludeUnderABaseOfDotDoesNotMeetTheRootedSpelling(): void
    {
        // The rooted spelling stands in for the pathname only for a pattern
        // led by '*', which needs a '/' to consume ('*' + '/vendor/*'). A
        // leading '?' would have stood for its '/': '?app/*' covered 'app'
        // and '?R.php' covered 'R.php', which an absolute base keeps.
        $all = ['./.hidden/D.php', './R.php', './app/Http/H.php', './app/P.php', './vendor/V.php'];

        $this->assertDotBaseExcludes(['?app/*'], $all);
        $this->assertDotBaseExcludes(['?R.php'], $all);

        $base = $this->dotBaseProject();

        foreach (['?app/*', '?R.php'] as $pattern) {
            $analyzer = (new ConcreteFileAnalyzer())->setBasePath($base)->setPaths(['.'])->setExcludePatterns([$pattern]);
            $this->assertCount(5, $analyzer->getPhpFilesPublic(), $pattern);
        }
    }

    public function testALeadingQuestionMarkExcludeUnderABaseOfDotKeepsFilesReachedThroughADotDot(): void
    {
        // The entry 'app/..' walks './app/../R.php' and the rest: '?app/*'
        // met the rooted '/app/../R.php' and excluded every one of them,
        // where the absolute base, with the same entry, excludes none.
        $base = $this->dotBaseProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            $dot = (new ConcreteFileAnalyzer())->setBasePath('.')->setPaths(['app/..'])->setExcludePatterns(['?app/*']);
            $files = $dot->getPhpFilesPublic();

            $this->assertContains('./app/../R.php', $files);
            $this->assertCount(5, $files);
        } finally {
            chdir($cwd);
        }

        $absolute = (new ConcreteFileAnalyzer())->setBasePath($base)->setPaths(['app/..'])->setExcludePatterns(['?app/*']);
        $this->assertCount(5, $absolute->getPhpFilesPublic());
    }

    public function testAFoldedExcludeUnderABaseOfDotStillMeetsAPathWithAnInnerDotSegment(): void
    {
        // The rooted spelling must stay a tail of the pathname for
        // foldsOnDisk(): dropping the inner '.' of './app/./P.php' as well
        // left '/app/P.php', which is not one, and 'APP' was never folded.
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->dotBaseProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            $dot = (new JavaScriptFileAnalyzer())->setBasePath('.')->setExcludePatterns(['*/APP/*']);
            $this->assertSame([], $dot->keptJavaScript(['./app/./P.php']));
            $this->assertSame(['./R.php'], $dot->keptJavaScript(['./R.php']));
            // Literal patterns still meet the path without its '.' segments.
            $literal = (new JavaScriptFileAnalyzer())->setBasePath('.')->setExcludePatterns(['app/P.php']);
            $this->assertSame([], $literal->keptJavaScript(['./app/./P.php']));
            $this->assertFalse($literal->matchesPatternPublic('./app/./R.php', 'app/P.php'));
            $this->assertTrue($literal->matchesPatternPublic('./app/./P.php', 'app/P.php'));
            $this->assertTrue($literal->matchesPatternPublic('./app/./P.php', '*/app/*'));
        } finally {
            chdir($cwd);
        }

        $absolute = (new JavaScriptFileAnalyzer())->setBasePath($base)->setExcludePatterns(['*/APP/*']);
        $this->assertSame([], $absolute->keptJavaScript([$base . '/app/./P.php']));
    }

    public function testAnAllWildcardFirstSegmentUnderABaseOfDotStillStandsForTheBase(): void
    {
        // A first segment of nothing but wildcards with a '*' needs a
        // character before its '/': the './' pathname gave it one, as an
        // absolute base's pathname does, and the rooted spelling has none.
        $base = $this->dotBaseProject();
        $all = ['./.hidden/D.php', './R.php', './app/Http/H.php', './app/P.php', './vendor/V.php'];
        $patterns = ['?*/vendor/*', '*?/vendor/*', '*?*/vendor/*', '?*/app/Http/*', '*?/app/Http/*', '*?/*', '?*/*', '?*',
            // Unchanged by this: the round-1 answers.
            // ('/*' differs by decision, testExcludesUnderABaseOfDotStillCoverWhatTheyDid.)
            '.*', '.*/*', '?/*', '?app/*', '?R.php', '*/vendor/*'];

        foreach ($patterns as $pattern) {
            $absolute = (new ConcreteFileAnalyzer())->setBasePath($base)->setPaths(['.'])->setExcludePatterns([$pattern]);
            $kept = array_values(array_map(static fn (string $file): string => '.' . substr($file, strlen($base)), $this->sortedPhpFiles($absolute)));

            $this->assertDotBaseExcludes([$pattern], $kept);

            $cwd = (string) getcwd();
            chdir($base);

            try {
                $dot = (new ConcreteFileAnalyzer())->setBasePath('.');

                foreach ($all as $file) {
                    $this->assertSame(! in_array($file, $kept, true), $dot->matchesPatternPublic($file, $pattern), "{$pattern} {$file}");
                }
            } finally {
                chdir($cwd);
            }
        }
    }

    public function testAFoldedExcludeUnderABaseOfDotMeetsTheRootedSpelling(): void
    {
        // 'APP' follows a wildcard, so it is folded per file (#133). The
        // path below the base has no '/' before 'app', so it is the rooted
        // spelling '/app/P.php' that it still meets, as it met './app/P.php',
        // and the volume says 'APP' is 'app'.
        $this->requireCaseInsensitiveFilesystem();

        $this->assertDotBaseExcludes(['*/APP/*'], ['./.hidden/D.php', './R.php', './vendor/V.php']);
    }

    public function testAPathClimbingOutOfABaseOfDotIsMatchedBelowTheDot(): void
    {
        // './../out/O.php' is outside the base, so only the excludes as
        // written apply, against '../out/O.php' and '/../out/O.php', as
        // under an absolute base they meet '../out/O.php' and the pathname.
        $base = $this->dotBaseProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            foreach (['.*/*' => true, '?/*' => false, '*/out/*' => true, '../*' => true] as $pattern => $excluded) {
                $dot = (new JavaScriptFileAnalyzer())->setBasePath('.')->setExcludePatterns([$pattern]);
                $absolute = (new JavaScriptFileAnalyzer())->setBasePath($base)->setExcludePatterns([$pattern]);

                $this->assertSame($excluded, $dot->keptJavaScript(['./../out/O.php']) === [], $pattern);
                $this->assertSame($excluded, $absolute->keptJavaScript([$base . '/../out/O.php']) === [], $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testMatchesPatternAgreesWithTheWalkOnADotPrefixedPathUnderABaseOfDot(): void
    {
        $base = $this->dotBaseProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            $analyzer = (new ConcreteFileAnalyzer())->setBasePath('.');

            foreach (['.*', '.*/*', '?/*'] as $pattern) {
                $this->assertFalse($analyzer->matchesPatternPublic('./R.php', $pattern), $pattern);
                $this->assertFalse($analyzer->matchesPatternPublic('./app/P.php', $pattern), $pattern);
            }

            $this->assertTrue($analyzer->matchesPatternPublic('./.hidden/D.php', '.*'));
            $this->assertTrue($analyzer->matchesPatternPublic('./.hidden/D.php', '.*/*'));
            $this->assertTrue($analyzer->matchesPatternPublic('./vendor/V.php', '*/vendor/*'));
            $this->assertTrue($analyzer->matchesPatternPublic('./vendor/V.php', 'vendor/*'));
            $this->assertTrue($analyzer->matchesPatternPublic('./app/P.php', './app/*'));
            $this->assertTrue($analyzer->matchesPatternPublic('./R.php', '*/*'));
            $this->assertFalse($analyzer->matchesPatternPublic('./R.php', '/*'));
            $this->assertFalse($analyzer->matchesPatternPublic('./app/Http/H.php', '/*/Http/*'));
            // A path with no leading './' is matched as given, as before.
            $this->assertFalse($analyzer->matchesPatternPublic('vendor/V.php', '*/vendor/*'));
            $this->assertTrue($analyzer->matchesPatternPublic('.hidden/D.php', '.*'));

            // Under another base the './' spelling is still tried as given.
            $other = (new ConcreteFileAnalyzer())->setBasePath($base);
            $this->assertTrue($other->matchesPatternPublic('./R.php', '.*'));
        } finally {
            chdir($cwd);
        }
    }

    public function testRelativePathsUnderABaseOfDotAreReportedWithoutTheLeadingDot(): void
    {
        $base = $this->dotBaseProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            foreach (['.', './'] as $basePath) {
                $analyzer = (new ConcreteFileAnalyzer())->setBasePath($basePath)->setPaths(['.']);
                $files = $analyzer->getPhpFilesPublic();

                // The walk still yields openable './' pathnames.
                $this->assertContains('./app/P.php', $files, $basePath);
                $this->assertSame(['.hidden/D.php', 'R.php', 'app/Http/H.php', 'app/P.php', 'vendor/V.php'], $this->relativePhpFiles($analyzer), $basePath);

                foreach (['./app/P.php', '././app/P.php', './/app/P.php', './/.//app/P.php'] as $path) {
                    $this->assertSame('app/P.php', $analyzer->getRelativePathPublic($path), $path);
                }

                // Only a leading '.' segment goes: anything else is as before.
                $this->assertSame('../out/O.php', $analyzer->getRelativePathPublic('./../out/O.php'));
                $this->assertSame('app/P.php', $analyzer->getRelativePathPublic('app/P.php'));
                $this->assertSame('.hidden/D.php', $analyzer->getRelativePathPublic('.hidden/D.php'));
                $this->assertSame($base . '/app/P.php', $analyzer->getRelativePathPublic($base . '/app/P.php'));

                $issue = (new \ReflectionMethod($analyzer, 'createIssueWithSnippet'))->invoke($analyzer, 'm', './app/P.php', 1, Severity::High, 'r');
                $this->assertInstanceOf(\ShieldCI\AnalyzersCore\ValueObjects\Issue::class, $issue);
                $this->assertSame('app/P.php', $issue->location?->file);
            }
        } finally {
            chdir($cwd);
        }
    }

    /**
     * The project from the base '.' wildcard report: a file at the base,
     * two under 'app', one in a dot-directory and one in 'vendor'.
     */
    private function dotBaseProject(): string
    {
        $base = $this->testDir . '/dotbase';

        if (! is_dir($base)) {
            foreach (['R.php', 'app/Http/H.php', 'app/P.php', '.hidden/D.php', 'vendor/V.php'] as $file) {
                @mkdir(dirname($base . '/' . $file), 0777, true);
                file_put_contents($base . '/' . $file, "<?php\n");
            }
        }

        return $base;
    }

    /**
     * Under the base '.', from inside dotBaseProject(), with the entry '.'
     * and '': the walk keeps $kept, and isExcludedPath() agrees on each
     * walked file, with no walk and after it.
     *
     * @param  list<string>  $patterns
     * @param  list<string>  $kept
     */
    private function assertDotBaseExcludes(array $patterns, array $kept): void
    {
        $base = $this->dotBaseProject();
        $all = ['./.hidden/D.php', './R.php', './app/Http/H.php', './app/P.php', './vendor/V.php'];
        $judged = array_combine($all, array_map(static fn (string $file): bool => ! in_array($file, $kept, true), $all));
        $cwd = (string) getcwd();
        chdir($base);

        try {
            foreach ([['.'], ['']] as $paths) {
                $this->assertExcludesAgree('.', $paths, $patterns, $kept, $judged, implode(' ', $patterns) . " entry '{$paths[0]}'");
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testTheWalkOnlyReadingsApplyWithNoWalk(): void
    {
        // A consumer that judges files of its own, with no walk.
        $base = $this->spellingProject();
        $link = $this->spellingLink();
        $patterns = ['/app/Http/*', $link . '/app/Http/*'];

        if ($this->isCaseInsensitiveFilesystem()) {
            $patterns[] = $this->testDir . '/PROJ/app/Http/*';
            $patterns[] = 'APP/Http/*';
        }

        foreach ($patterns as $pattern) {
            $analyzer = new JavaScriptFileAnalyzer();
            $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns([$pattern]);

            $this->assertSame([$base . '/app/P.js'], $analyzer->keptJavaScript([$base . '/app/Http/H.js', $base . '/app/P.js']), $pattern);

            // And again after each setter clears what the last walk read.
            $analyzer->getPhpFilesPublic();
            $analyzer->setExcludePatterns([$pattern]);
            $this->assertSame([$base . '/app/P.js'], $analyzer->keptJavaScript([$base . '/app/Http/H.js', $base . '/app/P.js']), $pattern);
        }
    }

    public function testTheReadingsAreComputedOncePerConfigurationNotPerFile(): void
    {
        $respelled = new \ReflectionProperty(AbstractFileAnalyzer::class, 'projectRelativeExcludePatterns');
        $base = $this->spellingProject();
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($base)->setExcludePatterns(['/app/Http/*']);

        $this->assertSame([$base . '/app/P.js'], $analyzer->keptJavaScript([$base . '/app/Http/H.js', $base . '/app/P.js']));
        $this->assertSame(['#^app/Http/.*$#'], $respelled->getValue($analyzer));

        // A second judgement reads what the first computed.
        $respelled->setValue($analyzer, []);
        $this->assertSame([$base . '/app/Http/H.js', $base . '/app/P.js'], $analyzer->keptJavaScript([$base . '/app/Http/H.js', $base . '/app/P.js']));

        // Until a setter asks for them again.
        $analyzer->setPaths(['app']);
        $this->assertSame([$base . '/app/P.js'], $analyzer->keptJavaScript([$base . '/app/Http/H.js', $base . '/app/P.js']));
    }

    /**
     * The readings computed with no walk probe the filesystem under the same
     * fence as the walk's: the base is outside open_basedir, so the probe
     * for '/elsewhere' and every realpath() of the base warn, under a
     * handler that throws for each, and a NUL byte would make realpath()
     * throw.
     */
    public function testTheReadingsComputedWithNoWalkStayQuietUnderOpenBasedir(): void
    {
        $base = $this->spellingProject();
        $link = $this->spellingLink();

        $answer = $this->analyzeUnderOpenBasedir(
            $base,
            ['app'],
            [$base . '/app'],
            analyzer: NoWalkExcludeFileAnalyzer::class,
            excludes: ['/elsewhere/*', $link . '/app/*', "/app\0/*", $link . "\0/*", '/app/Http/*'],
        );

        $this->assertSame('passed: excluded', $answer['result'], $answer['output']);
    }

    public function testReadingsThatThrowAreAttemptedOncePerConfiguration(): void
    {
        // A base on a stream wrapper whose url_stat() throws: the first
        // judgement still throws, as a walk does, but the next ones must
        // not stat again for every file.
        stream_wrapper_register('shieldcithrow', ThrowingStatStreamWrapper::class);
        ThrowingStatStreamWrapper::$stats = 0;

        try {
            $analyzer = new JavaScriptFileAnalyzer();
            $analyzer->setBasePath('shieldcithrow://proj')->setExcludePatterns(['/app/Http/*']);
            $thrown = 0;

            for ($i = 0; $i < 3; $i++) {
                try {
                    $analyzer->keptJavaScript(['shieldcithrow://proj/app/P.js']);
                } catch (\RuntimeException) {
                    $thrown++;
                }
            }

            $this->assertSame(1, ThrowingStatStreamWrapper::$stats);
            $this->assertSame(1, $thrown);

            // A setter asks for the readings again.
            $analyzer->setPaths(['app']);

            try {
                $analyzer->keptJavaScript(['shieldcithrow://proj/app/P.js']);
            } catch (\RuntimeException) {
                $thrown++;
            }

            $this->assertSame(2, ThrowingStatStreamWrapper::$stats);
            $this->assertSame(2, $thrown);
        } finally {
            stream_wrapper_unregister('shieldcithrow');
        }
    }

    public function testTheBaseForTheReadingsIsResolvedOutsideTheFence(): void
    {
        // getBasePath() may be overridden: each warning a subclass raises
        // there must reach the host's handler, the readings' one included.
        $analyzer = new WarningFileAnalyzer();
        $analyzer->setBasePath($this->spellingProject())->setExcludePatterns(['/app/Http/*']);

        /** @var array<string, int> $seen */
        $seen = [];
        set_error_handler(static function (int $severity, string $message) use (&$seen): bool {
            $seen[$message] = ($seen[$message] ?? 0) + 1;

            return true;
        });

        try {
            $excluded = ! $analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($this->spellingProject() . '/app/Http/H.php'));
        } finally {
            restore_error_handler();
        }

        $this->assertTrue($excluded);
        $this->assertGreaterThan(0, $analyzer->raised['base'] ?? 0);
        $this->assertSame($analyzer->raised['base'], $seen['SUBCLASS:base'] ?? 0);
    }

    public function testPatternUnderBaseLeavesWhatItCannotResolveAsWritten(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'patternUnderBase');
        $base = $this->spellingProject();

        foreach ([
            [$base, '/elsewhere/app/*'],
            [$base, "/app\0/*"],
            [$base, $this->testDir . "/proj\0/app/*"],
            [$base . "\0", '/app/Http/*'],
            [$this->testDir . '/gone', $base . '/app/*'],
        ] as [$basePath, $pattern]) {
            $this->assertSame($pattern, $method->invoke(null, $basePath, $pattern), $pattern);
        }

        $relative = new \ReflectionMethod(AbstractFileAnalyzer::class, 'projectRelativePattern');
        $this->assertSame('app/Http/*', $relative->invoke(null, $base, '/app/Http/*'));
        $this->assertNull($relative->invoke(null, $base . "\0", '/app/Http/*'));
        $this->assertNull($relative->invoke(null, $base, 'app/Http/*'));
    }

    // #183: a configured path folds a doubled '/' (normaliseEntry(), #97),
    // but an exclude holding one matched as written, so it excluded nothing.

    public function testARelativeExcludeWithADoubledSlashApplies(): void
    {
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['app//Http/*', 'app///Http/*', 'app//Http//*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnAbsoluteExcludeWithADoubledSlashApplies(): void
    {
        $base = $this->spellingProject();
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach ([$base . '//app/Http/*', $base . '/app//Http/*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnAbsoluteExcludeWithADoubledSlashThroughALinkToTheBaseApplies(): void
    {
        $link = $this->spellingLink();
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns([$link . '//app/Http/*']);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testAnExcludeWithADoubledSlashAppliesWithNoWalk(): void
    {
        $base = $this->spellingProject();

        foreach (['app//Http/*', $base . '//app/Http/*'] as $pattern) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($base);
            $analyzer->setPaths(['app']);
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/Http/H.php')), $pattern);
            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/P.php')), $pattern);
            // What the caller configured is kept as written.
            $this->assertSame([$pattern], (new \ReflectionProperty($analyzer, 'excludePatterns'))->getValue($analyzer));
        }
    }

    public function testADoubledSlashAndADotSegmentInAnExcludeAreBothDropped(): void
    {
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['app/.//Http/*', 'app//./Http/*', './/app/Http/*', './/app//./Http/*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testASingleSlashExcludeStillAppliesBesideADoubledOne(): void
    {
        // Controls: the spelling that always worked still excludes H.php
        // alone, and no exclude yields both.
        $base = $this->spellingProject();
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['app/Http/*', $base . '/app/Http/*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }

        $analyzer->setExcludePatterns([]);
        $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testAnExcludeWithADoubledSlashStillMatchesABaseHoldingOne(): void
    {
        // The base is stored as given, so every pathname keeps its '//':
        // the pattern as written is what matches them, and must still apply.
        $this->spellingProject();
        $base = $this->testDir . '//proj';

        foreach ([$base . '/app/Http/*', 'app/Http/*', 'app//Http/*'] as $pattern) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($base);
            $analyzer->setPaths(['app']);
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame([$base . '/app/P.php'], $analyzer->getPhpFilesPublic(), $pattern);
        }
    }

    public function testMatchesPatternAgreesWithTheExcludesOnADoubledSlash(): void
    {
        $analyzer = new ConcreteFileAnalyzer();

        foreach (['app//Http/*', 'app/.//Http/*', 'app//./Http/*', './/app/Http/*'] as $pattern) {
            $this->assertTrue($analyzer->matchesPatternPublic('app/Http/H.php', $pattern), $pattern);
            $this->assertFalse($analyzer->matchesPatternPublic('app/P.php', $pattern), $pattern);
        }

        // The pattern as written still matches what it always did.
        $this->assertTrue($analyzer->matchesPatternPublic('app//Http/H.php', 'app//Http/*'));
        $this->assertTrue($analyzer->matchesPatternPublic('/srv/p/app/H.php', '//srv/p/app/*'));
        $this->assertTrue($analyzer->matchesPatternPublic('//srv/p/app/H.php', '//srv/p/app/*'));
        // '\' is a filename byte on POSIX, not a separator, so 'app\/' never
        // folds into 'app/'.
        $this->assertFalse($analyzer->matchesPatternPublic('app/Http/H.php', 'app' . chr(92) . '/Http/*'));
    }

    public function testExcludeSpellingsAreDistinct(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'excludeSpellings');

        $this->assertSame(['app/Http/*'], $method->invoke(null, 'app/Http/*'));
        $this->assertSame(['app//Http/*', 'app/Http/*'], $method->invoke(null, 'app//Http/*'));
        $this->assertSame(['./app/Http/*', 'app/Http/*'], $method->invoke(null, './app/Http/*'));
        $this->assertSame(['./app//Http/*', 'app//Http/*', './app/Http/*', 'app/Http/*'], $method->invoke(null, './app//Http/*'));
        $this->assertSame(['app/.//Http/*', 'app//Http/*', 'app/./Http/*', 'app/Http/*'], $method->invoke(null, 'app/.//Http/*'));
    }

    public function testAPathWithADoubledSlashIsExcludedByASingleSlashPattern(): void
    {
        // The walk never yields one, but a consumer may judge a pathname of
        // its own: the path side folds too (#183).
        $base = $this->spellingProject();

        foreach (['app/Http/*', $base . '/app/Http/*', 'app//Http/*'] as $pattern) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($base);
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app//Http/H.php')), $pattern);
            $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '//app/Http/H.php')), $pattern);
            $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '//app///Http//H.php')), $pattern);
            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app//P.php')), $pattern);
            $this->assertSame([], $analyzer->getUnreadablePathsPublic(), $pattern);
            $this->assertSame([], $analyzer->getMissingPathsPublic(), $pattern);
        }
    }

    public function testMatchesPatternFoldsTheDoubledSlashesOfThePatternOnly(): void
    {
        // Its path may come from relativeTo(), where a '//' can stand for a
        // '\' byte, so the path is never folded: a consumer's own '//' gets
        // the answer master gave. The pattern's '//' still folds (#183).
        $analyzer = new ConcreteFileAnalyzer();

        $this->assertTrue($analyzer->matchesPatternPublic('app/Http/H.php', 'app//Http/*'));
        $this->assertTrue($analyzer->matchesPatternPublic('app/Http/H.php', './/app//./Http//*'));
        $this->assertTrue($analyzer->matchesPatternPublic('/srv/p/H.php', '//srv/p/*'));
        $this->assertTrue($analyzer->matchesPatternPublic('app//Http/H.php', 'app//Http/*'));
        $this->assertFalse($analyzer->matchesPatternPublic('app//Http/H.php', 'app/Http/*'));
        $this->assertFalse($analyzer->matchesPatternPublic('app///Http//H.php', 'app/Http/H.php'));
        $this->assertFalse($analyzer->matchesPatternPublic('.//app//Http/H.php', 'app/Http/*'));
        $this->assertFalse($analyzer->matchesPatternPublic('app/P.php', 'app//Http/*'));
    }

    public function testMatchesPatternAgreesWithTheExcludesOnABackslashThatRelativisesToADoubledSlash(): void
    {
        // Consumers hand matchesPattern() ltrim(getRelativePath($file), '/'),
        // and relativeTo() answers '/' for '\', so 'app/\Http/X.php' arrives
        // as 'app//Http/X.php': folded, it read as 'app/Http/X.php', which
        // isExcludedPath() rightly does not exclude.
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $base = $this->spellingProject();
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        foreach ([$base . '/app/' . chr(92) . 'Http/X.php', $base . '/app' . chr(92) . '/Http/Y.php'] as $file) {
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, "<?php\n");

            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($file)), $file);
            $this->assertFalse($analyzer->matchesPatternPublic(ltrim($analyzer->getRelativePathPublic($file), '/'), 'app/Http/*'), $file);
        }
    }

    public function testAPathUnderABaseStoredWithADoubledSlashStillMatchesItsWrittenPattern(): void
    {
        $this->spellingProject();
        $base = $this->testDir . '//proj';
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns([$base . '/app/Http/*']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/Http/H.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/P.php')));
    }

    public function testARelativeExcludeNamingTheBasesFirstSegmentCoversNothingUnderABaseStoredWithADoubledSlash(): void
    {
        // The folded pathname '<T>/proj/...' does not relativise against the
        // base as stored, '<T>//proj', and must not be matched as if it were
        // relative: 'var/*' (the first segment of <T>) named every file.
        foreach (['app/P.php', 'routes/web.php'] as $file) {
            @mkdir(dirname($this->testDir . '/proj/' . $file), 0777, true);
            file_put_contents($this->testDir . '/proj/' . $file, "<?php\n");
        }

        $base = $this->testDir . '//proj';
        $first = explode('/', ltrim($this->testDir, '/'))[0];
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns([$first . '/*']);

        $this->assertSame([$base . '/app/P.php', $base . '/routes/web.php'], $this->sortedPhpFiles($analyzer));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/routes/web.php')));

        mkdir($this->testDir . '/proj/locked');
        $this->lock($this->testDir . '/proj/locked');
        $analyzer->getPhpFilesPublic();
        $this->assertSame([$base . '/locked'], $analyzer->getUnreadablePathsPublic());
    }

    public function testAPathWithADoubledSlashIsExcludedUnderABaseOfDot(): void
    {
        // Under the base '.' the folded pathname is its own relative path,
        // matched without its leading './'.
        $base = $this->spellingProject();
        $cwd = (string) getcwd();
        chdir($base);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('.');
            $analyzer->setExcludePatterns(['app/Http/*']);

            $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('./app//Http/H.php')));
            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('./app//P.php')));
        } finally {
            chdir($cwd);
        }
    }

    public function testABackslashAfterASlashInAPathIsNotFoldedThroughTheRelativePath(): void
    {
        // relativeTo() answers '/' for '\', so 'app/\Http/X.php' relativises
        // to 'app//Http/X.php'; only '/' bytes of the pathname fold, so that
        // is not 'app/Http/X.php'.
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $base = $this->spellingProject();
        mkdir($base . '/app/' . chr(92) . 'Http');
        file_put_contents($base . '/app/' . chr(92) . 'Http/X.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $this->assertSame(['app/P.php', 'app/' . chr(92) . 'Http/X.php'], $this->spellingFiles($analyzer));
    }

    public function testAPathWithADoubledSlashLeavesNoDoubledKeyInTheFoldCaches(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->spellingProject();
        $names = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedNames');
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns(['*/HTTP/*']);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app//Http/H.php')));
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/Http/H.php')));
        $this->assertSame([$base . '/app/' => ['HTTP/Http' => true]], $names->getValue($analyzer));
    }

    // #184: an exclude ending in '/' (or '/.') names a directory, but it was
    // matched as written, and no pathname ends in '/', so it excluded nothing.

    /**
     * @return iterable<string, array{string}>
     */
    public static function excludesEndingInASlash(): iterable
    {
        foreach (['app/Http/', 'app/Http//', 'app/Http/./', 'app/Http/.', './app/Http/', 'app//Http/', '/app/Http/'] as $pattern) {
            yield $pattern => [$pattern];
        }
    }

    #[DataProvider('excludesEndingInASlash')]
    public function testAnExcludeEndingInASlashExcludesWhatIsBelowTheDirectory(string $pattern): void
    {
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns([$pattern]);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
    }

    #[DataProvider('excludesEndingInASlash')]
    public function testAnExcludeEndingInASlashAppliesWithNoWalk(string $pattern): void
    {
        $base = $this->spellingProject();
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns([$pattern]);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/Http/H.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/P.php')));
    }

    public function testAnAbsoluteExcludeEndingInASlashApplies(): void
    {
        $base = $this->spellingProject();
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach ([$base . '/app/Http/', $base . '/app/Http/.'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testMatchesPatternAgreesWithTheExcludesOnATrailingSlash(): void
    {
        $analyzer = new ConcreteFileAnalyzer();

        foreach (['app/Http/', 'app/Http//', 'app/Http/./', 'app/Http/.'] as $pattern) {
            $this->assertTrue($analyzer->matchesPatternPublic('app/Http/H.php', $pattern), $pattern);
            $this->assertFalse($analyzer->matchesPatternPublic('app/P.php', $pattern), $pattern);
        }
    }

    public function testAnExcludeOfOnlySlashesAndDotsStillExcludesNothing(): void
    {
        // Control: '/' read as a directory would be '/*', every absolute
        // pathname; '.', './' and '/.' name the base, never a reading that
        // drops every file.
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['/', '//', '///', '/.', '/./', '.', './', './/'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testATrailingSlashAfterAFileExcludesNothing(): void
    {
        // Control: 'app/P.php/' names a directory, and none is there.
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['app/P.php/', 'app/P.php/.', 'app/Http/H.php/'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testATrailingSlashNamesADirectory(): void
    {
        $spellings = new \ReflectionMethod(AbstractFileAnalyzer::class, 'excludeSpellings');
        $directory = new \ReflectionMethod(AbstractFileAnalyzer::class, 'directorySpelling');

        foreach (['app/Http/', 'app/Http/.', 'app/Http//', 'app/Http/./', 'app/Http/./.'] as $pattern) {
            $this->assertSame('app/Http', $directory->invoke(null, $pattern), $pattern);
        }

        foreach (['/', '//', '/.', './', '.', '/./', '../', '../../', './../', 'app/Http', 'app/Http/*', 'app/..', 'app' . chr(92), '*/', '?/', '.*/', 'app/H*/', '/*/', '/srv/pro?/'] as $pattern) {
            $this->assertNull($directory->invoke(null, $pattern), $pattern);
        }

        $this->assertSame('app/..', $directory->invoke(null, 'app/../'));
        // The reading is not a spelling: it needs the base
        // (addPathReadings(), matchesPattern()).
        $this->assertSame(['app/Http/'], $spellings->invoke(null, 'app/Http/'));
        $this->assertSame(['/p/app/Http/'], $spellings->invoke(null, '/p/app/Http/'));
        $this->assertSame(['//', '/'], $spellings->invoke(null, '//'));
    }

    public function testAnAbsoluteDirectoryIsTheBaseOrAboveIt(): void
    {
        $names = new \ReflectionMethod(AbstractFileAnalyzer::class, 'namesTheBaseOrAbove');
        $reaches = new \ReflectionMethod(AbstractFileAnalyzer::class, 'reachesTheBaseOrAbove');

        foreach (['/srv/p', '/srv//p', '/srv/./p', '/srv', '/srv/.', '//srv'] as $directory) {
            $this->assertTrue($names->invoke(null, $directory, '/srv/p'), $directory);
            $this->assertTrue($names->invoke(null, $directory, '/srv//p/'), $directory);
        }

        foreach (['/srv/p/app', '/srv/pq', '/sr', '/other'] as $directory) {
            $this->assertFalse($names->invoke(null, $directory, '/srv/p'), $directory);
        }

        $base = $this->spellingProject();
        $link = $this->spellingLink();
        $this->assertTrue($reaches->invoke(null, $link, $base));
        $this->assertTrue($reaches->invoke(null, $link . '/..', $base));
        $this->assertTrue($reaches->invoke(null, '/', $base));
        $this->assertFalse($reaches->invoke(null, $link . '/app', $base));
        $this->assertFalse($reaches->invoke(null, $this->testDir . '/gone', $base));
        $this->assertFalse($reaches->invoke(null, $link, $this->testDir . '/gone'));
        $this->assertFalse($reaches->invoke(null, $link . "\0", $base));
    }

    // #234: an exclude holding a '..' segment was matched as written, and
    // no pathname the walk yields holds one, so it excluded nothing. It is
    // resolved on disk, never by collapsing the string: 'app/x/..' is 'app'
    // only where 'app/x' is no link.

    /**
     * @return iterable<string, array{string}>
     */
    public static function excludesThroughADotDotSegment(): iterable
    {
        foreach (['app/../app/Http/*', 'routes/../app/Http/*', 'app/Http/../Http/*', 'app/x/../Http/*', 'app/x/..//Http/*', 'app/x/./../Http/*', 'app/x/../Http/', 'app/x/../Http/H.php'] as $pattern) {
            yield $pattern => [$pattern];
        }
    }

    #[DataProvider('excludesThroughADotDotSegment')]
    public function testAnExcludeThroughADotDotSegmentApplies(string $pattern): void
    {
        $base = $this->spellingProject();
        mkdir($base . '/app/x');
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns([$pattern]);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
    }

    #[DataProvider('excludesThroughADotDotSegment')]
    public function testAnExcludeThroughADotDotSegmentAppliesWithNoWalk(string $pattern): void
    {
        $base = $this->spellingProject();
        mkdir($base . '/app/x');
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base);
        $analyzer->setExcludePatterns([$pattern]);

        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/Http/H.php')));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/P.php')));
    }

    public function testAnExcludeThroughADotDotSegmentReachingTheBaseApplies(): void
    {
        $analyzer = $this->spellingAnalyzer(['app', 'routes']);

        // 'app/..' alone names the base, and no file.
        $analyzer->setExcludePatterns(['app/..']);
        $this->assertSame(['app/Http/H.php', 'app/P.php', 'routes/web.php'], $this->spellingFiles($analyzer));

        // '*' matches '/' too, so 'app/../*.php' is '*.php'.
        $analyzer->setExcludePatterns(['app/../*.php']);
        $this->assertSame([], $this->spellingFiles($analyzer));
        $analyzer->setExcludePatterns(['app/../routes/*']);
        $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer));
        $analyzer->setExcludePatterns(['app/Http/../../*']);
        $this->assertSame([], $this->spellingFiles($analyzer));
    }

    public function testAnExcludeThroughADotDotSegmentIsRespelledOnDisk(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->spellingProject();
        mkdir($base . '/app/x');
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['app/x/../HTTP/*', 'APP/x/../Http/*', 'app/x/../?ttp/h.PHP'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnExcludeThroughALinkFollowedByADotDotIsResolvedPhysically(): void
    {
        // 'app/x' links to '<base>/routes/deep': its '..' is 'routes', not
        // 'app', so 'app/x/../Http/*' names '<base>/routes/Http', and
        // 'app/x/../web.php' the file in 'routes'.
        $base = $this->spellingProject();
        mkdir($base . '/routes/deep');
        mkdir($base . '/routes/Http');
        file_put_contents($base . '/routes/Http/R.php', "<?php\n");

        if (! function_exists('symlink') || ! @symlink($base . '/routes/deep', $base . '/app/x')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $analyzer = $this->spellingAnalyzer(['app', 'routes']);
        $analyzer->setExcludePatterns(['app/x/../Http/*']);
        $this->assertSame(['app/Http/H.php', 'app/P.php', 'routes/web.php'], $this->spellingFiles($analyzer));

        $analyzer->setExcludePatterns(['app/x/../web.php']);
        $this->assertSame(['app/Http/H.php', 'app/P.php', 'routes/Http/R.php'], $this->spellingFiles($analyzer));
    }

    public function testAnExcludeThroughALinkWhoseParentIsReallyTheDirectoryApplies(): void
    {
        $base = $this->spellingProject();

        if (! function_exists('symlink') || ! @symlink($base . '/app/Http', $base . '/app/x')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/x/../Http/*']);

        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testAnExcludeThroughALinkOutOfTheBaseFollowedByADotDotExcludesNothing(): void
    {
        $base = $this->spellingProject();
        mkdir($this->testDir . '/elsewhere/deep', 0777, true);

        if (! function_exists('symlink') || ! @symlink($this->testDir . '/elsewhere/deep', $base . '/app/x')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/x/../Http/*', 'app/x/../../*']);

        $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testALinkNotFollowedByADotDotIsNotResolved(): void
    {
        // Control: 'applink' links to 'app', but 'applink/Http/*' names the
        // files the walk reaches through 'applink', not those under 'app'.
        $base = $this->spellingProject();

        if (! function_exists('symlink') || ! @symlink($base . '/app', $base . '/applink')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['applink/Http/*', 'applink/*', $base . '/applink/Http/*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnExcludeThroughADotDotSegmentNamingNothingExcludesNothing(): void
    {
        // Control: resolved on disk, so a '..' after a missing directory, a
        // '..' out of the base, or one after the first wildcard names
        // nothing, and the pattern is matched only as written.
        $analyzer = $this->spellingAnalyzer(['app']);

        foreach (['app/missing/../Http/*', '../*', '../../*', 'app/../../*', '*/../Http/*', 'app/P.php/../Http/*', "app/x\0/../Http/*"] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnExcludeThroughADotDotSegmentStaysQuietUnderAThrowingErrorHandler(): void
    {
        $base = $this->spellingProject();
        mkdir($base . '/app/x');
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/x/../Http/*', '../../../../../../../../../../nowhere/../*']);

        $this->withThrowingErrorHandler(function () use ($analyzer): void {
            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));
        });
    }

    public function testAnExcludeThroughADotDotSegmentOutOfOpenBasedirStaysQuiet(): void
    {
        // '<base>/../other/..' resolves to the base's parent, outside
        // open_basedir, where realpath() warns.
        $project = $this->testDir . '/proj';
        $other = $this->testDir . '/other';
        mkdir($project . '/app/Http', 0777, true);
        mkdir($project . '/app/x');
        mkdir($other);
        file_put_contents($project . '/app/A.php', "<?php\n");
        file_put_contents($project . '/app/Http/H.php', "<?php\n");

        $run = $this->analyzeUnderOpenBasedir($project, ['app'], [$project, $other], 'strict', WalkingFileAnalyzer::class, ['../other/../proj/app/A.php', 'app/x/../Http/*']);

        $this->assertSame('passed: 1 files analyzed', $run['result'], $run['output']);
        $this->assertSame(['app/A.php'], $run['files']);
    }

    public function testADotDotReadingIsOnlyMadeForARelativePatternWithADotDotBeforeTheFirstWildcard(): void
    {
        $base = $this->spellingProject();
        mkdir($base . '/app/x');
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'dotDotReading');

        $this->assertSame('app/Http/*', $method->invoke(null, $base, 'app/x/../Http/*'));
        $this->assertSame('app/Http/*', $method->invoke(null, $base, 'app/x/..//Http/*'));
        $this->assertSame('Http/*', $method->invoke(null, $base, 'app/../Http/*'));
        $this->assertSame('app', $method->invoke(null, $base, 'app/x/..'));
        $this->assertSame('app', $method->invoke(null, $base, 'app/x/../'));
        $this->assertSame('app/Http', $method->invoke(null, $base, 'app/./x/../Http'));
        $this->assertSame('', $method->invoke(null, $base, 'app/..'));
        $this->assertSame('', $method->invoke(null, $base . '/', 'app/x/../..'));
        $this->assertSame('app/Http/*', $method->invoke(null, $base, '../proj/app/Http/*'));
        $this->assertSame('app', $method->invoke(null, $base, 'app/x/..', true));
        $this->assertNull($method->invoke(null, $base, '..'));
        // A sibling whose name starts with the base's is not under it.
        mkdir($base . 'x');
        $this->assertNull($method->invoke(null, $base, '../projx/*'));
        $this->assertNull($method->invoke(null, $base, 'app/P.php/../Http/*'));
        $this->assertNull($method->invoke(null, $base, "app\0/../Http/*"));
        $this->assertNull($method->invoke(null, $base . "\0", 'app/../Http/*'));
        $this->assertNull($method->invoke(null, $this->testDir . '/gone', 'app/../Http/*'));
        $this->assertNull($method->invoke(null, $base, 'app/Http/*'));
        $this->assertNull($method->invoke(null, $base, '*/../Http/*'));
        $this->assertNull($method->invoke(null, $base, 'app/x..y/Http/*'));
        $this->assertNull($method->invoke(null, $base, $base . '/app/x/../Http/*'));
        $this->assertNull($method->invoke(null, $base, 'app/missing/../Http/*'));

        // A directory named with a wildcard, reached through a link, is not
        // written into the reading, where it would match as one.
        foreach (['a*b', 'a?b'] as $name) {
            mkdir($base . '/' . $name . '/x', 0777, true);

            if (! function_exists('symlink') || ! @symlink($base . '/' . $name . '/x', $base . '/app/' . $name)) {
                $this->markTestSkipped('symlink() is not available here');
            }

            $this->assertNull($method->invoke(null, $base, 'app/' . $name . '/../Http/*'), $name);
        }
    }

    // Review of #184/#234: a directory reading that resolves to the base
    // names it as './' does, and excludes nothing; '*/' is matched against
    // the relative path only; a link '..' does not follow keeps its
    // written spelling; and a '..' out of the base may come back into it.

    public function testATrailingSlashExcludeResolvingToTheBaseExcludesNothing(): void
    {
        $base = $this->spellingProject();
        mkdir($base . '/app/x');
        file_put_contents($base . '/R.php', "<?php\n");
        $all = ['R.php', 'app/Http/H.php', 'app/P.php', 'routes/web.php'];
        $analyzer = $this->spellingAnalyzer(['app', 'routes', 'R.php']);

        foreach (['./', 'app/../', 'app/..//', 'app/../.', 'routes/../', 'app/x/../../'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame($all, $this->spellingFiles($analyzer), $pattern);
        }

        // 'app/x/..' is 'app', so 'app/x/../' still names what is below it.
        foreach (['app/x/../', 'app/x/../.', 'routes/../app/'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['R.php', 'routes/web.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnExplicitStarThroughADotDotToTheBaseAgreesWithDotSlashStar(): void
    {
        $analyzer = $this->spellingAnalyzer(['app', 'routes']);

        foreach (['./*', 'app/../*'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame([], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testADirectoryReadingOfARelativeExcludeIsMatchedAgainstTheRelativePathOnly(): void
    {
        // Under the relative base 'proj', 'proj/' names '<base>/proj', not
        // the pathname 'proj/...' of every file under the base.
        $base = $this->spellingProject();
        mkdir($base . '/proj');
        file_put_contents($base . '/proj/X.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($this->testDir);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('proj');
            $analyzer->setExcludePatterns(['proj/']);

            $this->assertSame(['proj/app/Http/H.php', 'proj/app/P.php', 'proj/routes/web.php', 'proj/vendor/V.php'], $this->sortedPhpFiles($analyzer));
            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('proj/app/P.php')));
            $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo('proj/proj/X.php')));
        } finally {
            chdir($cwd);
        }
    }

    public function testMatchesPatternGivesOnlyALiteralDirectoryItsReading(): void
    {
        $analyzer = new ConcreteFileAnalyzer();

        foreach (['*/', '*/.', '?/', 'app/H*/'] as $pattern) {
            $this->assertFalse($analyzer->matchesPatternPublic('app/Http/R.php', $pattern), $pattern);
        }

        $this->assertTrue($analyzer->matchesPatternPublic('app/R.php', 'app/'));
        // An absolute pattern's directory reading is absolute.
        $this->assertTrue($analyzer->matchesPatternPublic('/abs/app/R.php', '/abs/app/'));
        $this->assertFalse($analyzer->matchesPatternPublic('/abs/R.php', '/abs/app/'));
    }

    public function testALinkTheDotDotDoesNotFollowKeepsItsWrittenSpelling(): void
    {
        $base = $this->spellingProject();
        mkdir($base . '/app/x');

        if (! function_exists('symlink') || ! @symlink($base . '/app', $base . '/applink')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        foreach (['applink/Http/*', 'applink/Http/../Http/*', 'applink/x/../Http/*'] as $pattern) {
            $analyzer = $this->spellingAnalyzer(['app']);
            $analyzer->setExcludePatterns([$pattern]);
            $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer), $pattern);

            $analyzer = $this->spellingAnalyzer(['applink']);
            $analyzer->setExcludePatterns([$pattern]);
            $this->assertSame(['applink/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testAnExcludeThroughADotDotOutOfTheBaseAndBackInApplies(): void
    {
        $base = $this->spellingProject();
        mkdir($base . '/app/x');

        foreach (['../proj/app/Http/*', 'app/x/../../../proj/app/Http/*', '../proj/./app/Http/*'] as $pattern) {
            $analyzer = $this->spellingAnalyzer(['app']);
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer), $pattern);
        }
    }

    public function testALinkOutsideTheBaseIntoItIsResolvedOnlyWhereADotDotFollowsIt(): void
    {
        // '<T>/ext' links to '<base>/app/Http': '../ext/..' is '<base>/app',
        // but '../ext/Http/*' names nothing below the base, and is not
        // widened to '<base>/app/Http/Http'.
        $base = $this->spellingProject();

        if (! function_exists('symlink') || ! @symlink($base . '/app/Http', $this->testDir . '/ext')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['../ext/../Http/*']);
        $this->assertSame(['app/P.php'], $this->spellingFiles($analyzer));

        $analyzer->setExcludePatterns(['../ext/*', '../ext/H.php', '../elsewhere/../proj/app/Http/*', '../../*']);
        $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer));
    }

    public function testAnAbsoluteSpellingOfTheBaseEndingInASlashExcludesNothing(): void
    {
        // The base, a link to it, or a directory above it, ending in '/',
        // names the base as './' does, and excludes nothing.
        $base = $this->spellingProject();
        $link = $this->spellingLink();
        file_put_contents($base . '/R.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['.']);

        foreach ([$base . '/', $base . '/.', $base . '//', $base . '/./', $link . '/', $this->testDir . '/', $this->testDir . '/./', './', '/', 'app/../', '../proj/'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertContains('R.php', $this->spellingFiles($analyzer), $pattern);
            $this->assertContains('app/P.php', $this->spellingFiles($analyzer), $pattern);
            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/R.php')), $pattern);
            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/P.php')), $pattern);
        }

        foreach ([$base . '/', $base . '/.', $base . '//', $this->testDir . '/'] as $pattern) {
            $this->assertFalse($analyzer->matchesPatternPublic($base . '/R.php', $pattern), $pattern);
        }
    }

    public function testAnAbsoluteDirectoryBelowTheBaseEndingInASlashStillApplies(): void
    {
        $base = $this->spellingProject();
        $link = $this->spellingLink();
        file_put_contents($base . '/R.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['.']);
        $all = ['R.php', 'app/P.php', 'routes/web.php', 'vendor/V.php'];

        foreach ([$base . '/app/Http/', $base . '/app/Http/.', $base . '//app/Http/', $link . '/app/Http/', '/app/Http/'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame($all, $this->spellingFiles($analyzer), $pattern);
            $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/Http/H.php')), $pattern);
        }

        // Under the join rule (#131) '/app/' is '<base>/app', not '/app'.
        $analyzer->setExcludePatterns(['/app/']);
        $this->assertSame(['R.php', 'routes/web.php', 'vendor/V.php'], $this->spellingFiles($analyzer));

        $this->assertTrue($analyzer->matchesPatternPublic($base . '/app/Http/H.php', $base . '/app/Http/'));
        $this->assertFalse($analyzer->matchesPatternPublic($base . '/app/P.php', $base . '/app/Http/'));
    }

    // A trailing-slash pattern gets its directory reading only where its
    // directory holds no '*' or '?': a wildcard one names no one directory,
    // and read as its contents it covered the base itself.

    public function testAWildcardDirectoryPatternExcludesNothingUnderTheBaseDot(): void
    {
        $base = $this->spellingProject();
        file_put_contents($base . '/R.php', "<?php\n");
        mkdir($base . '/.git');
        file_put_contents($base . '/.git/G.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($base);

        try {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('.');
            $analyzer->setPaths(['']);
            $analyzer->setExcludePatterns([]);
            $all = $this->sortedPhpFiles($analyzer);
            $this->assertContains('./R.php', $all);

            foreach (['*/', '?/', '?*/', '*/.', '.*/'] as $pattern) {
                $analyzer->setExcludePatterns([$pattern]);

                $this->assertSame($all, $this->sortedPhpFiles($analyzer), $pattern);
                $this->assertFalse($analyzer->matchesPatternPublic('./R.php', $pattern), $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testAWildcardAbsoluteDirectoryPatternExcludesNothing(): void
    {
        $base = $this->spellingProject();
        file_put_contents($base . '/R.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['.']);

        foreach (['/*/', '/*/*/', '/' . explode('/', ltrim($this->testDir, '/'))[0] . '/*/', $this->testDir . '/pro?/', $this->testDir . '/pro*/', dirname($this->testDir) . '/*/', $base . '/app/H*/'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertContains('R.php', $this->spellingFiles($analyzer), $pattern);
            $this->assertContains('app/Http/H.php', $this->spellingFiles($analyzer), $pattern);
            $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/R.php')), $pattern);
        }
    }

    public function testADirectoryPatternNamingTheParentOfTheBaseExcludesNothing(): void
    {
        // '../' names the base's parent as '<T>/' does, and like it, and
        // './' and '/', excludes nothing, even for an entry outside the base.
        $base = $this->spellingProject();
        mkdir($this->testDir . '/ext');
        file_put_contents($this->testDir . '/ext/E.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['../ext', 'app']);

        foreach (['../', '../../', './../', $this->testDir . '/'] as $pattern) {
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['../ext/E.php', 'app/Http/H.php', 'app/P.php'], array_map(static fn (string $f): string => str_replace($base . '/', '', $f), $this->sortedPhpFiles($analyzer)), $pattern);
        }
    }

    // #235: on POSIX '\' is a filename byte, but the relative path excludes
    // were matched against read it as '/' (relativeTo()), so a directory
    // named 'w\' or '\w' could not be named, and 'app\Http' or 'app/\Http'
    // was covered by a pattern naming 'app/Http' or 'app//Http'.

    public function testAnExcludeNamesADirectoryWhoseNameEndsInABackslash(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $bs = chr(92);
        $base = $this->spellingProject();
        mkdir($base . '/w' . $bs . '/Http', 0777, true);
        mkdir($base . '/w');
        file_put_contents($base . '/w' . $bs . '/Http/H.php', "<?php\n");
        file_put_contents($base . '/w/P.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['w' . $bs, 'w']);
        $analyzer->setExcludePatterns(['w' . $bs . '/Http/*']);

        $this->assertSame(['w/P.php'], $this->spellingFiles($analyzer));
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/w' . $bs . '/Http/H.php')));
        // A consumer's own '//' is folded on the pathname, never through '\'.
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/w' . $bs . '//Http/H.php')));
    }

    public function testAnExcludeNamesADirectoryWhoseNameStartsWithABackslash(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $bs = chr(92);
        $base = $this->spellingProject();
        mkdir($base . '/' . $bs . 'w/Http', 0777, true);
        file_put_contents($base . '/' . $bs . 'w/Http/H.php', "<?php\n");
        // The whole base is walked: an entry '\w' is joined as 'w'
        // (PathHelper::join() trims a leading '\'), which is not this test.
        $analyzer = $this->spellingAnalyzer([]);

        $analyzer->setExcludePatterns([$bs . 'w/Http/*']);
        $this->assertNotContains($bs . 'w/Http/H.php', $this->spellingFiles($analyzer));
        $this->assertContains('app/Http/H.php', $this->spellingFiles($analyzer));
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/' . $bs . 'w/Http/H.php')));

        // 'w/Http/*' names 'w', not '\w': relativeTo() reads '<base>/\w' as
        // '<base>//w', which the leading '/' trim made 'w/Http/H.php'.
        $analyzer->setExcludePatterns(['w/Http/*']);
        $this->assertContains($bs . 'w/Http/H.php', $this->spellingFiles($analyzer));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/' . $bs . 'w/Http/H.php')));
    }

    public function testAnExcludeNamingAPathDoesNotCoverADirectoryNamedWithABackslashInIt(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $bs = chr(92);
        $base = $this->spellingProject();
        mkdir($base . '/app' . $bs . 'Http');
        file_put_contents($base . '/app' . $bs . 'Http/X.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['app', 'app' . $bs . 'Http']);
        $analyzer->setExcludePatterns(['app/Http/*']);

        $this->assertSame(['app/P.php', 'app' . $bs . 'Http/X.php'], $this->spellingFiles($analyzer));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app' . $bs . 'Http/X.php')));
    }

    public function testADoubledSlashExcludeDoesNotCoverADirectoryNamedWithALeadingBackslash(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $bs = chr(92);
        $base = $this->spellingProject();
        mkdir($base . '/app/' . $bs . 'Http');
        file_put_contents($base . '/app/' . $bs . 'Http/X.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app//Http/*']);

        $this->assertSame(['app/P.php', 'app/' . $bs . 'Http/X.php'], $this->spellingFiles($analyzer));
        $this->assertTrue($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/' . $bs . 'Http/X.php')));
    }

    public function testAnExcludeNamesADirectoryWithALeadingBackslashBelowASlash(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        $bs = chr(92);
        $base = $this->spellingProject();
        mkdir($base . '/app/' . $bs . 'Http');
        file_put_contents($base . '/app/' . $bs . 'Http/X.php', "<?php\n");
        $analyzer = $this->spellingAnalyzer(['app']);
        $analyzer->setExcludePatterns(['app/' . $bs . 'Http/*']);

        $this->assertSame(['app/Http/H.php', 'app/P.php'], $this->spellingFiles($analyzer));
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic(new \SplFileInfo($base . '/app/' . $bs . 'Http/X.php')));
    }

    public function testExcludeRelativePathKeepsABackslashOnPosixOnly(): void
    {
        $bs = chr(92);
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'excludeRelativePath');

        // POSIX: '\' is a byte, so the path is cut off the base exactly.
        $this->assertSame('w' . $bs . '/Http/H.php', $method->invoke(null, '/b/w' . $bs . '/Http/H.php', '/b', false));
        $this->assertSame($bs . 'w/Http/H.php', $method->invoke(null, '/b/' . $bs . 'w/Http/H.php', '/b', false));
        $this->assertSame('app/H.php', $method->invoke(null, '/b/app/H.php', '/b/', false));
        $this->assertSame('/app/H.php', $method->invoke(null, '/b//app/H.php', '/b', false));
        $this->assertSame('b/app/H.php', $method->invoke(null, '/b/app/H.php', '/', false));
        $this->assertSame('app/H.php', $method->invoke(null, '/b' . $bs . '/app/H.php', '/b' . $bs, false));
        $this->assertSame('/c/app/H.php', $method->invoke(null, '/c/app/H.php', '/b', false));
        $this->assertSame('/bx/H.php', $method->invoke(null, '/bx/H.php', '/b', false));
        $this->assertSame('/b/H.php', $method->invoke(null, '/b/H.php', '', false));
        $this->assertSame('./app/H.php', $method->invoke(null, './app/H.php', '.', false));

        // Windows: '\' is a separator, read as '/' as relativeTo() reads it.
        $this->assertSame('app/Http/H.php', $method->invoke(null, 'C:' . $bs . 'p' . $bs . 'app' . $bs . 'Http' . $bs . 'H.php', 'C:' . $bs . 'p', true));
        $this->assertSame('app/Http/H.php', $method->invoke(null, 'C:/p/app' . $bs . 'Http/H.php', 'C:/p', true));
        $this->assertSame('w/Http/H.php', $method->invoke(null, '/b/w' . $bs . 'Http/H.php', '/b', true));
    }

    /**
     * <T>/proj with app/Http/H.php, app/P.php, routes/web.php and
     * vendor/V.php; built once per test.
     */
    private function spellingProject(): string
    {
        $base = $this->testDir . '/proj';

        if (! is_dir($base)) {
            foreach (['app/Http/H.php', 'app/P.php', 'routes/web.php', 'vendor/V.php'] as $file) {
                @mkdir(dirname($base . '/' . $file), 0777, true);
                file_put_contents($base . '/' . $file, "<?php\n");
            }
        }

        return $base;
    }

    /**
     * <T>/projlink, a symlink to spellingProject().
     */
    private function spellingLink(): string
    {
        $base = $this->spellingProject();
        $link = $this->testDir . '/projlink';

        if (! function_exists('symlink') || ! @symlink($base, $link)) {
            $this->markTestSkipped('symlink() is not available here');
        }

        return $link;
    }

    /**
     * @param  array<string>  $paths
     */
    private function spellingAnalyzer(array $paths): ConcreteFileAnalyzer
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->spellingProject());
        $analyzer->setPaths($paths);

        return $analyzer;
    }

    /**
     * The files $analyzer yields, relative to spellingProject(), sorted.
     *
     * @return list<string>
     */
    private function spellingFiles(ConcreteFileAnalyzer $analyzer): array
    {
        $prefix = $this->spellingProject() . '/';
        $files = array_map(static fn (string $file): string => str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : $file, $analyzer->getPhpFilesPublic());
        sort($files);

        return $files;
    }

    // =========================================================================
    // Respelling lists only what the volume may fold - ShieldCI/analyzers-core#114
    //
    // Every entry listed each directory on its path on every walk, so one
    // file in a 60k-entry directory cost a whole scandir() per walk on every
    // filesystem, typed as on disk or not; and a non-ASCII exclude typed as
    // on disk listed its directory even where nothing folds.
    // =========================================================================

    public function testRespellingAnEntryListsNothingWhereNoNameCouldFold(): void
    {
        // '€' has no case and no other normal form, a digit has neither, and
        // a name that cannot be stat'ed is not there in any spelling: none
        // of them needs a listing, on any volume.
        $this->skipWhereZeroWidthCodePointsFold();
        $project = $this->unreadableProject();
        mkdir($project . "/123/\u{20ac}4", 0777, true);
        file_put_contents($project . "/123/\u{20ac}4/5.php", "<?php\n");
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $analyzer = new ConcreteFileAnalyzer();

        // '5.php' is left out: its letters list '€4' where the volume folds
        // case, as any lettered name must there.
        foreach (['123', "123/\u{20ac}4", '123/9/8', 'gone/x', '7'] as $entry) {
            $this->assertSame($project . '/' . $entry, $onDiskSpelling->invoke($analyzer, $project, $project . '/' . $entry, false), $entry);
        }

        $this->assertSame([], $listings->getValue($analyzer));

        $walk = $this->caseAnalyzer(['123', "123/\u{20ac}4/5.php", '123/9']);
        $this->assertSame([$project . "/123/\u{20ac}4/5.php"], $walk->getPhpFilesPublic());
        $this->assertSame(['123/9'], $walk->getMissingPathsPublic());
    }

    public function testRespellingACorrectlySpelledEntryListsNothingWhereNamesKeepCase(): void
    {
        // The issue's case, counted rather than timed: one file in a large
        // directory, typed as on disk, listed that directory on every walk.
        // Miscased entries name nothing on this volume, and need no listing
        // to say so.
        $this->requireCaseSensitiveFilesystem();
        $project = $this->unreadableProject();
        $big = $project . '/big';
        mkdir($big . '/sub', 0777, true);
        mkdir($big . "/\u{03c9}1");
        file_put_contents($big . '/Z.php', "<?php\n");
        file_put_contents($big . "/\u{03c9}1/W.php", "<?php\n");

        for ($i = 0; $i < 50; $i++) {
            touch($big . '/f' . $i . '.php');
        }

        $entries = ['big/Z.php', 'big/sub', "big/\u{03c9}1", 'BIG/Z.php', 'big/SUB', "big/\u{03a9}1"];
        $expected = [$big . '/Z.php', $big . "/\u{03c9}1/W.php"];

        // Only where the volume does not fold normalisation, as ext4 does
        // not: on APFS the NFD spelling reaches the same directory, and only
        // the listing can tell which of the two is on disk.
        mkdir($big . "/caf\u{00e9}");
        file_put_contents($big . "/caf\u{00e9}/C.php", "<?php\n");

        if (! is_dir($big . "/cafe\u{0301}")) {
            $entries[] = "big/caf\u{00e9}";
            $expected[] = $big . "/caf\u{00e9}/C.php";
        }

        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $analyzer = new ConcreteFileAnalyzer();

        foreach ($entries as $entry) {
            $this->assertSame($project . '/' . $entry, $onDiskSpelling->invoke($analyzer, $project, $project . '/' . $entry, false), $entry);
        }

        $this->assertSame([], $listings->getValue($analyzer));

        $walk = $this->caseAnalyzer($entries);
        $this->assertSame($expected, $walk->getPhpFilesPublic());
        $this->assertSame(['BIG/Z.php', 'big/SUB', "big/\u{03a9}1"], $walk->getMissingPathsPublic());
    }

    public function testANonAsciiPatternTypedAsOnDiskListsNothingWhereItCannotFold(): void
    {
        // A non-ASCII byte used to list its directory whatever the volume:
        // '€' has no case and no other normal form, so the probes settle it.
        $this->skipWhereZeroWidthCodePointsFold();
        $project = $this->unreadableProject();
        mkdir($project . "/123/\u{20ac}4", 0777, true);
        file_put_contents($project . "/123/\u{20ac}4/5.php", "<?php\n");
        file_put_contents($project . '/123/6.php', "<?php\n");
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskPattern');
        $analyzer = new ConcreteFileAnalyzer();

        foreach (["123/\u{20ac}4/*", "\u{20ac}9/*", $project . "/123/\u{20ac}4/*"] as $pattern) {
            $this->assertSame($pattern, $onDiskPattern->invoke($analyzer, $project, $pattern), $pattern);
        }

        $this->assertSame([], $listings->getValue($analyzer));

        $walk = $this->caseAnalyzer(['123']);
        $walk->setExcludePatterns(["123/\u{20ac}4/*"]);
        $this->assertSame([$project . '/123/6.php'], $walk->getPhpFilesPublic());
    }

    public function testAnEntryKeptAsTypedIsRecordedForTheSpellingsAfterIt(): void
    {
        // Kept without a listing, '2' may sit in a directory that cannot be
        // listed (#112), so its spelling is recorded as unlistedSpelling()
        // records it: a later spelling of the same file folds into it.
        $this->skipWhereZeroWidthCodePointsFold();
        $project = $this->unreadableProject();
        mkdir($project . '/1/2', 0777, true);
        $two = lstat($project . '/1/2');
        $this->assertNotFalse($two);
        $this->lock($project . '/1', 0111);
        $analyzer = new ConcreteFileAnalyzer();
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');

        $this->assertSame($project . '/1/2', $onDiskSpelling->invoke($analyzer, $project, $project . '/1/2', false));
        $this->assertSame([], (new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings'))->getValue($analyzer));
        // Only in '1', which cannot be read: the base can, and is listed
        // whenever a later spelling needs it, so nothing is recorded there.
        $this->assertSame(
            [$project . '/1/' => [$two['dev'] . ':' . $two['ino'] => ['2']]],
            (new \ReflectionProperty(AbstractFileAnalyzer::class, 'unlistedSpellings'))->getValue($analyzer)
        );
    }

    public function testASpellingNoProbeSeesStillFoldsBelowAnUnlistableDirectory(): void
    {
        // APFS folds KELVIN SIGN into 'K' (canonical equivalence) whether or
        // not it folds case, and 'K1' has no other normal form to probe: the
        // gate keeps it unlisted, and the KELVIN SIGN spelling after it must
        // still meet it in one root.
        $project = $this->unreadableProject();
        mkdir($project . "/app/\u{212a}1");
        file_put_contents($project . "/app/\u{212a}1/K.php", "<?php\n");

        if (! is_dir($project . '/app/K1')) {
            $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
        }

        $this->lock($project . '/app', 0111);
        $analyzer = $this->caseAnalyzer(['app/K1', "app/\u{212a}1"]);

        $this->assertSame([$project . '/app/K1/K.php'], $analyzer->getPhpFilesPublic());
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testOnWindowsEveryEntrySegmentIsStillListed(): void
    {
        // NTFS reaches 'name.' and 'name ' as 'name', and '123456~1' as its
        // long name: aliases no probe of the typed name can see, so entries
        // there are respelled from listings as before.
        $project = $this->unreadableProject();
        mkdir($project . '/123');
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $analyzer = new ConcreteFileAnalyzer();

        $this->assertSame($project . '/123', $onDiskSpelling->invoke($analyzer, $project, $project . '/123', true));
        $this->assertSame([$project . '/'], array_keys((array) (new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings'))->getValue($analyzer)));
    }

    public function testANonAsciiSegmentListsWhereItsFormsCannotBeProbed(): void
    {
        // Not valid UTF-8, or no mbstring to read a case with: the answer
        // stays the conservative one, as before #114.
        $project = $this->unreadableProject();
        mkdir($project . "/\u{20ac}4");
        $stat = lstat($project . "/\u{20ac}4");
        $this->assertNotFalse($stat);
        $identity = $stat['dev'] . ':' . $stat['ino'];
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'mayBeSpelledOtherwise');
        $analyzer = new ConcreteFileAnalyzer();

        $this->assertTrue($method->invoke($analyzer, $project, "\xff4", $identity));
        $this->assertTrue($method->invoke($analyzer, $project, "\u{20ac}4", $identity, false));
        // Control: with mbstring, '€4' is settled by probes - where the
        // volume does not ignore zero-width code points.
        $this->skipWhereZeroWidthCodePointsFold();
        $this->assertFalse($method->invoke($analyzer, $project, "\u{20ac}4", $identity));
    }

    public function testAUnicodeCasedNameWithNoAsciiLetterListsWhereTheVolumeFoldsCase(): void
    {
        // 'ω1' has no ASCII letter to probe the volume's case with, so its
        // own Unicode case is asked: on a folding volume 'Ω1' is respelled.
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        mkdir($project . "/\u{03c9}1");
        file_put_contents($project . "/\u{03c9}1/W.php", "<?php\n");
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');

        $this->assertSame($project . "/\u{03c9}1", $onDiskSpelling->invoke(new ConcreteFileAnalyzer(), $project, $project . "/\u{03a9}1", false));
        $this->assertSame([$project . "/\u{03c9}1/W.php"], $this->caseAnalyzer(["\u{03a9}1", "\u{03c9}1"])->getPhpFilesPublic());
    }

    /**
     * Pairs of canonically equivalent names, [on disk, typed], that APFS
     * folds into one whether or not it folds case, where the typed one is
     * already NFC and NFD (or the on-disk one is).
     *
     * @return list<array{string, string}>
     */
    private static function canonicalPairs(): array
    {
        return [
            ["\u{F900}", "\u{8C48}"],
            ["\u{8C48}", "\u{F900}"],
            ["\u{037E}", ';'],
            ["\u{212A}1", 'K1'],
            ["\u{2126}", "\u{03A9}"],
            ["\u{212B}", "\u{00C5}"],
            ["\u{00C5}", "\u{212B}"],
            ["x\u{0302}\u{0323}", "x\u{0323}\u{0302}"],
        ];
    }

    public function testCanonicallyEquivalentSpellingsMeetInOneRoot(): void
    {
        // A name the volume folds through a canonical singleton, a CJK
        // compatibility ideograph or reordered marks has no other NFC or
        // NFD form to probe; the canonical alternative finds the folding,
        // so each pair still walks as one root and an exclude in either
        // spelling applies. Master listed every entry's directories, so the
        // roots met there too; an ASCII exclude (';', 'K1') did not apply
        // there to a name stored in its singleton, since #113 probed only
        // ASCII case before keeping such a pattern as typed.
        // Each pair runs only where the volume folds it: APFS folds all of
        // them, HFS+ keeps U+F900, KELVIN SIGN, OHM SIGN and ANGSTROM SIGN
        // apart from their normal forms, ext4 folds none.
        $project = $this->unreadableProject();
        $folded = 0;

        foreach (self::canonicalPairs() as $i => [$disk, $typed]) {
            mkdir($project . '/c' . $i . '/' . $disk, 0777, true);

            if (! is_dir($project . '/c' . $i . '/' . $typed)) {
                continue;
            }

            $folded++;
            file_put_contents($project . '/c' . $i . '/' . $disk . '/X.php', "<?php\n");
            // The walk yields the name as the directory lists it, which
            // HFS+ may store decomposed.
            $stored = array_values(array_diff((array) scandir($project . '/c' . $i), ['.', '..']));
            $this->assertCount(1, $stored);
            $file = $project . '/c' . $i . '/' . $stored[0] . '/X.php';

            foreach ([[$typed, $disk], [$disk, $typed]] as $order) {
                $paths = array_map(static fn (string $name): string => 'c' . $i . '/' . $name, $order);
                $this->assertSame([$file], $this->caseAnalyzer($paths)->getPhpFilesPublic(), json_encode($paths) ?: '');

                $excluded = $this->caseAnalyzer([$paths[0]]);
                $excluded->setExcludePatterns([$paths[1] . '/*']);
                $this->assertSame([], $excluded->getPhpFilesPublic(), json_encode($paths) ?: '');
            }
        }

        if ($folded === 0) {
            $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS, HFS+)');
        }
    }

    public function testAnExcludeTypedAsCreatedStillAppliesOnHfsPlus(): void
    {
        // HFS+ stores 'U+F900 U+AC00' as 'U+F900 U+1100 U+1161': NFD but
        // for U+F900, a form neither NFC nor NFD of the typed name reaches.
        $base = $this->testDir . '/hfs';
        mkdir($base . "/d/\u{F900}\u{AC00}", 0777, true);
        file_put_contents($base . "/d/\u{F900}\u{AC00}/X.php", "<?php\n");

        if (! in_array("\u{F900}\u{1100}\u{1161}", (array) scandir($base . '/d'), true)) {
            $this->markTestSkipped('needs HFS+');
        }

        $a = new ConcreteFileAnalyzer();
        $a->setBasePath($base);
        $a->setPaths(['d']);
        $a->setExcludePatterns(["d/\u{F900}\u{AC00}/*"]);
        $this->assertSame([], $a->getPhpFilesPublic());

        $a->setPaths(["d/\u{F900}\u{AC00}", "d/\u{F900}\u{1100}\u{1161}"]);
        $a->setExcludePatterns([]);
        $this->assertSame([$base . "/d/\u{F900}\u{1100}\u{1161}/X.php"], $a->getPhpFilesPublic());
    }

    public function testSingletonsHfsPlusKeepMeetTheirStoredFormInOneRoot(): void
    {
        // Created as KELVIN SIGN, GREEK QUESTION MARK, GREEK VARIA, HFS+
        // stores KELVIN SIGN, ';', '`': the typed spelling reaches it only
        // through its HFS+ form. Case-sensitive HFS+ alone; a case-insensitive
        // volume finds it through case, APFS through the canonical forms.
        $this->requireCaseSensitiveFilesystem();
        $base = $this->testDir . '/hfs';
        $created = "\u{212A}\u{037E}\u{1FEF}";
        mkdir($base . '/d/' . $created, 0777, true);
        file_put_contents($base . '/d/' . $created . '/X.php', "<?php\n");

        if (! in_array("\u{212A};`", (array) scandir($base . '/d'), true)) {
            $this->markTestSkipped('needs HFS+');
        }

        $a = new ConcreteFileAnalyzer();
        $a->setBasePath($base);
        $a->setPaths(['d/' . $created, "d/\u{212A};`"]);
        $this->assertSame([$base . "/d/\u{212A};`/X.php"], $a->getPhpFilesPublic());

        $a->setPaths(['d']);
        $a->setExcludePatterns(['d/' . $created . '/*']);
        $this->assertSame([], $a->getPhpFilesPublic());
    }

    public function testAMarkHfsPlusKeepsInPlaceStillMeetsItsStoredForm(): void
    {
        // HFS+ treats a mark assigned after Unicode 3.2 as a starter that
        // never moves: ALEF WITH MADDA ABOVE + U+0656 is stored decomposed,
        // U+0656 after U+0653 although NFD orders it first.
        $base = $this->testDir . '/hfs';
        $name = "\u{0622}\u{0656}";
        mkdir($base . '/d/' . $name, 0777, true);
        file_put_contents($base . '/d/' . $name . '/X.php', "<?php\n");

        if (! in_array("\u{0627}\u{0653}\u{0656}", (array) scandir($base . '/d'), true)) {
            $this->markTestSkipped('needs HFS+');
        }

        $a = new ConcreteFileAnalyzer();
        $a->setBasePath($base);
        $a->setPaths(['d']);
        $a->setExcludePatterns(['d/' . $name . '/*']);
        $this->assertSame([], $a->getPhpFilesPublic());
        $a->setExcludePatterns([]);
        $a->setPaths(['d/' . $name, 'd']);
        $this->assertSame([$base . "/d/\u{0627}\u{0653}\u{0656}/X.php"], $a->getPhpFilesPublic());
    }

    public function testMarksHfsPlusLeavesInPlaceMeetTheirStoredFormInOneRoot(): void
    {
        // 'é' + a mark HFS+ does not order (U+0353 and U+1DC2, assigned
        // after 3.2; U+1D165, above the BMP): stored 'e' U+0301 + the mark
        // where NFD puts the mark first.
        $base = $this->testDir . '/hfs';

        foreach (["\u{0353}", "\u{1DC2}", "\u{1D165}"] as $i => $mark) {
            $created = "\u{00E9}" . $mark;
            mkdir($base . '/d' . $i . '/' . $created, 0777, true);
            file_put_contents($base . '/d' . $i . '/' . $created . '/X.php', "<?php\n");

            if (! in_array("e\u{0301}" . $mark, (array) scandir($base . '/d' . $i), true)) {
                $this->markTestSkipped('needs HFS+');
            }

            $a = new ConcreteFileAnalyzer();
            $a->setBasePath($base);
            $a->setPaths(['d' . $i . '/' . $created, 'd' . $i . "/e\u{0301}" . $mark]);
            $this->assertSame([$base . '/d' . $i . "/e\u{0301}" . $mark . '/X.php'], $a->getPhpFilesPublic(), bin2hex($mark));

            $a->setPaths(['d' . $i]);
            $a->setExcludePatterns(['d' . $i . '/' . $created . '/*']);
            $this->assertSame([], $a->getPhpFilesPublic(), bin2hex($mark));
        }
    }

    public function testAnIgnorableHfsPlusFoldsIsRespelledAsOnMaster(): void
    {
        $base = $this->testDir . '/hfs';
        $disk = "\u{0645}\u{06CC}\u{200C}\u{062E}";
        $typed = "\u{0645}\u{06CC}\u{062E}";
        mkdir("$base/d/$disk", 0777, true);
        file_put_contents("$base/d/$disk/X.php", "<?php\n");

        if (! is_dir("$base/d/$typed")) {
            $this->markTestSkipped('needs case-insensitive HFS+');
        }

        $a = new ConcreteFileAnalyzer();
        $a->setBasePath($base);
        $a->setPaths(['d']);
        $a->setExcludePatterns(["d/$typed/*"]);
        $this->assertSame([], $a->getPhpFilesPublic());
        $a->setExcludePatterns([]);
        $a->setPaths(["d/$typed", "d/$disk"]);
        $this->assertCount(1, $a->getPhpFilesPublic());
    }

    public function testADigitNameWithAnIgnorableMeetsItsStoredForm(): void
    {
        // Case-insensitive HFS+ reaches '1 U+200C 2' as '12' and back. Both
        // entries were respelled from the listing; an ASCII exclude was kept
        // as typed after its case probe (#113) until #157, so 'd/12/*'
        // missed the on-disk name. Its zero-width probe now respells it.
        $base = $this->testDir . '/hfs';
        $disk = "1\u{200C}2";
        mkdir("$base/d/$disk", 0777, true);
        file_put_contents("$base/d/$disk/X.php", "<?php\n");

        if (! is_dir("$base/d/12")) {
            $this->markTestSkipped('needs case-insensitive HFS+');
        }

        $a = new ConcreteFileAnalyzer();
        $a->setBasePath($base);

        foreach ([['d/12', "d/$disk"], ["d/$disk", 'd/12']] as $paths) {
            $a->setPaths($paths);
            $this->assertSame(["$base/d/$disk/X.php"], $a->getPhpFilesPublic(), $paths[0]);
        }

        $a->setPaths(["d/$disk"]);
        $a->setExcludePatterns(['d/12/*']);
        $this->assertSame([], $a->getPhpFilesPublic());

        $a->setPaths(['d/12']);
        $a->setExcludePatterns(["d/$disk/*"]);
        $this->assertSame([], $a->getPhpFilesPublic());
    }

    public function testAnAsciiExcludeWithNoLetterMeetsAnIgnorableOnDisk(): void
    {
        // Case-insensitive HFS+ reaches '1 U+200C 2' as '12': an exclude
        // segment with no letter and no non-ASCII byte is probed with
        // ZERO WIDTH NON-JOINER too, so it applies under 'src' (#157).
        $base = $this->testDir . '/hfs';
        $disk = "1\u{200C}2";
        mkdir("$base/src/$disk", 0777, true);
        file_put_contents("$base/src/$disk/F.php", "<?php\n");

        if (! is_dir("$base/src/12")) {
            $this->markTestSkipped('needs case-insensitive HFS+');
        }

        $a = new ConcreteFileAnalyzer();
        $a->setBasePath($base);
        $a->setPaths(['src']);
        $a->setExcludePatterns(['src/12/*']);
        $this->assertSame([], $a->getPhpFilesPublic());
    }

    public function testAProbeSpellingTooLongToLookUpListsItsDirectory(): void
    {
        // ZERO WIDTH NON-JOINER makes '<254 x 1>' 257 bytes, more than any
        // of APFS, HFS+ or ext4 can look up: lstat() fails whether or not
        // the volume would fold it, so the directory is listed to tell
        // (#155). A probe that fits and reaches nothing still answers no.
        $project = $this->testDir . '/long-probe';
        mkdir($project . '/' . str_repeat('1', 254), 0777, true);
        mkdir($project . '/' . str_repeat('1', 252));
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'mayBeSpelledOtherwise');
        $analyzer = new ConcreteFileAnalyzer();
        $identity = static function (string $path): string {
            $stat = lstat($path);
            self::assertNotFalse($stat);

            return $stat['dev'] . ':' . $stat['ino'];
        };

        $long = str_repeat('1', 254);
        $this->assertTrue($method->invoke($analyzer, $project, $long, $identity($project . '/' . $long)));

        $this->skipWhereZeroWidthCodePointsFold();
        $short = str_repeat('1', 252);
        $this->assertFalse($method->invoke($analyzer, $project, $short, $identity($project . '/' . $short)));
    }

    public function testANameWhoseNormalFormIsTooLongToProbeIsStillRespelled(): void
    {
        // 254 characters on disk, half its Hangul syllables decomposed:
        // typed in NFC (227 characters) its NFD probe has 454, which APFS
        // cannot look up. The directory is listed, so the exclude applies
        // and the two spellings walk one root (#155); as for a short name.
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $base = $this->testDir . '/long';

        foreach ([200 => 27, 20 => 3] as $syllables => $pairs) {
            $disk = str_repeat("\u{AC00}", $syllables) . str_repeat("\u{1100}\u{1161}", $pairs);
            $typed = (string) \Normalizer::normalize($disk);
            $src = "$base/$syllables/src";

            if (! @mkdir("$src/$disk", 0777, true)) {
                $this->markTestSkipped('needs a volume that stores the 254-character name as typed (APFS; HFS+ decomposes it past its limit)');
            }

            file_put_contents("$src/$disk/F.php", "<?php\n");
            file_put_contents("$src/G.php", "<?php\n");

            if (! is_dir("$src/$typed")) {
                $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
            }

            $a = new ConcreteFileAnalyzer();
            $a->setBasePath("$base/$syllables");
            $a->setPaths(['src']);
            $a->setExcludePatterns(["src/$typed/*"]);
            $this->assertSame(["$src/G.php"], $a->getPhpFilesPublic(), (string) $syllables);

            $a->setExcludePatterns([]);
            $a->setPaths(["src/$typed", "src/$disk"]);
            $this->assertSame(["$src/$disk/F.php"], $a->getPhpFilesPublic(), (string) $syllables);
        }
    }

    public function testANameOneIgnorableAwayAtTheLengthLimitIsStillRespelled(): void
    {
        // Case-insensitive HFS+ reaches '<254 x 1> U+200C' as
        // '<254 x 1> U+200D'; the latter's ZERO WIDTH NON-JOINER probe has
        // 256 units, too long to look up, so the directory is listed (#155).
        $base = $this->testDir . '/hfs';
        $disk = str_repeat('1', 254) . "\u{200C}";
        $typed = str_repeat('1', 254) . "\u{200D}";

        if (! @mkdir("$base/src/$disk", 0777, true)) {
            $this->markTestSkipped('needs a volume that takes 255-character names (APFS, HFS+)');
        }

        file_put_contents("$base/src/$disk/F.php", "<?php\n");
        file_put_contents("$base/src/G.php", "<?php\n");

        if (! is_dir("$base/src/$typed")) {
            $this->markTestSkipped('needs case-insensitive HFS+');
        }

        $a = new ConcreteFileAnalyzer();
        $a->setBasePath($base);
        $a->setPaths(['src']);
        $a->setExcludePatterns(["src/$typed/*"]);
        $this->assertSame(["$base/src/G.php"], $a->getPhpFilesPublic());

        $a->setExcludePatterns([]);
        $a->setPaths(["src/$typed", "src/$disk"]);
        $this->assertSame(["$base/src/$disk/F.php"], $a->getPhpFilesPublic());
    }

    public function testTheHfsFormKeepsWhatHfsPlusKeeps(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'hfsForm');

        $this->assertSame("\u{F900}\u{1100}\u{1161}", $method->invoke(null, "\u{F900}\u{AC00}"));
        $this->assertSame("\u{212A};`", $method->invoke(null, "\u{212A}\u{037E}\u{1FEF}"));
        // Marks are ordered across a kept one, as HFS+ orders them.
        $this->assertSame("a\u{0323}\u{20D7}", $method->invoke(null, "a\u{20D7}\u{0323}"));
        $this->assertSame("e\u{0301}\u{1D15E}", $method->invoke(null, "\u{00E9}\u{1D15E}"));
        $this->assertSame('0', $method->invoke(null, '0'));
    }

    public function testWhatHfsFormKeepsIsWhatHfsPlusKeeps(): void
    {
        // hfsForm() keeps what HFS+'s Unicode 3.2 table does not know (above
        // the BMP, assigned later) and the blocks its specification
        // excludes. Every such code point NFD would change must be a
        // starter, for hfsForm() to cut there; and the BMP marks 3.2 knew
        // must keep the combining classes hfsForm() was checked with on
        // HFS+ images (297 marks; classes are stable since Unicode 4.1).
        if (! class_exists(\IntlChar::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $blocks = (new \ReflectionClassConstant(AbstractFileAnalyzer::class, 'HFS_KEPT_BLOCKS'))->getValue();
        $this->assertIsArray($blocks);
        $ranges = [];

        foreach ($blocks as $block) {
            $this->assertIsArray($block);
            [$first, $last] = array_values($block);
            $this->assertIsInt($first);
            $this->assertIsInt($last);
            $ranges[] = [$first, $last];
        }

        $wrong = [];
        $marks = [];

        for ($code = 0; $code <= 0x10FFFF; $code++) {
            $char = mb_chr($code, 'UTF-8');

            if ($char === false) {
                continue;
            }

            $age = \IntlChar::charAge($code);
            $later = $code >= 0x10000 || (is_array($age) && version_compare(implode('.', array_map(static fn (mixed $part): int => is_numeric($part) ? (int) $part : 0, $age)), '3.2.0.0', '>'));
            $kept = $later;

            foreach ($ranges as [$first, $last]) {
                $kept = $kept || ($code >= $first && $code <= $last);
            }

            $class = \IntlChar::getCombiningClass($code);

            if ($kept && $class !== 0 && \Normalizer::normalize($char, \Normalizer::FORM_D) !== $char) {
                $wrong[] = sprintf('U+%04X', $code);
            }

            if (! $later && $class !== 0) {
                $marks[] = sprintf('%X:%d', $code, $class);
            }
        }

        $this->assertSame([], $wrong);
        $this->assertCount(297, $marks);
        $this->assertSame('faf19b2e45367727e36934c2a623b65fba61b5be', sha1(implode(',', $marks)));
    }

    public function testACanonicallyEquivalentSpellingIsProbedNotListedWhereNothingFolds(): void
    {
        // Where the volume keeps the spellings apart (ext4), the typed name
        // is its own: the alternative names nothing and nothing is listed.
        $this->requireCaseSensitiveFilesystem();
        $project = $this->unreadableProject();
        mkdir($project . "/caf\u{00e9}");

        if (is_dir($project . "/cafe\u{0301}")) {
            $this->markTestSkipped('needs a filesystem that keeps normal forms apart (ext4)');
        }

        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $onDiskSpelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');
        $analyzer = new ConcreteFileAnalyzer();

        foreach (["\u{8C48}", ';', 'K1', "\u{03A9}", "x\u{0323}\u{0302}"] as $i => $name) {
            mkdir($project . '/' . $i . '/' . $name, 0777, true);
            $this->assertSame($project . '/' . $i . '/' . $name, $onDiskSpelling->invoke($analyzer, $project, $project . '/' . $i . '/' . $name, false), $name);
        }

        $this->assertSame([], $listings->getValue($analyzer));
    }

    public function testTheCanonicalAlternativeDiffersOnlyWhereOneExists(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'canonicalAlternative');

        $this->assertSame("\u{F900}1", $method->invoke(null, "\u{8C48}1"));
        $this->assertSame("\u{212A}1", $method->invoke(null, 'K1'));
        $this->assertSame("\u{2126}", $method->invoke(null, "\u{03A9}"));
        $this->assertSame("x\u{0302}\u{0323}", $method->invoke(null, "x\u{0323}\u{0302}"));
        // U+0301 is itself what U+0341 normalises to: replaced before any swap.
        $this->assertSame("x\u{0323}\u{0341}", $method->invoke(null, "x\u{0323}\u{0301}"));
        // No piece a singleton normalises to, no marks that can swap.
        $this->assertSame("\u{20ac}4", $method->invoke(null, "\u{20ac}4"));
        $this->assertSame("x\u{0302}\u{0302}", $method->invoke(null, "x\u{0302}\u{0302}"));
        $this->assertSame("\u{03c9}1", $method->invoke(null, "\u{03c9}1"));
    }

    public function testTheCanonicalSourceBlocksHoldEveryCodePointNfcChanges(): void
    {
        // Every code point whose NFC is not itself, scanned in full, so a
        // Unicode update that adds one outside the blocks fails here rather
        // than leaving a spelling unprobed. The ASCII ones are the constant
        // the no-intl path uses.
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $blocks = (new \ReflectionClassConstant(AbstractFileAnalyzer::class, 'CANONICAL_SOURCE_BLOCKS'))->getValue();
        $this->assertIsArray($blocks);
        $ranges = [];

        foreach ($blocks as $block) {
            $this->assertIsArray($block);
            [$first, $last] = array_values($block);
            $this->assertIsInt($first);
            $this->assertIsInt($last);
            $ranges[] = [$first, $last];
        }

        $outside = [];

        for ($code = 0; $code <= 0x10FFFF; $code++) {
            if ($code >= 0xD800 && $code <= 0xDFFF) {
                continue;
            }

            $char = (string) mb_chr($code, 'UTF-8');

            if (\Normalizer::normalize($char) === $char) {
                continue;
            }

            $inside = false;

            foreach ($ranges as [$first, $last]) {
                $inside = $inside || ($code >= $first && $code <= $last);
            }

            if (! $inside) {
                $outside[] = sprintf('U+%04X', $code);
            }
        }

        $this->assertSame([], $outside);

        $sources = (new \ReflectionMethod(AbstractFileAnalyzer::class, 'canonicalSources'))->invoke(null);
        $this->assertIsArray($sources);
        $ascii = array_filter($sources, static fn (string $form): bool => preg_match('/[\x80-\xff]/', $form) !== 1, ARRAY_FILTER_USE_KEY);
        ksort($ascii);
        $expected = (new \ReflectionClassConstant(AbstractFileAnalyzer::class, 'ASCII_SINGLETONS'))->getValue();
        $this->assertIsArray($expected);
        ksort($expected);
        $this->assertSame($expected, $ascii);

        // Every key a name in both normal forms can hold has a character
        // the precheck lists, so skipping the table never skips a key.
        $pattern = (new \ReflectionClassConstant(AbstractFileAnalyzer::class, 'CANONICAL_TARGET_CHARS'))->getValue();
        $this->assertIsString($pattern);
        $unlisted = array_filter(
            array_keys($sources),
            static fn (string $form): bool => \Normalizer::normalize($form, \Normalizer::FORM_D) === $form && preg_match($pattern, $form) !== 1
        );
        $this->assertSame([], array_values($unlisted));

        // And nothing more (#156): outside the CJK ideograph ranges the
        // class keeps broad on purpose, a code point matches it exactly when
        // such a key starts with it, so 'U+2013' (EN DASH) or a CJK
        // punctuation mark no longer builds the table for nothing. One
        // preg_match_all() over every code point, not a call per code point.
        $broad = [[0x3400, 0x9FFF], [0x20000, 0x2FFFF]];
        $starts = [];

        foreach (array_keys($sources) as $form) {
            if (\Normalizer::normalize($form, \Normalizer::FORM_D) === $form) {
                $starts[] = (int) mb_ord($form, 'UTF-8');
            }
        }

        $outsideBroad = static function (int $code) use ($broad): bool {
            foreach ($broad as [$first, $last]) {
                if ($code >= $first && $code <= $last) {
                    return false;
                }
            }

            return true;
        };

        $all = '';

        for ($code = 0; $code <= 0x10FFFF; $code++) {
            if (($code < 0xD800 || $code > 0xDFFF) && $outsideBroad($code)) {
                $all .= (string) mb_chr($code, 'UTF-8');
            }
        }

        preg_match_all($pattern, $all, $matches);
        $matched = array_map(static fn (string $char): int => (int) mb_ord($char, 'UTF-8'), $matches[0]);
        $expected = array_values(array_unique(array_filter($starts, $outsideBroad)));
        sort($expected);
        // As runs ('0300-0301 0308'), so a failure reads at a glance.
        $runs = static function (array $codes): string {
            $text = '';

            foreach ($codes as $i => $code) {
                $starts = ($codes[$i - 1] ?? null) !== $code - 1;
                $ends = ($codes[$i + 1] ?? null) !== $code + 1;
                $text .= ($starts ? sprintf(' %04X', $code) : '') . (! $starts && $ends ? sprintf('-%04X', $code) : '');
            }

            return ltrim($text);
        };
        $this->assertSame($runs($expected), $runs($matched));
    }

    public function testANameWithNoKeyOfTheCanonicalTableNeverBuildsIt(): void
    {
        // EN DASH, EURO SIGN, HORIZONTAL ELLIPSIS and RIGHT SINGLE QUOTATION
        // MARK lie in U+2000-2AFF, which the precheck took whole, though the
        // table has only U+2002, U+2003 and U+2ADD there: each built the
        // 1,020-key table once per process for nothing (#156).
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'canonicalAlternative');
        $table = new \ReflectionProperty(AbstractFileAnalyzer::class, 'canonicalSources');

        foreach (["2024\u{2013}25", "\u{20AC}", "\u{2026}", "it\u{2019}s", "\u{3001}x"] as $name) {
            $table->setValue(null, null);
            $this->assertSame($name, $method->invoke(null, $name));
            $this->assertTrue($table->getValue() === null, sprintf('table built for %s', bin2hex($name)));
        }

        // A name holding a key still builds it and gets its alternative:
        // KELVIN SIGN for 'K', EN QUAD for EN SPACE (U+2000 normalises to
        // U+2002), each name already in both normal forms.
        foreach (['K1' => "\u{212A}1", "a\u{2002}b" => "a\u{2000}b"] as $name => $alternative) {
            $this->assertSame($name, \Normalizer::normalize($name));
            $this->assertSame($name, \Normalizer::normalize($name, \Normalizer::FORM_D));
            $table->setValue(null, null);
            $this->assertSame($alternative, $method->invoke(null, $name));
            $this->assertIsArray($table->getValue());
        }
    }

    // =========================================================================
    // A miscased literal after a wildcard - ShieldCI/analyzers-core#133
    //
    // Only the literal prefix of an exclude, before its first '*' or '?',
    // was respelled to the on-disk names (#113); the rest was matched byte
    // for byte, so on a case-insensitive volume '*/HTTP/*' still yielded
    // app/Http/H.php while 'app/HTTP/*' excluded it.
    // =========================================================================

    /**
     * @return array<string, array{string}>
     */
    public static function wildcardCasePatterns(): array
    {
        return [
            'upper case after a star' => ['*/HTTP/*'],
            'lower case after a star' => ['*/http/*'],
            'the file name after a star' => ['app/*/H.PHP'],
            'a directory and file after a star' => ['*/HTTP/H.php'],
            'after a question mark' => ['?pp/HTTP/*'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wildcardCaseControls(): array
    {
        return [
            'cased as on disk' => ['*/Http/*'],
            'a miscased prefix' => ['APP/HTTP/*'],
            'a miscased segment in the prefix' => ['app/HTTP/*'],
        ];
    }

    #[DataProvider('wildcardCasePatterns')]
    #[DataProvider('wildcardCaseControls')]
    public function testAMiscasedLiteralAfterAWildcardApplies(string $pattern): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $analyzer = $this->wildcardCaseAnalyzer();
        $analyzer->setExcludePatterns([$pattern]);

        $this->assertSame(['app/M.php'], $this->wildcardCaseFiles($analyzer));
    }

    #[DataProvider('wildcardCasePatterns')]
    #[DataProvider('wildcardCaseControls')]
    public function testAMiscasedLiteralAfterAWildcardAppliesWithNoWalk(string $pattern): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();
        $analyzer = $this->wildcardCaseAnalyzer();
        $analyzer->setExcludePatterns([$pattern]);

        $this->assertSame([$base . '/app/M.php'], $analyzer->keptJavaScript([$base . '/app/Http/H.php', $base . '/app/M.php']));

        // And after a walk, for a consumer that filters what it collected.
        $analyzer->getPhpFilesPublic();
        $this->assertSame([$base . '/app/M.php'], $analyzer->keptJavaScript([$base . '/app/Http/H.php', $base . '/app/M.php']));
    }

    public function testAMiscasedLiteralAfterAWildcardAppliesToATypedSpelling(): void
    {
        // The entry typed 'APP' is respelled to 'app' (#104), and its typed
        // spelling '<base>/APP/Http/H.php' is matched too.
        $this->requireCaseInsensitiveFilesystem();
        $analyzer = $this->wildcardCaseAnalyzer(['APP']);
        $analyzer->setExcludePatterns(['APP/*/H.PHP']);

        $this->assertSame(['app/M.php'], $this->wildcardCaseFiles($analyzer));
    }

    public function testEveryReadingOfAnExcludeFoldsAfterItsWildcard(): void
    {
        // The project-relative reading (#131), the respelled one (#113) and
        // the one through another spelling of the base (#132).
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();
        $link = $this->testDir . '/proj133link';

        if (! function_exists('symlink') || ! @symlink($base, $link)) {
            $this->markTestSkipped('symlink() is not available here');
        }

        // The base is miscased below the test directory only: above it the
        // volume need not fold (a casefold directory on ext4 sits on a
        // case-sensitive root).
        $miscasedBase = $this->testDir . strtoupper(substr($base, strlen($this->testDir)));

        foreach (['/app/*/H.PHP', 'APP/*/H.PHP', $base . '/app/*/H.PHP', $base . '/*/HTTP/*', $link . '/*/HTTP/*', $miscasedBase . '/APP/*/H.PHP'] as $pattern) {
            $analyzer = $this->wildcardCaseAnalyzer();
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/M.php'], $this->wildcardCaseFiles($analyzer), $pattern);
            $this->assertSame([$base . '/app/M.php'], $this->wildcardCaseAnalyzer()->setExcludePatterns([$pattern])->keptJavaScript([$base . '/app/Http/H.php', $base . '/app/M.php']), $pattern);
        }
    }

    public function testAMiscasedLiteralAfterAWildcardAppliesUnderARelativeBase(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();
        $cwd = getcwd();
        $this->assertIsString($cwd);
        chdir($this->testDir);

        try {
            $analyzer = new JavaScriptFileAnalyzer();
            $analyzer->setBasePath('proj133');
            $analyzer->setPaths(['app']);
            $analyzer->setExcludePatterns(['*/HTTP/*']);
            $this->assertSame(['proj133/app/M.php'], $analyzer->getPhpFilesPublic());

            chdir($base);
            $analyzer->setBasePath('.');
            $this->assertSame(['./app/M.php'], $analyzer->getPhpFilesPublic());
        } finally {
            chdir($cwd);
        }
    }

    public function testAMiscasedLiteralAfterAWildcardAppliesBelowAnUnlistableDirectory(): void
    {
        // app/ can be searched but not listed: the names are still told
        // apart by what lstat() reaches.
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();
        $this->lock($base . '/app', 0111);
        $analyzer = $this->wildcardCaseAnalyzer(['app/Http', 'app/M.php']);
        $analyzer->setExcludePatterns(['*/HTTP/*']);

        $this->assertSame(['app/M.php'], $this->wildcardCaseFiles($analyzer));
    }

    public function testAMiscasedLiteralAfterAWildcardThatNamesNothingOnDiskDoesNotApply(): void
    {
        // The string folds, but no file answers to either spelling, so the
        // volume cannot say they are one name.
        $base = $this->wildcardCaseProject();
        $gone = $base . '/app/Gone/G.php';

        $this->assertSame([$gone], $this->wildcardCaseAnalyzer()->setExcludePatterns(['*/GONE/*'])->keptJavaScript([$gone]));
        $this->assertSame([], $this->wildcardCaseAnalyzer()->setExcludePatterns(['*/Gone/*'])->keptJavaScript([$gone]));
    }

    public function testAMiscasedLiteralAfterAWildcardInTheBaseOrOutsideItDoesNotApply(): void
    {
        // Only names below the base are probed: the base's own segments, and
        // a path elsewhere, are matched as written. Every answer here holds
        // on a case-sensitive volume too, so it runs everywhere.
        $base = $this->wildcardCaseProject();
        $files = [$base . '/app/Http/H.php', $base . '/app/M.php'];
        mkdir($this->testDir . '/elsewhere/Http', 0777, true);
        $elsewhere = $this->testDir . '/elsewhere/Http/X.php';
        file_put_contents($elsewhere, "<?php\n");

        $this->assertSame($files, $this->wildcardCaseAnalyzer()->setExcludePatterns(['*/PROJ133/app/*'])->keptJavaScript($files));
        $this->assertSame([], $this->wildcardCaseAnalyzer()->setExcludePatterns(['*/proj133/app/*'])->keptJavaScript($files));
        $this->assertSame([$elsewhere], $this->wildcardCaseAnalyzer()->setExcludePatterns(['*/HTTP/*'])->keptJavaScript([$elsewhere]));
        $this->assertSame([], $this->wildcardCaseAnalyzer()->setExcludePatterns(['*/Http/*'])->keptJavaScript([$elsewhere]));
    }

    public function testANonAsciiOnlyCaseDifferenceAfterAWildcardAppliesWhereTheVolumeFoldsIt(): void
    {
        // 'É' is 'é' where the volume folds it, as the walk and a literal
        // exclude take it (#281; only ASCII case before), given ext-intl and
        // mbstring to tell them alike; the ASCII-only 'CAFé' applies there
        // in any case.
        $base = $this->wildcardCaseProject();
        mkdir($base . "/app/caf\u{00e9}");
        file_put_contents($base . "/app/caf\u{00e9}/C.php", "<?php\n");
        // As the volume stores it: NFD on HFS+ (#213).
        $all = ['app/Http/H.php', 'app/M.php', 'app/' . $this->onDiskName($base . '/app', "caf\u{00e9}") . '/C.php'];

        $unicode = $this->isCaseInsensitiveFilesystem() && class_exists(\Normalizer::class) && function_exists('mb_convert_case');

        $analyzer = $this->wildcardCaseAnalyzer();
        $analyzer->setExcludePatterns(["*/caf\u{00c9}/*"]);
        $this->assertSame($unicode ? ['app/Http/H.php', 'app/M.php'] : $all, $this->wildcardCaseFiles($analyzer));

        $analyzer->setExcludePatterns(["*/CAF\u{00e9}/*"]);
        $this->assertSame($this->isCaseInsensitiveFilesystem() ? ['app/Http/H.php', 'app/M.php'] : $all, $this->wildcardCaseFiles($analyzer));
    }

    public function testAHardLinkedFileIsFoldedOnlyWhereItsDirectoryListsTheName(): void
    {
        // H.php has a second name, so one identity is not one name: its
        // directory's listing decides.
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();

        if (! @link($base . '/app/Http/H.php', $base . '/app/Http/twin.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $analyzer = $this->wildcardCaseAnalyzer();
        $analyzer->setExcludePatterns(['app/*/h.php']);

        $this->assertSame(['app/Http/twin.php', 'app/M.php'], $this->wildcardCaseFiles($analyzer));
    }

    public function testAMiscasedLiteralAfterAWildcardNamesNothingOnACaseSensitiveFilesystem(): void
    {
        $this->requireCaseSensitiveFilesystem();
        $base = $this->wildcardCaseProject();

        foreach (array_column(self::wildcardCasePatterns(), 0) as $pattern) {
            $analyzer = $this->wildcardCaseAnalyzer();
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame(['app/Http/H.php', 'app/M.php'], $this->wildcardCaseFiles($analyzer), $pattern);
            $this->assertSame(
                [$base . '/app/Http/H.php', $base . '/app/M.php'],
                $this->wildcardCaseAnalyzer()->setExcludePatterns([$pattern])->keptJavaScript([$base . '/app/Http/H.php', $base . '/app/M.php']),
                $pattern
            );
        }
    }

    public function testAWildcardExcludeFoldsOnlyToTheNameItReachesOnACaseSensitiveFilesystem(): void
    {
        // 'Http' and 'HTTP' are two directories, and M.php's hard link
        // 'm.php' is another name for the same file.
        $this->requireCaseSensitiveFilesystem();
        $base = $this->wildcardCaseProject();
        mkdir($base . '/app/HTTP');
        file_put_contents($base . '/app/HTTP/X.php', "<?php\n");

        $analyzer = $this->wildcardCaseAnalyzer();
        $analyzer->setExcludePatterns(['*/HTTP/*']);
        $this->assertSame(['app/Http/H.php', 'app/M.php'], $this->wildcardCaseFiles($analyzer));

        if (! @link($base . '/app/M.php', $base . '/app/m.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $analyzer->setExcludePatterns(['*/m.php']);
        $this->assertSame(['app/HTTP/X.php', 'app/Http/H.php', 'app/M.php'], $this->wildcardCaseFiles($analyzer));
    }

    public function testAWildcardExcludeWithNoWholeLetteredSegmentAfterItsWildcardCostsNothingPerFile(): void
    {
        $folded = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedExcludePatterns');
        $names = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedNames');
        $analyzer = $this->wildcardCaseAnalyzer();
        $analyzer->setExcludePatterns(['vendor/*', 'tests/*', 'app/*/', '*/12/*', 'routes/web.php', '/vendor/*', '*Test.php', '*.PHP', 'app/Http/*.PHP', '*/HTT*/*', '*.blade.php']);

        $this->assertSame(['app/Http/H.php', 'app/M.php'], $this->wildcardCaseFiles($analyzer));
        $this->assertSame([], $folded->getValue($analyzer));
        $this->assertSame([], $names->getValue($analyzer));

        // A pattern that matches as written probes nothing either.
        $analyzer->setExcludePatterns(['*/Http/*']);
        $this->assertSame(['app/M.php'], $this->wildcardCaseFiles($analyzer));
        $this->assertCount(1, $folded->getValue($analyzer));
        $this->assertSame([], $names->getValue($analyzer));
    }

    public function testAFoldedNameIsProbedOncePerConfiguration(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();
        file_put_contents($base . '/app/Http/H2.php', "<?php\n");
        $folded = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedExcludePatterns');
        $names = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedNames');

        foreach (['setExcludePatterns' => ['*/HTTP/*'], 'setPaths' => ['app'], 'setBasePath' => $base] as $setter => $value) {
            $analyzer = $this->wildcardCaseAnalyzer();
            $analyzer->setExcludePatterns(['*/HTTP/*']);

            $this->assertSame(['app/M.php'], $this->wildcardCaseFiles($analyzer), $setter);
            $this->assertSame([$base . '/app/' => ['HTTP/Http' => true]], $names->getValue($analyzer), $setter);

            $analyzer->{$setter}($value);
            $this->assertSame([], $names->getValue($analyzer), $setter);
            $this->assertSame([], $folded->getValue($analyzer), $setter);
        }
    }

    public function testAFoldNeverReachesIntoASegmentHoldingAWildcard(): void
    {
        // '*Test.php' folded inside its segment read 'Latest.php' as 'La'
        // and 'test.php', which APFS confirms is one file, and '*.PHP'
        // covered every PHP file on macOS and none on Linux. A segment
        // holding a wildcard is matched case-sensitively, as in a shell.
        $base = $this->testDir . '/proj133m1';

        foreach (['app/Models/Contest.php', 'app/Latest.php', 'app/xHttp/X.php', 'tests/Unit/UserTest.php'] as $file) {
            @mkdir(dirname($base . '/' . $file), 0777, true);
            file_put_contents($base . '/' . $file, "<?php\n");
        }

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base)->setPaths(['app', 'tests'])->setExcludePatterns(['*Test.php']);
        $this->assertSame([$base . '/app/Latest.php', $base . '/app/Models/Contest.php', $base . '/app/xHttp/X.php'], $this->sortedPhpFiles($analyzer));

        $analyzer->setExcludePatterns(['*.PHP', '*/http/*']);
        $this->assertSame(
            [$base . '/app/Latest.php', $base . '/app/Models/Contest.php', $base . '/app/xHttp/X.php', $base . '/tests/Unit/UserTest.php'],
            $this->sortedPhpFiles($analyzer)
        );

        // Only whole segments are folded, each bounded by '/' or an end.
        $foldedPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldedPattern');
        $this->assertNull($foldedPattern->invoke(null, '*Test.php'));
        $this->assertNull($foldedPattern->invoke(null, 'app/Http/*.PHP'));
        $this->assertSame(['#^()(?>.*?/()(?i:http)/()).*$#', null, [['#^.*$#D', null, null, 0], ['#^http$#D', 'http', null, 1], ['#^.*$#', null, null, 0]]], $foldedPattern->invoke(null, '*/http/*'));
        $this->assertSame(['#^()app/().*/()(?i:H\.PHP)$#', null, [['#^app$#D', null, null, 1], ['#^.*$#D', null, null, 0], ['#^H\.PHP$#', 'H.PHP', null, 1]]], $foldedPattern->invoke(null, 'app/*/H.PHP'));
        $this->assertSame(['#^().pp/()(?i:HTTP)/().*$#', null, [['#^.pp$#D', null, null, 2], ['#^HTTP$#D', 'HTTP', null, 1], ['#^.*$#', null, null, 0]]], $foldedPattern->invoke(null, '?pp/HTTP/*'));
        // A segment with a '*' that is not all '*' can span any run.
        $this->assertSame(['#^()(?>.*?/()(?i:HTTP)/()).*\.php$#', null, [['#^.*$#D', null, null, 0], ['#^HTTP$#D', 'HTTP', null, 1], ['#^.*\.php$#', null, null, null]]], $foldedPattern->invoke(null, '*/HTTP/*.php'));
    }

    public function testAHardLinkedNearMissListsItsDirectoryOncePerConfiguration(): void
    {
        // A file with a second name is confirmed from its directory's
        // listing, which is kept for the configuration: re-listed per file,
        // 2000 hard-linked near misses in one directory took 100 s.
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();

        foreach (['A', 'B'] as $name) {
            file_put_contents($base . '/app/' . $name . '.php', "<?php\n");

            if (! @link($base . '/app/' . $name . '.php', $base . '/app/' . $name . 'link.php')) {
                $this->markTestSkipped('link() is not available here');
            }
        }

        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldListings');
        $names = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedNames');
        $analyzer = $this->wildcardCaseAnalyzer();
        $analyzer->setExcludePatterns(['*/a.php', '*/b.php']);

        $this->assertSame(['app/Alink.php', 'app/Blink.php', 'app/Http/H.php', 'app/M.php'], $this->wildcardCaseFiles($analyzer));
        $kept = $listings->getValue($analyzer);
        $this->assertIsArray($kept);
        $this->assertSame([$base . '/app/'], array_keys($kept));
        $this->assertCount(2, $names->getValue($analyzer)[$base . '/app/']);

        // The kept listing is the one read: one that lacks B.php no longer
        // confirms it.
        $names->setValue($analyzer, []);
        $listings->setValue($analyzer, [$base . '/app/' => ['.', '..', 'A.php', 'Alink.php']]);
        $this->assertSame([$base . '/app/B.php'], $analyzer->keptJavaScript([$base . '/app/A.php', $base . '/app/B.php']));

        $analyzer->setPaths(['app']);
        $this->assertSame([], $listings->getValue($analyzer));
    }

    public function testAHardLinkBelowAnUnlistableDirectoryIsFoldedOnlyWhereItsVolumeFoldsCase(): void
    {
        // Below a directory that cannot be listed, a hard-linked name is
        // folded where the volume holding the directory folds case
        // (foldsCase(), #129), and kept apart where it holds both names.
        $base = $this->testDir . '/proj133r4';
        mkdir($base . '/app', 0777, true);
        file_put_contents($base . '/app/X.php', "<?php\n");
        $insensitive = $this->isCaseInsensitiveFilesystem();
        // On a case-insensitive volume x.php is X.php, so the second name
        // is another one; on a case-sensitive one it is the other case.
        $twin = $insensitive ? 'twin.php' : 'x.php';

        if (! @link($base . '/app/X.php', $base . '/app/' . $twin)) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($base . '/app', 0111);
        $entry = $insensitive ? 'app/X.php' : 'app/x.php';
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base)->setPaths([$entry])->setExcludePatterns([$insensitive ? '*/x.php' : '*/X.php']);

        $this->assertSame($insensitive ? [] : [$base . '/' . $entry], $analyzer->getPhpFilesPublic());

        $sameName = new \ReflectionMethod(AbstractFileAnalyzer::class, 'sameName');
        $this->assertSame($insensitive, $sameName->invoke($analyzer, $base . '/app', 'x.php', 'X.php'));
        $this->assertSame($insensitive, $sameName->invoke($analyzer, $base . '/app', 'X.php', 'x.php'));
    }

    /**
     * <T>/proj133: app/Http/H.php and app/M.php.
     */
    private function wildcardCaseProject(): string
    {
        $base = $this->testDir . '/proj133';

        if (! is_dir($base)) {
            mkdir($base . '/app/Http', 0777, true);
            file_put_contents($base . '/app/Http/H.php', "<?php\n");
            file_put_contents($base . '/app/M.php', "<?php\n");
        }

        return $base;
    }

    /**
     * @param  array<string>  $paths
     */
    private function wildcardCaseAnalyzer(array $paths = ['app']): JavaScriptFileAnalyzer
    {
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($this->wildcardCaseProject());
        $analyzer->setPaths($paths);

        return $analyzer;
    }

    /**
     * The files $analyzer yields, relative to wildcardCaseProject(), sorted.
     *
     * @return list<string>
     */
    private function wildcardCaseFiles(ConcreteFileAnalyzer $analyzer): array
    {
        $prefix = $this->wildcardCaseProject() . '/';
        $files = array_map(static fn (string $file): string => str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : $file, $analyzer->getPhpFilesPublic());
        sort($files);

        return $files;
    }

    // =========================================================================
    // A normalisation-only difference after a wildcard -
    // ShieldCI/analyzers-core#189, and every alignment of a folded segment -
    // ShieldCI/analyzers-core#190
    //
    // After a wildcard only ASCII case was folded (#133), so an exclude typed
    // in one Unicode normal form missed a name stored in the other one,
    // though the volume looks both up as one name; and the fold was asked of
    // the one alignment preg_match() picked, the last occurrence of the
    // segment, never an earlier one.
    // =========================================================================

    public function testANormalisationOnlyDifferenceAfterAWildcardApplies(): void
    {
        $this->requireIntl();
        // An NFD 'café' on disk (APFS keeps the spelling it was given, HFS+
        // stores NFD anyway), the excludes typed NFC. Where the volume looks
        // both spellings up as one name they apply, as 'app/café/*' already
        // did (#113); where it keeps them apart (ext4) they name nothing.
        $base = $this->wildcardCaseProject();
        mkdir($base . "/app/cafe\u{0301}");
        file_put_contents($base . "/app/cafe\u{0301}/C.php", "<?php\n");
        $cafe = 'app/' . $this->onDiskName($base . '/app', "cafe\u{0301}") . '/C.php';
        $folds = is_dir($base . "/app/caf\u{00e9}");
        $all = ['app/Http/H.php', 'app/M.php', $cafe];
        sort($all);
        $patterns = ["*/caf\u{00e9}/*", "?pp/caf\u{00e9}/*", "*/caf\u{00e9}/C.php"];

        if ($this->isCaseInsensitiveFilesystem()) {
            // ASCII case and normalisation in one segment; and ASCII case
            // alone, which an NFD 'CAFE' + U+0301 is of the NFD name, as
            // #133 already folded it.
            $patterns = [...$patterns, "*/CAF\u{00e9}/*", "*/caf\u{00e9}/c.PHP", "*/CAFE\u{0301}/*"];
        }

        foreach ($patterns as $pattern) {
            $analyzer = $this->wildcardCaseAnalyzer();
            $analyzer->setExcludePatterns([$pattern]);
            $this->assertSame($folds ? ['app/Http/H.php', 'app/M.php'] : $all, $this->wildcardCaseFiles($analyzer), $pattern);

            $judged = $this->wildcardCaseAnalyzer()->setExcludePatterns([$pattern])->keptJavaScript([$base . '/' . $cafe]);
            $this->assertSame($folds ? [] : [$base . '/' . $cafe], $judged, $pattern);
        }
    }

    public function testASegmentHoldingAWildcardIsMatchedByteForByteInEitherNormalForm(): void
    {
        $this->requireIntl();
        // Only a whole literal segment folds its normal form (#189): a
        // segment holding a wildcard is matched as written, as before, so
        // a pattern typed in the form the volume does not store keeps the
        // files, and the one typed as stored excludes them.
        $base = $this->testDir . '/proj189';
        mkdir($base . "/\u{00e4}pp/Http", 0777, true);
        file_put_contents($base . "/\u{00e4}pp/Http/C.php", "<?php\n");
        file_put_contents($base . "/\u{00e4}pp/M.php", "<?php\n");
        $app = $this->onDiskName($base, "\u{00e4}pp");
        $form = \Normalizer::isNormalized($app) ? \Normalizer::FORM_C : \Normalizer::FORM_D;
        $kept = [$base . '/' . $app . '/M.php'];
        $all = [$base . '/' . $app . '/Http/C.php', ...$kept];

        foreach (["\u{00e4}?p/Http/*", "*\u{00e4}pp*/Http/*", "*/\u{00e4}p*/Http/*", "*/caf*\u{0301}/*", "*/*\u{11A8}/*"] as $nfc) {
            foreach ([$nfc, (string) \Normalizer::normalize($nfc, \Normalizer::FORM_D)] as $pattern) {
                $asStored = $pattern === \Normalizer::normalize($pattern, $form) && str_contains($pattern, 'Http');
                $analyzer = new JavaScriptFileAnalyzer();
                $analyzer->setBasePath($base)->setPaths([$app])->setExcludePatterns([$pattern]);

                $this->assertSame($asStored ? $kept : $all, $this->sortedPhpFiles($analyzer), bin2hex($pattern));
                $this->assertSame($asStored ? $kept : $all, $analyzer->keptJavaScript($all), bin2hex($pattern));
            }
        }
    }

    public function testANonAsciiCaseDifferenceAppliesAfterAWildcardInEitherNormalFormWhereTheVolumeFoldsIt(): void
    {
        $this->requireIntl();
        // 'É' is 'é' after a wildcard where the volume folds it (#281),
        // typed NFC or NFD, into either stored form. Another letter ('Á'
        // for 'a') is not, and a segment holding a wildcard is matched
        // byte for byte (#271), so neither 'É' nor NFD 'E' + U+0301 next
        // to a '*' names 'é'.
        $base = $this->wildcardCaseProject();
        mkdir($base . "/app/caf\u{00e9}");
        file_put_contents($base . "/app/caf\u{00e9}/C.php", "<?php\n");
        $cafe = $this->onDiskName($base . '/app', "caf\u{00e9}");
        $all = ['app/Http/H.php', 'app/M.php', 'app/' . $cafe . '/C.php'];
        sort($all);
        $folds = $this->isCaseInsensitiveFilesystem() && function_exists('mb_convert_case');

        foreach (["*/CAF\u{00c9}/*", "*/CAFE\u{0301}/*", "*/cafE\u{0301}/*", "*/caf\u{00c9}/C.php", "*/C\u{00c1}F\u{00e9}/*", "app/*E\u{0301}/*", "app/*\u{00c9}/*"] as $pattern) {
            $analyzer = $this->wildcardCaseAnalyzer();
            $analyzer->setExcludePatterns([$pattern]);
            $expected = $folds && in_array($pattern, ["*/CAF\u{00c9}/*", "*/CAFE\u{0301}/*", "*/cafE\u{0301}/*", "*/caf\u{00c9}/C.php"], true) ? ['app/Http/H.php', 'app/M.php'] : $all;

            $this->assertSame($expected, $this->wildcardCaseFiles($analyzer), bin2hex($pattern));
        }
    }

    public function testANormalisationFoldAfterAWildcardIsReadFromThePatternOnlyWithIntl(): void
    {
        // Without ext-intl no normal form can be computed: the pattern folds
        // ASCII case only, as before #189, and one with no lettered literal
        // after its wildcard gets no folded reading at all.
        $foldedPattern = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldedPattern');

        $this->assertNull($foldedPattern->invoke(null, "\u{00e4}?p/1/*", false));
        $this->assertNull($foldedPattern->invoke(null, "*/1\u{00e9}/*", false));
        $this->assertSame(
            ["#^()(?>.*?/()(?i:CAF\u{00e9})/()).*$#", null, [['#^.*$#D', null, null, 0], ["#^CAF\u{00e9}$#D", "CAF\u{00e9}", null, 1], ['#^.*$#', null, null, 0]]],
            $foldedPattern->invoke(null, "*/CAF\u{00e9}/*", false)
        );

        $this->requireIntl();

        // With it, a whole non-ASCII segment after the first wildcard folds
        // its normal form, filtered by any one name in its place; one
        // holding a wildcard does not ('ä?p'), one before the first
        // wildcard is respelled instead (onDiskPattern()), and one that is
        // not UTF-8 has no form.
        $this->assertSame(
            [
                "#^()(?>.*?/()(?i:cafe\u{0301})/()).*$#",
                ['#^()(?>.*?/()[^/' . chr(92) . 'n]*/()).*$#', false, [["cafe\u{0301}", "caf\u{00e9}"]], [], "#^()(?>.*?/()(?i:cafe\u{0301}|caf\u{00e9}|caf(?:\u{00e9}|e\u{0301}|\u{00c9}))/()).*$#"],
                [['#^.*$#D', null, null, 0], ["#^cafe\u{0301}$#D", "cafe\u{0301}", "caf\u{00e9}", 1], ['#^.*$#', null, null, 0]],
            ],
            $foldedPattern->invoke(null, "*/cafe\u{0301}/*", true)
        );
        $this->assertNull($foldedPattern->invoke(null, "a\u{0308}?p/1/*", true));
        $this->assertNull($foldedPattern->invoke(null, "*/caf*\u{0301}/*", true));
        $this->assertSame(
            [
                null,
                ['#^()(?>.*?/()[^/' . chr(92) . 'n]*/()).*$#', false, [["1\u{00e9}", "1e\u{0301}"]], [], "#^()(?>.*?/()(?i:1\u{00e9}|1e\u{0301}|1(?:\u{00e9}|e\u{0301}|\u{00c9}))/()).*$#"],
                [['#^.*$#D', null, null, 0], ["#^1\u{00e9}$#D", "1\u{00e9}", "1\u{00e9}", 1], ['#^.*$#', null, null, 0]],
            ],
            $foldedPattern->invoke(null, "*/1\u{00e9}/*", true)
        );
        // Another folding literal must be held too, ASCII case folded.
        $both = $foldedPattern->invoke(null, "*/Http/1\u{00e9}/*", true);
        $this->assertIsArray($both);
        $this->assertSame([[["1\u{00e9}", "1e\u{0301}"]], [['Http']]], [$both[1][2], $both[1][3]]);
        // KELVIN SIGN is 'K' in NFC: an ASCII path can match it.
        $kelvin = $foldedPattern->invoke(null, "*/\u{212A}/*", true);
        $this->assertIsArray($kelvin);
        $this->assertSame(['#^()(?>.*?/()[^/' . chr(92) . 'n]*/()).*$#', true, [["\u{212A}", 'K']], [], "#^()(?>.*?/()(?i:\u{212A}|K)/()).*$#"], $kelvin[1]);
        $this->assertNull($foldedPattern->invoke(null, "caf\u{00e9}/*", true));
        $this->assertNull($foldedPattern->invoke(null, "*/1\xe9/*", true));
        $this->assertSame(
            ["#^()(?>.*?/()(?i:caf\xe9)/()).*$#", null, [['#^.*$#D', null, null, 0], ["#^caf\xe9$#D", "caf\xe9", null, 1], ['#^.*$#', null, null, 0]]],
            $foldedPattern->invoke(null, "*/caf\xe9/*", true)
        );
    }

    public function testAMiscasedSegmentAfterAWildcardIsTriedAtEveryOccurrence(): void
    {
        // 'HTTP' lines up with 'app/Http', which the volume confirms, and
        // with the missing 'http' below it, which it cannot: the first
        // applies (#190). preg_match() picked the last, so the entry was
        // recorded missing.
        $this->requireCaseInsensitiveFilesystem();
        $base = $this->wildcardCaseProject();
        $gone = $base . '/app/Http/http/Gone.php';

        foreach (['*/HTTP/*', '*/Http/*', '*/HTTP/http/*', '*/*/HTTP/*', '*/APP/*/*', 'app/*/HTTP/*'] as $pattern) {
            $missed = $pattern === 'app/*/HTTP/*';
            $analyzer = $this->wildcardCaseAnalyzer(['app/Http/http/Gone.php']);
            $analyzer->setExcludePatterns([$pattern]);

            $this->assertSame([], $analyzer->getPhpFilesPublic(), $pattern);
            $this->assertSame($missed ? ['app/Http/http/Gone.php'] : [], $analyzer->getMissingPathsPublic(), $pattern);
            $this->assertSame($missed ? [$gone] : [], $this->wildcardCaseAnalyzer()->setExcludePatterns([$pattern])->keptJavaScript([$gone]), $pattern);
        }
    }

    public function testAMiscasedSegmentAfterAWildcardAppliesWhereAnEarlierOccurrenceIsTheName(): void
    {
        // '<base>/app/Http' on a case-insensitive volume, and 'cs' a link
        // into a case-sensitive one holding 'http': 'HTTP' is 'Http' there,
        // never the later 'http' (#190).
        $this->requireCaseInsensitiveFilesystem();
        $mount = $this->caseSensitiveMount();
        $base = $this->wildcardCaseProject();
        $x = $base . '/app/Http/cs/http/X.php';

        try {
            mkdir($mount . '/http');
            file_put_contents($mount . '/http/X.php', "<?php\n");

            if (is_dir($mount . '/HTTP') || ! @symlink($mount, $base . '/app/Http/cs')) {
                $this->markTestSkipped('needs a case-sensitive volume and symlink()');
            }

            foreach (['*/HTTP/*' => [], '*/Http/*' => [], '*/HTTP/X.php' => [$x], 'app/*/HTTP/*' => [$x]] as $pattern => $expected) {
                $analyzer = $this->wildcardCaseAnalyzer(['app/Http/cs']);
                $analyzer->setExcludePatterns([$pattern]);

                $this->assertSame($expected, $analyzer->getPhpFilesPublic(), $pattern);
                $this->assertSame($expected, $this->wildcardCaseAnalyzer()->setExcludePatterns([$pattern])->keptJavaScript([$x]), $pattern);
            }

            // On the case-sensitive volume itself, 'Café' is refused as the
            // NFD 'café' once, and that refusal turns every file below it
            // away before any search: about what a pattern naming nothing
            // costs (#190 review).
            $project = $mount . '/p';
            mkdir($project . "/app/cafe\u{0301}", 0777, true);

            for ($i = 0; $i < 5000; $i++) {
                touch($project . "/app/cafe\u{0301}/F{$i}.php");
            }

            $nothing = $this->walkSeconds($project, ['app'], ['*/zzz/*']);
            $refused = $this->walkSeconds($project, ['app'], ["*/Caf\u{00e9}/*"]);
            $this->assertLessThan(2 * $nothing, $refused, sprintf('nothing %.3fs, refused %.3fs', $nothing, $refused));
        } finally {
            @unlink($base . '/app/Http/cs');
            $this->detachMount($mount);
        }
    }

    public function testEveryAlignmentIsTriedInBoundedTime(): void
    {
        // Each 'x' can line up with any of 60 names as written, and only
        // then is the miscased 'Y.php' found to name nothing on disk: the
        // alignments are memoised, not enumerated, which would be C(60, 6)
        // of them.
        $base = $this->testDir . '/proj190deep';
        mkdir($base);
        $deep = $base . '/' . implode('/', array_fill(0, 60, 'x')) . '/y.php';
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($base)->setExcludePatterns(['*/x/*/x/*/x/*/x/*/x/*/x/*/Y.php']);
        $start = microtime(true);

        $this->assertSame([$deep], $analyzer->keptJavaScript([$deep]));
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    public function testARunOfStarsExcludesWhatOneStarDoes(): void
    {
        // A run of '*' means what one does. Compiled as a run of '.*', it
        // backtracked through every way of sharing a path among them, hit
        // PCRE's backtrack limit from about 10 stars (12 with JIT), and the
        // false preg_match() returned read as no match, so 'vendor' was
        // walked (#249). Under an absolute base and under '.'.
        $dir = $this->testDir . '/proj249';
        mkdir($dir . '/vendor', 0777, true);
        mkdir($dir . '/app');
        file_put_contents($dir . '/vendor/V.php', "<?php\n");
        file_put_contents($dir . '/app/A.php', "<?php\n");
        $stars = str_repeat('*', 40) . '/vendor/*';

        foreach (['*/vendor/*', $stars] as $pattern) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($dir)->setPaths(['app', 'vendor'])->setExcludePatterns([$pattern]);
            $this->assertSame([$dir . '/app/A.php'], $analyzer->getPhpFilesPublic(), $pattern);
        }

        $cwd = getcwd();
        $this->assertIsString($cwd);
        chdir($dir);

        try {
            foreach (['*/vendor/*', $stars] as $pattern) {
                $analyzer = new ConcreteFileAnalyzer();
                $analyzer->setBasePath('.')->setPaths(['.'])->setExcludePatterns([$pattern]);
                $this->assertSame(['./app/A.php'], $analyzer->getPhpFilesPublic(), $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testNoCompiledExcludeHitsTheBacktrackLimit(): void
    {
        // Every glob compiles so that each fixed piece between two '*'
        // binds to its earliest place, once (#249, #273): on a subject far
        // longer than any path, preg_match() answers 1 or 0, never false,
        // which the exclude loops would read as no match.
        $compile = new \ReflectionMethod(AbstractFileAnalyzer::class, 'compileExcludePattern');
        $folded = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldedPattern');
        $deep = '/srv/dd/dd/app/caf' . "\u{00e9}/" . str_repeat('d/', 5000);
        $cases = [
            [str_repeat('*', 500) . '/vendor/*', '/srv/' . str_repeat('x/', 5000) . 'vendor/V.php', 1],
            [str_repeat('*', 500) . '/vendor/*', '/srv/' . str_repeat('x/', 5000) . 'V.php', 0],
            ['*' . str_repeat('a*', 300) . 'b', str_repeat('a', 20000) . 'b', 1],
            ['*' . str_repeat('a*', 300) . 'b', str_repeat('a', 20000), 0],
            ['*' . str_repeat('?*', 300) . 'b', str_repeat('a', 20000) . 'b', 1],
            ["*/*d*/*d*/caf\u{00e9}/*/*.php", $deep . 'F.php', 1],
            ["*/*d*/*d*/caf\u{00e9}/*/*.php", $deep . 'F.js', 0],
            ["*/*/*/*/\u{00e9}/Zd/*d", "/srv/x/app/\u{00e9}/Zd/" . str_repeat('d/', 5000) . 'xd', 1],
            ["*/*/*/*/\u{00e9}/Zd/*d", "/srv/x/app/\u{00e9}/Zd/" . str_repeat('d/', 5000) . 'x.php', 0],
        ];

        foreach ($cases as [$pattern, $subject, $expected]) {
            $this->assertSame($expected, preg_match($compile->invoke(null, $pattern), $subject), $pattern);
        }

        // And the folded readings' regexes, which compile their globs alike.
        foreach ([["*/*d*/*d*/caf\u{00e9}/*/*.php", $deep . 'F.php', 1], ["*/*/*/*/\u{00e9}/Zd/*d", "/srv/x/app/\u{00e9}/Zd/" . str_repeat('d/', 5000) . 'x.php', 0], ['*/*d*/*d*/HTTP/*/*.php', '/srv/dd/dd/app/http/' . str_repeat('d/', 5000) . 'F.php', 1]] as [$pattern, $subject, $expected]) {
            $reading = $folded->invoke(null, $pattern, true);
            $this->assertIsArray($reading);
            $regexes = array_filter([$reading[0], $reading[1][0] ?? null]);
            $this->assertNotSame([], $regexes);

            foreach ($regexes as $regex) {
                $this->assertSame($expected, preg_match($regex, $subject), $regex);
            }
        }

        // A folding segment holding a newline reads any name in the filter,
        // newline and all, so its piece is not bound earliest; it still
        // matches.
        $newline = $folded->invoke(null, "*/a*/caf\u{00e9}\nx/*/y", true);
        $this->assertIsArray($newline);
        $this->assertIsArray($newline[1]);
        $this->assertSame('#^()(?>.*?/()a).*?/()[^/]*/().*/()(?i:y)$#', $newline[1][0]);
        $this->assertSame(1, preg_match($newline[1][0], "/srv/ab/cafe\u{0301}\nx/a/y"));
        $this->assertSame(0, preg_match($newline[1][0], "/srv/ab/cafe\u{0301}\nx/a/z"));
    }

    public function testACaseFoldUnderABaseHoldingTheLiteralCostsWhatItDoesElsewhere(): void
    {
        // Only a name below the base folds (foldsOnDisk()). Bound
        // earliest, '*/HTTP/*.php' lined 'HTTP' up with the 'http' of a
        // base such as '/srv/http/proj', which never folds, so every file
        // fell through to the search of every alignment, at a cost growing
        // with depth squared (#249 review). A name that cannot fold is
        // passed over, and the alignment is tried again. CPU time, best of
        // three.
        $times = [];

        foreach (['/srv/plain/proj', '/srv/http/proj'] as $at) {
            $base = $this->testDir . $at;
            $dir = $base . '/app/Http';
            mkdir($dir, 0777, true);

            if (! is_dir($base . '/app/HTTP')) {
                $this->markTestSkipped('needs a case-insensitive volume');
            }

            for ($i = 0; $i < 100; $i++) {
                for ($j = 0; $j < 5; $j++) {
                    touch($dir . "/F{$j}.php");
                }

                $dir .= '/d';
                mkdir($dir);
            }

            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns(['*/HTTP/*.php']);
            $this->assertSame([], $analyzer->getPhpFilesPublic(), $at);
            $times[] = $this->walkSeconds($base, ['app'], ['*/HTTP/*.php']);
        }

        $this->assertLessThan(3 * $times[0] + 0.01, $times[1], sprintf('plain base %.3fs, base holding "http" %.3fs', ...$times));
    }

    /**
     * How often a path is lined up with a folded exclude (foldsAt()), the
     * only preg_match() calls that ask for offsets: counted through a
     * function of the analyzers' namespace, which an unqualified call
     * resolves to before the global one; defined in a child process before
     * any analyzer runs, so no other test sees it.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testABaseHoldingTheLiteralTakesNoFurtherAlignment(): void
    {
        // '*/HTTP/*.php' was first lined up with the 'http' of the base
        // '/srv/http/proj', which never folds, so every file took a second
        // attempt (#298).
        $this->requireCaseInsensitiveFilesystem();
        eval('namespace ShieldCI\AnalyzersCore\Abstracts; function preg_match(string $pattern, string $subject, ?array &$matches = null, int $flags = 0, int $offset = 0): int|false { $GLOBALS["__shieldci_alignments"] = ($GLOBALS["__shieldci_alignments"] ?? 0) + ($flags === PREG_OFFSET_CAPTURE ? 1 : 0); return \preg_match($pattern, $subject, $matches, $flags, $offset); }');

        // [base, pattern, excluded, attempts]
        $cases = [
            ['/srv/plain/proj', '*/HTTP/*.php', true, 1],
            ['/srv/http/proj', '*/HTTP/*.php', true, 1],
            ['/srv/http/proj', '*/HTTP/*', true, 1],
            ['/srv/http/hTTp/Http', '*/HTTP/*.php', true, 1],
            // Took one before: a segment matches the base's 'http' as
            // written, so it is not passed over.
            ['/srv/http/proj', '*/h*/HTTP/*.php', true, 1],
            ['/srv/http/proj', '*/http/*/HTTP/*.php', true, 1],
            // This near miss took two, and takes no third.
            ['/srv/http/proj', '*/SRV/*/HTTP/*.php', false, 2],
        ];

        foreach ($cases as [$at, $pattern, $excluded, $attempts]) {
            $base = $this->testDir . $at;
            @mkdir($base . '/app/Http', 0777, true);
            $path = $base . '/app/Http/F.php';
            touch($path);
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath($base)->setExcludePatterns([$pattern]);
            $GLOBALS['__shieldci_alignments'] = 0;
            $this->assertSame($excluded ? [] : [$path], $analyzer->keptJavaScript([$path]), $at . ' ' . $pattern);
            $this->assertSame($attempts, $GLOBALS['__shieldci_alignments'], $at . ' ' . $pattern);
        }
    }

    public function testABaseHoldingTheLiteralChangesNoVerdict(): void
    {
        // Passing over the base's names (#298) only picks an alignment: one
        // that needs such a name as written is still found. On a volume
        // that keeps case apart none of these names anything.
        $folds = $this->isCaseInsensitiveFilesystem();

        // [base, path below it, pattern, whether it applies where case folds]
        $cases = [
            ['/a/http/proj', 'app/Http/F.php', '*/HTTP/*.php', true],
            ['/a/http/proj', 'app/Http/F.php', '*/HTTPX/*.php', false],
            ['/a/http/proj', 'app/Http/F.php', '*/HTTP/proj/*', false],
            ['/a/http/proj', 'app/Http/F.php', '*/HTTP/http/*', false],
            ['/a/http/proj', 'app/Http/http/F.php', '*/HTTP/http/*', true],
            ['/b/http', 'Http/F.php', '*/http/HTTP/*', true],
            ['/b/http', 'Http/F.php', '*/HTTP/http/*', false],
            // 'b*p' spans 'b/http', which no single name shows.
            ['/b/http', 'Http/F.php', '*/b*p/HTTP/*.php', true],
            ['/c/http/hTTp/Http', 'app/Http/F.php', '*/HTTP/*.php', true],
            ['/c/http/hTTp/Http', 'app/Http/F.php', '*/HTTP/HTTP/*.php', false],
            ['/c/http/hTTp/Http', 'app/Http/http/F.php', '*/HTTP/HTTP/*.php', true],
            ['/c/http/hTTp/Http', 'app/Http/F.php', '*/Http/app/HTTP/*.php', true],
            // Read without its trailing newline, below such a base too.
            ['/a/http/proj', "app/Http\n", '*/HTTP', true],
        ];

        foreach ($cases as [$at, $tail, $pattern, $applies]) {
            $base = $this->testDir . $at;
            @mkdir($base . '/' . dirname($tail), 0777, true);

            if (str_ends_with($tail, '.php')) {
                touch($base . '/' . $tail);
            }

            $path = $base . '/' . $tail;
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath($base)->setExcludePatterns([$pattern]);
            $this->assertSame($folds && $applies ? [] : [$path], $analyzer->keptJavaScript([$path]), $at . ' ' . $tail . ' ' . $pattern);
        }
    }

    public function testABaseHoldingANonAsciiLiteralChangesNoVerdict(): void
    {
        // As above for a name that differs in normal form or Unicode case
        // (#298): the volume decides, whatever the base holds.
        $this->requireIntl();

        if (! class_exists(\IntlChar::class)) {
            $this->markTestSkipped('Unicode case folds through IntlChar.');
        }

        // [name in the base, name on disk, name in the exclude]
        $cases = [
            ["cafe\u{0301}", "cafe\u{0301}", "caf\u{00e9}"],
            ["caf\u{00e9}", "caf\u{00e9}", "cafe\u{0301}"],
            ["cafe\u{0301}", "caf\u{00e9}", "CAF\u{00c9}"],
            ["caf\u{00e9}", "Cafe\u{0301}", "CAF\u{00c9}"],
        ];

        foreach ($cases as $i => [$above, $name, $typed]) {
            foreach (['plain', $above] as $parent) {
                $base = $this->testDir . "/n{$i}/{$parent}/proj";
                mkdir($base . '/app/' . $name, 0777, true);
                touch($base . '/app/' . $name . '/F.php');
                $analyzer = new ConcreteFileAnalyzer();
                $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["*/{$typed}/*.php"]);
                $this->assertCount(is_dir($base . '/app/' . $typed) ? 0 : 1, $analyzer->getPhpFilesPublic(), $i . ' ' . $parent);
            }
        }
    }

    public function testABlankedNameNeverStandsForALiteralOfThePattern(): void
    {
        // A name that cannot fold is blanked to NUL bytes only to line the
        // pattern up again (foldsAt()); a pattern can hold NUL bytes too.
        // Here the '\0\0\0\0' segment lined up with the base's own blanked
        // 'http', 'HTTP' with 'Http', and the alignment was trusted (#249
        // review): every segment is checked against the path as it is.
        $base = $this->testDir . '/http';
        mkdir($base . '/Http', 0777, true);

        if (! is_dir($base . '/HTTP')) {
            $this->markTestSkipped('needs a case-insensitive volume');
        }

        $nul = str_repeat(chr(0), 4);
        $path = $base . '/Http/' . $nul . '/http/x.php';
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($base)->setExcludePatterns(['*/' . $nul . '/HTTP/*']);
        $this->assertSame([$path], $analyzer->keptJavaScript([$path]));

        // A literal NUL segment still matches where the path holds one.
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($base)->setExcludePatterns(['*/' . $nul . '/http/*']);
        $this->assertSame([], $analyzer->keptJavaScript([$path]));
    }

    public function testSeveralGlobSegmentsStillExcludeADeepPath(): void
    {
        // '*/*d*/*d*/café/*/*.php' covers every file below 'app/café/d' as
        // its pathname: the base holds the two 'd' segments. Compiled as
        // greedy '.*'s, its regex backtracked super-linearly with depth and
        // from about 34 levels hit PCRE's limit, so the deeper files were
        // kept (#273).
        $base = $this->testDir . '/dd/dd';
        $dir = $base . "/app/caf\u{00e9}";
        mkdir($dir, 0777, true);
        $top = $dir . '/F.php';

        for ($i = 0; $i < 50; $i++) {
            file_put_contents($dir . '/F.php', "<?php\n");
            $dir .= '/d';
            mkdir($dir);
        }

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["*/*d*/*d*/caf\u{00e9}/*/*.php"]);
        $this->assertSame([$top], $analyzer->getPhpFilesPublic());
    }

    public function testMatchingAnExcludeGrowsLinearlyWithDepth(): void
    {
        // One call on a path twice as deep costs about twice as much: it
        // grew about eightfold, then at 80 levels hit PCRE's limit and the
        // matching path was kept (#273).
        $base = $this->testDir . '/proj273';
        mkdir($base);
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($base)->setExcludePatterns(["*/*/*/*/\u{00e9}/Zd/*d"]);
        $tail = static fn (int $depth): string => $base . "/app/\u{00e9}/Zd/" . str_repeat('d/', $depth);

        $this->assertSame([], $analyzer->keptJavaScript([$tail(80) . 'xd', $base . "/app/k/\u{00e9}/Zd/fd"]));
        $this->assertSame([$tail(80) . 'x.php'], $analyzer->keptJavaScript([$tail(80) . 'x.php']));

        $seconds = fn (int $depth): float => $this->fastestOfThree(static function () use ($analyzer, $tail, $depth): void {
            for ($i = 0; $i < 50; $i++) {
                $analyzer->keptJavaScript([$tail($depth) . 'x.php']);
            }
        });
        $shallow = $seconds(16);
        $deep = $seconds(32);
        $this->assertLessThan(3.5 * $shallow + 0.002, $deep, sprintf('16 levels %.4fs, 32 levels %.4fs', $shallow, $deep));
    }

    public function testAFoldBehindAGlobSegmentCostsAboutWhatTheExactMatchDoes(): void
    {
        // The NFC '*/z*/café/*.php' against an NFD 'café': the filter's
        // greedy 'z.*' swallowed 'z/café/d/...', lining 'café' up with the
        // last 'd', so every file was confirmed through the search of every
        // alignment, at a cost growing with depth squared (#272). Lined up
        // by its spellings, 'café' meets 'café'. CPU time, best of three;
        // the fold is PHP and the exact match one regex, so a coverage
        // driver slows the one alone: master was 14 and 20 times.
        $this->requireIntl();
        $nfd = "cafe\u{0301}";
        $base = $this->testDir . '/proj272';
        $dir = $base . '/app/z/' . $nfd;
        mkdir($dir, 0777, true);

        if (! is_dir($base . "/app/z/caf\u{00e9}")) {
            $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
        }

        for ($i = 0; $i < 100; $i++) {
            for ($j = 0; $j < 5; $j++) {
                touch($dir . "/F{$j}.php");
            }

            $dir .= '/d';
            mkdir($dir);
        }

        foreach (["*/z*/caf\u{00e9}/*.php", "*/z*/{$nfd}/*.php"] as $pattern) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns([$pattern]);
            $this->assertSame([], $analyzer->getPhpFilesPublic(), $pattern);
        }

        $exact = $this->walkSeconds($base, ['app'], ["*/z*/{$nfd}/*.php"]);
        $folded = $this->walkSeconds($base, ['app'], ["*/z*/caf\u{00e9}/*.php"]);
        $this->assertLessThan(6 * $exact + 0.02, $folded, sprintf('exact %.3fs, NFC %.3fs', $exact, $folded));

        // And 'app/Modules/café' with 1000 files 30 levels below it.
        $modules = $this->testDir . '/proj272m';
        $deep = $modules . '/app/Modules/' . $nfd . str_repeat('/sub', 30);
        mkdir($deep, 0777, true);

        for ($i = 0; $i < 1000; $i++) {
            touch($deep . "/F{$i}.php");
        }

        foreach (["*/M*/caf\u{00e9}/*.php", "*/M*/{$nfd}/*.php"] as $pattern) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath($modules)->setPaths(['app'])->setExcludePatterns([$pattern]);
            $this->assertSame([], $analyzer->getPhpFilesPublic(), $pattern);
        }

        $exact = $this->walkSeconds($modules, ['app'], ["*/M*/{$nfd}/*.php"]);
        $folded = $this->walkSeconds($modules, ['app'], ["*/M*/caf\u{00e9}/*.php"]);
        $this->assertLessThan(6 * $exact + 0.02, $folded, sprintf('exact %.3fs, NFC %.3fs', $exact, $folded));
    }

    public function testAFoldedSegmentStillAppliesToAPathEndingInANewline(): void
    {
        // A pattern's last segment is '$'-anchored, so it matches before a
        // trailing newline, as compileExcludePattern()'s does; the fold
        // compares and probes the name without it (#190 review).
        $dir = $this->testDir;
        mkdir($dir . '/app/Lib', 0777, true);
        mkdir($dir . '/app/Http');
        file_put_contents($dir . '/app/Lib/X.js', '');

        if (! is_file($dir . '/app/Lib/x.js')) {
            $this->markTestSkipped('needs a case-insensitive volume');
        }

        $a = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns(['*/X.js']);
        $this->assertSame([], $a->keptJavaScript([$dir . "/app/Lib/X.js\n"]), 'exact control');

        foreach (['*/x.js', '?pp/LIB/X.JS', '*/LIB/x.js'] as $pattern) {
            $a = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns([$pattern]);
            $this->assertSame([], $a->keptJavaScript([$dir . "/app/Lib/X.js\n"]), $pattern);
        }

        $a = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns(['*/HTTP']);
        $this->assertSame([], $a->keptJavaScript([$dir . "/app/Http\n"]), '*/HTTP');
    }

    public function testNonAsciiNamesCostAboutWhatAsciiOnesDoUnderExcludesThatMissThem(): void
    {
        // Twenty excludes with a non-ASCII glob after a wildcard, none of
        // which names these files: a glob gets no normal reading, so they
        // cost what the ASCII ones do (#189 review: 2.967s against
        // 0.355s).
        $this->requireIntl();
        $base = $this->testDir . '/proj189names';
        mkdir($base . '/app/Http/x', 0777, true);

        for ($i = 0; $i < 5000; $i++) {
            touch($base . "/app/Http/x/\u{00e9}{$i}.php");
        }

        $ascii = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/x{$i}/e*", range(1, 20)));
        $nonAscii = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/x{$i}/\u{00e9}*", range(1, 20)));

        $this->assertLessThan(2 * $ascii, $nonAscii, sprintf('ascii %.3fs, non-ASCII %.3fs', $ascii, $nonAscii));
    }

    public function testAnExcludeTypedInTheOtherFormCostsAboutWhatOneTypedAsStoredDoes(): void
    {
        // 5000 files below an NFD 'app/café', both excludes covering all of
        // them: the NFC one is confirmed through its own regex's alignment
        // and the probe kept for the walk, not searched per file (#189
        // review: 0.439s against 0.079s).
        $this->requireIntl();
        $base = $this->testDir . '/proj189forms';
        mkdir($base . "/app/cafe\u{0301}", 0777, true);

        for ($i = 0; $i < 5000; $i++) {
            touch($base . "/app/cafe\u{0301}/F{$i}.php");
        }

        $stored = $this->walkSeconds($base, ['app'], ["*/cafe\u{0301}/*"]);
        $other = $this->walkSeconds($base, ['app'], ["*/caf\u{00e9}/*"]);

        $this->assertLessThan(2 * $stored + 0.05, $other, sprintf('as stored %.3fs, other form %.3fs', $stored, $other));
    }

    public function testACanonicalSingletonDecidesAlikeWhateverLiesAboveTheName(): void
    {
        // KELVIN SIGN is 'K' in NFC and GREEK QUESTION MARK ';': whether a
        // pattern holding one reaches an ASCII name is the volume's answer
        // for that name, not something an 'é' further up changes (#189
        // review).
        $this->requireIntl();
        $base = $this->wildcardCaseProject();

        foreach (["\u{212A}" => 'K/k.php', "x\u{037E}y" => 'x;y/s.php'] as $segment => $tail) {
            $verdicts = [];

            foreach (['a', "\u{00e9}"] as $above) {
                @mkdir(dirname($base . "/app/{$above}/{$tail}"), 0777, true);
                touch($base . "/app/{$above}/{$tail}");
                $file = $base . '/app/' . $this->onDiskName($base . '/app', $above) . '/' . $tail;
                $verdicts[] = $this->wildcardCaseAnalyzer()->setExcludePatterns(["*/{$segment}/*"])->keptJavaScript([$file]) === [];
            }

            $this->assertSame($verdicts[0], $verdicts[1], bin2hex($segment));
        }
    }

    public function testAGlobSpanningNamesInTheOtherFormIsNotProbed(): void
    {
        // 'é?Kx' holds a wildcard, so it gets no folded reading at all: no
        // name of the NFD 'é/Kx' is probed, 'Kx' as KELVIN SIGN 'x' least
        // of all (#189 review), and the files are kept as before.
        $this->requireIntl();
        $base = $this->wildcardCaseProject();
        mkdir($base . "/app/e\u{0301}/Kx", 0777, true);
        $file = $base . '/app/' . $this->onDiskName($base . '/app', "e\u{0301}") . '/Kx/F.js';
        $names = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedNames');
        $analyzer = $this->wildcardCaseAnalyzer()->setExcludePatterns(["*/\u{00e9}?Kx/*"]);

        $this->assertSame(str_contains($file, "\u{00e9}") ? [] : [$file], $analyzer->keptJavaScript([$file]));
        $this->assertSame([], $names->getValue($analyzer));
    }

    public function testAFoldMasterAppliedToANameEndingInANewlineStillApplies(): void
    {
        // The on-disk name ends in a newline, 'X.js' is none: the literal
        // is asked with the newline put back, as master asked it (#190
        // review), beside the reading without it.
        $dir = $this->testDir;
        mkdir($dir . '/app/Lib', 0777, true);
        file_put_contents($dir . "/app/Lib/X.js\n", 'x');

        if (! is_file($dir . "/app/LIB/x.js\n")) {
            $this->markTestSkipped('needs a case-insensitive volume');
        }

        foreach (['*/x.js', '*/X.JS', '?pp/LIB/X.JS', '*/LIB/x.js', '?pp/Lib/x.js'] as $pattern) {
            $a = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns([$pattern]);
            $this->assertSame([], $a->keptJavaScript([$dir . "/app/Lib/X.js\n"]), $pattern);
        }
    }

    public function testTheDirectoryVerdictDoesNotLeakToAnotherPathWithTheSameRelativeSpelling(): void
    {
        // 'app/Http' as a consumer's relative path, and the walk's relative
        // spelling of '<base>/app/Http/H.php', are one string: the answer
        // kept for the one must not stand for the other (#190 review).
        $this->requireCaseInsensitiveFilesystem();
        $dir = $this->testDir . '/proj190leak';
        mkdir($dir . '/app/Http', 0777, true);
        file_put_contents($dir . '/app/Http/H.php', "<?php\n");
        $fresh = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns(['?pp/HTTP/*']);
        $expected = $fresh->keptJavaScript(['app/Http/Y.js']);
        $warm = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns(['?pp/HTTP/*']);
        $this->assertSame([], $warm->keptJavaScript([$dir . '/app/Http/H.php']));
        $this->assertSame($expected, $warm->keptJavaScript(['app/Http/Y.js']));

        // Under the base '.', the walk's './app/Http/H.php' is matched as
        // the rooted '/app/Http/H.php', which an absolute path elsewhere
        // spells alike.
        $cwd = (string) getcwd();
        chdir($dir);

        try {
            $fresh = (new JavaScriptFileAnalyzer())->setBasePath('.')->setPaths(['app'])->setExcludePatterns(['*/HTTP/*']);
            $expected = $fresh->keptJavaScript(['/app/Http/Y.js']);
            $warm = (new JavaScriptFileAnalyzer())->setBasePath('.')->setPaths(['app'])->setExcludePatterns(['*/HTTP/*']);
            $this->assertSame([], $warm->getPhpFilesPublic());
            $this->assertSame($expected, $warm->keptJavaScript(['/app/Http/Y.js']));
        } finally {
            chdir($cwd);
        }
    }

    public function testALongNfdNameUnderATwoSegmentGlobIsMatchedAsWrittenAndCheaply(): void
    {
        // A glob is matched byte for byte, so the NFC '*' + '/*é*/*éx*.php'
        // keeps a long NFD name as before #189, and one call on an
        // 800-byte one stays cheap: no filter backtracks over it (#189
        // review, where one hit PCRE's limit and its false read as a miss).
        $this->requireIntl();
        $dir = $this->testDir . '/proj189long';
        $name = str_repeat("e\u{0301}", 20) . 'x1.php';
        mkdir($dir . "/app/cafe\u{0301}", 0777, true);
        file_put_contents($dir . "/app/cafe\u{0301}/" . $name, "<?php\n");
        $cafe = $dir . '/app/' . $this->onDiskName($dir . '/app', "cafe\u{0301}");
        $file = $cafe . '/' . $this->onDiskName($cafe, $name);

        $control = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns(["*/*e\u{0301}*/*e\u{0301}x*.php"]);
        $this->assertSame([], $control->keptJavaScript([$file]));
        $a = (new JavaScriptFileAnalyzer())->setBasePath($dir)->setPaths(['app'])->setExcludePatterns(["*/*\u{00e9}*/*\u{00e9}x*.php"]);
        $this->assertSame([$file], $a->keptJavaScript([$file]));

        $long = $dir . '/app/' . str_repeat("e\u{0301}", 266) . 'x1.php';
        $seconds = $this->fastestOfThree(static function () use ($a, $long): void {
            $a->keptJavaScript([$long]);
        });
        $this->assertLessThan(0.05, $seconds);
    }

    public function testNfdNamesCostAboutWhatAsciiOnesDoUnderATwoSegmentGlob(): void
    {
        // 1000 NFD names against the NFC '*' + '/*é*/*éx*.php', and the
        // same names in ASCII against '*/*e*/*ex*.php' (#189 review:
        // 0.019s against 1.558s, a filter backtracking). The glob has no
        // folded reading now, so both are one regex per path.
        $this->requireIntl();
        $ascii = $this->testDir . '/proj189a';
        $nfd = $this->testDir . '/proj189n';
        mkdir($ascii . '/app/cafe', 0777, true);
        mkdir($nfd . "/app/cafe\u{0301}", 0777, true);

        for ($i = 0; $i < 1000; $i++) {
            touch($ascii . "/app/cafe/GenerateurDeFacturesRecurrentesPourClientsetex{$i}.php");
            touch($nfd . "/app/cafe\u{0301}/Ge\u{0301}ne\u{0301}rateurDeFacturesRe\u{0301}currentesPourClientse\u{0301}te\u{0301}e\u{0301}x{$i}.php");
        }

        $asciiSeconds = $this->walkSeconds($ascii, ['app'], ['*/*e*/*ex*.php']);
        $nfdSeconds = $this->walkSeconds($nfd, ['app'], ["*/*\u{00e9}*/*\u{00e9}x*.php"]);

        $this->assertLessThan(2.5 * $asciiSeconds + 0.02, $nfdSeconds, sprintf('ascii %.3fs, NFD %.3fs', $asciiSeconds, $nfdSeconds));
    }

    public function testAGlobMatchingOnlyTheBaseDoesNotSearchEveryAlignmentPerFile(): void
    {
        // '*é' matches only the base's NFD 'José' (#189 review: 2.56s
        // against 0.015s, and a 240-deep chain 7.8s): a glob gets no
        // normal reading, so this costs what a pattern naming nothing does.
        $this->requireIntl();
        $base = $this->testDir . "/Jose\u{0301}";
        $deep = $base . "/\u{00fc}/d/d/d/d/d";
        mkdir($deep, 0777, true);

        for ($i = 0; $i < 2000; $i++) {
            touch($deep . "/F{$i}.php");
        }

        $miss = $this->walkSeconds($base, ["\u{00fc}"], ["*/*\u{00f1}/*.php"]);
        $folded = $this->walkSeconds($base, ["\u{00fc}"], ["*/*\u{00e9}/*.php"]);
        $this->assertLessThan(3 * $miss + 0.05, $folded, sprintf('miss %.3fs, NFC %.3fs', $miss, $folded));

        // And one file per level of a 120-deep chain.
        $chain = $base . "/\u{00fc}";

        for ($level = 0; $level < 120; $level++) {
            $chain .= '/c';
            mkdir($chain);
            touch($chain . '/g.php');
        }

        $miss = $this->walkSeconds($base, ["\u{00fc}"], ["*/*\u{00f1}/*"]);
        $folded = $this->walkSeconds($base, ["\u{00fc}"], ["*/*\u{00e9}/*"]);
        $this->assertLessThan(3 * $miss + 0.05, $folded, sprintf('deep: miss %.3fs, NFC %.3fs', $miss, $folded));
    }

    public function testAMultiStarNfcSegmentDoesNotBacktrackPerFileOnAnNfdName(): void
    {
        // An NFC '*é*é*é*é' against an NFD name of 80 'é's hit PCRE's
        // backtrack limit for every file (#189 review: 10s against
        // 0.002s); as a glob it is now matched as written only.
        $this->requireIntl();
        $base = $this->testDir . '/bt';
        $name = str_repeat("e\u{0301}", 80) . 'x';
        mkdir($base . '/app/' . $name, 0777, true);

        for ($i = 0; $i < 300; $i++) {
            touch($base . '/app/' . $name . "/F{$i}.php");
        }

        $miss = $this->walkSeconds($base, ['app'], ["*/*\u{00f1}*\u{00f1}*\u{00f1}*\u{00f1}/*.php"]);
        $nfc = $this->walkSeconds($base, ['app'], ["*/*\u{00e9}*\u{00e9}*\u{00e9}*\u{00e9}/*.php"]);
        $this->assertLessThan(3 * $miss + 0.05, $nfc, sprintf('miss %.3fs, NFC %.3fs', $miss, $nfc));
    }

    public function testNonAsciiExcludesThatMissNfdNamesCostAboutWhatAsciiOnesDo(): void
    {
        // 40 directories of 250 NFD names. Twenty globs 'é*' after 'x$i'
        // get no normal reading at all; twenty whole literals 'é' after it
        // do, and their filter, read on the path as it is, still needs the
        // missing 'x$i', so no path is normalised either.
        $this->requireIntl();
        $base = $this->testDir . '/proj189e';

        for ($d = 0; $d < 40; $d++) {
            mkdir($base . "/app/Mod{$d}/Se\u{0301}rvice{$d}", 0777, true);

            for ($i = 0; $i < 250; $i++) {
                touch($base . "/app/Mod{$d}/Se\u{0301}rvice{$d}/Fe\u{0301}{$i}.php");
            }
        }

        $ascii = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/x{$i}/e*", range(1, 20)));
        $glob = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/x{$i}/\u{00e9}*", range(1, 20)));
        $literal = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/x{$i}/\u{00e9}/*", range(1, 20)));
        $asciiLiteral = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/x{$i}/e/*", range(1, 20)));

        $this->assertLessThan(1.5 * $ascii, $glob, sprintf('ascii %.3fs, glob %.3fs', $ascii, $glob));
        $this->assertLessThan(1.5 * $asciiLiteral, $literal, sprintf('ascii %.3fs, literal %.3fs', $asciiLiteral, $literal));
    }

    public function testAnEarlierLetterlessNonAsciiExcludeDoesNotHideALaterOnesFold(): void
    {
        // Two excludes with no ASCII letter share one filter regex; the
        // answer kept for a directory belongs to the reading, so the first
        // one's refusal does not stand for the second (#189 review).
        $base = $this->nfdProject("\u{30D3}\u{30EB}\u{30C9}");
        $alone = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["*/\u{30D3}\u{30EB}\u{30C9}/*"]);
        $this->assertSame([], $alone->getPhpFilesPublic());
        $both = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["*/\u{30C6}\u{30B9}\u{30C8}/*", "*/\u{30D3}\u{30EB}\u{30C9}/*"]);
        $this->assertSame([], $both->getPhpFilesPublic());
    }

    public function testIsExcludedPathIsOrderIndependentForLetterlessNonAsciiExcludes(): void
    {
        $base = $this->nfdProject("\u{00e9}");
        $file = $base . '/app/' . $this->onDiskName($base . '/app', "e\u{0301}") . '/C.php';
        $a = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["*/\u{00e9}/*", "*/\u{00f1}/*"]);
        $b = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths(['app'])->setExcludePatterns(["*/\u{00f1}/*", "*/\u{00e9}/*"]);

        $this->assertSame([], $a->keptJavaScript([$file]));
        $this->assertSame([], $b->keptJavaScript([$file]));
    }

    public function testAWalkThatFoldsNothingStaysNearAPlainMissUnderNonAsciiNames(): void
    {
        // 40 directories of 250 files below NFD names, excludes naming none
        // of them: a path that holds no spelling of 'é1' is not read for a
        // fold at all (#189 review: 0.354s against 0.070s, and 16.7x with
        // 20 excludes).
        $this->requireIntl();
        $base = $this->testDir . '/proj189miss';

        for ($d = 0; $d < 40; $d++) {
            $dir = $base . "/app/Mod{$d}/Se\u{0301}rvice{$d}";
            mkdir($dir, 0777, true);

            for ($i = 0; $i < 250; $i++) {
                touch($dir . "/F{$i}.php");
            }
        }

        foreach ([3, 20] as $count) {
            $plain = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/x{$i}/*.php", range(1, $count)));
            $normal = $this->walkSeconds($base, ['app'], array_map(static fn (int $i): string => "*/\u{00e9}{$i}/*.php", range(1, $count)));
            $this->assertLessThan(1.5 * $plain + 0.02, $normal, sprintf('%d excludes: plain %.3fs, normal %.3fs', $count, $plain, $normal));
        }

        // On an ASCII tree, letterless and KELVIN SIGN excludes alike.
        $ascii = $this->testDir . '/proj189asciitree';

        for ($d = 0; $d < 40; $d++) {
            mkdir($ascii . "/app/Mod{$d}/Kit{$d}", 0777, true);

            for ($i = 0; $i < 250; $i++) {
                touch($ascii . "/app/Mod{$d}/Kit{$d}/F{$i}.php");
            }
        }

        $plain = $this->walkSeconds($ascii, ['app'], array_map(static fn (int $i): string => "*/x{$i}/*", range(1, 20)));

        foreach (["\u{30D3}\u{30EB}\u{30C9}", "\u{212A}"] as $name) {
            $normal = $this->walkSeconds($ascii, ['app'], array_map(static fn (int $i): string => "*/{$name}{$i}/*", range(1, 20)));
            $this->assertLessThan(1.5 * $plain + 0.02, $normal, sprintf('%s: plain %.3fs, normal %.3fs', bin2hex($name), $plain, $normal));
        }
    }

    /**
     * <T>/proj189nfd with an NFD 'app/<$name>/C.php', skipped unless the
     * volume keeps the NFD spelling and looks the NFC one up as it.
     */
    private function nfdProject(string $name): string
    {
        $this->requireIntl();
        $base = $this->testDir . '/proj189nfd';
        $nfd = (string) \Normalizer::normalize($name, \Normalizer::FORM_D);
        mkdir($base . '/app/' . $nfd, 0777, true);
        file_put_contents($base . '/app/' . $nfd . '/C.php', "<?php\n");

        if ($this->onDiskName($base . '/app', $nfd) !== $nfd || ! is_dir($base . '/app/' . \Normalizer::normalize($name))) {
            $this->markTestSkipped('needs a volume that keeps NFD names and looks them up in NFC');
        }

        return $base;
    }

    public function testAFoldedWalkCostsAboutWhatAnExactOneDoes(): void
    {
        // Every file's path holds 'http', which '*/HTTP/*' folds to: a near
        // miss for each of 2000 files, confirmed (or not) once, then paid
        // per file in string work only. Searching every alignment made it
        // 10-100 times the exact walk (#190 review); CPU time, best of
        // three, so a loaded machine does not decide it.
        $base = $this->testDir . '/proj190walk';
        $dir = $base . '/app/http/d/d/d/d/d';
        mkdir($dir, 0777, true);

        for ($i = 0; $i < 2000; $i++) {
            file_put_contents($dir . "/F{$i}.php", "<?php\n");
        }

        $time = function (string $pattern) use ($base): float {
            return $this->fastestOfThree(static function () use ($base, $pattern): void {
                $analyzer = new JavaScriptFileAnalyzer();
                $analyzer->setBasePath($base)->setPaths(['app'])->setExcludePatterns([$pattern]);
                $analyzer->getPhpFilesPublic();
            });
        };
        $exact = $time('*/http/*');
        $folded = $time('*/HTTP/*');

        $this->assertLessThan(4 * $exact + 0.1, $folded, sprintf('exact %.3fs, folded %.3fs', $exact, $folded));
    }

    public function testOneDeepNearMissIsCheap(): void
    {
        // 400 names, two pure '*' segments and three literals: about 6 x
        // 400 cells, not a run per cell for each of them.
        $deep = $this->testDir . '/' . implode('/', array_fill(0, 400, 'x')) . '/y.php';
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($this->testDir)->setExcludePatterns(['*/x/*/x/*/Y.php']);
        $kept = [];
        $seconds = $this->fastestOfThree(static function () use ($analyzer, $deep, &$kept): void {
            $kept = $analyzer->keptJavaScript([$deep]);
        });

        $this->assertSame([$deep], $kept);
        $this->assertLessThan(0.5, $seconds);
    }

    public function testANameWithASegmentThatIsNotUtf8StillFoldsItsOtherSegments(): void
    {
        // A name that is not UTF-8 beside 'café' does not keep it from
        // folding (#189 review).
        $this->requireIntl();
        $base = $this->wildcardCaseProject();
        mkdir($base . "/app/cafe\u{0301}");
        $cafe = $base . '/app/' . $this->onDiskName($base . '/app', "cafe\u{0301}");
        $folds = is_dir($base . "/app/caf\u{00e9}");
        $analyzer = $this->wildcardCaseAnalyzer()->setExcludePatterns(["*/caf\u{00e9}/*"]);

        foreach ([$cafe . '/ok.js', $cafe . "/b\xffd.js", $cafe . "/\xff/x.js"] as $file) {
            $this->assertSame($folds ? [] : [$file], $analyzer->keptJavaScript([$file]), bin2hex($file));
        }

        // A literal with no ASCII letter has no case-insensitive reading,
        // and an ASCII path below the base no name it could fold to.
        $analyzer->setExcludePatterns(["*/1\u{00e9}/*"]);
        $this->assertSame([$base . '/app/1e/M.js'], $analyzer->keptJavaScript([$base . '/app/1e/M.js']));

        // A path outside the base folds no name: one with '//' has no
        // relative spelling at all (#183), so where it lies is read from
        // the base; and a consumer's '//' inside the base still folds.
        // ('X.js', not '*': each path is to be judged, not answered for its
        // directory from $foldedVerdicts.)
        mkdir($this->testDir . "/elsewhere/cafe\u{0301}", 0777, true);
        $analyzer->setExcludePatterns(["*/caf\u{00e9}/X.js"]);

        foreach (["/elsewhere/cafe\u{0301}/X.js", "/elsewhere//cafe\u{0301}/X.js"] as $elsewhere) {
            $this->assertSame([$this->testDir . $elsewhere], $analyzer->keptJavaScript([$this->testDir . $elsewhere]));
        }

        $doubled = str_replace('/app/', '/app//', $cafe) . '/X.js';
        $this->assertSame($folds ? [] : [$doubled], $analyzer->keptJavaScript([$doubled]));
    }

    public function testAGlobInTheOtherNormalFormDoesNotFold(): void
    {
        // A segment holding a wildcard is matched byte for byte, as before
        // #189: 'caf*' + U+0301 does not read an NFC 'café', a glob mixing
        // the forms does not read a name mixing them the other way round,
        // and '*' + U+11A8 does not read an NFC U+AC01.
        $this->requireIntl();
        $base = $this->wildcardCaseProject();

        foreach (["caf\u{00e9}" => ["*/caf*\u{0301}/*", "*/caf?\u{0301}/*"], "\u{00e9}a\u{0308}x" => ["*/e\u{0301}\u{00e4}?/*"], "\u{AC01}" => ["*/*\u{11A8}/*", "*/\u{1100}*\u{11A8}/*"]] as $created => $patterns) {
            mkdir($base . '/app/' . $created);
            $name = $this->onDiskName($base . '/app', $created);
            $file = $base . '/app/' . $name . '/X.js';

            foreach ($patterns as $pattern) {
                $asStored = preg_match('#^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '#')) . '$#', $file) === 1;
                $this->assertSame($asStored ? [] : [$file], $this->wildcardCaseAnalyzer()->setExcludePatterns([$pattern])->keptJavaScript([$file]), bin2hex($pattern));
            }
        }
    }

    public function testAFoldedVerdictIsKeptPerDirectoryWithinABound(): void
    {
        // A pattern ending in '/*' covers 'D/B' whatever 'B' is, so the
        // files of a directory are answered once; a file name holding a
        // newline, which '*' does not read, is answered on its own (and
        // not covered), and
        // the store is emptied rather than grown past 4096.
        $verdicts = new \ReflectionProperty(AbstractFileAnalyzer::class, 'foldedVerdicts');
        $base = $this->wildcardCaseProject();
        $analyzer = $this->wildcardCaseAnalyzer()->setExcludePatterns(['*/HTTP/*']);
        $files = [$base . '/app/Http/A.js', $base . '/app/Http/B.js'];
        $folds = $this->isCaseInsensitiveFilesystem();

        $this->assertSame($folds ? [] : $files, $analyzer->keptJavaScript($files));
        $kept = $verdicts->getValue($analyzer);
        $this->assertIsArray($kept);
        $this->assertContains($folds, $kept);
        $this->assertNotContains(! $folds, $kept);

        // Not covered even typed as stored: '*' stops at the newline.
        $newline = $base . "/app/Http/x\ny.js";
        $this->assertSame([$newline], $analyzer->keptJavaScript([$newline]));
        $this->assertSame($kept, $verdicts->getValue($analyzer));

        $verdicts->setValue($analyzer, array_fill_keys(array_map(static fn (int $i): string => 'd' . $i, range(1, 4096)), true));
        $other = $base . '/app/Http/sub/Z.js';
        $this->assertSame($folds ? [] : [$other], $analyzer->keptJavaScript([$other]));
        $this->assertLessThan(4096, count((array) $verdicts->getValue($analyzer)));

        $analyzer->setExcludePatterns(['*/HTTP/*']);
        $this->assertSame([], $verdicts->getValue($analyzer));
    }

    /**
     * The least CPU time, of three, a walk of $paths under $base with
     * $patterns excluded takes.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $patterns
     */
    private function walkSeconds(string $base, array $paths, array $patterns): float
    {
        $walk = static function () use ($base, $paths, $patterns): void {
            $analyzer = new JavaScriptFileAnalyzer();
            $analyzer->setBasePath($base)->setPaths($paths)->setExcludePatterns($patterns);
            $analyzer->getPhpFilesPublic();
        };

        if (! self::xdebugCollectsCoverage()) {
            return $this->fastestOfThree($walk);
        }

        // Xdebug's coverage mode makes every userland line dearer and no
        // builtin call, so a ratio of two walks measures how much of each
        // is PHP code: a folding walk that costs 1.1x a plain one here
        // costs 1.5x under it. Walk once here, for coverage, and time the
        // walk in a child php with Xdebug off.
        $walk();

        return $this->walkSecondsInChild($base, $paths, $patterns);
    }

    /**
     * Whether Xdebug is collecting code coverage in this process.
     */
    private static function xdebugCollectsCoverage(): bool
    {
        if (! function_exists('xdebug_info')) {
            return false;
        }

        $modes = call_user_func('xdebug_info', 'mode');

        return is_array($modes) && in_array('coverage', $modes, true);
    }

    /**
     * walkSeconds() measured in a child php with Xdebug off, which loads
     * this file for its fixture analyzers.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $patterns
     */
    private function walkSecondsInChild(string $base, array $paths, array $patterns): float
    {
        $script = <<<'PHP'
            [, $repo, $file, $base, $paths, $patterns] = $argv;
            require $repo . '/vendor/autoload.php';
            require $repo . '/tests/bootstrap.php';
            require $file;

            $cpu = static function (): float {
                $usage = getrusage();

                return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
                    + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
            };
            $best = INF;

            for ($i = 0; $i < 3; $i++) {
                $start = $cpu();
                $analyzer = new ShieldCI\AnalyzersCore\Tests\Unit\Abstracts\JavaScriptFileAnalyzer();
                $analyzer->setBasePath($base)->setPaths(json_decode($paths, true))->setExcludePatterns(json_decode($patterns, true));
                $analyzer->getPhpFilesPublic();
                $best = min($best, $cpu() - $start);
            }

            echo 'SHIELDCI-WALK ' . $best . "\n";
            PHP;

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'xdebug.mode=off', '-r', $script,
                dirname(__DIR__, 3), __FILE__, $base, (string) json_encode($paths), (string) json_encode($patterns)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            // XDEBUG_MODE in the environment overrides -d xdebug.mode.
            ['XDEBUG_MODE' => 'off'] + getenv()
        );
        $this->assertIsResource($process);
        // One line on stdout, and on stderr only a failure's message: too
        // little to fill a pipe while the other is read.
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, (string) $output);
        $this->assertSame(1, preg_match('/^SHIELDCI-WALK (\S+)$/m', (string) $output, $match), (string) $output);

        return (float) $match[1];
    }

    /**
     * The least CPU time $run takes in three runs: what it costs, not what
     * the machine's load adds to it.
     */
    private function fastestOfThree(callable $run): float
    {
        $best = INF;

        for ($i = 0; $i < 3; $i++) {
            $start = $this->cpuSeconds();
            $run();
            $best = min($best, $this->cpuSeconds() - $start);
        }

        return $best;
    }

    private function cpuSeconds(): float
    {
        $usage = getrusage();
        $this->assertIsArray($usage);

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
            + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
    }

    /**
     * The name in $dir's listing that is the file $name reaches - the
     * spelling the volume stores, NFD on HFS+ - or $name when none is.
     * Told by lstat() identity, so it needs no ext-intl.
     */
    private function onDiskName(string $dir, string $name): string
    {
        $stat = @lstat($dir . '/' . $name);

        if ($stat === false) {
            return $name;
        }

        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $listed) {
            $listedStat = lstat($dir . '/' . $listed);

            if ($listedStat !== false && [$listedStat['dev'], $listedStat['ino']] === [$stat['dev'], $stat['ino']]) {
                return $listed;
            }
        }

        return $name;
    }

    private function requireIntl(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }
    }

    /**
     * A case-sensitive APFS image attached under the test directory: a
     * case-sensitive volume below a case-insensitive one (macOS only).
     */
    private function caseSensitiveMount(): string
    {
        if (PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/hdiutil')) {
            $this->markTestSkipped('needs hdiutil to attach a case-sensitive volume');
        }

        $image = $this->testDir . '/cs190.dmg';
        $mount = $this->testDir . '/cs190';
        mkdir($mount);
        exec('/usr/bin/hdiutil create -quiet -size 40m -fs ' . escapeshellarg('Case-sensitive APFS') . ' -volname cs190 ' . escapeshellarg($image) . ' 2>&1', $output, $created);

        if ($created !== 0) {
            $this->markTestSkipped('hdiutil could not create a case-sensitive image: ' . implode("\n", $output));
        }

        exec('/usr/bin/hdiutil attach -quiet -nobrowse -noverify -mountpoint ' . escapeshellarg($mount) . ' ' . escapeshellarg($image) . ' 2>&1', $output, $attached);

        if ($attached !== 0) {
            $this->markTestSkipped('hdiutil could not attach a case-sensitive image: ' . implode("\n", $output));
        }

        return $mount;
    }

    private function detachMount(string $mount): void
    {
        exec('/usr/bin/hdiutil detach -quiet -force ' . escapeshellarg($mount) . ' 2>&1');
    }

    // =========================================================================
    // Paths open_basedir refuses - ShieldCI/analyzers-core#106
    // =========================================================================

    /**
     * An entry outside open_basedir that exists. file_exists(), is_dir() and
     * is_file() all warn for it, and under Laravel's handler the first one
     * ended the analysis in an Error result, so 'app' was never analysed.
     * The entry is recorded missing, as file_exists() answers with no handler.
     *
     * @param  'strict'|'laravel'|'none'  $handler
     */
    #[DataProvider('openBasedirHandlers')]
    public function testAnExistingEntryOutsideOpenBasedirIsRecordedMissing(string $handler): void
    {
        $project = $this->openBasedirProject();
        mkdir($this->testDir . '/outside');
        file_put_contents($this->testDir . '/outside/O.php', "<?php\n");

        $answer = $this->analyzeUnderOpenBasedir($project, ['app', '../outside'], [$project], $handler, MarkerFileAnalyzer::class);

        $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
        $this->assertSame(['../outside'], $answer['missing']);
        $this->assertSame(['app/A.php'], $answer['files']);
        $this->assertStringNotContainsString('open_basedir', $answer['output']);
    }

    /**
     * The same for an entry outside open_basedir that does not exist:
     * open_basedir refuses it before the filesystem is asked.
     *
     * @param  'strict'|'laravel'|'none'  $handler
     */
    #[DataProvider('openBasedirHandlers')]
    public function testAMissingEntryOutsideOpenBasedirIsRecordedMissing(string $handler): void
    {
        $project = $this->openBasedirProject();

        $answer = $this->analyzeUnderOpenBasedir($project, ['app', '../nope'], [$project], $handler, MarkerFileAnalyzer::class);

        $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
        $this->assertSame(['../nope'], $answer['missing']);
        $this->assertSame(['app/A.php'], $answer['files']);
        $this->assertStringNotContainsString('open_basedir', $answer['output']);
    }

    /**
     * A symlink to a directory outside open_basedir, inside a walked
     * directory. hasChildren() warned for it, which Laravel's handler turned
     * into an Error result; with no handler, SplFileInfo::isFile() threw.
     * It is skipped quietly, as a link to a directory is never followed.
     *
     * @param  'strict'|'laravel'|'none'  $handler
     */
    #[DataProvider('openBasedirHandlers')]
    public function testALinkToADirectoryOutsideOpenBasedirIsSkipped(string $handler): void
    {
        $project = $this->openBasedirProject();
        mkdir($this->testDir . '/outside');
        mkdir($project . '/lnk');
        file_put_contents($project . '/lnk/L.php', "<?php\n");
        symlink($this->testDir . '/outside', $project . '/lnk/link');

        try {
            $answer = $this->analyzeUnderOpenBasedir($project, ['lnk', 'app'], [$project], $handler, MarkerFileAnalyzer::class);

            $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
            $this->assertSame([], $answer['missing']);
            $this->assertSame(['app/A.php', 'lnk/L.php'], $answer['files']);
            $this->assertStringNotContainsString('open_basedir', $answer['output']);
        } finally {
            unlink($project . '/lnk/link');
        }
    }

    /**
     * A symlink to a PHP file outside open_basedir is skipped the same way:
     * it cannot be read, so yielding it would only move the failure into
     * the analyzer.
     *
     * @param  'strict'|'laravel'|'none'  $handler
     */
    #[DataProvider('openBasedirHandlers')]
    public function testALinkToAFileOutsideOpenBasedirIsSkipped(string $handler): void
    {
        $project = $this->openBasedirProject();
        mkdir($this->testDir . '/outside');
        file_put_contents($this->testDir . '/outside/O.php', "<?php\n// MARKER\n");
        mkdir($project . '/lnk');
        symlink($this->testDir . '/outside/O.php', $project . '/lnk/O.php');

        try {
            $answer = $this->analyzeUnderOpenBasedir($project, ['lnk', 'app'], [$project], $handler, MarkerFileAnalyzer::class);

            $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
            $this->assertSame([], $answer['missing']);
            $this->assertSame(['app/A.php'], $answer['files']);
            $this->assertStringNotContainsString('open_basedir', $answer['output']);
        } finally {
            unlink($project . '/lnk/O.php');
        }
    }

    /**
     * The base path itself outside open_basedir: every entry under it is
     * refused, and recorded missing rather than failing the analysis.
     *
     * @param  'strict'|'laravel'|'none'  $handler
     */
    #[DataProvider('openBasedirHandlers')]
    public function testEntriesUnderABaseWhollyOutsideOpenBasedirAreRecordedMissing(string $handler): void
    {
        $project = $this->openBasedirProject();
        $elsewhere = $this->testDir . '/elsewhere';
        mkdir($elsewhere);

        $answer = $this->analyzeUnderOpenBasedir($project, ['app'], [$elsewhere], $handler, MarkerFileAnalyzer::class);

        $this->assertSame('passed: no MARKER', $answer['result'], $answer['output']);
        $this->assertSame(['app'], $answer['missing']);
        $this->assertSame([], $answer['files']);
        $this->assertStringNotContainsString('open_basedir', $answer['output']);
    }

    /**
     * Under a handler that throws even for an '@'-silenced warning, a
     * refused link inside a walked directory must still be dropped, never
     * yielded. Thrown from the filter during next(), the exception was
     * cleared by CATCH_GET_CHILD (which covers the iterator's whole move,
     * not just getChildren()), so the link was taken for a leaf and yielded
     * as a file; met first, at rewind(), it ended the analysis instead.
     * Which one happened depended on readdir order, so both are pinned:
     * 'app' meets its links after zero.php, 'only' holds nothing else.
     */
    public function testRefusedLinksInAWalkAreDroppedUnderAHandlerThatIgnoresSilencing(): void
    {
        $project = $this->openBasedirProject();
        $outside = $this->testDir . '/outside';
        mkdir($outside . '/od', 0777, true);
        file_put_contents($outside . '/O.php', "<?php\n");
        file_put_contents($project . '/app/zero.php', "<?php\n");
        mkdir($project . '/only');
        $links = [
            $project . '/app/linkdir' => $outside . '/od',
            $project . '/app/linkfile.php' => $outside . '/O.php',
            $project . '/only/linkfile.php' => $outside . '/O.php',
        ];

        foreach ($links as $link => $target) {
            symlink($target, $link);
        }

        try {
            $answer = $this->analyzeUnderOpenBasedir($project, ['app'], [$project]);

            $this->assertSame('passed: 2 files analyzed', $answer['result'], $answer['output']);
            $this->assertSame(['app/A.php', 'app/zero.php'], $answer['files']);

            $answer = $this->analyzeUnderOpenBasedir($project, ['only'], [$project]);

            $this->assertSame('passed: 0 files analyzed', $answer['result'], $answer['output']);
            $this->assertSame([], $answer['files']);
        } finally {
            array_map('unlink', array_keys($links));
        }
    }

    /**
     * A handler that throws even for an '@'-silenced warning used to get an
     * Error result for every refused root, since the root stats were only
     * silenced. They run under a swallow-all handler now, as the respelling
     * and the walk's filter do.
     */
    public function testARefusedRootUnderAHandlerThatIgnoresSilencingIsRecordedMissing(): void
    {
        $project = $this->openBasedirProject();
        mkdir($this->testDir . '/outside');

        $answer = $this->analyzeUnderOpenBasedir($project, ['app', '../outside'], [$project], 'strict', MarkerFileAnalyzer::class);

        $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
        $this->assertSame(['../outside'], $answer['missing']);
    }

    /**
     * A configured entry that is a link to a directory outside open_basedir.
     *
     * @param  'strict'|'laravel'|'none'  $handler
     */
    #[DataProvider('openBasedirHandlers')]
    public function testARootLinkOutOfOpenBasedirIsRecordedMissing(string $handler): void
    {
        $project = $this->openBasedirProject();
        mkdir($this->testDir . '/outside');
        file_put_contents($this->testDir . '/outside/O.php', "<?php\n// MARKER\n");
        symlink($this->testDir . '/outside', $project . '/ext');

        try {
            $answer = $this->analyzeUnderOpenBasedir($project, ['app', 'ext'], [$project], $handler, MarkerFileAnalyzer::class);

            $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
            $this->assertSame(['ext'], $answer['missing']);
            $this->assertSame(['app/A.php'], $answer['files']);
            $this->assertStringNotContainsString('open_basedir', $answer['output']);
        } finally {
            unlink($project . '/ext');
        }
    }

    /**
     * An absolute entry outside the base, which open_basedir also refuses:
     * remainderUnderBase()'s realpath() warns for it. Recorded missing, as
     * it is with no open_basedir at all (#99).
     *
     * @param  'strict'|'laravel'|'none'  $handler
     */
    #[DataProvider('openBasedirHandlers')]
    public function testAnAbsoluteEntryOutsideOpenBasedirIsRecordedMissing(string $handler): void
    {
        if (! is_dir('/usr/lib')) {
            $this->markTestSkipped('needs /usr/lib');
        }

        $project = $this->openBasedirProject();

        $answer = $this->analyzeUnderOpenBasedir($project, ['app', '/usr/lib'], [$project], $handler, MarkerFileAnalyzer::class);

        $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
        $this->assertSame(['/usr/lib'], $answer['missing']);
        $this->assertSame(['app/A.php'], $answer['files']);
        $this->assertStringNotContainsString('open_basedir', $answer['output']);
    }

    /**
     * The fences round the walk's filesystem calls (#106) swallow every
     * warning raised inside them, so nothing a subclass can override may run
     * inside one: getBasePath() before the walk, isExcludedPath() through
     * excludesEntry() for a missing entry ('ap') and through
     * recordUnreadablePath() for an unreadable root ('top') and an
     * unreadable nested directory ('app/locked'). Each warning the subclass
     * raises must reach the host's handler.
     */
    public function testEverySubclassWarningDuringTheWalkReachesTheHostHandler(): void
    {
        mkdir($this->testDir . '/app/locked', 0777, true);
        mkdir($this->testDir . '/top');
        file_put_contents($this->testDir . '/app/A.php', "<?php\n");
        $this->lock($this->testDir . '/app/locked');
        $this->lock($this->testDir . '/top');

        $analyzer = new WarningFileAnalyzer();
        $analyzer->setBasePath($this->testDir)->setPaths(['app', 'ap', 'top']);

        /** @var array<string, int> $seen */
        $seen = [];
        set_error_handler(static function (int $severity, string $message) use (&$seen): bool {
            $seen[$message] = ($seen[$message] ?? 0) + 1;

            return true;
        });

        try {
            $files = $this->pathnamesOf($analyzer->getFilesToAnalyzePublic());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([$this->testDir . '/app/A.php'], $files);
        $this->assertSame(['ap'], $analyzer->getMissingPathsPublic());
        $this->assertSame([$this->testDir . '/app/locked', $this->testDir . '/top'], $analyzer->getUnreadablePathsPublic());
        $this->assertGreaterThan(0, $analyzer->raised['excluded'] ?? 0);
        $this->assertGreaterThan(0, $analyzer->raised['base'] ?? 0);
        $this->assertSame($analyzer->raised['excluded'], $seen['SUBCLASS:excluded'] ?? 0);
        $this->assertSame($analyzer->raised['base'], $seen['SUBCLASS:base'] ?? 0);
    }

    /**
     * @return array<string, array{'strict'|'laravel'|'none'}>
     */
    public static function openBasedirHandlers(): array
    {
        return [
            'handler that ignores silencing' => ['strict'],
            'Laravel-style handler' => ['laravel'],
            'no handler' => ['none'],
        ];
    }

    /**
     * The fixture the #106 tests share, and their control: with nothing
     * refused, the finding in app/A.php fires and nothing is missing.
     */
    public function testTheOpenBasedirFixtureFindsTheMarkerWhenNothingIsRefused(): void
    {
        $project = $this->openBasedirProject();
        mkdir($project . '/lnk');
        mkdir($this->testDir . '/outside');
        symlink($this->testDir . '/outside', $project . '/lnk/link');

        try {
            $answer = $this->analyzeUnderOpenBasedir($project, ['lnk', 'app'], [$this->testDir], 'laravel', MarkerFileAnalyzer::class);

            $this->assertSame('failed: MARKER in app/A.php', $answer['result'], $answer['output']);
            $this->assertSame([], $answer['missing']);
            $this->assertSame(['app/A.php'], $answer['files']);
        } finally {
            unlink($project . '/lnk/link');
        }
    }

    /**
     * <testDir>/proj/app/A.php, holding MARKER.
     */
    private function openBasedirProject(): string
    {
        $project = $this->testDir . '/proj';
        mkdir($project . '/app', 0777, true);
        file_put_contents($project . '/app/A.php', "<?php\n// MARKER\n");

        return $project;
    }

    public function testANulByteInTheBasePathStillPasses(): void
    {
        // scandir() and lstat() throw a ValueError for a path holding a NUL
        // byte, which '@' and an error handler cannot stop; master never
        // called either, and passed.
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $handler = static fn (): bool => false;
        set_error_handler($handler);

        try {
            $analyzer = new WalkingFileAnalyzer();
            $analyzer->setBasePath($this->testDir . "/p\0x");
            $analyzer->setPaths(['app']);

            $result = $analyzer->analyze();
            $this->assertSame(Status::Passed, $result->getStatus(), $result->getMessage());
            $this->assertSame([], $listings->getValue($analyzer));

            // The handler stack is as it was: ours on top.
            $this->assertSame($handler, set_error_handler(null));
            restore_error_handler();
        } finally {
            restore_error_handler();
        }
    }

    public function testTheRespellHelpersAnswerNothingForANulBytePath(): void
    {
        $listing = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listing');
        $fileIdentity = new \ReflectionMethod(AbstractFileAnalyzer::class, 'fileIdentity');

        $this->assertSame([], $listing->invoke(null, $this->testDir . "/p\0x/"));
        $this->assertNull($fileIdentity->invoke(null, $this->testDir . "/p\0x/app"));
    }

    /**
     * realpath() throws a ValueError for a path holding a NUL byte, as
     * scandir() and lstat() do, so an absolute entry or a base with one used
     * to end the analysis in an Error result (#105).
     */
    private function nulByteAnalyzer(): WalkingFileAnalyzer
    {
        mkdir($this->testDir . '/app');
        file_put_contents($this->testDir . '/app/A.php', "<?php\n");

        $analyzer = new WalkingFileAnalyzer();
        $analyzer->setBasePath($this->testDir);

        return $analyzer;
    }

    public function testAnAbsoluteEntryHoldingANulByteIsRecordedMissing(): void
    {
        $analyzer = $this->nulByteAnalyzer();
        $analyzer->setPaths(["/no\0where"]);

        $result = $analyzer->analyze();

        $this->assertSame(Status::Passed, $result->getStatus(), $result->getMessage());
        $this->assertSame('0 files analyzed', $result->getMessage());
        $this->assertSame(["/no\0where"], $analyzer->getMissingPathsPublic());
    }

    public function testAnAbsoluteEntryHoldingANulByteLeavesTheOtherEntriesWalked(): void
    {
        $analyzer = $this->nulByteAnalyzer();
        $analyzer->setPaths(['app', "/no\0where"]);

        $result = $analyzer->analyze();

        $this->assertSame(Status::Passed, $result->getStatus(), $result->getMessage());
        $this->assertSame('1 files analyzed', $result->getMessage());
        $this->assertSame(['app/A.php'], $this->relativePhpFiles($analyzer));
        $this->assertSame(["/no\0where"], $analyzer->getMissingPathsPublic());
    }

    public function testAnAbsoluteEntryUnderABasePathHoldingANulByteStillPasses(): void
    {
        $analyzer = $this->nulByteAnalyzer();
        $analyzer->setBasePath($this->testDir . "\0x");
        $analyzer->setPaths(['/app']);

        $result = $analyzer->analyze();

        $this->assertSame(Status::Passed, $result->getStatus(), $result->getMessage());
        $this->assertSame('0 files analyzed', $result->getMessage());
    }

    public function testRemainderUnderBaseAnswersNullForANulBytePath(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'remainderUnderBase');
        mkdir($this->testDir . '/app');

        $this->assertNull($method->invoke(null, "/no\0where", $this->testDir));
        $this->assertNull($method->invoke(null, '/app', $this->testDir . "\0x"));
        // The lexical step answers first, and still claims such an entry.
        $this->assertSame("ap\0p", $method->invoke(null, $this->testDir . "/ap\0p", $this->testDir));
        // Control: an entry free of NUL bytes is still claimed through realpath().
        $this->assertSame('app', $method->invoke(null, '/' . $this->testDir . '/app', $this->testDir));
    }

    public function testRespellingLeavesTheCallersHandlerInChargeOfTheWalk(): void
    {
        $listings = new \ReflectionProperty(AbstractFileAnalyzer::class, 'listings');
        $project = $this->unreadableProject();
        $seen = [];
        $handler = static function (int $severity, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        };

        // 'app/Missing' makes the respelling stat a name that is not there.
        $analyzer = $this->caseAnalyzer(['app', 'app/Missing']);
        set_error_handler($handler);

        try {
            $during = [];

            foreach ($analyzer->getFilesToAnalyzePublic() as $file) {
                // A subclass warning while it reads the yielded files.
                trigger_error('reading ' . $file->getFilename(), E_USER_WARNING);
                $during[] = set_error_handler(null) === $handler;
                restore_error_handler();
            }

            $after = set_error_handler(null);
            restore_error_handler();
        } finally {
            restore_error_handler();
        }

        sort($seen);
        // The consumer's handler saw its own warnings, and nothing from the
        // respelling.
        $this->assertSame(['reading C.php', 'reading P.php'], $seen);
        $this->assertSame([true, true], $during);
        $this->assertSame($handler, $after);
        $this->assertSame([], $listings->getValue($analyzer));
        $this->assertSame(['app/Missing'], $analyzer->getMissingPathsPublic());
    }

    public function testANormalisationVariantEntryIsRespelledEndToEnd(): void
    {
        // Runs wherever names fold Unicode normalisation - case-sensitive
        // APFS included - but not on ext4, which folds nothing: there no
        // real path can be respelled, and the seams (listedSpelling()'s
        // identity callable, typedRoots) carry the coverage.
        $project = $this->unreadableProject();
        mkdir($project . "/cafe\u{0301}");
        file_put_contents($project . "/cafe\u{0301}/X.php", "<?php\n");

        if (! is_dir($project . "/caf\u{00e9}")) {
            $this->markTestSkipped('needs a normalisation-insensitive filesystem (APFS)');
        }

        $analyzer = $this->caseAnalyzer(["caf\u{00e9}", "cafe\u{0301}"]);
        $analyzer->setExcludePatterns(["caf\u{00e9}/Y*"]);

        $this->assertSame([$project . "/cafe\u{0301}/X.php"], $analyzer->getPhpFilesPublic());
    }

    public function testSubclassesCanAskWhetherAPathIsExcluded(): void
    {
        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath('/p');
        $analyzer->setExcludePatterns(['resources/js/vendor/*', '*/legacy/*']);

        $this->assertSame(
            ['/p/resources/js/app.js'],
            $analyzer->keptJavaScript(['/p/resources/js/app.js', '/p/resources/js/vendor/lib.js', '/p/resources/js/legacy/old.js'])
        );

        // A respelled root: its typed spelling is honoured too (#104).
        (new \ReflectionProperty(AbstractFileAnalyzer::class, 'typedRoots'))
            ->setValue($analyzer, ['/p/resources/js' => ['/p/Resources/js' => true]]);
        $analyzer->setExcludePatterns(['Resources/js/vendor/*']);

        $this->assertSame(['/p/resources/js/app.js'], $analyzer->keptJavaScript(['/p/resources/js/app.js', '/p/resources/js/vendor/lib.js']));
    }

    public function testSubclassesSeeTheTypedSpellingOfAMiscasedEntry(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        mkdir($project . '/resources/js/vendor', 0777, true);
        file_put_contents($project . '/resources/js/app.js', '');
        file_put_contents($project . '/resources/js/vendor/lib.js', '');

        $analyzer = new JavaScriptFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths(['Resources/js']);
        $analyzer->setExcludePatterns(['Resources/js/vendor/*']);

        $this->assertSame([$project . '/resources/js/app.js'], $analyzer->walkedJavaScript());
    }

    public function testReconfiguringForgetsTheTypedSpellingsOfTheLastWalk(): void
    {
        $typedRoots = new \ReflectionProperty(AbstractFileAnalyzer::class, 'typedRoots');
        $file = new \SplFileInfo('/p/app/Http/C.php');

        foreach (['setPaths' => ['app'], 'setBasePath' => '/p'] as $setter => $value) {
            $analyzer = new ConcreteFileAnalyzer();
            $analyzer->setBasePath('/p');
            $analyzer->setExcludePatterns(['App/Http/*']);
            $typedRoots->setValue($analyzer, ['/p/app' => ['/p/App' => true]]);
            $this->assertFalse($analyzer->shouldAnalyzeFilePublic($file), $setter);

            $analyzer->{$setter}($value);

            $this->assertTrue($analyzer->shouldAnalyzeFilePublic($file), $setter);
        }
    }

    public function testTypedSpellingsOutliveTheWalkUntilReconfigured(): void
    {
        $project = $this->testDir . '/unreadable-project';
        mkdir($project . "/\u{00e4}pp/Http", 0777, true);
        file_put_contents($project . "/\u{00e4}pp/Http/C.php", "<?php\n");
        // As the walk yields it, the volume's own spelling: NFD on HFS+
        // (#213), which 'äpp' typed NFC is not as a string.
        $file = new \SplFileInfo($project . '/' . $this->onDiskName($project, "\u{00e4}pp") . '/Http/C.php');

        if (! is_dir($project . "/\u{00c4}pp")) {
            $this->markTestSkipped('needs a filesystem that folds Unicode case (APFS)');
        }

        // A wildcard in the first segment is never respelled (#113), and
        // only ASCII case is folded after it (#133), so only the typed
        // spelling 'Äpp/...' of the walk's root matches 'Ä?p/Http/*'.
        $analyzer = $this->caseAnalyzer(["\u{00c4}pp"]);
        $analyzer->setExcludePatterns(["\u{00c4}?p/Http/*"]);
        iterator_to_array($analyzer->getFilesToAnalyzePublic(), false);

        // Subclasses collect the walk and filter afterwards.
        $this->assertFalse($analyzer->shouldAnalyzeFilePublic($file));

        $analyzer->setPaths(["\u{00e4}pp"]);

        $this->assertTrue($analyzer->shouldAnalyzeFilePublic($file));
    }

    /**
     * Run $test under a handler that throws for every warning, whatever
     * error_reporting() says - so an '@' does not hide one.
     */
    private function withThrowingErrorHandler(callable $test): void
    {
        set_error_handler(static function (int $severity, string $message): bool {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $test();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * overlapAnalyzer() that builds the fixture only once, so a test can make
     * several analyzers over one tree.
     *
     * @param  array<string>  $paths
     */
    private function caseAnalyzer(array $paths): ConcreteFileAnalyzer
    {
        $project = $this->testDir . '/unreadable-project';

        if (! is_dir($project)) {
            $this->unreadableProject();
        }

        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths($paths);

        return $analyzer;
    }

    private function requireCaseInsensitiveFilesystem(): void
    {
        if (! $this->isCaseInsensitiveFilesystem()) {
            $this->markTestSkipped('needs a case-insensitive filesystem (APFS, NTFS), where App and app are one directory');
        }
    }

    /**
     * Skip where the volume ignores zero-width code points in names, as
     * case-insensitive HFS+ does: there '123' may be an on-disk
     * '1 U+200C 23', so even a name with no letter is listed (#114).
     */
    private function skipWhereZeroWidthCodePointsFold(): void
    {
        $probe = $this->testDir . '/zero-width-probe';
        touch($probe);

        try {
            if (file_exists($this->testDir . "/zero\u{200C}-width-probe")) {
                $this->markTestSkipped('the volume ignores zero-width code points (case-insensitive HFS+)');
            }
        } finally {
            unlink($probe);
        }
    }

    private function requireCaseSensitiveFilesystem(): void
    {
        if ($this->isCaseInsensitiveFilesystem()) {
            $this->markTestSkipped('needs a case-sensitive filesystem, where App and app are two names');
        }
    }

    /**
     * Whether the temp directory folds case: a file created under one
     * spelling is found under the other.
     */
    private function isCaseInsensitiveFilesystem(): bool
    {
        $probe = $this->testDir . '/case-probe';
        touch($probe);

        try {
            return file_exists($this->testDir . '/CASE-PROBE');
        } finally {
            unlink($probe);
        }
    }

    // =========================================================================
    // A configured path with a leading '\' on POSIX - ShieldCI/analyzers-core#242
    //
    // '\' is an ordinary filename byte on POSIX, but PathHelper::join()
    // trimmed it as a separator: '\w' was walked as 'w', and with no 'w' it
    // was recorded missing. On Windows it still reads as root-relative.
    // =========================================================================

    public function testALeadingBackslashEntryWalksItsOwnDirectoryOnPosix(): void
    {
        $project = $this->leadingBackslashProject();

        $analyzer = $this->leadingBackslashAnalyzer($project, ['\\w']);

        $this->assertSame([$project . '/\\w/Http/H.php'], $this->sortedPhpFiles($analyzer));
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testASlashThenBackslashEntryWalksTheBackslashDirectoryOnPosix(): void
    {
        // '/\w' is the project-relative spelling of '\w': only '/' leads.
        $project = $this->leadingBackslashProject();

        $analyzer = $this->leadingBackslashAnalyzer($project, ['/\\w']);

        $this->assertSame([$project . '/\\w/Http/H.php'], $this->sortedPhpFiles($analyzer));
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testABackslashDotEntryBesideItsPlainSpellingYieldsTheFileOnceOnPosix(): void
    {
        // '\.' still folds as a '.' segment; once the leading '\' stopped
        // being trimmed, the '/' it exposed joined on as 'P//w', a second
        // pathname for every file under 'w'.
        $project = $this->leadingBackslashProject();

        foreach ([['w', '\\./w'], ['\\./w'], ['\\.\\./w']] as $paths) {
            $analyzer = $this->leadingBackslashAnalyzer($project, $paths);

            $this->assertSame([$project . '/w/P.php'], $analyzer->getPhpFilesPublic(), implode(', ', $paths));
            $this->assertSame([], $analyzer->getMissingPathsPublic(), implode(', ', $paths));
        }
    }

    public function testADotSlashThenBackslashEntryWalksTheBackslashDirectoryOnPosix(): void
    {
        // './' takes only its '/' run, so './\w' is '\w', not 'w'.
        $project = $this->leadingBackslashProject();
        $this->recursiveDelete($project . '/w');

        $analyzer = $this->leadingBackslashAnalyzer($project, ['.' . '/' . chr(92) . 'w']);

        $this->assertSame([$project . '/' . chr(92) . 'w/Http/H.php'], $this->sortedPhpFiles($analyzer));
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testALeadingBackslashEntryBesideItsUnprefixedTwinWalksBothOnPosix(): void
    {
        $project = $this->leadingBackslashProject();

        $analyzer = $this->leadingBackslashAnalyzer($project, ['\\w', 'w']);

        $this->assertSame([$project . '/\\w/Http/H.php', $project . '/w/P.php'], $this->sortedPhpFiles($analyzer));
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingLeadingBackslashEntryIsRecordedUnderItsOwnNameOnPosix(): void
    {
        $project = $this->leadingBackslashProject();
        $this->recursiveDelete($project . '/\\w');

        // With a 'w' beside it, master walked 'w' instead and recorded nothing.
        $analyzer = $this->leadingBackslashAnalyzer($project, ['\\w']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame(['\\w'], $analyzer->getMissingPathsPublic());

        // And with neither, it is recorded as typed.
        $this->recursiveDelete($project . '/w');
        $analyzer = $this->leadingBackslashAnalyzer($project, ['\\w']);

        $this->assertSame([], $analyzer->getPhpFilesPublic());
        $this->assertSame(['\\w'], $analyzer->getMissingPathsPublic());
    }

    public function testAMissingLeadingBackslashEntryIsNotResolvedAgainstTheWorkingDirectoryOnPosix(): void
    {
        // On POSIX '\w' is relative, so remainderUnderBase() must not hand it
        // to realpath(), which resolves it against the working directory: a
        // '\w' there linking into the base claimed it as that directory.
        $project = $this->leadingBackslashProject();
        $this->recursiveDelete($project . '/\\w');
        $cwd = $this->testDir . '/cwd-242';
        mkdir($cwd);
        symlink($project . '/w', $cwd . '/\\w');
        $saved = (string) getcwd();
        chdir($cwd);

        try {
            $analyzer = $this->leadingBackslashAnalyzer($project, ['\\w']);

            $this->assertSame([], $analyzer->getPhpFilesPublic());
            $this->assertSame(['\\w'], $analyzer->getMissingPathsPublic());
        } finally {
            chdir($saved);
            unlink($cwd . '/\\w');
        }
    }

    public function testForwardSlashEntriesBesideABackslashTwinAreUnchangedOnPosix(): void
    {
        // Controls: 'w' and '/w' still name the project's 'w'.
        $project = $this->leadingBackslashProject();

        foreach (['w', '/w'] as $entry) {
            $analyzer = $this->leadingBackslashAnalyzer($project, [$entry]);

            $this->assertSame([$project . '/w/P.php'], $this->sortedPhpFiles($analyzer), $entry);
            $this->assertSame([], $analyzer->getMissingPathsPublic(), $entry);
        }
    }

    public function testRemainderUnderBaseReadsALeadingBackslashAsASeparatorOnWindowsOnly(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'remainderUnderBase');
        $entry = '\\p\\app';

        // Lexically '\p\app' is '/p/app' once separators are normalised, so
        // on Windows it is inside base '/p'. On POSIX it is one relative name.
        $this->assertSame('app', $method->invoke(null, $entry, '/p', null, true));
        $this->assertNull($method->invoke(null, $entry, '/p', null, false));

        // A UNC root is the same comparison on Windows; on POSIX both are
        // relative names.
        $this->assertSame('app', $method->invoke(null, '\\\\server\\share\\app', '\\\\server\\share', null, true));
        $this->assertNull($method->invoke(null, '\\\\server\\share\\app', '\\\\server\\share', null, false));
    }

    /**
     * A project holding a directory literally named '\w' (a backslash byte,
     * then 'w') beside a plain 'w', each with one PHP file.
     */
    private function leadingBackslashProject(): string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped("'\\' is a separator on Windows, not a filename byte");
        }

        $project = $this->testDir . '/backslash-project';
        mkdir($project . '/\\w/Http', 0777, true);
        mkdir($project . '/w');
        file_put_contents($project . '/\\w/Http/H.php', "<?php\n");
        file_put_contents($project . '/w/P.php', "<?php\n");

        return $project;
    }

    /**
     * @param  list<string>  $paths
     */
    private function leadingBackslashAnalyzer(string $project, array $paths): ConcreteFileAnalyzer
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($project);
        $analyzer->setPaths($paths);

        return $analyzer;
    }

    /**
     * @param  array<string>  $paths
     */
    private function overlapAnalyzer(array $paths): ConcreteFileAnalyzer
    {
        $analyzer = new ConcreteFileAnalyzer();
        $analyzer->setBasePath($this->unreadableProject());
        $analyzer->setPaths($paths);

        return $analyzer;
    }

    /**
     * @return array<string>
     */
    private function overlapExpected(): array
    {
        $project = $this->testDir . '/unreadable-project';

        return [$project . '/app/Http/Controllers/C.php', $project . '/app/Providers/P.php'];
    }

    /**
     * @param  iterable<\SplFileInfo>  $files
     * @return array<string>
     */
    private function pathnamesOf(iterable $files): array
    {
        $pathnames = [];

        foreach ($files as $file) {
            $pathnames[] = $file->getPathname();
        }

        sort($pathnames);

        return $pathnames;
    }

    // =========================================================================
    // An absolute exclude is read through what it resolves to -
    // ShieldCI/analyzers-core#185, #186, #187
    //
    // An absolute exclude was only rewritten where one of its prefixes was
    // the base itself, and never under a relative base, so it excluded
    // nothing written under a relative base, through a link to a directory
    // below the base, or through a '..' segment that leads back into it.
    // =========================================================================

    public function testAnAbsoluteExcludeAppliesUnderARelativeBase(): void
    {
        $t = $this->resolvedProject();
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree('proj', ['app'], [$t . '/proj/app/Http/*'], ['proj/app/P.php'], [
                'proj/app/Http/H.php' => true,
                $t . '/proj/app/Http/H.php' => true,
                'proj/app/P.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeAppliesUnderTheAbsoluteBase(): void
    {
        $t = $this->resolvedProject();

        $this->assertExcludesAgree($t . '/proj', ['app'], [$t . '/proj/app/Http/*'], [$t . '/proj/app/P.php'], [
            $t . '/proj/app/Http/H.php' => true,
            $t . '/proj/app/P.php' => false,
        ]);
    }

    public function testAnAbsoluteExcludeThroughAMiscasedBaseAppliesUnderARelativeBase(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $t = $this->resolvedProject();
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree('proj', ['app'], [$t . '/PROJ/app/Http/*'], ['proj/app/P.php'], [
                'proj/app/Http/H.php' => true,
                'proj/app/P.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeThroughALinkToADirectoryBelowTheBaseApplies(): void
    {
        $t = $this->resolvedProject();

        // The walk reaches '<T>/httplink' as '<T>/proj/app/Http' (#96).
        $this->assertExcludesAgree($t . '/proj', [$t . '/httplink', 'app'], [$t . '/httplink/*'], [$t . '/proj/app/P.php'], [
            $t . '/proj/app/Http/H.php' => true,
            $t . '/httplink/H.php' => true,
            $t . '/proj/app/P.php' => false,
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function excludesWithADotDotSegmentIntoTheBase(): array
    {
        return [
            'through the base' => ['%T/proj/../proj/app/Http/*'],
            'through the base to a link to it' => ['%T/proj/../projlink/app/Http/*'],
            'leading slash, project-relative' => ['/../proj/app/Http/*'],
        ];
    }

    #[DataProvider('excludesWithADotDotSegmentIntoTheBase')]
    public function testAnAbsoluteExcludeWithADotDotSegmentIntoTheBaseApplies(string $pattern): void
    {
        $t = $this->resolvedProject();

        $this->assertExcludesAgree($t . '/proj', ['app'], [str_replace('%T', $t, $pattern)], [$t . '/proj/app/P.php'], [
            $t . '/proj/app/Http/H.php' => true,
            $t . '/proj/app/P.php' => false,
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function excludesThatAlreadyApplied(): array
    {
        return [
            'relative' => ['app/Http/*'],
            'through a link to the base and back' => ['%T/projlink/../proj/app/Http/*'],
            'under the base as stored' => ['%T/proj/app/Http/*'],
            'leading slash' => ['/app/Http/*'],
        ];
    }

    #[DataProvider('excludesThatAlreadyApplied')]
    public function testAnExcludeThatAlreadyAppliedStillDoes(string $pattern): void
    {
        $t = $this->resolvedProject();

        $this->assertExcludesAgree($t . '/proj', ['app'], [str_replace('%T', $t, $pattern)], [$t . '/proj/app/P.php'], [
            $t . '/proj/app/Http/H.php' => true,
            $t . '/proj/app/P.php' => false,
        ]);
    }

    public function testAnAbsoluteExcludeResolvingOutsideTheBaseAddsNoReading(): void
    {
        $t = $this->resolvedProject();
        mkdir($t . '/other/app/Http', 0777, true);
        file_put_contents($t . '/other/app/Http/O.php', "<?php\n");
        symlink($t . '/other/app/Http', $t . '/otherlink');
        $relative = new \ReflectionProperty(AbstractFileAnalyzer::class, 'projectRelativeExcludePatterns');

        foreach ([$t . '/otherlink/*', $t . '/proj/../other/app/Http/*', $t . '/other/app/Http/*', $t . '/missing/../proj/app/Http/*'] as $pattern) {
            $analyzer = $this->assertExcludesAgree($t . '/proj', ['app'], [$pattern], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php'], [
                $t . '/proj/app/Http/H.php' => false,
                $t . '/proj/app/P.php' => false,
            ], $pattern);

            $this->assertSame([], $relative->getValue($analyzer), $pattern);
        }

        // Read project-relative it is '../other/app/Http/*', as before.
        $this->assertExcludesAgree($t . '/proj', ['app'], ['/../other/app/Http/*'], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php'], [
            $t . '/proj/app/Http/H.php' => false,
        ]);
    }

    public function testAnAbsoluteExcludeIntoASiblingSharingTheBaseNamePrefixAddsNoReading(): void
    {
        $t = $this->resolvedProject();
        mkdir($t . '/project2/app/Http', 0777, true);
        file_put_contents($t . '/project2/app/Http/H.php', "<?php\n");
        symlink($t . '/project2/app/Http', $t . '/p2link');
        $relative = new \ReflectionProperty(AbstractFileAnalyzer::class, 'projectRelativeExcludePatterns');
        $cwd = (string) getcwd();
        chdir($t);

        try {
            foreach ([$t . '/project2/app/Http/*', $t . '/p2link/*', $t . '/proj/../project2/app/Http/*'] as $pattern) {
                foreach (['proj' => 'proj/', $t . '/proj' => $t . '/proj/'] as $base => $prefix) {
                    $analyzer = $this->assertExcludesAgree($base, ['app'], [$pattern], [$prefix . 'app/Http/H.php', $prefix . 'app/P.php'], [
                        $prefix . 'app/Http/H.php' => false,
                    ], $pattern . ' under ' . $base);

                    $this->assertSame([], $relative->getValue($analyzer), $pattern . ' under ' . $base);
                }
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeThroughALinkInsideTheBaseIsNotWidened(): void
    {
        // Only the part that leads to the base is resolved, as for an entry
        // (remainderUnderBase()): '<T>/proj/applink/Http/*' names the link,
        // and the walk of 'app' never yields a pathname through it.
        $t = $this->resolvedProject();
        symlink($t . '/proj/app', $t . '/proj/applink');
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree('proj', ['app'], [$t . '/proj/applink/Http/*'], ['proj/app/Http/H.php', 'proj/app/P.php'], [
                'proj/app/Http/H.php' => false,
                'proj/applink/Http/H.php' => true,
            ]);
            $this->assertExcludesAgree($t . '/proj', ['app'], [$t . '/projlink/applink/Http/*'], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php'], [
                $t . '/proj/app/Http/H.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeResolvingToANameHoldingAWildcardAddsNoReading(): void
    {
        // A glob has no escape: read bare, 'a*b/*' would also cover 'aXb'.
        $t = $this->resolvedProject();
        mkdir($t . '/proj/a*b');
        mkdir($t . '/proj/aXb');
        file_put_contents($t . '/proj/a*b/S.php', "<?php\n");
        file_put_contents($t . '/proj/aXb/Z.php', "<?php\n");
        symlink($t . '/proj/a*b', $t . '/starlink');

        $analyzer = $this->assertExcludesAgree($t . '/proj', ['a*b', 'aXb'], [$t . '/starlink/*'], [$t . '/proj/a*b/S.php', $t . '/proj/aXb/Z.php'], [
            $t . '/proj/aXb/Z.php' => false,
        ]);

        $this->assertSame([], (new \ReflectionProperty(AbstractFileAnalyzer::class, 'projectRelativeExcludePatterns'))->getValue($analyzer));
    }

    public function testAnAbsoluteExcludeNamingTheBaseThroughALinkCoversItUnderARelativeBase(): void
    {
        $t = $this->resolvedProject();
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree('proj', ['app'], [$t . '/projlink/*'], [], [
                'proj/app/P.php' => true,
            ]);
            // With no wildcard it names the directory, not a file in it.
            $this->assertExcludesAgree('proj', ['app'], [$t . '/projlink'], ['proj/app/Http/H.php', 'proj/app/P.php'], [
                'proj/app/P.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAnExcludeOrBaseHoldingANulByteIsNotResolved(): void
    {
        $remainder = new \ReflectionMethod(AbstractFileAnalyzer::class, 'resolvedRemainderUnderBase');
        $t = $this->resolvedProject();

        $this->assertSame('app/Http', $remainder->invoke(null, $t . '/proj', $t . '/projlink/app/Http'));
        $this->assertSame('app/Http', $remainder->invoke(null, $t . '/proj', '../proj/app/Http'));
        $this->assertSame('', $remainder->invoke(null, $t . '/proj', $t . '/projlink'));
        $this->assertNull($remainder->invoke(null, $t . '/proj', $t . "/projlink\0/app"));
        $this->assertNull($remainder->invoke(null, $t . "/proj\0", $t . '/projlink/app'));
        $this->assertNull($remainder->invoke(null, $t . '/missing', $t . '/projlink/app'));
    }

    // =========================================================================
    // A filesystem root stays a root - ShieldCI/analyzers-core#237
    //
    // setBasePath() trimmed every trailing separator, so '/' was stored as
    // '', which reads as no base path at all, and 'C:\' as 'C:', the
    // current directory on drive C.
    // =========================================================================

    /**
     * [given, stored on POSIX, stored on Windows]. On POSIX '\' is a
     * filename byte, so only a run of '/' is the root there, and a drive
     * letter names no root; a base of '\' is trimmed as on master.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function filesystemRoots(): array
    {
        return [
            'root' => ['/', '/', '/'],
            'doubled slash' => ['//', '/', '/'],
            'tripled slash' => ['///', '/', '/'],
            'backslash' => ['\\', '', '/'],
            'slash and backslash' => ['/\\', '', '/'],
            'drive root' => ['C:\\', 'C:', 'C:\\'],
            'drive root, forward slash' => ['C:/', 'C:', 'C:/'],
            'drive root, doubled separator' => ['C:\\\\', 'C:', 'C:\\'],
            'drive root, mixed separators' => ['C:/\\', 'C:', 'C:/'],
            'lowercase drive root' => ['c:/', 'c:', 'c:/'],
            'extended-length drive root' => ['\\\\?\\C:\\', '\\\\?\\C:', '\\\\?\\C:\\'],
            'extended-length drive root, doubled separator' => ['\\\\?\\c:\\\\', '\\\\?\\c:', '\\\\?\\c:\\'],
            'extended-length drive root, forward slashes' => ['//?/C:/', '//?/C:', '//?/C:/'],
            'device drive root' => ['\\\\.\\C:\\', '\\\\.\\C:', '\\\\.\\C:\\'],
            'extended-length drive root, separator doubled after the prefix' => ['//?//C:/', '//?//C:', '//?//C:/'],
            'volume root' => ['\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}\\', '\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}', '\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}\\'],
        ];
    }

    #[DataProvider('filesystemRoots')]
    public function testSetBasePathKeepsAFilesystemRoot(string $given, string $posix, string $windows): void
    {
        $stored = DIRECTORY_SEPARATOR === '\\' ? $windows : $posix;
        $analyzer = (new ConcreteFileAnalyzer())->setBasePath($given);

        $this->assertSame($stored, (new \ReflectionProperty($analyzer, 'basePath'))->getValue($analyzer));

        if ($stored !== '') {
            $this->assertSame($stored, $analyzer->exposedGetBasePath());
        }

        $trimmed = new \ReflectionMethod(AbstractFileAnalyzer::class, 'trimmedBasePath');
        $this->assertSame($posix, $trimmed->invoke(null, $given, false), 'POSIX');
        $this->assertSame($windows, $trimmed->invoke(null, $given, true), 'Windows');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function basePathsThatAreNotRoots(): array
    {
        return [
            'trailing slash' => ['/srv/proj/', '/srv/proj'],
            'trailing slashes' => ['/srv/proj//', '/srv/proj'],
            'trailing backslash' => ['C:\\proj\\', 'C:\\proj'],
            'drive-relative' => ['C:', 'C:'],
            'extended-length directory' => ['\\\\?\\C:\\proj\\', '\\\\?\\C:\\proj'],
            'extended-length drive, no separator' => ['\\\\?\\C:', '\\\\?\\C:'],
            'UNC share' => ['\\\\server\\share\\', '\\\\server\\share'],
            'extended-length UNC share' => ['\\\\?\\UNC\\server\\share\\', '\\\\?\\UNC\\server\\share'],
            'volume name with no prefix' => ['Volume{b75e2c83-0000-0000-0000-602f00000000}\\', 'Volume{b75e2c83-0000-0000-0000-602f00000000}'],
            'drive letter and newline' => ["C:\n\\", "C:\n"],
            'relative' => ['proj/', 'proj'],
            'none' => ['', ''],
        ];
    }

    #[DataProvider('basePathsThatAreNotRoots')]
    public function testSetBasePathStillTrimsABaseThatIsNotARoot(string $given, string $stored): void
    {
        $analyzer = (new ConcreteFileAnalyzer())->setBasePath($given);

        $this->assertSame($stored, (new \ReflectionProperty($analyzer, 'basePath'))->getValue($analyzer));

        $trimmed = new \ReflectionMethod(AbstractFileAnalyzer::class, 'trimmedBasePath');
        $this->assertSame($stored, $trimmed->invoke(null, $given, false), 'POSIX');
        $this->assertSame($stored, $trimmed->invoke(null, $given, true), 'Windows');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rootsWithAWindowsPrefix(): array
    {
        return [
            'extended-length drive' => ['\\\\?\\C:', '\\\\?\\C:/'],
            'extended-length drive, forward slashes' => ['//?/C:', '//?/C:/'],
            'volume' => ['\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}', '\\\\?\\Volume{b75e2c83-0000-0000-0000-602f00000000}/'],
        ];
    }

    #[DataProvider('rootsWithAWindowsPrefix')]
    public function testAPrefixedRootDirectoryIsReadAsTheRoot(string $dir, string $expected): void
    {
        $this->assertSame($expected, (new \ReflectionMethod(AbstractFileAnalyzer::class, 'rootedDirectory'))->invoke(null, $dir));
    }

    /**
     * [base, entry, scan root on Windows].
     *
     * @return array<string, array{string, string, string}>
     */
    public static function scanRootsUnderAWindowsRoot(): array
    {
        return [
            'default entry' => ['C:\\', '', 'C:\\'],
            'default entry, forward slash' => ['C:/', '', 'C:/'],
            'dot' => ['C:\\', '.', 'C:\\'],
            'default entry, extended-length' => ['\\\\?\\C:\\', '', '\\\\?\\C:\\'],
            'the root itself' => ['C:\\', 'c:\\', 'C:\\'],
            'the root without its separator' => ['C:\\', 'C:', 'C:\\'],
            'miscased extended-length entry' => ['\\\\?\\C:\\', '\\\\?\\c:\\app', '\\\\?\\C:/app'],
            'relative entry' => ['C:\\', 'app', 'C:/app'],
            'default entry under a directory' => ['C:\\proj', '', 'C:\\proj'],
        ];
    }

    #[DataProvider('scanRootsUnderAWindowsRoot')]
    public function testAScanRootUnderAWindowsRootIsNeverTheBareDrive(string $base, string $entry, string $expected): void
    {
        // 'C:' is the current directory on drive C, so the default entry
        // '' walked that instead of the root.
        $scanRoot = new \ReflectionMethod(AbstractFileAnalyzer::class, 'scanRoot');
        $spelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onDiskSpelling');

        $this->assertSame($expected, $scanRoot->invoke(null, $base, $entry, true));
        $this->assertSame($expected, $spelling->invoke(new ConcreteFileAnalyzer(), $base, $expected, true));
    }

    public function testAnExcludeOfEverythingUnderADriveRootCoversTheRootItself(): void
    {
        // The scan root keeps its separator ('C:\'): joined onto it, the
        // probe's '/' would give 'C:\/', which 'C:/*' does not meet.
        $analyzer = (new ConcreteFileAnalyzer())->setBasePath('/srv/proj');
        $covers = new \ReflectionMethod(AbstractFileAnalyzer::class, 'excludesEveryPhpFileIn');

        foreach (['C:\\', 'C:/', 'C:'] as $root) {
            $this->assertTrue($covers->invoke($analyzer->setExcludePatterns(['C:/*']), $root, true), $root);
            $this->assertFalse($covers->invoke($analyzer->setExcludePatterns(['D:/*']), $root, true), $root);
        }
    }

    public function testTheRootAsBaseWalksRelativisesAndExcludes(): void
    {
        $t = $this->resolvedProject();
        $relative = ltrim($t, '/');
        $analyzer = (new ConcreteFileAnalyzer())->setBasePath('/');

        $this->assertSame($relative . '/proj/app/P.php', $analyzer->getRelativePathPublic($t . '/proj/app/P.php'));

        foreach ([$relative . '/proj/app/Http/*', $t . '/proj/app/Http/*'] as $pattern) {
            $this->assertExcludesAgree('/', [$t . '/proj/app'], [$pattern], [$t . '/proj/app/P.php'], [
                $t . '/proj/app/Http/H.php' => true,
                $t . '/proj/app/P.php' => false,
            ], $pattern);
        }
    }

    public function testAnEntryUnderTheRootBaseJoinsWithOneSeparator(): void
    {
        // A relative entry under setBasePath('/') walks '/<entry>', never
        // '//<entry>', nor the entry under the working directory.
        $t = $this->resolvedProject();
        $analyzer = (new ConcreteFileAnalyzer())->setBasePath('/')->setPaths([ltrim($t, '/') . '/proj/app']);

        $this->assertSame([$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php'], $this->sortedPhpFiles($analyzer));
        $this->assertSame([], $analyzer->getMissingPathsPublic());
    }

    public function testARootDirectoryIsReadAsTheRootNotTheCurrentDirectory(): void
    {
        // Trimmed, '/' is '' and 'C:\' is 'C:': read as paths, both name a
        // current directory - the process's, or the one on drive C.
        $rooted = new \ReflectionMethod(AbstractFileAnalyzer::class, 'rootedDirectory');

        $this->assertSame('/', $rooted->invoke(null, ''));
        $this->assertSame('C:/', $rooted->invoke(null, 'C:'));
        $this->assertSame('c:/', $rooted->invoke(null, 'c:'));
        $this->assertSame('/srv/proj', $rooted->invoke(null, '/srv/proj'));
        $this->assertSame('proj', $rooted->invoke(null, 'proj'));
        $this->assertSame('C:x', $rooted->invoke(null, 'C:x'));
        $this->assertSame('CD:', $rooted->invoke(null, 'CD:'));
    }

    public function testAReadingUnderTheBaseNeverCoversAPathOutsideIt(): void
    {
        // A consumer's path outside the base has no relative path, and
        // getRelativePath() answers it as given: matched bare, '*' (the base
        // itself through a link) covered every file anywhere.
        $t = $this->resolvedProject();
        mkdir($t . '/other');

        $this->assertExcludesAgree($t . '/proj', ['app'], [$t . '/projlink/*'], [], [
            '/usr/lib/x.js' => false,
            $t . '/other/x.js' => false,
            $t . '/proj/app/x.js' => true,
        ], 'through a link to the base');
        $this->assertExcludesAgree($t . '/proj', ['app'], [$t . '/proj/../proj/*'], [], [
            '/usr/lib/x.js' => false,
            $t . '/proj/app/x.js' => true,
        ], 'through a dot-dot segment');
        $this->assertExcludesAgree($t . '/proj', ['app'], [$t . '/httplink/*'], [$t . '/proj/app/P.php'], [
            '/app/Http/x.js' => false,
            $t . '/proj/app/Http/x.js' => true,
        ], 'through a link below the base');
        // The project-relative reading of a leading '/' (#131) is matched
        // as on master, against the relative path relativeTo() answers;
        // here that covers nothing outside the base.
        $this->assertExcludesAgree($t . '/proj', ['app'], ['/app/Http/*'], [$t . '/proj/app/P.php'], [
            '/srv/app/Http/x.js' => false,
            $t . '/proj/app/Http/x.js' => true,
        ], 'leading slash');

        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree('proj', ['app'], [$t . '/proj/*'], [], [
                '/usr/lib/x.js' => false,
                'proj/app/x.js' => true,
            ], 'under a relative base');
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeThroughALinkBelowAMiscasedBaseApplies(): void
    {
        // realpath() keeps the case it was given, so the link's target and
        // the base are one directory spelled two ways (#186).
        $this->requireCaseInsensitiveFilesystem();
        $t = $this->resolvedProject();
        symlink($t . '/PROJ/app/Http', $t . '/hl2');

        $this->assertExcludesAgree($t . '/PROJ', ['app'], [$t . '/httplink/*'], [$t . '/PROJ/app/P.php'], [
            $t . '/PROJ/app/Http/H.php' => true,
        ], 'a miscased base');
        $this->assertExcludesAgree($t . '/proj', ['app'], [$t . '/hl2/*'], [$t . '/proj/app/P.php'], [
            $t . '/proj/app/Http/H.php' => true,
        ], 'a link to a miscased spelling');
    }

    public function testTheRootAsADirectoryIsAskedAsTheRoot(): void
    {
        // onDiskSpelling() and onDiskPattern() trim the base and append '/',
        // so under the root base a first segment's directory is ''. Read as
        // a path, '' is the working directory: its volume answered whether
        // the root folds case, and its permissions whether the root reads.
        $t = $this->resolvedProject();
        $foldsCase = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertSame($foldsCase->invoke(null, '/'), $foldsCase->invoke(null, ''));

        } finally {
            chdir($cwd);
        }

        // probedSpelling() asks this of a directory before recording a
        // segment it keeps unlisted; reached on every volume once the
        // segment needs no listing. The root is readable, '' is not a path.
        $unreadable = new \ReflectionMethod(AbstractFileAnalyzer::class, 'unreadableDirectory');
        $this->assertFalse($unreadable->invoke(null, ''));
        $this->assertFalse($unreadable->invoke(null, $t));
        mkdir($t . '/shut');
        $this->lock($t . '/shut', 0111);
        $this->assertTrue($unreadable->invoke(null, $t . '/shut'));
    }

    // =========================================================================
    // Which paths a reading made under the base covers - round 2 of the
    // review of #185-#187: a path is judged by whether it lies under the
    // base, not by whether it is absolute.
    // =========================================================================

    public function testAPathOutsideARelativeBaseIsNotCoveredByAReadingUnderIt(): void
    {
        // Under the relative base 'proj' the walk spells '../shared' as
        // 'proj/../shared/...', which relativises to '../shared/...':
        // outside the base. A path relative to the working directory that
        // does not start with the base is outside it too.
        $t = $this->resolvedProject();
        mkdir($t . '/shared');
        file_put_contents($t . '/shared/Z.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($t);

        try {
            foreach ([$t . '/projlink/*', $t . '/httplink/../../*'] as $pattern) {
                $this->assertExcludesAgree('proj', ['../shared'], [$pattern], ['proj/../shared/Z.php'], [
                    'proj/../shared/Z.php' => false,
                    'other/x.js' => false,
                    'x.js' => false,
                    'proj/app/x.js' => true,
                ], $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testARelativePathClimbingOutOfTheBaseIsNotCoveredByAReadingUnderIt(): void
    {
        $t = $this->resolvedProject();

        foreach ([$t . '/proj/../proj/*', $t . '/projlink/*'] as $pattern) {
            $this->assertExcludesAgree($t . '/proj', ['app'], [$pattern], [], [
                '../x.js' => false,
                'app/../../x.js' => false,
                'app/x.js' => true,
                'app/../x.js' => true,
            ], $pattern);
        }

        $this->assertExcludesAgree($t . '/proj', ['app'], [$t . '/proj/../proj/app/*'], [], [
            'app/../../outside/app/x.js' => false,
            'app/x.js' => true,
        ]);
    }

    public function testAFoldedPathOutsideTheBaseIsNotCoveredByAReadingUnderIt(): void
    {
        $t = $this->resolvedProject();
        $cwd = (string) getcwd();
        chdir($t . '/proj');

        try {
            $this->assertExcludesAgree('.', ['app'], [$t . '/proj/*'], [], [
                '/usr/lib/x.js' => false,
                '/usr//lib/x.js' => false,
                './app//x.js' => true,
                './app/x.js' => true,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testADriveLetterIsNoRootOnPosix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A name holding a colon cannot be created on Windows.');
        }

        // 'c:/x.php' is a relative path on POSIX, under the base like any
        // other, so the project-relative reading of '/c:/*' (#131) covers it.
        $t = $this->resolvedProject();
        mkdir($t . '/proj/c:');
        file_put_contents($t . '/proj/c:/x.php', "<?php\n");

        $this->assertExcludesAgree($t . '/proj', ['c:'], ['/c:/*'], [], [
            'c:/x.php' => true,
            $t . '/proj/c:/x.php' => true,
        ]);
    }

    public function testTheBaseAsStoredCoversWhatALinkToItCovers(): void
    {
        $t = $this->resolvedProject();

        foreach (['%T/proj/app/Http/*', '%T/projlink/app/Http/*', '%T/httplink/*', '%T/proj/../proj/app/Http/*'] as $pattern) {
            $pattern = str_replace('%T', $t, $pattern);

            $this->assertExcludesAgree($t . '/proj', ['app'], [$pattern], [$t . '/proj/app/P.php'], [
                'app/Http/H.php' => true,
                'app/P.php' => false,
                $t . '/proj/app/Http/H.php' => true,
            ], $pattern);
        }
    }

    public function testAnAbsolutePathUnderARelativeBaseIsJudgedAsTheWalkSpellsIt(): void
    {
        $t = $this->resolvedProject();
        $cwd = (string) getcwd();

        try {
            chdir($t);
            $this->assertExcludesAgree('proj', ['app'], [$t . '/httplink/*'], ['proj/app/P.php'], [
                'proj/app/Http/H.php' => true,
                $t . '/proj/app/Http/H.php' => true,
                $t . '/proj/app/P.php' => false,
                $t . '/other/app/Http/H.php' => false,
            ], 'proj');

            chdir($t . '/proj');
            $this->assertExcludesAgree('.', ['app'], [$t . '/httplink/*'], ['./app/P.php'], [
                './app/Http/H.php' => true,
                $t . '/proj/app/Http/H.php' => true,
                $t . '/proj/app/P.php' => false,
            ], '.');
        } finally {
            chdir($cwd);
        }
    }

    public function testALeadingSlashReadingIsMatchedAsOnMaster(): void
    {
        // The project-relative reading of a leading '/' (#131) is matched
        // against the relative path relativeTo() answers, outside the base
        // or not, exactly as before #185; only the readings #185-#187 add
        // are kept to paths under the base.
        $t = $this->resolvedProject();
        mkdir($t . '/shared');
        file_put_contents($t . '/shared/Z.php', "<?php\n");
        $cwd = (string) getcwd();

        try {
            foreach (['/../shared/*', '/../*'] as $pattern) {
                $this->assertExcludesAgree($t . '/proj', ['../shared', 'app'], [$pattern], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php'], [
                    $t . '/proj/../shared/Z.php' => true,
                ], $pattern . ' under the absolute base');

                chdir($t);
                $this->assertExcludesAgree('proj', ['../shared', 'app'], [$pattern], ['proj/app/Http/H.php', 'proj/app/P.php'], [
                    'proj/../shared/Z.php' => true,
                ], $pattern . ' under a relative base');
                chdir($cwd);
            }

            // Under a relative base a path relative to the working directory
            // is matched by it as given.
            chdir($t);
            $this->assertExcludesAgree('proj', ['app'], ['/app/Http/*'], ['proj/app/P.php'], [
                'app/Http/x.js' => true,
                'proj/app/Http/x.js' => true,
                // Placed under the base made absolute (#246).
                $t . '/proj/app/Http/x.js' => true,
            ], 'cwd-relative');

            // With the base the working directory, '//app/Http/x.js' relativises
            // to itself and is matched without its leading '/'.
            chdir($t . '/proj');

            foreach ([null, '.'] as $base) {
                $analyzer = new JavaScriptFileAnalyzer();

                if ($base !== null) {
                    $analyzer->setBasePath($base);
                }

                $analyzer->setExcludePatterns(['/app/Http/*']);
                $this->assertSame([], $analyzer->keptJavaScript(['//app/Http/x.js']), (string) $base);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testReadingsUnderARelativeBaseFollowTheWorkingDirectory(): void
    {
        // A relative base names another directory once the working
        // directory changes, and so do the readings resolved under it.
        $t = $this->resolvedProject();
        mkdir($t . '/other2/proj/app/Http', 0777, true);
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$t . '/proj/app/Http/*']);
            $this->assertSame([], $analyzer->keptJavaScript(['proj/app/Http/H.php']));

            chdir($t . '/other2');
            $fresh = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$t . '/proj/app/Http/*']);
            $this->assertSame(['proj/app/Http/H.php'], $fresh->keptJavaScript(['proj/app/Http/H.php']), 'fresh');
            $this->assertSame(['proj/app/Http/H.php'], $analyzer->keptJavaScript(['proj/app/Http/H.php']), 'same instance');
        } finally {
            chdir($cwd);
        }
    }

    public function testAReadingUnderTheBaseIsJudgedSegmentBySegment(): void
    {
        $t = $this->resolvedProject();
        mkdir($t . '/shared');
        mkdir($t . '/app/Http', 0777, true);
        file_put_contents($t . '/app/Http/x.js', '');
        $cwd = (string) getcwd();

        try {
            // A '.' segment is no level: './..' climbs out of the base '.'.
            chdir($t . '/proj');
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('.')->setExcludePatterns([$t . '/projlink/*']);
            $this->assertSame(['./../shared/Z.php'], $analyzer->keptJavaScript(['./../shared/Z.php']));

            chdir($t);
            // A relative pattern covers an absolute path under a relative
            // base as it covers the walk's spelling of it.
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns(['app/Http/*']);
            $this->assertSame([], $analyzer->keptJavaScript([$t . '/proj/app/Http/H.php']));

            // A folded reading under the base covers nothing above it.
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$t . '/projlink/*/HTTP/*']);
            $this->assertSame(['proj/../app/Http/x.js'], $analyzer->keptJavaScript(['proj/../app/Http/x.js']));
        } finally {
            chdir($cwd);
        }
    }

    public function testAChdirKeepsTheLeadingSlashReadingsAsOnMaster(): void
    {
        // Only the readings #185-#187 add follow the working directory; the
        // #131 readings are computed and kept as master keeps them.
        $t = $this->resolvedProject();
        mkdir($t . '/shared');
        file_put_contents($t . '/shared/X.php', "<?php\n");
        mkdir($t . '/other');
        $cwd = (string) getcwd();

        try {
            chdir($t);
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setPaths([''])->setExcludePatterns(['/app/Http/*']);
            $this->assertSame(['proj/app/P.php', 'proj/routes/web.php', 'proj/vendor/V.php'], $this->sortedPhpFiles($analyzer));

            chdir($t . '/other');
            $this->assertSame([], $analyzer->keptJavaScript(['proj/app/Http/H.php', 'app/Http/H.php']));

            // Each with the spelling master's #131 reading of it covers.
            foreach (['/../shared/*' => 'proj/../shared/X.php', '/app/../../shared/*' => 'proj/app/../../shared/X.php', '/../*' => 'proj/../shared/X.php'] as $pattern => $path) {
                chdir($t);
                $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setPaths(['']);
                $analyzer->setExcludePatterns([$pattern]);
                $this->assertSame([], $analyzer->keptJavaScript([$path]), $pattern);

                chdir($t . '/other');
                $this->assertSame([], $analyzer->keptJavaScript([$path]), $pattern . ' after chdir');
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testAChdirMovesTheReadingsUnderTheFallbackBase(): void
    {
        // With no base set the working directory is the base, and a reading
        // resolved under one working directory names nothing under the next.
        $t = $this->resolvedProject();
        mkdir($t . '/other/app/Http', 0777, true);
        file_put_contents($t . '/other/app/Http/O.php', "<?php\n");
        $cwd = (string) getcwd();

        try {
            foreach (['%T/projlink/*', '%T/httplink/*', '%T/proj/app/Http/*', '%T/proj/../proj/app/Http/*', '/../proj/app/Http/*'] as $pattern) {
                $pattern = str_replace('%T', $t, $pattern);
                chdir($t . '/proj');
                $analyzer = (new JavaScriptFileAnalyzer())->setPaths([''])->setExcludePatterns([$pattern]);
                $this->assertSame([$t . '/other/app/Http/O.php'], $analyzer->keptJavaScript([$t . '/other/app/Http/O.php']), $pattern);
                $this->assertSame([], $analyzer->keptJavaScript([$t . '/proj/app/Http/H.php']), $pattern);

                chdir($t . '/other');
                $this->assertSame(
                    [$t . '/other/app/Http/O.php', 'app/Http/O.php'],
                    $analyzer->keptJavaScript([$t . '/other/app/Http/O.php', 'app/Http/O.php']),
                    $pattern . ' after chdir'
                );
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testADotDotLeftBelowTheBaseIsNotReadUnderIt(): void
    {
        // '<T>/proj/..' reaches the base '<T>/projlink' at '<T>/proj', but
        // the rest '../shared' climbs back out of it.
        $t = $this->resolvedProject();
        mkdir($t . '/shared');
        file_put_contents($t . '/shared/X.php', "<?php\n");
        $analyzer = (new ConcreteFileAnalyzer())->setBasePath($t . '/projlink')->setPaths(['', '../shared'])->setExcludePatterns([$t . '/proj/../shared/*']);

        $this->assertContains($t . '/projlink/../shared/X.php', $analyzer->getPhpFilesPublic());

        // The rest at the first prefix that is the base can hold a '..' and
        // still end inside it: '<T>/projlink' + 'app/../routes'. Read there,
        // 'app/../routes/*' matches no relative path; the search goes on to
        // '<T>/projlink/app/..', the base again, and reads 'routes/*'.
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $analyzer = (new ConcreteFileAnalyzer())->setBasePath('proj')->setPaths(['routes', 'app'])->setExcludePatterns([$t . '/projlink/app/../routes/*']);
            $this->assertSame(['proj/app/Http/H.php', 'proj/app/P.php'], $this->sortedPhpFiles($analyzer));
        } finally {
            chdir($cwd);
        }
    }

    public function testAFoldedLeadingSlashReadingIsMatchedAgainstTheRelativePathOnly(): void
    {
        // '/app/*/HTTP/*' under the relative base 'app' reads 'app/*/HTTP/*'
        // (#131), '<base>/app/*/HTTP/*'. The pathname 'app/z/Http/F.php' is
        // '<base>/z/Http/F.php', which it does not name: matched against the
        // pathname as well, its folded reading would have covered it.
        $this->requireCaseInsensitiveFilesystem();
        $t = $this->resolvedProject();
        mkdir($t . '/app/app', 0777, true);
        mkdir($t . '/app/z/Http', 0777, true);
        file_put_contents($t . '/app/z/Http/F.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('app')->setPaths(['z'])->setExcludePatterns(['/app/*/HTTP/*']);

            $this->assertSame(['app/z/Http/F.php'], $this->sortedPhpFiles($analyzer));
            $this->assertSame(['app/z/Http/F.php'], $analyzer->keptJavaScript(['app/z/Http/F.php']));
        } finally {
            chdir($cwd);
        }
    }

    public function testABackslashAfterTheBaseIsAFilenameByteOnPosix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash is a separator on Windows, not a filename byte.');
        }

        // '<T>/proj\evil' is a sibling of the base '<T>/proj', not a
        // directory below it: no reading under the base covers it.
        $t = $this->resolvedProject();
        mkdir($t . '/proj\\evil');
        file_put_contents($t . '/proj\\evil/x.php', "<?php\n");
        mkdir($t . '/proj\\app/Http', 0777, true);
        file_put_contents($t . '/proj\\app/Http/H.php', "<?php\n");

        foreach ([$t . '/projlink/*', $t . '/proj/*', $t . '/httplink/*'] as $pattern) {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath($t . '/proj')->setExcludePatterns([$pattern]);

            $this->assertSame(
                [$t . '/proj\\evil/x.php', $t . '/proj\\app/Http/H.php'],
                $analyzer->keptJavaScript([$t . '/proj\\evil/x.php', $t . '/proj\\app/Http/H.php']),
                $pattern
            );
        }
    }

    public function testARefreshDropsTheFoldedReadingsItReplaces(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $t = $this->resolvedProject();
        mkdir($t . '/other');
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$t . '/proj/*/HTTP/*']);
            $this->assertSame([], $analyzer->keptJavaScript(['proj/app/Http/H.php']));

            chdir($t . '/other');
            $this->assertSame(['proj/app/Http/H.php'], $analyzer->keptJavaScript(['proj/app/Http/H.php']));
        } finally {
            chdir($cwd);
        }
    }

    /**
     * The refresh after a chdir probes the filesystem as the first reading
     * does, so it runs under the same fence: here realpath() of the
     * prefixes outside open_basedir warns, under a handler that throws.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testARefreshAfterAChdirStaysQuietUnderOpenBasedir(): void
    {
        // '<T>/other/proj' exists, so the base resolves there and the
        // refresh walks the pattern's prefixes from the root up.
        $t = $this->resolvedProject();
        mkdir($t . '/other/proj', 0777, true);
        $tmp = sys_get_temp_dir();
        $cwd = (string) getcwd();
        chdir($t);
        $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$t . '/projlink/app/Http/*']);
        ini_set('open_basedir', implode(PATH_SEPARATOR, [dirname(__DIR__, 3), $t, $tmp, (string) realpath($tmp)]));
        error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message): bool {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $this->assertSame([], $analyzer->keptJavaScript(['proj/app/Http/H.php']));

            chdir($t . '/other');
            $this->assertSame(['proj/app/Http/H.php'], $analyzer->keptJavaScript(['proj/app/Http/H.php']));
        } finally {
            restore_error_handler();
            chdir($cwd);
        }
    }

    /**
     * getcwd() calls per judgement: none where the stored base is absolute,
     * as on master; one more than master's under a relative base or the
     * working-directory fallback, to tell whether the base moved. Counted
     * through a function of the analyzers' namespace, which an unqualified
     * call resolves to before the global one; defined in a child process
     * before any analyzer runs, so no other test sees it.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAJudgementAsksForTheWorkingDirectoryAtMostOnceMoreThanMaster(): void
    {
        $t = $this->resolvedProject();
        eval('namespace ShieldCI\AnalyzersCore\Abstracts; function getcwd(): string|false { $GLOBALS["__shieldci_getcwd_calls"] = ($GLOBALS["__shieldci_getcwd_calls"] ?? 0) + 1; return \getcwd(); }');
        $cwd = (string) getcwd();
        chdir($t);

        try {
            // [base, getcwd() calls per judgement on master]
            foreach ([[$t . '/proj', 0], ['proj', 0], ['.', 0], [null, 1]] as [$base, $master]) {
                $analyzer = new JavaScriptFileAnalyzer();

                if ($base !== null) {
                    $analyzer->setBasePath($base);
                }

                $analyzer->setExcludePatterns([$t . '/projlink/app/Http/*', 'vendor/*']);
                $analyzer->keptJavaScript(['proj/app/P.php']);
                $GLOBALS['__shieldci_getcwd_calls'] = 0;
                $analyzer->keptJavaScript(array_fill(0, 50, 'proj/app/P.php'));

                $this->assertLessThanOrEqual(50 * ($master + ($base !== null && str_starts_with($base, '/') ? 0 : 1)), $GLOBALS['__shieldci_getcwd_calls'], (string) $base);

                if ($base !== null && str_starts_with($base, '/')) {
                    $this->assertSame(0, $GLOBALS['__shieldci_getcwd_calls']);
                }
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testWhetherAPathLiesUnderTheBaseIsPureStringWork(): void
    {
        $under = new \ReflectionMethod(AbstractFileAnalyzer::class, 'baseRelativePath');
        $absolute = new \ReflectionMethod(AbstractFileAnalyzer::class, 'isAbsolutePath');
        $climbs = new \ReflectionMethod(AbstractFileAnalyzer::class, 'climbsOut');

        // Absolute base: as stored, or relative to it; nothing above it.
        $this->assertSame('app/H.php', $under->invoke(null, '/srv/p/app/H.php', '/srv/p', null, false));
        $this->assertSame('app/H.php', $under->invoke(null, 'app/H.php', '/srv/p', null, false));
        $this->assertNull($under->invoke(null, '/srv/q/app/H.php', '/srv/p', null, false));
        $this->assertNull($under->invoke(null, '/srv/p/../q/H.php', '/srv/p', null, false));
        // Relative base: as stored, or absolute through the base made absolute.
        $this->assertSame('app/H.php', $under->invoke(null, 'p/app/H.php', 'p', '/cwd/p', false));
        $this->assertSame('app/H.php', $under->invoke(null, '/cwd/p/app/H.php', 'p', '/cwd/p', false));
        $this->assertNull($under->invoke(null, '/cwd/p/app/H.php', 'p', null, false));
        $this->assertNull($under->invoke(null, 'other/H.php', 'p', '/cwd/p', false));
        $this->assertNull($under->invoke(null, '/elsewhere/H.php', 'p', '/cwd/p', false));
        // The base '.': every relative path, an absolute one under the cwd.
        $this->assertSame('./app/H.php', $under->invoke(null, './app/H.php', '.', '/cwd', false));
        $this->assertSame('app/H.php', $under->invoke(null, '/cwd/app/H.php', '.', '/cwd', false));
        $this->assertNull($under->invoke(null, '../H.php', '.', '/cwd', false));
        // A drive letter is a root on Windows only.
        $this->assertSame('c:/x.php', $under->invoke(null, 'c:/x.php', '/srv/p', null, false));
        $this->assertNull($under->invoke(null, 'c:/x.php', 'C:\\p', null, true));
        $this->assertSame('app/H.php', $under->invoke(null, 'C:\\p\\app\\H.php', 'C:\\p', null, true));

        $this->assertFalse($absolute->invoke(null, 'c:/x', false));
        $this->assertTrue($absolute->invoke(null, 'c:/x', true));
        $this->assertFalse($absolute->invoke(null, '\\x', false));
        $this->assertTrue($absolute->invoke(null, '\\x', true));
        $this->assertTrue($absolute->invoke(null, '/x', false));

        $this->assertFalse($climbs->invoke(null, 'app/../x', false));
        $this->assertFalse($climbs->invoke(null, './app//x', false));
        $this->assertTrue($climbs->invoke(null, '../x', false));
        $this->assertTrue($climbs->invoke(null, 'app/../../x', false));
        $this->assertFalse($climbs->invoke(null, 'app\\..\\..\\x', false));
        $this->assertTrue($climbs->invoke(null, 'app\\..\\..\\x', true));
    }

    public function testAProjectRelativeDotDotReadingNamingTheBaseCoversNothing(): void
    {
        // '/x/../*' read project-relative is '<base>/x/../*', the base itself:
        // read bare it would be '*', every file.
        $t = $this->resolvedProject();
        mkdir($t . '/proj/x');

        $this->assertExcludesAgree($t . '/proj', ['app'], ['/x/../*'], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php'], [
            $t . '/proj/app/P.php' => false,
        ]);
    }

    /**
     * The realpath of the test directory, holding spellingProject() and the
     * links #186 and #187 name: '<T>/httplink' to '<T>/proj/app/Http' and
     * '<T>/projlink' to '<T>/proj'.
     */
    private function resolvedProject(): string
    {
        $this->spellingProject();
        $t = (string) realpath($this->testDir);

        if (! function_exists('symlink') || ! @symlink($t . '/proj/app/Http', $t . '/httplink') || ! @symlink($t . '/proj', $t . '/projlink')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        return $t;
    }

    /**
     * Configure an analyzer, walk it and assert it yields $kept; and assert
     * isExcludedPath() judges each of $judged as given (true: excluded) on a
     * fresh instance with no walk and on the walked one alike.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $patterns
     * @param  list<string>  $kept
     * @param  array<string, bool>  $judged
     */
    private function assertExcludesAgree(string $base, array $paths, array $patterns, array $kept, array $judged, string $message = ''): JavaScriptFileAnalyzer
    {
        $judge = static fn (JavaScriptFileAnalyzer $analyzer): array => array_map(
            static fn (string $path): bool => $analyzer->keptJavaScript([$path]) === [],
            array_combine(array_keys($judged), array_keys($judged))
        );

        $fresh = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths($paths)->setExcludePatterns($patterns);
        $this->assertSame($judged, $judge($fresh), $message . ' (no walk)');

        $walked = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths($paths)->setExcludePatterns($patterns);
        $this->assertSame($kept, $this->sortedPhpFiles($walked), $message);
        $this->assertSame($judged, $judge($walked), $message . ' (after the walk)');

        return $walked;
    }

    /**
     * @return array<string>
     */
    private function sortedPhpFiles(ConcreteFileAnalyzer $analyzer): array
    {
        $files = $analyzer->getPhpFilesPublic();
        sort($files);

        return $files;
    }

    // =========================================================================
    // Every spelling of a file under the base gets the walk's answer -
    // ShieldCI/analyzers-core#245, #246, #274
    //
    // An absolute exclude was read under a relative base only where its
    // literal part spelled the whole base, and a folded exclude was confirmed
    // on disk only for a path starting with the base as stored, so the same
    // file got another answer from the walk, from isExcludedPath() and from
    // an absolute base; and a folded exclude under the base '.' kept the
    // on-disk answer it got before a chdir().
    // =========================================================================

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function absoluteExcludesAboveTheBase(): array
    {
        return [
            'literal part above the base' => ['%T/*', []],
            'wildcard in a segment of the base' => ['%T/pr?j/app/Http/*', ['app/P.php']],
            'wildcard before the base' => ['%T/*/app/Http/*', ['app/P.php']],
        ];
    }

    /**
     * @param  list<string>  $kept
     */
    #[DataProvider('absoluteExcludesAboveTheBase')]
    public function testAnAbsoluteExcludeAboveARelativeBaseExcludesWhatItDoesUnderTheAbsoluteBase(string $pattern, array $kept): void
    {
        $t = $this->resolvedProject();
        $pattern = str_replace('%T', $t, $pattern);
        $prefixed = static fn (string $prefix): array => array_map(static fn (string $file): string => $prefix . $file, $kept);
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree($t . '/proj', ['app'], [$pattern], $prefixed($t . '/proj/'), [
                $t . '/proj/app/Http/H.php' => true,
                $t . '/proj/app/P.php' => $kept === [],
            ], 'absolute base');
            $this->assertExcludesAgree('proj', ['app'], [$pattern], $prefixed('proj/'), [
                'proj/app/Http/H.php' => true,
                $t . '/proj/app/Http/H.php' => true,
                'proj/app/P.php' => $kept === [],
            ], 'relative base');

            chdir($t . '/proj');
            $this->assertExcludesAgree('.', ['app'], [$pattern], $prefixed('./'), [
                './app/Http/H.php' => true,
                'app/Http/H.php' => true,
                './app/P.php' => $kept === [],
            ], 'the base .');
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeAboveARelativeBaseFollowsAChdir(): void
    {
        $t = $this->resolvedProject();
        $outside = (string) realpath(sys_get_temp_dir());
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$t . '/*']);
            $this->assertSame([], $analyzer->keptJavaScript(['proj/app/P.php']));

            // 'proj' now names '<tmp>/proj', which '<T>/*' does not cover.
            chdir($outside);
            $fresh = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$t . '/*']);
            $this->assertSame(['proj/app/P.php'], $fresh->keptJavaScript(['proj/app/P.php']), 'fresh');
            $this->assertSame(['proj/app/P.php'], $analyzer->keptJavaScript(['proj/app/P.php']), 'same instance');
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeAboveARelativeBaseIsMatchedAgainstTheBaseResolved(): void
    {
        // A relative base holding '..' made absolute against the working
        // directory keeps it ('<T>/other/../proj'): matched there, an exclude
        // naming the working directory or a sibling of the base read its
        // '*' over the '..' and covered every file of the base.
        $t = $this->resolvedProject();
        mkdir($t . '/proj/tools');
        file_put_contents($t . '/proj/tools/T.php', "<?php\n");
        mkdir($t . '/other');
        $paths = ['app', 'tools', 'vendor'];
        $cwd = (string) getcwd();

        try {
            chdir($t . '/other');
            $this->assertExcludesAgree('../proj', $paths, [$t . '/other/*'], ['../proj/app/Http/H.php', '../proj/app/P.php', '../proj/tools/T.php', '../proj/vendor/V.php'], [
                '../proj/app/P.php' => false,
            ], 'a sibling of the base');
            // Above the base, as under the absolute base '<T>/proj'.
            $this->assertExcludesAgree('../proj', $paths, [$t . '/pr?j/app/Http/*'], ['../proj/app/P.php', '../proj/tools/T.php', '../proj/vendor/V.php'], [
                '../proj/app/Http/H.php' => true,
            ], 'above the base');

            chdir($t . '/proj/tools');
            $this->assertExcludesAgree('..', $paths, [$t . '/proj/tools/*'], ['../app/Http/H.php', '../app/P.php', '../vendor/V.php'], [
                '../vendor/V.php' => false,
                '../tools/T.php' => true,
            ], 'the working directory below the base');

            chdir($t . '/proj/app');
            $this->assertExcludesAgree('..', $paths, [$t . '/./proj/app/*'], ['../tools/T.php', '../vendor/V.php'], [
                '../vendor/V.php' => false,
            ], 'a dot segment');
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function absoluteExcludesWithADotSegmentAboveTheBase(): array
    {
        return [
            'out of the base and up' => ['%T/proj/../*'],
            'out of a sibling' => ['%T/other/../*'],
            'two levels' => ['%T/proj/app/../../*'],
            'before a wildcard in the base' => ['%T/proj/../pr?j/app/*'],
        ];
    }

    #[DataProvider('absoluteExcludesWithADotSegmentAboveTheBase')]
    public function testAnAbsoluteExcludeWithADotSegmentAboveTheBaseIsMatchedAsUnderTheAbsoluteBase(string $pattern): void
    {
        // Master matches an absolute base's pathnames lexically, so a '..'
        // in the literal prefix meets none of them; resolved, '<T>/proj/../*'
        // read '<T>/*' and covered every file under a relative base.
        $t = $this->resolvedProject();
        mkdir($t . '/proj/tools');
        file_put_contents($t . '/proj/tools/T.php', "<?php\n");
        mkdir($t . '/other');
        $pattern = str_replace('%T', $t, $pattern);
        $paths = ['app', 'tools', 'vendor'];
        $tails = function (string $base) use ($paths, $pattern): array {
            $analyzer = (new ConcreteFileAnalyzer())->setBasePath($base)->setPaths($paths)->setExcludePatterns([$pattern]);

            return array_map(static fn (string $file): string => substr($file, strlen(rtrim($base, '/')) + 1), $this->sortedPhpFiles($analyzer));
        };
        $expected = $tails($t . '/proj');
        $cwd = (string) getcwd();

        try {
            $this->assertSame(['app/Http/H.php', 'app/P.php', 'tools/T.php', 'vendor/V.php'], $expected);

            foreach (['proj' => $t, '.' => $t . '/proj', '..' => $t . '/proj/app', '../proj' => $t . '/other'] as $base => $dir) {
                chdir($dir);
                $this->assertSame($expected, $tails($base), $base);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteSpellingOfAFileUnderABaseHoldingADotDotIsPlacedUnderIt(): void
    {
        $t = $this->resolvedProject();
        mkdir($t . '/other');
        $cwd = (string) getcwd();

        try {
            chdir($t . '/other');
            $this->assertExcludesAgree('../proj', ['app', 'vendor'], ['vendor/*'], ['../proj/app/Http/H.php', '../proj/app/P.php'], [
                $t . '/proj/vendor/V.php' => true,
                $t . '/proj/app/P.php' => false,
                $t . '/other/vendor/V.php' => false,
            ]);
            $this->assertExcludesAgree('../proj', ['app'], ['/app/Http/*'], ['../proj/app/P.php'], [
                $t . '/proj/app/Http/H.php' => true,
                $t . '/proj/app/P.php' => false,
            ]);

            chdir($t . '/proj/app');
            $this->assertExcludesAgree('..', ['app', 'vendor'], ['vendor/*'], ['../app/Http/H.php', '../app/P.php'], [
                $t . '/proj/vendor/V.php' => true,
                $t . '/proj/app/P.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testABareSpellingUnderTheDotBaseIsJudgedAsTheWalkSpellsIt(): void
    {
        $t = $this->resolvedProject();
        mkdir($t . '/proj/other/vendor', 0777, true);
        $cwd = (string) getcwd();
        chdir($t . '/proj');

        try {
            $this->assertExcludesAgree('.', ['app', 'vendor'], ['*/vendor/*'], ['./app/Http/H.php', './app/P.php'], [
                './vendor/V.php' => true,
                'vendor/V.php' => true,
                'app/P.php' => false,
            ]);
            $this->assertExcludesAgree('.', ['app'], ['*/app/Http/*'], ['./app/P.php'], [
                'app/Http/H.php' => true,
                'app/P.php' => false,
            ]);
            // Only the spelling changes, never the pattern.
            $this->assertExcludesAgree('.', ['app', 'vendor'], ['vendor/*'], ['./app/Http/H.php', './app/P.php'], [
                'vendor/V.php' => true,
                'other/vendor/x.php' => false,
                '../vendor/x.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAnAbsoluteExcludeThroughALinkInsideARelativeBaseToAnAncestorIsNotWidened(): void
    {
        // '<T>/proj/up' links to '<T>': resolved, '<T>/proj/up/*' would read
        // '<T>/*', every file, where the walk never yields a pathname
        // through the link.
        $t = $this->resolvedProject();
        symlink('..', $t . '/proj/up');
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree($t . '/proj', ['app', 'vendor'], [$t . '/proj/up/*'], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php', $t . '/proj/vendor/V.php'], [
                $t . '/proj/app/P.php' => false,
            ], 'absolute base');
            $this->assertExcludesAgree('proj', ['app', 'vendor'], [$t . '/proj/up/*'], ['proj/app/Http/H.php', 'proj/app/P.php', 'proj/vendor/V.php'], [
                $t . '/proj/app/P.php' => false,
                'proj/app/P.php' => false,
            ], 'relative base');

            chdir($t . '/proj/app');
            $this->assertExcludesAgree('..', ['app', 'vendor'], [$t . '/proj/up/*'], ['../app/Http/H.php', '../app/P.php', '../vendor/V.php'], [
                $t . '/proj/app/P.php' => false,
            ], 'a base holding ..');
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function excludesThroughAnInBaseLinkToAnAncestor(): array
    {
        return [
            'a double slash before the base' => ['%T//proj/up/*'],
            'a leading double slash' => ['/%T/proj/up/*'],
            'through a link to the base' => ['%T/projlink/up/*'],
            'the base miscased' => ['%T/PROJ/up/*'],
        ];
    }

    #[DataProvider('excludesThroughAnInBaseLinkToAnAncestor')]
    public function testAnExcludeThroughAnInBaseLinkToAnAncestorIsNotWidenedWhateverTheBaseSpelling(string $pattern): void
    {
        // However the base is spelled, '<base>/up/*' names the link, which
        // the walk never yields a pathname through, never '<T>/*'.
        $t = $this->resolvedProject();
        symlink('..', $t . '/proj/up');
        $pattern = str_replace('%T', $t, $pattern);
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree($t . '/proj', ['app', 'vendor'], [$pattern], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php', $t . '/proj/vendor/V.php'], [
                $t . '/proj/app/P.php' => false,
            ], 'absolute base');
            $this->assertExcludesAgree('proj', ['app', 'vendor'], [$pattern], ['proj/app/Http/H.php', 'proj/app/P.php', 'proj/vendor/V.php'], [
                $t . '/proj/app/P.php' => false,
                'proj/app/P.php' => false,
            ], 'relative base');
        } finally {
            chdir($cwd);
        }
    }

    public function testABaseRelativeSpellingUnderAnAbsoluteBaseIsJudgedAsTheWalkSpellsIt(): void
    {
        // The walk matches '*' + '/vendor/*' and '<T>/*' against the
        // pathname '<base>/...', which a consumer's 'vendor/V.php' did not
        // spell.
        $t = $this->resolvedProject();
        mkdir($t . '/proj/other/vendor', 0777, true);
        mkdir($t . '/other/vendor', 0777, true);
        $base = $t . '/proj';

        $this->assertExcludesAgree($base, ['app', 'vendor'], ['*/vendor/*'], [$base . '/app/Http/H.php', $base . '/app/P.php'], [
            './vendor/V.php' => true,
            'vendor/V.php' => true,
            'app/P.php' => false,
        ]);
        // Only the spelling changes, never the pattern, and only for a path
        // under the base.
        $this->assertExcludesAgree($base, ['app', 'vendor'], ['vendor/*'], [$base . '/app/Http/H.php', $base . '/app/P.php'], [
            'vendor/V.php' => true,
            'other/vendor/x.php' => false,
            '../vendor/x.php' => false,
            $t . '/other/vendor/V.php' => false,
        ]);
        $this->assertExcludesAgree($base, ['app'], [$t . '/proj/*/vendor/*'], [$base . '/app/Http/H.php', $base . '/app/P.php'], [
            'other/vendor/x.php' => true,
            '../vendor/x.php' => false,
            $t . '/other/vendor/V.php' => false,
        ]);
    }

    public function testABaseRelativeSpellingUnderAnAbsoluteBaseMeetsAnExcludeAboveTheBase(): void
    {
        $t = $this->resolvedProject();
        $base = $t . '/proj';

        $this->assertExcludesAgree($base, ['app'], [$t . '/*'], [], [
            $base . '/app/P.php' => true,
            'app/P.php' => true,
        ]);
        $this->assertExcludesAgree($base, ['app'], [$t . '/pr?j/app/Http/*'], [$base . '/app/P.php'], [
            'app/Http/H.php' => true,
            'app/P.php' => false,
        ]);
    }

    public function testOnlyAnAbsoluteExcludeIsMatchedAgainstTheBaseMadeAbsolute(): void
    {
        // A relative exclude led by '*' meets every segment of an absolute
        // base's pathname, so '*/<T's name>/*' covers every file under the
        // base '<T>/proj'. Under the relative base 'proj' it never met the
        // working directory's segments, and still does not; nor does an
        // absolute exclude naming somewhere else.
        $t = $this->resolvedProject();
        $all = ['proj/app/Http/H.php', 'proj/app/P.php'];
        $cwd = (string) getcwd();
        chdir($t);

        try {
            foreach (['*/' . basename($t) . '/*', $t . '/other/*', $t . '/proj/routes/*', $t . '/pro/*'] as $pattern) {
                $this->assertExcludesAgree('proj', ['app'], [$pattern], $all, [
                    'proj/app/Http/H.php' => false,
                    $t . '/proj/app/Http/H.php' => str_starts_with($pattern, '*'),
                ], $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testALeadingSlashExcludeCoversAnAbsoluteSpellingUnderARelativeBase(): void
    {
        $t = $this->resolvedProject();
        $cwd = (string) getcwd();
        chdir($t);

        try {
            $this->assertExcludesAgree('proj', ['app'], ['/app/Http/*'], ['proj/app/P.php'], [
                'proj/app/Http/H.php' => true,
                $t . '/proj/app/Http/H.php' => true,
                $t . '/proj/app/P.php' => false,
                $t . '/other/app/Http/H.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAFoldedExcludeCoversEverySpellingOfAFileUnderTheBase(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $t = $this->resolvedProject();
        mkdir($t . '/proj/app/Http/sub');
        file_put_contents($t . '/proj/app/Http/sub/S.php', "<?php\n");
        $cwd = (string) getcwd();
        chdir($t);

        try {
            // As written, and read project-relative (#131).
            foreach (['app/?ttp/SUB/*', '/app/?ttp/SUB/*'] as $pattern) {
                $this->assertExcludesAgree('proj', ['app'], [$pattern], ['proj/app/Http/H.php', 'proj/app/P.php'], [
                    'proj/app/Http/sub/S.php' => true,
                    $t . '/proj/app/Http/sub/S.php' => true,
                    $t . '/proj/app/Http/H.php' => false,
                ], $pattern . ' under a relative base');
            }

            $this->assertExcludesAgree($t . '/proj', ['app'], ['app/?ttp/SUB/*'], [$t . '/proj/app/Http/H.php', $t . '/proj/app/P.php'], [
                $t . '/proj/app/Http/sub/S.php' => true,
                'app/Http/sub/S.php' => true,
                'app/Http/H.php' => false,
            ], 'absolute base');

            chdir($t . '/proj');

            foreach (['?pp/HTTP/*', $t . '/projlink/*/HTTP/*'] as $pattern) {
                $this->assertExcludesAgree('.', ['app'], [$pattern], ['./app/P.php'], [
                    './app/Http/H.php' => true,
                    'app/Http/H.php' => true,
                    'app/Http/sub/S.php' => true,
                    'app/P.php' => false,
                ], $pattern . ' under the base .');
            }
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foldedExcludesUnderTheDotBase(): array
    {
        return [
            'directory' => ['*/HTTP/*'],
            'file' => ['*/HTTP/x.php'],
        ];
    }

    #[DataProvider('foldedExcludesUnderTheDotBase')]
    public function testAFoldedExcludeUnderTheDotBaseFollowsAChdir(string $pattern): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $t = (string) realpath($this->testDir);
        mkdir($t . '/without/other', 0777, true);
        file_put_contents($t . '/without/other/y.php', "<?php\n");
        mkdir($t . '/with/app/Http', 0777, true);
        file_put_contents($t . '/with/app/Http/x.php', "<?php\n");
        $judged = ['./app/http/x.php'];
        $cwd = (string) getcwd();
        chdir($t . '/without');

        try {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('.')->setExcludePatterns([$pattern]);
            $this->assertSame($judged, $analyzer->keptJavaScript($judged));

            chdir($t . '/with');
            $fresh = (new JavaScriptFileAnalyzer())->setBasePath('.')->setExcludePatterns([$pattern]);
            $this->assertSame([], $fresh->keptJavaScript($judged), 'fresh');
            $this->assertSame([], $analyzer->keptJavaScript($judged), 'same instance');

            chdir($t . '/without');
            $this->assertSame($judged, $analyzer->keptJavaScript($judged), 'same instance, back');
        } finally {
            chdir($cwd);
        }
    }

    // =========================================================================
    // An absolute exclude spelled through a link to the working directory or
    // a folder above it applies under a relative base -
    // ShieldCI/analyzers-core#303
    //
    // Under a relative base an absolute exclude is matched against the base
    // resolved, as getcwd() answers it, so one spelled through the link the
    // working directory was entered by excluded nothing.
    // =========================================================================

    /**
     * <T>/real/w/proj, a project in the working directory <T>/real/w, and
     * <T>/link to <T>/real.
     */
    private function linkedWorkingDirectory(): string
    {
        $t = $this->resolvedProject();
        mkdir($t . '/real/w/other', 0777, true);
        mkdir($t . '/data');
        rename($t . '/proj', $t . '/real/w/proj');
        symlink($t . '/real', $t . '/link');

        return $t;
    }

    /**
     * @return array<string, array{string, bool, 2?: array<string, string>}>
     */
    public static function excludesThroughALinkAboveARelativeBase(): array
    {
        $up = ['real/w/proj/up' => '..'];
        $link = ['real/w/projlink' => 'proj'];
        $other = ['real/w/other/up' => '..'];
        $loop = ['real/w/side' => '%T/data', 'data/back' => '%T/real/w'];

        return [
            // Read through the link.
            'the working directory' => ['%T/link/w/*', true],
            'above the working directory' => ['%T/link/*', true],
            'a double slash' => ['%T//link//w/*', true],
            'a dot segment' => ['%T/link/./w/*', true],
            'a wildcard before the base' => ['%T/link/*/proj/app/*', true],
            'a link to the working directory' => ['%T/wlink/*', true, ['wlink' => '%T/real/w']],
            'a relative link' => ['%T/wlink/*', true, ['wlink' => 'real/w']],
            'a link to a link' => ['%T/wlink/*', true, ['wlink' => 'link/w']],
            'two links' => ['%T/link/wlink/*', true, ['real/wlink' => 'w']],
            'a link in another folder' => ['%T/data/wlink/*', true, ['data/wlink' => '../real/w']],
            // Already read before #303: no link, or one to the base.
            'no link' => ['%T/real/w/*', true],
            'a link to the base' => ['%T/plink/*', true, ['plink' => '%T/real/w/proj']],
            // A link back up.
            'up from the base' => ['%T/real/w/proj/up/*', false, $up],
            'up from the base through the link' => ['%T/link/w/proj/up/*', false, $up],
            'up from the base miscased' => ['%T/real/w/PROJ/up/*', false, $up],
            'up from the base after a double slash' => ['%T/real/w//proj/up/*', false, $up],
            'up from a link to the base' => ['%T/real/w/projlink/up/*', false, $up + $link],
            'up from a sibling' => ['%T/real/w/other/up/*', false, $other],
            'up from a sibling through the link' => ['%T/link/w/other/up/*', false, $other],
            'up and down again' => ['%T/real/w/other/up/wlink/*', false, $other + ['real/w/wlink' => '../w']],
            'up by two levels' => ['%T/real/w/other/up/*', false, ['real/w/other/up' => '%T/real']],
            'to its own folder' => ['%T/real/w/cur/*', false, ['real/w/cur' => '.']],
            'to the root' => ['%T/rootlink/*', false, ['rootlink' => '/']],
            'aside and back' => ['%T/real/w/side/back/*', false, $loop],
            'aside and back through the link' => ['%T/link/w/side/back/*', false, $loop],
            'aside and back above' => ['%T/real/w/side/back/w/*', false, ['data/back' => '%T/real'] + $loop],
            'a dot-dot segment' => ['%T/link/w/../*', false],
            // Links elsewhere, and nothing to read.
            'a link to an unrelated folder' => ['%T/away/*', false, ['away' => 'data']],
            'another folder below the link' => ['%T/link/w/other/*', false],
            'a missing folder below the link' => ['%T/link/w/none/*', false],
            'the link and no wildcard' => ['%T/link/w', false],
            'the link as a directory' => ['%T/link/w/', false],
            'a NUL byte' => ["%T/link/w\0/*", false],
        ];
    }

    /**
     * @param  array<string, string>  $links
     */
    #[DataProvider('excludesThroughALinkAboveARelativeBase')]
    public function testAnExcludeThroughALinkAboveARelativeBaseAppliesUnlessTheLinkLeadsBackUp(string $pattern, bool $excluded, array $links = []): void
    {
        $t = $this->linkedWorkingDirectory();
        $pattern = str_replace('%T', $t, $pattern);

        foreach ($links as $link => $target) {
            symlink(str_replace('%T', $t, $target), $t . '/' . $link);
        }

        $cwd = (string) getcwd();

        try {
            foreach (['proj' => 'real/w', '.' => 'real/w/proj', '../w/proj' => 'real/w'] as $base => $dir) {
                chdir($t . '/' . $dir);
                $this->assertExcludesAgree($base, ['app'], [$pattern], $excluded ? [] : [$base . '/app/Http/H.php', $base . '/app/P.php'], [
                    $base . '/app/P.php' => $excluded,
                    $t . '/real/w/proj/app/P.php' => $excluded,
                    $t . '/elsewhere/P.php' => false,
                ], 'base ' . $base);
            }
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @return array<string, array{string, bool, array<string, string>, 3?: string}>
     */
    public static function excludesThroughALinkBesideTheWorkingDirectory(): array
    {
        $vendor = ['real/w/vendor/x' => '../packages'];
        $direct = ['real/w/x' => 'packages'];

        return [
            // A link in the working directory or below it is not followed.
            'in a folder of the working directory' => ['%T/real/w/vendor/x/*', false, $vendor],
            'in a folder of it, through the link' => ['%T/link/w/vendor/x/*', false, $vendor],
            'in a folder of it, through a link to it' => ['%T/wlink/vendor/x/*', false, ['wlink' => 'real/w'] + $vendor],
            'in a folder of it, miscased' => ['%T/real/W/vendor/x/*', false, $vendor],
            'in a folder of it, then a wildcard in the base' => ['%T/real/w/vendor/x/ap?/*', false, $vendor],
            'in the working directory' => ['%T/real/w/x/*', false, $direct],
            'in the working directory, through the link' => ['%T/link/w/x/*', false, $direct],
            'out of the working directory and back below it' => ['%T/real/w/x/in/*', false, ['real/w/x' => '%T/data', 'data/in' => '%T/real/w/packages']],
            'to the folder of a base outside it' => ['%T/real/w/x/*', false, ['real/w/x' => '../other'], '../other/proj'],
            'to the folder of a base outside it, through the link' => ['%T/link/w/x/*', false, ['real/w/x' => '../other'], '../other/proj'],
            // One outside it is, wherever above the base it leads.
            'outside it, to a folder between it and the base' => ['%T/alias/*', true, ['alias' => 'real/w/packages']],
            'outside it, then a folder of it' => ['%T/link/w/packages/*', true, []],
            'outside it, to it by way of another folder' => ['%T/side/back/*', true, ['side' => 'data', 'data/back' => '%T/real/w']],
            'outside it, to the folder of a base outside it' => ['%T/link/other/*', true, [], '../other/proj'],
            'beside it, to the folder of a base outside it' => ['%T/real/x/*', true, ['real/x' => 'other'], '../other/proj'],
            'outside it, back up' => ['%T/real/up/*', false, ['real/up' => '..']],
            'outside it, aside and back' => ['%T/side/back/*', false, ['side' => 'data', 'data/back' => '%T']],
        ];
    }

    /**
     * @param  array<string, string>  $links
     */
    #[DataProvider('excludesThroughALinkBesideTheWorkingDirectory')]
    public function testAnExcludeThroughALinkInTheWorkingDirectoryIsNotReadAboveTheBase(string $pattern, bool $excluded, array $links, string $base = 'packages/app'): void
    {
        // A workspace links its packages from 'vendor' or 'node_modules': an
        // exclude of the link names the link, not the project it leads to.
        $t = $this->linkedWorkingDirectory();

        foreach (['real/w/packages/app', 'real/other/proj', 'real/w/vendor'] as $dir) {
            mkdir($t . '/' . $dir, 0777, true);
            file_put_contents($t . '/' . $dir . '/P.php', "<?php\n");
        }

        foreach ($links as $link => $target) {
            symlink(str_replace('%T', $t, $target), $t . '/' . $link);
        }

        $cwd = (string) getcwd();
        chdir($t . '/real/w');

        try {
            $this->assertExcludesAgree($base, ['.'], [str_replace('%T', $t, $pattern)], $excluded ? [] : [$base . '/P.php'], [
                $base . '/P.php' => $excluded,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAnExcludeThroughALinkIsNotReadWhereTheWorkingDirectoryCannotBeResolved(): void
    {
        $t = $this->linkedWorkingDirectory();
        // Every folder of the pattern resolves; only '/usr' is refused.
        $root = '/' . explode('/', $t)[1];
        $base = '..' . $t . '/real/w/proj';
        $cwd = (string) getcwd();
        chdir('/usr');
        ini_set('open_basedir', implode(PATH_SEPARATOR, [dirname(__DIR__, 3), $root]));

        try {
            $this->assertExcludesAgree($base, ['app'], [$t . '/link/w/*'], [$base . '/app/Http/H.php', $base . '/app/P.php'], [
                $base . '/app/P.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function excludesOfOneFolderThroughALink(): array
    {
        return [
            'wildcard in the base' => ['%T/link/w/pr?j/app/Http/*'],
            'wildcard above the base' => ['%T/link/?/proj/app/Http/*'],
            // Read before #303, through the base.
            'the whole base' => ['%T/link/w/proj/app/Htt?/*'],
            'a link to the base' => ['%T/plink/app/Htt?/*'],
        ];
    }

    #[DataProvider('excludesOfOneFolderThroughALink')]
    public function testAnExcludeThroughALinkAboveARelativeBaseCoversOnlyWhatItNames(string $pattern): void
    {
        $t = $this->linkedWorkingDirectory();
        symlink($t . '/real/w/proj', $t . '/plink');
        $cwd = (string) getcwd();
        chdir($t . '/real/w');

        try {
            $this->assertExcludesAgree('proj', ['app'], [str_replace('%T', $t, $pattern)], ['proj/app/P.php'], [
                'proj/app/Http/H.php' => true,
                $t . '/real/w/proj/app/Http/H.php' => true,
                'proj/app/P.php' => false,
            ]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAnExcludeThroughALinkAboveAnAbsoluteBaseIsMatchedAsWritten(): void
    {
        $t = $this->linkedWorkingDirectory();
        $base = $t . '/real/w/proj';

        $this->assertExcludesAgree($base, ['app'], [$t . '/link/w/*'], [$base . '/app/Http/H.php', $base . '/app/P.php'], [
            $base . '/app/P.php' => false,
        ]);
        $this->assertExcludesAgree($t . '/link/w/proj', ['app'], [$t . '/link/w/*'], [], [
            $t . '/link/w/proj/app/P.php' => true,
        ]);
    }

    public function testAnAbsoluteExcludeWithNoLiteralSegmentCoversNothingUnderARelativeBase(): void
    {
        $t = $this->linkedWorkingDirectory();
        $cwd = (string) getcwd();
        chdir($t . '/real/w');

        try {
            foreach (['/*', '/*/app/*'] as $pattern) {
                $this->assertExcludesAgree('proj', ['app'], [$pattern], ['proj/app/Http/H.php', 'proj/app/P.php'], ['proj/app/P.php' => false], $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testAMiscasedExcludeThroughALinkAboveARelativeBaseApplies(): void
    {
        $this->requireCaseInsensitiveFilesystem();
        $t = $this->linkedWorkingDirectory();
        $cwd = (string) getcwd();
        chdir($t . '/real/w');

        try {
            foreach (['/LINK/w/*', '/link/W/*'] as $pattern) {
                $this->assertExcludesAgree('proj', ['app'], [$t . $pattern], [], ['proj/app/P.php' => true], $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    public function testAnExcludeThroughALinkToAFolderNamedWithAWildcardIsNotRead(): void
    {
        // Written into the pattern, the '*' of the folder's name would match
        // as a wildcard.
        $t = $this->linkedWorkingDirectory();
        mkdir($t . '/a*b/x/b/proj', 0777, true);
        file_put_contents($t . '/a*b/x/b/proj/P.php', "<?php\n");
        symlink($t . '/a*b', $t . '/starlink');
        $cwd = (string) getcwd();
        chdir($t . '/a*b/x/b');

        try {
            $this->assertExcludesAgree('proj', ['.'], [$t . '/starlink/pro?/*'], ['proj/P.php'], ['proj/P.php' => false]);
        } finally {
            chdir($cwd);
        }
    }

    public function testAnExcludeThroughALinkAboveARelativeBaseFollowsAChdir(): void
    {
        $t = $this->linkedWorkingDirectory();
        $pattern = $t . '/link/w/*';
        $cwd = (string) getcwd();
        chdir($t . '/real/w');

        try {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath('proj')->setExcludePatterns([$pattern]);
            $this->assertSame([], $analyzer->keptJavaScript(['proj/app/P.php']));

            mkdir($t . '/data/proj');
            chdir($t . '/data');
            $this->assertSame(['proj/app/P.php'], $analyzer->keptJavaScript(['proj/app/P.php']));

            chdir($t . '/real/w');
            $this->assertSame([], $analyzer->keptJavaScript(['proj/app/P.php']), 'back');
        } finally {
            chdir($cwd);
        }
    }

    /**
     * @return array<string, array{string, bool, array<string, string>, 3?: string}>
     */
    public static function absoluteExcludesUnderANarrowOpenBasedir(): array
    {
        $packages = ['real/w/vendor/s' => '%T/data', 'data/back' => '%T/real/w/packages'];

        return [
            'the working directory resolved' => ['%T/real/w/*', true, []],
            'through a link to it' => ['%T/link/w/*', false, []],
            'through a refused link below it' => ['%T/real/w/vendor/s/back/*', false, $packages, 'packages/app'],
            'through a miscased link into it' => ['%T/mis/x/*', false, ['mis' => '%T/real/W/vendor', 'real/w/vendor/x' => '%T/real/w/packages'], 'packages/app'],
            'through a refused link back up' => ['%T/real/up/real/w/*', false, ['real/up' => '..']],
            'through a refused link aside and back' => ['%T/data/self/link/w/*', false, ['data/self' => '%T']],
        ];
    }

    /**
     * A refused folder cannot be told from a refused link, so no link is
     * followed past one. Run in a plain subprocess: PHPUnit's own child has
     * to reach the temp dir, which open_basedir refuses here.
     *
     * @param  array<string, string>  $links
     */
    #[DataProvider('absoluteExcludesUnderANarrowOpenBasedir')]
    public function testAnExcludeThroughALinkIsNotReadWhereOpenBasedirRefusesAFolderAboveIt(string $pattern, bool $excluded, array $links, string $base = 'proj'): void
    {
        $t = $this->linkedWorkingDirectory();

        mkdir($t . '/real/w/packages/app/app', 0777, true);
        mkdir($t . '/real/w/vendor');
        file_put_contents($t . '/real/w/packages/app/app/P.php', "<?php\n");
        unlink($t . '/real/w/proj/app/Http/H.php');

        foreach ($links as $link => $target) {
            symlink(str_replace('%T', $t, $target), $t . '/' . $link);
        }

        $probe = $t . '/real/w/probe.php';
        file_put_contents($probe, <<<'PHP'
            <?php
            require $argv[1] . '/vendor/autoload.php';

            chdir(__DIR__);
            $probe = new class () extends ShieldCI\AnalyzersCore\Abstracts\AbstractFileAnalyzer {
                protected function metadata(): ShieldCI\AnalyzersCore\ValueObjects\AnalyzerMetadata
                {
                    return new ShieldCI\AnalyzersCore\ValueObjects\AnalyzerMetadata('probe', 'Probe', 'Probe', ShieldCI\AnalyzersCore\Enums\Category::Security, ShieldCI\AnalyzersCore\Enums\Severity::Low);
                }

                protected function runAnalysis(): ShieldCI\AnalyzersCore\Contracts\ResultInterface
                {
                    return $this->passed('ok');
                }

                public function scan(string $base, string $pattern): array
                {
                    return $this->setBasePath($base)->setPaths(['app'])->setExcludePatterns([$pattern])->getPhpFiles();
                }
            };

            $warnings = [];
            set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            });
            $files = $probe->scan($argv[2], $argv[3]);

            echo 'SHIELDCI-PROBE ' . json_encode([$files, $warnings]) . "\n";
            PHP);
        $repo = dirname(__DIR__, 3);

        exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d', 'open_basedir=' . $repo . PATH_SEPARATOR . $t . '/real/w',
            '-d', 'auto_prepend_file=',
            '-d', 'xdebug.mode=off',
            '-d', 'display_startup_errors=0',
            $probe, $repo, $base, str_replace('%T', $t, $pattern),
        ])) . ' 2>&1', $lines);

        $this->assertContains('SHIELDCI-PROBE ' . json_encode([$excluded ? [] : [$base . '/app/P.php'], []]), $lines, implode("\n", $lines));
    }

    public function testAnExcludeThroughALinkToTheDataVolumeIsNotReadAsAFolderAboveTheLink(): void
    {
        // macOS shows '/private' at '/System/Volumes/Data/private' too, with
        // no link between them.
        $data = '/System/Volumes/Data';
        $t = $this->linkedWorkingDirectory();

        if (! str_starts_with($t, '/private/') || ! is_dir($data . $t) || fileinode($data . '/private') !== fileinode('/private')) {
            $this->markTestSkipped('needs a temp dir macOS also shows below ' . $data);
        }

        symlink($data, $t . '/fl');
        $cwd = (string) getcwd();
        chdir($t . '/real/w');

        try {
            foreach (['/private/*', $t . '/*'] as $pattern) {
                $this->assertExcludesAgree('proj', ['app'], [$t . '/fl' . $pattern], ['proj/app/Http/H.php', 'proj/app/P.php'], [
                    'proj/app/P.php' => false,
                ], $pattern);
            }
        } finally {
            chdir($cwd);
        }
    }

    // =========================================================================
    // Hard-linked spellings below an unlistable directory -
    // ShieldCI/analyzers-core#193, #194
    //
    // Case variants of a hard-linked file were folded only once a lettered
    // directory between the mount point and the file answered for the
    // volume, and only across ASCII case: Unicode case and NFC/NFD variants
    // of such a file were walked twice, below 0111 and, for Unicode case,
    // below a listable directory as well.
    // =========================================================================

    public function testMoreCaseSpellingsOfAFileThanItHasLinksProveItsDirectoryFoldsCase(): void
    {
        // Each name a directory holds counts in st_nlink, so where more
        // distinct case spellings than that reach the file, some of them are
        // one name: the directory folds case (#193). Runs on any volume.
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'linksFoldCase');
        $dir = $this->testDir . '/src';
        $insensitive = $this->isCaseInsensitiveFilesystem();
        file_put_contents($dir . '/X.php', "<?php\n");

        if (! @link($dir . '/X.php', $dir . '/twin.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $stat = lstat($dir . '/X.php');
        $this->assertIsArray($stat);
        $this->assertSame(2, $stat['nlink']);
        $this->assertSame($insensitive, $method->invoke(null, $dir, ['x.php'], $stat));
        $this->assertSame($insensitive, $method->invoke(null, $dir, ['X.php'], $stat));

        // A name's Unicode letters count too, after its ASCII ones.
        $name = "\u{E9}\u{E9}1";
        file_put_contents($dir . '/' . $name, "<?php\n");
        link($dir . '/' . $name, $dir . '/twin1');
        $unicode = lstat($dir . '/' . $name) ?: [];
        $this->assertSame($insensitive && file_exists($dir . "/\u{C9}\u{C9}1"), $method->invoke(null, $dir, [$name], $unicode));
        // Without mbstring, or in a name that is not UTF-8, only ASCII
        // letters are changed: too few spellings to tell.
        $this->assertFalse($method->invoke(null, $dir, [$name], $unicode, false));
        $this->assertFalse($method->invoke(null, $dir, ["\xE9\xE91"], $unicode));
        // A letter whose other case is not one character is left as it is
        // ('ß' uppercases to 'SS', which APFS would reach); a titlecase
        // letter counts both its other cases ('ǅ' to 'Ǆ' and 'ǆ').
        file_put_contents($dir . "/\u{DF}", '');
        $this->assertFalse($method->invoke(null, $dir, ["\u{DF}"], lstat($dir . "/\u{DF}") ?: []));
        file_put_contents($dir . "/\u{1C5}", '');
        $title = lstat($dir . "/\u{1C5}") ?: [];
        $this->assertSame($insensitive && file_exists($dir . "/\u{1C6}"), $method->invoke(null, $dir, ["\u{1C5}"], ['nlink' => 2] + $title));
        $this->assertFalse($method->invoke(null, $dir, ["\u{1C5}"], ['nlink' => 3] + $title));

        // Too few spellings for the links: 'x' has two, its file two links.
        $this->assertFalse($method->invoke(null, $dir, ['x'], $stat));
        // An inode of 0 tells nothing, no link count proves nothing, and a
        // spelling that names nothing answers no however many links.
        $this->assertFalse($method->invoke(null, $dir, ['x.php'], ['ino' => 0] + $stat));
        $this->assertFalse($method->invoke(null, $dir, ['x.php'], ['nlink' => 0] + $stat));
        $this->assertFalse($method->invoke(null, $dir, ['abcdefghij.php'], ['nlink' => 31] + $stat));
        // Spellings that reach another file prove nothing about this one.
        $this->assertFalse($method->invoke(null, $dir, ['x.php'], ['nlink' => 1] + (lstat($dir . '/File1.php') ?: [])));
    }

    public function testHardLinkedCaseVariantsFoldByTheirLinkCountWhereNoDirectoryNameTellsTheCase(): void
    {
        // $folds stands in for a volume with no lettered directory below its
        // mount point ('/Volumes/ci/123456/2'), where foldsCase() answers no
        // (#193). The file's own case spellings answer instead.
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/X.php', "<?php\n");

        if (! @link($project . '/app/X.php', $project . '/app/twin.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($project . '/app', 0111);
        $no = static fn (string $dir): bool => false;
        $stat = lstat($project . '/app/X.php') ?: [];
        $spelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'unlistedSpelling');
        $analyzer = new ConcreteFileAnalyzer();

        $this->assertSame('X.php', $spelling->invoke($analyzer, $project . '/app', 'X.php', $stat, true, $no));
        $this->assertSame('X.php', $spelling->invoke($analyzer, $project . '/app', 'x.php', $stat, true, $no));
        // A second link is still its own name.
        $this->assertSame('twin.php', $spelling->invoke($analyzer, $project . '/app', 'twin.php', $stat, true, $no));

        // Excludes follow the walk (sameName()).
        $sameName = new \ReflectionMethod(AbstractFileAnalyzer::class, 'sameName');
        $this->assertTrue($sameName->invoke(new ConcreteFileAnalyzer(), $project . '/app', 'x.php', 'X.php', $no));
        $this->assertTrue($sameName->invoke(new ConcreteFileAnalyzer(), $project . '/app', 'X.php', 'x.php', $no));
    }

    public function testHardLinkedCaseVariantsOnACaseInsensitiveImageWithNoLetteredDirectoryYieldOnce(): void
    {
        // The real volume behind the $folds seam above: a case-insensitive
        // APFS image mounted at '<T>/mnt', so no directory between its mount
        // point and the file has a letter (#193). macOS with hdiutil only;
        // CI cannot attach an image, and the seam covers the code.
        if (PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/hdiutil')) {
            $this->markTestSkipped('needs hdiutil (macOS) to attach a disk image');
        }

        $image = $this->testDir . '/ci.dmg';
        $mount = $this->testDir . '/mnt';
        mkdir($mount);
        exec('/usr/bin/hdiutil create -quiet -size 4m -fs APFS -volname ci193 -layout NONE ' . escapeshellarg($image) . ' 2>&1', $out, $created);
        exec('/usr/bin/hdiutil attach -quiet -nobrowse -mountpoint ' . escapeshellarg($mount) . ' ' . escapeshellarg($image) . ' 2>&1', $out, $attached);

        if ($created !== 0 || $attached !== 0) {
            $this->markTestSkipped('hdiutil could not attach an image here: ' . implode(' ', $out));
        }

        try {
            $base = $mount . '/123456';
            mkdir($base . '/2', 0777, true);
            file_put_contents($base . '/2/X.php', "<?php\n");
            link($base . '/2/X.php', $base . '/2/twin.php');
            file_put_contents($mount . '/R.php', "<?php\n");
            link($mount . '/R.php', $mount . '/twin.php');
            chmod($base . '/2', 0111);

            $walk = static fn (string $base, array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$base . '/2/X.php'], $walk($base, ['2/X.php', '2/x.php']));
            $this->assertSame([$base . '/2/X.php', $base . '/2/twin.php'], $walk($base, ['2/X.php', '2/x.php', '2/twin.php']));
            $this->assertSame([], $walk($base, ['2/X.php'], ['*/x.php']));
            $fresh = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths(['2/X.php'])->setExcludePatterns(['*/x.php']);
            $this->assertSame([], $fresh->keptJavaScript([$base . '/2/X.php']));

            // A titlecase name with 7 more links: the walk and an exclude
            // ask about different spellings and must agree.
            $d = $base . '/4';
            mkdir($d);
            file_put_contents($d . "/\u{1C5}.php", "<?php\n");

            for ($i = 1; $i <= 7; $i++) {
                link($d . "/\u{1C5}.php", $d . "/l{$i}.php");
            }

            chmod($d, 0111);
            $this->assertSame([$d . "/\u{1C5}.php"], $walk($base, ["4/\u{1C5}.php", "4/\u{1C4}.php"]));
            $this->assertSame([], $walk($base, ["4/\u{1C5}.php", "4/\u{1C4}.php"], ["*/\u{1C5}.PHP"]));

            chmod($mount, 0111);
            $this->assertSame([$mount . '/R.php'], $walk($mount, ['R.php', 'r.php']));
        } finally {
            @chmod($mount, 0755);
            @chmod($mount . '/123456/2', 0755);
            @chmod($mount . '/123456/4', 0755);
            exec('/usr/bin/hdiutil detach -quiet -force ' . escapeshellarg($mount) . ' 2>&1');
        }
    }

    public function testTheWalkAndAnExcludeAgreeWhoseSpellingsHaveFewerCaseVariants(): void
    {
        // 'ǅ.php' (titlecase U+01C5) with 7 more links: the walk asks about
        // 'Ǆ.php', an exclude 'ǅ.PHP' about 'ǅ.php'. Each must reach
        // nlink + 1 = 9 case spellings, so the titlecase letter counts both
        // its other cases, and each caller tries both spellings of its
        // pair; otherwise the walk folded what its exclude kept. $folds
        // stands in for a volume with no lettered directory (#193).
        $this->requireCaseInsensitiveFilesystem();
        $project = $this->unreadableProject();
        $app = $project . '/app';
        file_put_contents($app . "/\u{1C5}.php", "<?php\n");

        for ($i = 1; $i <= 7; $i++) {
            if (! @link($app . "/\u{1C5}.php", $app . "/l{$i}.php")) {
                $this->markTestSkipped('link() is not available here');
            }
        }

        if (! file_exists($app . "/\u{1C4}.php")) {
            $this->markTestSkipped('needs a volume that folds Unicode case (APFS)');
        }

        $this->lock($app, 0111);
        $no = static fn (string $dir): bool => false;
        $stat = lstat($app . "/\u{1C5}.php");
        $this->assertIsArray($stat);
        $this->assertSame(8, $stat['nlink']);
        $spelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'unlistedSpelling');
        $analyzer = new ConcreteFileAnalyzer();
        $this->assertSame("\u{1C5}.php", $spelling->invoke($analyzer, $app, "\u{1C5}.php", $stat, true, $no));
        $this->assertSame("\u{1C5}.php", $spelling->invoke($analyzer, $app, "\u{1C4}.php", $stat, true, $no));

        $sameName = new \ReflectionMethod(AbstractFileAnalyzer::class, 'sameName');
        $this->assertTrue($sameName->invoke(new ConcreteFileAnalyzer(), $app, "\u{1C5}.PHP", "\u{1C5}.php", $no));
        $this->assertTrue($sameName->invoke(new ConcreteFileAnalyzer(), $app, "\u{1C4}.php", "\u{1C5}.php", $no));

        // Either spelling of a pair proves it: 'X' has too few case
        // spellings for two links, 'x.php' enough.
        $links = new \ReflectionMethod(AbstractFileAnalyzer::class, 'linksFoldCase');
        $two = ['nlink' => 2] + $stat;
        $this->assertTrue($links->invoke(null, $app, ["\u{1C5}.PHP"], $stat));
        $this->assertFalse($links->invoke(null, $app, ['X'], $two));
        $this->assertTrue($links->invoke(null, $app, ['X', "\u{1C5}.php"], $two));
    }

    public function testCaseVariantHardLinksStayApartByTheirLinkCountWhereNamesKeepCase(): void
    {
        // The true positive: 'X.php' and 'x.php' are two links on a
        // case-sensitive volume, and 'X.Php' names nothing there.
        $project = $this->caseSensitiveHardLinks('X.php', 'x.php');
        $no = static fn (string $dir): bool => false;
        $stat = lstat($project . '/app/X.php') ?: [];
        $spelling = new \ReflectionMethod(AbstractFileAnalyzer::class, 'unlistedSpelling');
        $analyzer = new ConcreteFileAnalyzer();

        $this->assertSame('X.php', $spelling->invoke($analyzer, $project . '/app', 'X.php', $stat, true, $no));
        $this->assertSame('x.php', $spelling->invoke($analyzer, $project . '/app', 'x.php', $stat, true, $no));

        $sameName = new \ReflectionMethod(AbstractFileAnalyzer::class, 'sameName');
        $this->assertFalse($sameName->invoke(new ConcreteFileAnalyzer(), $project . '/app', 'x.php', 'X.php', $no));
        $this->assertSame(
            [$project . '/app/X.php', $project . '/app/x.php'],
            $this->caseAnalyzer(['app/X.php', 'app/x.php'])->getPhpFilesPublic()
        );
    }

    public function testNormalisationVariantsOfAHardLinkedFileBelowAnUnlistableDirectoryYieldOnce(): void
    {
        // On a volume that folds case, NFC and NFD spellings of a
        // hard-linked file are one name (#194).
        $project = $this->unreadableProject();
        $nfc = "caf\u{E9}.php";
        $nfd = "cafe\u{301}.php";
        file_put_contents($project . '/app/' . $nfc, "<?php\n");

        if (! file_exists($project . '/app/' . $nfd) || ! $this->isCaseInsensitiveFilesystem()) {
            $this->markTestSkipped('needs a volume that folds case and normalisation (APFS)');
        }

        if (! @link($project . '/app/' . $nfc, $project . '/app/l1.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($project . '/app', 0111);

        $this->assertSame([$project . '/app/' . $nfc], $this->caseAnalyzer(['app/' . $nfc, 'app/' . $nfd])->getPhpFilesPublic());
        $this->assertSame([$project . '/app/' . $nfd], $this->caseAnalyzer(['app/' . $nfd, 'app/' . $nfc])->getPhpFilesPublic());
    }

    public function testUnicodeCaseVariantsOfAHardLinkedFileYieldOnceListableOrNot(): void
    {
        // 'Éx.php' with a hard link: 'éx.php' is the same name where the
        // volume folds Unicode case, below 0111 (#194) and below a listable
        // directory, where 'éx.php' is not listed and so must have been
        // folded to the one listed name of the file it lowercases like.
        $project = $this->unreadableProject();
        $upper = "\u{C9}x.php";
        $lower = "\u{E9}x.php";
        file_put_contents($project . '/app/' . $upper, "<?php\n");
        // A listing gives the stored spelling, NFD on HFS+; asked before
        // the link exists, so it can only be this name.
        $stored = $this->onDiskName($project . '/app', $upper);

        if (! file_exists($project . '/app/' . $lower)) {
            $this->markTestSkipped('needs a volume that folds Unicode case (APFS)');
        }

        if (! @link($project . '/app/' . $upper, $project . '/app/l1.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->assertSame([$project . '/app/' . $stored], $this->caseAnalyzer(['app/' . $upper, 'app/' . $lower])->getPhpFilesPublic());
        $this->assertSame([$project . '/app/' . $stored], $this->caseAnalyzer(['app/' . $lower, 'app/' . $upper])->getPhpFilesPublic());

        $this->lock($project . '/app', 0111);

        $this->assertSame([$project . '/app/' . $upper], $this->caseAnalyzer(['app/' . $upper, 'app/' . $lower])->getPhpFilesPublic());
        // A second link is still walked as its own name.
        $this->assertSame(
            [$project . '/app/' . $upper, $project . '/app/l1.php'],
            $this->caseAnalyzer(['app/' . $upper, 'app/' . $lower, 'app/l1.php'])->getPhpFilesPublic()
        );
    }

    public function testUnicodeCaseVariantHardLinksStayApartWhereNamesKeepCase(): void
    {
        // The true positive: two links that differ in Unicode case on a
        // case-sensitive volume are two names, listable or not.
        $project = $this->caseSensitiveHardLinks("\u{C9}x.php", "\u{E9}x.php");
        $both = [$project . "/app/\u{C9}x.php", $project . "/app/\u{E9}x.php"];

        $this->assertSame($both, $this->caseAnalyzer(["app/\u{C9}x.php", "app/\u{E9}x.php"])->getPhpFilesPublic());

        // A listing gives the stored spellings, NFD on HFS+.
        chmod($project . '/app', 0755);
        $stored = array_map(static fn (string $name): string => $project . '/app/' . $name, array_values(array_diff(scandir($project . '/app') ?: [], ['.', '..', 'Http', 'Providers'])));
        $this->assertCount(2, $stored);
        $walked = $this->caseAnalyzer(["app/\u{C9}x.php", "app/\u{E9}x.php"])->getPhpFilesPublic();
        sort($walked);
        sort($stored);
        $this->assertSame($stored, $walked);
    }

    public function testAnUnlistedSpellingOfAHardLinkedFileTakesTheListedNameItLowercasesLike(): void
    {
        // A segment absent from the listing that reaches a file with more
        // links was folded by the volume to one of that file's listed
        // names; the one with its caseForm() is taken when it is the only
        // one (#194).
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $m = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $listing = ['.', '..', "\u{C9}x.php", 'l1.php', 'other'];
        $id = static fn (string $n): string => in_array($n, ["\u{E9}x.php", "\u{C9}x.php", "E\u{301}x.php", 'l1.php'], true) ? '1:1' : '1:' . crc32($n);

        $this->assertSame("\u{C9}x.php", $m->invoke(null, "\u{E9}x.php", $listing, $id));
        // Stored in NFD, as HFS+ stores it.
        $this->assertSame("E\u{301}x.php", $m->invoke(null, "\u{E9}x.php", ['.', '..', "E\u{301}x.php", 'l1.php'], $id));
        // Without mbstring the caseless step is skipped: unsure, as before.
        $this->assertNull($m->invoke(null, "\u{E9}x.php", $listing, $id, null, null, null, false));
        // Two listed names of the file that fold alike: unsure.
        $twins = static fn (string $n): string => in_array($n, ["\u{E9}x.php", "\u{C9}x.php", "\u{C9}X.php", 'l1.php'], true) ? '1:1' : '1:' . crc32($n);
        $this->assertNull($m->invoke(null, "\u{E9}x.php", ['.', '..', "\u{C9}x.php", "\u{C9}X.php", 'l1.php'], $twins));
        // A name that only fully case-folds alike is not one the volume
        // surely folds to: 'ς' lowercases to itself, not 'σ'.
        $greek = static fn (string $n): string => in_array($n, ["\u{3C3}1", "\u{3C2}1", 'l1'], true) ? '1:1' : '1:' . crc32($n);
        $this->assertNull($m->invoke(null, "\u{3C3}1", ['.', '..', "\u{3C2}1", 'l1'], $greek));
    }

    public function testTheCaseFormFoldsOnlyWhatHfsPlusFoldsToo(): void
    {
        // Two spellings with one caseForm() are one name on APFS, HFS+ and
        // ext4 casefold alike once the volume folds case (#194).
        if (! class_exists(\IntlChar::class) || ! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('needs ext-intl');
        }

        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caseForm');
        $same = static fn (string $a, string $b): bool => $method->invoke(null, $a) === $method->invoke(null, $b);

        // Unicode case, and the two normal forms, as HFS+ stores them.
        $this->assertSame("cafe\u{301}.php", $method->invoke(null, "CAF\u{C9}.PHP"));
        $this->assertTrue($same("\u{C9}x.php", "\u{E9}x.php"));
        $this->assertTrue($same("caf\u{E9}.php", "cafe\u{301}.php"));
        $this->assertTrue($same("\u{3A3}1.php", "\u{3C3}1.php"));
        // 'İ' meets 'i U+0307' through its NFD 'I U+0307', not 'i'.
        $this->assertTrue($same("\u{130}.php", "i\u{307}.php"));
        $this->assertFalse($same("\u{130}.php", 'i.php'));

        // Pairs HFS+ keeps apart, which may be two links of one file there:
        // canonical singletons it never decomposes (KELVIN SIGN, OHM SIGN),
        // a capital its Unicode 2.1 case table lacks (U+1E9E), and a final
        // sigma, which mb_strtolower() lowercases to 'ς' after a letter
        // since PHP 8.3; nor 'ς' and 'µ', which fold, but lowercase to
        // themselves.
        $this->assertFalse($same('K.php', "\u{212A}.php"));
        $this->assertFalse($same("\u{3A9}.php", "\u{2126}.php"));
        $this->assertFalse($same("\u{1E9E}.php", "\u{DF}.php"));
        $this->assertNotSame($method->invoke(null, "a\u{3A3}1.php"), $method->invoke(null, "a\u{3C2}1.php"));
        $this->assertFalse($same("\u{3C3}1", "\u{3C2}1"));
        $this->assertFalse($same("\u{B5}.php", "\u{3BC}.php"));
        // A capital whose lowercase came after Unicode 2.1 (Georgian U+10A0,
        // lowercase U+2D00 in 4.1), and a case pair in a block HFS+ keeps
        // as typed (ROMAN NUMERAL ONE).
        $this->assertFalse($same("\u{10A0}.php", "\u{2D00}.php"));
        $this->assertFalse($same("\u{2160}.php", "\u{2170}.php"));
        // Capitals HFS+'s case table leaves out (HFS_CASE_KEPT), measured
        // on an HFS+ image, and the two that decompose onto them.
        foreach ([[0x01A6, 0x0280], [0x04D4, 0x04D5], [0x04D8, 0x04D9], [0x04DA, 0x04DB], [0x04E0, 0x04E1], [0x04E8, 0x04E9], [0x04EA, 0x04EB]] as [$upper, $lower]) {
            $this->assertFalse($same(mb_chr($upper, 'UTF-8') . '.php', mb_chr($lower, 'UTF-8') . '.php'), sprintf('U+%04X', $upper));
        }
        // Their neighbours still fold.
        $this->assertTrue($same("\u{4D0}.php", "\u{4D1}.php"));

        // Nothing to tell without mbstring or for a name that is not UTF-8.
        $this->assertNull($method->invoke(null, "\u{C9}x.php", false));
        $this->assertNull($method->invoke(null, "\xC9x.php"));

        // caseVariants(): ASCII case, or else the same form.
        $variants = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caseVariants');
        $this->assertTrue($variants->invoke(null, 'X.php', 'x.php'));
        $this->assertTrue($variants->invoke(null, "\u{C9}x.php", "\u{E9}X.php"));
        $this->assertFalse($variants->invoke(null, 'K.php', "\u{212A}.php"));
        $this->assertFalse($variants->invoke(null, "\xC9x.php", "\xE9x.php"));
    }

    public function testHardLinksHfsPlusKeepsApartStayApartBelowAnUnlistableDirectory(): void
    {
        // 'K.php' and its hard link 'U+212A .php' are two names on
        // case-insensitive HFS+, which never decomposes KELVIN SIGN: both
        // are walked, and an exclude naming one keeps the other (#194). On
        // APFS the second spelling reaches 'K.php' itself, so link() fails
        // and the test skips.
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/K.php', "<?php\n");

        if (! $this->isCaseInsensitiveFilesystem() || ! @link($project . '/app/K.php', $project . "/app/\u{212A}.php")) {
            $this->markTestSkipped('needs a case-insensitive volume that keeps KELVIN SIGN apart from K (HFS+)');
        }

        $this->lock($project . '/app', 0111);

        $this->assertSame(
            [$project . '/app/K.php', $project . "/app/\u{212A}.php"],
            $this->caseAnalyzer(['app/K.php', "app/\u{212A}.php"])->getPhpFilesPublic()
        );
        $analyzer = $this->caseAnalyzer(['app/K.php']);
        $analyzer->setExcludePatterns(["app/\u{212A}.php"]);
        $this->assertSame([$project . '/app/K.php'], $analyzer->getPhpFilesPublic());
        $fresh = (new JavaScriptFileAnalyzer())->setBasePath($project)->setPaths(['app/K.php'])->setExcludePatterns(["app/\u{212A}.php"]);
        $this->assertSame([$project . '/app/K.php'], $fresh->keptJavaScript([$project . '/app/K.php']));
    }

    public function testTwoLinksOfOneFileBelowAnUnlistableDirectoryWalkOnEverySupportedPhp(): void
    {
        // Two links that are no ASCII case variant reach caseForm(), whose
        // IntlChar::foldCase() call needs its options argument on PHP 8.1
        // (#194): without it the walk threw ArgumentCountError there.
        $project = $this->unreadableProject();
        file_put_contents($project . '/app/X.php', "<?php\n");

        if (! @link($project . '/app/X.php', $project . '/app/twin.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        $this->lock($project . '/app', 0111);

        $this->assertSame(
            [$project . '/app/X.php', $project . '/app/twin.php'],
            $this->caseAnalyzer(['app/X.php', 'app/twin.php'])->getPhpFilesPublic()
        );
    }

    public function testCapitalsHfsPlusDoesNotFoldStayApartOnAnHfsPlusImage(): void
    {
        // 'U+04D8 .php' and its hard link 'U+04D9 .php' are two names on
        // case-insensitive HFS+, whose case table leaves U+04D8 out
        // (HFS_CASE_KEPT, #194). macOS with hdiutil only.
        if (PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/hdiutil')) {
            $this->markTestSkipped('needs hdiutil (macOS) to attach a disk image');
        }

        $image = $this->testDir . '/hfs.dmg';
        $mount = $this->testDir . '/mnt';
        mkdir($mount);
        exec('/usr/bin/hdiutil create -quiet -size 4m -fs HFS+ -volname hfs194 -layout NONE ' . escapeshellarg($image) . ' 2>&1', $out, $created);
        exec('/usr/bin/hdiutil attach -quiet -nobrowse -mountpoint ' . escapeshellarg($mount) . ' ' . escapeshellarg($image) . ' 2>&1', $out, $attached);

        if ($created !== 0 || $attached !== 0) {
            $this->markTestSkipped('hdiutil could not attach an image here: ' . implode(' ', $out));
        }

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            file_put_contents($app . "/\u{4D8}.php", "<?php\n");
            $this->assertTrue(link($app . "/\u{4D8}.php", $app . "/\u{4D9}.php"));
            file_put_contents($app . "/\u{1A6}.php", "<?php\n");
            $this->assertTrue(link($app . "/\u{1A6}.php", $app . "/\u{280}.php"));
            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new ConcreteFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$app . "/\u{4D8}.php", $app . "/\u{4D9}.php"], $walk(["app/\u{4D8}.php", "app/\u{4D9}.php"]));
            $this->assertSame([$app . "/\u{4D8}.php"], $walk(["app/\u{4D8}.php"], ["app/\u{4D9}.php"]));
            $this->assertSame([$app . "/\u{1A6}.php", $app . "/\u{280}.php"], $walk(["app/\u{1A6}.php", "app/\u{280}.php"]));
            $this->assertSame([$app . "/\u{1A6}.php"], $walk(["app/\u{1A6}.php"], ["app/\u{280}.php"]));
        } finally {
            @chmod($mount . '/proj/app', 0755);
            exec('/usr/bin/hdiutil detach -quiet -force ' . escapeshellarg($mount) . ' 2>&1');
        }
    }

    public function testHardLinksHfsPlusKeepsApartStayApartOnAnHfsPlusImage(): void
    {
        // The test above on a real case-insensitive HFS+ image, whatever
        // volume holds the temp directory. macOS with hdiutil only.
        if (PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/hdiutil')) {
            $this->markTestSkipped('needs hdiutil (macOS) to attach a disk image');
        }

        $image = $this->testDir . '/hfs.dmg';
        $mount = $this->testDir . '/mnt';
        mkdir($mount);
        exec('/usr/bin/hdiutil create -quiet -size 4m -fs HFS+ -volname hfs194 -layout NONE ' . escapeshellarg($image) . ' 2>&1', $out, $created);
        exec('/usr/bin/hdiutil attach -quiet -nobrowse -mountpoint ' . escapeshellarg($mount) . ' ' . escapeshellarg($image) . ' 2>&1', $out, $attached);

        if ($created !== 0 || $attached !== 0) {
            $this->markTestSkipped('hdiutil could not attach an image here: ' . implode(' ', $out));
        }

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            file_put_contents($app . '/K.php', "<?php\n");
            link($app . '/K.php', $app . "/\u{212A}.php");
            file_put_contents($app . "/\u{C9}x.php", "<?php\n");
            link($app . "/\u{C9}x.php", $app . '/l1.php');
            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new ConcreteFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$app . '/K.php', $app . "/\u{212A}.php"], $walk(['app/K.php', "app/\u{212A}.php"]));
            $this->assertSame([$app . '/K.php'], $walk(['app/K.php'], ["app/\u{212A}.php"]));
            // What HFS+ does fold is still one name.
            $this->assertSame([$app . "/\u{C9}x.php"], $walk(["app/\u{C9}x.php", "app/\u{E9}x.php", "app/E\u{301}X.php"]));
        } finally {
            @chmod($mount . '/proj/app', 0755);
            exec('/usr/bin/hdiutil detach -quiet -force ' . escapeshellarg($mount) . ' 2>&1');
        }
    }

    // =========================================================================
    // A wildcard exclude differing only in non-ASCII case -
    // ShieldCI/analyzers-core#281
    //
    // A whole literal segment after a wildcard folded ASCII case (#133) and
    // normal form (#189) only, so '*' + '/éx.php' kept an on-disk 'Éx.php'
    // that the walk and the literal 'app/éx.php' take for the same name.
    // =========================================================================

    /**
     * @return array<string, array{string, string, int, bool, bool}>
     */
    public static function nonAsciiCaseWildcardExcludes(): array
    {
        return [
            'É, directory entry, linked' => ["\u{c9}x.php", "*/\u{e9}x.php", 0755, false, true],
            'É, file entry, linked' => ["\u{c9}x.php", "*/\u{e9}x.php", 0755, true, true],
            'É, file entry below 0111, linked' => ["\u{c9}x.php", "*/\u{e9}x.php", 0111, true, true],
            'NFC café, NFD CAFE, directory entry, linked' => ["caf\u{e9}.php", "*/CAFE\u{301}.php", 0755, false, true],
            'NFC café, NFD CAFE, file entry below 0111, linked' => ["caf\u{e9}.php", "*/CAFE\u{301}.php", 0111, true, true],
            'É, directory entry' => ["\u{c9}x.php", "*/\u{e9}x.php", 0755, false, false],
            'É, file entry below 0111' => ["\u{c9}x.php", "*/\u{e9}x.php", 0111, true, false],
            'NFC café, NFD CAFE, directory entry' => ["caf\u{e9}.php", "*/CAFE\u{301}.php", 0755, false, false],
        ];
    }

    #[DataProvider('nonAsciiCaseWildcardExcludes')]
    public function testAWildcardExcludeFoldsANonAsciiCaseDifferenceAsALiteralOneDoes(string $name, string $pattern, int $mode, bool $fileEntry, bool $linked): void
    {
        // Where the volume folds Unicode case and normal form, a whole
        // literal segment after a wildcard names the file as the literal
        // exclude, and the walk, already do (#281).
        $this->requireIntl();
        $project = $this->unreadableProject();
        $app = $project . '/app';
        $typed = substr($pattern, 2);
        file_put_contents($app . '/' . $name, "<?php\n");
        // As the volume stores it, NFD on HFS+; asked before the link exists.
        $stored = $this->onDiskName($app, $name);

        if (! file_exists($app . '/' . $typed)) {
            $this->markTestSkipped('needs a volume that folds Unicode case and normalisation (APFS)');
        }

        if ($linked && ! @link($app . '/' . $name, $app . '/l2.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        if ($mode !== 0755) {
            $this->lock($app, $mode);
        }

        $file = $app . '/' . ($mode === 0755 ? $stored : $name);
        $analyzer = static fn (array $patterns): JavaScriptFileAnalyzer => (new JavaScriptFileAnalyzer())->setBasePath($project)->setPaths([$fileEntry ? 'app/' . $name : 'app'])->setExcludePatterns($patterns);

        $this->assertContains($file, $analyzer([])->getPhpFilesPublic());
        $this->assertNotContains($file, $analyzer(['app/' . $typed])->getPhpFilesPublic());

        $walked = $analyzer([$pattern])->getPhpFilesPublic();
        $this->assertNotContains($file, $walked);
        $this->assertSame([], $analyzer([$pattern])->keptJavaScript([$file]));

        if ($linked && ! $fileEntry) {
            // The other link is a name of its own.
            $this->assertContains($app . '/l2.php', $walked);
        }
    }

    public function testAWildcardExcludeFoldsNoOtherNonAsciiName(): void
    {
        // Only a name the volume confirms is the literal folds: another
        // letter, another stem, or a segment holding a wildcard, which is
        // matched byte for byte (#271), keeps 'Éx.php'.
        $this->requireIntl();
        $project = $this->unreadableProject();
        $app = $project . '/app';
        file_put_contents($app . "/\u{c9}x.php", "<?php\n");
        $file = $app . '/' . $this->onDiskName($app, "\u{c9}x.php");

        if (! file_exists($app . "/\u{e9}x.php")) {
            $this->markTestSkipped('needs a volume that folds Unicode case (APFS)');
        }

        if (! @link($app . "/\u{c9}x.php", $app . '/l2.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        foreach (["*/\u{eb}x.php", "*/\u{e9}y.php", "*/\u{e9}*.php", "*/\u{e9}?.php", "*/\u{e9}x.php/*", "*/x\u{e9}x.php"] as $pattern) {
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath($project)->setPaths(['app'])->setExcludePatterns([$pattern]);

            $this->assertContains($file, $analyzer->getPhpFilesPublic(), bin2hex($pattern));
            $this->assertSame([$file], $analyzer->keptJavaScript([$file]), bin2hex($pattern));
        }
    }

    public function testAWildcardExcludeKeepsANonAsciiCaseVariantWhereNamesKeepCase(): void
    {
        // The true positive: on a case-sensitive volume 'Éx.php' and its
        // link 'éx.php' are two names, so '*' + '/éx.php' drops one only.
        $this->requireIntl();
        $project = $this->caseSensitiveHardLinks("\u{c9}x.php", "\u{e9}x.php");
        $upper = $project . "/app/\u{c9}x.php";
        $analyzer = (new JavaScriptFileAnalyzer())->setBasePath($project)->setPaths(["app/\u{c9}x.php", "app/\u{e9}x.php"])->setExcludePatterns(["*/\u{e9}x.php"]);

        $this->assertSame([$upper], $analyzer->getPhpFilesPublic());
        $this->assertSame([$upper], $analyzer->keptJavaScript([$upper]));

        chmod($project . '/app', 0755);

        $this->assertSame([$upper], $analyzer->getPhpFilesPublic());
        $this->assertSame([$upper], $analyzer->keptJavaScript([$upper]));
    }

    public function testAUnicodeCaseFoldAfterAWildcardOnADeepChainCostsAboutWhatTheStoredSpellingDoes(): void
    {
        // '*' + '/éd/*.php' against an on-disk 'Éd' lined up by neither
        // quick attempt, whose aligner admitted only the literal's own
        // spellings, so every file below it was confirmed through the
        // search of every alignment, growing with depth squared (#281
        // review: 0.101 s at 200 levels, 0.566 s at 400, against 0.015 s
        // and 0.048 s for an NFD 'e' + U+0301 'd'). CPU time, best of three.
        $this->requireIntl();
        $chain = function (string $base, int $depth): void {
            $dir = $base . "/app/z/\u{c9}d";
            mkdir($dir, 0777, true);

            for ($i = 0; $i < $depth; $i++) {
                touch($dir . '/F.php');
                $dir .= '/d';
                mkdir($dir);
            }
        };
        $chain($this->testDir . '/proj281s', 150);
        $chain($this->testDir . '/proj281d', 300);

        if (! is_dir($this->testDir . "/proj281s/app/z/\u{e9}d")) {
            $this->markTestSkipped('needs a volume that folds Unicode case (APFS)');
        }

        foreach (["*/\u{e9}d/*.php", "*/z*/\u{e9}d/*.php", "*/E\u{301}D/*.php"] as $pattern) {
            $this->assertSame([], (new ConcreteFileAnalyzer())->setBasePath($this->testDir . '/proj281s')->setPaths(['app'])->setExcludePatterns([$pattern])->getPhpFilesPublic(), bin2hex($pattern));

            // The walk itself grows with depth squared (each level's path
            // is longer), so the fold is bounded by the same exclude typed
            // as stored, at both depths, not by its own growth.
            foreach (['/proj281s', '/proj281d'] as $tree) {
                $folded = $this->walkSeconds($this->testDir . $tree, ['app'], [$pattern]);
                $exact = $this->walkSeconds($this->testDir . $tree, ['app'], [str_replace(["\u{e9}d", "E\u{301}D"], "\u{c9}d", $pattern)]);

                $this->assertLessThan(6 * $exact + 0.02, $folded, sprintf('%s%s: folded %.3fs, as stored %.3fs', bin2hex($pattern), $tree, $folded, $exact));
            }
        }
    }

    public function testADottedCapitalIFoldBehindAnAsciiDecoyCostsWhatItDoesWithoutOne(): void
    {
        // '*' + '/İd/*.php' against an NFD 'I' + U+0307 'D' below an ASCII
        // 'id': lowercased one code point at a time 'İ' is 'i', so the
        // aligner, reading 'İ' as any of its cases, bound earliest on 'id',
        // which no volume folds into 'İd'; every file then fell to the
        // search of every alignment (#281 review: 0.583 s at 300 levels
        // against 0.041 s on master). A case that folds otherwise than the
        // character is no reading of it. CPU time, best of three.
        $this->requireIntl();
        $chain = function (string $base, string $top, int $depth): void {
            $dir = $base . '/app/' . $top;
            mkdir($dir, 0777, true);

            for ($i = 0; $i < $depth; $i++) {
                touch($dir . '/F.php');
                $dir .= '/d';
                mkdir($dir);
            }
        };
        $chain($this->testDir . '/proj281decoy', "id/I\u{307}D", 300);
        $chain($this->testDir . '/proj281plain', "q/I\u{307}D", 300);
        $pattern = "*/\u{130}d/*.php";

        if (! is_dir($this->testDir . "/proj281plain/app/q/\u{130}d")) {
            $this->markTestSkipped('needs a volume that folds Unicode case and normalisation (APFS)');
        }

        $this->assertSame([], (new ConcreteFileAnalyzer())->setBasePath($this->testDir . '/proj281decoy')->setPaths(['app'])->setExcludePatterns([$pattern])->getPhpFilesPublic());

        $decoy = $this->walkSeconds($this->testDir . '/proj281decoy', ['app'], [$pattern]);
        $plain = $this->walkSeconds($this->testDir . '/proj281plain', ['app'], [$pattern]);
        $this->assertLessThan(3 * $plain + 0.03, $decoy, sprintf('decoy %.3fs, none %.3fs', $decoy, $plain));
    }

    public function testAFoldingLiteralsCaseVariantsAreReadFromItsFirstNonAsciiCharacter(): void
    {
        // The filter's further needles: the first non-ASCII character of
        // the literal's NFC in its other cases, between its ASCII runs, less
        // those stripos() already finds through a spelling (#281).
        $this->requireIntl();
        $variants = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caseVariantNeedles');
        $holds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'holdsEvery');
        $kept = new \ReflectionProperty(AbstractFileAnalyzer::class, 'caseVariantNeedles');

        $this->assertSame(["\u{c9}x.php"], $variants->invoke(null, ["\u{e9}x.php", "e\u{301}x.php"]));
        $this->assertSame(["CAF\u{e9}.php"], $variants->invoke(null, ["CAFE\u{301}.php", "CAF\u{c9}.php"]));
        // KELVIN SIGN is 'K' in NFC, which the spellings already hold.
        $this->assertSame([], $variants->invoke(null, ["\u{212A}1", 'K1']));
        $this->assertSame([], $variants->invoke(null, ["\u{e9}x.php", "e\u{301}x.php"], false));
        // A variant with no non-ASCII byte names no folding name: 'Sd' for 'ſd'.
        $this->assertSame([], $variants->invoke(null, ["\u{17f}d"]));

        $this->assertTrue($holds->invoke(null, "app/\u{c9}x.php", [["\u{e9}x.php", "e\u{301}x.php"]], true));
        $this->assertFalse($holds->invoke(null, "app/\u{c9}x.php", [["\u{e9}x.php", "e\u{301}x.php"]]));
        $this->assertFalse($holds->invoke(null, "app/Se\u{301}rvice1/F1.php", [["\u{e9}1", "e\u{301}1"]], true));

        // The aligner reads each non-ASCII character as any of its cases.
        $aligned = new \ReflectionMethod(AbstractFileAnalyzer::class, 'caseFormsPattern');
        $this->assertSame(["(?:\u{e9}|e\u{301}|\u{c9})d"], $aligned->invoke(null, "e\u{301}d"));
        $this->assertSame([], $aligned->invoke(null, "\u{212A}1"));
        $this->assertSame([], $aligned->invoke(null, "\u{e9}d", false));
        // Only cases that fold as the character does: not 'i' for 'İ'.
        $this->assertSame(["(?:\u{130}|I\u{307})d"], $aligned->invoke(null, "\u{130}d"));
        $this->assertSame(["(?:\u{17f}|S)x"], $aligned->invoke(null, "\u{17f}x"));

        // Kept for the process, and dropped once it holds 4096 literals.
        try {
            $kept->setValue(null, array_fill_keys(array_map(static fn (int $i): string => "\u{e9}{$i}", range(1, 4096)), []));
            $this->assertTrue($holds->invoke(null, "app/\u{c9}x.php", [["\u{e9}x.php", "e\u{301}x.php"]], true));
            $this->assertSame(["\u{e9}x.php" => ["\u{c9}x.php"]], $kept->getValue());
        } finally {
            $kept->setValue(null, []);
        }
    }

    // =========================================================================
    // Hard-linked spellings walked twice - ShieldCI/analyzers-core#278, #279,
    // #280, #282, #300, #301
    //
    // A hard-linked file named under two spellings the volume takes for one
    // name was walked twice: NFC and NFD below 0111 on a case-sensitive
    // volume that folds normal form; Unicode case pairs APFS folds beyond
    // HFS+'s case table; case spellings with no lettered directory name and
    // more links than its own spellings can prove; and below a listable
    // directory, a typed spelling several listed links match caselessly.
    // =========================================================================

    /**
     * A $fs image attached at '<T>/<name>', skipping where hdiutil is
     * missing or cannot attach one (macOS only).
     */
    private function attachedImage(string $fs, string $name, string $size = '8m'): string
    {
        if (PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/hdiutil')) {
            $this->markTestSkipped('needs hdiutil (macOS) to attach a disk image');
        }

        $image = $this->testDir . '/' . $name . '.dmg';
        $mount = $this->testDir . '/' . $name;
        mkdir($mount);
        exec('/usr/bin/hdiutil create -quiet -size ' . $size . ' -fs ' . escapeshellarg($fs) . ' -volname ' . $name . ' -layout NONE ' . escapeshellarg($image) . ' 2>&1', $out, $created);
        exec('/usr/bin/hdiutil attach -quiet -nobrowse -noverify -mountpoint ' . escapeshellarg($mount) . ' ' . escapeshellarg($image) . ' 2>&1', $out, $attached);

        if ($created !== 0 || $attached !== 0) {
            $this->markTestSkipped('hdiutil could not attach an image here: ' . implode(' ', $out));
        }

        return $mount;
    }

    public function testNormalFormSpellingsOfAHardLinkedFileYieldOnceOnACaseSensitiveImage(): void
    {
        // Case-sensitive APFS keeps case but folds normal form: NFC and NFD
        // 'café.php' are one name of a file with a second link, so below
        // 0111 the walk takes them for one on macOS (#278). Case stays
        // apart there.
        $this->requireIntl();
        $mount = $this->attachedImage('Case-sensitive APFS', 'cs278');

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            $nfc = "caf\u{E9}.php";
            $nfd = "cafe\u{301}.php";
            file_put_contents($app . '/' . $nfc, "<?php\n");
            $this->assertTrue(link($app . '/' . $nfc, $app . '/l1.php'));
            file_put_contents($app . "/\u{C9}x.php", "<?php\n");
            $this->assertTrue(link($app . "/\u{C9}x.php", $app . "/\u{E9}x.php"));
            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$app . '/' . $nfc], $walk(['app/' . $nfc, 'app/' . $nfd]));
            $this->assertSame([$app . '/' . $nfd], $walk(['app/' . $nfd, 'app/' . $nfc]));
            // A second link is still its own name, and an exclude in the
            // other form follows the walk.
            $this->assertSame([$app . '/' . $nfc, $app . '/l1.php'], $walk(['app/' . $nfc, 'app/' . $nfd, 'app/l1.php']));
            $this->assertSame([], $walk(['app/' . $nfc], ['app/' . $nfd]));
            $this->assertSame([], $walk(['app/' . $nfc], ['*/' . $nfd]));
            // Two links that differ in case are two names here.
            $this->assertSame([$app . "/\u{C9}x.php", $app . "/\u{E9}x.php"], $walk(["app/\u{C9}x.php", "app/\u{E9}x.php"]));
            $this->assertSame([$app . "/\u{C9}x.php"], $walk(["app/\u{C9}x.php"], ["app/\u{E9}x.php"]));
        } finally {
            @chmod($mount . '/proj/app', 0755);
            $this->detachMount($mount);
        }
    }

    public function testUnicodeCaseSpellingsApfsFoldsOfAHardLinkedFileYieldOnceOnAnApfsImage(): void
    {
        // Default APFS folds a final and a medial sigma, 'ΆΣ' and 'άς', and
        // Deseret capitals and small letters, which HFS+'s case table keeps
        // apart: below 0111 each pair of a file with a second link is one
        // name, and a literal exclude in the other spelling applies (#279).
        $this->requireIntl();
        $mount = $this->attachedImage('APFS', 'ci279');

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            $pairs = [["\u{3A3}1.php", "\u{3C2}1.php"], ["\u{386}\u{3A3}.php", "\u{3AC}\u{3C2}.php"], ["\u{10400}.php", "\u{10428}.php"]];

            foreach ($pairs as $i => [$name]) {
                file_put_contents($app . '/' . $name, "<?php\n");
                $this->assertTrue(link($app . '/' . $name, $app . "/l{$i}.php"));
            }

            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            foreach ($pairs as [$name, $other]) {
                $this->assertSame([$app . '/' . $name], $walk(['app/' . $name, 'app/' . $other]), $other);
                $this->assertSame([$app . '/' . $other], $walk(['app/' . $other, 'app/' . $name]), $other);
                // A literal exclude: a wildcard one never folds a non-ASCII
                // case difference (#189), below 0111 or not (#281).
                $this->assertSame([], $walk(['app/' . $name], ['app/' . $other]), $other);
            }

            // A second link is still its own name.
            $this->assertSame([$app . "/\u{3A3}1.php", $app . '/l0.php'], $walk(["app/\u{3A3}1.php", "app/\u{3C2}1.php", 'app/l0.php']));
        } finally {
            @chmod($mount . '/proj/app', 0755);
            $this->detachMount($mount);
        }
    }

    public function testSigmaLinksHfsPlusKeepsApartStayApartOnAnHfsPlusImage(): void
    {
        // The true positive for #279: case-insensitive HFS+ keeps 'Σ1.php'
        // and 'ς1.php' apart, so they may be two links of one file. The
        // volume ignores ZERO WIDTH NON-JOINER, which tells it from APFS,
        // and there its own case table still decides.
        $this->requireIntl();
        $mount = $this->attachedImage('HFS+', 'hfs279');

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            file_put_contents($app . "/\u{3A3}1.php", "<?php\n");
            $this->assertTrue(link($app . "/\u{3A3}1.php", $app . "/\u{3C2}1.php"));
            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$app . "/\u{3A3}1.php", $app . "/\u{3C2}1.php"], $walk(["app/\u{3A3}1.php", "app/\u{3C2}1.php"]));
            $this->assertSame([$app . "/\u{3A3}1.php"], $walk(["app/\u{3A3}1.php"], ["app/\u{3C2}1.php"]));
            // What HFS+ folds is still one name: 'σ1' is 'Σ1' there.
            $this->assertSame([$app . "/\u{3A3}1.php", $app . "/\u{3C2}1.php"], $walk(["app/\u{3A3}1.php", "app/\u{3C3}1.php", "app/\u{3C2}1.php"]));
        } finally {
            @chmod($mount . '/proj/app', 0755);
            $this->detachMount($mount);
        }
    }

    public function testCaseSpellingsOfAManyLinkedFileYieldOnceWhereALetteredDirectoryEntryTellsTheCase(): void
    {
        // A case-insensitive APFS image whose base '<mount>/123456' and
        // unlistable '2' have no letter, and 'X.php' 32 links, past what
        // its own case spellings can prove (#280). A lettered directory the
        // listable base holds answers for the volume instead.
        $mount = $this->attachedImage('APFS', 'ci280');

        try {
            $base = $mount . '/123456';
            mkdir($base . '/2', 0777, true);
            mkdir($base . '/vendor');
            file_put_contents($base . '/2/X.php', "<?php\n");

            for ($i = 1; $i <= 31; $i++) {
                $this->assertTrue(link($base . '/2/X.php', $base . "/2/{$i}.php"));
            }

            // One letter, 16 links: two spellings for 17 names.
            file_put_contents($base . '/2/Y.php', "<?php\n");

            for ($i = 1; $i <= 15; $i++) {
                $this->assertTrue(link($base . '/2/Y.php', $base . "/2/y{$i}.php"));
            }

            chmod($base . '/2', 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$base . '/2/X.php'], $walk(['2/X.php', '2/x.php']));
            $this->assertSame([$base . '/2/Y.php'], $walk(['2/Y.php', '2/y.php']));
            $this->assertSame([], $walk(['2/X.php'], ['*/x.php']));
            $this->assertSame([], $walk(['2/X.php'], ['2/x.php']));
            // A second link is still its own name.
            $this->assertSame([$base . '/2/X.php', $base . '/2/1.php'], $walk(['2/X.php', '2/x.php', '2/1.php']));

            // At the mount point too: a lettered directory it holds answers.
            rmdir($base . '/vendor');
            mkdir($mount . '/data');
            $this->assertSame([$base . '/2/X.php'], $walk(['2/X.php', '2/x.php']));
        } finally {
            @chmod($mount . '/123456/2', 0755);
            $this->detachMount($mount);
        }
    }

    public function testCaseSpellingsOfAManyLinkedFileYieldOnceWithNoLetteredDirectoryOnAnApfsImage(): void
    {
        // Nothing on the volume but '<mount>/123456/2' and files, so only
        // the file's own case spellings can tell (#280): 'X.php' has 16 and
        // 'Controller.php' is tried under 32, however many links there are.
        $mount = $this->attachedImage('APFS', 'ci280b');

        try {
            $base = $mount . '/123456';
            mkdir($base, 0777, true);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            foreach ([[2, 'X.php', 'x.php', 16], [3, 'X.php', 'x.php', 32], [4, 'Controller.php', 'controller.php', 32], [5, 'Controller.php', 'controller.php', 40]] as [$d, $name, $other, $links]) {
                mkdir($base . '/' . $d);
                file_put_contents($base . '/' . $d . '/' . $name, "<?php\n");

                for ($i = 1; $i < $links; $i++) {
                    $this->assertTrue(link($base . '/' . $d . '/' . $name, $base . '/' . $d . '/' . $i . '.php'));
                }

                chmod($base . '/' . $d, 0111);
                $at = $base . '/' . $d . '/';
                $this->assertSame([$at . $name], $walk([$d . '/' . $name, $d . '/' . $other]), $name . ' ' . $links);
                $this->assertSame([$at . $other], $walk([$d . '/' . $other, $d . '/' . $name]), $name . ' ' . $links);
                $this->assertSame([], $walk([$d . '/' . $name], [$d . '/' . $other]), $name . ' ' . $links);
                $this->assertSame([], $walk([$d . '/' . $name], ['*/' . $other]), $name . ' ' . $links);
                // A second link is still its own name, and '1.php' has the 8
                // case spellings an answer takes.
                $this->assertSame([$at . $name, $at . '1.php'], $walk([$d . '/' . $name, $d . '/' . $other, $d . '/1.php']), $name . ' ' . $links);
                $this->assertSame([], $walk([$d . '/1.php'], [$d . '/1.PHP']), $name . ' ' . $links);
            }
        } finally {
            foreach ([2, 3, 4, 5] as $d) {
                @chmod($mount . '/123456/' . $d, 0755);
            }

            $this->detachMount($mount);
        }
    }

    public function testEveryCaseSpellingTriedReachingAManyLinkedFileIsTakenForCaseFolding(): void
    {
        // linksFoldCase() past what st_nlink can prove (#280), on any
        // volume: where names keep case, every spelling is made a link of
        // its own. That is the wrong answer accepted there.
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'linksFoldCase');
        $dir = $this->testDir . '/src';
        $insensitive = $this->isCaseInsensitiveFilesystem();
        $cases = static function (string $letters, string $rest): array {
            $names = [''];

            foreach (str_split($letters) as $letter) {
                $names = [...array_map(static fn (string $name): string => $name . strtoupper($letter), $names), ...array_map(static fn (string $name): string => $name . strtolower($letter), $names)];
            }

            return array_map(static fn (string $name): string => $name . $rest, $names);
        };
        $spread = static fn (array $names): array => array_map(static fn (string $name): string => $name[0] . '.' . substr($name, 1), $names);
        $make = function (array $names) use ($dir, $insensitive): array {
            file_put_contents($dir . '/' . $names[0], '');

            foreach ($insensitive ? [] : array_slice($names, 1) as $name) {
                if (! @link($dir . '/' . $names[0], $dir . '/' . $name)) {
                    $this->markTestSkipped('link() is not available here');
                }
            }

            $stat = lstat($dir . '/' . $names[0]);
            $this->assertIsArray($stat);

            return $stat;
        };

        // All 16 spellings of 'X.php', and 32 of 'Controller.php' - as many
        // as are tried, its first five letters' - whatever the link count.
        $stat = $make($spread($cases('xphp', '')));
        $this->assertTrue($method->invoke(null, $dir, ['X.php'], ['nlink' => 16] + $stat));
        $this->assertTrue($method->invoke(null, $dir, ['x.php'], ['nlink' => 40] + $stat));
        $controller = $make($cases('contr', 'oller.php'));
        $this->assertTrue($method->invoke(null, $dir, ['Controller.php'], ['nlink' => 31] + $controller));
        $this->assertTrue($method->invoke(null, $dir, ['Controller.php'], ['nlink' => 32] + $controller));
        $this->assertTrue($method->invoke(null, $dir, ['Controller.php'], ['nlink' => 40] + $controller));

        // Eight spellings are enough, fewer tell nothing past the links.
        $eight = $make($spread($cases('ajs', '')));
        $this->assertTrue($method->invoke(null, $dir, ['A.js'], ['nlink' => 40] + $eight));
        $four = $make($spread($cases('bc', '')));
        $this->assertTrue($method->invoke(null, $dir, ['B.c'], ['nlink' => 3] + $four));
        $this->assertFalse($method->invoke(null, $dir, ['B.c'], ['nlink' => 4] + $four));
        // Three cases of a digraph by two of a letter: six.
        $six = $make(["\u{1C5}.d", "\u{1C5}.D", "\u{1C4}.d", "\u{1C4}.D", "\u{1C6}.d", "\u{1C6}.D"]);
        $this->assertTrue($method->invoke(null, $dir, ["\u{1C5}.d"], ['nlink' => 5] + $six));
        $this->assertFalse($method->invoke(null, $dir, ["\u{1C5}.d"], ['nlink' => 6] + $six));
        $two = $make(['X.1', 'x.1']);
        $this->assertFalse($method->invoke(null, $dir, ['x.1'], ['nlink' => 40] + $two));
        // An inode of 0 still tells nothing.
        $this->assertFalse($method->invoke(null, $dir, ['X.php'], ['ino' => 0, 'nlink' => 40] + $stat));

        if ($insensitive) {
            return;
        }

        // One spelling that reaches nothing, or another file, answers no.
        unlink($dir . '/x.PHP');
        $this->assertFalse($method->invoke(null, $dir, ['X.php'], ['nlink' => 40] + $stat));
        file_put_contents($dir . '/x.PHP', '');
        $this->assertFalse($method->invoke(null, $dir, ['X.php'], ['nlink' => 40] + $stat));
    }

    public function testFullCaseFoldSpellingsOfAHardLinkedFileYieldOnceOnAnApfsImage(): void
    {
        // Default APFS folds 'ß' with 'ss' and a ligature with its letters,
        // which simple case folding does not: below 0111 each pair of a
        // file with a second link is one name there (#300).
        $this->requireIntl();
        $mount = $this->attachedImage('APFS', 'ci300');

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            $pairs = [["\u{C9}\u{DF}.php", "\u{C9}SS.php"], ["\u{FB01}.php", 'fi.php']];

            foreach ($pairs as $i => [$name]) {
                file_put_contents($app . '/' . $name, "<?php\n");
                $this->assertTrue(link($app . '/' . $name, $app . "/l{$i}.php"));
            }

            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            foreach ($pairs as $i => [$name, $other]) {
                $this->assertSame([$app . '/' . $name], $walk(['app/' . $name, 'app/' . $other]), $other);
                $this->assertSame([$app . '/' . $other], $walk(['app/' . $other, 'app/' . $name]), $other);
                $this->assertSame([], $walk(['app/' . $name], ['app/' . $other]), $other);
                $this->assertSame([], $walk(['app/' . $other], ['app/' . $name]), $other);
                // A second link is still its own name.
                $this->assertSame([$app . '/' . $name, $app . "/l{$i}.php"], $walk(['app/' . $name, 'app/' . $other, "app/l{$i}.php"]), $other);
            }
        } finally {
            @chmod($mount . '/proj/app', 0755);
            $this->detachMount($mount);
        }
    }

    public function testCanonicallyEquivalentSpellingsOfAHardLinkedFileYieldOnceOnACaseSensitiveApfsImage(): void
    {
        // Case-sensitive APFS takes every canonically equivalent spelling
        // for one name, KELVIN SIGN for 'K' included, where HFS+ keeps some
        // apart (#301). Case, and 'ß' and 'ss', stay apart there.
        $this->requireIntl();
        $mount = $this->attachedImage('Case-sensitive APFS', 'cs301');

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            $pairs = [['K.php', "\u{212A}.php"], ["\u{C5}.php", "\u{212B}.php"], ["\u{1109A}.php", "\u{11099}\u{110BA}.php"]];

            foreach ($pairs as $i => [$name]) {
                file_put_contents($app . '/' . $name, "<?php\n");
                $this->assertTrue(link($app . '/' . $name, $app . "/l{$i}.php"));
            }

            $links = [["\u{DF}.php", 'ss.php'], ['X.php', 'x.php']];

            foreach ($links as [$name, $other]) {
                file_put_contents($app . '/' . $name, "<?php\n");
                $this->assertTrue(link($app . '/' . $name, $app . '/' . $other));
            }

            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            foreach ($pairs as [$name, $other]) {
                $this->assertSame([$app . '/' . $name], $walk(['app/' . $name, 'app/' . $other]), $other);
                $this->assertSame([$app . '/' . $other], $walk(['app/' . $other, 'app/' . $name]), $other);
                $this->assertSame([], $walk(['app/' . $name], ['app/' . $other]), $other);
                $this->assertSame([], $walk(['app/' . $other], ['app/' . $name]), $other);
            }

            foreach ($links as [$name, $other]) {
                $this->assertSame([$app . '/' . $name, $app . '/' . $other], $walk(['app/' . $name, 'app/' . $other]), $other);
                $this->assertSame([$app . '/' . $name], $walk(['app/' . $name], ['app/' . $other]), $other);
            }
        } finally {
            @chmod($mount . '/proj/app', 0755);
            $this->detachMount($mount);
        }
    }

    public function testLinksApfsWouldTakeForOneNameStayApartOnHfsPlusImages(): void
    {
        // The true positives for #300 and #301: either HFS+ keeps KELVIN
        // SIGN and 'K', 'ß' and 'ss', and a ligature and its letters apart,
        // so they may be two links of one file.
        $this->requireIntl();

        foreach (['HFS+' => 'hfs300', 'Case-sensitive HFS+' => 'hfs301'] as $fs => $volume) {
            $mount = $this->attachedImage($fs, $volume);

            try {
                $app = $mount . '/proj/app';
                mkdir($app, 0777, true);
                $pairs = [['K.php', "\u{212A}.php"], ["\u{DF}.php", 'ss.php'], ["\u{FB01}.php", 'fi.php']];

                foreach ($pairs as [$name, $other]) {
                    file_put_contents($app . '/' . $name, "<?php\n");
                    $this->assertTrue(link($app . '/' . $name, $app . '/' . $other));
                }

                chmod($app, 0111);
                $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

                foreach ($pairs as [$name, $other]) {
                    $this->assertSame([$app . '/' . $name, $app . '/' . $other], $walk(['app/' . $name, 'app/' . $other]), $fs . ' ' . $other);
                    $this->assertSame([$app . '/' . $name], $walk(['app/' . $name], ['app/' . $other]), $fs . ' ' . $other);
                }
            } finally {
                @chmod($mount . '/proj/app', 0755);
                $this->detachMount($mount);
            }
        }
    }

    public function testSpellingsFoldAsApfsDoesWhereTheDirectoryIsOnApfs(): void
    {
        // unlistedNamesFold() on any volume: $apfs stands in for onApfs(),
        // $folds for whether the volume folds case (#300, #301).
        $this->requireIntl();
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'unlistedNamesFold');
        $dir = $this->testDir . '/src';
        // An inode of 0: the file's own case spellings tell nothing.
        $stat = ['dev' => 1, 'ino' => 0, 'nlink' => 2];
        $yes = static fn (string $dir): bool => true;
        $no = static fn (string $dir): bool => false;

        foreach ([['K.php', "\u{212A}.php"], ["\u{C5}.php", "\u{212B}.php"], ["\u{1109A}.php", "\u{11099}\u{110BA}.php"]] as [$a, $b]) {
            $this->assertTrue($method->invoke(null, $dir, $a, $b, $stat, $no, true, null, true), $b);
            $this->assertTrue($method->invoke(null, $dir, $b, $a, $stat, $no, true, null, true), $b);
            $this->assertFalse($method->invoke(null, $dir, $a, $b, $stat, $no, true, null, false), $b);
            $this->assertFalse($method->invoke(null, $dir, $a, $b, $stat, $no, false, null, true), $b);
        }

        foreach ([["\u{C9}\u{DF}.php", "\u{C9}SS.php"], ["\u{FB01}.php", 'fi.php']] as [$a, $b]) {
            $this->assertTrue($method->invoke(null, $dir, $a, $b, $stat, $yes, true, null, true), $b);
            $this->assertTrue($method->invoke(null, $dir, $b, $a, $stat, $yes, true, null, true), $b);
            $this->assertFalse($method->invoke(null, $dir, $a, $b, $stat, $no, true, null, true), $b);
            $this->assertFalse($method->invoke(null, $dir, $a, $b, $stat, $yes, true, null, false), $b);
            $this->assertFalse($method->invoke(null, $dir, $a, $b, $stat, $yes, false, null, true), $b);
            $this->assertFalse($method->invoke(null, $dir, $a, $b, $stat, $yes, true, false, true), $b);
        }

        // Not UTF-8: only ASCII case folds, as anywhere.
        $this->assertFalse($method->invoke(null, $dir, "\xDF.php", "\u{DF}.php", $stat, $yes, true, null, true));
        $this->assertFalse($method->invoke(null, $dir, 'a.php', 'b.php', $stat, $yes, true, null, true));
        // Unstubbed, the directory itself answers.
        $apfs = (new \ReflectionMethod(AbstractFileAnalyzer::class, 'onApfs'))->invoke(null, $dir);
        $this->assertSame($apfs, $method->invoke(null, $dir, 'K.php', "\u{212A}.php", $stat, $no, true));
    }

    public function testADirectoryIsOnApfsWhereItsSizeIs32BytesALink(): void
    {
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'onApfs');

        $this->assertTrue($method->invoke(null, '/x', ['nlink' => 3, 'size' => 96]));
        // HFS+: 34 bytes an entry.
        $this->assertFalse($method->invoke(null, '/x', ['nlink' => 3, 'size' => 102]));
        $this->assertFalse($method->invoke(null, '/x', ['nlink' => 0, 'size' => 0]));
        $this->assertFalse($method->invoke(null, $this->testDir . '/missing'));

        // The directory a link leads to answers, and '' is the root.
        $stat = stat($this->testDir . '/src');
        $root = stat('/');
        $this->assertIsArray($stat);
        $this->assertIsArray($root);
        $apfs = $stat['size'] === 32 * $stat['nlink'];
        $this->assertSame($apfs, $method->invoke(null, $this->testDir . '/src'));
        $this->assertSame($root['size'] === 32 * $root['nlink'], $method->invoke(null, ''));

        if (@symlink($this->testDir . '/src', $this->testDir . '/lnk')) {
            $linked = $method->invoke(null, $this->testDir . '/lnk');
            unlink($this->testDir . '/lnk');
            $this->assertSame($apfs, $linked);
        }
    }

    public function testApfsSpellingsOfAHardLinkedFileYieldOnceInAListableDirectory(): void
    {
        // Below a listable directory 'ÉSS.php' reaches the listed 'Éß.php',
        // one of two names of the file. APFS folds case fully, so it can
        // only be that one, not the link (#300).
        $this->requireIntl();
        $mount = $this->attachedImage('APFS', 'ci300b');

        try {
            $app = $mount . '/proj/app';
            $pairs = [["\u{C9}\u{DF}.php", "\u{C9}SS.php"], ["\u{3A3}1.php", "\u{3C2}1.php"], ['ss.php', "\u{DF}.php"]];
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            foreach ($pairs as $i => [$name, $other]) {
                $dir = $app . $i;
                mkdir($dir, 0777, true);
                file_put_contents($dir . '/' . $name, "<?php\n");
                $this->assertTrue(link($dir . '/' . $name, $dir . '/l1.php'));

                $this->assertSame([$dir . '/' . $name], $walk(["app{$i}/{$name}", "app{$i}/{$other}"]), $other);
                $this->assertSame([$dir . '/' . $name], $walk(["app{$i}/{$other}", "app{$i}/{$name}"]), $other);
                // An exclude in the other spelling drops that name alone.
                $this->assertSame([$dir . '/l1.php'], $walk(["app{$i}"], ["app{$i}/{$other}"]), $other);
                $this->assertSame([], $walk(["app{$i}/{$other}"], ["app{$i}/{$name}"]), $other);
            }
        } finally {
            $this->detachMount($mount);
        }
    }

    public function testASpellingTakesTheLinkOfItsNormalFormBeforeOneOfItsAsciiCaseOnACaseSensitiveApfsImage(): void
    {
        // Case-sensitive APFS reaches a typed name by normal form alone. A
        // link that differs from it in ASCII case is another name, and was
        // taken for it (#301).
        $this->requireIntl();
        $mount = $this->attachedImage('Case-sensitive APFS', 'cs301b');

        try {
            $proj = $mount . '/proj';

            foreach ([['app', "\u{E9}1.php", "E\u{301}1.php"], ['kel', "\u{212A}.php", 'k.php'], ['asc', 'K.php', 'k.php']] as [$dir, $name, $link]) {
                mkdir($proj . '/' . $dir, 0777, true);
                file_put_contents($proj . '/' . $dir . '/' . $name, "<?php\n");
                $this->assertTrue(link($proj . '/' . $dir . '/' . $name, $proj . '/' . $dir . '/' . $link));
            }

            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($proj)->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$proj . "/app/\u{E9}1.php"], $walk(["app/e\u{301}1.php"], ["app/E\u{301}1.php"]));
            $this->assertSame([$proj . "/app/E\u{301}1.php"], $walk(['app'], ["app/e\u{301}1.php"]));
            $this->assertSame([$proj . "/app/E\u{301}1.php"], $walk(['app'], ["*/e\u{301}1.php"]));
            $this->assertSame([$proj . "/kel/\u{212A}.php", $proj . '/kel/k.php'], $walk(['kel/K.php', 'kel/k.php']));
            $this->assertSame([$proj . '/kel/k.php', $proj . "/kel/\u{212A}.php"], $walk(['kel/k.php', 'kel/K.php']));
            $this->assertSame([$proj . "/kel/\u{212A}.php"], $walk(['kel/K.php'], ['kel/k.php']));
            // Two listed links that differ in case are two names, and
            // KELVIN SIGN reaches the capital.
            $this->assertSame([$proj . '/asc/K.php', $proj . '/asc/k.php'], $walk(['asc/K.php', 'asc/k.php']));
            $this->assertSame([$proj . '/asc/K.php'], $walk(['asc/K.php'], ['asc/k.php']));
            $this->assertSame([$proj . '/asc/K.php', $proj . '/asc/k.php'], $walk(["asc/\u{212A}.php", 'asc/k.php']));
        } finally {
            $this->detachMount($mount);
        }
    }

    public function testListedLinksHfsPlusKeepsApartStayApartOnAnHfsPlusImage(): void
    {
        // The true positive for the two above: on HFS+ these are two links.
        $this->requireIntl();
        $mount = $this->attachedImage('HFS+', 'hfs300b');

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            // Typed in NFC, listed in NFD.
            foreach ([["\u{3A3}1.php", "\u{3C2}1.php", "\u{3A3}1.php", "\u{3C2}1.php"], ["\u{C9}\u{DF}.php", "\u{C9}SS.php", "E\u{301}\u{DF}.php", "E\u{301}SS.php"]] as [$name, $other, $listed, $otherListed]) {
                file_put_contents($app . '/' . $name, "<?php\n");
                $this->assertTrue(link($app . '/' . $name, $app . '/' . $other));
                $this->assertSame([$app . '/' . $listed, $app . '/' . $otherListed], $walk(['app/' . $name, 'app/' . $other]), $other);
                $this->assertSame([$app . '/' . $listed], $walk(['app/' . $name], ['app/' . $other]), $other);
            }
        } finally {
            $this->detachMount($mount);
        }
    }

    public function testOnApfsTheListedNameOfTheSegmentsNormalOrCaselessFormAnswersForAHardLinkedFile(): void
    {
        // listedSpelling() on any volume: every listed name is the file, as
        // for links, and $apfs stands in for onApfs() (#300, #301).
        $this->requireIntl();
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $same = static fn (string $name): string => '1:2';
        $yes = static fn (): bool => true;
        $ask = static fn (string $segment, array $names, ?\Closure $apfs, ?\Closure $linked = null, ?bool $mbstring = null): mixed => $method->invoke(null, $segment, ['.', '..', ...$names], $same, null, null, $linked, $mbstring, $apfs);

        foreach ([
            // The normal form, over an ASCII case variant; then an ASCII one.
            ['K.php', ["\u{212A}.php", 'k.php'], "\u{212A}.php", 'k.php'],
            ["e\u{301}1.php", ["\u{E9}1.php", "E\u{301}1.php"], "\u{E9}1.php", "E\u{301}1.php"],
            ["\u{212A}.php", ['K.php', 'k.php'], 'K.php', null],
            // The caseless form, and an ASCII one.
            ["\u{C9}SS.php", ["\u{C9}\u{DF}.php", 'l1.php'], "\u{C9}\u{DF}.php", null],
            ["\u{DF}.php", ['l1.php', 'SS.php'], 'SS.php', null],
            // Several names of that form, or none: as anywhere else.
            ["\u{E9}\u{DF}.php", ["\u{C9}\u{DF}.php", "\u{C9}SS.php"], "\u{C9}\u{DF}.php", "\u{C9}\u{DF}.php"],
            ["\u{C9}.php", ['l1.php', 'l2.php'], null, null],
        ] as [$segment, $names, $onApfs, $elsewhere]) {
            $this->assertSame($onApfs, $ask($segment, $names, $yes), $segment);
            $this->assertSame($elsewhere, $ask($segment, $names, static fn (): bool => false), $segment);
            $this->assertSame($elsewhere, $ask($segment, $names, null), $segment);
        }

        // Not asked of a listed name, a file with no other name, one that is
        // not UTF-8, or without mbstring.
        $asked = new \ArrayObject();
        $count = static function () use ($asked): bool {
            $asked->append(true);

            return true;
        };
        $this->assertSame('K.php', $ask('K.php', ['K.php', 'k.php'], $count));
        $this->assertSame('k.php', $ask('K.php', ['k.php'], $count, static fn (string $name): bool => false));
        $this->assertNull($ask("\xE9.php", ['a.php', 'b.php'], $count));
        $this->assertSame('k.php', $ask('K.php', ["\u{212A}.php", 'k.php'], $count, null, false));
        $this->assertCount(0, $asked);
        $this->assertSame('k.php', $ask('K.php', ['k.php'], $count));
        $this->assertCount(1, $asked);
    }

    public function testASpellingTakesTheLinkHfsPlusReachesItByAmongCanonicallyEquivalentNames(): void
    {
        // HFS+ keeps KELVIN SIGN apart from 'K', so a typed 'Kσ.php' is the
        // listed 'kΣ.php', not its link with KELVIN SIGN that has the same
        // NFC (#301).
        $this->requireIntl();
        $mount = $this->attachedImage('HFS+', 'hfs301c');

        try {
            $h = $mount . '/proj/h';
            mkdir($h, 0777, true);
            file_put_contents($h . "/k\u{3A3}.php", "<?php\n");
            $this->assertTrue(link($h . "/k\u{3A3}.php", $h . "/\u{212A}\u{3C3}.php"));
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$h . "/\u{212A}\u{3C3}.php"], $walk(['h'], ["h/K\u{3C3}.php"]));
            $this->assertSame([$h . "/k\u{3A3}.php", $h . "/\u{212A}\u{3C3}.php"], $walk(["h/K\u{3C3}.php", "h/\u{212A}\u{3C3}.php"]));
            // KELVIN SIGN typed as itself reaches itself, whatever the case
            // of the rest.
            $this->assertSame([$h . "/k\u{3A3}.php"], $walk(['h'], ["h/\u{212A}\u{3C3}.php"]));
            $this->assertSame([$h . "/k\u{3A3}.php"], $walk(['h'], ["h/\u{212A}\u{3C3}.PHP"]));
        } finally {
            $this->detachMount($mount);
        }
    }

    public function testANormalFormSpellingTakesTheLinkOfItsOwnCaseOnACaseSensitiveHfsPlusImage(): void
    {
        // 'éa.php' typed in NFC is the listed NFD 'éa.php', not its link
        // 'éA.php' (#301).
        $this->requireIntl();
        $mount = $this->attachedImage('Case-sensitive HFS+', 'hfs301d');

        try {
            $h = $mount . '/proj/h';
            mkdir($h, 0777, true);
            file_put_contents($h . "/\u{E9}a.php", "<?php\n");
            $this->assertTrue(link($h . "/\u{E9}a.php", $h . "/\u{E9}A.php"));
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$h . "/e\u{301}A.php"], $walk(['h'], ["h/\u{E9}a.php"]));
            $this->assertSame([$h . "/e\u{301}a.php"], $walk(["h/\u{E9}a.php", "h/e\u{301}a.php"]));
            $this->assertSame([$h . "/e\u{301}a.php", $h . "/e\u{301}A.php"], $walk(["h/\u{E9}a.php", "h/\u{E9}A.php"]));
        } finally {
            $this->detachMount($mount);
        }
    }

    public function testOnMacosTheNormalFormStepKeepsApartTheLinksHfsPlusDoes(): void
    {
        // listedSpelling() on any volume: every listed name is the file, as
        // for links, and $darwin stands in for the host (#301).
        $this->requireIntl();
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $same = static fn (string $name): string => '1:2';
        $ask = static fn (string $segment, array $names, bool $darwin, ?\Closure $linked = null, ?bool $mbstring = null): mixed => $method->invoke(null, $segment, ['.', '..', ...$names], $same, null, null, $linked, $mbstring, null, $darwin);

        foreach ([
            // None with its HFS+ form or case: the caseless step answers.
            ["K\u{3C3}.php", ["k\u{3A3}.php", "\u{212A}\u{3C3}.php"], "k\u{3A3}.php", "\u{212A}\u{3C3}.php"],
            // One with its HFS+ form among two.
            ["\u{E9}a.php", ["e\u{301}a.php", "e\u{301}A.php"], "e\u{301}a.php", null],
            // None with its HFS+ form, one with its case.
            ["\u{E9}K.php", ["e\u{301}k.php", "e\u{301}\u{212A}.php"], "e\u{301}k.php", null],
            // Several with its case: cannot be told.
            ["\u{E9}ab.php", ["e\u{301}Ab.php", "e\u{301}aB.php"], null, null],
            // Nothing that reads alike: cannot be told either.
            ["K\u{3C3}.php", ['l1.php', "\u{212A}\u{3C3}.php"], null, "\u{212A}\u{3C3}.php"],
        ] as [$segment, $names, $macos, $elsewhere]) {
            $this->assertSame($macos, $ask($segment, $names, true), $segment);
            $this->assertSame($elsewhere, $ask($segment, $names, false), $segment);
        }

        // Not for a file with no other name, nor without mbstring.
        $this->assertSame("\u{212A}\u{3C3}.php", $ask("K\u{3C3}.php", ["\u{212A}\u{3C3}.php"], true, static fn (string $name): bool => false));
        $this->assertSame("\u{212A}\u{3C3}.php", $ask("K\u{3C3}.php", ['l1.php', "\u{212A}\u{3C3}.php"], true, null, false));
        // The name typed as itself still reaches itself.
        $this->assertSame("\u{212A}\u{3C3}.php", $ask("\u{212A}\u{3C3}.php", ["k\u{3A3}.php", "\u{212A}\u{3C3}.php"], true));
    }

    public function testUnicodeCaseSpellingsSeveralListedLinksMatchTakeTheOneWithTheirCaseForm(): void
    {
        // Case-insensitive HFS+ keeps 'ß' and 'ss', and 'ς' and 'σ', apart,
        // so 'Éß.php' may have a link 'ÉSS.php', and 'Σa.php' one 'ςa.php'.
        // A typed 'éß.php' or 'σa.php' is not listed, matches both links
        // caselessly, and is the one whose caseForm() it shares (#282).
        $this->requireIntl();
        $mount = $this->attachedImage('HFS+', 'hfs282');

        try {
            $app = $mount . '/proj/app';
            mkdir($app, 0777, true);
            file_put_contents($app . "/\u{C9}\u{DF}.php", "<?php\n");
            // The stored spelling, NFD on HFS+; asked before the link
            // exists, so it can only be this name.
            $stored = $this->onDiskName($app, "\u{C9}\u{DF}.php");
            $this->assertTrue(link($app . "/\u{C9}\u{DF}.php", $app . "/\u{C9}SS.php"));
            file_put_contents($app . "/\u{3A3}a.php", "<?php\n");
            $this->assertTrue(link($app . "/\u{3A3}a.php", $app . "/\u{3C2}a.php"));
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/proj')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$app . '/' . $stored], $walk(["app/\u{C9}\u{DF}.php", "app/\u{E9}\u{DF}.php"]));
            $this->assertSame([$app . "/\u{3A3}a.php"], $walk(["app/\u{3A3}a.php", "app/\u{3C3}a.php"]));
            $this->assertSame([$app . "/\u{3A3}a.php", $app . "/\u{3C2}a.php"], $walk(["app/\u{3A3}a.php", "app/\u{3C2}a.php", "app/\u{3C3}a.php"]));
            // An exclude in the other spelling follows the walk.
            $this->assertSame([], $walk(["app/\u{3A3}a.php"], ["app/\u{3C3}a.php"]));
            $this->assertSame([$app . "/\u{3A3}a.php"], $walk(["app/\u{3A3}a.php"], ["app/\u{3C2}a.php"]));
        } finally {
            $this->detachMount($mount);
        }
    }

    public function testSpellingsOfAHardLinkedFileFoldBelowAnUnlistableDirectoryAsTheVolumeDoes(): void
    {
        // unlistedNamesFold() on any volume: $folds stands in for whether
        // the volume folds case, $darwin for the host (#278, #279).
        $this->requireIntl();
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'unlistedNamesFold');
        $dir = $this->testDir . '/src';
        file_put_contents($dir . "/\u{3A3}1.php", "<?php\n");

        if (! @link($dir . "/\u{3A3}1.php", $dir . '/l1.php')) {
            $this->markTestSkipped('link() is not available here');
        }

        // With an inode of 0 the file's own case spellings tell nothing
        // (linksFoldCase()), so with it $no stands for a volume that keeps
        // case. $apfs false: onApfs() has tests of its own.
        $stat = lstat($dir . "/\u{3A3}1.php") ?: [];
        $mute = ['ino' => 0] + $stat;
        $yes = static fn (string $dir): bool => true;
        $no = static fn (string $dir): bool => false;

        // Normal form alone folds on macOS, case folding or not (#278).
        $this->assertTrue($method->invoke(null, $dir, "caf\u{E9}.php", "cafe\u{301}.php", $stat, $no, true));
        $this->assertFalse($method->invoke(null, $dir, "caf\u{E9}.php", "cafe\u{301}.php", $stat, $no, false));
        $this->assertTrue($method->invoke(null, $dir, "caf\u{E9}.php", "cafe\u{301}.php", $stat, $yes, false));
        // Not case, and not KELVIN SIGN, which HFS+ keeps apart from 'K'.
        $this->assertFalse($method->invoke(null, $dir, "\u{C9}x.php", "\u{E9}x.php", $stat, $no, true));
        $this->assertFalse($method->invoke(null, $dir, 'K.php', "\u{212A}.php", $stat, $no, true, null, false));
        // Without ext-intl's forms, or for a name that is not UTF-8, only
        // ASCII case folds.
        $this->assertFalse($method->invoke(null, $dir, "caf\u{E9}.php", "cafe\u{301}.php", $stat, $no, true, false));
        $this->assertFalse($method->invoke(null, $dir, "caf\xE9.php", "cafe\u{301}.php", $stat, $no, true));
        $this->assertTrue($method->invoke(null, $dir, 'X.php', 'x.php', $stat, $yes, true, false));

        // Where case folds: simple case folding, beyond HFS+'s table (#279),
        // but not where the volume ignores ZERO WIDTH NON-JOINER (HFS+, or
        // an ext4 casefold directory on a kernel that drops it, as CI's
        // may), where HFS+'s table alone decides.
        $simple = ! file_exists($dir . "/\u{200C}\u{3A3}1.php");
        $this->assertSame($simple, $method->invoke(null, $dir, "\u{3A3}1.php", "\u{3C2}1.php", $stat, $yes, false));
        $this->assertFalse($method->invoke(null, $dir, "\u{3A3}1.php", "\u{3C2}1.php", $mute, $no, false));
        $this->assertFalse($method->invoke(null, $dir, "\u{3A3}1.php", "\u{3C2}1.php", $stat, $yes, false, false));
        // Simple folding keeps 'ß' and 'ss' apart, and so names APFS folds
        // too stay apart: narrower than the volume, never wider.
        $this->assertFalse($method->invoke(null, $dir, "\u{DF}.php", 'ss.php', $stat, $yes, false));
        // No 'ẞ.php' is here, so its U+200C probe reaches nothing anywhere.
        $this->assertTrue($method->invoke(null, $dir, "\u{1E9E}.php", "\u{DF}.php", $stat, $yes, false));
        // HFS+'s own table still folds there.
        $this->assertTrue($method->invoke(null, $dir, "\u{C9}x.php", "\u{E9}x.php", $stat, $yes, false));

        if (! @link($dir . "/\u{3A3}1.php", $dir . "/\u{200C}\u{3A3}1.php") && ! file_exists($dir . "/\u{200C}\u{3A3}1.php")) {
            $this->markTestSkipped('link() is not available here');
        }

        // The name reached with ZERO WIDTH NON-JOINER in front: HFS+.
        $this->assertFalse($method->invoke(null, $dir, "\u{3A3}1.php", "\u{3C2}1.php", $stat, $yes, false));
        $this->assertTrue($method->invoke(null, $dir, "\u{C9}x.php", "\u{E9}x.php", $stat, $yes, false));
    }

    public function testTheSimpleCaseFormFoldsPerCodePoint(): void
    {
        $this->requireIntl();
        $method = new \ReflectionMethod(AbstractFileAnalyzer::class, 'simpleCaseForm');
        $same = static fn (string $a, string $b): bool => $method->invoke(null, $a) === $method->invoke(null, $b);

        $this->assertSame("\u{3C3}1.php", $method->invoke(null, "\u{3C2}1.PHP"));
        $this->assertTrue($same("\u{3A3}1", "\u{3C2}1"));
        $this->assertTrue($same("\u{386}\u{3A3}", "\u{3AC}\u{3C2}"));
        $this->assertTrue($same("\u{10400}", "\u{10428}"));
        $this->assertTrue($same('K', "\u{212A}"));
        $this->assertTrue($same("caf\u{E9}", "CAFE\u{301}"));
        // 'İ' meets 'i U+0307' through its NFD; 'ı' folds to itself.
        $this->assertTrue($same("\u{130}", "i\u{307}"));
        $this->assertFalse($same("\u{130}", 'i'));
        $this->assertFalse($same('I', "\u{131}"));
        $this->assertFalse($same("\u{DF}", 'ss'));
        $this->assertNull($method->invoke(null, "\u{C9}x", false));
        $this->assertNull($method->invoke(null, "\xC9x"));
    }

    public function testWhetherAVolumeFoldsCaseIsAskedOfALetteredDirectoryEntryWhereNoAncestorHasALetter(): void
    {
        // $device stands in for a mount at '<T>/mnt', so neither '1' nor '2'
        // below it has a letter (#280). A lettered directory a listable
        // directory on the volume holds is asked instead: a real directory
        // on the same device, never a file (which may be a hard link), a
        // link or a mount point. Folds only where the temp directory does.
        $folds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');
        $insensitive = $this->isCaseInsensitiveFilesystem();
        mkdir($this->testDir . '/mnt/1/2', 0777, true);
        $mount = (string) realpath($this->testDir . '/mnt');
        $other = $mount . '/1/abc';
        $device = static fn (string $path): int => $path === $other ? 3 : ($path === $mount || str_starts_with($path, $mount . '/') ? 2 : 1);
        $listed = [];
        $list = static function (string $dir) use (&$listed): array {
            $listed[] = $dir;

            return scandir($dir) ?: [];
        };

        $this->assertFalse($folds->invoke(null, $mount . '/1/2', $device, $list));
        $this->assertSame([$mount . '/1/2/', $mount . '/1/', $mount . '/'], $listed);

        // A lettered file, a link and a directory on another device tell
        // nothing.
        file_put_contents($mount . '/1/readme', '');

        if (! @symlink($mount . '/1/2', $mount . '/1/lnk')) {
            $this->markTestSkipped('symlink() is not available here');
        }

        try {
            mkdir($other);
            $this->assertFalse($folds->invoke(null, $mount . '/1/2', $device));

            // A lettered directory on the volume answers, at the mount
            // point too.
            mkdir($mount . '/Data');
            $this->assertSame($insensitive, $folds->invoke(null, $mount . '/1/2', $device));
            mkdir($mount . '/1/2/Src');
            $this->assertSame($insensitive, $folds->invoke(null, $mount . '/1/2', $device));

            // A directory that cannot be listed is passed over.
            rmdir($mount . '/Data');
            $this->lock($mount . '/1/2', 0111);
            $this->assertFalse($folds->invoke(null, $mount . '/1/2', $device));
        } finally {
            @unlink($mount . '/1/lnk');
        }
    }

    public function testTheRootAnswersForItselfWhereNoAncestorHasALetter(): void
    {
        // Every name at the root is on the root's volume but a mount point:
        // a lettered directory there answers (#280).
        $folds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');
        $root = null;
        $volume = stat('/');
        $this->assertIsArray($volume);

        foreach (scandir('/') ?: [] as $name) {
            $stat = @lstat('/' . $name);

            if ($stat !== false && ($stat['mode'] & 0170000) === 0040000 && strtolower($name) !== strtoupper($name) && $stat['dev'] === $volume['dev']) {
                $other = strtolower($name) !== $name ? strtolower($name) : strtoupper($name);
                $root = ($otherStat = @lstat('/' . $other)) !== false && $otherStat['ino'] === $stat['ino'];

                break;
            }
        }

        if ($root === null) {
            $this->markTestSkipped('no lettered directory at the root');
        }

        $this->assertSame($root, $folds->invoke(null, '/'));
    }

    public function testAnUnlistedSpellingSeveralListedLinksMatchTakesTheOneWithItsCaseForm(): void
    {
        // listedSpelling() with an identity seam standing in for HFS+: the
        // caseless step finds several listed names of the file, and the one
        // with the segment's caseForm() answers when it is the only one
        // (#282).
        $this->requireIntl();
        $m = new \ReflectionMethod(AbstractFileAnalyzer::class, 'listedSpelling');
        $id = static fn (array $file): \Closure => static fn (string $n): string => in_array($n, $file, true) ? '1:1' : '1:' . crc32($n);

        $eszett = $id(["\u{E9}\u{DF}.php", "E\u{301}\u{DF}.php", "E\u{301}SS.php"]);
        $this->assertSame("E\u{301}\u{DF}.php", $m->invoke(null, "\u{E9}\u{DF}.php", ['.', '..', "E\u{301}\u{DF}.php", "E\u{301}SS.php"], $eszett));

        $sigma = $id(["\u{3A3}a.php", "\u{3C2}a.php", "\u{3C3}a.php"]);
        $this->assertSame("\u{3A3}a.php", $m->invoke(null, "\u{3C3}a.php", ['.', '..', "\u{3A3}a.php", "\u{3C2}a.php"], $sigma));
        // Two with its form, or none: unsure, as before.
        $twins = $id(["\u{3C3}a.php", "\u{3A3}a.php", "\u{3A3}A.php", "\u{3C2}a.php"]);
        $this->assertNull($m->invoke(null, "\u{3C3}a.php", ['.', '..', "\u{3A3}a.php", "\u{3A3}A.php"], $twins));
        $this->assertNull($m->invoke(null, "\u{3C2}a.php", ['.', '..', "\u{3A3}a.php", "\u{3C3}A.php"], $id(["\u{3C2}a.php", "\u{3A3}a.php", "\u{3C3}A.php"])));
    }

    public function testLinksOfALongNameHfsPlusKeepsApartStayApartOnAnHfsPlusImage(): void
    {
        // A 255-unit name's ZERO WIDTH NON-JOINER probe is 256 units, too
        // long for HFS+ to look up: reaching nothing, it cannot say the
        // volume is not HFS+, so simple folding must not decide (#279,
        // #155). 'Σ1' and 'ς1' are two links there.
        $this->requireIntl();
        $mount = $this->attachedImage('HFS+', 'hfs155');

        try {
            $app = $mount . '/p/app';
            mkdir($app, 0777, true);
            $a = str_repeat('a', 249) . "\u{3A3}1.php";
            $b = str_repeat('a', 249) . "\u{3C2}1.php";
            file_put_contents($app . '/' . $a, "<?php\n");
            $this->assertTrue(link($app . '/' . $a, $app . '/' . $b));
            chmod($app, 0111);
            $walk = static fn (array $paths, array $patterns = []): array => (new JavaScriptFileAnalyzer())->setBasePath($mount . '/p')->setPaths($paths)->setExcludePatterns($patterns)->getPhpFilesPublic();

            $this->assertSame([$app . '/' . $a, $app . '/' . $b], $walk(['app/' . $a, 'app/' . $b]));
            $this->assertSame([$app . '/' . $a], $walk(['app/' . $a], ['app/' . $b]));
        } finally {
            @chmod($mount . '/p/app', 0755);
            $this->detachMount($mount);
        }
    }

    public function testADirectorysLetteredEntryIsSearchedOncePerWalk(): void
    {
        // foldsCase() with a $memo keeps each directory's answer, so a
        // second question lists and searches nothing (#280). $device stands
        // in for a mount at '<T>/mnt' with no lettered name below it.
        $folds = new \ReflectionMethod(AbstractFileAnalyzer::class, 'foldsCase');
        $insensitive = $this->isCaseInsensitiveFilesystem();
        mkdir($this->testDir . '/mnt/1/2', 0777, true);
        mkdir($this->testDir . '/mnt/Data');
        $mount = (string) realpath($this->testDir . '/mnt');
        $device = static fn (string $path): int => $path === $mount || str_starts_with($path, $mount . '/') ? 2 : 1;
        $listed = new class () {
            /** @var list<string> */
            public array $dirs = [];
        };
        $list = static function (string $dir) use ($listed): array {
            $listed->dirs[] = $dir;

            return scandir($dir) ?: [];
        };
        $memo = $this->noFoldAnswers();

        $this->assertSame($insensitive, $folds->invokeArgs(null, [$mount . '/1/2', $device, $list, &$memo]));
        $this->assertSame([$mount . '/1/2/' => null, $mount . '/1/' => null, $mount . '/' => $insensitive], $memo);
        $this->assertCount(3, $listed->dirs);

        // Asked again, from the same directory or another below it: nothing
        // is listed, and the answer stands.
        mkdir($mount . '/1/3');
        $this->assertSame($insensitive, $folds->invokeArgs(null, [$mount . '/1/2', $device, $list, &$memo]));
        $this->assertSame($insensitive, $folds->invokeArgs(null, [$mount . '/1/3', $device, $list, &$memo]));
        $this->assertSame([$mount . '/1/2/', $mount . '/1/', $mount . '/', $mount . '/1/3/'], $listed->dirs);
    }

    /**
     * An empty $memo for foldsCase(), typed as it fills.
     *
     * @return array<string, bool|null>
     */
    private function noFoldAnswers(): array
    {
        return [];
    }

    public function testUnicodeCaseSpellingsBelowAHugeDirectoryCostNoSearchPerSpelling(): void
    {
        // A case-insensitive APFS image, base '<mount>/123456' with no
        // letter, holding 5,000 lettered files beside an unlistable '2'
        // of hard-linked files walked under two case spellings each. Each
        // pair asks whether the volume folds case of a lettered directory
        // entry (#280); searched per pair, the walk went from 0.04 s to
        // seconds. Searched once per walk, the files cost one listing.
        $mount = $this->attachedImage('APFS', 'ci280p', '40m');

        try {
            $base = $mount . '/123456';
            mkdir($base . '/2', 0777, true);
            $paths = [];

            for ($i = 0; $i < 200; $i++) {
                file_put_contents($base . "/2/A{$i}.php", "<?php\n");
                link($base . "/2/A{$i}.php", $base . "/2/l{$i}.php");
                $paths[] = "2/A{$i}.php";
                $paths[] = "2/a{$i}.php";
            }

            chmod($base . '/2', 0111);
            $small = $this->walkSeconds($base, $paths, []);

            for ($i = 0; $i < 5000; $i++) {
                touch($base . "/f{$i}.txt");
            }

            $big = $this->walkSeconds($base, $paths, []);
            $this->assertCount(200, (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths($paths)->getPhpFilesPublic());
            $this->assertLessThan(5 * $small + 0.25, $big, sprintf('%.3f s with 5,000 files beside, %.3f s without', $big, $small));
        } finally {
            @chmod($mount . '/123456/2', 0755);
            $this->detachMount($mount);
        }
    }

    public function testALetteredDirectoryEntryIsSoughtAmongABoundedNumberOfNames(): void
    {
        // directoryEntryFolds() lstat()s at most ENTRY_PROBES lettered names
        // of a directory, those with no '.' first (#280): a directory past
        // them is passed over, one behind any number of dotted files found.
        $entry = new \ReflectionMethod(AbstractFileAnalyzer::class, 'directoryEntryFolds');
        $insensitive = $this->isCaseInsensitiveFilesystem();
        $dir = $this->testDir . '/many/';
        mkdir($dir . 'zz', 0777, true);
        $device = static fn (string $path): ?int => ($stat = @stat($path)) === false ? null : $stat['dev'];
        $volume = $device($dir);
        $list = static fn (string $dir): array => scandir($dir) ?: [];

        for ($i = 0; $i < 100; $i++) {
            touch($dir . sprintf('a%03d.txt', $i));
        }

        $this->assertSame($insensitive, $entry->invoke(null, $dir, $volume, $device, $list));

        for ($i = 0; $i < 64; $i++) {
            touch($dir . sprintf('b%03d', $i));
        }

        $this->assertNull($entry->invoke(null, $dir, $volume, $device, $list));
    }

    public function testADirectoryIsReadOnlyAsFarAsTheSearchNeeds(): void
    {
        // firstNames() reads at most ENTRY_READS names, so a huge directory
        // the walk did not list costs a bounded read, not a scandir() (#280).
        $first = new \ReflectionMethod(AbstractFileAnalyzer::class, 'firstNames');
        $dir = $this->testDir . '/huge';
        mkdir($dir);

        for ($i = 0; $i < 1100; $i++) {
            touch($dir . "/f{$i}");
        }

        $names = $first->invoke(null, $dir);
        $this->assertCount(1024, $names);
        $this->assertSame([], array_diff($names, scandir($dir) ?: []));
        $this->assertSame([], $first->invoke(null, $this->testDir . '/gone'));
        $this->assertSame([], $first->invoke(null, $dir . "\0x"));
    }

    public function testAWalkKeepsEachDirectorysLetteredEntryAnswer(): void
    {
        // The walk's case-variant pair asks volumeFoldsCase(), which keeps
        // each directory's answer in $entryFolds for the rest of the walk
        // (#280): '<mount>/123456' has no letter, so it is searched, and
        // its answer, none found, is kept.
        $mount = $this->attachedImage('APFS', 'ci280m');

        try {
            $base = $mount . '/123456';
            mkdir($base . '/2', 0777, true);
            file_put_contents($base . '/2/A.php', "<?php\n");
            $this->assertTrue(link($base . '/2/A.php', $base . '/2/l.php'));
            chmod($base . '/2', 0111);
            $analyzer = (new JavaScriptFileAnalyzer())->setBasePath($base)->setPaths(['2/A.php', '2/a.php']);

            $this->assertSame([$base . '/2/A.php'], $analyzer->getPhpFilesPublic());
            $memo = (new \ReflectionProperty(AbstractFileAnalyzer::class, 'entryFolds'))->getValue($analyzer);
            $this->assertIsArray($memo);
            $this->assertArrayHasKey(realpath($base) . '/', $memo);
            $this->assertNull($memo[realpath($base) . '/']);
        } finally {
            @chmod($mount . '/123456/2', 0755);
            $this->detachMount($mount);
        }
    }
}

// Concrete implementation for testing
class ConcreteFileAnalyzer extends AbstractFileAnalyzer
{
    protected function metadata(): AnalyzerMetadata
    {
        return new AnalyzerMetadata(
            id: 'concrete-file-analyzer',
            name: 'Concrete File Analyzer',
            description: 'Test analyzer',
            category: Category::Security,
            severity: Severity::High
        );
    }

    protected function runAnalysis(): ResultInterface
    {
        return $this->passed('Analysis completed');
    }

    // Public wrappers for testing protected methods
    /**
     * @return array<string>
     */
    public function getPhpFilesPublic(): array
    {
        return $this->getPhpFiles();
    }

    public function shouldAnalyzeFilePublic(\SplFileInfo $file): bool
    {
        return $this->shouldAnalyzeFile($file);
    }

    public function matchesPatternPublic(string $path, string $pattern): bool
    {
        return $this->matchesPattern($path, $pattern);
    }


    public function getRelativePathPublic(string $file): string
    {
        return $this->getRelativePath($file);
    }

    /**
     * @return iterable<\SplFileInfo>
     */
    public function getFilesToAnalyzePublic(): iterable
    {
        return $this->getFilesToAnalyze();
    }

    public function exposedGetBasePath(): string
    {
        return $this->getBasePath();
    }

    public function exposedGetEnvironment(): string
    {
        return $this->getEnvironment();
    }

    /**
     * @return list<string>
     */
    public function getUnreadablePathsPublic(): array
    {
        return $this->getUnreadablePaths();
    }

    /**
     * @return list<string>
     */
    public function getMissingPathsPublic(): array
    {
        return $this->getMissingPaths();
    }
}

// Filters files of its own through isExcludedPath(), as laravel's
// CsrfAnalyzer does for JavaScript, which shouldAnalyzeFile() declines.
class JavaScriptFileAnalyzer extends ConcreteFileAnalyzer
{
    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    public function keptJavaScript(array $files): array
    {
        return array_values(array_filter($files, fn (string $file): bool => ! $this->isExcludedPath($file)));
    }

    /**
     * @return list<string>
     */
    public function walkedJavaScript(): array
    {
        $files = [];

        foreach ($this->getFilesToAnalyze() as $file) {
            if ($file->getExtension() === 'js' && ! $this->isExcludedPath($file->getPathname())) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}

// A stream wrapper whose url_stat() throws, counting each call.
class ThrowingStatStreamWrapper
{
    public static int $stats = 0;

    /** @var resource|null */
    public $context;

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        self::$stats++;

        throw new \RuntimeException('url_stat: ' . $path);
    }
}

// Judges one file through isExcludedPath() inside analyze(), with no walk.
class NoWalkExcludeFileAnalyzer extends ConcreteFileAnalyzer
{
    protected function runAnalysis(): ResultInterface
    {
        return $this->passed($this->isExcludedPath($this->getBasePath() . '/app/Http/H.php') ? 'excluded' : 'kept');
    }
}

// Writes its exclude patterns straight to the protected property, bypassing
// setExcludePatterns(), as a subclass constructor might.
class DirectExcludeFileAnalyzer extends ConcreteFileAnalyzer
{
    /**
     * @param  array<string>  $patterns
     */
    public function __construct(array $patterns)
    {
        $this->excludePatterns = $patterns;
    }
}

// Walks its files inside analyze(), as real file analyzers do, so a walk that
// throws surfaces as the Error result AbstractAnalyzer::analyze() produces.
class WalkingFileAnalyzer extends ConcreteFileAnalyzer
{
    protected function runAnalysis(): ResultInterface
    {
        return $this->passed(count($this->getPhpFiles()) . ' files analyzed');
    }
}

// Fails on every walked file that holds MARKER, as a real analyzer reports a
// finding, so a test can tell the walk reached the file and analysed it.
class MarkerFileAnalyzer extends ConcreteFileAnalyzer
{
    protected function runAnalysis(): ResultInterface
    {
        $found = [];

        foreach ($this->getPhpFiles() as $file) {
            if (str_contains((string) file_get_contents($file), 'MARKER')) {
                $found[] = $this->getRelativePath($file);
            }
        }

        return $found === []
            ? $this->passed('no MARKER')
            : $this->failed('MARKER in ' . implode(', ', $found));
    }
}

// Raises a warning from each method a subclass can override on the walk's
// way, counting them, so a test can tell whether every one reached the host's
// handler or a fence swallowed some.
class WarningFileAnalyzer extends ConcreteFileAnalyzer
{
    /** @var array<string, int> */
    public array $raised = [];

    protected function isExcludedPath(string $path): bool
    {
        $this->raise('excluded');

        return parent::isExcludedPath($path);
    }

    protected function getBasePath(): string
    {
        $this->raise('base');

        return parent::getBasePath();
    }

    private function raise(string $what): void
    {
        $this->raised[$what] = ($this->raised[$what] ?? 0) + 1;
        trigger_error('SUBCLASS:' . $what, E_USER_WARNING);
    }
}

// Runs in production only, deciding in shouldRun() - which analyze() calls
// before its try - from the environment getEnvironment() reads out of .env.
class ProductionOnlyFileAnalyzer extends ConcreteFileAnalyzer
{
    protected ?array $relevantEnvironments = ['production'];

    public function shouldRun(): bool
    {
        return $this->isRelevantForCurrentEnvironment();
    }
}

// Takes a config repository, as a laravel analyzer injects one (#174).
class ConfigRepositoryFileAnalyzer extends ConcreteFileAnalyzer
{
    public function __construct(mixed $configRepository)
    {
        $this->configRepository = $configRepository;
    }
}

class FileAnalyzerConfigRepository
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private array $config)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->config) ? $this->config[$key] : $default;
    }
}

class ConfigRepositoryProductionOnlyFileAnalyzer extends ProductionOnlyFileAnalyzer
{
    public function __construct(mixed $configRepository)
    {
        $this->configRepository = $configRepository;
    }
}

class ThrowingFileAnalyzerConfigRepository
{
    public function get(string $key, mixed $default = null): mixed
    {
        throw new \RuntimeException('config store down');
    }
}

// A default typed string, as some hand-written repositories declare it.
class StringDefaultFileAnalyzerConfigRepository
{
    /**
     * @param array<string, string> $config
     */
    public function __construct(private array $config)
    {
    }

    public function get(string $key, string $default = ''): string
    {
        return $this->config[$key] ?? $default;
    }
}

// Hands back its default transformed, as a repository that normalises
// values might.
class DefaultTransformingConfigRepository
{
    public function __construct(private string $mode)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $default = is_string($default) ? $default : '';

        return match ($this->mode) {
            'upper' => strtoupper($default),
            'trim' => trim($default),
            default => $default . '-x',
        };
    }
}

// has() and get() as Laravel's Repository offers them, the default typed
// string.
class HasCapableConfigRepository
{
    /**
     * @param array<string, string> $config
     */
    public function __construct(private array $config)
    {
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->config);
    }

    public function get(string $key, string $default = ''): string
    {
        return $this->config[$key] ?? $default;
    }
}

class ThrowingHasConfigRepository
{
    public function has(string $key): bool
    {
        throw new \RuntimeException('config store down');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return 'production';
    }
}

// get() exists but call_user_func() cannot reach it.
class FileAnalyzerPrivateGetConfigRepository
{
    /**
     * @phpstan-ignore method.unused
     */
    private function get(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

// Overrides both protected gap getters, keeping them protected, as a subclass
// written before the public RecordsPathGapsInterface pair existed would.
class GapOverridingFileAnalyzer extends WalkingFileAnalyzer
{
    /**
     * @return list<string>
     */
    protected function getUnreadablePaths(): array
    {
        return ['overridden-unreadable'];
    }

    /**
     * @return list<string>
     */
    protected function getMissingPaths(): array
    {
        return ['overridden-missing'];
    }
}

// Walks, skips the walk, declines to run or throws on demand, and can run one
// analyze() nested inside its own runAnalysis(), so a test can tell which
// analyze() calls reset the path-gap records.
class SwitchableWalkFileAnalyzer extends ConcreteFileAnalyzer
{
    public bool $walk = true;

    public bool $run = true;

    public bool $walkInShouldRun = false;

    public bool $throw = false;

    public bool $throwAfterWalk = false;

    public bool $failAfterWalk = false;

    public bool $nestOnce = false;

    public bool $nestedWalks = false;

    /** @var list<string>|null */
    public ?array $nestedPaths = null;

    public int $nestedRuns = 0;

    public function shouldRun(): bool
    {
        if ($this->walkInShouldRun) {
            return $this->getPhpFiles() !== [];
        }

        return $this->run;
    }

    protected function runAnalysis(): ResultInterface
    {
        if ($this->throw) {
            throw new \RuntimeException('failed before the walk');
        }

        if ($this->walk) {
            $this->getPhpFiles();
        }

        if ($this->throwAfterWalk) {
            throw new \RuntimeException('failed after the walk');
        }

        if ($this->nestOnce) {
            $this->nestOnce = false;
            $this->walk = $this->nestedWalks;

            if ($this->nestedPaths !== null) {
                $this->setPaths($this->nestedPaths);
            }

            $this->nestedRuns++;
            $this->analyze();
            $this->walk = true;
        }

        if ($this->failAfterWalk) {
            return $this->failed('failed after the walk');
        }

        return $this->passed('done');
    }
}
