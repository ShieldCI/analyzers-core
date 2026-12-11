<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\AstParser;
use ShieldCI\AnalyzersCore\Support\ConfigFileHelper;
use ShieldCI\AnalyzersCore\Support\ConfigFileParser;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;

class ConfigFileHelperTest extends TestCase
{
    use EvaluatesUnderOpenBasedir;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/shieldci_test_'.uniqid();
        mkdir($this->tempDir, 0777, true);
        mkdir($this->tempDir.'/config', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $scanned = scandir($dir);
        if ($scanned === false) {
            return;
        }

        $files = array_diff($scanned, ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }

    public function testGetConfigPathWithBasePath(): void
    {
        $path = ConfigFileHelper::getConfigPath('/var/www/app', 'cache');
        $this->assertEquals('/var/www/app/config/cache.php', $path);

        $path = ConfigFileHelper::getConfigPath('/var/www/app', 'cache.php');
        $this->assertEquals('/var/www/app/config/cache.php', $path);
    }

    public function testGetConfigPathWithTrailingSlash(): void
    {
        $path = ConfigFileHelper::getConfigPath('/var/www/app/', 'cache');
        $this->assertEquals('/var/www/app/config/cache.php', $path);
    }

    public function testGetConfigPathWithFallback(): void
    {
        $fallback = function (string $file): string {
            return '/custom/path/'.$file;
        };

        $path = ConfigFileHelper::getConfigPath('', 'cache', $fallback);
        $this->assertEquals('/custom/path/cache.php', $path);
    }

    public function testGetConfigPathWithoutBasePath(): void
    {
        $path = ConfigFileHelper::getConfigPath('', 'cache');
        $this->assertEquals('config/cache.php', $path);
    }

    public function testFindKeyLineFindsSimpleKey(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'default' => 'file',\n    'driver' => 'redis',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(4, $line);

        $line = ConfigFileHelper::findKeyLine($configFile, 'driver');
        $this->assertEquals(5, $line);
    }

    public function testFindKeyLineIgnoresComments(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    // 'default' => 'file',\n    'default' => 'file',\n    # 'driver' => 'redis',\n    'driver' => 'redis',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(5, $line); // Should find the actual key, not the one in comment

        $line = ConfigFileHelper::findKeyLine($configFile, 'driver');
        $this->assertEquals(7, $line); // Should find the actual key, not the one in comment
    }

    public function testFindKeyLineWithParentKey(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'connections' => [\n        'mysql' => [\n            'driver' => 'mysql',\n        ],\n    ],\n    'default' => 'mysql',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'mysql', 'connections');
        $this->assertEquals(5, $line);

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(9, $line);
    }

    public function testFindKeyLineReturnsOneWhenNotFound(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'default' => 'file',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'nonexistent');
        $this->assertEquals(1, $line);
    }

    public function testFindKeyLineReturnsOneWhenFileNotFound(): void
    {
        $line = ConfigFileHelper::findKeyLine('/nonexistent/file.php', 'default');
        $this->assertEquals(1, $line);
    }

    public function testFindNestedKeyLineFindsDriverInStore(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'driver' => 'redis',\n            'connection' => 'default',\n        ],\n    ],\n];\n");

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(6, $line); // 'driver' is on line 6
    }

    public function testFindNestedKeyLineIgnoresComments(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            // 'driver' => 'redis',\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(7, $line); // Should find the actual key on line 7, not the one in comment on line 6
    }

    public function testFindNestedKeyLineFallsBackToParentKey(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'connection' => 'default',\n        ],\n    ],\n];\n");

        // Driver not found, should fallback to finding 'stores' key
        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(5, $line); // Should return line where 'redis' array starts (line 5)
    }

    public function testFindNestedKeyLineHandlesMultipleStores(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'file' => [\n            'driver' => 'file',\n        ],\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'file');
        $this->assertEquals(6, $line); // 'driver' in 'file' store is on line 6

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(9, $line); // 'driver' in 'redis' store is on line 9
    }

    public function testFindNestedKeyLineReturnsOneWhenFileNotFound(): void
    {
        $line = ConfigFileHelper::findNestedKeyLine('/nonexistent/file.php', 'stores', 'driver', 'redis');
        $this->assertEquals(1, $line);
    }

    public function testFindKeyLineWithDoubleQuotes(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    \"default\" => 'file',\n    'driver' => 'redis',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(4, $line);
    }

    public function testFindKeyLineWithSpacesAroundArrow(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'default'=> 'file',\n    'driver' =>'redis',\n    'key'  =>  'value',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(4, $line);

        $line = ConfigFileHelper::findKeyLine($configFile, 'driver');
        $this->assertEquals(5, $line);

        $line = ConfigFileHelper::findKeyLine($configFile, 'key');
        $this->assertEquals(6, $line);
    }

    public function testFindKeyLineWithNestedArrays(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'level1' => [\n        'level2' => [\n            'target' => 'value',\n        ],\n    ],\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'target', 'level2');
        // The key 'target' is on line 6 (1-indexed: 4 for level1, 5 for level2, 6 for target)
        $this->assertEquals(6, $line);
    }

    public function testFindKeyLineIgnoresKeysInStrings(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'message' => 'The key is default',\n    'default' => 'file',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(5, $line); // Should find actual key, not string content
    }

    public function testFindKeyLineHandlesEmptyFile(): void
    {
        $configFile = $this->tempDir.'/config/empty.php';
        file_put_contents($configFile, '');

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(1, $line);
    }

    public function testFindKeyLineHandlesFileWithOnlyPhpTag(): void
    {
        $configFile = $this->tempDir.'/config/minimal.php';
        file_put_contents($configFile, "<?php\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(1, $line);
    }

    public function testFindNestedKeyLineHandlesEmptyNestedArray(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n        ],\n    ],\n];\n");

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        // Should fallback to parent key
        $this->assertEquals(5, $line); // Line where 'redis' array starts
    }

    public function testFindNestedKeyLineHandlesMultipleNestedArrays(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'file' => [\n            'driver' => 'file',\n        ],\n        'redis' => [\n            'driver' => 'redis',\n            'connection' => 'default',\n        ],\n        'memcached' => [\n            'driver' => 'memcached',\n        ],\n    ],\n];\n");

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'file');
        $this->assertEquals(6, $line);

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(9, $line);

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'memcached');
        $this->assertEquals(13, $line);
    }

    public function testFindNestedKeyLineHandlesNestedKeyInComments(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            // 'driver' => 'redis',\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(7, $line); // Should find actual key, not comment
    }

    public function testFindNestedKeyLineStopsAtNextNestedArray(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'connection' => 'default',\n        ],\n        'file' => [\n            'driver' => 'file',\n        ],\n    ],\n];\n");

        // Looking for 'driver' in 'redis' should not find it in 'file'
        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(5, $line); // Should return redis array start line
    }

    public function testGetConfigPathHandlesEmptyBasePathWithNoFallback(): void
    {
        $path = ConfigFileHelper::getConfigPath('', 'cache');
        $this->assertEquals('config/cache.php', $path);
    }

    public function testGetConfigPathHandlesBasePathWithMultipleSlashes(): void
    {
        // Pinned exactly rather than by assertStringContainsString: only the
        // trailing separators are this helper's to collapse, and an interior
        // '//' must survive so the answer still points at the caller's path.
        $path = ConfigFileHelper::getConfigPath('//var//www//app//', 'cache');
        $this->assertSame('//var//www//app/config/cache.php', $path);
    }

    public function testGetConfigPathTrimsATrailingBackslashOffTheBasePath(): void
    {
        // rtrim($basePath, '/') left the backslash on, so a Windows base path
        // answered 'C:\proj\app\/config/cache.php' (#62).
        $path = ConfigFileHelper::getConfigPath('C:\\proj\\app\\', 'cache');
        $this->assertSame('C:\\proj\\app/config/cache.php', $path);
    }

    public function testGetConfigPathTreatsZeroAsARealBasePath(): void
    {
        // empty('0') is true, so a base path of '0' fell through to the
        // last-resort relative path as though none had been given.
        $path = ConfigFileHelper::getConfigPath('0', 'cache');
        $this->assertSame('0/config/cache.php', $path);
    }

    public function testGetConfigPathDoesNotConsultTheFallbackForAZeroBasePath(): void
    {
        $fallback = function (string $file): string {
            return '/framework/config/'.$file;
        };

        $path = ConfigFileHelper::getConfigPath('0', 'cache', $fallback);
        $this->assertSame('0/config/cache.php', $path);
    }

    public function testGetConfigPathWithFallbackReturningNonString(): void
    {
        $fallback = function (string $file): int {
            return 42; // Return non-string
        };

        $path = ConfigFileHelper::getConfigPath('', 'cache', $fallback);
        // Should fallback to relative path
        $this->assertEquals('config/cache.php', $path);
    }

    public function testFindKeyLineHandlesKeysWithSpecialCharacters(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'key-with-dash' => 'value',\n    'key_with_underscore' => 'value',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'key-with-dash');
        $this->assertEquals(4, $line);

        $line = ConfigFileHelper::findKeyLine($configFile, 'key_with_underscore');
        $this->assertEquals(5, $line);
    }

    public function testFindKeyLineHandlesMultilineArray(): void
    {
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'default' =>\n        'file',\n    'driver' => 'redis',\n];\n");

        $line = ConfigFileHelper::findKeyLine($configFile, 'default');
        $this->assertEquals(4, $line);
    }

    public function testFindNestedKeyLineHandlesComplexNesting(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'options' => [\n                'driver' => 'redis',\n            ],\n        ],\n    ],\n];\n");

        // This should find 'driver' within 'redis' -> 'options'
        // But our current implementation looks for 'driver' directly in 'redis'
        // So it should fallback to redis array start
        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');
        $this->assertEquals(5, $line);
    }

    public function testFindKeyLineStopsAtTopLevelKeyWithIndentationCheck(): void
    {
        // Test lines 92-100: Top-level key detection with indentation check
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'connections' => [\n        'driver' => 'mysql',\n        'host' => 'localhost',\n    ],\n    'default' => 'mysql',\n];\n");

        // Search for 'host' within 'connections'
        // When we hit 'default' (top-level key with low indentation), should stop (lines 92-100)
        $line = ConfigFileHelper::findKeyLine($configFile, 'host', 'connections');

        // Should find host (line 6) before hitting default (line 8)
        $this->assertEquals(6, $line);
    }

    public function testFindKeyLineHandlesTopLevelKeyWithLowIndentation(): void
    {
        // Test lines 92-100: Indentation check (indentLevel <= 4)
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'connections' => [\n        'driver' => 'mysql',\n        'host' => 'localhost',\n    ],\n    'default' => 'mysql',\n];\n");

        // Search for 'host' within 'connections'
        // 'default' has low indentation (4 spaces), should trigger break (line 99)
        // when searching for a key that doesn't exist after 'host'
        $line = ConfigFileHelper::findKeyLine($configFile, 'host', 'connections');

        // Should find host (line 6)
        $this->assertEquals(6, $line);

        // Test the break logic by searching for a non-existent key
        // This will hit 'default' and trigger the break (lines 92-100)
        $lineNotFound = ConfigFileHelper::findKeyLine($configFile, 'nonexistent', 'connections');
        // Should return 1 (not found) because it breaks at 'default'
        $this->assertEquals(1, $lineNotFound);
    }

    public function testFindKeyLineIgnoresNestedKeysWithHighIndentation(): void
    {
        // Test lines 92-100: Keys with high indentation (> 4) are not top-level
        $configFile = $this->tempDir.'/config/test.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'connections' => [\n        'mysql' => [\n            'driver' => 'mysql',\n            'nested_key' => 'value',\n        ],\n    ],\n];\n");

        // 'nested_key' has high indentation (12 spaces), so it shouldn't trigger break
        $line = ConfigFileHelper::findKeyLine($configFile, 'driver', 'connections');

        // Should find driver
        $this->assertEquals(6, $line);
    }

    public function testFindNestedKeyLineStopsAtTopLevelKeyWithIndentation(): void
    {
        // Test line 189: Indentation check in findNestedKeyLine
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'connection' => 'default',\n        ],\n    ],\n    'default' => 'redis',\n];\n");

        // Search for 'driver' in 'redis' store
        // When we hit 'default' (top-level, low indentation), should break (line 189)
        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');

        // Should fallback to parent key (line 195)
        $this->assertEquals(5, $line); // Returns nested array start line
    }

    public function testFindNestedKeyLineFallsBackToFindKeyLine(): void
    {
        // Test line 195: Fallback to findKeyLine when nested key not found
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'connection' => 'default',\n        ],\n    ],\n];\n");

        // Search for 'driver' in 'redis' store, but it doesn't exist
        // Should fallback to finding 'stores' key (line 195)
        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');

        // Should return line where 'stores' key is found (line 195 calls findKeyLine)
        $this->assertEquals(5, $line); // Returns nested array start, or fallback to stores key
    }

    public function testFindNestedKeyLineFallsBackWhenNestedKeyNotFound(): void
    {
        // Test line 195: Explicit fallback scenario
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'connection' => 'default',\n            // 'driver' is missing\n        ],\n    ],\n];\n");

        // Search for 'driver' which doesn't exist in 'redis'
        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis');

        // Should fallback to findKeyLine('stores') (line 195)
        $this->assertEquals(5, $line); // Should find 'stores' key or nested array start
    }

    public function testFindNestedKeyLineBreaksAtTopLevelKeyAndFallsBackToFindKeyLine(): void
    {
        // Test lines 189, 195: The loop finds a top-level key with low indentation
        // after the parent array, breaks out, and falls back to findKeyLine()
        $configFile = $this->tempDir.'/config/queue.php';
        // Structure: 'connections' parent is found, but nestedValue 'nonexistent' is never
        // found as a sub-array, so $inNestedArray stays false. When 'batching' (top-level,
        // indentation <= 4) is encountered, the break at line 189 triggers.
        // After the loop, line 195 returns findKeyLine('connections').
        $content = <<<'PHP'
<?php

return [
    'connections' => [
        'database' => [
            'table' => 'jobs',
        ],
    ],
    'batching' => [
        'table' => 'job_batches',
    ],
];
PHP;
        file_put_contents($configFile, $content);

        // Search for nestedValue 'nonexistent' which doesn't exist as a sub-array key
        // inside 'connections'. The loop will pass through without setting $inNestedArray,
        // hit 'batching' top-level key, break, and fall back to findKeyLine('connections').
        $line = ConfigFileHelper::findNestedKeyLine($configFile, 'connections', 'driver', 'nonexistent');

        // Should fall back to the line of the 'connections' parent key (line 4)
        $this->assertEquals(4, $line);
    }

    // --- parseConfigArray ---

    // =========================================================================
    // locateConfigKey() - ShieldCI/laravel#360
    // =========================================================================

    public function test_locate_config_key_returns_null_when_the_file_is_not_published(): void
    {
        $this->assertNull(
            ConfigFileHelper::locateConfigKey($this->tempDir, 'database.php', 'mysql', 'connections')
        );
    }

    public function test_locate_config_key_returns_a_relative_path_and_the_real_line(): void
    {
        file_put_contents(
            $this->tempDir.'/config/database.php',
            "<?php\n\nreturn [\n    'default' => 'mysql',\n\n    'connections' => [\n        'mysql' => [\n            'driver' => 'mysql',\n        ],\n    ],\n];\n"
        );

        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'database.php', 'mysql', 'connections');

        $this->assertNotNull($location);
        $this->assertSame('config/database.php', $location->file);
        $this->assertNotNull($location->line);

        $lines = file($this->tempDir.'/config/database.php', FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $this->assertStringContainsString("'mysql' =>", $lines[$location->line - 1]);
    }

    public function test_locate_config_key_omits_the_line_when_the_key_is_absent(): void
    {
        file_put_contents(
            $this->tempDir.'/config/database.php',
            "<?php\n\nreturn [\n    'default' => 'mysql',\n];\n"
        );

        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'database.php', 'nonexistent');

        $this->assertNotNull($location);
        $this->assertSame('config/database.php', $location->file);
        $this->assertNull($location->line);
    }

    public function test_locate_config_key_accepts_a_file_name_without_the_php_extension(): void
    {
        file_put_contents(
            $this->tempDir.'/config/session.php',
            "<?php\n\nreturn [\n    'driver' => 'file',\n];\n"
        );

        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'session', 'driver');

        $this->assertNotNull($location);
        $this->assertSame('config/session.php', $location->file);
        $this->assertSame(4, $location->line);
    }

    public function test_locate_config_key_scopes_the_search_to_the_parent_key(): void
    {
        file_put_contents(
            $this->tempDir.'/config/database.php',
            "<?php\n\nreturn [\n    'driver' => 'top-level',\n\n    'connections' => [\n        'mysql' => [\n            'driver' => 'mysql',\n        ],\n    ],\n];\n"
        );

        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'database.php', 'driver', 'connections');

        $this->assertNotNull($location);
        $this->assertNotNull($location->line);

        $lines = file($this->tempDir.'/config/database.php', FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $this->assertStringContainsString("'driver' => 'mysql'", $lines[$location->line - 1]);
    }

    // findKeyLine()'s documented contract must not shift: it still answers 1 for
    // both "file missing" and "key absent". locateConfigKey() is the way to tell
    // those apart.

    public function test_find_key_line_still_returns_one_when_the_file_is_missing(): void
    {
        $this->assertSame(1, ConfigFileHelper::findKeyLine($this->tempDir.'/config/absent.php', 'default'));
    }

    public function test_find_key_line_still_returns_one_when_the_key_is_absent(): void
    {
        $configFile = $this->tempDir.'/config/app.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'name' => 'ShieldCI',\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'nonexistent'));
    }

    // =========================================================================
    // locateNestedConfigKey() - ShieldCI/laravel#367
    // =========================================================================

    public function test_locate_nested_config_key_returns_null_when_the_file_is_not_published(): void
    {
        $this->assertNull(
            ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache.php', 'stores', 'driver', 'redis')
        );
    }

    public function test_locate_nested_config_key_returns_a_relative_path_and_the_real_line(): void
    {
        $this->writeCacheConfig(<<<'PHP'
            <?php

            return [
                'default' => 'file',

                'stores' => [
                    'file' => [
                        'driver' => 'file',
                    ],

                    'redis' => [
                        'driver' => 'redis',
                        'connection' => 'cache',
                    ],
                ],
            ];
            PHP);

        $location = ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache.php', 'stores', 'driver', 'redis');

        $this->assertNotNull($location);
        $this->assertSame('config/cache.php', $location->file);
        $this->assertNotNull($location->line);
        $this->assertStringContainsString("'driver' => 'redis'", $this->cacheConfigLine($location->line));
    }

    public function test_locate_nested_config_key_stays_inside_the_named_item(): void
    {
        // The store carries no 'driver' of its own. findKeyLine()'s parent scope only ends
        // at a top-level key, so the flat search would run on into 'dynamodb' and answer
        // with its driver line. This one stops at the store it was asked about.
        $this->writeCacheConfig(<<<'PHP'
            <?php

            return [
                'stores' => [
                    'redis' => [
                        'connection' => 'cache',
                    ],

                    'dynamodb' => [
                        'driver' => 'dynamodb',
                    ],
                ],
            ];
            PHP);

        $location = ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache.php', 'stores', 'driver', 'redis');

        $this->assertNotNull($location);
        $this->assertNotNull($location->line);
        $this->assertStringContainsString("'redis' =>", $this->cacheConfigLine($location->line));
    }

    public function test_locate_nested_config_key_falls_back_to_the_parent_line_when_the_item_is_absent(): void
    {
        $this->writeCacheConfig(<<<'PHP'
            <?php

            return [
                'stores' => [
                    'file' => [
                        'driver' => 'file',
                    ],
                ],

                'prefix' => 'shieldci',
            ];
            PHP);

        $location = ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache.php', 'stores', 'driver', 'redis');

        $this->assertNotNull($location);
        $this->assertNotNull($location->line);
        $this->assertStringContainsString("'stores' =>", $this->cacheConfigLine($location->line));
    }

    public function test_locate_nested_config_key_omits_the_line_when_the_parent_key_is_absent(): void
    {
        $this->writeCacheConfig(<<<'PHP'
            <?php

            return [
                'default' => 'file',
            ];
            PHP);

        $location = ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache.php', 'stores', 'driver', 'redis');

        $this->assertNotNull($location);
        $this->assertSame('config/cache.php', $location->file);
        $this->assertNull($location->line);
    }

    public function test_locate_nested_config_key_accepts_a_file_name_without_the_php_extension(): void
    {
        $this->writeCacheConfig(<<<'PHP'
            <?php

            return [
                'stores' => [
                    'redis' => [
                        'driver' => 'redis',
                    ],
                ],
            ];
            PHP);

        $location = ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache', 'stores', 'driver', 'redis');

        $this->assertNotNull($location);
        $this->assertSame('config/cache.php', $location->file);
    }

    // findNestedKeyLine()'s documented contract must not shift either: it still answers 1
    // for both "file missing" and "parent key absent".

    public function test_find_nested_key_line_still_returns_one_when_the_file_is_missing(): void
    {
        $this->assertSame(
            1,
            ConfigFileHelper::findNestedKeyLine($this->tempDir.'/config/absent.php', 'stores', 'driver', 'redis')
        );
    }

    public function test_find_nested_key_line_still_returns_one_when_the_parent_key_is_absent(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'default' => 'file',\n];\n");

        $this->assertSame(1, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    // =========================================================================
    // Block comments - #90
    // =========================================================================

    // A '/* */' or '/** */' block hides every line inside it, not only the ones that
    // start with '//' or '#'. A commented-out copy above the live key must not win.

    public function test_locate_nested_config_key_skips_an_item_inside_a_block_comment(): void
    {
        $this->writeCacheConfig(self::CACHE_WITH_COMMENTED_STORE);

        $location = ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache.php', 'stores', 'driver', 'main');

        $this->assertNotNull($location);
        $this->assertSame(11, $location->line);
        $this->assertStringContainsString("'driver' => 'file'", $this->cacheConfigLine(11));
    }

    public function test_find_nested_key_line_skips_an_item_inside_a_block_comment(): void
    {
        $this->writeCacheConfig(self::CACHE_WITH_COMMENTED_STORE);

        $this->assertSame(
            11,
            ConfigFileHelper::findNestedKeyLine($this->tempDir.'/config/cache.php', 'stores', 'driver', 'main')
        );
    }

    public function test_locate_config_key_skips_a_top_level_key_inside_a_block_comment(): void
    {
        file_put_contents($this->tempDir.'/config/cors.php', <<<'PHP'
            <?php

            return [
                /*
                'allowed_origins' => ['*'],
                */
                'allowed_origins' => ['https://example.com'],
            ];
            PHP);

        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'cors.php', 'allowed_origins');

        $this->assertNotNull($location);
        $this->assertSame(7, $location->line);
        $this->assertSame(7, ConfigFileHelper::findKeyLine($this->tempDir.'/config/cors.php', 'allowed_origins'));
    }

    public function test_find_key_line_skips_a_block_commented_key_within_the_parent(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                'stores' => [
                    /*
                    'driver' => 'redis',
                    */
                    'driver' => 'file',
                ],
            ];
            PHP);

        $this->assertSame(8, ConfigFileHelper::findKeyLine($configFile, 'driver', 'stores'));

        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'cache.php', 'driver', 'stores');
        $this->assertNotNull($location);
        $this->assertSame(8, $location->line);
    }

    public function test_find_key_line_skips_a_key_inside_a_docblock(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                /**
                 * 'default' => 'redis',
                 */
                'default' => 'file',
            ];
            PHP);

        $this->assertSame(7, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_key_line_skips_a_single_line_block_comment(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                /* 'default' => 'redis', */
                'default' => 'file',
            ];
            PHP);

        $this->assertSame(5, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_a_key_that_only_exists_inside_a_block_comment_is_absent(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                'prefix' => 'shieldci',
                /*
                'default' => 'redis',
                */
            ];
            PHP);

        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'cache.php', 'default');

        $this->assertNotNull($location);
        $this->assertNull($location->line);
        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    // Comment markers inside a string are not comments. The per-line strip cut a line at
    // the '//' of a URL and lost every key after it.

    public function test_find_key_line_reads_past_a_url_on_the_same_line(): void
    {
        $configFile = $this->tempDir.'/config/services.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                'url' => 'http://example.com', 'default' => 'file',
            ];
            PHP);

        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_key_line_does_not_open_a_comment_at_a_glob_in_a_string(): void
    {
        $configFile = $this->tempDir.'/config/filesystems.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                'url' => 'http://example.com/storage/*',
                'default' => 'local',
            ];
            PHP);

        $this->assertSame(5, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_key_line_finds_a_live_key_after_a_comment_on_the_same_line(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                /*
                 * Legacy store. */ 'default' => 'file',
            ];
            PHP);

        $this->assertSame(5, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_a_top_level_key_behind_a_block_comment_still_ends_the_parent_scope(): void
    {
        // Indentation is measured on the line as written. Measured on the stripped line,
        // the comment's trailing space would push 'queue' past column 4 and the search
        // would run on into its 'connection'.
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                'stores' => [
                    'file' => [],
                ],
                /* moved */ 'queue' => [
                    'connection' => 'redis',
                ],
            ];
            PHP);

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    private const CACHE_WITH_COMMENTED_STORE = <<<'PHP'
        <?php

        return [
            'stores' => [
                /*
                'main' => [
                    'driver' => 'redis',
                ],
                */
                'main' => [
                    'driver' => 'file',
                ],
            ],
        ];
        PHP;

    private function writeCacheConfig(string $contents): void
    {
        file_put_contents($this->tempDir.'/config/cache.php', $contents."\n");
    }

    private function cacheConfigLine(int $line): string
    {
        $lines = file($this->tempDir.'/config/cache.php', FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);

        return $lines[$line - 1];
    }

    // --- Reaching the parse failures these methods would otherwise discard ---


    /**
     * The two AST methods now live on ConfigFileParser; what is left here is a deprecated
     * delegate kept so released callers keep working. These pin the delegate to the instance it
     * forwards to, rather than restating the parsing behaviour ConfigFileParserTest already
     * covers -- if the two ever disagree, the deprecation has silently become a behaviour
     * change.
     */
    public function test_the_deprecated_parse_config_array_matches_the_instance_it_delegates_to(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, "<?php\n\nreturn [\n    'name' => 'Laravel',\n    'debug' => true,\n];\n");

        $this->assertSame(
            (new ConfigFileParser(new AstParser()))->parseArray($file),
            ConfigFileHelper::parseConfigArray($file)
        );
    }

    public function test_the_deprecated_find_nested_array_key_line_matches_the_instance_it_delegates_to(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\n\nreturn [\n    'channels' => [\n        'single' => [\n            'driver' => 'single',\n        ],\n    ],\n];\n");

        $this->assertSame(
            (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($file, 'channels', 'single'),
            ConfigFileHelper::findNestedArrayKeyLine($file, 'channels', 'single')
        );
    }

    /**
     * The delegates share ConfigFileParser's lookup, so a closure return above the config must
     * not replace it through them either (#240).
     */
    public function test_the_deprecated_delegates_read_the_top_level_return_not_a_closure_above_it(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\n\n\$fallback = function () {\n    return ['unrelated' => 1];\n};\n\nreturn [\n    'channels' => [\n        'single' => [],\n    ],\n];\n");

        $this->assertSame(['channels'], array_keys(ConfigFileHelper::parseConfigArray($file)));
        $this->assertSame(9, ConfigFileHelper::findNestedArrayKeyLine($file, 'channels', 'single'));
    }

    /**
     * The reason the delegate is deprecated rather than simply kept: it builds its own parser,
     * so there is nowhere for a caller to read the failure from, and a config that would not
     * parse is reported identically to one that defines no keys.
     */
    public function test_the_deprecated_delegate_cannot_tell_an_unparseable_config_from_an_empty_one(): void
    {
        $broken = $this->tempDir.'/config/broken.php';
        file_put_contents($broken, "<?php\n\nreturn [\n    'name' => \n];\n");

        $empty = $this->tempDir.'/config/empty.php';
        file_put_contents($empty, "<?php\n\nreturn [];\n");

        $this->assertSame([], ConfigFileHelper::parseConfigArray($broken));
        $this->assertSame([], ConfigFileHelper::parseConfigArray($empty));
    }

    /**
     * A config file under a base path outside open_basedir is not one that can be read, so
     * it is reported as not published - null - instead of letting the refusal reach the
     * host's error handler (#121); findKeyLine() and findNestedKeyLine(), which read it
     * directly, give their can't-read answer of 1. The same file inside open_basedir is
     * still located.
     */
    public function test_a_config_file_outside_open_basedir_is_not_located(): void
    {
        $config = "<?php\n\nreturn [\n    'default' => 'mysql',\n    'connections' => [\n        'mysql' => [\n            'driver' => 'mysql',\n        ],\n    ],\n];\n";
        $root = $this->makeOpenBasedirFixture(['in/config/database.php' => $config, 'out/config/database.php' => $config]);

        try {
            $in = var_export($root . '/in', true);
            $out = var_export($root . '/out', true);
            $outFile = var_export($root . '/out/config/database.php', true);
            $helper = '\\' . ConfigFileHelper::class . '::';

            $cases = [
                'locateConfigKey' => "{$helper}locateConfigKey({$out}, 'database', 'default')",
                'locateNestedConfigKey' => "{$helper}locateNestedConfigKey({$out}, 'database', 'connections', 'driver', 'mysql')",
                'findKeyLine' => "{$helper}findKeyLine({$outFile}, 'default')",
                'findNestedKeyLine' => "{$helper}findNestedKeyLine({$outFile}, 'connections', 'driver', 'mysql')",
                'readable-locateConfigKey' => "{$helper}locateConfigKey({$in}, 'database', 'default')?->line",
                'readable-locateNestedConfigKey' => "{$helper}locateNestedConfigKey({$in}, 'database', 'connections', 'driver', 'mysql')?->line",
            ];
            $expected = [
                'locateConfigKey' => 'null',
                'locateNestedConfigKey' => 'null',
                'findKeyLine' => '1',
                'findNestedKeyLine' => '1',
                'readable-locateConfigKey' => '4',
                'readable-locateNestedConfigKey' => '7',
                '(printed)' => '',
            ];
            $answers = [];

            foreach (['laravel', 'strict', 'none'] as $handler) {
                $answers[$handler] = $this->evaluateUnderOpenBasedir($cases, $handler, [$root . '/in']);
            }

            $this->assertSame(['laravel' => $expected, 'strict' => $expected, 'none' => $expected], $answers);
        } finally {
            $this->removeOpenBasedirFixture($root);
        }
    }
}
