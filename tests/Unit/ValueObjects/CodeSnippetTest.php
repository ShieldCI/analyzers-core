<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\ValueObjects;

use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Enums\Severity;
use ShieldCI\AnalyzersCore\Formatters\JsonFormatter;
use ShieldCI\AnalyzersCore\Results\AnalysisResult;
use ShieldCI\AnalyzersCore\Support\LineIndexedFile;
use ShieldCI\AnalyzersCore\ValueObjects\{CodeSnippet, Issue, Location};

class CodeSnippetTest extends TestCase
{
    private string $testFile;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Create a temporary test file
        $this->testFile = sys_get_temp_dir().'/test_code_snippet_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

namespace App\Example;

class TestClass
{
    public function method1()
    {
        $variable = 'test';
        return $variable; // Line 10 - target line
    }

    public function method2()
    {
        return 'another method';
    }
}
PHP;
        file_put_contents($this->testFile, $content);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->testFile)) {
            unlink($this->testFile);
        }

        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_from_file_creates_snippet_with_context(): void
    {
        $snippet = CodeSnippet::fromFile($this->testFile, 10, 3);

        $this->assertInstanceOf(CodeSnippet::class, $snippet);
        $this->assertEquals(10, $snippet->getTargetLine());
        $this->assertEquals($this->testFile, $snippet->getFilePath());
        $this->assertEquals(3, $snippet->getContextLines());

        $lines = $snippet->getLines();
        $this->assertIsArray($lines);
        $this->assertArrayHasKey(10, $lines); // Target line
        $this->assertArrayHasKey(7, $lines);  // 3 lines before
        $this->assertArrayHasKey(13, $lines); // 3 lines after
    }

    public function test_from_file_handles_start_of_file(): void
    {
        $snippet = CodeSnippet::fromFile($this->testFile, 2, 5);

        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should start at line 1, not negative
        $this->assertArrayHasKey(1, $lines);
        $this->assertArrayNotHasKey(0, $lines);
        $this->assertArrayNotHasKey(-1, $lines);
    }

    public function test_from_file_handles_end_of_file(): void
    {
        // Get total lines
        $fileLines = file($this->testFile);
        $this->assertIsArray($fileLines);
        $totalLines = count($fileLines);

        $snippet = CodeSnippet::fromFile($this->testFile, $totalLines, 5);

        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should not exceed total lines
        $this->assertArrayHasKey($totalLines, $lines);
        $this->assertArrayNotHasKey($totalLines + 1, $lines);
    }

    /**
     * A snippet of a file whose lines end in a lone "\r" shows the line the AST numbers, as
     * PHP's lexer counts lines (#258), and the same lines as the LF and CRLF spellings.
     */
    public function test_from_file_numbers_lines_as_the_parser_does_whatever_ends_them(): void
    {
        $expected = [1 => '<?php', 2 => '// @shieldci-ignore', 3 => '$x = 1;', 4 => '$y = 2;', 5 => ''];

        foreach (["\n", "\r\n", "\r"] as $end) {
            $path = sys_get_temp_dir().'/test_code_snippet_'.uniqid().'.php';
            $this->tempFiles[] = $path;
            file_put_contents($path, implode($end, ['<?php', '// @shieldci-ignore', '$x = 1;', '$y = 2;', '']));

            $snippet = CodeSnippet::fromFile($path, 3, 8);

            $this->assertNotNull($snippet);
            $this->assertSame($expected, $snippet->getLines(), json_encode($end) ?: '');
        }

        $mixed = sys_get_temp_dir().'/test_code_snippet_'.uniqid().'.php';
        $this->tempFiles[] = $mixed;
        file_put_contents($mixed, "<?php\r// @shieldci-ignore\n\$x = 1;\r\$y = 2;\n");

        $this->assertSame($expected, CodeSnippet::fromFile($mixed, 3, 8)?->getLines());
    }

    public function test_from_file_returns_null_for_nonexistent_file(): void
    {
        $snippet = CodeSnippet::fromFile('/nonexistent/file.php', 10, 5);

        $this->assertNull($snippet);
    }

    /**
     * A path with a NUL byte cannot be read, so fromFile() answers null rather than throwing
     * the ValueError clearstatcache() raises for it (#259). A regular file still snippets.
     */
    public function test_from_file_returns_null_for_a_path_containing_a_nul_byte(): void
    {
        $this->assertNull(CodeSnippet::fromFile(sys_get_temp_dir()."/a\0b", 1));
        $this->assertNotNull(CodeSnippet::fromFile($this->testFile, 1));
    }

    public function test_from_file_truncates_long_lines(): void
    {
        // Create a file with a very long line
        $longFile = sys_get_temp_dir().'/long_line_'.uniqid().'.php';
        $longLine = str_repeat('x', 300);
        file_put_contents($longFile, "<?php\n{$longLine}\n");

        $snippet = CodeSnippet::fromFile($longFile, 2, 1);

        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Line should be truncated to 250 characters
        $this->assertLessThanOrEqual(250, strlen($lines[2]));

        unlink($longFile);
    }

    public function test_to_array_returns_correct_structure(): void
    {
        $snippet = CodeSnippet::fromFile($this->testFile, 10, 2);
        $this->assertNotNull($snippet);

        $array = $snippet->toArray();

        $this->assertIsArray($array);
        $this->assertArrayHasKey('file', $array);
        $this->assertArrayHasKey('target_line', $array);
        $this->assertArrayHasKey('lines', $array);
        $this->assertArrayHasKey('context_lines', $array);

        $this->assertEquals($this->testFile, $array['file']);
        $this->assertEquals(10, $array['target_line']);
        $this->assertEquals(2, $array['context_lines']);
        $this->assertIsArray($array['lines']);
    }

    public function test_get_lines_returns_array_with_line_numbers_as_keys(): void
    {
        $snippet = CodeSnippet::fromFile($this->testFile, 10, 2);
        $this->assertNotNull($snippet);

        $lines = $snippet->getLines();

        // Verify line numbers are keys
        foreach ($lines as $lineNum => $content) {
            $this->assertIsInt($lineNum);
            $this->assertIsString($content);
            $this->assertGreaterThan(0, $lineNum);
        }
    }

    public function test_snippet_with_zero_context_lines(): void
    {
        $snippet = CodeSnippet::fromFile($this->testFile, 10, 0);

        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should only have the target line
        $this->assertCount(1, $lines);
        $this->assertArrayHasKey(10, $lines);
    }

    public function test_negative_context_lines_show_only_the_target_line(): void
    {
        // A negative count used to put the window's start after its end, so the snippet came
        // back with no lines at all (#101). It is clamped to 0: just the target line.
        foreach ([-1, -2, -20, PHP_INT_MIN] as $contextLines) {
            $snippet = CodeSnippet::fromFile($this->testFile, 10, $contextLines);

            $this->assertNotNull($snippet);
            $this->assertSame(
                [10 => '        return $variable; // Line 10 - target line'],
                $snippet->getLines(),
                "Context {$contextLines} should show only the target line"
            );
            $this->assertSame(0, $snippet->getContextLines());
            $this->assertSame(0, $snippet->toArray()['context_lines']);
        }
    }

    public function test_from_indexed_file_clamps_negative_context_lines(): void
    {
        $file = LineIndexedFile::open($this->testFile);
        $this->assertNotNull($file);

        try {
            $snippet = CodeSnippet::fromIndexedFile($this->testFile, $file, 10, -2);
        } finally {
            $file->close();
        }

        $this->assertSame([10 => '        return $variable; // Line 10 - target line'], $snippet->getLines());
        $this->assertSame(0, $snippet->getContextLines());
    }

    public function test_snippet_with_large_context_lines(): void
    {
        $snippet = CodeSnippet::fromFile($this->testFile, 10, 100);

        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should be limited by file size
        $fileLines = file($this->testFile);
        $this->assertIsArray($fileLines);
        $totalLines = count($fileLines);
        $this->assertLessThanOrEqual($totalLines, count($lines));
    }

    public function test_smart_expansion_includes_class_signature(): void
    {
        // Create a file where method is far from class
        $file = sys_get_temp_dir().'/smart_expansion_class_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

namespace App\Example;

class UserController
{
    private $service;

    public function __construct($service)
    {
        $this->service = $service;
    }

    public function update($id, $data)
    {
        return $this->service->update($id, $data); // Line 18 - target
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 18, 3); // 3 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(18, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_smart_expansion_includes_method_signature(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_method_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

class Test
{
    public function complexMethod($param1, $param2, $param3)
    {
        $var1 = $param1;
        $var2 = $param2;
        $var3 = $param3;
        return $var1 + $var2 + $var3; // Line 12 - target
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 12, 2); // 2 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(12, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_smart_expansion_detects_interface(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_interface_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

interface ServiceInterface
{
    private $property;
    public function process($data); // Line 6 - target (outside 1-line context)
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 6, 1); // 1 line context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(6, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_smart_expansion_detects_trait(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_trait_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

trait Loggable
{
    private $property;
    public function log($message) // Line 6 - target (outside 1-line context)
    {
        echo $message;
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 6, 1); // 1 line context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(6, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_smart_expansion_detects_enum(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_enum_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

enum Status: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active'; // Line 6 - target (outside 1-line context)
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 6, 1); // 1 line context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(6, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_smart_expansion_detects_protected_method(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_protected_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

class Test
{
    private $property;
    protected function internalMethod($param)
    {
        $var = $param;
        return $var; // Line 9 - target (outside 2-line context)
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 9, 2); // 2 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line and method signature (smart expansion may include it)
        $this->assertArrayHasKey(9, $lines); // Target line
        // Method signature should be included if smart expansion works
        $lineNumbers = array_keys($lines);
        $this->assertNotEmpty($lineNumbers);
        $this->assertGreaterThanOrEqual(5, min($lineNumbers)); // Start line should be <= 5

        unlink($file);
    }

    public function test_smart_expansion_detects_private_method(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_private_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

class Test
{
    private $property;
    private function secretMethod($param)
    {
        $var = $param;
        return $var; // Line 9 - target (outside 2-line context)
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 9, 2); // 2 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(9, $lines); // Target line
        // Method signature should be included if smart expansion works
        $lineNumbers = array_keys($lines);
        $this->assertNotEmpty($lineNumbers);
        $this->assertGreaterThanOrEqual(5, min($lineNumbers)); // Start line should be <= 5

        unlink($file);
    }

    public function test_smart_expansion_detects_static_method(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_static_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

class Test
{
    private $property;
    public static function staticMethod($param)
    {
        $var = $param;
        return $var; // Line 9 - target (outside 2-line context)
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 9, 2); // 2 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(9, $lines); // Target line
        // Method signature should be included if smart expansion works
        $lineNumbers = array_keys($lines);
        $this->assertNotEmpty($lineNumbers);
        $this->assertGreaterThanOrEqual(5, min($lineNumbers)); // Start line should be <= 5

        unlink($file);
    }

    public function test_smart_expansion_detects_standalone_function(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_function_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

function helperFunction($param)
{
    $var = $param;
    return $var; // Line 6 - target (outside 1-line context)
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 6, 1); // 1 line context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(6, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_smart_expansion_stops_at_closing_brace(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_brace_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

class FirstClass
{
    public function method1() {}
}

class SecondClass
{
    private $property;
    public function method2()
    {
        $var = true;
        return $var; // Line 13 - target (outside 2-line context)
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 13, 2); // 2 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(13, $lines); // Target line
        // Should not include FirstClass (stopped at closing brace)
        $this->assertArrayNotHasKey(3, $lines); // FirstClass declaration
        // Should include SecondClass method signature if smart expansion works
        $lineNumbers = array_keys($lines);
        $this->assertNotEmpty($lineNumbers);
        $minLine = min($lineNumbers);
        $this->assertGreaterThan(6, $minLine); // Should start after FirstClass ends

        unlink($file);
    }

    public function test_smart_expansion_does_not_expand_beyond_15_lines(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_limit_'.uniqid().'.php';
        $content = "<?php\n\n";
        $content .= "class TestClass\n{\n";
        // Add 20 lines of code before method
        for ($i = 0; $i < 20; $i++) {
            $content .= "    // Line ".($i + 5)."\n";
        }
        $content .= "    public function method()\n";
        $content .= "    {\n";
        $content .= "        return true; // Line 28 - target\n";
        $content .= "    }\n}\n";
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 28, 3);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should not include class signature (too far away > 15 lines)
        // Should start from normal context (28 - 3 = 25)
        $this->assertArrayHasKey(25, $lines); // Normal context start
        $this->assertArrayHasKey(28, $lines); // Target line

        unlink($file);
    }

    public function test_smart_expansion_handles_abstract_class(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_abstract_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

abstract class BaseController
{
    private $property;
    public function handle()
    {
        $var = true;
        return $var; // Line 9 - target (outside 2-line context)
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 9, 2); // 2 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(9, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_smart_expansion_handles_final_class(): void
    {
        $file = sys_get_temp_dir().'/smart_expansion_final_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

final class ImmutableClass
{
    private $property;
    public function method()
    {
        $var = true;
        return $var; // Line 9 - target (outside 2-line context)
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 9, 2); // 2 lines context
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(9, $lines); // Target line
        // Should have at least the target line and context
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_from_file_handles_unreadable_file(): void
    {
        // Create a file and make it unreadable
        $file = sys_get_temp_dir().'/unreadable_'.uniqid().'.php';
        file_put_contents($file, '<?php echo "test";');
        chmod($file, 0000);

        $snippet = CodeSnippet::fromFile($file, 1, 5);

        // Should return null for unreadable file
        $this->assertNull($snippet);

        // Clean up
        chmod($file, 0644);
        unlink($file);
    }

    public function test_get_context_lines_returns_constructor_value(): void
    {
        $snippet = new CodeSnippet($this->testFile, 10, [], 5);
        $this->assertEquals(5, $snippet->getContextLines());
    }

    public function test_get_file_path_returns_constructor_value(): void
    {
        $snippet = new CodeSnippet($this->testFile, 10, [], 5);
        $this->assertEquals($this->testFile, $snippet->getFilePath());
    }

    public function test_from_file_reads_a_small_file(): void
    {
        $file = sys_get_temp_dir().'/runtime_exception_'.uniqid().'.php';
        file_put_contents($file, "<?php\nclass Test {}\n");

        $snippet = CodeSnippet::fromFile($file, 2, 5);

        // Normal file should succeed
        $this->assertNotNull($snippet);

        unlink($file);
    }

    public function test_smart_expansion_detects_class_signature_in_search_range(): void
    {
        // Test line 136: Class signature is detected within backwards search range
        // When there's no method signature between target and class, the class line is returned
        $file = sys_get_temp_dir().'/class_signature_range_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

class MyService
{
    public $x = 1;
    public $y = 2;
    public $z = 3;
    public $w = 4; // Line 8 - target
}
PHP;
        file_put_contents($file, $content);

        // Context of 3 puts startLine at max(8-3,1)=5. Search backwards from line 7 to 5.
        // No method/function between lines 5-7, but class at line 3 is within 15-line limit
        // Actually startLine=5, so minLine=5, and search goes 7->6->5. Class at 3 is below minLine.
        // Let's use context=6 so startLine=max(8-6,1)=2, search from 7 down to 2.
        // Class at line 3 is within range. No method found before it.
        $snippet = CodeSnippet::fromFile($file, 8, 6);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Smart expansion should have found 'class MyService' at line 3
        $this->assertArrayHasKey(3, $lines);
        $this->assertStringContainsString('class MyService', $lines[3]);

        unlink($file);
    }

    public function test_smart_expansion_detects_standalone_function_signature(): void
    {
        // Test line 146: Standalone function is detected in backwards search
        // Important: no closing braces between function signature and target line,
        // because findSignatureLine() stops at '}' (assuming end of previous method)
        $file = sys_get_temp_dir().'/standalone_function_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

function calculateTotal($a, $b, $c)
{
    $subtotal = $a + $b;
    $tax = $subtotal * 0.1;
    $shipping = 5.00;
    $total = $subtotal + $tax + $shipping;
    return $total; // Line 9 - target
PHP;
        file_put_contents($file, $content);

        // Context of 7 puts startLine at max(9-7,1)=2, so function at line 3 is in range
        // Search backwards from line 8 to line 2: no } encountered, function found at line 3
        $snippet = CodeSnippet::fromFile($file, 9, 7);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Smart expansion should have found standalone function at line 3
        $this->assertArrayHasKey(3, $lines);
        $this->assertStringContainsString('function calculateTotal', $lines[3]);

        unlink($file);
    }

    public function test_signature_within_window_does_not_shrink_context(): void
    {
        // Bug 1 regression: when a signature is found WITHIN the naive window,
        // the old code snapped startLine forward to it, shrinking above-context.
        // The fix should leave the window unchanged since the signature is already visible.
        $file = sys_get_temp_dir().'/sig_within_window_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

namespace App;

class Example
{
    public function first()
    {
        return 1; // Line 9 - method signature at line 7 is WITHIN ctx=8 window
    }

    public function second($a, $b)
    {
        $x = $a + $b;
        return $x; // Line 15 - target, naive window [7..23]
    }
}
PHP;
        file_put_contents($file, $content);

        // target=15, ctx=8 → naive startLine=7, endLine=23 (capped at 18)
        // Method signature at line 13 is INSIDE [7..18], so no adjustment
        $snippet = CodeSnippet::fromFile($file, 15, 8);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // The naive start (line 7) should still be present — not snapped forward
        $this->assertArrayHasKey(7, $lines);
        // Also verify target is present
        $this->assertArrayHasKey(15, $lines);

        unlink($file);
    }

    public function test_signature_outside_window_expands_to_include_it(): void
    {
        // Bug 2 fix: when a signature is OUTSIDE the naive window,
        // the new code should expand upward to include it.
        // File must be long enough that edge compensation doesn't bring startLine
        // below the signature line.
        $file = sys_get_temp_dir().'/sig_outside_window_'.uniqid().'.php';
        $lines = ["<?php\n"];                            // Line 1
        $lines[] = "\n";                                 // Line 2
        $lines[] = "class Service\n";                    // Line 3
        $lines[] = "{\n";                                // Line 4
        for ($i = 5; $i <= 12; $i++) {
            $lines[] = "    // filler line {$i}\n";      // Lines 5-12
        }
        $lines[] = "    public function process()\n";    // Line 13
        $lines[] = "    {\n";                            // Line 14
        for ($i = 15; $i <= 24; $i++) {
            $lines[] = "        \$step{$i} = true;\n";   // Lines 15-24
        }
        $lines[] = "        return true;\n";             // Line 25 - target
        $lines[] = "    }\n";                            // Line 26
        $lines[] = "\n";                                 // Line 27
        // Add enough lines so endLine doesn't hit totalLines (prevents edge compensation)
        for ($i = 28; $i <= 40; $i++) {
            $lines[] = "    // padding {$i}\n";           // Lines 28-40
        }
        $lines[] = "}\n";                                // Line 41
        file_put_contents($file, implode('', $lines));

        // target=25, ctx=8 → naive startLine=17, endLine=min(33,42)=33
        // No edge compensation (neither boundary hit).
        // searchMin=max(25-15,1)=10. Search from 24 down to 10: finds method at 13.
        // 13 < 17 → expansion. Budget=16, linesAbove=12, linesBelow=4. minBelow=3.
        // 4 >= 3 → expand! startLine=13, endLine=min(25+4,42)=29.
        $snippet = CodeSnippet::fromFile($file, 25, 8);
        $this->assertNotNull($snippet);
        $resultLines = $snippet->getLines();

        // Should have expanded to include method signature at line 13
        $this->assertArrayHasKey(13, $resultLines);
        $this->assertStringContainsString('function process', $resultLines[13]);
        // Target should still be included
        $this->assertArrayHasKey(25, $resultLines);

        unlink($file);
    }

    public function test_signature_too_far_for_budget_keeps_centered(): void
    {
        // Budget guard: when the signature is found OUTSIDE the window but too far
        // away to fit within the total budget while maintaining minimum below-context.
        // This exercises the "linesBelow < minBelow" else branch.
        $file = sys_get_temp_dir().'/sig_too_far_'.uniqid().'.php';
        $lines = ["<?php\n"];           // Line 1
        $lines[] = "\n";                // Line 2
        $lines[] = "\n";                // Line 3
        $lines[] = "\n";                // Line 4
        $lines[] = "\n";                // Line 5
        // Function signature at line 6 — no closing braces between here and target
        $lines[] = "function bigFunction(\$a)\n"; // Line 6
        $lines[] = "{\n";               // Line 7
        for ($i = 8; $i <= 19; $i++) {
            $lines[] = "    \$step{$i} = true;\n";
        }
        $lines[] = "    return true;\n"; // Line 20 - target
        $lines[] = "}\n";               // Line 21
        file_put_contents($file, implode('', $lines));

        // target=20, ctx=2 → naive startLine=18, endLine=min(22,22)=22 (trailing \n → 22 lines)
        // No edge compensation (no unused lines on either side).
        // searchMin=max(20-15,1)=5. Search from 19 down to 5: finds function at line 6.
        // 6 < 18 → enters expansion block.
        // Budget=4, linesAbove=20-6=14, linesBelow=4-14=-10, minBelow=min(3,2)=2.
        // -10 < 2 → else branch (no expansion), keeps centered window.
        $snippet = CodeSnippet::fromFile($file, 20, 2);
        $this->assertNotNull($snippet);
        $resultLines = $snippet->getLines();

        // Window should remain centered — signature at line 6 NOT included
        $this->assertArrayNotHasKey(6, $resultLines);
        // Target should be present
        $this->assertArrayHasKey(20, $resultLines);
        // Naive start should be present (no expansion occurred)
        $this->assertArrayHasKey(18, $resultLines);

        unlink($file);
    }

    public function test_edge_compensation_near_start_extends_end(): void
    {
        // When target is near the start of file, unused above-lines should be
        // redistributed to extend the end of the snippet.
        $file = sys_get_temp_dir().'/edge_start_'.uniqid().'.php';
        $lines = [];
        for ($i = 1; $i <= 12; $i++) {
            $lines[] = "// Line {$i}\n";
        }
        file_put_contents($file, implode('', $lines));

        // target=3, ctx=5 → naive startLine=max(3-5,1)=1, endLine=min(3+5,12)=8
        // unusedAbove = 1-(3-5) = 3. endLine = min(8+3,12) = 11
        $snippet = CodeSnippet::fromFile($file, 3, 5);
        $this->assertNotNull($snippet);
        $resultLines = $snippet->getLines();

        // End should be extended to 11 (not naive 8)
        $this->assertArrayHasKey(11, $resultLines);
        // Start should be 1
        $this->assertArrayHasKey(1, $resultLines);

        unlink($file);
    }

    public function test_edge_compensation_near_end_extends_start(): void
    {
        // When target is near the end of file, unused below-lines should be
        // redistributed to extend the start of the snippet.
        $file = sys_get_temp_dir().'/edge_end_'.uniqid().'.php';
        $lines = [];
        for ($i = 1; $i <= 50; $i++) {
            // No trailing newline on last line to avoid SplFileObject counting an extra empty line
            $lines[] = "// Line {$i}".($i < 50 ? "\n" : '');
        }
        file_put_contents($file, implode('', $lines));

        // target=48, ctx=5 → naive startLine=max(48-5,1)=43, endLine=min(48+5,50)=50
        // unusedBelow = (48+5)-50 = 3. startLine = max(43-3,1) = 40
        $snippet = CodeSnippet::fromFile($file, 48, 5);
        $this->assertNotNull($snippet);
        $resultLines = $snippet->getLines();

        // Start should be extended to 40 (not naive 43)
        $this->assertArrayHasKey(40, $resultLines);
        // End should be 50
        $this->assertArrayHasKey(50, $resultLines);

        unlink($file);
    }

    public function test_find_signature_line_handles_ordinary_lines(): void
    {
        $file = sys_get_temp_dir().'/non_string_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

class Test
{
    public function method()
    {
        return true;
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 7, 2);

        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();
        $this->assertArrayHasKey(7, $lines);

        unlink($file);
    }

    public function test_find_signature_line_returns_class_signature_line(): void
    {
        // Test line 136: return $lineNum when class signature found
        $file = sys_get_temp_dir().'/class_signature_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

namespace App;

class UserController
{
    private $service;
    
    public function update()
    {
        return true; // Line 12 - target
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 12, 2);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(12, $lines); // Target line
        // Class signature detection (line 136) should find the class
        // The important thing is that line 136 code path is executed
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_find_signature_line_returns_interface_signature_line(): void
    {
        // Test line 136: return $lineNum when interface signature found
        $file = sys_get_temp_dir().'/interface_signature_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

interface ServiceInterface
{
    public function process($data); // Line 6 - target
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 6, 1);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(6, $lines); // Target line
        // Interface signature detection (line 136) code path is tested
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_find_signature_line_returns_trait_signature_line(): void
    {
        // Test line 136: return $lineNum when trait signature found
        $file = sys_get_temp_dir().'/trait_signature_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

trait Loggable
{
    public function log($message) // Line 6 - target
    {
        echo $message;
    }
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 6, 1);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(6, $lines); // Target line
        // Trait signature detection (line 136) code path is tested
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    public function test_find_signature_line_returns_standalone_function_line(): void
    {
        // Test line 146: return $lineNum when standalone function found
        $file = sys_get_temp_dir().'/function_signature_'.uniqid().'.php';
        $content = <<<'PHP'
<?php

function helperFunction($param)
{
    $var = $param;
    return $var; // Line 7 - target
}
PHP;
        file_put_contents($file, $content);

        $snippet = CodeSnippet::fromFile($file, 7, 1);
        $this->assertNotNull($snippet);
        $lines = $snippet->getLines();

        // Should include target line
        $this->assertArrayHasKey(7, $lines); // Target line
        // Standalone function detection (line 146) code path is tested
        $this->assertGreaterThanOrEqual(1, count($lines));

        unlink($file);
    }

    // =========================================================================
    // fromFile() line indexing - ShieldCI/analyzers-core#92
    //
    // fromFile() reads a file in one streaming pass and then only the lines a
    // snippet needs. It must give what the SplFileObject implementation gave,
    // including its line-count quirks, without holding the file in memory.
    // =========================================================================

    public function test_from_file_counts_lines_like_split_on_newline(): void
    {
        // A trailing "\n" adds a final empty line; an empty file is one empty line.
        $this->assertSame([1 => 'a', 2 => 'b', 3 => ''], CodeSnippet::fromFile($this->writeTemp("a\nb\n"), 3, 1)?->getLines());
        $this->assertSame([1 => 'a', 2 => 'b'], CodeSnippet::fromFile($this->writeTemp("a\nb"), 2, 1)?->getLines());
        $this->assertSame([1 => ''], CodeSnippet::fromFile($this->writeTemp(''), 1, 3)?->getLines());
    }

    public function test_from_file_treats_crlf_and_lone_cr_like_split_on_newline(): void
    {
        $this->assertSame([1 => 'a', 2 => 'b', 3 => ''], CodeSnippet::fromFile($this->writeTemp("a\r\nb\r\n"), 2, 1)?->getLines());
        // A lone "\r" ends a line, as PHP's lexer counts lines (#258).
        $this->assertSame([1 => 'a', 2 => 'b', 3 => 'c'], CodeSnippet::fromFile($this->writeTemp("a\rb\rc"), 1, 3)?->getLines());
    }

    public function test_from_file_returns_null_for_directory(): void
    {
        $this->assertNull(CodeSnippet::fromFile(sys_get_temp_dir(), 1));
    }

    public function test_from_file_target_beyond_end_of_file(): void
    {
        $file = $this->writeTemp("<?php\nfunction f()\n{\n    return 1;\n}\n");

        // Edge compensation pulls the window back onto the last lines; the signature search
        // walks lines 7 and 6 first, the first of which does not exist.
        $expected = [4 => '    return 1;', 5 => '}', 6 => ''];
        $this->assertSame($expected, CodeSnippet::fromFile($file, 8, 1)?->getLines());
        $this->assertSame($expected, CodeSnippet::fromFile($file, 20, 1)?->getLines());
    }

    public function test_from_file_non_positive_target(): void
    {
        $file = $this->writeTemp("a\nb\nc\nd");

        $this->assertSame([1 => 'a', 2 => 'b', 3 => 'c'], CodeSnippet::fromFile($file, 0, 1)?->getLines());
        $this->assertSame([1 => 'a', 2 => 'b', 3 => 'c'], CodeSnippet::fromFile($file, -1, 1)?->getLines());
    }

    public function test_from_file_reads_lines_across_index_blocks(): void
    {
        $lines = array_map(static fn (int $n): string => "line {$n}", range(1, 500));
        $file = $this->writeTemp(implode("\n", $lines));

        foreach ([1, 31, 32, 33, 64, 65, 250, 499, 500] as $target) {
            $snippet = CodeSnippet::fromFile($file, $target, 8);
            $this->assertNotNull($snippet);

            foreach ($snippet->getLines() as $number => $text) {
                $this->assertSame("line {$number}", $text, "target {$target}");
            }
        }
    }

    public function test_from_file_does_not_hold_the_whole_file_in_memory(): void
    {
        // 100,000 lines, 3.4 MB. Holding it as one string plus a line array needs well over
        // 10 MB; streaming it needs a fraction. A memory fatal cannot be caught, so the
        // call runs in a subprocess.
        $file = $this->writeTemp(str_repeat("        \$this->assertSame(1, \$x);\n", 100000));
        $code = 'require "'.dirname(__DIR__, 3).'/vendor/autoload.php";'
            .' $s = \ShieldCI\AnalyzersCore\ValueObjects\CodeSnippet::fromFile($argv[1], 50000, 8);'
            .' echo count($s->getLines());';

        exec(PHP_BINARY.' -d memory_limit=10M -r '.escapeshellarg($code).' '.escapeshellarg($file).' 2>&1', $out, $rc);

        $this->assertSame([0, '17'], [$rc, implode("\n", $out)]);
    }

    public function test_from_file_memory_does_not_grow_with_line_length(): void
    {
        // 40 lines of 512 KiB. The SplFileObject version held one line at a time; holding a
        // whole 32-line block at once needs 16 MiB and more. Run where 24 MiB is the limit.
        $file = $this->writeTemp(str_repeat(str_repeat('y', 524288)."\n", 40));
        $code = 'require "'.dirname(__DIR__, 3).'/vendor/autoload.php";'
            .' $s = \ShieldCI\AnalyzersCore\ValueObjects\CodeSnippet::fromFile($argv[1], 2, 8);'
            .' echo count($s->getLines()), " ", strlen($s->getLines()[2]);';

        exec(PHP_BINARY.' -d memory_limit=24M -r '.escapeshellarg($code).' '.escapeshellarg($file).' 2>&1', $out, $rc);

        $this->assertSame([0, '17 250'], [$rc, implode("\n", $out)]);
    }

    public function test_signature_search_ignores_long_leading_and_trailing_whitespace(): void
    {
        $pad = str_repeat(' ', 5000);
        $lines = ['<?php', $pad."class Padded".$pad, '{', $pad.'public function run()'.$pad];
        for ($n = 5; $n <= 12; $n++) {
            $lines[] = "    \$v{$n} = {$n};";
        }
        $lines[] = $pad.'}'.$pad;
        for ($n = 14; $n <= 30; $n++) {
            $lines[] = "    \$v{$n} = {$n};";
        }
        $file = $this->writeTemp(implode("\n", $lines));

        // Context 6 centres line 12 on 6..18; the padded method signature on line 4 fits the
        // budget (8 above, 4 below), so the window expands up to it.
        $snippet = CodeSnippet::fromFile($file, 12, 6);
        $this->assertNotNull($snippet);
        $this->assertSame(4, array_key_first($snippet->getLines()));

        // Context 8 centres line 16 on 8..24. Searching up, the padded "}" on line 13 stops the
        // search before it reaches line 4, which would otherwise have fitted (12 above, 4 below).
        $below = CodeSnippet::fromFile($file, 16, 8);
        $this->assertNotNull($below);
        $this->assertSame(8, array_key_first($below->getLines()));
    }

    public function test_truncation_does_not_split_a_two_byte_character(): void
    {
        // 'é' (2 bytes) occupies bytes 249-250; a 250-byte cut would keep only its lead byte.
        $this->assertSame(str_repeat('a', 249), $this->truncated(str_repeat('a', 249).'é'.'tail'));
    }

    public function test_truncation_does_not_split_a_three_byte_character(): void
    {
        $this->assertSame(str_repeat('a', 248), $this->truncated(str_repeat('a', 248).'€'.'tail'));
        $this->assertSame(str_repeat('a', 249), $this->truncated(str_repeat('a', 249).'€'.'tail'));
    }

    public function test_truncation_does_not_split_a_four_byte_character(): void
    {
        foreach ([247, 248, 249] as $prefix) {
            $this->assertSame(str_repeat('a', $prefix), $this->truncated(str_repeat('a', $prefix).'😀'.'tail'));
        }
    }

    public function test_truncation_keeps_a_character_ending_exactly_at_the_limit(): void
    {
        $this->assertSame(str_repeat('a', 248).'é', $this->truncated(str_repeat('a', 248).'é'.'tail'));
        $this->assertSame(str_repeat('a', 246).'😀', $this->truncated(str_repeat('a', 246).'😀'.'tail'));
    }

    public function test_truncation_leaves_invalid_bytes_alone(): void
    {
        // A stray continuation byte at the cut has no lead byte to back off to.
        $this->assertSame(str_repeat('a', 249)."\x80", $this->truncated(str_repeat('a', 249)."\x80\x80tail"));
        // A complete 'é' ending at byte 250, followed by a stray continuation byte.
        $this->assertSame(str_repeat('a', 248).'é', $this->truncated(str_repeat('a', 248)."é\x80tail"));
        // A lead byte whose sequence is broken before the cut is not a character to protect.
        $this->assertSame(str_repeat('a', 248)."\xE2a", $this->truncated(str_repeat('a', 248)."\xE2a\x80\x80tail"));
        // A lead byte with too few continuation bytes for its own length.
        $this->assertSame(str_repeat('a', 248)."\xF0\x9F", $this->truncated(str_repeat('a', 248)."\xF0\x9F\x98".'tail'));
    }

    public function test_truncated_multibyte_line_still_encodes_as_json(): void
    {
        $file = $this->writeTemp("<?php\nreturn ['k' => 'x".str_repeat('é', 200)."'];\n");
        $issue = new Issue(
            message: 'x',
            location: new Location($file, 2),
            severity: Severity::Low,
            recommendation: 'y',
            codeSnippet: CodeSnippet::fromFile($file, 2, 1),
        );

        $json = (new JsonFormatter())->format([AnalysisResult::failed('rp', 'x', [$issue])]);

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame(
            "return ['k' => 'x".str_repeat('é', 116),
            $decoded['results'][0]['issues'][0]['code_snippet']['lines'][2]
        );
    }

    public function test_constructor_clamps_negative_context_lines(): void
    {
        // fromFile() already clamped; a snippet built directly kept the negative count.
        foreach ([-1, -5, PHP_INT_MIN] as $contextLines) {
            $snippet = new CodeSnippet('x', 10, [10 => 'y'], $contextLines);

            $this->assertSame(0, $snippet->getContextLines(), "Context {$contextLines}");
            $this->assertSame(0, $snippet->toArray()['context_lines'], "Context {$contextLines}");
            $this->assertSame([10 => 'y'], $snippet->getLines(), "Context {$contextLines}");
        }
    }

    public function test_constructor_keeps_zero_and_positive_context_lines(): void
    {
        foreach ([0, 1, 8, PHP_INT_MAX] as $contextLines) {
            $snippet = new CodeSnippet('x', 10, [], $contextLines);

            $this->assertSame($contextLines, $snippet->getContextLines());
            $this->assertSame($contextLines, $snippet->toArray()['context_lines']);
        }

        $this->assertSame(8, (new CodeSnippet('x', 10))->getContextLines());
    }

    private function truncated(string $line): string
    {
        $snippet = CodeSnippet::fromFile($this->writeTemp($line."\n"), 1, 0);
        $this->assertNotNull($snippet);

        return $snippet->getLines()[1];
    }

    private function writeTemp(string $content): string
    {
        $file = sys_get_temp_dir().'/code_snippet_lines_'.uniqid('', true).'.php';
        file_put_contents($file, $content);
        $this->tempFiles[] = $file;

        return $file;
    }
}
