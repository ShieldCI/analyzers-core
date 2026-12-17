<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Enums\ParseFailureCause;
use ShieldCI\AnalyzersCore\Support\AstParser;
use ShieldCI\AnalyzersCore\Support\ConfigFileParser;
use ShieldCI\AnalyzersCore\Tests\Support\FakeRecordingParser;

class ConfigFileParserTest extends TestCase
{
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

        foreach (array_diff($scanned, ['.', '..']) as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }

    public function testFindNestedArrayKeyLineReturnsLineForAuthoredKey(): void
    {
        $configFile = $this->tempDir.'/config/logging.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'default' => env('LOG_CHANNEL', 'stack'),\n    'channels' => [\n        'stack' => [\n            'driver' => 'stack',\n            'channels' => ['single'],\n        ],\n        'single' => [\n            'driver' => 'single',\n            'level' => env('LOG_LEVEL', 'debug'),\n        ],\n    ],\n];\n");

        $this->assertSame(6, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($configFile, 'channels', 'stack'));
        $this->assertSame(10, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($configFile, 'channels', 'single'));
    }

    public function testFindNestedArrayKeyLineReturnsNullForMissingKey(): void
    {
        $configFile = $this->tempDir.'/config/logging.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'channels' => [\n        'single' => [\n            'driver' => 'single',\n        ],\n    ],\n];\n");

        $this->assertNull((new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($configFile, 'channels', 'laravel-cloud-socket'));
    }

    public function testFindNestedArrayKeyLineIgnoresStringValuesWithSameName(): void
    {
        // 'single' appears as a string value inside the stack channel list, but is
        // NOT authored as its own channel sub-array — must not be treated as authored.
        $configFile = $this->tempDir.'/config/logging.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'channels' => [\n        'stack' => [\n            'driver' => 'stack',\n            'channels' => ['single'],\n        ],\n    ],\n];\n");

        $this->assertNull((new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($configFile, 'channels', 'single'));
    }

    public function testFindNestedArrayKeyLineReturnsNullWhenParentMissing(): void
    {
        $configFile = $this->tempDir.'/config/logging.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'default' => 'stack',\n];\n");

        $this->assertNull((new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($configFile, 'channels', 'single'));
    }

    public function testFindNestedArrayKeyLineReturnsNullWhenFileNotFound(): void
    {
        $this->assertNull((new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine('/nonexistent/file.php', 'channels', 'single'));
    }

    public function testFindNestedArrayKeyLineReturnsNullWhenReturnIsNotArray(): void
    {
        // File parses, but the returned expression is not an array.
        $configFile = $this->tempDir.'/config/logging.php';
        file_put_contents($configFile, "<?php\n\nreturn 'not-an-array';\n");

        $this->assertNull((new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($configFile, 'channels', 'single'));
    }

    public function testFindNestedArrayKeyLineSkipsNonStringKeyedItems(): void
    {
        // Both the top-level array and the parent array contain list (non-keyed) items
        // before the targeted keys, exercising the skip branches in both loops.
        $configFile = $this->tempDir.'/config/logging.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'first-value',\n    'channels' => [\n        'list-item',\n        'single' => [\n            'driver' => 'single',\n        ],\n    ],\n];\n");

        $this->assertSame(7, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($configFile, 'channels', 'single'));
    }

    public function testParseConfigArrayExtractsStringValues(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'name' => 'MyApp',
    'url' => 'https://example.com',
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertArrayHasKey('name', $result);
        $this->assertSame('MyApp', $result['name']['value']);
        $this->assertFalse($result['name']['isEnvCall']);
        $this->assertSame('https://example.com', $result['url']['value']);
    }

    public function testParseConfigArrayExtractsBoolAndNull(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'debug' => false,
    'maintenance' => true,
    'secret' => null,
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertFalse($result['debug']['value']);
        $this->assertTrue($result['maintenance']['value']);
        $this->assertNull($result['secret']['value']);
    }

    public function testParseConfigArrayDetectsEnvCallWithoutDefault(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'key' => env('APP_KEY'),
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertTrue($result['key']['isEnvCall']);
        $this->assertNull($result['key']['value']);
        $this->assertFalse($result['key']['isLiteral']);
        $this->assertFalse($result['key']['envHasDefault']);
        $this->assertNull($result['key']['envDefault']);
        $this->assertFalse($result['key']['envDefaultIsLiteral']);
    }

    public function testParseConfigArrayDetectsEnvCallWithDefault(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'debug' => env('APP_DEBUG', false),
    'name' => env('APP_NAME', 'Laravel'),
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertTrue($result['debug']['isEnvCall']);
        $this->assertTrue($result['debug']['envHasDefault']);
        $this->assertFalse($result['debug']['envDefault']);
        $this->assertTrue($result['name']['isEnvCall']);
        $this->assertTrue($result['name']['envHasDefault']);
        $this->assertSame('Laravel', $result['name']['envDefault']);
    }

    public function testParseConfigArrayRecordsLineNumbers(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'name' => 'App',
    'debug' => false,
    'key' => env('APP_KEY'),
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertSame(3, $result['name']['line']);
        $this->assertSame(4, $result['debug']['line']);
        $this->assertSame(5, $result['key']['line']);
    }

    public function testParseConfigArrayReturnsEmptyForNonExistentFile(): void
    {
        $result = (new ConfigFileParser(new AstParser()))->parseArray('/non/existent/config.php');

        $this->assertSame([], $result);
    }

    public function testParseConfigArrayReturnsEmptyForFileWithoutReturn(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, '<?php echo "no return";');

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertSame([], $result);
    }

    public function testParseConfigArraySkipsNonStringKeys(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'valid' => 'yes',
    0 => 'numeric key skipped',
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertArrayHasKey('valid', $result);
        $this->assertCount(1, $result);
    }

    /**
     * A constant's value is not in the file, so it is not read. Its name is not its value:
     * 'cipher' => APP_CIPHER used to come back as the string 'APP_CIPHER'.
     */
    public function test_a_constant_is_unread_rather_than_its_own_name(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'max' => PHP_INT_MAX,
    'cipher' => APP_CIPHER,
    'same_site' => Cookie::SAMESITE_LAX,
PHP);

        foreach (['max', 'cipher', 'same_site'] as $key) {
            $this->assertNull($result[$key]['value'], $key);
            $this->assertFalse($result[$key]['isLiteral'], $key);
            $this->assertFalse($result[$key]['isEnvCall'], $key);
        }
    }

    public function test_literal_values_are_flagged_as_literal_including_null(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'name' => 'App',
    'port' => 3306,
    'ratio' => 0.5,
    'debug' => FALSE,
    'secret' => null,
PHP);

        foreach (['name', 'port', 'ratio', 'debug', 'secret'] as $key) {
            $this->assertTrue($result[$key]['isLiteral'], $key);
        }

        $this->assertFalse($result['debug']['value']);
        $this->assertNull($result['secret']['value']);
    }

    public function test_unreadable_expressions_are_not_literal(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'dir' => __DIR__,
    'interpolated' => "{$prefix}-app",
    'call' => storage_path('app'),
    'mixed_concat' => 'base64:' . APP_KEY_CONST,
    'negated_const' => -SOME_CONST,
    'negated_string' => -'1',
PHP);

        foreach (['dir', 'interpolated', 'call', 'mixed_concat', 'negated_const', 'negated_string'] as $key) {
            $this->assertNull($result[$key]['value'], $key);
            $this->assertFalse($result[$key]['isLiteral'], $key);
        }
    }

    public function test_concatenated_literal_strings_are_folded(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'key' => 'base64:' . 'c2Vj' . 'cmV0',
PHP);

        $this->assertSame('base64:c2VjcmV0', $result['key']['value']);
        $this->assertTrue($result['key']['isLiteral']);
    }

    public function test_signed_numbers_are_folded(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'minus' => -1,
    'plus' => +1.5,
PHP);

        $this->assertSame(-1, $result['minus']['value']);
        $this->assertTrue($result['minus']['isLiteral']);
        $this->assertSame(1.5, $result['plus']['value']);
        $this->assertTrue($result['plus']['isLiteral']);
    }

    public function test_scalar_casts_of_literals_are_applied(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'bool' => (bool) true,
    'int' => (int) '30',
    'float' => (float) '1.5',
    'string' => (string) false,
    'nested' => (string) (int) '5',
    'cast_null' => (bool) null,
PHP);

        $this->assertTrue($result['bool']['value']);
        $this->assertSame(30, $result['int']['value']);
        $this->assertSame(1.5, $result['float']['value']);
        $this->assertSame('', $result['string']['value']);
        $this->assertSame('5', $result['nested']['value']);
        $this->assertFalse($result['cast_null']['value']);

        foreach (['bool', 'int', 'float', 'string', 'nested', 'cast_null'] as $key) {
            $this->assertTrue($result[$key]['isLiteral'], $key);
        }
    }

    /**
     * (array) and (object) do not produce a scalar, a cast cannot make an unread value read,
     * and a float that has no int value would warn on PHP 8.5 rather than cast.
     */
    public function test_casts_that_give_no_scalar_literal_are_unread(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'array' => (array) 'x',
    'object' => (object) 'x',
    'const' => (bool) SOME_CONST,
    'overflow' => (int) 1e1000,
    'too_big' => (int) 1e20,
PHP);

        foreach (['array', 'object', 'const', 'overflow', 'too_big'] as $key) {
            $this->assertNull($result[$key]['value'], $key);
            $this->assertFalse($result[$key]['isLiteral'], $key);
        }
    }

    /**
     * The config/app.php and config/session.php that ship with Laravel 11+ wrap env() in a
     * cast. The cast used to hide the call, so the entry read as an unread non-env value.
     */
    public function test_a_cast_around_env_is_still_an_env_call(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'debug' => (bool) env('APP_DEBUG', false),
    'lifetime' => (int) env('SESSION_LIFETIME', 120),
    'truthy' => (bool) env('X', 'yes'),
    'stringified' => (string) env('SESSION_SAME_SITE', 'lax'),
PHP);

        $this->assertTrue($result['debug']['isEnvCall']);
        $this->assertTrue($result['debug']['envHasDefault']);
        $this->assertFalse($result['debug']['envDefault']);
        $this->assertSame(120, $result['lifetime']['envDefault']);
        $this->assertTrue($result['truthy']['envDefault']);
        $this->assertSame('lax', $result['stringified']['envDefault']);

        foreach (['debug', 'lifetime', 'truthy', 'stringified'] as $key) {
            $this->assertNull($result[$key]['value'], $key);
            $this->assertFalse($result[$key]['isLiteral'], $key);
            $this->assertTrue($result[$key]['envDefaultIsLiteral'], $key);
        }
    }

    public function test_a_cast_env_call_without_a_default_has_no_default(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'debug' => (bool) env('APP_DEBUG'),
PHP);

        $this->assertTrue($result['debug']['isEnvCall']);
        $this->assertFalse($result['debug']['envHasDefault']);
        $this->assertNull($result['debug']['envDefault']);
        $this->assertFalse($result['debug']['envDefaultIsLiteral']);
    }

    /**
     * The default is env()'s `default` parameter, not whatever sits second: with named
     * arguments the second argument can be the key.
     */
    public function test_a_named_env_default_is_read_by_name_not_position(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'reordered' => (bool) env(default: false, key: 'APP_DEBUG'),
    'named' => env('SESSION_SAME_SITE', default: 'lax'),
    'key_only' => env(key: 'APP_DEBUG'),
PHP);

        $this->assertTrue($result['reordered']['envHasDefault']);
        $this->assertFalse($result['reordered']['envDefault']);
        $this->assertTrue($result['reordered']['envDefaultIsLiteral']);

        $this->assertSame('lax', $result['named']['envDefault']);

        $this->assertTrue($result['key_only']['isEnvCall']);
        $this->assertFalse($result['key_only']['envHasDefault']);
    }

    /**
     * PHP function names are case-insensitive, so Env() and ENV() are env() calls.
     */
    public function test_env_is_matched_case_insensitively(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'title' => Env('APP_DEBUG', true),
    'upper' => (bool) ENV('APP_DEBUG', false),
    'qualified' => \env('APP_DEBUG', true),
PHP);

        foreach (['title', 'upper', 'qualified'] as $key) {
            $this->assertTrue($result[$key]['isEnvCall'], $key);
            $this->assertTrue($result[$key]['envHasDefault'], $key);
        }

        $this->assertTrue($result['title']['envDefault']);
        $this->assertFalse($result['upper']['envDefault']);
    }

    /**
     * env(...) makes a Closure; it does not call env().
     */
    public function test_a_first_class_callable_env_is_not_an_env_call(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'resolver' => env(...),
PHP);

        $this->assertFalse($result['resolver']['isEnvCall']);
        $this->assertFalse($result['resolver']['envHasDefault']);
        $this->assertFalse($result['resolver']['isLiteral']);
        $this->assertNull($result['resolver']['value']);
    }

    /**
     * envDefault null is two readings -- a literal null default, or a default that could not
     * be read -- and envDefaultIsLiteral is what separates them.
     */
    public function test_env_default_literalness_separates_null_from_unread(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'unread' => env('SESSION_SAME_SITE', Cookie::SAMESITE_STRICT),
    'null' => env('SESSION_SAME_SITE', null),
    'array_cast' => (array) env('X', 'a'),
PHP);

        $this->assertTrue($result['unread']['envHasDefault']);
        $this->assertNull($result['unread']['envDefault']);
        $this->assertFalse($result['unread']['envDefaultIsLiteral']);

        $this->assertTrue($result['null']['envHasDefault']);
        $this->assertNull($result['null']['envDefault']);
        $this->assertTrue($result['null']['envDefaultIsLiteral']);

        $this->assertTrue($result['array_cast']['isEnvCall']);
        $this->assertNull($result['array_cast']['envDefault']);
        $this->assertFalse($result['array_cast']['envDefaultIsLiteral']);
    }

    public function test_entries_that_are_not_env_calls_have_no_env_default(): void
    {
        $result = $this->parseBody(<<<'PHP'
    'name' => 'App',
    'cast' => (bool) true,
PHP);

        foreach (['name', 'cast'] as $key) {
            $this->assertFalse($result[$key]['isEnvCall'], $key);
            $this->assertFalse($result[$key]['envHasDefault'], $key);
            $this->assertFalse($result[$key]['envDefaultIsLiteral'], $key);
        }
    }

    /**
     * @return array<string, array{value: mixed, line: int, isEnvCall: bool, envDefault: mixed, envHasDefault: bool, isLiteral: bool, envDefaultIsLiteral: bool}>
     */
    private function parseBody(string $items): array
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, "<?php\nreturn [\n".$items."\n];\n");

        return (new ConfigFileParser(new AstParser()))->parseArray($file);
    }

    public function testParseConfigArrayReturnsNullForComplexValues(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'connections' => ['sqlite', 'mysql'],
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertArrayHasKey('connections', $result);
        $this->assertNull($result['connections']['value']);
        $this->assertFalse($result['connections']['isLiteral']);
        $this->assertFalse($result['connections']['isEnvCall']);
    }

    public function testParseConfigArrayExtractsIntegerValues(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'port' => 3306,
    'timeout' => 30.5,
];
PHP);

        $result = (new ConfigFileParser(new AstParser()))->parseArray($file);

        $this->assertSame(3306, $result['port']['value']);
        $this->assertSame(30.5, $result['timeout']['value']);
    }

    /**
     * Without an injected parser both methods build a throwaway one, so the ParseFailure
     * they record dies with it and an unparseable config is indistinguishable from a config
     * that simply does not define the key. These tests pin the parameter that lets a caller
     * keep the evidence. They do not move the coverage number -- `$parser ?? new AstParser()`
     * is a single line, and phpunit.xml enables line coverage, not path coverage -- so do
     * not delete them as redundant with the null-parser tests above.
     */
    public function test_parse_config_array_records_the_failure_on_an_injected_parser(): void
    {
        $configFile = $this->tempDir.'/config/broken.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'driver' => 'single',\n");

        $parser = new AstParser();

        $this->assertSame([], (new ConfigFileParser($parser))->parseArray($configFile));

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame($configFile, $failures[0]->path);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
        $this->assertTrue($parser->hasFailure($configFile));
    }

    public function test_find_nested_array_key_line_records_the_failure_on_an_injected_parser(): void
    {
        $configFile = $this->tempDir.'/config/broken_logging.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'channels' => [\n        'single' => [\n");

        $parser = new AstParser();

        $this->assertNull(
            (new ConfigFileParser($parser))->findNestedArrayKeyLine($configFile, 'channels', 'single')
        );

        $this->assertTrue($parser->hasFailure($configFile));
        $this->assertSame(ParseFailureCause::SyntaxError, $parser->failures()[0]->cause);
    }

    /**
     * A path that was never readable never reaches a parser, but it is still a file the
     * caller was pointed at and got nothing back for, so it is still recorded.
     */
    public function test_parse_config_array_records_an_unreadable_path_on_an_injected_parser(): void
    {
        $missing = $this->tempDir.'/config/absent.php';
        $parser = new AstParser();

        $this->assertSame([], (new ConfigFileParser($parser))->parseArray($missing));

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::Unreadable, $failures[0]->cause);
    }

    /**
     * A config that parses cleanly leaves the injected parser's log empty. Guards against
     * the parameter turning every call into a reported failure.
     */
    public function test_an_injected_parser_records_nothing_for_a_config_that_parses(): void
    {
        $configFile = $this->tempDir.'/config/fine.php';
        file_put_contents($configFile, "<?php\n\nreturn [\n    'driver' => 'single',\n];\n");

        $parser = new AstParser();
        $config = (new ConfigFileParser($parser))->parseArray($configFile);

        $this->assertArrayHasKey('driver', $config);
        $this->assertSame([], $parser->failures());
    }

    /**
     * The class asks for a contract, not for AstParser. A double that is plainly not an
     * AstParser must still drive it, and must be the thing that gets asked -- otherwise the
     * parameter is decoration and a consumer passing its own parser would silently get a
     * throwaway's results and an empty failure log.
     */
    public function test_reads_through_whatever_recording_parser_it_was_given(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, "<?php\n\nreturn [\n    'name' => 'Laravel',\n];\n");

        $parser = new FakeRecordingParser();

        $this->assertSame([], (new ConfigFileParser($parser))->parseArray($file));
        $this->assertSame([$file], $parser->parsedPaths);
    }

    public function test_find_nested_array_key_line_reads_through_the_injected_parser_too(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\n\nreturn [\n    'channels' => [\n        'single' => [],\n    ],\n];\n");

        $parser = new FakeRecordingParser();

        $this->assertNull((new ConfigFileParser($parser))->findNestedArrayKeyLine($file, 'channels', 'single'));
        $this->assertSame([$file], $parser->parsedPaths);
    }

    /**
     * The config a file returns is the return at its top level. A return inside a closure,
     * function or `if` above it belongs to that code and must not replace the config (#240).
     */
    public function test_a_closure_return_above_the_config_does_not_replace_it(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

$fallback = function () {
    return ['unrelated' => 1];
};

return [
    'server' => 'swoole',
    'max_execution_time' => 30,
];
PHP);

        $this->assertSame(['server', 'max_execution_time'], array_keys($result));
        $this->assertSame('swoole', $result['server']['value']);
        $this->assertSame(8, $result['server']['line']);
    }

    public function test_a_function_return_above_the_config_does_not_replace_it(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

function helper() {
    return 'x';
}

return ['server' => 'swoole'];
PHP);

        $this->assertSame(['server'], array_keys($result));
        $this->assertSame('swoole', $result['server']['value']);
    }

    public function test_a_return_inside_an_if_guarded_function_does_not_replace_the_config(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if (! function_exists('cfg_default')) {
    function cfg_default() {
        return 'x';
    }
}

return ['server' => 'swoole'];
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_find_nested_array_key_line_skips_a_closure_return_above_the_config(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, <<<'PHP'
<?php

$fallback = function () {
    return ['channels' => ['decoy' => []]];
};

return [
    'channels' => [
        'single' => [],
    ],
];
PHP);

        $parser = new ConfigFileParser(new AstParser());

        $this->assertSame(9, $parser->findNestedArrayKeyLine($file, 'channels', 'single'));
        $this->assertNull($parser->findNestedArrayKeyLine($file, 'channels', 'decoy'));
    }

    public function test_a_closure_inside_the_returned_array_is_still_read_as_part_of_it(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php

return [
    'server' => 'swoole',
    'nested' => [
        'child' => 1,
        'cb' => function () {
            return ['x' => 1];
        },
    ],
];
PHP);

        $parser = new ConfigFileParser(new AstParser());

        $this->assertSame(['server', 'nested'], array_keys($parser->parseArray($file)));
        $this->assertSame(6, $parser->findNestedArrayKeyLine($file, 'nested', 'child'));
    }

    public function test_the_return_under_a_namespace_statement_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

namespace App;

$fallback = function () {
    return ['unrelated' => 1];
};

return ['server' => 'swoole'];
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_the_return_inside_a_braced_namespace_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

namespace App {
    function helper() {
        return 'x';
    }

    return ['server' => 'swoole'];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_a_braced_namespace_without_a_return_is_passed_over(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

namespace Helpers {
    function helper() {
        return ['unrelated' => 1];
    }
}

namespace {
    return ['server' => 'swoole'];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_the_return_after_a_strict_types_declare_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

declare(strict_types=1);

return ['server' => 'swoole'];
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_the_return_inside_a_declare_block_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

declare(ticks=1) {
    $fallback = function () {
        return ['unrelated' => 1];
    };

    return ['server' => 'swoole'];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_the_return_inside_a_bare_block_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

{
    $fallback = function () {
        return ['unrelated' => 1];
    };

    return ['server' => 'swoole'];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_a_top_level_return_that_is_not_an_array_reads_nothing_even_after_a_nested_array_return(): void
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, <<<'PHP'
<?php

$fallback = function () {
    return ['channels' => ['single' => []]];
};

return $fallback();
PHP);

        $parser = new ConfigFileParser(new AstParser());

        $this->assertSame([], $parser->parseArray($file));
        $this->assertNull($parser->findNestedArrayKeyLine($file, 'channels', 'single'));
    }

    public function test_a_return_only_inside_a_closure_means_the_file_returns_nothing(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

$fallback = function () {
    return ['unrelated' => 1];
};
PHP);

        $this->assertSame([], $result);
    }

    /**
     * PHP returns from the file from inside top-level control flow too, so with no
     * unconditional top-level return the first array return in the file's own scope is the
     * config -- what `require` would give on the path through it.
     */
    public function test_a_return_inside_a_top_level_try_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

try {
    return ['server' => 'x'];
} catch (\Throwable $e) {
    return [];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_a_return_inside_a_top_level_switch_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

switch (1) {
    case 1:
        return ['server' => 'x'];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_a_return_inside_a_top_level_if_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if (true) {
    return ['server' => 'x'];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_the_first_branch_of_a_top_level_if_else_is_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if ($a) {
    return ['server' => 'x'];
} else {
    return ['server' => 'y'];
}
PHP);

        $this->assertSame('x', $result['server']['value']);
    }

    public function test_a_return_in_the_else_branch_is_read_when_the_if_branch_returns_none(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if ($a) {
    $b = 1;
} elseif ($c) {
    return 'not-an-array';
} else {
    return ['server' => 'y'];
}
PHP);

        $this->assertSame('y', $result['server']['value']);
    }

    public function test_a_guarded_require_above_the_default_reads_the_default(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if (file_exists($local = __DIR__.'/local.php')) {
    return require $local;
}

return ['server' => 'default'];
PHP);

        $this->assertSame('default', $result['server']['value']);
    }

    public function test_an_unconditional_default_wins_over_an_array_return_inside_an_if(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if (getenv('APP_ENV') === 'testing') {
    return ['a' => 1];
}

return ['b' => 2];
PHP);

        $this->assertSame(['b'], array_keys($result));
    }

    /**
     * The fallback still stops at a scope boundary: a closure, arrow function, anonymous
     * class, named class or function inside a top-level `if` is not the file's code.
     */
    public function test_function_and_class_bodies_inside_a_top_level_if_are_not_read(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if (true) {
    $closure = function () {
        return ['closure' => 1];
    };
    $arrow = fn () => ['arrow' => 1];
    $anonymous = new class {
        public function config(): array
        {
            return ['anonymous' => 1];
        }
    };

    if (! class_exists('CfgHolder')) {
        class CfgHolder
        {
            public function config(): array
            {
                return ['named' => 1];
            }
        }
    }

    if (! function_exists('cfg_helper')) {
        function cfg_helper(): array
        {
            return ['function' => 1];
        }
    }

    return ['server' => 'x'];
}
PHP);

        $this->assertSame(['server'], array_keys($result));
    }

    public function test_a_file_whose_only_array_returns_are_inside_scopes_in_an_if_reads_nothing(): void
    {
        $result = $this->parseSource(<<<'PHP'
<?php

if (true) {
    $closure = function () {
        return ['closure' => 1];
    };
}
PHP);

        $this->assertSame([], $result);
    }

    /**
     * A duplicated key keeps its last value in PHP, and parseArray() already lets the last
     * one win; findNestedArrayKeyLine() must read the same copy.
     */
    public function test_find_nested_array_key_line_reads_the_last_copy_of_a_duplicated_parent_key(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\n\nreturn [\n    'channels' => [\n        'old' => [],\n    ],\n    'channels' => [\n        'single' => [],\n    ],\n];\n");

        $parser = new ConfigFileParser(new AstParser());

        $this->assertSame(8, $parser->findNestedArrayKeyLine($file, 'channels', 'single'));
        $this->assertNull($parser->findNestedArrayKeyLine($file, 'channels', 'old'));
    }

    public function test_find_nested_array_key_line_reads_the_last_copy_of_a_duplicated_child_key(): void
    {
        // channels has 'single' twice; PHP keeps the second
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\nreturn [\n    'channels' => [\n        'single' => ['driver' => 'single'],\n        'single' => ['driver' => 'daily'],\n    ],\n];\n");

        $this->assertSame(5, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($file, 'channels', 'single'));
    }

    /**
     * A try body, a finally block and a do-while body always run, so a return in one beats a
     * fallback return after it, as it does under `require`.
     */
    public function test_a_return_in_a_try_body_beats_a_later_top_level_return(): void
    {
        $result = $this->parseSource("<?php\ntry {\n    return ['driver' => 'redis'];\n} catch (\\Throwable \$e) {\n}\n\nreturn ['driver' => 'file'];\n");

        $this->assertSame('redis', $result['driver']['value']);
    }

    public function test_a_return_in_a_finally_block_beats_a_later_top_level_return(): void
    {
        $result = $this->parseSource("<?php try { \$x = 1; } finally { return ['fin' => 1]; } return ['after' => 1];");

        $this->assertSame(['fin'], array_keys($result));
    }

    public function test_a_return_in_a_do_while_body_beats_a_later_top_level_return(): void
    {
        $result = $this->parseSource("<?php do { return ['inside' => 1]; } while (false); return ['after' => 1];");

        $this->assertSame(['inside'], array_keys($result));
    }

    public function test_a_return_in_a_finally_block_overrides_one_in_the_try_body(): void
    {
        $result = $this->parseSource("<?php try { return ['a' => 1]; } finally { return ['b' => 2]; }");

        $this->assertSame(['b'], array_keys($result));
    }

    public function test_a_return_in_a_catch_block_does_not_beat_a_later_top_level_return(): void
    {
        $result = $this->parseSource("<?php try { \$x = 1; } catch (\\Throwable \$e) { return ['c' => 1]; } return ['d' => 1];");

        $this->assertSame(['d'], array_keys($result));
    }

    /**
     * A break or continue can leave a do body before its return, so a body holding one is not
     * always run and a later top-level return is the config.
     */
    public function test_a_do_body_guarded_by_a_break_does_not_beat_the_default(): void
    {
        $result = $this->parseSource("<?php\ndo {\n    if (! file_exists(__DIR__.'/local.php')) {\n        break;\n    }\n    return require __DIR__.'/local.php';\n} while (false);\n\nreturn ['default' => 1];\n");

        $this->assertSame(['default'], array_keys($result));
    }

    public function test_a_do_body_with_a_break_before_its_array_return_does_not_beat_a_later_return(): void
    {
        $result = $this->parseSource("<?php do { if (true) { break; } return ['a' => 1]; } while (false); return ['b' => 2];");

        $this->assertSame(['b'], array_keys($result));
    }

    public function test_a_do_body_with_a_continue_before_its_return_does_not_beat_a_later_return(): void
    {
        $result = $this->parseSource("<?php do { if (true) { continue; } return ['a' => 1]; } while (false); return ['b' => 2];");

        $this->assertSame(['b'], array_keys($result));
    }

    public function test_a_do_body_with_a_break_in_a_bare_block_does_not_beat_a_later_return(): void
    {
        $result = $this->parseSource("<?php do { { break; } return ['a' => 1]; } while (false); return ['b' => 2];");

        $this->assertSame(['b'], array_keys($result));
    }

    public function test_a_do_body_with_a_break_in_a_finally_block_does_not_replace_the_try_return(): void
    {
        $result = $this->parseSource("<?php\ntry { return ['a' => 1]; } finally { do { break; return ['f' => 1]; } while (false); }\nreturn ['b' => 2];\n");

        $this->assertSame(['a'], array_keys($result));
    }

    /**
     * A catch runs only on a throw, so it is never on the always-taken path, but stage 2 still
     * reads an array it returns: that is the config require gives when the try body throws.
     */
    public function test_an_array_returned_from_a_catch_is_read_when_nothing_else_returns(): void
    {
        $result = $this->parseSource("<?php\ntry {\n    \$x = load();\n} catch (\\Throwable \$e) {\n    return ['k' => 'C'];\n}\n");

        $this->assertSame('C', $result['k']['value']);
    }

    /**
     * Only a break or continue that can leave the do body stops it being read: one that
     * belongs to a nested loop or switch, or to a closure or function, cannot.
     *
     * @return array<string, array{string, string}>
     */
    public static function doBodyBreakShapes(): array
    {
        return [
            'a break in a foreach' => ['foreach ([1] as $i) { break; }', 'A'],
            'a break in a switch' => ['switch (1) { case 1: break; }', 'A'],
            'a break in a loop in a closure' => ['$f = function () { while (true) { break; } };', 'A'],
            'a break in an alternative-syntax for' => ['for (;;): break; endfor;', 'A'],
            'a break in a loop in a function' => ['function cfg_loop() { while (true) { break; } }', 'A'],
            'a break in a loop in a class method' => ['class CfgLoop { public function f() { while (true) { break; } } }', 'A'],
            'a break 2 from a foreach' => ['foreach ([1] as $i) { break 2; }', 'B'],
            'a continue 2 from a switch in a while' => ['while (true) { switch (1) { case 1: continue 3; } }', 'B'],
            'a break 2 from an inner do' => ['do { break 2; } while (0);', 'B'],
            'a break with a variable level' => ['foreach ([1] as $i) { break $n; }', 'B'],
        ];
    }

    #[DataProvider('doBodyBreakShapes')]
    public function test_a_do_body_is_read_unless_a_break_or_continue_can_leave_it(string $statement, string $expected): void
    {
        $result = $this->parseSource("<?php\ndo {\n    ".$statement."\n    return ['k' => 'A'];\n} while (0);\nreturn ['k' => 'B'];\n");

        $this->assertSame($expected, $result['k']['value']);
    }

    /**
     * Each do body is scanned for an escaping break once, not once per enclosing do. Nested
     * do bodies took 0.49 s at 1000 deep and 13.5 s at 4000, against 0.05 s to parse.
     */
    public function test_nested_do_bodies_are_read_in_linear_time(): void
    {
        $file = $this->tempDir.'/config/app.php';
        $time = function (int $depth) use ($file): float {
            file_put_contents($file, "<?php\n".str_repeat("do {\n", $depth)."return ['k' => 'A'];\n".str_repeat("} while (0);\n", $depth)."return ['k' => 'B'];\n");
            $fastest = INF;

            for ($run = 0; $run < 2; $run++) {
                $start = microtime(true);
                $result = (new ConfigFileParser(new AstParser()))->parseArray($file);
                $fastest = min($fastest, microtime(true) - $start);

                $this->assertSame('A', $result['k']['value']);
            }

            return $fastest;
        };

        $small = $time(1000);
        $large = $time(4000);

        // 4x the depth: about 4x the time when linear, about 16x when quadratic.
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('1000 deep: %.3fs, 4000 deep: %.3fs', $small, $large));
    }

    /**
     * The lines of the array returnedArray() reads, for ConfigFileHelper's text scan: the
     * code's own return, not a closure above it, and nothing when no array is returned or
     * the code does not parse -- which the parser's failure log then says.
     */
    public function test_returned_array_lines_span_the_array_the_code_returns(): void
    {
        $astParser = new AstParser();
        $parser = new ConfigFileParser($astParser);

        $this->assertSame([6, 8], $parser->returnedArrayLinesInCode("<?php\n\$fallback = function () {\n    return ['server' => 'octane'];\n};\n\nreturn [\n    'server' => 'swoole',\n];\n"));
        $this->assertNull($parser->returnedArrayLinesInCode("<?php\n\n\$config = ['server' => 'swoole'];\n\nreturn \$config;\n"));
        $this->assertSame([], $astParser->failures());

        $this->assertNull($parser->returnedArrayLinesInCode("<?php\nreturn [\n    'server' => \n];\n"));
        $this->assertCount(1, $astParser->failures());
    }

    /**
     * PHP arrays are last-write-wins, so a spread of something the file cannot show may replace
     * any string key written before it. The key stays, at the line of its last authored copy,
     * but its value is no longer known.
     */
    public function test_a_spread_of_a_variable_after_a_string_key_leaves_the_key_unread(): void
    {
        $result = $this->parseSource("<?php\nreturn ['secure' => 1, ...\$o];\n");

        $this->assertArrayHasKey('secure', $result);
        $this->assertFalse($result['secure']['isLiteral']);
        $this->assertNull($result['secure']['value']);
    }

    public function test_a_spread_of_a_variable_after_an_env_call_leaves_the_key_unread_and_not_an_env_call(): void
    {
        $result = $this->parseSource("<?php\nreturn ['secure' => env('S', true), ...\$o];\n");

        $this->assertArrayHasKey('secure', $result);
        $this->assertFalse($result['secure']['isEnvCall']);
        $this->assertFalse($result['secure']['envHasDefault']);
        $this->assertNull($result['secure']['envDefault']);
    }

    public function test_a_variable_key_after_a_string_key_leaves_the_key_unread(): void
    {
        $result = $this->parseSource("<?php\nreturn ['secure' => 1, \$k => 0];\n");

        $this->assertArrayHasKey('secure', $result);
        $this->assertFalse($result['secure']['isLiteral']);
        $this->assertNull($result['secure']['value']);
    }

    public function test_a_constant_key_after_a_string_key_leaves_the_key_unread(): void
    {
        $result = $this->parseSource("<?php\nreturn ['secure' => 1, K => 0, Cfg::KEY => 0];\n");

        $this->assertArrayHasKey('secure', $result);
        $this->assertFalse($result['secure']['isLiteral']);
        $this->assertNull($result['secure']['value']);
    }

    public function test_a_concatenated_literal_key_is_read_as_its_string_and_replaces_the_earlier_copy(): void
    {
        $result = $this->parseSource("<?php\nreturn [\n    'secure' => 1,\n    'sec'.'ure' => 0,\n];\n");

        $this->assertTrue($result['secure']['isLiteral']);
        $this->assertSame(0, $result['secure']['value']);
        $this->assertSame(4, $result['secure']['line']);
    }

    public function test_a_spread_array_literal_is_read_as_if_its_items_were_written_in_place(): void
    {
        $result = $this->parseSource("<?php\nreturn [\n    'secure' => 1,\n    ...['secure' => 0],\n];\n");

        $this->assertTrue($result['secure']['isLiteral']);
        $this->assertSame(0, $result['secure']['value']);
        $this->assertSame(4, $result['secure']['line']);
    }

    public function test_string_keys_inside_a_leading_spread_array_literal_are_read(): void
    {
        $result = $this->parseSource("<?php\nreturn [...['a' => 1], 'b' => 2];\n");

        $this->assertSame(['a', 'b'], array_keys($result));
        $this->assertTrue($result['a']['isLiteral']);
        $this->assertSame(1, $result['a']['value']);
        $this->assertTrue($result['b']['isLiteral']);
        $this->assertSame(2, $result['b']['value']);
    }

    public function test_a_spread_array_literal_nested_in_another_is_read(): void
    {
        $result = $this->parseSource("<?php\nreturn [...[...['a' => 1]]];\n");

        $this->assertTrue($result['a']['isLiteral']);
        $this->assertSame(1, $result['a']['value']);
    }

    public function test_a_spread_of_a_variable_inside_a_spread_array_literal_leaves_earlier_keys_unread(): void
    {
        $result = $this->parseSource("<?php\nreturn ['a' => 1, ...[...\$o]];\n");

        $this->assertArrayHasKey('a', $result);
        $this->assertFalse($result['a']['isLiteral']);
        $this->assertNull($result['a']['value']);
    }

    public function test_an_unread_entry_has_the_not_statically_known_shape_at_the_line_of_its_last_authored_copy(): void
    {
        $result = $this->parseSource("<?php\nreturn [\n    'secure' => 1,\n    'secure' => env('S', true),\n    ...\$o,\n    ...['debug' => false],\n    \$k => 0,\n];\n");

        $unread = [
            'value' => null,
            'line' => 4,
            'isEnvCall' => false,
            'envDefault' => null,
            'envHasDefault' => false,
            'isLiteral' => false,
            'envDefaultIsLiteral' => false,
        ];

        $this->assertSame($unread, $result['secure']);
        $this->assertSame(array_replace($unread, ['line' => 6]), $result['debug']);
    }

    /**
     * A key written after whatever might replace it is the last word, and keys that cannot be
     * string keys -- an int, a bool, a float, a list item -- replace no string key.
     *
     * @return array<string, array{string}>
     */
    public static function keysThatLeaveAnEarlierStringKeyRead(): array
    {
        return [
            'a key written after a spread' => ["[...\$o, 'secure' => 1]"],
            'a key written again after a spread' => ["['secure' => 0, ...\$o, 'secure' => 1]"],
            'a spread of a list literal' => ["['secure' => 1, ...[5, 6]]"],
            'an int key' => ["['secure' => 1, 5 => 0, -1 => 0]"],
            'a bool or float key' => ["['secure' => 1, true => 0, 1.5 => 0]"],
            'an unkeyed item' => ["['secure' => 1, \$o]"],
        ];
    }

    #[DataProvider('keysThatLeaveAnEarlierStringKeyRead')]
    public function test_an_item_that_cannot_replace_a_string_key_leaves_it_read(string $array): void
    {
        $result = $this->parseSource("<?php\nreturn {$array};\n");

        $this->assertTrue($result['secure']['isLiteral']);
        $this->assertSame(1, $result['secure']['value']);
    }

    public function test_a_spread_array_literal_with_other_keys_leaves_an_earlier_key_read(): void
    {
        $result = $this->parseSource("<?php\nreturn ['secure' => 1, ...['x' => 2]];\n");

        $this->assertTrue($result['secure']['isLiteral']);
        $this->assertSame(1, $result['secure']['value']);
        $this->assertTrue($result['x']['isLiteral']);
        $this->assertSame(2, $result['x']['value']);
    }

    public function test_a_null_key_is_the_empty_string_key(): void
    {
        $result = $this->parseSource("<?php\nreturn ['' => 1, null => 2];\n");

        $this->assertSame([''], array_keys($result));
        $this->assertSame(2, $result['']['value']);
    }

    public function test_find_nested_array_key_line_reads_the_last_parent_copy_inside_a_spread_array_literal(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\nreturn [\n'p' => ['c' => 1],\n...['p' => [\n'c' => 2]],\n];\n");

        $this->assertSame(5, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($file, 'p', 'c'));
    }

    /**
     * Lines are authored lines only: a barrier makes a value unknown, but the key was still
     * written where it was written.
     */
    public function test_find_nested_array_key_line_is_not_hidden_by_a_barrier(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\nreturn [\n    'channels' => [\n        'single' => [],\n        ...\$more,\n    ],\n    ...\$o,\n];\n");

        $this->assertSame(4, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($file, 'channels', 'single'));
    }

    public function test_find_nested_array_key_line_reads_a_child_inside_a_spread_array_literal(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\nreturn [\n    'chan'.'nels' => [\n        'single' => [],\n        ...['single' => []],\n    ],\n];\n");

        $this->assertSame(5, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($file, 'channels', 'single'));
    }

    /**
     * PHP stores '0' as the int key 0, and a spread appends int keys rather than writing over
     * them: `['0' => 'a', ...['0' => 'b']]` is `[0 => 'a', 1 => 'b']`.
     */
    public function test_a_numeric_string_key_inside_a_spread_array_literal_does_not_replace_the_earlier_key(): void
    {
        $result = $this->parseSourceWithIntKeys("<?php\nreturn [\n    '0' => 'a',\n    ...['0' => 'b'],\n];\n");

        $this->assertTrue($result[0]['isLiteral']);
        $this->assertSame('a', $result[0]['value']);
        $this->assertSame(3, $result[0]['line']);
    }

    public function test_find_nested_array_key_line_does_not_read_a_numeric_string_child_inside_a_spread_as_a_copy(): void
    {
        $file = $this->tempDir.'/config/logging.php';
        file_put_contents($file, "<?php\nreturn [\n    'p' => [\n        '0' => [],\n        ...['0' => []],\n    ],\n];\n");

        $this->assertSame(4, (new ConfigFileParser(new AstParser()))->findNestedArrayKeyLine($file, 'p', '0'));
    }

    /**
     * A spread of something the file cannot show, or an unread key inside a spread, can only
     * append under an int key, so a key PHP stores as an int stays read. An unread key outside
     * a spread may be that very int, so it still hides everything above it.
     */
    public function test_a_spread_does_not_hide_a_key_stored_as_an_int(): void
    {
        $this->assertTrue($this->parseSourceWithIntKeys("<?php\nreturn [\n    '80' => 1,\n    ...\$x,\n];\n")[80]['isLiteral']);
        $this->assertTrue($this->parseSourceWithIntKeys("<?php\nreturn ['80' => 1, ...[\$k => 2]];\n")[80]['isLiteral']);

        $hidden = $this->parseSourceWithIntKeys("<?php\nreturn ['80' => 1, 'secure' => 1, ...[\$k => 2]];\n");
        $this->assertTrue($hidden[80]['isLiteral']);
        $this->assertFalse($hidden['secure']['isLiteral']);

        $this->assertFalse($this->parseSourceWithIntKeys("<?php\nreturn ['80' => 1, \$k => 2];\n")[80]['isLiteral']);
    }

    /**
     * @return array<string, array{value: mixed, line: int, isEnvCall: bool, envDefault: mixed, envHasDefault: bool, isLiteral: bool, envDefaultIsLiteral: bool}>
     */
    private function parseSource(string $source): array
    {
        $file = $this->tempDir.'/config/app.php';
        file_put_contents($file, $source);

        return (new ConfigFileParser(new AstParser()))->parseArray($file);
    }

    /**
     * parseSource() typed as PHP gives it: a key such as '80' comes out as the int 80, which
     * parseArray()'s array<string, ...> does not say.
     *
     * @return array<array-key, array{value: mixed, line: int, isEnvCall: bool, envDefault: mixed, envHasDefault: bool, isLiteral: bool, envDefaultIsLiteral: bool}>
     */
    private function parseSourceWithIntKeys(string $source): array
    {
        return $this->parseSource($source);
    }
}
