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

    // =========================================================================
    // The array the file returns is preferred over code above it
    // =========================================================================

    public function test_find_key_line_reads_the_returned_array_not_a_closure_above_it(): void
    {
        $configFile = $this->tempDir.'/config/octane.php';
        file_put_contents($configFile, "<?php\n\$fallback = function () {\n    return ['server' => 'octane'];\n};\n\nreturn [\n    'server' => 'swoole',\n];\n");

        $this->assertSame(7, ConfigFileHelper::findKeyLine($configFile, 'server'));
    }

    /**
     * Code above the file's own return that holds an array of the same shape. None of it is
     * the config the file returns.
     *
     * @return array<string, array{string}>
     */
    public static function codeAboveTheReturn(): array
    {
        $array = "[\n    'stores' => [\n        'redis' => [\n            'driver' => 'octane',\n        ],\n    ],\n]";
        $indented = static fn (int $by): string => str_replace("\n", "\n".str_repeat(' ', $by), $array);

        return [
            'a closure' => ["\$fallback = function () {\n    return ".$indented(4).";\n};"],
            'a named function' => ["function fallback(): array\n{\n    return ".$indented(4).";\n}"],
            'a class method' => ["class Fallback\n{\n    public function get(): array\n    {\n        return ".$indented(8).";\n    }\n}"],
            'an arrow function' => ["\$fallback = fn () => ".$array.';'],
            'a variable' => ['$fallback = '.$array.';'],
        ];
    }

    private function writeConfigWithCodeAbove(string $above): string
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\n".$above."\n\nreturn [\n    'stores' => [\n        'redis' => [\n            'driver' => 'swoole',\n        ],\n    ],\n];\n");

        return $configFile;
    }

    private function lineContaining(string $file, string $needle): int
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);

        foreach ($lines as $index => $line) {
            if (str_contains($line, $needle)) {
                return $index + 1;
            }
        }

        $this->fail("No line contains {$needle}");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeAboveTheReturn')]
    public function test_find_key_line_prefers_the_returned_array(string $above): void
    {
        $configFile = $this->writeConfigWithCodeAbove($above);

        $this->assertSame($this->lineContaining($configFile, "'swoole'"), ConfigFileHelper::findKeyLine($configFile, 'driver'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeAboveTheReturn')]
    public function test_find_key_line_with_a_parent_prefers_the_returned_array(string $above): void
    {
        $configFile = $this->writeConfigWithCodeAbove($above);

        $this->assertSame($this->lineContaining($configFile, "'swoole'"), ConfigFileHelper::findKeyLine($configFile, 'driver', 'stores'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeAboveTheReturn')]
    public function test_locate_config_key_prefers_the_returned_array(string $above): void
    {
        $configFile = $this->writeConfigWithCodeAbove($above);

        $this->assertSame(
            $this->lineContaining($configFile, "'swoole'"),
            ConfigFileHelper::locateConfigKey($this->tempDir, 'cache', 'driver', 'stores')?->line
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeAboveTheReturn')]
    public function test_find_nested_key_line_prefers_the_returned_array(string $above): void
    {
        $configFile = $this->writeConfigWithCodeAbove($above);

        $this->assertSame(
            $this->lineContaining($configFile, "'swoole'"),
            ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis')
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeAboveTheReturn')]
    public function test_locate_nested_config_key_prefers_the_returned_array(string $above): void
    {
        $configFile = $this->writeConfigWithCodeAbove($above);

        $this->assertSame(
            $this->lineContaining($configFile, "'swoole'"),
            ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'cache', 'stores', 'driver', 'redis')?->line
        );
    }

    /**
     * A nested item the returned array lacks still falls back to the parent's line in that
     * array, not to a parent of the same name in code above it.
     */
    public function test_find_nested_key_line_falls_back_to_the_parent_in_the_returned_array(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\n\$fallback = [\n    'stores' => [],\n];\n\nreturn [\n    'stores' => [\n        'file' => [],\n    ],\n];\n");

        $this->assertSame(8, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * A key the returned array only reaches through a variable is not in its lines, so the
     * whole file is read and the variable's array answers, as before. A named item is in
     * them, whatever its value, so it answers its own line.
     */
    public function test_a_key_the_returned_array_reaches_through_a_variable_is_still_located(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\n\$redis = ['driver' => 'redis'];\n\nreturn [\n    'stores' => [\n        'redis' => \$redis,\n    ],\n];\n");

        $this->assertSame(3, ConfigFileHelper::findKeyLine($configFile, 'driver'));
        $this->assertSame(3, ConfigFileHelper::locateConfigKey($this->tempDir, 'cache', 'driver')?->line);
        $this->assertSame(7, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    public function test_a_file_that_does_not_parse_is_read_whole_as_before(): void
    {
        $configFile = $this->tempDir.'/config/octane.php';
        file_put_contents($configFile, "<?php\n\$fallback = function () {\n    return ['server' => 'octane'];\n};\n\nreturn [\n    'server' => \n];\n");

        $this->assertSame(3, ConfigFileHelper::findKeyLine($configFile, 'server'));
    }

    public function test_a_file_without_an_array_return_is_read_whole_as_before(): void
    {
        $configFile = $this->tempDir.'/config/octane.php';
        file_put_contents($configFile, "<?php\n\n\$config = [\n    'server' => 'swoole',\n];\n\nreturn \$config;\n");

        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'server'));
    }

    // =========================================================================
    // A key-like string inside a value is not a key
    // =========================================================================

    public function test_find_key_line_skips_a_key_written_inside_a_quoted_value(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\nreturn [\n    'help' => \"set 'default' => 'redis' to enable\",\n    'default' => 'file',\n];\n");

        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_key_line_skips_a_key_written_inside_a_single_quoted_value(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\nreturn [\n    'help' => 'set \"default\" => redis to enable',\n    'default' => 'file',\n];\n");

        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_key_line_skips_a_key_written_inside_an_interpolated_value(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\nreturn [\n    'help' => \"set 'default' => '{\$store}' to enable\",\n    'default' => 'file',\n];\n");

        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_key_line_skips_a_key_written_inside_a_nowdoc_value(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\nreturn [\n    'help' => <<<'TXT'\n    'default' => 'redis'\n    TXT,\n    'default' => 'file',\n];\n");

        $this->assertSame(6, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_key_line_skips_a_key_written_inside_a_heredoc_value(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\nreturn [\n    'help' => <<<TXT\n    'default' => 'redis'\n    TXT,\n    'default' => 'file',\n];\n");

        $this->assertSame(6, ConfigFileHelper::findKeyLine($configFile, 'default'));
    }

    public function test_find_nested_key_line_skips_an_item_written_inside_a_value(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => [\n        'note' => \"add 'redis' => [ 'driver' => 'redis' ] here\",\n        'redis' => [\n            'driver' => 'phpredis',\n        ],\n    ],\n];\n");

        $this->assertSame(7, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * Only a value is blanked: a key keeps its text when a comment sits before its arrow,
     * and its name in comments or values does not move the answer.
     */
    public function test_keys_are_still_found_beside_values_and_comments_that_name_them(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, <<<'PHP'
            <?php

            return [
                // 'default' => 'redis',
                'note' => 'default',
                'default' /* the store */ => 'file',
                'stores' => [
                    'redis' => [
                        'driver' => 'redis',
                    ],
                ],
            ];
            PHP);

        $this->assertSame(6, ConfigFileHelper::findKeyLine($configFile, 'default'));
        $this->assertSame(9, ConfigFileHelper::findKeyLine($configFile, 'driver', 'stores'));
        $this->assertSame(9, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    // =========================================================================
    // A top-level key ends the parent scope before anything on its line is read
    // =========================================================================

    public function test_a_top_level_key_ends_the_parent_scope_before_its_own_line_is_searched(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'stores' => ['file' => []],\n    'queue' => ['connection' => 'redis'],\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
        $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'cache', 'connection', 'stores');
        $this->assertNotNull($location);
        $this->assertNull($location->line);
    }

    /**
     * In a file indented by two spaces, a child of the parent sits at column 4. It is deeper
     * than the parent, so the target on its line is still found.
     */
    public function test_a_child_line_of_a_shallow_indented_parent_is_still_searched(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n  'stores' => [\n    'redis' => ['connection' => 'cache'],\n  ],\n  'queue' => ['connection' => 'redis'],\n];\n");

        $this->assertSame(5, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    /**
     * A parent written on the `return [` line sits at column 0, so its siblings at column 4
     * are deeper than it. Such a sibling still ends the scope once its own line is searched.
     */
    public function test_a_sibling_deeper_than_its_parent_still_ends_the_parent_scope(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\n\nreturn ['stores' => [\n        'file' => [],\n    ],\n    'queue' => [\n        'connection' => 'redis',\n    ],\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    // =========================================================================
    // Review round 1
    // =========================================================================

    private function writeConfig(string $contents): string
    {
        $configFile = $this->tempDir.'/config/fixture.php';
        file_put_contents($configFile, $contents);

        return $configFile;
    }

    /**
     * A blanked multi-line value keeps its closing quote, so its last line does not start
     * with the `]` after it and read as the item closing.
     */
    public function test_a_blanked_multi_line_value_does_not_close_the_nested_item(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'connections' => [\n        'redis' => [\n            'cert' => implode(PHP_EOL, ['-----BEGIN\nabc\n-----END-----']),\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $this->assertSame(8, ConfigFileHelper::findNestedKeyLine($configFile, 'connections', 'driver', 'redis'));
    }

    /**
     * A parent written flush left has its children at its own column. They are inside its
     * brackets, so the scope runs on through them.
     */
    public function test_a_flush_left_parent_scope_holds_its_children(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n'stores' => [\n'file' => ['driver' => 'file'],\n],\n];\n");

        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'driver', 'stores'));
    }

    /**
     * A file that does not parse is read as before: an unbalanced quote does not turn every
     * key after it into a blanked value.
     */
    public function test_keys_after_an_unbalanced_quote_are_still_found(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'name' => 'foo,\n    'default' => 'file',\n    'other' => 'x',\n];\n");

        $this->assertSame(5, ConfigFileHelper::findKeyLine($configFile, 'other'));
    }

    /**
     * In a file that does not parse, the parent scope still ends at a top-level key.
     */
    public function test_a_parent_scope_in_a_file_that_does_not_parse_ends_at_a_top_level_key(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'file' => 'foo,\n    ],\n    'queue' => [\n        'connection' => 'redis',\n    ],\n    'host' => 'x',\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'missing', 'stores'));
    }

    /**
     * PHP's lexer ends a line at "\r\n", at a lone "\r" and at "\n" (#258), and the key's
     * line is counted the same way whatever ends the file's lines: through a block comment
     * and a multi-line string spanning several of them, inside the returned array or not.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('configLineEndings')]
    public function test_a_key_line_counts_lines_as_the_parser_does(string $end): void
    {
        $configFile = $this->writeConfig(implode($end, [
            '<?php',
            '/* a',
            "   'server' => 'in a comment',",
            '*/',
            'return [',
            "    'note' => \"one",
            "        'server' => 'in a string',",
            '    ",',
            "    'server' => 's',",
            "    'stores' => [",
            "        'redis' => [",
            "            'driver' => 'redis',",
            '        ],',
            '    ],',
            '];',
            '',
        ]));

        $this->assertSame(9, ConfigFileHelper::findKeyLine($configFile, 'server'));
        $this->assertSame(12, ConfigFileHelper::findKeyLine($configFile, 'driver', 'stores'));
        $this->assertSame(12, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function configLineEndings(): array
    {
        return ['LF' => ["\n"], 'CRLF' => ["\r\n"], 'lone CR' => ["\r"]];
    }

    /**
     * A file mixing lone "\r" and "\n" numbers its lines as the parser does too (#258).
     */
    public function test_a_key_line_in_a_file_mixing_line_ends_counts_each_end(): void
    {
        $configFile = $this->writeConfig("<?php\r// a\n\r/* b\r c */\rreturn [\r\n    'server' => 's',\n];\r");

        $this->assertSame(7, ConfigFileHelper::findKeyLine($configFile, 'server'));
    }

    /**
     * PHP counts a lone carriage return as a line break, and so does the line scan (#258), so
     * the returned array's lines line up with the scan's and the key in it is found on the
     * line the parser numbers, not the nested one.
     */
    public function test_a_lone_carriage_return_does_not_shift_the_returned_array(): void
    {
        $configFile = $this->writeConfig("<?php\n// a\r// b\r// c\rreturn [\n    'server' => 's',\n    'nested' => [\n        'server' => 'n',\n    ],\n];\n");

        $this->assertSame(6, ConfigFileHelper::findKeyLine($configFile, 'server'));
    }

    /**
     * The returned array decides the whole answer when it holds the parent: an item it lacks
     * answers its parent's line there, not the item in code above the return.
     */
    public function test_the_parent_in_the_returned_array_beats_the_item_in_code_above(): void
    {
        $configFile = $this->writeConfig("<?php\n\$f = fn () => ['stores' => [\n    'redis' => ['driver' => 'a'],\n]];\nreturn [\n    'stores' => [\n        'file' => ['driver' => 'file'],\n    ],\n];\n");

        $this->assertSame(6, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * Once the parent's brackets close, its scope is over, also when the next key follows a
     * block comment that closes on its line and so is indented past column 4 as written.
     */
    public function test_a_top_level_key_after_a_multi_line_comment_close_ends_the_parent_scope(): void
    {
        $configFile = $this->writeConfig("<?php\n\nreturn [\n    'stores' => [\n        'file' => [],\n    ],\n    /*\n     * moved */ 'queue' => ['connection' => 'redis'],\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    /**
     * A parent whose value opens no bracket has no brackets to follow, so its scope ends at
     * the next top-level key, before anything on that key's line is read.
     */
    public function test_a_parent_without_an_array_ends_at_the_next_top_level_key(): void
    {
        $configFile = $this->writeConfig("<?php\n\nreturn [\n    'stores' => \$stores,\n    'queue' => ['connection' => 'redis'],\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    /**
     * A parent whose array opens on the line after its key is followed into that array.
     */
    public function test_a_parent_whose_bracket_opens_on_the_next_line_is_followed(): void
    {
        $configFile = $this->writeConfig("<?php\n\nreturn [\n    'stores' =>\n        [\n            'connection' => 'cache',\n        ],\n    'queue' => ['connection' => 'redis'],\n];\n");

        $this->assertSame(6, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    /**
     * Repeated lookups in one file give the same answers as the first, and a changed file
     * is read afresh.
     */
    public function test_repeated_lookups_follow_the_file_contents(): void
    {
        $configFile = $this->writeConfig("<?php\n\$f = ['server' => 'a'];\nreturn [\n    'server' => 'b',\n];\n");

        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'server'));
        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'absent'));
        $this->assertSame(4, ConfigFileHelper::findKeyLine($configFile, 'server'));

        file_put_contents($configFile, "<?php\n\$f = ['server' => 'a'];\n\nreturn [\n    'server' => 'b',\n];\n");
        $this->assertSame(5, ConfigFileHelper::findKeyLine($configFile, 'server'));
    }

    // =========================================================================
    // Review round 2
    // =========================================================================

    /**
     * A parent key written more than once: when the first copy's brackets close without the
     * key, the search goes on to the next copy.
     */
    public function test_the_search_moves_on_to_a_later_copy_of_the_parent_key(): void
    {
        $configFile = $this->writeConfig("<?php\n\nreturn [\n    'connections' => [\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n    'redis' => [\n        'default' => [\n            'host' => '127.0.0.1',\n        ],\n    ],\n];\n");

        $this->assertSame(11, ConfigFileHelper::findKeyLine($configFile, 'host', 'redis'));
    }

    /**
     * As in Laravel's broadcasting.php, where 'options' appears under several connections
     * and only a later one holds 'cluster'.
     */
    public function test_a_key_under_the_second_of_two_same_named_parents_is_found(): void
    {
        $configFile = $this->writeConfig(<<<'PHP'
            <?php

            return [
                'connections' => [
                    'reverb' => [
                        'options' => [
                            'host' => env('REVERB_HOST'),
                        ],
                    ],
                    'pusher' => [
                        'options' => [
                            'cluster' => env('PUSHER_APP_CLUSTER'),
                        ],
                    ],
                ],
            ];
            PHP);

        $this->assertSame(12, ConfigFileHelper::findKeyLine($configFile, 'cluster', 'options'));
    }

    /**
     * A bracket inside a key is text, not code, so it neither opens nor closes the scope.
     */
    public function test_a_bracket_inside_a_key_does_not_keep_the_parent_scope_open(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'a[' => 'x',\n    ],\n    'queue' => [\n        'connection' => 'redis',\n    ],\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    /**
     * When the returned array holds the parent, a parent-scoped key it lacks is absent: a
     * same-named parent in code above the return does not answer for it, as with
     * findNestedKeyLine().
     */
    public function test_a_parent_in_the_returned_array_without_the_key_does_not_fall_back_to_code_above(): void
    {
        $configFile = $this->writeConfig("<?php\n\$f = fn () => [\n'stores' => [\n'connection' => 'x',\n],\n];\nreturn [\n'stores' => [\n'file' => [],\n],\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
        $this->assertNull(ConfigFileHelper::locateConfigKey($this->tempDir, 'fixture', 'connection', 'stores')?->line);
    }

    /**
     * A parent the returned array does not hold is still looked for in the whole file.
     */
    public function test_a_parent_only_in_code_above_the_return_is_still_searched(): void
    {
        $configFile = $this->writeConfig("<?php\n\$stores = ['stores' => [\n    'redis' => ['connection' => 'cache'],\n]];\n\nreturn [\n    'cache' => \$stores,\n];\n");

        $this->assertSame(3, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    // =========================================================================
    // Review round 3
    // =========================================================================

    /**
     * A later copy of the parent whose value opens no bracket holds nothing, so the keys
     * after it on later lines are its siblings, not its children.
     */
    public function test_later_scalar_copy_of_parent_does_not_take_in_its_siblings(): void
    {
        file_put_contents($this->tempDir.'/config/plans.php', "<?php\nreturn [\n    'stores' => [\n        'file' => ['driver' => 'file'],\n    ],\n    'limiter' => [\n        'stores' => 'redis',\n        'connection' => 'x',\n    ],\n];\n");

        $this->assertNull(ConfigFileHelper::locateConfigKey($this->tempDir, 'plans', 'connection', 'stores')?->line);
    }

    /**
     * In a file that does not parse, the parent scope ends at the first top-level key after
     * the first copy, as it always did: no later copy is searched.
     */
    public function test_a_file_that_does_not_parse_searches_only_the_first_copy_of_the_parent(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'file' => ['driver' => 'file'],\n        'bad' => ,\n    ],\n    'limiter' => [\n        'stores' => 'redis',\n        'connection' => 'x',\n    ],\n];\n");

        $this->assertSame(1, ConfigFileHelper::findKeyLine($configFile, 'connection', 'stores'));
    }

    /**
     * A nested parent whose value is a variable ends on its own line, so the items after it
     * inside the same array are not its children.
     */
    public function test_a_nested_parent_without_an_array_holds_nothing(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'cache' => [\n        'stores' => \$s,\n        'redis' => [\n            'connection' => 'q',\n        ],\n    ],\n];\n");

        $this->assertNull(ConfigFileHelper::locateConfigKey($this->tempDir, 'fixture', 'connection', 'stores')?->line);
    }

    /**
     * php-parser releases below the newest raise deprecations on newer PHP (5.6.0 calls
     * SplObjectStorage::attach() on PHP 8.5). The parse runs inside the lookup, so a host
     * handler that throws for every notice must not see one.
     */
    public function test_a_notice_raised_while_parsing_never_reaches_a_host_handler_that_throws(): void
    {
        $configFile = $this->writeConfig("<?php\n\n\$fallback = ['default' => 'redis'];\n\nreturn [\n    'default' => 'file',\n];\n");

        $noisy = new class () extends AstParser {
            public function parseCode(string $code, ?string $origin = null, ?callable $translateLine = null): array
            {
                trigger_error('deprecated inside the parser', E_USER_DEPRECATED);

                return parent::parseCode($code, $origin, $translateLine);
            }
        };

        $this->assertSame([6, 6], $this->lookUpWithParser($noisy, $configFile));
    }

    public function test_a_parser_that_throws_leaves_the_file_read_as_text(): void
    {
        $configFile = $this->writeConfig("<?php\n\n\$fallback = ['default' => 'redis'];\n\nreturn [\n    'default' => 'file',\n];\n");

        $throwing = new class () extends AstParser {
            public function parseCode(string $code, ?string $origin = null, ?callable $translateLine = null): array
            {
                throw new \RuntimeException('parser broke');
            }
        };

        $this->assertSame([3, 3], $this->lookUpWithParser($throwing, $configFile));
    }

    /**
     * findKeyLine() and locateConfigKey() for 'default', with $parser held in place of the
     * helper's own and a host handler that throws for every notice.
     *
     * @return array{int, int|null}
     */
    private function lookUpWithParser(AstParser $parser, string $configFile): array
    {
        $held = new \ReflectionProperty(ConfigFileHelper::class, 'parser');
        $memo = new \ReflectionProperty(ConfigFileHelper::class, 'lastRead');
        $previous = $held->getValue();
        $held->setValue(null, $parser);
        $memo->setValue(null, null);

        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $line = ConfigFileHelper::findKeyLine($configFile, 'default');
            $memo->setValue(null, null);
            $location = ConfigFileHelper::locateConfigKey($this->tempDir, 'fixture', 'default');
        } finally {
            restore_error_handler();
            $held->setValue(null, $previous);
            $memo->setValue(null, null);
        }

        return [$line, $location?->line];
    }

    // =========================================================================
    // findNestedKeyLine() follows brackets, not indentation (#296)
    // =========================================================================

    #[\PHPUnit\Framework\Attributes\DataProvider('indentUnits')]
    public function test_a_nested_key_is_found_whatever_the_indentation(string $unit): void
    {
        $config = "<?php\n\nreturn [\n    'default' => 'redis',\n    'stores' => [\n        'array' => [\n            'driver' => 'array',\n        ],\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n];\n";
        $configFile = $this->writeConfig(str_replace('    ', $unit, $config));

        $this->assertSame(10, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
        $this->assertSame(10, ConfigFileHelper::locateNestedConfigKey($this->tempDir, 'fixture', 'stores', 'driver', 'redis')?->line);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function indentUnits(): array
    {
        return ['4 spaces' => ['    '], '2 spaces' => ['  '], 'tab' => ["\t"], '1 space' => [' '], 'none' => ['']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('keysAroundASubArray')]
    public function test_a_nested_key_after_or_holding_a_sub_array_is_found(string $key, int $line): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'memcached' => [\n            'driver' => 'memcached',\n            'options' => [\n                1 => 2,\n            ],\n            'servers' => [],\n            'lock' => 'x',\n        ],\n    ],\n];\n");

        $this->assertSame($line, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', $key, 'memcached'));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function keysAroundASubArray(): array
    {
        return [
            'an array value' => ['options', 6],
            'an array value after a sub-array' => ['servers', 9],
            'a scalar after a sub-array' => ['lock', 10],
        ];
    }

    /**
     * The named item is a key, however its value is written. Line 4 holds the item and line 6
     * the key, unless the value takes fewer lines.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('itemValues')]
    public function test_the_named_item_is_found_however_its_value_is_written(string $item, int $line): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n{$item}\n        'file' => ['driver' => 'file'],\n    ],\n];\n");

        $this->assertSame($line, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function itemValues(): array
    {
        return [
            'array()' => ["        'redis' => array(\n            'driver' => 'redis',\n        ),", 5],
            'array () with a space' => ["        'redis' => ARRAY (\n            'driver' => 'redis',\n        ),", 5],
            'the bracket on the next line' => ["        'redis' =>\n        [\n            'driver' => 'redis',\n        ],", 6],
            'the arrow on the next line' => ["        'redis'\n            => ['url' => 'x'],", 4],
            'array_merge()' => ["        'redis' => array_merge([\n            'driver' => 'redis',\n        ], \$x),", 5],
            'array_merge() with the key in a later argument' => ["        'redis' => array_merge(['url' => 'x'], array_filter([\n            'driver' => 'redis',\n        ])),", 5],
            'array() right after the arrow' => ["        'redis' =>array(\n            'driver' => 'redis',\n        ),", 5],
            'array and its bracket on separate lines' => ["        'redis' => array\n            (\n            'driver' => 'redis',\n        ),", 6],
            'a method named array, spaced from its arrow' => ["        'redis' => \$c-> array('x', [\n            'driver' => 'redis',\n        ]),", 5],
            'a method named array' => ["        'redis' => config()->array('x', [\n            'driver' => 'redis',\n        ]),", 5],
            'a callback before the array' => ["        'redis' => array_map(fn (\$v) => \$v, [\n            'driver' => 'redis',\n        ]),", 5],
            'a ternary' => ["        'redis' => \$x ? ['url' => 'x'] : [\n            'driver' => 'redis',\n        ],", 5],
            'a match arm' => ["        'redis' => match (\$x) {\n            'driver' => ['url' => 'x'],\n            default => ['driver' => 'redis'],\n        },", 6],
            'a spread after a key' => ["        'redis' => [\n            'url' => 'x',\n            ...(\$x ? ['driver' => 'redis'] : []),\n        ],", 6],
            'a variable' => ["        'redis' => \$redis,", 4],
            'a string' => ["        'redis' => 'x',", 4],
            'the last item before a sibling\'s key' => ["        'redis' => null,\n        'driver' => 'x',", 4],
            'an array only the key of which is deeper' => ["        'redis' => [\n            'options' => ['driver' => 'no'],\n        ],", 4],
            'an array holding the key in an unkeyed element' => ["        'redis' => [\n            ['driver' => 'no'],\n        ],", 4],
            'no item' => ["        'array' => ['driver' => 'array'],", 3],
            'a static method named array' => ["        'redis' => Config::array('x', [\n            'driver' => 'redis',\n        ]),", 5],
            'a function whose name ends in array' => ["        'redis' => to_array([\n            'driver' => 'redis',\n        ]),", 5],
            'a spread as the first element' => ["        'redis' => [...(\$x ? [\n            'driver' => 'redis',\n        ] : []), 'url' => 1],", 5],
        ];
    }

    public function test_a_same_named_key_in_a_siblings_sub_array_is_not_the_item(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'a' => [\n            'redis' => [\n                'driver' => 'no',\n            ],\n        ],\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $this->assertSame(10, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    public function test_a_deeper_key_does_not_win_over_the_items_own(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'redis' => [\n            'o' => env('X', [\n                'driver' => 'no',\n            ]),\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $this->assertSame(8, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * A bracket, comma or arrow in a string is text, and `<=>` is not an arrow.
     */
    public function test_punctuation_that_is_not_structure_does_not_move_the_nested_key(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        '],' => \"], 'redis' => [ {\$x['a']} (\",\n        'redis' => [\n            'a' => \$x <=> \$y,\n            'b[' => '], ) => ',\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $this->assertSame(8, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * The parent inside the fewest brackets is the one read, wherever the deeper copies are,
     * also when its item does not hold the key.
     */
    public function test_a_later_copy_of_the_parent_is_searched_for_the_nested_key(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'a' => ['stores' => 'x'],\n    'b' => ['stores' => [\n        'redis' => [],\n    ]],\n    'stores' => [\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        $this->assertSame(9, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
        $this->assertSame(8, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'missing', 'redis'));
    }

    /**
     * Brackets cannot be followed in a file that does not parse, so its lines are read as text.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nestedLookupsInAFileThatDoesNotParse')]
    public function test_a_nested_key_in_a_file_that_does_not_parse_is_read_as_text(string $key, string $item, int $line): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'file' => [\n            'driver' => 'file',\n        ],\n        'redis' => [\n            'driver' => 'redis',\n            'options' => [\n                'x' => 1,\n            ],\n            'late' => 1,\n        ],\n    ],\n    'bad' => ,\n];\n");

        $this->assertSame($line, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', $key, $item));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function nestedLookupsInAFileThatDoesNotParse(): array
    {
        return [
            'the key' => ['driver', 'redis', 8],
            'a key the item lacks' => ['missing', 'file', 4],
            'a key after a sub-array' => ['late', 'redis', 7],
            'an item the parent lacks' => ['driver', 'missing', 3],
        ];
    }

    /**
     * The copies of the parent nearest the top of the returned array are the config's: a
     * deeper one never answers for them, whether it comes before or after.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parentsWithADeeperCopy')]
    public function test_a_deeper_copy_of_the_parent_does_not_answer(string $items, int $line): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n{$items}];\n");

        $this->assertSame($line, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function parentsWithADeeperCopy(): array
    {
        $deeper = "    'legacy' => [\n        'stores' => [\n            'redis' => [\n                'driver' => 'no',\n            ],\n        ],\n    ],\n";

        return [
            'after an item without the key' => ["    'stores' => [\n        'redis' => [\n            'url' => 'x',\n        ],\n    ],\n".$deeper, 4],
            'after an item without an array' => ["    'stores' => [\n        'redis' => \$redis,\n    ],\n".$deeper, 4],
            'after a parent without the item' => ["    'stores' => [],\n".$deeper, 3],
            'before the key' => [$deeper."    'stores' => [\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n", 12],
            'before a parent without the item' => [$deeper."    'stores' => [],\n", 10],
        ];
    }

    /**
     * Copies of the parent at the same depth are searched in order: the first whose item
     * holds the key answers, then the first that holds the item, then the first copy.
     */
    public function test_copies_of_the_parent_at_the_same_depth_are_searched_in_order(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'a' => ['stores' => 'x'],\n    'b' => ['stores' => [\n        'redis' => [],\n    ]],\n    'c' => ['stores' => [\n        'redis' => ['driver' => 'redis'],\n    ]],\n];\n");

        $this->assertSame(8, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
        $this->assertSame(5, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'missing', 'redis'));
        $this->assertSame(3, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'missing'));
    }

    /**
     * An item written more than once in the parent: the first copy that holds the key
     * answers, and failing that the first copy.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parentsHoldingTheItemTwice')]
    public function test_a_later_copy_of_the_item_is_searched_for_the_nested_key(string $stores, int $item, int $key): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => {$stores},\n];\n");

        $this->assertSame($key, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
        $this->assertSame($item, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'missing', 'redis'));
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function parentsHoldingTheItemTwice(): array
    {
        return [
            'in two arguments' => ["array_merge([\n        'redis' => ['url' => 1],\n    ], [\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ])", 4, 7],
            'in a closure' => ["value(static function (): array {\n        if (\$a = ['redis' => 0]) {\n        }\n\n        return [\n            'redis' => [\n                'driver' => 'redis',\n            ],\n        ];\n    })", 4, 9],
        ];
    }

    /**
     * A parent key with its arrow on the next line is found on a first lookup, and on one
     * after another lookup has had the file parsed.
     */
    public function test_a_parent_with_its_arrow_on_the_next_line_is_found_whatever_was_looked_up_before(): void
    {
        $other = $this->tempDir.'/config/other.php';
        file_put_contents($other, "<?php\nreturn ['other' => 1];\n");
        $configFile = $this->writeConfig("<?php\nreturn [\n    'default' => 'redis',\n    'stores'\n        => [\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n];\n");

        ConfigFileHelper::findKeyLine($other, 'other');
        $this->assertSame(7, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));

        ConfigFileHelper::findKeyLine($other, 'other');
        $this->assertSame(4, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'missing'));

        ConfigFileHelper::findKeyLine($other, 'other');
        $this->assertSame(3, ConfigFileHelper::findKeyLine($configFile, 'default'));
        $this->assertSame(7, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    /**
     * A parent nested in itself thousands of times is searched once, not once per copy: a
     * walk per copy takes several seconds here, and one walk a few milliseconds.
     */
    public function test_a_parent_nested_in_itself_is_searched_once(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn ".str_repeat("['stores' => \n", 4000).'1'.str_repeat(']', 4000).";\n");

        $start = hrtime(true);

        $this->assertSame(2, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
        $this->assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * The whole file is searched when the returned array does not hold the parent.
     */
    public function test_a_parent_only_in_code_above_the_return_is_searched_for_the_nested_key(): void
    {
        $configFile = $this->writeConfig("<?php\n\$cache = [\n    'stores' => [\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n];\n\nreturn [\n    'cache' => \$cache,\n];\n");

        $this->assertSame(5, ConfigFileHelper::findNestedKeyLine($configFile, 'stores', 'driver', 'redis'));
    }

    // =========================================================================
    // The shallowest copy of a key answers (#317)
    // =========================================================================

    /**
     * Without a parent, the top-level key answers, not a same-named key nested in an item
     * written above it, as Laravel's cache.php has 'prefix' under a store and at the top.
     */
    public function test_a_top_level_key_beats_a_nested_copy_written_above_it(): void
    {
        $configFile = $this->tempDir.'/config/cache.php';
        file_put_contents($configFile, "<?php\nreturn [\n    'default' => 'redis',\n    'stores' => [\n        'redis' => [\n            'driver' => 'redis',\n            'prefix' => 'r',\n        ],\n    ],\n    'prefix' => '',\n];\n");

        $this->assertSame(10, ConfigFileHelper::findKeyLine($configFile, 'prefix'));
        $this->assertSame(10, ConfigFileHelper::locateConfigKey($this->tempDir, 'cache', 'prefix')?->line);
    }

    /**
     * A key written only nested still answers, at its shallowest copy.
     */
    public function test_a_key_written_only_nested_answers_its_shallowest_copy(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'default' => 'redis',\n    'stores' => [\n        'redis' => [\n            'driver' => 'redis',\n            'prefix' => 'r',\n            'options' => ['nested' => ['prefix' => 'deep']],\n        ],\n    ],\n];\n");

        $this->assertSame(7, ConfigFileHelper::findKeyLine($configFile, 'prefix'));
    }

    /**
     * A key written only at the top answers its own line.
     */
    public function test_a_key_written_only_at_the_top_answers_its_line(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'stores' => [\n        'redis' => [\n            'driver' => 'redis',\n        ],\n    ],\n    'prefix' => '',\n];\n");

        $this->assertSame(8, ConfigFileHelper::findKeyLine($configFile, 'prefix'));
    }

    /**
     * With a parent, a direct key of the parent answers, not a same-named key deeper inside
     * an earlier sibling.
     */
    public function test_a_direct_key_of_the_parent_beats_a_deeper_copy_in_an_earlier_sibling(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'connections' => [\n        'failover' => [\n            'map' => [\n                'redis' => 1,\n            ],\n        ],\n        'redis' => [\n            'host' => 'x',\n        ],\n    ],\n];\n");

        $this->assertSame(9, ConfigFileHelper::findKeyLine($configFile, 'redis', 'connections'));
        $this->assertSame(9, ConfigFileHelper::locateConfigKey($this->tempDir, 'fixture', 'redis', 'connections')?->line);
    }

    /**
     * The same with the deeper copy one level down, in the sibling's own array.
     */
    public function test_a_direct_key_of_the_parent_beats_a_key_of_an_earlier_sibling(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'connections' => [\n        'mysql' => [\n            'driver' => 'mysql',\n        ],\n        'driver' => 'x',\n    ],\n];\n");

        $this->assertSame(7, ConfigFileHelper::findKeyLine($configFile, 'driver', 'connections'));
    }

    /**
     * With a parent, only its shallowest copies count, so a copy of it nested in another
     * item above the real one does not answer.
     */
    public function test_a_deeper_copy_of_the_parent_does_not_answer_for_its_key(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'legacy' => [\n        'connections' => [\n            'redis' => 1,\n        ],\n    ],\n    'connections' => [\n        'redis' => [\n            'host' => 'x',\n        ],\n    ],\n];\n");

        $this->assertSame(9, ConfigFileHelper::findKeyLine($configFile, 'redis', 'connections'));
    }

    /**
     * A plain parent with no decoys answers its direct key.
     */
    public function test_a_direct_key_of_a_plain_parent_answers(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'default' => 'mysql',\n    'connections' => [\n        'mysql' => [\n            'host' => 'm',\n        ],\n        'redis' => [\n            'host' => 'r',\n        ],\n    ],\n];\n");

        $this->assertSame(8, ConfigFileHelper::findKeyLine($configFile, 'redis', 'connections'));
    }

    /**
     * A key written on the parent's own line is one of its keys.
     */
    public function test_a_key_on_the_parent_line_is_found(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'connections' => ['redis' => 1],\n];\n");

        $this->assertSame(3, ConfigFileHelper::findKeyLine($configFile, 'redis', 'connections'));
    }

    /**
     * A key that is no direct key of the parent is still found deeper inside it, the
     * shallowest copy first, even when a deeper one comes first.
     */
    public function test_a_key_deeper_inside_the_parent_answers_its_shallowest_copy(): void
    {
        $configFile = $this->writeConfig("<?php\nreturn [\n    'connections' => [\n        'a' => [\n            'b' => ['host' => 'deep'],\n        ],\n        'c' => [\n            'host' => 'x',\n        ],\n    ],\n];\n");

        $this->assertSame(8, ConfigFileHelper::findKeyLine($configFile, 'host', 'connections'));
    }

    /**
     * A shallower copy of the parent whose value is no array does not hide a deeper copy
     * that holds the key, as Laravel's database.php has 'default' at the top and under redis.
     */
    public function test_a_shallower_scalar_copy_of_the_parent_does_not_hide_the_real_one(): void
    {
        $f = $this->writeConfig("<?php\nreturn [\n    'default' => env('DB_CONNECTION', 'sqlite'),\n    'redis' => [\n        'default' => [\n            'host' => '127.0.0.1',\n        ],\n    ],\n];\n");
        $this->assertSame(6, ConfigFileHelper::findKeyLine($f, 'host', 'default'));
    }

    /**
     * Nor does a shallower array copy of the parent that lacks the key.
     */
    public function test_a_shallower_array_copy_of_the_parent_without_the_key_does_not_hide_the_real_one(): void
    {
        $f = $this->writeConfig("<?php\nreturn [\n    'connections' => [\n        'redis' => [\n            'queue' => 'default',\n        ],\n    ],\n    'redis' => ['client' => 'x'],\n];\n");
        $this->assertSame(5, ConfigFileHelper::findKeyLine($f, 'queue', 'redis'));
    }
}
