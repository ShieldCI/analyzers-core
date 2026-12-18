<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PhpParser\Node\{Expr, Stmt};
use PhpParser\{ParserFactory, PhpVersion};
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Contracts\RecordingParserInterface;
use ShieldCI\AnalyzersCore\Enums\ParseFailureCause;
use ShieldCI\AnalyzersCore\Support\AstParser;
use ShieldCI\AnalyzersCore\Support\ConfigFileParser;
use ShieldCI\AnalyzersCore\Tests\Support\CountingStreamWrapper;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;
use ShieldCI\AnalyzersCore\Tests\Support\RefusesReadsUnderStrictHandler;
use ShieldCI\AnalyzersCore\Tests\Support\RefusingStreamWrapper;

class AstParserTest extends TestCase
{
    use EvaluatesUnderOpenBasedir;
    use RefusesReadsUnderStrictHandler;

    /**
     * Parses, but PHP rejects it at compile time: the second import reuses the alias Clock.
     */
    private const COLLIDING_IMPORTS = <<<'PHP'
<?php
namespace App;

use App\Support\Clock;
use App\Legacy\Clock;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => new Clock());
PHP;

    private AstParser $parser;
    private string $testDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new AstParser();
        $this->testDir = sys_get_temp_dir() . '/shield-ci-ast-test-' . uniqid();
        mkdir($this->testDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        CountingStreamWrapper::unregister();
        if (is_dir($this->testDir)) {
            $this->recursiveDelete($this->testDir);
        }
    }

    private function recursiveDelete(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->recursiveDelete($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function testParseCodeReturnsAstNodes(): void
    {
        $code = '<?php $x = 42;';
        $ast = $this->parser->parseCode($code);

        $this->assertIsArray($ast);
        $this->assertNotEmpty($ast);
        $this->assertContainsOnlyInstancesOf(\PhpParser\Node::class, $ast);
    }

    public function testParseCodeReturnsEmptyArrayForInvalidCode(): void
    {
        $code = '<?php this is not valid php code {{{';
        $ast = $this->parser->parseCode($code);

        $this->assertIsArray($ast);
        $this->assertEmpty($ast);
        $this->assertCount(1, $this->parser->failures());
    }

    public function testParseCodeReturnsEmptyArrayForEmptyCode(): void
    {
        $ast = $this->parser->parseCode('');

        $this->assertIsArray($ast);
        $this->assertEmpty($ast);
        $this->assertSame([], $this->parser->failures());
    }

    public function testParseFileReturnsAstFromFile(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, '<?php $x = 42;');

        $ast = $this->parser->parseFile($file);

        $this->assertIsArray($ast);
        $this->assertNotEmpty($ast);
    }

    public function testParseFileReturnsEmptyArrayForNonExistentFile(): void
    {
        $ast = $this->parser->parseFile('/non/existent/file.php');

        $this->assertIsArray($ast);
        $this->assertEmpty($ast);
    }

    public function testParseFileReturnsEmptyArrayForUnreadableFile(): void
    {
        $file = $this->testDir . '/unreadable.php';
        file_put_contents($file, '<?php $x = 42;');
        chmod($file, 0000);

        $ast = $this->parser->parseFile($file);

        $this->assertIsArray($ast);
        $this->assertEmpty($ast);

        chmod($file, 0644);
    }

    public function testFindNodesFindsSpecificNodeType(): void
    {
        $code = '<?php $x = 42; $y = "hello";';
        $ast = $this->parser->parseCode($code);

        $variables = $this->parser->findNodes($ast, Expr\Variable::class);

        $this->assertCount(2, $variables);
        $this->assertContainsOnlyInstancesOf(Expr\Variable::class, $variables);
    }

    public function testFindNodesReturnsEmptyArrayWhenNoMatches(): void
    {
        $code = '<?php $x = 42;';
        $ast = $this->parser->parseCode($code);

        $methodCalls = $this->parser->findNodes($ast, Expr\MethodCall::class);

        $this->assertIsArray($methodCalls);
        $this->assertEmpty($methodCalls);
    }

    public function testFindMethodCallsFindsMethodByName(): void
    {
        $code = '<?php $obj->execute(); $obj->run(); $obj->execute();';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findMethodCalls($ast, 'execute');

        $this->assertCount(2, $calls);
    }

    public function testFindMethodCallsReturnsEmptyArrayWhenNoMatches(): void
    {
        $code = '<?php $x = 42;';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findMethodCalls($ast, 'nonExistent');

        $this->assertIsArray($calls);
        $this->assertEmpty($calls);
    }

    public function testFindStaticCallsFindsStaticMethodCalls(): void
    {
        $code = '<?php MyClass::doSomething(); OtherClass::doSomething(); MyClass::doSomething();';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findStaticCalls($ast, 'MyClass', 'doSomething');

        $this->assertCount(2, $calls);
    }

    public function testFindStaticCallsReturnsEmptyArrayWhenNoMatches(): void
    {
        $code = '<?php $x = 42;';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findStaticCalls($ast, 'MyClass', 'method');

        $this->assertIsArray($calls);
        $this->assertEmpty($calls);
    }

    public function testFindFunctionCallsFindsFunctionsByName(): void
    {
        $code = '<?php strlen("test"); print_r($x); strlen("again");';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findFunctionCalls($ast, 'strlen');

        $this->assertCount(2, $calls);
    }

    public function testFindFunctionCallsReturnsEmptyArrayWhenNoMatches(): void
    {
        $code = '<?php $x = 42;';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findFunctionCalls($ast, 'nonExistentFunction');

        $this->assertIsArray($calls);
        $this->assertEmpty($calls);
    }

    public function testFindClassesFindsClassDefinitions(): void
    {
        $code = '<?php class Foo {} class Bar {}';
        $ast = $this->parser->parseCode($code);

        $classes = $this->parser->findClasses($ast);

        $this->assertCount(2, $classes);
        $this->assertContainsOnlyInstancesOf(Stmt\Class_::class, $classes);
    }

    public function testFindClassesReturnsEmptyArrayWhenNoClasses(): void
    {
        $code = '<?php $x = 42;';
        $ast = $this->parser->parseCode($code);

        $classes = $this->parser->findClasses($ast);

        $this->assertIsArray($classes);
        $this->assertEmpty($classes);
    }

    public function testFindMethodsFindsAllMethods(): void
    {
        $code = '<?php class Foo { public function bar() {} public function baz() {} }';
        $ast = $this->parser->parseCode($code);

        $methods = $this->parser->findMethods($ast);

        $this->assertCount(2, $methods);
        $this->assertContainsOnlyInstancesOf(Stmt\ClassMethod::class, $methods);
    }

    public function testFindMethodsFindsMethodsInSpecificClass(): void
    {
        $code = '<?php class Foo { public function bar() {} } class Baz { public function qux() {} }';
        $ast = $this->parser->parseCode($code);

        $methods = $this->parser->findMethods($ast, 'Foo');

        $this->assertCount(1, $methods);
        $this->assertEquals('bar', $methods[0]->name->name);
    }

    public function testFindMethodsReturnsEmptyArrayForNonExistentClass(): void
    {
        $code = '<?php class Foo { public function bar() {} }';
        $ast = $this->parser->parseCode($code);

        $methods = $this->parser->findMethods($ast, 'NonExistent');

        $this->assertIsArray($methods);
        $this->assertEmpty($methods);
    }

    public function testFindMethodsMatchesClassNameCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php class foo { public function bar() {} }');

        $methods = $this->parser->findMethods($ast, 'Foo');

        $this->assertCount(1, $methods);
        $this->assertSame('bar', $methods[0]->name->name);
        $this->assertCount(1, $this->parser->findMethods($ast, 'FOO'));
        $this->assertCount(1, $this->parser->findMethods($ast, 'foo'));
    }

    public function testFindMethodsFoldsOnlyAsciiCaseLikePhp(): void
    {
        $ast = $this->parser->parseCode('<?php class Café { public function bar() {} }');

        $this->assertCount(1, $this->parser->findMethods($ast, 'CAFé'));
        $this->assertSame([], $this->parser->findMethods($ast, 'CAFÉ'));
    }

    public function testFindMethodsFindsMethodsOfTraitsEnumsAndInterfaces(): void
    {
        $code = <<<'PHP'
<?php
trait T { public function fromTrait() {} }
enum E { case X; public function fromEnum() {} }
interface I { public function fromInterface(); }
class C { public function fromClass() {} }
PHP;
        $ast = $this->parser->parseCode($code);

        $name = static fn (array $methods): array => array_map(static fn (Stmt\ClassMethod $m) => $m->name->name, $methods);

        $this->assertSame(['fromTrait'], $name($this->parser->findMethods($ast, 't')));
        $this->assertSame(['fromEnum'], $name($this->parser->findMethods($ast, 'E')));
        $this->assertSame(['fromInterface'], $name($this->parser->findMethods($ast, 'I')));
        $this->assertSame(['fromClass'], $name($this->parser->findMethods($ast, 'C')));
    }

    public function testFindMethodsReturnsMethodsOfEveryClassWithTheName(): void
    {
        $code = <<<'PHP'
<?php
namespace A { class Foo { public function first() {} } }
namespace B { class Other { public function other() {} } }
namespace C { trait foo { public function second() {} } }
PHP;
        $ast = $this->parser->parseCode($code);

        $methods = $this->parser->findMethods($ast, 'Foo');

        $this->assertSame(['first', 'second'], array_map(static fn (Stmt\ClassMethod $m) => $m->name->name, $methods));
    }

    public function testFindMethodsReturnsEachMethodOnceWhenASameNamedClassIsDeclaredInside(): void
    {
        $code = '<?php class Foo { public function outer() { class foo { public function inner() {} } } }';
        $ast = $this->parser->parseCode($code);

        $methods = $this->parser->findMethods($ast, 'Foo');

        $this->assertSame(['outer', 'inner'], array_map(static fn (Stmt\ClassMethod $m) => $m->name->name, $methods));
    }

    public function testFindMethodsLeavesOutMethodsOfAClassNestedInAMatchingOne(): void
    {
        $code = '<?php class Outer { function a() { return new class { function b() {} }; } function c() { class Inner { function d() {} } } }';
        $ast = $this->parser->parseCode($code);

        $names = static fn (array $methods): array => array_map(static fn (Stmt\ClassMethod $m) => $m->name->name, $methods);

        $this->assertSame(['a', 'c'], $names($this->parser->findMethods($ast, 'Outer')));
        $this->assertSame(['d'], $names($this->parser->findMethods($ast, 'Inner')));
    }

    public function testFindMethodsDoesNotMatchAnAnonymousClass(): void
    {
        $ast = $this->parser->parseCode('<?php $x = new class { public function bar() {} };');

        $this->assertSame([], $this->parser->findMethods($ast, 'class'));
        $this->assertSame([], $this->parser->findMethods($ast, ''));
        $this->assertCount(1, $this->parser->findMethods($ast));
    }

    public function testFindClassesStillReturnsOnlyClasses(): void
    {
        $ast = $this->parser->parseCode('<?php trait T {} enum E {} interface I {} class C {}');

        $classes = $this->parser->findClasses($ast);

        $this->assertCount(1, $classes);
        $this->assertInstanceOf(Stmt\Class_::class, $classes[0]);
    }

    public function testHasStringConcatenationReturnsTrueWhenPresent(): void
    {
        $code = '<?php $x = "Hello " . "World";';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasStringConcatenation($ast);

        $this->assertTrue($result);
    }

    public function testHasStringConcatenationReturnsFalseWhenAbsent(): void
    {
        $code = '<?php $x = "Hello World";';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasStringConcatenation($ast);

        $this->assertFalse($result);
    }

    public function testHasVariableInterpolationReturnsTrueForCurlyBraceSyntax(): void
    {
        $code = '<?php $x = "Hello {$name}";';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasVariableInterpolation($ast);

        $this->assertTrue($result);
    }

    public function testHasVariableInterpolationReturnsTrueForDirectVariableSyntax(): void
    {
        $code = '<?php $x = "Hello $name";';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasVariableInterpolation($ast);

        $this->assertTrue($result);
    }

    public function testHasVariableInterpolationReturnsFalseWhenAbsent(): void
    {
        $code = '<?php $x = "Hello World";';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasVariableInterpolation($ast);

        $this->assertFalse($result);
    }

    public function testFindVariablesFindsAllVariables(): void
    {
        $code = '<?php $x = 42; $y = $x + 10; $z = $y;';
        $ast = $this->parser->parseCode($code);

        $variables = $this->parser->findVariables($ast);

        $this->assertCount(3, $variables);
        $this->assertContains('x', $variables);
        $this->assertContains('y', $variables);
        $this->assertContains('z', $variables);
    }

    public function testFindVariablesReturnsUniqueNames(): void
    {
        $code = '<?php $x = 42; $x = $x + 1;';
        $ast = $this->parser->parseCode($code);

        $variables = $this->parser->findVariables($ast);

        $this->assertCount(1, $variables);
        $this->assertContains('x', $variables);
    }

    public function testFindVariablesReturnsEmptyArrayWhenNoVariables(): void
    {
        $code = '<?php echo "Hello";';
        $ast = $this->parser->parseCode($code);

        $variables = $this->parser->findVariables($ast);

        $this->assertIsArray($variables);
        $this->assertEmpty($variables);
    }

    public function testParseComplexClassStructure(): void
    {
        $code = '<?php
        namespace App;

        class MyClass {
            private $property;

            public function __construct() {
                $this->property = "value";
            }

            public function method() {
                $this->property->call();
                static::staticCall();
                parent::parentCall();
                return functionCall();
            }
        }';

        $ast = $this->parser->parseCode($code);

        $this->assertNotEmpty($ast);
        $classes = $this->parser->findClasses($ast);
        $this->assertCount(1, $classes);

        $methods = $this->parser->findMethods($ast);
        $this->assertCount(2, $methods);

        $methodCalls = $this->parser->findMethodCalls($ast, 'call');
        $this->assertNotEmpty($methodCalls);
    }

    public function testParseFileReturnsEmptyArrayWhenFileGetContentsFails(): void
    {
        // A directory never reaches file_get_contents(): is_file() rejects it
        // first, so this exercises the not-a-file arm of the guard.
        $dir = $this->testDir . '/subdir';
        mkdir($dir);

        $ast = $this->parser->parseFile($dir);

        $this->assertIsArray($ast);
        $this->assertEmpty($ast);
        $this->assertSame(
            ParseFailureCause::Unreadable,
            $this->parser->failures()[0]->cause
        );
        $this->assertSame('Path is not a file.', $this->parser->failures()[0]->message);
    }

    public function testFindMethodCallsHandlesNonIdentifierMethodNames(): void
    {
        // Test line 78: Method calls with non-Identifier names (dynamic method calls)
        // e.g., $obj->{$method}() or $obj->$method()
        $code = '<?php $obj->{"dynamic"}(); $obj->$method();';
        $ast = $this->parser->parseCode($code);

        // These dynamic calls won't match because name is not Identifier
        $calls = $this->parser->findMethodCalls($ast, 'dynamic');

        // Should return empty because name is not Identifier (line 78 check)
        $this->assertIsArray($calls);
        $this->assertEmpty($calls);
    }

    public function testFindMethodCallsFindsNullsafeMethodCall(): void
    {
        $ast = $this->parser->parseCode('<?php $a?->render();');

        $calls = $this->parser->findMethodCalls($ast, 'render');

        $this->assertCount(1, $calls);
        $this->assertInstanceOf(Expr\NullsafeMethodCall::class, $calls[0]);
    }

    public function testFindMethodCallsFindsNullsafeCallAtTheEndOfAChain(): void
    {
        $ast = $this->parser->parseCode('<?php $c->d()?->render();');

        $calls = $this->parser->findMethodCalls($ast, 'render');

        $this->assertCount(1, $calls);
        $this->assertInstanceOf(Expr\NullsafeMethodCall::class, $calls[0]);
    }

    public function testFindMethodCallsFindsNullsafeCallsInsideAndAfterAChain(): void
    {
        $ast = $this->parser->parseCode('<?php $a?->b()->render(); $c->d()?->render();');

        $calls = $this->parser->findMethodCalls($ast, 'render');

        $this->assertCount(2, $calls);
        $this->assertInstanceOf(Expr\MethodCall::class, $calls[0]);
        $this->assertInstanceOf(Expr\NullsafeMethodCall::class, $calls[1]);
    }

    public function testFindMethodCallsReturnsPlainAndNullsafeCallsInSourceOrder(): void
    {
        $code = <<<'PHP'
<?php
$a->render();
$b?->render();
$c->other();
$d?->other();
$e->render();
PHP;
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findMethodCalls($ast, 'render');

        $this->assertCount(3, $calls);
        $this->assertInstanceOf(Expr\MethodCall::class, $calls[0]);
        $this->assertInstanceOf(Expr\NullsafeMethodCall::class, $calls[1]);
        $this->assertInstanceOf(Expr\MethodCall::class, $calls[2]);
        $this->assertSame([2, 3, 6], array_map(static fn ($call) => $call->getStartLine(), $calls));
    }

    public function testFindMethodCallsIgnoresNullsafeCallWithADifferentName(): void
    {
        $ast = $this->parser->parseCode('<?php $a?->other();');

        $this->assertSame([], $this->parser->findMethodCalls($ast, 'render'));
    }

    public function testFindMethodCallsIgnoresNullsafeCallWithADynamicName(): void
    {
        $ast = $this->parser->parseCode('<?php $m = "render"; $a?->$m(); $a?->{"render"}();');

        $this->assertSame([], $this->parser->findMethodCalls($ast, 'render'));
    }

    public function testFindMethodCallsStillFindsPlainMethodCall(): void
    {
        $ast = $this->parser->parseCode('<?php $a->render();');

        $calls = $this->parser->findMethodCalls($ast, 'render');

        $this->assertCount(1, $calls);
        $this->assertInstanceOf(Expr\MethodCall::class, $calls[0]);
    }

    public function testFindMethodCallsMatchesMethodNameCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php $a->RENDER(); $a?->RENDER(); $a->Render(); $a->render();');

        $calls = $this->parser->findMethodCalls($ast, 'render');

        $this->assertCount(4, $calls);
        $this->assertInstanceOf(Expr\MethodCall::class, $calls[0]);
        $this->assertInstanceOf(Expr\NullsafeMethodCall::class, $calls[1]);
    }

    public function testFindMethodCallsAcceptsMixedCaseSearchNames(): void
    {
        $ast = $this->parser->parseCode('<?php $doc->loadXml($x); $r->xml(); $u->CreateToken("t"); $u->TokenCan("a"); $r->Open("f");');

        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'loadXML'));
        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'XML'));
        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'createToken'));
        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'tokenCan'));
        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'open'));
    }

    public function testFindMethodCallsStillRequiresTheSameName(): void
    {
        $ast = $this->parser->parseCode('<?php $a->renders(); $a->RENDE(); $a?->reNder2();');

        $this->assertSame([], $this->parser->findMethodCalls($ast, 'render'));
    }

    public function testFindMethodCallsDoesNotMatchDynamicNamesCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php $m = "RENDER"; $a->$m(); $a?->$m(); $a->{"RENDER"}(); $a?->{"Render"}();');

        $this->assertSame([], $this->parser->findMethodCalls($ast, 'render'));
    }

    public function testFindMethodCallsFoldsOnlyAsciiCaseLikePhp(): void
    {
        $ast = $this->parser->parseCode('<?php $c->créer(); $c->CRéER(); $c?->CRÉER();');

        $this->assertCount(2, $this->parser->findMethodCalls($ast, 'créer'));
        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'CRÉER'));
    }

    public function testFindStaticCallsHandlesNonIdentifierMethodNames(): void
    {
        // Test line 97: Static calls with non-Identifier names
        $code = '<?php MyClass::{"dynamic"}();';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findStaticCalls($ast, 'MyClass', 'dynamic');

        // Should return empty because name is not Identifier (line 97 check)
        $this->assertIsArray($calls);
        $this->assertEmpty($calls);
    }

    public function testFindStaticCallsFiltersByMethodName(): void
    {
        // Test line 101: When method name doesn't match
        $code = '<?php MyClass::method1(); MyClass::method2();';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findStaticCalls($ast, 'MyClass', 'method1');

        // Should only find method1, not method2 (line 101 filters by name)
        $this->assertCount(1, $calls);
    }

    public function testFindStaticCallsReturnsFalseWhenClassNotNameNode(): void
    {
        // Test line 109: When class is not a Node\Name (e.g., variable class name)
        // e.g., $className::method() or "ClassName"::method()
        $code = '<?php $className::method();';
        $ast = $this->parser->parseCode($code);

        $calls = $this->parser->findStaticCalls($ast, 'SomeClass', 'method');

        // Should return empty because class is not a Name node (line 109)
        $this->assertIsArray($calls);
        $this->assertEmpty($calls);
    }

    public function testFindFunctionCallsReturnsFalseWhenNameNotNameNode(): void
    {
        // Test line 130: Variable function calls have Expr\Variable name, not Node\Name
        // $func("test") produces a FuncCall where name is Expr\Variable, not Node\Name
        $code = '<?php $func("test"); strlen("test");';
        $ast = $this->parser->parseCode($code);

        // $func("test") is a FuncCall but name is Expr\Variable, not Node\Name
        // This exercises line 130 (return false) for the variable call
        $calls = $this->parser->findFunctionCalls($ast, 'func');

        $this->assertIsArray($calls);
        $this->assertEmpty($calls);

        // Confirm strlen is still found (normal path)
        $strlenCalls = $this->parser->findFunctionCalls($ast, 'strlen');
        $this->assertCount(1, $strlenCalls);
    }

    public function testFindFunctionCallsMatchesFunctionNameCaseInsensitively(): void
    {
        // PHP function names are case-insensitive: SYSTEM() calls system()
        $ast = $this->parser->parseCode('<?php SYSTEM($c); system($c); System($c);');

        $this->assertCount(3, $this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testFindFunctionCallsMatchesUppercaseAssertCall(): void
    {
        $ast = $this->parser->parseCode('<?php ASSERT($_GET["x"]);');

        $this->assertCount(1, $this->parser->findFunctionCalls($ast, 'assert'));
    }

    public function testFindFunctionCallsMatchesFullyQualifiedNameCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php \SYSTEM($c); \system($c);');

        $this->assertCount(2, $this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testFindFunctionCallsAcceptsMixedCaseSearchName(): void
    {
        $ast = $this->parser->parseCode('<?php system($c);');

        $this->assertCount(1, $this->parser->findFunctionCalls($ast, 'System'));
    }

    public function testFindFunctionCallsStillRequiresTheSameName(): void
    {
        $ast = $this->parser->parseCode('<?php systems($c); SYSTEMS($c); sys($c);');

        $this->assertEmpty($this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testFindFunctionCallsDoesNotMatchDynamicNameCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php $SYSTEM($c); $system($c);');

        $this->assertEmpty($this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testFindFunctionCallsFoldsOnlyAsciiCaseLikePhp(): void
    {
        // PHP folds only ASCII letters in identifiers: café() and CAFé() are the same
        // function, CAFÉ() is a different one. The exact name still matches.
        $ast = $this->parser->parseCode('<?php café(); CAFé(); CAFÉ();');

        $this->assertCount(2, $this->parser->findFunctionCalls($ast, 'café'));
        $this->assertCount(1, $this->parser->findFunctionCalls($ast, 'CAFÉ'));
    }

    public function testFindStaticCallsMatchesClassAndMethodCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php hash::make($c); Hash::Make($c); Hash::make($c); HASH::MAKE($c);');

        $this->assertCount(4, $this->parser->findStaticCalls($ast, 'Hash', 'make'));
    }

    public function testFindStaticCallsAcceptsMixedCaseSearchNames(): void
    {
        $ast = $this->parser->parseCode('<?php Hash::make($c);');

        $this->assertCount(1, $this->parser->findStaticCalls($ast, 'HASH', 'MAKE'));
    }

    public function testFindStaticCallsMatchesFullyQualifiedClassCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php \hash::make($c); \Hash::make($c);');

        $this->assertCount(2, $this->parser->findStaticCalls($ast, 'Hash', 'make'));
    }

    public function testFindStaticCallsStillRequiresTheSameClassAndMethod(): void
    {
        $ast = $this->parser->parseCode('<?php Hashes::make($c); Hash::makes($c); Foo\Hash::make($c); foo\hash::make($c);');

        $this->assertEmpty($this->parser->findStaticCalls($ast, 'Hash', 'make'));
    }

    public function testFindStaticCallsDoesNotMatchVariableClassCaseInsensitively(): void
    {
        $ast = $this->parser->parseCode('<?php $cls::make($c); $hash::MAKE($c);');

        $this->assertEmpty($this->parser->findStaticCalls($ast, 'Hash', 'make'));
    }

    public function testNamespaceRelativeFunctionCallIsNotTheGlobalFunction(): void
    {
        // namespace\SYSTEM() inside namespace App calls App\SYSTEM, not the global system()
        $ast = $this->parser->parseCode('<?php namespace App; function system($c) {} namespace\SYSTEM($_GET["c"]);');

        $this->assertCount(0, $this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testLowercaseNamespaceRelativeFunctionCallIsNotTheGlobalFunction(): void
    {
        $ast = $this->parser->parseCode('<?php namespace App; function system($c) {} namespace\system($_GET["c"]);');

        $this->assertCount(0, $this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testNamespaceRelativeClassIsNotTheWrittenShortName(): void
    {
        $ast = $this->parser->parseCode('<?php namespace App; namespace\Hash::make($c);');

        $this->assertCount(0, $this->parser->findStaticCalls($ast, 'Hash', 'make'));
    }

    public function testNamespaceRelativeCallInGlobalNamespaceIsTheGlobalFunction(): void
    {
        // Outside a named namespace, namespace\system() is \system()
        $ast = $this->parser->parseCode('<?php namespace\system($_GET["c"]);');

        $this->assertCount(1, $this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testNamespaceRelativeCallInBracedGlobalNamespaceIsTheGlobalFunction(): void
    {
        $ast = $this->parser->parseCode('<?php namespace { namespace\SYSTEM($_GET["c"]); }');

        $this->assertCount(1, $this->parser->findFunctionCalls($ast, 'system'));
    }

    public function testNamespaceRelativeClassInGlobalNamespaceIsTheGlobalClass(): void
    {
        $ast = $this->parser->parseCode('<?php namespace\Hash::make($c);');

        $this->assertCount(1, $this->parser->findStaticCalls($ast, 'Hash', 'make'));
    }

    public function testNamespaceRelativeNameIsJudgedPerNamespaceBlock(): void
    {
        $code = '<?php namespace App { namespace\system($c); namespace\Hash::make($c); } '
            . 'namespace { namespace\system($c); namespace\Hash::make($c); }';
        $ast = $this->parser->parseCode($code);

        $this->assertCount(1, $this->parser->findFunctionCalls($ast, 'system'));
        $this->assertCount(1, $this->parser->findStaticCalls($ast, 'Hash', 'make'));
    }

    public function testNamespaceRelativeNameInSubAstWithoutItsNamespaceIsTreatedAsGlobal(): void
    {
        // A sub-AST passed without its enclosing namespace has no namespace context, so a
        // namespace-relative name in it is conservatively treated as global.
        $ast = $this->parser->parseCode('<?php namespace App; $f = function () { namespace\system($c); namespace\Hash::make($c); };');
        $closures = $this->parser->findNodes($ast, Expr\Closure::class);
        $this->assertCount(1, $closures);

        $this->assertCount(0, $this->parser->findFunctionCalls($ast, 'system'));
        $this->assertCount(1, $this->parser->findFunctionCalls($closures, 'system'));
        $this->assertCount(1, $this->parser->findStaticCalls($closures, 'Hash', 'make'));
    }

    public function testFindFunctionCallsTraversesOnceWhenNoRelativeNameMatches(): void
    {
        // A namespace-relative name that does not match, plus many ordinary calls: the
        // namespace scope is never needed, so the AST is walked exactly once.
        [$ast, $probe] = $this->namespacedAstWithProbe(
            '<?php namespace App; system($c); SYSTEM($c); strlen($c); namespace\other($c); Hash::make($c);'
        );

        $this->assertCount(2, $this->parser->findFunctionCalls($ast, 'system'));
        $this->assertSame(1, $probe->visits);
    }

    public function testFindStaticCallsTraversesOnceWhenNoRelativeNameMatches(): void
    {
        [$ast, $probe] = $this->namespacedAstWithProbe(
            '<?php namespace App; Hash::make($c); HASH::MAKE($c); Other::make($c); namespace\Other::make($c);'
        );

        $this->assertCount(2, $this->parser->findStaticCalls($ast, 'Hash', 'make'));
        $this->assertSame(1, $probe->visits);
    }

    public function testRelativeNameMatchStillResolvesNamespaceScopeAmongManyCalls(): void
    {
        $calls = str_repeat('system($c); Hash::make($c); strlen($c); ', 50);
        [$ast, $probe] = $this->namespacedAstWithProbe(
            '<?php namespace App; ' . $calls . 'namespace\system($c); namespace\SYSTEM($c); namespace\Hash::make($c);'
        );

        // The relative names are inside namespace App, so only the 50 plain calls match.
        $this->assertCount(50, $this->parser->findFunctionCalls($ast, 'system'));
        $this->assertCount(50, $this->parser->findStaticCalls($ast, 'Hash', 'make'));
        // Each finder walks the AST once to search and twice more, once per call, to
        // compute the namespace scope: 3 for findFunctionCalls + 3 for findStaticCalls.
        $this->assertSame(6, $probe->visits);
    }

    /**
     * Parses $code (a single `namespace X;` file) and appends a node to the namespace that
     * counts how many times a traversal descends into it.
     *
     * @return array{0: array<\PhpParser\Node>, 1: Stmt\Nop&object{visits: int}}
     */
    private function namespacedAstWithProbe(string $code): array
    {
        $ast = $this->parser->parseCode($code);
        $namespace = $ast[0];
        $this->assertInstanceOf(Stmt\Namespace_::class, $namespace);

        $probe = new class () extends Stmt\Nop {
            public int $visits = 0;

            public function getSubNodeNames(): array
            {
                $this->visits++;

                return [];
            }
        };
        $namespace->stmts[] = $probe;

        return [$ast, $probe];
    }

    public function testFindStaticCallsFoldsOnlyAsciiCaseLikePhp(): void
    {
        $ast = $this->parser->parseCode('<?php Café::make(); CAFé::make(); CAFÉ::make(); Hash::créer(); HASH::CRéER(); Hash::CRÉER();');

        $this->assertCount(2, $this->parser->findStaticCalls($ast, 'Café', 'make'));
        $this->assertCount(1, $this->parser->findStaticCalls($ast, 'CAFÉ', 'make'));
        $this->assertCount(2, $this->parser->findStaticCalls($ast, 'Hash', 'créer'));
    }

    public function testHasVariableInterpolationDetectsVariablesInStringValues(): void
    {
        // Both strings are double-quoted with real variables, so both parse to
        // InterpolatedString nodes
        $code = '<?php $x = "Hello {$name}"; $y = "Hello $name";';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasVariableInterpolation($ast);

        $this->assertTrue($result);
    }

    public function testHasVariableInterpolationIgnoresVarPatternInSingleQuotedString(): void
    {
        // Single-quoted strings never interpolate: $name is literal text
        $code = '<?php $x = ' . "'" . 'Hello $name' . "'" . ';';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasVariableInterpolation($ast);

        $this->assertFalse($result);
    }

    public function testHasVariableInterpolationDetectsDollarSignPattern(): void
    {
        // "$100" is not a variable, but "$total" is, so the second string is an
        // InterpolatedString node
        $code = '<?php $x = "Price is $100"; $y = "Total: $total";';
        $ast = $this->parser->parseCode($code);

        $result = $this->parser->hasVariableInterpolation($ast);

        $this->assertTrue($result);
    }

    public function testHasVariableInterpolationIgnoresDollarDigitsInDoubleQuotedString(): void
    {
        // A variable name cannot start with a digit, so "$100" is literal text
        $code = '<?php $x = "Price is $100";';
        $ast = $this->parser->parseCode($code);

        $this->assertFalse($this->parser->hasVariableInterpolation($ast));
    }

    public function testHasVariableInterpolationIgnoresDollarAmountInSingleQuotedString(): void
    {
        $code = '<?php $x = ' . "'" . 'costs $5' . "'" . ';';
        $ast = $this->parser->parseCode($code);

        $this->assertFalse($this->parser->hasVariableInterpolation($ast));
    }

    public function testHasVariableInterpolationIgnoresCurlySyntaxInSingleQuotedString(): void
    {
        $code = '<?php $x = ' . "'" . '{$name}' . "'" . ';';
        $ast = $this->parser->parseCode($code);

        $this->assertFalse($this->parser->hasVariableInterpolation($ast));
    }

    public function testHasVariableInterpolationIgnoresVariableInNowdoc(): void
    {
        $code = '<?php $x = <<<' . "'" . 'EOT' . "'" . PHP_EOL . '$name' . PHP_EOL . 'EOT;' . PHP_EOL;
        $ast = $this->parser->parseCode($code);

        $this->assertFalse($this->parser->hasVariableInterpolation($ast));
    }

    public function testHasVariableInterpolationIgnoresEscapedDollarInDoubleQuotedString(): void
    {
        // A backslash-escaped dollar sign is a literal "$", not a variable
        $code = '<?php $x = "' . chr(92) . '$name";';
        $ast = $this->parser->parseCode($code);

        $this->assertFalse($this->parser->hasVariableInterpolation($ast));
    }

    public function testHasVariableInterpolationDetectsVariableInHeredoc(): void
    {
        $code = '<?php $x = <<<EOT' . PHP_EOL . '$name' . PHP_EOL . 'EOT;' . PHP_EOL;
        $ast = $this->parser->parseCode($code);

        $this->assertTrue($this->parser->hasVariableInterpolation($ast));
    }

    public function testHasVariableInterpolationDetectsPropertyFetchInCurlySyntax(): void
    {
        $code = '<?php $x = "{$a->b}";';
        $ast = $this->parser->parseCode($code);

        $this->assertTrue($this->parser->hasVariableInterpolation($ast));
    }

    public function testHasVariableInterpolationDetectsDollarBraceSyntax(): void
    {
        $code = '<?php $x = "${name}";';
        $ast = $this->parser->parseCode($code);

        $this->assertTrue($this->parser->hasVariableInterpolation($ast));
    }

    // --- resolveNames ---

    public function testResolveNamesResolvesFullyQualifiedClassNames(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class User extends Model {}
PHP;
        $ast = $this->parser->parseCode($code);
        $resolved = $this->parser->resolveNames($ast);

        // Find the Class_ node and check extends is resolved
        $classes = $this->parser->findNodes($resolved, \PhpParser\Node\Stmt\Class_::class);
        $this->assertCount(1, $classes);

        /** @var \PhpParser\Node\Stmt\Class_ $classNode */
        $classNode = $classes[0];
        $this->assertNotNull($classNode->extends);

        // By default NameResolver replaces Name nodes with FullyQualified nodes
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $classNode->extends);
        $this->assertSame('Illuminate\Database\Eloquent\Model', $classNode->extends->toString());
    }

    public function testResolveNamesWithEmptyAst(): void
    {
        $resolved = $this->parser->resolveNames([]);

        $this->assertIsArray($resolved);
        $this->assertEmpty($resolved);
    }

    public function testResolveNamesWithReplaceNodesFalseOption(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use App\Models\User;

new User();
PHP;
        $ast = $this->parser->parseCode($code);
        $resolved = $this->parser->resolveNames($ast, ['replaceNodes' => false]);

        // With replaceNodes => false, original Name nodes are preserved
        // but 'resolvedName' attribute is still set
        $newNodes = $this->parser->findNodes($resolved, \PhpParser\Node\Expr\New_::class);
        $this->assertCount(1, $newNodes);

        /** @var \PhpParser\Node\Expr\New_ $newNode */
        $newNode = $newNodes[0];
        $this->assertInstanceOf(\PhpParser\Node\Name::class, $newNode->class);

        // Original short name preserved
        $this->assertSame('User', $newNode->class->toString());

        // But resolvedName attribute has the FQCN
        $resolvedName = $newNode->class->getAttribute('resolvedName');
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $resolvedName);
        $this->assertSame('App\Models\User', $resolvedName->toString());
    }

    public function testResolveNamesKeepsFirstImportWhenAliasesCollide(): void
    {
        $ast = $this->parser->parseCode(self::COLLIDING_IMPORTS);
        $resolved = $this->parser->resolveNames($ast, ['replaceNodes' => false]);

        $newNodes = $this->parser->findNodes($resolved, \PhpParser\Node\Expr\New_::class);
        $this->assertCount(1, $newNodes);

        /** @var \PhpParser\Node\Expr\New_ $newNode */
        $newNode = $newNodes[0];
        $this->assertInstanceOf(\PhpParser\Node\Name::class, $newNode->class);
        $this->assertNotInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $newNode->class);
        $this->assertSame('Clock', $newNode->class->toString());

        $resolvedName = $newNode->class->getAttribute('resolvedName');
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $resolvedName);
        $this->assertSame('App\Support\Clock', $resolvedName->toString());
    }

    public function testResolveNamesResolvesImportsAfterACollision(): void
    {
        // Catching the resolver's throw and keeping the AST fails here: traversal stops
        // at the second import, so Route is never resolved.
        $ast = $this->parser->parseCode(self::COLLIDING_IMPORTS);
        $resolved = $this->parser->resolveNames($ast, ['replaceNodes' => false]);

        $staticCalls = $this->parser->findNodes($resolved, \PhpParser\Node\Expr\StaticCall::class);
        $this->assertCount(1, $staticCalls);

        /** @var \PhpParser\Node\Expr\StaticCall $call */
        $call = $staticCalls[0];
        $this->assertInstanceOf(\PhpParser\Node\Name::class, $call->class);

        $resolvedName = $call->class->getAttribute('resolvedName');
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $resolvedName);
        $this->assertSame('Illuminate\Support\Facades\Route', $resolvedName->toString());
    }

    public function testResolveNamesCollisionIsCaseInsensitiveAndReplacesNodes(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use A\Clock;
use B\clock;

new Clock();
PHP;
        $ast = $this->parser->parseCode($code);
        $resolved = $this->parser->resolveNames($ast);

        $newNodes = $this->parser->findNodes($resolved, \PhpParser\Node\Expr\New_::class);
        $this->assertCount(1, $newNodes);

        /** @var \PhpParser\Node\Expr\New_ $newNode */
        $newNode = $newNodes[0];
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $newNode->class);
        $this->assertSame('A\Clock', $newNode->class->toString());
    }

    public function testResolveNamesDoesNotThrowOnQualifiedSpecialClassName(): void
    {
        // '\self' parses but does not compile, and php-parser reports it while resolving.
        $code = <<<'PHP'
<?php
namespace App;

use Foo\Bar;

new \self();
new Bar();
PHP;
        $ast = $this->parser->parseCode($code);
        $this->assertSame([], $this->parser->failures());

        $resolved = $this->parser->resolveNames($ast, ['replaceNodes' => false]);

        $newNodes = $this->parser->findNodes($resolved, \PhpParser\Node\Expr\New_::class);
        $this->assertCount(2, $newNodes);

        /** @var \PhpParser\Node\Expr\New_ $barNode */
        $barNode = $newNodes[1];
        $this->assertInstanceOf(\PhpParser\Node\Name::class, $barNode->class);

        $resolvedName = $barNode->class->getAttribute('resolvedName');
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $resolvedName);
        $this->assertSame('Foo\Bar', $resolvedName->toString());
    }

    /**
     * The New_ node of a tree parsed from "namespace App; use Foo\Bar; new Bar();".
     *
     * @param  array<\PhpParser\Node>  $ast
     */
    private function onlyNew(array $ast): Expr\New_
    {
        $newNodes = $this->parser->findNodes($ast, Expr\New_::class);
        $this->assertCount(1, $newNodes);
        $this->assertInstanceOf(Expr\New_::class, $newNodes[0]);

        return $newNodes[0];
    }

    public function testResolveNamesDoesNotRewriteTheTreeParseFileCached(): void
    {
        $file = $this->testDir . '/Imports.php';
        file_put_contents($file, "<?php\nnamespace App;\n\nuse Foo\\Bar;\n\nnew Bar();\n");

        $resolved = $this->parser->resolveNames($this->parser->parseFile($file));

        // The returned tree is resolved, as it always was.
        $resolvedClass = $this->onlyNew($resolved)->class;
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $resolvedClass);
        $this->assertSame('Foo\Bar', $resolvedClass->toString());

        // The next analyzer to parse the file still sees the name as it was written.
        $cachedClass = $this->onlyNew($this->parser->parseFile($file))->class;
        $this->assertInstanceOf(\PhpParser\Node\Name::class, $cachedClass);
        $this->assertNotInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $cachedClass);
        $this->assertSame('Bar', $cachedClass->toString());
    }

    public function testResolveNamesDoesNotRewriteTheCallersTree(): void
    {
        $ast = $this->parser->parseCode("<?php\nnamespace App;\n\nuse Foo\\Bar;\n\nnew Bar();\n");
        $before = serialize($ast);

        $resolved = $this->parser->resolveNames($ast);

        $this->assertSame($before, serialize($ast));
        $this->assertNotSame($ast[0], $resolved[0]);

        $resolvedClass = $this->onlyNew($resolved)->class;
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $resolvedClass);
        $this->assertSame('Foo\Bar', $resolvedClass->toString());
    }

    public function testResolveNamesLeavesFunctionConstantAndSpecialNamesUnqualified(): void
    {
        // What the resolveNames() docblock and README promise about the names it does not resolve.
        $code = "<?php\nnamespace App;\nclass C { function f() { return [strlen('x'), FOO, new self()]; } }\n";

        foreach ([[], ['replaceNodes' => false]] as $options) {
            $names = [];
            foreach ($this->parser->findNodes($this->parser->resolveNames($this->parser->parseCode($code), $options), \PhpParser\Node\Name::class) as $name) {
                $this->assertInstanceOf(\PhpParser\Node\Name::class, $name);
                $names[$name->toString()] = $name;
            }

            foreach (['strlen' => 'App\strlen', 'FOO' => 'App\FOO'] as $written => $namespaced) {
                $this->assertNotInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $names[$written]);
                $this->assertNull($names[$written]->getAttribute('resolvedName'));
                $namespacedName = $names[$written]->getAttribute('namespacedName');
                $this->assertInstanceOf(\PhpParser\Node\Name::class, $namespacedName);
                $this->assertSame($namespaced, $namespacedName->toString());
            }

            $this->assertNotInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $names['self']);
            $resolvedSelf = $names['self']->getAttribute('resolvedName');
            if ($options === []) {
                $this->assertNull($resolvedSelf);
            } else {
                $this->assertInstanceOf(\PhpParser\Node\Name::class, $resolvedSelf);
                $this->assertSame('self', $resolvedSelf->toString());
            }
        }
    }

    public function testResolveNamesCopyKeepsParentLinksInsideTheCopy(): void
    {
        $ast = $this->parser->parseCode("<?php\nnamespace App;\nuse Foo\\Bar;\nfunction f() { return new Bar(); }\n");
        (new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\ParentConnectingVisitor()))->traverse($ast);

        $resolved = $this->parser->resolveNames($ast);

        $new = (new \PhpParser\NodeFinder())->findFirstInstanceOf($resolved, Expr\New_::class);
        $this->assertInstanceOf(Expr\New_::class, $new);
        $this->assertFalse($new->hasAttribute('origNode'));

        $top = $new;
        while (($parent = $top->getAttribute('parent')) instanceof \PhpParser\Node) {
            $top = $parent;
        }
        $this->assertSame($resolved[0], $top);
    }

    public function testResolveNamesCopyDoesNotCarryTheOriginalTree(): void
    {
        $code = "<?php\nnamespace App;\nuse Foo\\Bar;\n";
        for ($i = 0; $i < 50; $i++) {
            $code .= "function f{$i}(Bar \$b) { return new Bar(strlen('x'), \$b); }\n";
        }
        $ast = $this->parser->parseCode($code);
        $original = strlen((string) json_encode($ast));

        $resolved = $this->parser->resolveNames($ast);

        $this->assertCount(0, array_filter(
            $this->parser->findNodes($resolved, \PhpParser\Node::class),
            static fn (\PhpParser\Node $node): bool => $node->hasAttribute('origNode'),
        ));
        // Resolving lengthens names a little; carrying the original along would double it.
        $this->assertLessThan($original * 1.2, strlen((string) json_encode($resolved)));
    }

    public function testResolveNamesWithReplaceNodesFalseWritesAttributesOntoTheCallersNodes(): void
    {
        // Consumers call resolveNames($ast, ['replaceNodes' => false]) without using the
        // return value and read the attributes off their own tree. Cloning here would
        // silently leave every one of those reads null.
        $ast = $this->parser->parseCode("<?php\nnamespace App;\n\nuse Foo\\Bar;\n\nclass Baz {}\n\nnew Bar();\n");

        $resolved = $this->parser->resolveNames($ast, ['replaceNodes' => false]);

        $this->assertSame($ast[0], $resolved[0]);

        $class = $this->onlyNew($ast)->class;
        $this->assertInstanceOf(\PhpParser\Node\Name::class, $class);
        $this->assertSame('Bar', $class->toString());
        $resolvedName = $class->getAttribute('resolvedName');
        $this->assertInstanceOf(\PhpParser\Node\Name\FullyQualified::class, $resolvedName);
        $this->assertSame('Foo\Bar', $resolvedName->toString());

        $classes = $this->parser->findNodes($ast, Stmt\Class_::class);
        $this->assertCount(1, $classes);
        $this->assertInstanceOf(Stmt\Class_::class, $classes[0]);
        $this->assertInstanceOf(\PhpParser\Node\Name::class, $classes[0]->namespacedName);
        $this->assertSame('App\Baz', $classes[0]->namespacedName->toString());
    }

    public function testCollectStringLinesReturnsEmptyForCodeWithNoStrings(): void
    {
        $ast = $this->parser->parseCode('<?php $x = Auth::user()->name;');
        $result = $this->parser->collectStringLines($ast);
        $this->assertEmpty($result);
    }

    public function testCollectStringLinesIncludesSingleLineString(): void
    {
        $ast = $this->parser->parseCode('<?php $x = "hello world";');
        $result = $this->parser->collectStringLines($ast);
        $this->assertArrayHasKey(1, $result);
    }

    public function testCollectStringLinesCoversAllLinesOfHeredoc(): void
    {
        // Line 1: <?php
        // Line 2: $x = <<<'DOC'
        // Line 3: line one
        // Line 4: line two
        // Line 5: DOC;
        $code = "<?php\n\$x = <<<'DOC'\nline one\nline two\nDOC;\n";
        $ast = $this->parser->parseCode($code);
        $result = $this->parser->collectStringLines($ast);

        $this->assertArrayHasKey(3, $result, 'First content line of heredoc must be in set');
        $this->assertArrayHasKey(4, $result, 'Second content line of heredoc must be in set');
    }

    public function testCollectStringLinesCoversInterpolatedString(): void
    {
        // Line 1: <?php
        // Line 2: $name = 'user';     <- single-quoted string, line 2
        // Line 3: $msg = "Hello $name";  <- interpolated string, line 3
        $code = "<?php\n\$name = 'user';\n\$msg = \"Hello \$name\";";
        $ast = $this->parser->parseCode($code);
        $result = $this->parser->collectStringLines($ast);

        $this->assertArrayHasKey(2, $result, 'Single-quoted string line must be in set');
        $this->assertArrayHasKey(3, $result, 'Interpolated string line must be in set');
    }

    // --- AST cache ---

    public function testParseFileReturnsSameResultOnSecondCall(): void
    {
        $file = $this->testDir . '/cached.php';
        file_put_contents($file, '<?php class Foo {}');

        $first = $this->parser->parseFile($file);
        $second = $this->parser->parseFile($file);

        $this->assertCount(count($first), $second);
        $this->assertSame($first, $second);
    }

    public function testClearCacheAllowsReparsing(): void
    {
        $file = $this->testDir . '/cached2.php';
        file_put_contents($file, '<?php $x = 1;');

        $first = $this->parser->parseFile($file);
        $this->assertNotEmpty($first);

        $this->parser->clearCache();

        $second = $this->parser->parseFile($file);
        $this->assertNotEmpty($second);
        $this->assertCount(count($first), $second);
    }

    public function testParseFileUpdatesWhenFileChangesAfterClearCache(): void
    {
        $file = $this->testDir . '/changed.php';
        file_put_contents($file, '<?php $x = 1;');

        $first = $this->parser->parseFile($file);
        $this->assertNotEmpty($first);

        // Rewrite the file with different content and clear cache
        file_put_contents($file, '<?php $x = 1; $y = 2; $z = 3;');
        $this->parser->clearCache();

        $second = $this->parser->parseFile($file);
        // New content has 3 statements; old had 1
        $this->assertGreaterThan(count($first), count($second));
    }

    // --- Parser version contract ---

    public function testCompatibilityReportsTheDefaultParserAgainstTheRunningRuntime(): void
    {
        $compatibility = AstParser::compatibility();

        $this->assertSame(PhpVersion::getNewestSupported()->id, $compatibility->parserVersionId);
        $this->assertSame(PhpVersion::getHostVersion()->id, $compatibility->runtimeVersionId);
    }

    /**
     * compatibility() describes the parser the package would build for itself, not the one any
     * particular instance holds. Injecting an older parser is how a caller deliberately
     * exercises UnsupportedSyntax, so it must not register as a broken toolchain -- otherwise
     * every UnsupportedSyntax test here would start reporting one.
     *
     * Asserted structurally rather than behaviourally, and the distinction matters. Building an
     * AstParser with a pinned parser and then asserting compatibility() is unchanged proves
     * nothing: the method is static and reads no instance state, so no constructed object could
     * reach it whatever it held, and the assertion would be a copy of the one above. Staticness
     * IS the property, so pin staticness. Make this method non-static and consult $this->parser
     * and this test fails, which is exactly when it should.
     */
    public function testCompatibilityIsStaticSoNoInstanceCanColourIt(): void
    {
        $this->assertTrue(
            (new \ReflectionMethod(AstParser::class, 'compatibility'))->isStatic()
        );
    }

    /**
     * The behavioural half of the same guarantee: a pinned parser is a deliberate choice, and
     * the parser it pins must not leak into the package-level verdict.
     */
    public function testCompatibilityIgnoresAParserSomebodyInjected(): void
    {
        $pinned = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $this->assertNotSame(
            PhpVersion::getNewestSupported()->id,
            PhpVersion::fromString('8.0')->id,
            'The pinned version must differ from the default, or this test cannot fail.'
        );
        $this->assertSame(
            PhpVersion::getNewestSupported()->id,
            $pinned::compatibility()->parserVersionId
        );
    }

    /**
     * The installed nikic/php-parser must understand the PHP this suite runs on.
     *
     * Nothing else here can see this. AstParser defaults to a parser targeting the
     * running PHP, which reads it only as far as the library's newest version does,
     * and classify() asks the running PHP for a second opinion, so a library older
     * than the runtime never fails loudly — every file using
     * current syntax quietly becomes a ParseFailure with cause UnsupportedSyntax
     * instead of an AST, and every analyzer built on this package stops seeing
     * those files without saying so. The UnsupportedSyntax tests below pin their
     * own parser version deliberately, and nothing here hands the default parser
     * syntax newer than PHP 8.1, so a floor set too low goes unnoticed without
     * this check.
     *
     * This is the regression guard for #72, where composer.json declared a parser
     * range the package could not run on, and no CI leg ever installed the floor
     * to find out. Do not delete it, and do not pin a version here — comparing the
     * installed parser against the live runtime is the whole point.
     *
     * Two situations fail this, and they have different fixes. On the php-parser
     * floor CI leg the parser is pinned low deliberately, so a failure means the
     * declared floor is too low for a PHP row the matrix runs: raise it. Anywhere
     * the parser resolved at newest — the test leg, a laptop — it means no released
     * php-parser understands this runtime yet, and no floor helps until one ships.
     *
     * Its comparison now lives in ParserCompatibility::isSupported() rather than inline
     * here, which is the point of #74 -- one definition, asserted on by the package that
     * ships it. That does mean this test can no longer catch a bug in the comparison
     * itself, so two others hold the pieces it gave up: ParserCompatibilityTest pins
     * isSupported() against literal version ids, including the older-parser case no CI leg
     * here can produce, and testCompatibilityReportsTheDefaultParserAgainstTheRunningRuntime
     * pins which version lands in which constructor slot. Swap those two arguments and this
     * guard still passes while asserting nothing. Do not delete either as trivial.
     */
    public function testTheInstalledParserUnderstandsTheRunningPhpVersion(): void
    {
        $compatibility = AstParser::compatibility();

        $this->assertTrue(
            $compatibility->isSupported(),
            sprintf(
                'nikic/php-parser understands PHP %s at newest, but this suite is running on PHP %s. '
                . 'Files using syntax the parser does not know are recorded as a ParseFailure with '
                . 'cause UnsupportedSyntax rather than parsed. If a released nikic/php-parser '
                . 'supports that runtime, raise the floor in composer.json to it; if none does '
                . 'yet, the parser has not caught up with this PHP and no floor helps until one '
                . 'ships.',
                $compatibility->parserVersion(),
                $compatibility->runtimeVersion()
            )
        );
    }

    // --- The default parser reads code as the running PHP does (#232) ---

    /**
     * Before PHP 8.5, `(void)` is the constant `void` in parentheses: valid, if odd. From 8.5 it
     * is a cast token, so a parser targeting 8.5 on an older runtime rejected the line as a
     * syntax error the runtime does not have -- and recorded it as UnsupportedSyntax.
     *
     * Asserted against the runtime and a host-version parser rather than against literals, so
     * it means the same on every CI row: below 8.5 the line parses to the constant, from 8.5 it
     * is a genuine syntax error. The ternaries pin which of the two this runtime must see, so a
     * row where both opinions agreed on the wrong answer still fails.
     */
    public function testTheDefaultParserReadsAParenthesisedVoidAsTheRunningPhpDoes(): void
    {
        $code = "<?php\n\$x = (void);\n";

        $ast = $this->parser->parseCode($code, '/app/void.php');

        $this->assertSame(PHP_VERSION_ID < 80500, self::runtimeAccepts($code));
        $this->assertEquals(self::hostParse($code), $ast);
        $this->assertSame(
            self::runtimeAccepts($code) ? [] : [ParseFailureCause::SyntaxError],
            array_map(static fn ($failure) => $failure->cause, $this->parser->failures()),
        );
        $this->assertSame(PHP_VERSION_ID < 80500 ? 'void' : null, self::assignedConstant($ast));
    }

    /**
     * The quiet half of the same mismatch: `(void) + 1` parses either way, so no failure was
     * recorded, but a parser targeting 8.5 built a void cast of `+1` where an older runtime
     * adds 1 to the constant `void`. An analyzer walking that AST saw code the user never wrote.
     *
     * No failure-log assertion here: on 8.5 the runtime rejects the line while php-parser, at
     * any target, accepts the cast. That is php-parser's leniency, not what this pins.
     */
    public function testTheDefaultParserBuildsTheRunningPhpsTreeForAVoidThatParsesEitherWay(): void
    {
        $code = "<?php\n\$x = (void) + 1;\n";

        $ast = $this->parser->parseCode($code, '/app/void.php');

        $this->assertEquals(self::hostParse($code), $ast);

        $stmt = $ast[0] ?? null;
        $this->assertInstanceOf(Stmt\Expression::class, $stmt);
        $this->assertInstanceOf(Expr\Assign::class, $stmt->expr);
        $this->assertInstanceOf(
            PHP_VERSION_ID < 80500 ? Expr\BinaryOp\Plus::class : Expr\Cast\Void_::class,
            $stmt->expr->expr,
        );
        $this->assertSame(
            PHP_VERSION_ID < 80500 ? 'void' : null,
            $stmt->expr->expr instanceof Expr\BinaryOp\Plus && $stmt->expr->expr->left instanceof Expr\ConstFetch
                ? $stmt->expr->expr->left->name->toString()
                : null,
        );
    }

    /**
     * The default parser already targets the running PHP, so it is its own second opinion:
     * classify() must not build another parser for the same version and parse a failing file
     * twice. Asserted on the field because a default-built parser cannot be counted from
     * outside. An injected parser still gets a separate host parser, built on demand, which
     * is what lets a pinned parser's failure be told apart from a broken file.
     */
    public function testTheDefaultParserIsItsOwnHostParser(): void
    {
        $pinned = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));
        $hostParser = new \ReflectionProperty(AstParser::class, 'hostParser');

        $this->assertSame(
            (new \ReflectionProperty(AstParser::class, 'parser'))->getValue($this->parser),
            $hostParser->getValue($this->parser),
        );
        $this->assertNull($hostParser->getValue($pinned));
    }

    /**
     * With the default parser as its own host parser, broken grammar is still a syntax error,
     * and so is a compile error the runtime's tokenizer lets through, reported with the
     * parser's own message and line.
     */
    public function testTheDefaultParserStillClassifiesBrokenAndUncompilableCode(): void
    {
        $this->parser->parseCode("<?php\n\$x = ;\n", '/app/broken.php');
        $this->parser->parseCode("<?php\n\n\$a = [1, , 2];\n", '/app/empty.php');

        $failures = $this->parser->failures();
        $this->assertCount(2, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[1]->cause);
        $this->assertSame(3, $failures[1]->line);
        $this->assertSame('Cannot use empty array elements in arrays', $failures[1]->message);
    }

    /**
     * Syntax newer than the running PHP still parses, as it did when the default parser
     * targeted php-parser's newest version: the host-version parser rejects it, and the
     * default parser falls back to the newest version before calling the file broken. The pipe
     * operator is PHP 8.5, so on every older row this goes through the fallback, and on 8.5 the
     * host parser reads it itself; either way the tree is the newest-version parser's.
     */
    public function testSyntaxNewerThanTheRunningPhpStillParses(): void
    {
        $code = "<?php\n\$x = 1 |> strtoupper(...);\n";

        $ast = $this->parser->parseCode($code, '/app/pipe.php');

        $this->assertSame([], $this->parser->failures());
        $this->assertEquals((new ParserFactory())->createForNewestSupportedVersion()->parse($code), $ast);
        $this->assertInstanceOf(Stmt\Expression::class, $ast[0] ?? null);
        $this->assertInstanceOf(Expr\Assign::class, $ast[0]->expr);
        $this->assertInstanceOf(Expr\BinaryOp\Pipe::class, $ast[0]->expr->expr);
    }

    /**
     * A file the fallback accepted is a success like any other: parseFile() caches its AST,
     * and a recovering parse hands it back untouched rather than recovering a failure that
     * never happened.
     */
    public function testAFileTheFallbackAcceptsIsCachedAndNeverRecovered(): void
    {
        $file = $this->testDir . '/Pipe.php';
        file_put_contents($file, "<?php\n\$x = 1 |> strtoupper(...);\n");

        $first = $this->parser->parseFile($file);

        $this->assertNotSame([], $first);
        $this->assertSame($first, $this->parser->parseFile($file));
        $this->assertSame($first, $this->parser->parseFileRecovering($file));
        $this->assertSame([], $this->parser->failures());
        $this->assertSame([], $this->parser->recoveries());
    }

    /**
     * When both versions reject a file, the error reported is the host-version parser's.
     * Below 8.5 the newest version stops at the `(void)` on line 2, which this runtime reads
     * as a valid constant; the real fault is the missing semicolon on line 3. On 8.5 both
     * parsers are the same and line 2 really is broken.
     */
    public function testAFileBothVersionsRejectReportsTheHostParsersError(): void
    {
        $this->parser->parseCode("<?php\n\$x = (void);\n\$a = 1\n\$b = 2;\n", '/app/broken.php');

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
        $this->assertSame(PHP_VERSION_ID < 80500 ? 4 : 2, $failures[0]->line);
        $this->assertSame(
            PHP_VERSION_ID < 80500 ? 'Syntax error, unexpected T_VARIABLE' : "Syntax error, unexpected ';'",
            $failures[0]->message,
        );
    }

    /**
     * The fallback exists only where it can read something the host parser cannot: when the
     * installed library's newest version is newer than the running PHP. Driven with literal
     * versions because each CI row can only produce one of the two answers.
     */
    public function testTheFallbackVersionIsTheNewestOnlyWhenItIsNewerThanTheRuntime(): void
    {
        $fallbackVersion = new \ReflectionMethod(AstParser::class, 'fallbackVersion');
        $v = static fn (string $version): PhpVersion => PhpVersion::fromString($version);

        $this->assertEquals($v('8.5'), $fallbackVersion->invoke(null, $v('8.4'), $v('8.5')));
        $this->assertEquals($v('8.5'), $fallbackVersion->invoke(null, $v('8.1'), $v('8.5')));
        $this->assertNull($fallbackVersion->invoke(null, $v('8.5'), $v('8.5')));
        $this->assertNull($fallbackVersion->invoke(null, $v('8.6'), $v('8.5')));
    }

    /**
     * The default parser takes its fallback from that decision for the running PHP; an
     * injected parser has none, so a pinned parser's failures classify exactly as before.
     */
    public function testOnlyTheDefaultParserHasAFallback(): void
    {
        $pinned = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));
        $property = new \ReflectionProperty(AstParser::class, 'fallbackVersion');

        $this->assertEquals(
            (new \ReflectionMethod(AstParser::class, 'fallbackVersion'))
                ->invoke(null, PhpVersion::getHostVersion(), PhpVersion::getNewestSupported()),
            $property->getValue($this->parser),
        );
        $this->assertNull($property->getValue($pinned));
    }

    /**
     * The fallback parses at whatever version it was given, and a file it rejects too still
     * fails with the host parser's error.
     *
     * Forced to 8.4 so that every CI row reaches it. On the 8.5 row the library is not ahead
     * of the runtime, so the default parser has no fallback of its own, and the pipe tests
     * above never leave the host parser. With an 8.4 fallback, 8.5's host parser rejects
     * `(void);` as a cast with no operand and the fallback reads the constant. Below 8.5 the
     * host parser accepts that line itself, which is the same tree.
     */
    public function testTheFallbackParsesAtItsVersionAndLeavesFailuresToTheHostParser(): void
    {
        (new \ReflectionProperty(AstParser::class, 'fallbackVersion'))
            ->setValue($this->parser, PhpVersion::fromString('8.4'));

        $ast = $this->parser->parseCode("<?php\n\$x = (void);\n", '/app/void.php');
        $this->parser->parseCode("<?php\n\n\$x = ;\n", '/app/broken.php');

        $this->assertSame('void', self::assignedConstant($ast));

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame('/app/broken.php', $failures[0]->path);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
        $this->assertSame(3, $failures[0]->line);
    }

    /**
     * A file with newer syntax and a real fault elsewhere fails both grammars, and recovery
     * must read it with the newest one, as it did when that was the default: recovering at
     * the host version below 8.5 tears the pipe apart and hands back a bare strtoupper(...).
     * On 8.5 there is no fallback and the host grammar reads the pipe itself.
     */
    public function testRecoveryKeepsNewerSyntaxTheFallbackCanRead(): void
    {
        $ast = $this->parser->parseCodeRecovering(
            "<?php\n\$x = 1 |> strtoupper(...);\n\$a = [1, , 2];\nbar();\n",
            '/r.php',
        );

        $first = $ast[0] ?? null;
        $this->assertInstanceOf(Stmt\Expression::class, $first);
        $this->assertInstanceOf(Expr\Assign::class, $first->expr);
        $this->assertInstanceOf(Expr\BinaryOp\Pipe::class, $first->expr->expr);
        $this->assertCount(3, $ast);
        $this->assertSame(['/r.php'], $this->parser->recoveries());
        $this->assertSame(ParseFailureCause::SyntaxError, $this->parser->failures()[0]->cause);
        // Below 8.5 the runtime itself rejects the pipe, so the host parser's error on line 2
        // is the one reported, as on master; on 8.5 the fault is the empty element on line 3.
        $this->assertSame(PHP_VERSION_ID < 80500 ? 2 : 3, $this->parser->failures()[0]->line);
    }

    /**
     * Recovery reads with the fallback's version, whatever it is. Forced to 8.4 so the 8.5 row
     * reaches this path too: there, 8.5's grammar would recover `(void);` as a broken cast,
     * while the 8.4 fallback reads the constant. Below 8.5 the default fallback is 8.5, but
     * forcing 8.4 gives the same tree the host grammar would.
     */
    public function testRecoveryReadsWithTheFallbacksVersion(): void
    {
        (new \ReflectionProperty(AstParser::class, 'fallbackVersion'))
            ->setValue($this->parser, PhpVersion::fromString('8.4'));

        $ast = $this->parser->parseCodeRecovering("<?php\n\$x = (void);\n\$a = [1, , 2];\n", '/v.php');

        $this->assertSame('void', self::assignedConstant($ast));
        $this->assertSame(['/v.php'], $this->parser->recoveries());
    }

    /**
     * Code the running PHP rejects goes to the fallback first, so syntax newer than the runtime
     * costs one parse, not a host parse that is bound to fail followed by the fallback's (#290).
     * Below 8.5 that is the pipe at the default fallback; on 8.5 the fallback is forced to 8.4,
     * whose grammar reads the `(void)` that 8.5 rejects as a cast with no operand.
     */
    public function testCodeTheRuntimeRejectsIsNeverParsedByTheHostParserWhenTheFallbackReadsIt(): void
    {
        $code = $this->codeOnlyTheFallbackReads();
        $host = $this->countHostParses();

        $ast = $this->parser->parseCode($code, '/app/newer.php');

        $this->assertSame(0, $host->parses);
        $this->assertSame([], $this->parser->failures());
        $this->assertEquals($this->fallbackParser()->parse($code), $ast);
    }

    /**
     * Code the running PHP accepts is read by the host parser alone, exactly once, and the
     * fallback is never even built: the pre-check reorders only what the runtime rejects.
     */
    public function testCodeTheRuntimeAcceptsIsParsedOnceByTheHostParserAndNeverByTheFallback(): void
    {
        $this->ensureFallback();
        $host = $this->countHostParses();

        $ast = $this->parser->parseCode("<?php\nclass A {}\n", '/app/a.php');

        $this->assertSame(1, $host->parses);
        $this->assertInstanceOf(Stmt\Class_::class, $ast[0] ?? null);
        $this->assertNull((new \ReflectionProperty(AstParser::class, 'fallbackParser'))->getValue($this->parser));
    }

    /**
     * Code both grammars reject still costs the host parse, once, so the failure carries the
     * host parser's own message and line. That holds whether the runtime rejected the code (the
     * fallback ran first) or accepted it and only php-parser's checks refused it (the host ran
     * first, then the fallback).
     */
    public function testCodeBothGrammarsRejectIsReportedWithTheHostParsersErrorFromOneHostParse(): void
    {
        $this->ensureFallback();
        $broken = "<?php\n\n\$x = ;\n";
        $uncompilable = "<?php\n\$a = [1, , 2];\n";
        $host = $this->countHostParses();

        $this->parser->parseCode($broken, '/app/broken.php');
        $this->parser->parseCode($uncompilable, '/app/empty.php');

        $this->assertSame(2, $host->parses);
        $failures = $this->parser->failures();
        $this->assertCount(2, $failures);
        foreach ([$broken, $uncompilable] as $i => $code) {
            $expected = self::hostError($code);
            $this->assertSame(ParseFailureCause::SyntaxError, $failures[$i]->cause);
            $this->assertSame($expected->getRawMessage(), $failures[$i]->message);
            $this->assertSame($expected->getStartLine(), $failures[$i]->line);
        }
        $this->assertSame(3, $failures[0]->line);
        $this->assertSame('Cannot use empty array elements in arrays', $failures[1]->message);
    }

    /**
     * Should the host parser accept code that both the runtime and the fallback rejected, its
     * tree is the answer and nothing is recorded, as when the host parser ran first. Driven
     * with a host parser that accepts anything, since no real input is known to land here.
     */
    public function testCodeOnlyTheHostParserAcceptsAfterTheFallbackRejectsItIsNotAFailure(): void
    {
        $this->ensureFallback();
        $stub = [new Stmt\Nop()];
        $host = $this->countHostParses($stub);

        $ast = $this->parser->parseCode("<?php\n\$x = ;\n", '/app/broken.php');

        $this->assertSame($stub, $ast);
        $this->assertSame(1, $host->parses);
        $this->assertSame([], $this->parser->failures());
    }

    /**
     * Code the runtime accepts but the host parser rejects still goes to the fallback, after
     * the host parser, and the fallback's tree is a success. No real input is known to land
     * here either -- what php-parser's checks refuse at the host version they refuse at the
     * newest -- so the host parser is one that rejects everything.
     */
    public function testCodeTheHostParserRejectsDespiteTheRuntimeStillReachesTheFallback(): void
    {
        $this->ensureFallback();
        $code = "<?php\n\$x = 1;\n";
        $host = $this->countHostParses(new \PhpParser\Error('Rejected', ['startLine' => 2]));

        $ast = $this->parser->parseCode($code, '/app/x.php');

        $this->assertSame(1, $host->parses);
        $this->assertSame([], $this->parser->failures());
        $this->assertEquals($this->fallbackParser()->parse($code), $ast);
    }

    /**
     * The runtime pre-check runs on every parse where there is a fallback, and PHP's scanner
     * warns about an octal escape above \377 that php-parser's own lexer never decodes, so a
     * valid file holding one must parse as silently as it did before the pre-check existed.
     */
    public function testAValidFileTheScannerWarnsAboutParsesSilently(): void
    {
        $parser = new AstParser();
        $code = "<?php\n\$s = \"" . chr(92) . "400\";\n";

        ob_start();
        $ast = $parser->parseCode($code, '/app/octal.php');
        $output = (string) ob_get_clean();

        $this->assertCount(1, $ast);
        $this->assertSame([], $parser->failures());
        $this->assertSame('', $output);
    }

    /**
     * An injected parser has no fallback, so there is nothing to reorder: it parses every file
     * itself, once, and whatever it answers stands.
     */
    public function testAnInjectedParserParsesOnceWithNoFallback(): void
    {
        $stub = [new Stmt\Nop()];
        $injected = self::countingParser((new ParserFactory())->createForHostVersion(), $stub);
        $parser = new AstParser($injected);

        $this->assertSame($stub, $parser->parseCode("<?php\n\$x = ;\n", '/app/broken.php'));
        $this->assertSame(1, $injected->parses);
        $this->assertSame([], $parser->failures());
        $this->assertNull((new \ReflectionProperty(AstParser::class, 'fallbackParser'))->getValue($parser));
    }

    /**
     * Give the default parser a fallback on every row: the library's own where it is ahead of
     * the runtime, 8.4 on 8.5, where it is not.
     */
    private function ensureFallback(): void
    {
        $property = new \ReflectionProperty(AstParser::class, 'fallbackVersion');

        if ($property->getValue($this->parser) === null) {
            $property->setValue($this->parser, PhpVersion::fromString('8.4'));
        }
    }

    /**
     * Code the running PHP rejects and the default parser's fallback reads, after giving it one.
     */
    private function codeOnlyTheFallbackReads(): string
    {
        $this->ensureFallback();
        $code = PHP_VERSION_ID < 80500 ? "<?php\n\$x = 1 |> strtoupper(...);\n" : "<?php\n\$x = (void);\n";

        $this->assertFalse(self::runtimeAccepts($code));
        $this->assertSame([], self::hostParse($code));

        return $code;
    }

    private function fallbackParser(): \PhpParser\Parser
    {
        $version = (new \ReflectionProperty(AstParser::class, 'fallbackVersion'))->getValue($this->parser);
        $this->assertInstanceOf(PhpVersion::class, $version);

        return (new ParserFactory())->createForVersion($version);
    }

    /**
     * Swap the default parser's host parser -- $parser and $hostParser are the same object --
     * for one that counts its parses.
     *
     * @param  array<\PhpParser\Node\Stmt>|\PhpParser\Error|null  $result  What every parse
     *        returns, or throws, instead of the real tree.
     * @return \PhpParser\Parser&object{parses: int}
     */
    private function countHostParses(array|\PhpParser\Error|null $result = null): \PhpParser\Parser
    {
        $counting = self::countingParser((new ParserFactory())->createForHostVersion(), $result);

        (new \ReflectionProperty(AstParser::class, 'parser'))->setValue($this->parser, $counting);
        (new \ReflectionProperty(AstParser::class, 'hostParser'))->setValue($this->parser, $counting);

        return $counting;
    }

    /**
     * @param  array<\PhpParser\Node\Stmt>|\PhpParser\Error|null  $result
     * @return \PhpParser\Parser&object{parses: int}
     */
    private static function countingParser(\PhpParser\Parser $inner, array|\PhpParser\Error|null $result): \PhpParser\Parser
    {
        return new class ($inner, $result) implements \PhpParser\Parser {
            public int $parses = 0;

            /** @param array<\PhpParser\Node\Stmt>|\PhpParser\Error|null $result */
            public function __construct(
                private readonly \PhpParser\Parser $inner,
                private readonly array|\PhpParser\Error|null $result,
            ) {
            }

            public function parse(string $code, ?\PhpParser\ErrorHandler $errorHandler = null): ?array
            {
                $this->parses++;

                if ($this->result instanceof \PhpParser\Error) {
                    throw $this->result;
                }

                return $this->result ?? $this->inner->parse($code, $errorHandler);
            }

            public function getTokens(): array
            {
                return $this->inner->getTokens();
            }
        };
    }

    /**
     * The error php-parser targeting the running PHP rejects $code with.
     */
    private static function hostError(string $code): \PhpParser\Error
    {
        try {
            (new ParserFactory())->createForHostVersion()->parse($code);
        } catch (\PhpParser\Error $e) {
            return $e;
        }

        throw new \LogicException('The host parser accepted the code.');
    }

    private static function runtimeAccepts(string $code): bool
    {
        // Only the throw matters; the comparison is there because PHPStan rejects a bare call.
        try {
            return token_get_all($code, TOKEN_PARSE) !== [];
        } catch (\CompileError) {
            return false;
        }
    }

    /**
     * What php-parser targeting the running PHP builds from $code, or [] if it rejects it.
     *
     * @return array<\PhpParser\Node>
     */
    private static function hostParse(string $code): array
    {
        try {
            return (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        } catch (\PhpParser\Error) {
            return [];
        }
    }

    /**
     * The constant `$x = <constant>;` assigns, or null when the AST is anything else.
     *
     * @param  array<\PhpParser\Node>  $ast
     */
    private static function assignedConstant(array $ast): ?string
    {
        $stmt = $ast[0] ?? null;

        return $stmt instanceof Stmt\Expression
            && $stmt->expr instanceof Expr\Assign
            && $stmt->expr->expr instanceof Expr\ConstFetch
            ? $stmt->expr->expr->name->toString()
            : null;
    }

    // --- Recorded parse failures ---

    public function testFailuresIsEmptyForAFreshParser(): void
    {
        $this->assertSame([], $this->parser->failures());
    }

    public function testASuccessfulParseRecordsNothing(): void
    {
        $file = $this->testDir . '/good.php';
        file_put_contents($file, '<?php class Good {}');

        $this->assertNotEmpty($this->parser->parseFile($file));
        $this->assertSame([], $this->parser->failures());
    }

    public function testEmptySourceIsNotAFailure(): void
    {
        $file = $this->testDir . '/empty.php';
        file_put_contents($file, '');

        $this->assertSame([], $this->parser->parseFile($file));
        $this->assertSame([], $this->parser->failures());
    }

    public function testReportsAGenuineSyntaxErrorWithTheParsersOwnMessageAndLine(): void
    {
        $file = $this->testDir . '/BrokenController.php';
        file_put_contents($file, "<?php\n\nclass BrokenController\n{\n    public function index(\n}\n");

        $this->parser->parseFile($file);

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame($file, $failures[0]->path);
        $this->assertSame(6, $failures[0]->line);
        $this->assertStringContainsString('Syntax error', $failures[0]->message);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
    }

    public function testClassifiesSyntaxThePinnedParserCannotUnderstandSeparately(): void
    {
        // An enum is valid PHP on every runtime this package supports (8.1 is the
        // floor) and invalid to a parser pinned to 8.0, which is exactly the shape
        // of "the pinned parser is older than the runtime".
        //
        // Do NOT swap this for a newer construct such as `readonly class`: an 8.2
        // feature is rejected by the 8.1 runtime too, so both opinions would agree
        // and this would classify as SyntaxError on the 8.1 CI leg only.
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $parser->parseCode(
            "<?php\n\nnamespace App\\Enums;\n\nenum Suit: string\n{\n    case Hearts = 'H';\n}\n",
            '/app/Enums/Suit.php'
        );

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::UnsupportedSyntax, $failures[0]->cause);
    }

    public function testTheSameFileIsAGenuineSyntaxErrorToEveryParserVersion(): void
    {
        // Guards the discriminator against simply echoing the pinned parser's
        // opinion: with the same 8.0 parser as the test above, code no PHP runtime
        // accepts is still reported as a genuine syntax error.
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $parser->parseCode("<?php\n\nclass Broken\n{\n    public function index(\n}\n", '/app/Broken.php');

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
    }

    /**
     * Code whose grammar is fine but that PHP refuses to compile. token_get_all() with
     * TOKEN_PARSE stops before the compile pass, so it accepts all three; php-parser raises
     * the same error PHP does at compile time.
     *
     * @return array<string, array{string}>
     */
    public static function codeThatParsesButDoesNotCompile(): array
    {
        return [
            'empty array element' => ["<?php\n\$a = ['auth', , 'verified'];\n"],
            'reserved class name' => ["<?php\nclass self {}\n"],
            'reserved class name, any case' => ["<?php\nclass Parent {}\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeThatParsesButDoesNotCompile')]
    public function testCodeThatDoesNotCompileIsASyntaxError(string $code): void
    {
        $this->parser->parseCode($code, '/app/Broken.php');

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeThatParsesButDoesNotCompile')]
    public function testCodeThatDoesNotCompileIsASyntaxErrorToAPinnedParserToo(string $code): void
    {
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $parser->parseCode($code, '/app/Broken.php');

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
    }

    public function testPinnedParserRejectsNewSyntaxInAFileWithACompileErrorElsewhere(): void
    {
        // The pinned parser stops at the enum on line 2, which is valid. The file is broken
        // because of line 3, so the failure must point there, not at the valid line.
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $parser->parseCode("<?php\nenum E { case A; }\n\$a = [1, , 2];\n", '/app/x.php');

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
        $this->assertSame(3, $failures[0]->line);
        $this->assertSame('Cannot use empty array elements in arrays', $failures[0]->message);
    }

    public function testPinnedParserRejectsNewSyntaxInAFileWithAGrammarErrorElsewhere(): void
    {
        // The runtime rejects this file too, but for line 4, not the valid enum on line 2.
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $parser->parseCode("<?php\nenum E { case A; }\n\$a = 1\n\$b = 2;\n", '/app/x.php');

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
        $this->assertSame(4, $failures[0]->line);
        $this->assertSame('Syntax error, unexpected T_VARIABLE', $failures[0]->message);
    }

    public function testTheHostParsersLineIsTranslatedWhenItIsTheOneReported(): void
    {
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));
        $seen = [];

        $parser->parseCode(
            "<?php\nenum E { case A; }\n\$a = [1, , 2];\n",
            '/app/x.blade.php',
            static function (int $line) use (&$seen): int {
                $seen[] = $line;

                return $line + 100;
            },
        );

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame([3], $seen);
        $this->assertSame(103, $failures[0]->line);
    }

    public function testAMissingSemicolonIsStillASyntaxError(): void
    {
        $this->parser->parseCode("<?php\n\$a = 1\n\$b = 2;\n", '/app/Broken.php');

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
    }

    public function testNewSyntaxThePinnedParserReportsWithoutTheSyntaxErrorPrefixIsStillUnsupported(): void
    {
        // A parser pinned to 8.0 rejects asymmetric visibility (PHP 8.4) with "Multiple
        // access type modifiers are not allowed" -- the wording of a semantic check, not of
        // a grammar error. Telling the causes apart by message would call this file broken.
        // Asymmetric visibility is itself new in 8.4, so an older runtime rejects it too and
        // it is a genuine syntax error there: the classification is relative to the runtime.
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $parser->parseCode("<?php\nclass A\n{\n    public private(set) int \$x = 1;\n}\n", '/app/A.php');

        $failures = $parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame('Multiple access type modifiers are not allowed', $failures[0]->message);
        $this->assertSame(
            PHP_VERSION_ID >= 80400 ? ParseFailureCause::UnsupportedSyntax : ParseFailureCause::SyntaxError,
            $failures[0]->cause,
        );
    }

    public function testRecordsAFailureWithNoPathWhenParseCodeIsGivenNoOrigin(): void
    {
        $this->parser->parseCode('<?php class Broken {');

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertNull($failures[0]->path);
        $this->assertSame(ParseFailureCause::SyntaxError, $failures[0]->cause);
    }

    public function testRecordsTheOriginItWasGiven(): void
    {
        $this->parser->parseCode('<?php class Broken {', '/app/Origin.php');

        $this->assertSame('/app/Origin.php', $this->parser->failures()[0]->path);
    }

    public function testRecordsAMissingFileAsUnreadable(): void
    {
        $this->parser->parseFile($this->testDir . '/absent.php');

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame($this->testDir . '/absent.php', $failures[0]->path);
        $this->assertNull($failures[0]->line);
        $this->assertSame('File does not exist.', $failures[0]->message);
        $this->assertSame(ParseFailureCause::Unreadable, $failures[0]->cause);
    }

    public function testRecordsAFileItIsNotAllowedToReadAsUnreadable(): void
    {
        $file = $this->testDir . '/locked.php';
        file_put_contents($file, '<?php $x = 42;');
        chmod($file, 0000);

        $this->parser->parseFile($file);

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame('File is not readable.', $failures[0]->message);
        $this->assertSame(ParseFailureCause::Unreadable, $failures[0]->cause);

        chmod($file, 0644);
    }

    public function testRecordsTheSameFileOnlyOnceAcrossRepeatedParses(): void
    {
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i(\n}\n");

        $this->parser->parseFile($file);
        $this->parser->parseFile($file);

        $this->assertCount(1, $this->parser->failures());
    }

    public function testRecordsTheSameFileOnlyOnceAcrossClearCache(): void
    {
        // Consumers call clearCache() once per analyzer, so the same broken file is
        // re-parsed dozens of times in a single run. Without dedup one file would
        // produce one record per analyzer.
        $file = $this->testDir . '/Broken2.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i(\n}\n");

        for ($i = 0; $i < 5; $i++) {
            $this->parser->parseFile($file);
            $this->parser->clearCache();
        }

        $this->assertCount(1, $this->parser->failures());
    }

    public function testDistinctFilesAreRecordedSeparately(): void
    {
        $first = $this->testDir . '/One.php';
        $second = $this->testDir . '/Two.php';
        file_put_contents($first, '<?php class One {');
        file_put_contents($second, '<?php class Two {');

        $this->parser->parseFile($first);
        $this->parser->parseFile($second);

        $failures = $this->parser->failures();
        $this->assertCount(2, $failures);
        $this->assertSame([$first, $second], array_column($failures, 'path'));
    }

    public function testResetFailuresEmptiesTheLog(): void
    {
        $this->parser->parseCode('<?php class Broken {', '/app/Broken.php');
        $this->assertCount(1, $this->parser->failures());

        $this->parser->resetFailures();

        $this->assertSame([], $this->parser->failures());
    }

    public function testClearCacheLeavesRecordedFailuresAlone(): void
    {
        // The failure log is run-scoped; the AST cache is per-analyzer. Draining one
        // must not drain the other.
        $this->parser->parseCode('<?php class Broken {', '/app/Broken.php');

        $this->parser->clearCache();

        $this->assertCount(1, $this->parser->failures());
    }

    public function testReparsingAfterResetFailuresRecordsTheFailureAgain(): void
    {
        // #78: the reverse of the test above. Resetting the log must not leave the cache
        // holding a failed parse, or the re-parse would return the same empty AST while
        // recording nothing - hasFailure() false for a file that still does not parse.
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i(\n}\n");

        $this->parser->parseFile($file);
        $this->parser->resetFailures();

        $ast = $this->parser->parseFile($file);

        $this->assertSame([], $ast);
        $this->assertTrue($this->parser->hasFailure($file));
        $this->assertCount(1, $this->parser->failures());
    }

    public function testRecoveryCanBeRecordedAfterResetFailuresWithoutClearCache(): void
    {
        // What a hasFailure()-gated fallback does on a second run in the same process.
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i(\n}\n");

        $this->parser->parseFile($file);
        $this->parser->resetFailures();
        $this->parser->parseFile($file);

        $this->assertTrue($this->parser->recordRecovery($file));
        $this->assertSame([$file], $this->parser->recoveries());
    }

    public function testAParsedFileIsStillServedFromTheCacheAfterResetFailures(): void
    {
        // Only failed parses skip the cache: a file that parsed returns the same nodes
        // and records nothing, however the log was reset in between.
        $file = $this->testDir . '/Good.php';
        file_put_contents($file, '<?php class Good {}');

        $first = $this->parser->parseFile($file);
        $this->parser->resetFailures();
        $second = $this->parser->parseFile($file);

        $this->assertNotEmpty($first);
        $this->assertSame($first, $second);
        $this->assertSame([], $this->parser->failures());
    }

    public function testAnEmptyFileParsedRepeatedlyRecordsNothing(): void
    {
        // An empty file parses cleanly to no statements. Whether or not it is served from
        // the cache, it must keep being told apart from a failure.
        $file = $this->testDir . '/Empty.php';
        file_put_contents($file, "<?php\n");

        $this->assertSame([], $this->parser->parseFile($file));
        $this->assertSame([], $this->parser->parseFile($file));
        $this->assertFalse($this->parser->hasFailure($file));
        $this->assertSame([], $this->parser->failures());
    }

    public function testAPartialAstRecoveredByASubclassIsNotCached(): void
    {
        // The cache is gated on the failure log, not on an empty AST. A subclass that falls
        // back to its own recovery after parent::parseCode() fails hands back nodes, and a
        // cached copy of those would hide the failure after resetFailures() just as #78 did.
        $parser = new class () extends AstParser {
            public int $parses = 0;

            public function parseCode(string $code, ?string $origin = null, ?callable $translateLine = null): array
            {
                $this->parses++;
                $ast = parent::parseCode($code, $origin, $translateLine);

                return $origin !== null && $this->hasFailure($origin) ? [new Stmt\Nop()] : $ast;
            }
        };

        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i(\n}\n");

        $this->assertNotEmpty($parser->parseFile($file));
        $parser->resetFailures();
        $this->assertNotEmpty($parser->parseFile($file));

        $this->assertSame(2, $parser->parses);
        $this->assertTrue($parser->hasFailure($file));
    }

    public function testTranslatesTheReportedLineWhenATranslatorIsGiven(): void
    {
        // A caller parsing generated code (a compiled template) knows the real source
        // path but cannot know which line will fail until the parse happens.
        $this->parser->parseCode(
            "<?php\nclass B { public function i( }\n",
            '/resources/views/x.blade.php',
            fn (int $line) => $line * 100
        );

        $this->assertSame(200, $this->parser->failures()[0]->line);
    }

    public function testReportsNoLineWhenTheTranslatorCannotMapIt(): void
    {
        // A translator is caller-supplied code; a lineMap miss returning 0 must not
        // surface as "line 0" in a report.
        $this->parser->parseCode(
            "<?php\nclass B { public function i( }\n",
            '/resources/views/x.blade.php',
            fn (int $line) => 0
        );

        $this->assertNull($this->parser->failures()[0]->line);
    }

    public function testDoesNotCallTheLineTranslatorOnASuccessfulParse(): void
    {
        $called = false;

        $this->parser->parseCode(
            "<?php\n\$a = 1;\n",
            '/resources/views/ok.blade.php',
            function (int $line) use (&$called) {
                $called = true;

                return $line;
            }
        );

        $this->assertFalse($called);
        $this->assertSame([], $this->parser->failures());
    }

    public function testAcceptsAnInjectedParser(): void
    {
        $parser = new AstParser((new ParserFactory())->createForVersion(PhpVersion::fromString('8.0')));

        $this->assertNotEmpty($parser->parseCode('<?php $x = 1;'));
    }

    // --- Recording that a caller recovered from a failure ---

    public function testHasFailureReportsWhetherAPathWasRecorded(): void
    {
        $this->assertFalse($this->parser->hasFailure('/app/Broken.php'));

        $this->parser->parseCode('<?php class Broken {', '/app/Broken.php');

        $this->assertTrue($this->parser->hasFailure('/app/Broken.php'));
    }

    public function testHasFailureIsFalseForAFileThatParsedToNoStatements(): void
    {
        // The precondition callers need: an empty file parses successfully and records
        // nothing, so an empty AST does not mean the parse failed.
        $this->assertSame([], $this->parser->parseCode('<?php', '/app/Empty.php'));

        $this->assertFalse($this->parser->hasFailure('/app/Empty.php'));
    }

    public function testHasFailureMatchesThePathSpellingItWasGiven(): void
    {
        $file = $this->testDir . '/Broken1.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i(\n}\n");

        $this->parser->parseFile($file);

        // Both directions: normalising on one side alone would silently miss every key
        // the other side wrote, so the mismatch must report false and the match true.
        $this->assertFalse($this->parser->hasFailure($this->testDir . '/sub/../Broken1.php'));
        $this->assertTrue($this->parser->hasFailure($file));
    }

    public function testRecordRecoveryAnnotatesTheFailureWithoutRemovingIt(): void
    {
        $this->parser->parseCode('<?php class Broken {', '/app/Broken.php');

        $this->assertTrue($this->parser->recordRecovery('/app/Broken.php'));

        // The file still would not parse. That fact is not the recovering caller's to erase.
        $this->assertSame(['/app/Broken.php'], array_column($this->parser->failures(), 'path'));
        $this->assertSame(['/app/Broken.php'], $this->parser->recoveries());
    }

    public function testRecordRecoveryReportsWhetherThereWasAFailureToAnnotate(): void
    {
        $this->assertFalse($this->parser->recordRecovery('/app/NeverParsed.php'));
        $this->assertSame([], $this->parser->recoveries());

        $this->parser->parseCode('<?php class Broken {', '/app/Broken.php');

        $this->assertTrue($this->parser->recordRecovery('/app/Broken.php'));
    }

    public function testRecordRecoveryIsIdempotent(): void
    {
        $this->parser->parseCode('<?php class Broken {', '/app/Broken.php');

        $this->parser->recordRecovery('/app/Broken.php');
        $this->parser->recordRecovery('/app/Broken.php');

        $this->assertSame(['/app/Broken.php'], $this->parser->recoveries());
    }

    public function testOneCallersRecoveryDoesNotEraseAnothersSkip(): void
    {
        // The reason this is additive. The log is keyed per file and shared by every
        // caller, and record() keeps the first sighting, so the entry under a path may
        // belong to a caller that genuinely skipped the file. A later caller recovering
        // part of it must not be able to delete that.
        $file = $this->testDir . '/Shared.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i(\n}\n");

        // Caller A: parses, fails, skips the file.
        $this->parser->parseFile($file);

        // Caller B: re-parses after the cache is drained, then recovers part of it.
        $this->parser->clearCache();
        $this->parser->parseFile($file);
        $this->parser->recordRecovery($file);

        $this->assertSame(
            [$file],
            array_column($this->parser->failures(), 'path'),
            'A recovery must not remove the record of a caller that skipped the file.'
        );
    }

    public function testRecoveriesAreAlwaysASubsetOfFailures(): void
    {
        $this->parser->parseCode('<?php class One {', '/app/One.php');
        $this->parser->parseCode('<?php class Two {', '/app/Two.php');

        $this->parser->recordRecovery('/app/Two.php');
        $this->parser->recordRecovery('/app/NeverParsed.php');

        $this->assertSame(
            [],
            array_diff($this->parser->recoveries(), array_column($this->parser->failures(), 'path'))
        );
    }

    public function testResetFailuresClearsRecoveriesToo(): void
    {
        // Both logs are run-scoped; a recovery outliving its failure would leave
        // recoveries() naming a path failures() no longer knows about.
        $this->parser->parseCode('<?php class Broken {', '/app/Broken.php');
        $this->parser->recordRecovery('/app/Broken.php');

        $this->parser->resetFailures();

        $this->assertSame([], $this->parser->failures());
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testAnOriginLessFailureIsReachableByItsHashedKey(): void
    {
        // With no origin the record is keyed on a hash of the code and names no path. The
        // key namespace is shared with real paths, so that key is an ordinary string a
        // caller holding the code can reconstruct - worth pinning rather than implying
        // the entry is unreachable.
        $code = '<?php class Broken {';
        $this->parser->parseCode($code);

        $this->assertNull($this->parser->failures()[0]->path);
        $this->assertTrue($this->parser->hasFailure('code:' . md5($code)));
    }

    public function testAnUnreadablePathCanBeAnnotatedButKeepsItsRecord(): void
    {
        // Nothing read the file, so no caller can have recovered from it in the usual
        // sense. Annotating is still harmless because the failure survives either way.
        $absent = $this->testDir . '/absent.php';

        $this->parser->parseFile($absent);
        $this->parser->recordRecovery($absent);

        $this->assertSame([$absent], array_column($this->parser->failures(), 'path'));
    }

    // --- Recovering a partial AST from a file that would not parse ---

    /**
     * A missing semicolon: php-parser's error recovery rebuilds the whole class, including
     * the statement after the broken line.
     */
    private const MISSING_SEMICOLON = "<?php\nclass Broken\n{\n    public function index()\n    {\n        \$a = 1\n        \$this->render();\n    }\n}\n";

    /**
     * A method left unclosed: recovery has nothing it can rebuild and returns null.
     */
    private const MISSING_BRACE = "<?php\nclass B\n{\n    public function i(\n}\n";

    /**
     * Pin a file's mtime so a rewrite keeps the same AST cache key. Without this a rewrite
     * that happens to cross a second boundary would miss the cache by accident, and a test
     * asserting "not served from the cache" would pass for the wrong reason.
     */
    private function writeWithPinnedMtime(string $file, string $code): void
    {
        file_put_contents($file, $code);
        touch($file, 1_700_000_000);
        clearstatcache(true, $file);
    }

    public function testParseFileRecoveringRebuildsAFileWithAMissingSemicolon(): void
    {
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);

        $ast = $this->parser->parseFileRecovering($file);

        $this->assertNotEmpty($ast);
        $this->assertCount(1, $this->parser->findClasses($ast));
        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'render'));
        $this->assertTrue($this->parser->hasFailure($file));
        $this->assertSame([$file], $this->parser->recoveries());
    }

    public function testParseFileRecoveringRecordsExactlyWhatParseFileRecords(): void
    {
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);

        $plain = new AstParser();
        $plain->parseFile($file);

        $this->parser->parseFileRecovering($file);

        $this->assertEquals($plain->failures(), $this->parser->failures());
        $this->assertSame(ParseFailureCause::SyntaxError, $this->parser->failures()[0]->cause);
    }

    public function testParseFileRecoveringDoesNotCacheARecoveredAst(): void
    {
        // Same mtime both times, so a cached copy would be served. A recovered AST is
        // partial, and caching it would hand the fix's author the broken file's AST.
        $file = $this->testDir . '/Broken.php';
        $this->writeWithPinnedMtime($file, self::MISSING_SEMICOLON);

        $this->assertCount(0, $this->parser->findMethodCalls($this->parser->parseFileRecovering($file), 'flush'));

        $this->writeWithPinnedMtime($file, str_replace('$a = 1', '$a = 1; $this->flush();', self::MISSING_SEMICOLON));

        $this->assertCount(1, $this->parser->findMethodCalls($this->parser->parseFileRecovering($file), 'flush'));
    }

    public function testParseFileRecoveringRecoversAgainOnEveryCall(): void
    {
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);

        $first = $this->parser->parseFileRecovering($file);
        $second = $this->parser->parseFileRecovering($file);

        $this->assertNotEmpty($second);
        $this->assertEquals($first, $second);
        $this->assertCount(1, $this->parser->failures());
        $this->assertSame([$file], $this->parser->recoveries());
    }

    public function testParseFileRecoveringAnnotatesAFailureParseFileRecordedFirst(): void
    {
        // The failure is already in the log, so record() adds nothing this time. Recovery
        // must key on this parse having failed, not on the log having grown.
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);

        $this->parser->parseFile($file);
        $this->assertSame([], $this->parser->recoveries());

        $this->assertNotEmpty($this->parser->parseFileRecovering($file));
        $this->assertCount(1, $this->parser->failures());
        $this->assertSame([$file], $this->parser->recoveries());
    }

    public function testParseFileRecoveringReturnsNothingWhenNothingCanBeRebuilt(): void
    {
        $file = $this->testDir . '/Unclosed.php';
        file_put_contents($file, self::MISSING_BRACE);

        $this->assertSame([], $this->parser->parseFileRecovering($file));
        $this->assertTrue($this->parser->hasFailure($file));
        $this->assertSame(5, $this->parser->failures()[0]->line);
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseFileRecoveringTakesTheOrdinaryPathForACleanFile(): void
    {
        $file = $this->testDir . '/Good.php';
        $this->writeWithPinnedMtime($file, '<?php class Good { public function a() {} }');

        $plain = new AstParser();
        $ast = $this->parser->parseFileRecovering($file);

        $this->assertEquals($plain->parseFile($file), $ast);
        $this->assertSame([], $this->parser->failures());
        $this->assertSame([], $this->parser->recoveries());

        // Cached exactly as parseFile() caches it: same mtime, so the rewrite is not seen.
        $this->writeWithPinnedMtime($file, '<?php class Other {}');
        $this->assertSame($ast, $this->parser->parseFileRecovering($file));
    }

    public function testParseFileRecoveringTreatsAnEmptyFileAsAParse(): void
    {
        $file = $this->testDir . '/Empty.php';
        file_put_contents($file, '');

        $this->assertSame([], $this->parser->parseFileRecovering($file));
        $this->assertSame([], $this->parser->failures());
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseFileRecoveringRecordsAMissingFileAsUnreadableOnce(): void
    {
        $absent = $this->testDir . '/absent.php';

        $this->assertSame([], $this->parser->parseFileRecovering($absent));
        $this->assertSame([], $this->parser->parseFileRecovering($absent));

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame('File does not exist.', $failures[0]->message);
        $this->assertSame(ParseFailureCause::Unreadable, $failures[0]->cause);
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseFileRecoveringRecordsADirectoryAsUnreadable(): void
    {
        $this->assertSame([], $this->parser->parseFileRecovering($this->testDir));

        $failures = $this->parser->failures();
        $this->assertCount(1, $failures);
        $this->assertSame('Path is not a file.', $failures[0]->message);
        $this->assertSame(ParseFailureCause::Unreadable, $failures[0]->cause);
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseFileRecoveringIgnoresAStaleFailureForAFileThatNowParses(): void
    {
        // The log is run-scoped and keeps the first sighting, so the record from the broken
        // contents outlives the fix. A clean parse must not be annotated as a recovery.
        $file = $this->testDir . '/Fixed.php';
        $this->writeWithPinnedMtime($file, self::MISSING_BRACE);
        $this->parser->parseFile($file);

        $this->writeWithPinnedMtime($file, "<?php\nclass B\n{\n    public function i() { \$this->render(); }\n}\n");
        $this->parser->clearCache();

        $ast = $this->parser->parseFileRecovering($file);

        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'render'));
        $this->assertTrue($this->parser->hasFailure($file));
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseFileRecoveringRecordsBothAgainAfterResetFailures(): void
    {
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);

        $this->parser->parseFileRecovering($file);
        $this->parser->resetFailures();

        $this->assertNotEmpty($this->parser->parseFileRecovering($file));
        $this->assertCount(1, $this->parser->failures());
        $this->assertSame([$file], $this->parser->recoveries());
    }

    public function testParseFileRecoveringHonoursASubclassThatStubsParseFile(): void
    {
        // Consumers stub parseFile() in their own suites. The stub's answer is the answer:
        // nothing it did failed, so there is nothing to recover from.
        $parser = new class () extends AstParser {
            public function parseFile(string $filePath): array
            {
                return [new Stmt\Nop()];
            }
        };

        $file = $this->testDir . '/Unclosed.php';
        file_put_contents($file, self::MISSING_BRACE);

        $this->assertEquals([new Stmt\Nop()], $parser->parseFileRecovering($file));
        $this->assertSame([], $parser->failures());
        $this->assertSame([], $parser->recoveries());
    }

    public function testParseCodeRecoveringRebuildsCodeUnderItsOrigin(): void
    {
        $ast = $this->parser->parseCodeRecovering(self::MISSING_SEMICOLON, '/app/Broken.php');

        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'render'));
        $this->assertSame(['/app/Broken.php'], array_column($this->parser->failures(), 'path'));
        $this->assertSame(['/app/Broken.php'], $this->parser->recoveries());
    }

    public function testParseCodeRecoveringKeysAnOriginLessRecoveryByTheCodeHash(): void
    {
        $this->assertNotEmpty($this->parser->parseCodeRecovering(self::MISSING_SEMICOLON));

        $this->assertNull($this->parser->failures()[0]->path);
        $this->assertSame(['code:' . md5(self::MISSING_SEMICOLON)], $this->parser->recoveries());
    }

    public function testParseCodeRecoveringRecordsExactlyWhatParseCodeRecordsWithATranslatedLine(): void
    {
        $calls = 0;
        $translate = function (int $line) use (&$calls): int {
            $calls++;

            return $line * 100;
        };

        $plain = new AstParser();
        $plain->parseCode(self::MISSING_SEMICOLON, '/resources/views/x.blade.php', fn (int $line) => $line * 100);

        $this->assertNotEmpty($this->parser->parseCodeRecovering(self::MISSING_SEMICOLON, '/resources/views/x.blade.php', $translate));

        $this->assertEquals($plain->failures(), $this->parser->failures());
        $this->assertSame(700, $this->parser->failures()[0]->line);
        $this->assertSame(1, $calls);
    }

    public function testParseCodeRecoveringDoesNotCallTheTranslatorOnASuccessfulParse(): void
    {
        $called = false;

        $ast = $this->parser->parseCodeRecovering("<?php\n\$a = 1;\n", '/resources/views/ok.blade.php', function (int $line) use (&$called) {
            $called = true;

            return $line;
        });

        $this->assertNotEmpty($ast);
        $this->assertFalse($called);
        $this->assertSame([], $this->parser->failures());
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseCodeRecoveringReturnsNothingWhenNothingCanBeRebuilt(): void
    {
        $this->assertSame([], $this->parser->parseCodeRecovering(self::MISSING_BRACE, '/app/Unclosed.php'));

        $this->assertTrue($this->parser->hasFailure('/app/Unclosed.php'));
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseCodeRecoveringDoesNotAnnotateARecoveryThatRebuiltNoStatements(): void
    {
        // Recovery can succeed with nothing in it, as it does for a stray parenthesis.
        // Annotating that would tell a reporter something was salvaged when nothing was.
        $this->assertSame([], $this->parser->parseCodeRecovering('<?php )', '/app/Stray.php'));

        $this->assertTrue($this->parser->hasFailure('/app/Stray.php'));
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseCodeRecoveringIgnoresAStaleFailureUnderItsOrigin(): void
    {
        $this->parser->parseCode(self::MISSING_BRACE, '/app/Fixed.php');

        $this->assertNotEmpty($this->parser->parseCodeRecovering('<?php class B {}', '/app/Fixed.php'));
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testParseCodeRecoveringKeepsOneFailurePerKeyAcrossRepeatedCalls(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->parser->parseCodeRecovering(self::MISSING_SEMICOLON, '/app/Broken.php');
        }

        $this->assertCount(1, $this->parser->failures());
        $this->assertSame(['/app/Broken.php'], $this->parser->recoveries());
    }

    // --- Review round 1: recovery regressions ---

    /**
     * Analysed by PHPStan as well as run. Without @phpstan-impure on the recovering methods,
     * level 9 remembers recoveries() and hasFailure() across the call and reports the inner
     * branches as dead, so a consumer writing exactly this gets errors on correct code.
     */
    public function testStaticAnalysisSeesTheRecoveringMethodsChangeTheLogs(): void
    {
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);
        $reached = [];

        if ($this->parser->recoveries() === []) {
            $this->parser->parseFileRecovering($file);

            if ($this->parser->recoveries() !== []) {
                $reached[] = 'file';
            }
        }

        if (! $this->parser->hasFailure('/app/Code.php')) {
            $this->parser->parseCodeRecovering(self::MISSING_SEMICOLON, '/app/Code.php');

            if ($this->parser->hasFailure('/app/Code.php')) {
                $reached[] = 'code';
            }
        }

        $this->assertSame(['file', 'code'], $reached);
    }

    public function testStaticAnalysisSeesParsingThroughTheContractChangeTheLog(): void
    {
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_BRACE);

        $this->assertTrue(self::parsingRecordsAFailure($this->parser, $file));
        $this->assertTrue(self::parsingCodeRecordsAFailure(new AstParser(), self::MISSING_BRACE));
        $this->assertTrue(self::annotatingRecordsARecovery($this->parser, $file));
    }

    private static function annotatingRecordsARecovery(RecordingParserInterface $parser, string $file): bool
    {
        if ($parser->recoveries() === []) {
            $parser->recordRecovery($file);

            if ($parser->recoveries() !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Typed against the contract, not the class: @phpstan-impure on AstParser alone does not
     * reach a caller holding a RecordingParserInterface.
     */
    private static function parsingRecordsAFailure(RecordingParserInterface $parser, string $file): bool
    {
        if (! $parser->hasFailure($file)) {
            $parser->parseFile($file);

            if ($parser->hasFailure($file)) {
                return true;
            }
        }

        return false;
    }

    private static function parsingCodeRecordsAFailure(RecordingParserInterface $parser, string $code): bool
    {
        if ($parser->failures() === []) {
            $parser->parseCode($code);

            if ($parser->failures() !== []) {
                return true;
            }
        }

        return false;
    }

    public function testARecoveryThatRebuiltOnlyAByteOrderMarkIsNotARecovery(): void
    {
        // The BOM before <?php is inline HTML. Rebuilding it salvages no PHP at all.
        $this->assertSame([], $this->parser->parseCodeRecovering("\xEF\xBB\xBF<?php )", '/app/Bom.php'));

        $this->assertTrue($this->parser->hasFailure('/app/Bom.php'));
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testARecoveryThatRebuiltOnlyInlineHtmlIsNotARecovery(): void
    {
        $file = $this->testDir . '/view.php';
        file_put_contents($file, "<html>\n<?php )");

        $this->assertSame([], $this->parser->parseFileRecovering($file));

        $this->assertTrue($this->parser->hasFailure($file));
        $this->assertSame([], $this->parser->recoveries());
    }

    public function testARecoveryThatRebuiltOnlyAnEmptyStatementIsNotARecovery(): void
    {
        $this->assertSame([], $this->parser->parseCodeRecovering('<?php /* note */ ; )', '/app/Nop.php'));

        $this->assertSame([], $this->parser->recoveries());
    }

    public function testInlineHtmlAlongsideRebuiltPhpIsKept(): void
    {
        $ast = $this->parser->parseCodeRecovering("<html>\n" . self::MISSING_SEMICOLON, '/app/Mixed.php');

        $this->assertInstanceOf(Stmt\InlineHTML::class, $ast[0]);
        $this->assertCount(1, $this->parser->findMethodCalls($ast, 'render'));
        $this->assertSame(['/app/Mixed.php'], $this->parser->recoveries());
    }

    public function testParseFileRecoveringRecoversTheCodeThatFailedNotTheFileOnDisk(): void
    {
        // Consumers substitute fixtures in parseCode() in their own suites. Recovery has to
        // work on the bytes that failed, or it analyses something nobody parsed.
        $parser = new class () extends AstParser {
            public function parseCode(string $code, ?string $origin = null, ?callable $translateLine = null): array
            {
                return parent::parseCode("<?php\n\$fixture = 1\n\$this->fromFixture();\n", $origin, $translateLine);
            }
        };

        $file = $this->testDir . '/Disk.php';
        file_put_contents($file, "<?php\n\$disk = 1\n\$this->fromDisk();\n");

        $ast = $parser->parseFileRecovering($file);

        $this->assertCount(1, $parser->findMethodCalls($ast, 'fromFixture'));
        $this->assertCount(0, $parser->findMethodCalls($ast, 'fromDisk'));
        $this->assertSame([$file], $parser->recoveries());
    }

    public function testParseFileRecoveringReadsTheFileOnce(): void
    {
        // A second read can return different bytes (a file rewritten mid-run, a stream that
        // is not a plain file), and then a clean parse would be recorded as a recovery.
        CountingStreamWrapper::register();
        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);

        $this->assertNotEmpty($this->parser->parseFileRecovering(CountingStreamWrapper::url($file)));

        $this->assertSame([$file => 1], CountingStreamWrapper::$opens);
        $this->assertSame([CountingStreamWrapper::url($file)], $this->parser->recoveries());
    }

    public function testParseFileRecoveringFollowsAPathTheSubclassNormalised(): void
    {
        // The failure is recorded under the spelling parseFile() actually parsed, so the
        // recovery has to be recorded under that same key rather than the caller's spelling.
        $parser = new class () extends AstParser {
            public function parseFile(string $filePath): array
            {
                return parent::parseFile(realpath($filePath) ?: $filePath);
            }
        };

        $file = $this->testDir . '/N.php';
        file_put_contents($file, self::MISSING_SEMICOLON);
        $real = (string) realpath($file);

        $ast = $parser->parseFileRecovering($this->testDir . '/./N.php');

        $this->assertCount(1, $parser->findClasses($ast));
        $this->assertTrue($parser->hasFailure($real));
        $this->assertSame([$real], $parser->recoveries());
    }

    public function testATranslatorThatParsesSomethingElseDoesNotDerailTheOuterRecovery(): void
    {
        // The translator runs inside the outer parse, before its failure is noted, so the
        // outer failure is the one the outer call recovers. A nested recovering call is
        // recovered and recorded on its own.
        $inner = "<?php\n\$inner = 1\n\$this->fromInner();\n";
        $parser = $this->parser;

        $ast = $parser->parseCodeRecovering(
            self::MISSING_SEMICOLON,
            '/app/Outer.php',
            function (int $line) use ($parser, $inner): int {
                $parser->parseCodeRecovering($inner, '/app/Inner.php');
                $parser->parseCode('<?php class Unclosed {', '/app/Unclosed.php');

                return $line;
            }
        );

        $this->assertCount(1, $parser->findMethodCalls($ast, 'render'));
        $this->assertCount(0, $parser->findMethodCalls($ast, 'fromInner'));
        $this->assertSame(['/app/Inner.php', '/app/Outer.php'], $parser->recoveries());
    }

    // --- Review round 2 ---

    /**
     * @return iterable<string, array{string}>
     */
    public static function headerOnlyRecoveries(): iterable
    {
        yield 'declare' => ['<?php declare(strict_types=1); )'];
        yield 'empty declare block' => ['<?php declare(ticks=1) { } )'];
        yield 'namespace' => ['<?php namespace A; )'];
        yield 'braced namespace' => ['<?php namespace A { } )'];
        yield 'import' => ['<?php use A\B; )'];
        yield 'group import' => ['<?php use A\{B, C}; )'];
        yield 'halt compiler' => ['<?php ) __halt_compiler(); junk'];
        yield 'namespace holding only an import' => ['<?php namespace A; use B\C; )'];
    }

    /**
     * @dataProvider headerOnlyRecoveries
     */
    public function testARecoveryThatRebuiltOnlyFileHeadersIsNotARecovery(string $code): void
    {
        // Headers describe how the rest of the file is read; with the rest gone there is
        // nothing to analyse, and recording a recovery would claim otherwise.
        $this->assertSame([], $this->parser->parseCodeRecovering($code, '/app/Header.php'));

        $this->assertTrue($this->parser->hasFailure('/app/Header.php'));
        $this->assertSame([], $this->parser->recoveries());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function codeInsideHeaders(): iterable
    {
        yield 'class in a namespace' => [
            "<?php namespace A; class K { public function a() { \$x = 1\n \$this->r(); } }",
            'r',
        ];
        yield 'statements in a declare block' => ["<?php declare(ticks=1) { \$x = 1\n \$this->r(); }", 'r'];
        yield 'statements after an import' => ["<?php use A\\B;\n\$x = 1\n\$this->r();\n", 'r'];
    }

    /**
     * @dataProvider codeInsideHeaders
     */
    public function testCodeRebuiltInsideAHeaderIsARecovery(string $code, string $method): void
    {
        $ast = $this->parser->parseCodeRecovering($code, '/app/Body.php');

        $this->assertCount(1, $this->parser->findMethodCalls($ast, $method));
        $this->assertSame(['/app/Body.php'], $this->parser->recoveries());
    }

    public function testParseFileRecoveringRecoversNothingFromAnUnclosedMethodBody(): void
    {
        $file = $this->testDir . '/UnclosedBody.php';
        file_put_contents($file, "<?php\nclass B\n{\n    public function i()\n    {\n        \$x = 1;\n}\n");

        $this->assertSame([], $this->parser->parseFileRecovering($file));
        $this->assertTrue($this->parser->hasFailure($file));
        $this->assertSame([], $this->parser->recoveries());
    }

    private function retainedFailure(AstParser $parser): mixed
    {
        return (new \ReflectionProperty(AstParser::class, 'lastFailure'))->getValue($parser);
    }

    public function testAPlainParseDoesNotRetainTheCodeThatFailed(): void
    {
        // Only a recovering call needs the failed bytes. A plain parse keeping them would pin
        // the last broken file's source in memory for the rest of the run.
        $this->parser->parseCode(self::MISSING_SEMICOLON, '/app/Big.php');
        $this->assertNull($this->retainedFailure($this->parser));

        $file = $this->testDir . '/Broken.php';
        file_put_contents($file, self::MISSING_SEMICOLON);
        $this->parser->parseFile($file);
        $this->assertNull($this->retainedFailure($this->parser));
    }

    public function testARecoveringCallLeavesNothingRetained(): void
    {
        $this->parser->parseCodeRecovering(self::MISSING_SEMICOLON, '/app/Broken.php');

        $this->assertNull($this->retainedFailure($this->parser));
    }

    public function testARecoveringCallThatThrowsLeavesNothingRetained(): void
    {
        // A subclass's parseFile() may throw after the parse failed. The failed bytes must not
        // outlive the call, and the next plain parse must not start retaining them either.
        $parser = new class () extends AstParser {
            public function parseFile(string $filePath): array
            {
                parent::parseCode("<?php\n\$a = 1\n\$this->x();\n", $filePath);

                throw new \RuntimeException('stubbed');
            }
        };

        try {
            $parser->parseFileRecovering('/app/Throws.php');
            $this->fail('The subclass exception should propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('stubbed', $e->getMessage());
        }

        $this->assertNull($this->retainedFailure($parser));

        $parser->parseCode(self::MISSING_SEMICOLON, '/app/Later.php');
        $this->assertNull($this->retainedFailure($parser));
    }

    // --- resolveClassName ---

    /**
     * The class names written as `X::class`, `new X` and `X::call()`, in file order.
     *
     * @param  array<\PhpParser\Node>  $ast
     * @return list<\PhpParser\Node\Name>
     */
    private function classReferences(array $ast): array
    {
        $names = (new \PhpParser\NodeFinder())->find($ast, static fn (\PhpParser\Node $node): bool => (
            $node instanceof Expr\ClassConstFetch
            || $node instanceof Expr\New_
            || $node instanceof Expr\StaticCall
        ) && $node->class instanceof \PhpParser\Node\Name);

        return array_values(array_map(static function (\PhpParser\Node $node): \PhpParser\Node\Name {
            \assert(($node instanceof Expr\ClassConstFetch || $node instanceof Expr\New_ || $node instanceof Expr\StaticCall)
                && $node->class instanceof \PhpParser\Node\Name);

            return $node->class;
        }, $names));
    }

    /**
     * @return list<string|null>
     */
    private function resolveEveryReference(string $code): array
    {
        $ast = $this->parser->parseCode($code);

        return array_map(
            fn (\PhpParser\Node\Name $name): ?string => $this->parser->resolveClassName($ast, $name),
            $this->classReferences($ast),
        );
    }

    public function testResolveClassNameAppliesOnlyImportsDeclaredBeforeTheTarget(): void
    {
        $code = <<<'PHP'
<?php
namespace A;

class C { public $x = D::class; }

use B\D;

class E { public $y = D::class; }
PHP;

        $this->assertSame(['A\D', 'B\D'], $this->resolveEveryReference($code));
    }

    public function testResolveClassNameAtAnotherPositionUsesTheImportsInEffectThere(): void
    {
        $code = <<<'PHP'
<?php
namespace A;

class C {}

use B\D;

class E {}
PHP;
        $ast = $this->parser->parseCode($code);
        [$first, $second] = $this->parser->findClasses($ast);
        $name = new \PhpParser\Node\Name('D');

        $this->assertSame('A\D', $this->parser->resolveClassName($ast, $name, $first));
        $this->assertSame('B\D', $this->parser->resolveClassName($ast, $name, $second));
    }

    public function testResolveClassNameAtAUseStatementDoesNotApplyThatStatementsOwnImport(): void
    {
        $ast = $this->parser->parseCode("<?php\nnamespace A;\nuse B\\D;\nclass E {}\n");
        $namespace = $ast[0];
        $this->assertInstanceOf(Stmt\Namespace_::class, $namespace);
        $name = new \PhpParser\Node\Name('D');

        $this->assertSame('A\D', $this->parser->resolveClassName($ast, $name, $namespace->stmts[0]));
        $this->assertSame('B\D', $this->parser->resolveClassName($ast, $name, $namespace->stmts[1]));
    }

    public function testResolveClassNameComparesAliasesCaseInsensitively(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use Foo\Bar;
use Acme\Clock as Timer;

new bar();
BAR\Baz::class;
TIMER::now();
PHP;

        $this->assertSame(['Foo\Bar', 'Foo\Bar\Baz', 'Acme\Clock'], $this->resolveEveryReference($code));
    }

    public function testResolveClassNameKeepsTheFirstOfTwoCollidingImports(): void
    {
        $this->assertSame(
            ['Illuminate\Support\Facades\Route', 'App\Support\Clock'],
            $this->resolveEveryReference(self::COLLIDING_IMPORTS),
        );
    }

    public function testResolveClassNameFollowsGroupUse(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Http;

use App\Models\{User, Post as Article, Billing\Invoice};

new User();
Article::class;
Invoice::find(1);
PHP;

        $this->assertSame(
            ['App\Models\User', 'App\Models\Post', 'App\Models\Billing\Invoice'],
            $this->resolveEveryReference($code),
        );
    }

    public function testResolveClassNameIgnoresFunctionAndConstantImports(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use function Foo\helper;
use const Foo\LIMIT;
use Foo\{function format, const WIDTH, Bar};

new helper();
LIMIT::class;
format::make();
WIDTH::class;
Bar::class;
PHP;

        $this->assertSame(
            ['App\helper', 'App\LIMIT', 'App\format', 'App\WIDTH', 'Foo\Bar'],
            $this->resolveEveryReference($code),
        );
    }

    public function testResolveClassNameStartsAFreshContextForEachUnbracketedNamespace(): void
    {
        $code = <<<'PHP'
<?php
namespace A;

use X\Foo;

Foo::class;

namespace B;

Foo::class;
PHP;

        $this->assertSame(['X\Foo', 'B\Foo'], $this->resolveEveryReference($code));
    }

    public function testResolveClassNameStartsAFreshContextForEachBracketedNamespace(): void
    {
        $code = <<<'PHP'
<?php
namespace A {
    use X\Foo;

    Foo::class;
}

namespace {
    Foo::class;
    \A\Foo::class;
}
PHP;

        $this->assertSame(['X\Foo', 'Foo', 'A\Foo'], $this->resolveEveryReference($code));
    }

    public function testResolveClassNameInAFileWithNoNamespace(): void
    {
        $code = <<<'PHP'
<?php
use X\Foo;

Foo::class;
Bar::class;
Foo\Baz::class;
PHP;

        $this->assertSame(['X\Foo', 'Bar', 'X\Foo\Baz'], $this->resolveEveryReference($code));
    }

    public function testResolveClassNameReturnsAFullyQualifiedNameAsWritten(): void
    {
        $code = <<<'PHP'
<?php
namespace A;

use X\Foo;

\Foo::class;
\Foo\Bar::class;
PHP;

        $this->assertSame(['Foo', 'Foo\Bar'], $this->resolveEveryReference($code));
    }

    public function testResolveClassNameResolvesANamespaceRelativeName(): void
    {
        $this->assertSame(
            ['A\Foo', 'A\Foo\Bar'],
            $this->resolveEveryReference("<?php\nnamespace A;\nuse X\\Foo;\nnamespace\\Foo::class;\nnamespace\\Foo\\Bar::class;\n"),
        );
        $this->assertSame(['Foo'], $this->resolveEveryReference("<?php\nuse X\\Foo;\nnamespace\\Foo::class;\n"));
    }

    public function testResolveClassNameReturnsNullForSpecialClassNames(): void
    {
        $code = <<<'PHP'
<?php
namespace A;

class C extends P
{
    public function f(): void
    {
        self::a();
        Static::b();
        PARENT::c();
        new static();
        Self\Thing::class;
    }
}
PHP;

        $this->assertSame([null, null, null, null, 'A\Self\Thing'], $this->resolveEveryReference($code));
    }

    public function testResolveClassNameReturnsNullWhenTheTargetIsNotInTheAst(): void
    {
        $code = "<?php\nnamespace A;\nuse X\\Foo;\nFoo::class;\n";
        $ast = $this->parser->parseCode($code);
        $elsewhere = $this->classReferences($this->parser->parseCode($code))[0];

        $this->assertNull($this->parser->resolveClassName($ast, $elsewhere));
        $this->assertNull($this->parser->resolveClassName($ast, new \PhpParser\Node\Name\FullyQualified('Foo')));
        $this->assertNull($this->parser->resolveClassName(
            $ast,
            $this->classReferences($ast)[0],
            new \PhpParser\Node\Name('Foo'),
        ));
        $this->assertNull($this->parser->resolveClassName([], new \PhpParser\Node\Name('Foo')));
    }

    public function testResolveClassNameFindsTargetsNestedInsideDeclarations(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use Foo\Bar;

function make() {
    return fn () => Bar::class;
}

if (true) {
    class Conditional { public function f() { return new Bar(); } }
}

$anonymous = new class {
    public function f() { return Bar::make(); }
};

class Outer {
    public function f() {
        return function () { return new class { public $c = Bar::class; }; };
    }
}
PHP;

        $this->assertSame(
            ['Foo\Bar', 'Foo\Bar', 'Foo\Bar', 'Foo\Bar'],
            $this->resolveEveryReference($code),
        );
    }

    public function testResolveClassNameResolvesNamesInDeclarationsAsWritten(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Http;

use Foo\Bar;
use Bar\Baz;
use App\{Support\Clock, Models\Post as P};
use function Bar\helper;
PHP;
        $ast = $this->parser->parseCode($code);
        $namespace = $ast[0];
        $this->assertInstanceOf(Stmt\Namespace_::class, $namespace);
        $this->assertNotNull($namespace->name);
        [$bar, $baz, $group, $function] = $namespace->stmts;
        $this->assertInstanceOf(Stmt\Use_::class, $bar);
        $this->assertInstanceOf(Stmt\Use_::class, $baz);
        $this->assertInstanceOf(Stmt\GroupUse::class, $group);
        $this->assertInstanceOf(Stmt\Use_::class, $function);

        $this->assertSame('App\Http', $this->parser->resolveClassName($ast, $namespace->name));
        $this->assertSame('Foo\Bar', $this->parser->resolveClassName($ast, $bar->uses[0]->name));
        // Not Foo\Bar\Baz, which resolving it against the import above would give.
        $this->assertSame('Bar\Baz', $this->parser->resolveClassName($ast, $baz->uses[0]->name));
        $this->assertSame('App', $this->parser->resolveClassName($ast, $group->prefix));
        $this->assertSame('App\Support\Clock', $this->parser->resolveClassName($ast, $group->uses[0]->name));
        $this->assertSame('App\Models\Post', $this->parser->resolveClassName($ast, $group->uses[1]->name));
        $this->assertSame('Bar\helper', $this->parser->resolveClassName($ast, $function->uses[0]->name));
    }

    public function testResolveClassNameResolvesABracketedNamespaceNameAsWritten(): void
    {
        $ast = $this->parser->parseCode("<?php\nnamespace A\\B { use X\\Y; }\nnamespace C { }\n");
        $second = $ast[1];
        $this->assertInstanceOf(Stmt\Namespace_::class, $second);
        $this->assertNotNull($second->name);

        $this->assertSame('C', $this->parser->resolveClassName($ast, $second->name));
        $this->assertSame('C\Y', $this->parser->resolveClassName($ast, new \PhpParser\Node\Name('Y'), $second));
    }

    public function testResolveClassNameWritesNothingIntoTheCachedAst(): void
    {
        $file = $this->testDir . '/Resolve.php';
        file_put_contents($file, <<<'PHP'
<?php
namespace App;

use Foo\Bar;
use Foo\{Baz, Qux as Q};

class C extends Bar implements Q
{
    public function f(): Baz
    {
        return new Baz(Bar::make(), namespace\Local::class, \Global\Thing::class, self::class);
    }
}
PHP);

        $ast = $this->parser->parseFile($file);
        $before = serialize($ast);
        $names = $this->parser->findNodes($ast, \PhpParser\Node\Name::class);
        $this->assertNotEmpty($names);

        foreach ($names as $name) {
            $this->assertInstanceOf(\PhpParser\Node\Name::class, $name);
            $this->parser->resolveClassName($ast, $name);
        }

        $this->assertSame($before, serialize($ast));
        $this->assertSame($before, serialize($this->parser->parseFile($file)));
    }

    /**
     * A file outside open_basedir is recorded as an unreadable failure and parses to [],
     * instead of letting the refusal reach the host's error handler (#121). The reason
     * says it is not readable, not that it does not exist: it may well exist, and the
     * refusal is all that is known. A missing file inside open_basedir still says it does
     * not exist, and a readable one still parses.
     */
    public function test_a_file_outside_open_basedir_is_an_unreadable_failure(): void
    {
        $root = $this->makeOpenBasedirFixture([
            'in/readable.php' => "<?php\n\$in = 1;\n",
            'out/refused.php' => "<?php\n\$out = 1;\n",
            'out/config.php' => "<?php\n\nreturn ['key' => 'value'];\n",
        ]);

        try {
            $in = var_export($root . '/in/readable.php', true);
            $out = var_export($root . '/out/refused.php', true);
            $outConfig = var_export($root . '/out/config.php', true);
            $missing = var_export($root . '/in/missing.php', true);
            $parser = '\\' . AstParser::class;
            $configParser = '\\' . ConfigFileParser::class;
            // Each case parses with a fresh parser and answers the node count with the
            // reason and cause of every failure it recorded.
            $parse = static fn (string $call): string => "(static function () { \$p = new {$parser}(); "
                . "\$n = count({$call}); return [\$n, array_map(static fn (\$f): array => [\$f->message, \$f->cause->value], \$p->failures())]; })()";

            $cases = [
                'parseFile' => $parse("\$p->parseFile({$out})"),
                'parseFileRecovering' => $parse("\$p->parseFileRecovering({$out})"),
                'parseArray' => $parse("(new {$configParser}(\$p))->parseArray({$outConfig})"),
                'missing-parseFile' => $parse("\$p->parseFile({$missing})"),
                'readable-parseFile' => $parse("\$p->parseFile({$in})"),
            ];
            $expected = [
                'parseFile' => '[0,[["File is not readable.","unreadable"]]]',
                'parseFileRecovering' => '[0,[["File is not readable.","unreadable"]]]',
                'parseArray' => '[0,[["File is not readable.","unreadable"]]]',
                'missing-parseFile' => '[0,[["File does not exist.","unreadable"]]]',
                'readable-parseFile' => '[1,[]]',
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

    /**
     * Only an open_basedir refusal makes a missing path "not readable". A path inside
     * open_basedir too long to stat warns too ("File name is longer than the maximum allowed
     * path length"), and is still reported as not existing, as it is without open_basedir.
     * The length is past both macOS's 1024 and Linux's 4096.
     */
    public function test_a_missing_path_too_long_to_stat_still_does_not_exist(): void
    {
        $root = $this->makeOpenBasedirFixture(['in/readable.php' => "<?php\n"]);

        try {
            $long = var_export($root . '/in/' . str_repeat('a/', 2100) . 'x.php', true);
            $cases = [
                'long' => '(static function () { $p = new \\' . AstParser::class . '(); $p->parseFile(' . $long . '); '
                    . 'return array_map(static fn ($f): string => $f->message, $p->failures()); })()',
            ];
            $expected = ['long' => '["File does not exist."]', '(printed)' => ''];
            $answers = [];

            foreach (['laravel', 'strict', 'none'] as $handler) {
                $answers[$handler] = $this->evaluateUnderOpenBasedir($cases, $handler, [$root . '/in']);
            }

            $this->assertSame(['laravel' => $expected, 'strict' => $expected, 'none' => $expected], $answers);
        } finally {
            $this->removeOpenBasedirFixture($root);
        }
    }

    /**
     * A file that passes the guard but is refused at the read - swapped for a link out of
     * open_basedir in between - is recorded as an unreadable failure, with the reason the
     * guard would have given, instead of an exception from a host handler that throws on
     * every warning (#121). Staged with RefusingStreamWrapper, as nothing can pause
     * parseFile() between its guard and its read.
     */
    public function test_a_file_refused_at_the_read_after_the_guard_is_an_unreadable_failure(): void
    {
        $file = $this->testDir . '/swapped.php';
        file_put_contents($file, "<?php\n\$swapped = 1;\n");
        $url = RefusingStreamWrapper::url($file);
        $parser = new AstParser();

        $ast = $this->underStrictHandlerWithRefusedReads(static fn (): array => $parser->parseFile($url));

        $this->assertSame([], $ast);
        $this->assertSame(
            [[$url, 'File is not readable.', ParseFailureCause::Unreadable]],
            array_map(static fn ($f): array => [$f->path, $f->message, $f->cause], $parser->failures())
        );
    }
}
