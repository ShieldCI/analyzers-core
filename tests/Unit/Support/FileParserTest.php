<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\FileParser;
use ShieldCI\AnalyzersCore\Support\LineEnds;
use ShieldCI\AnalyzersCore\Tests\Support\EvaluatesUnderOpenBasedir;
use ShieldCI\AnalyzersCore\Tests\Support\RefusesReadsUnderStrictHandler;
use ShieldCI\AnalyzersCore\Tests\Support\RefusingStreamWrapper;

class FileParserTest extends TestCase
{
    use EvaluatesUnderOpenBasedir;
    use RefusesReadsUnderStrictHandler;

    private string $testDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDir = sys_get_temp_dir() . '/shield-ci-fileparser-test-' . uniqid();
        mkdir($this->testDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->testDir)) {
            $files = array_diff(scandir($this->testDir) ?: [], ['.', '..']);
            foreach ($files as $file) {
                unlink($this->testDir . '/' . $file);
            }
            rmdir($this->testDir);
        }
    }

    /**
     * getCodeSnippet() answers null for a path with a NUL byte, as for any path it cannot
     * read, instead of the ValueError LineIndexedFile::open() once threw for it (#259).
     */
    public function testGetCodeSnippetReturnsNullForAPathContainingANulByte(): void
    {
        $file = $this->testDir . '/a.php';
        file_put_contents($file, "<?php");

        $this->assertNull(FileParser::getCodeSnippet($this->testDir . "/a\0b", 1));
        $this->assertSame("<?php\n", FileParser::getCodeSnippet($file, 1));
    }

    public function testExtractNamespaceReturnsNamespace(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nnamespace App\\Services;\n\nclass MyClass {}");

        $namespace = FileParser::extractNamespace($file);

        $this->assertEquals('App\\Services', $namespace);
    }

    public function testExtractNamespaceReturnsNullWhenNoNamespace(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nclass MyClass {}");

        $namespace = FileParser::extractNamespace($file);

        $this->assertNull($namespace);
    }

    public function testExtractNamespaceReturnsNullForNonExistentFile(): void
    {
        $namespace = FileParser::extractNamespace('/non/existent/file.php');

        $this->assertNull($namespace);
    }

    public function testExtractClassNameReturnsClassName(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nclass MyClass {}");

        $className = FileParser::extractClassName($file);

        $this->assertEquals('MyClass', $className);
    }

    public function testExtractClassNameReturnsNullWhenNoClass(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\n\$x = 42;");

        $className = FileParser::extractClassName($file);

        $this->assertNull($className);
    }

    public function testExtractClassNameReturnsNullForNonExistentFile(): void
    {
        $className = FileParser::extractClassName('/non/existent/file.php');

        $this->assertNull($className);
    }

    public function testExtractFullyQualifiedClassNameWithNamespace(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nnamespace App\\Models;\n\nclass User {}");

        $fqcn = FileParser::extractFullyQualifiedClassName($file);

        $this->assertEquals('App\\Models\\User', $fqcn);
    }

    public function testExtractFullyQualifiedClassNameWithoutNamespace(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nclass User {}");

        $fqcn = FileParser::extractFullyQualifiedClassName($file);

        $this->assertEquals('User', $fqcn);
    }

    public function testExtractFullyQualifiedClassNameReturnsNullWhenNoClass(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nnamespace App;\n\n\$x = 42;");

        $fqcn = FileParser::extractFullyQualifiedClassName($file);

        $this->assertNull($fqcn);
    }

    public function testExtractUseStatementsReturnsAllUseStatements(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nuse App\\Models\\User;\nuse Illuminate\\Support\\Collection;\n\nclass Test {}");

        $uses = FileParser::extractUseStatements($file);

        $this->assertCount(2, $uses);
        $this->assertContains('App\\Models\\User', $uses);
        $this->assertContains('Illuminate\\Support\\Collection', $uses);
    }

    public function testExtractUseStatementsReturnsEmptyArrayWhenNoUses(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nclass Test {}");

        $uses = FileParser::extractUseStatements($file);

        $this->assertIsArray($uses);
        $this->assertEmpty($uses);
    }

    public function testExtractUseStatementsReturnsEmptyArrayForNonExistentFile(): void
    {
        $uses = FileParser::extractUseStatements('/non/existent/file.php');

        $this->assertIsArray($uses);
        $this->assertEmpty($uses);
    }

    // --- extractNamespace / extractClassName / extractUseStatements read declarations, not text ---
    //
    // Each extractor used to run a regex over the raw file, so a word after "class", "namespace"
    // or "use" in a comment, a string or a closure was taken for a declaration.

    public function testExtractClassNameIgnoresWordsInDocblock(): void
    {
        $file = $this->writeFixture("<?php\n\nnamespace App;\n\n/**\n * This class handles payments.\n */\nfinal class PaymentService {}\n");

        $this->assertSame('PaymentService', FileParser::extractClassName($file));
        $this->assertSame('App\\PaymentService', FileParser::extractFullyQualifiedClassName($file));
    }

    public function testExtractNamespaceIgnoresLineComment(): void
    {
        $file = $this->writeFixture("<?php\n\n// The namespace Legacy; was dropped\nnamespace App\\Models;\n\nclass User {}\n");

        $this->assertSame('App\\Models', FileParser::extractNamespace($file));
    }

    public function testExtractUseStatementsIgnoresCommentsAndClosureUse(): void
    {
        $file = $this->writeFixture("<?php\n\nuse App\\Models\\User;\n\n// We use caching; it is fast\n\$f = function () use (\$x) { return 1; };\n\$g = fn (\$y) => \$y;\n");

        $this->assertSame(['App\\Models\\User'], FileParser::extractUseStatements($file));
    }

    public function testExtractorsIgnoreDeclarationsInDocblock(): void
    {
        $file = $this->writeFixture("<?php\n\n/**\n * Lives in namespace Wrong; and you should use Nothing; here.\n */\nnamespace App;\n\nuse App\\Real;\n\nclass Thing {}\n");

        $this->assertSame('App', FileParser::extractNamespace($file));
        $this->assertSame(['App\\Real'], FileParser::extractUseStatements($file));
        $this->assertSame('Thing', FileParser::extractClassName($file));
    }

    public function testExtractorsIgnoreHashComment(): void
    {
        $file = $this->writeFixture("<?php\n\n# use Legacy\\Thing; namespace Old; class Gone\nnamespace App;\n\nclass Real {}\n");

        $this->assertSame('App', FileParser::extractNamespace($file));
        $this->assertSame([], FileParser::extractUseStatements($file));
        $this->assertSame('Real', FileParser::extractClassName($file));
    }

    public function testExtractorsIgnoreStringAndHeredocContents(): void
    {
        $file = $this->writeFixture("<?php\n\n\$a = 'class Foo';\n\$b = \"use Bar;\";\n\$c = <<<TXT\nnamespace Heredoc;\nuse Heredoc\\Thing;\nclass Heredoc {}\nTXT;\n\nclass Real {}\n");

        $this->assertNull(FileParser::extractNamespace($file));
        $this->assertSame([], FileParser::extractUseStatements($file));
        $this->assertSame('Real', FileParser::extractClassName($file));
    }

    public function testExtractClassNameIgnoresClassConstant(): void
    {
        $file = $this->writeFixture("<?php\n\nnamespace App;\n\n\$ok = \$name === Foo::class and \$strict;\n\nclass Real {}\n");

        $this->assertSame('Real', FileParser::extractClassName($file));
    }

    public function testExtractClassNameIgnoresAnonymousClass(): void
    {
        $file = $this->writeFixture("<?php\n\n\$x = new class extends Base {};\n\nclass Real {}\n");

        $this->assertSame('Real', FileParser::extractClassName($file));
    }

    public function testExtractClassNameReturnsNullForOnlyAnonymousClassAndClassConstant(): void
    {
        $file = $this->writeFixture("<?php\n\n\$x = new class {};\n\$y = Foo::class;\n");

        $this->assertNull(FileParser::extractClassName($file));
    }

    public function testExtractorsReadBracedNamespace(): void
    {
        $file = $this->writeFixture("<?php\n\nnamespace App\\Http {\n    use Foo\\Bar;\n\n    class Kernel {}\n}\n");

        $this->assertSame('App\\Http', FileParser::extractNamespace($file));
        $this->assertSame(['Foo\\Bar'], FileParser::extractUseStatements($file));
        $this->assertSame('App\\Http\\Kernel', FileParser::extractFullyQualifiedClassName($file));
    }

    public function testExtractNamespaceSkipsGlobalBracedNamespace(): void
    {
        $file = $this->writeFixture("<?php\n\nnamespace {\n    class Kernel {}\n}\n");

        $this->assertNull(FileParser::extractNamespace($file));
        $this->assertSame('Kernel', FileParser::extractClassName($file));
    }

    // Controls: genuine declarations come back exactly as the old regexes returned them.

    public function testExtractNamespaceIgnoresRelativeNameInFileWithoutNamespace(): void
    {
        $file = $this->writeFixture("<?php\n\nnamespace\\helper();\n\nclass Real {}\n");

        $this->assertNull(FileParser::extractNamespace($file));
    }

    public function testExtractUseStatementsKeepsAliasesFunctionsAndConstants(): void
    {
        $file = $this->writeFixture("<?php\n\nnamespace App;\n\nuse Foo\\Bar\\Baz as ShortName;\nuse function Illuminate\\Support\\tap;\nuse const App\\VERSION;\n\nclass Real {}\n");

        $this->assertSame(
            ['Foo\\Bar\\Baz as ShortName', 'function Illuminate\\Support\\tap', 'const App\\VERSION'],
            FileParser::extractUseStatements($file)
        );
    }

    public function testExtractUseStatementsKeepsGroupUseBodyVerbatim(): void
    {
        $file = $this->writeFixture("<?php\n\nuse App\\{Models\\User, Models\\Post as P};\nuse App\\{\n    Http\\Kernel,\n    Console\\Kernel as ConsoleKernel,\n};\n");

        $this->assertSame(
            ['App\\{Models\\User, Models\\Post as P}', "App\\{\n    Http\\Kernel,\n    Console\\Kernel as ConsoleKernel,\n}"],
            FileParser::extractUseStatements($file)
        );
    }

    public function testExtractUseStatementsKeepsTraitUseInsideClass(): void
    {
        $file = $this->writeFixture("<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\n\nabstract class User\n{\n    use HasFactory, Notifiable;\n}\n");

        $this->assertSame(
            ['Illuminate\\Database\\Eloquent\\Factories\\HasFactory', 'HasFactory, Notifiable'],
            FileParser::extractUseStatements($file)
        );
        $this->assertSame('User', FileParser::extractClassName($file));
    }

    public function testExtractUseStatementsReadsStatementOnOpenTagLine(): void
    {
        $file = $this->writeFixture("<?php use Foo\\Bar;\n\nclass Real {}\n");

        $this->assertSame(['Foo\\Bar'], FileParser::extractUseStatements($file));
    }

    public function testExtractUseStatementsDropsCommentsInsideStatement(): void
    {
        $file = $this->writeFixture("<?php\n\nuse Foo\\Bar /* legacy; keep */;\nuse App\\{\n    User, // primary\n    Post,\n};\n");

        $this->assertSame(
            ['Foo\\Bar', "App\\{\n    User,  \n    Post,\n}"],
            FileParser::extractUseStatements($file)
        );
    }

    public function testExtractUseStatementsIgnoresUnterminatedStatement(): void
    {
        $file = $this->writeFixture("<?php\n\nuse Foo\\Bar");

        $this->assertSame([], FileParser::extractUseStatements($file));
    }

    // Only a `use` that starts a statement is an import or trait use. Keywords are
    // case-insensitive and also lex as T_USE when used as a name.

    public function testExtractUseStatementsIgnoresUppercaseClassConstantNamedUse(): void
    {
        $this->assertSame([], FileParser::extractUseStatements($this->writeFixture("<?php\nclass K { const USE = 'x'; }\n")));
    }

    public function testExtractUseStatementsIgnoresLowercaseClassConstantNamedUse(): void
    {
        $this->assertSame([], FileParser::extractUseStatements($this->writeFixture("<?php\nclass K { const use = 'x'; }\n")));
    }

    public function testExtractUseStatementsIgnoresStaticFetchOfConstantNamedUse(): void
    {
        $this->assertSame(['Foo\\Bar'], FileParser::extractUseStatements($this->writeFixture("<?php\nuse Foo\\Bar;\n\$a = [K::USE, K::OTHER];\n")));
    }

    public function testExtractUseStatementsIgnoresNamedArgumentUse(): void
    {
        $this->assertSame(['Foo\\Bar'], FileParser::extractUseStatements($this->writeFixture("<?php\nuse Foo\\Bar;\n\$r = foo(use: true);\n")));
    }

    public function testExtractUseStatementsIgnoresEnumCaseNamedUse(): void
    {
        $this->assertSame([], FileParser::extractUseStatements($this->writeFixture("<?php\nenum E { case USE; case OTHER; }\n")));
    }

    public function testExtractUseStatementsReadsStatementAfterInlineHtml(): void
    {
        $this->assertSame(['Foo\\Bar'], FileParser::extractUseStatements($this->writeFixture("<?php\n?>\n<p>x</p>\n<?php use Foo\\Bar;\n")));
    }

    public function testExtractUseStatementsIgnoresUseAsLastToken(): void
    {
        $this->assertSame([], FileParser::extractUseStatements($this->writeFixture("<?php\nclass X {}\nuse")));
    }

    public function testExtractUseStatementsReplacesCommentWithSpace(): void
    {
        $this->assertSame(['Foo\\Bar as Baz'], FileParser::extractUseStatements($this->writeFixture("<?php\nuse Foo\\Bar/**/as Baz;\n")));
    }

    public function testExtractUseStatementsStopsAtTraitConflictBlock(): void
    {
        $this->assertSame(['A, B'], FileParser::extractUseStatements($this->writeFixture("<?php\nclass X { use A, B { A::foo insteadof B; B::foo as bar; } }\n")));
    }

    public function testExtractUseStatementsStopsAtEmptyTraitBlock(): void
    {
        $this->assertSame(['A'], FileParser::extractUseStatements($this->writeFixture("<?php\nclass X { use A {} public function y() { return 1; } }\n")));
    }

    public function testExtractUseStatementsKeepsGroupUseAfterFullyQualifiedPrefix(): void
    {
        $this->assertSame(['\\App\\ {C, D}'], FileParser::extractUseStatements($this->writeFixture("<?php\nuse \\App\\ {C, D};\n")));
    }

    // A namespace segment may be a reserved word, which lexes as that keyword's token.

    public function testExtractNamespaceReadsKeywordNamespaces(): void
    {
        foreach (['Match', 'Fn', 'Readonly', 'List', 'Class', 'Function', 'Use'] as $name) {
            $file = $this->writeFixture("<?php\nnamespace {$name};\nclass X {}\n");

            $this->assertSame($name, FileParser::extractNamespace($file), $name);
            $this->assertSame("{$name}\\X", FileParser::extractFullyQualifiedClassName($file), $name);
        }
    }

    public function testExtractNamespaceReadsBracedKeywordNamespace(): void
    {
        $this->assertSame('Match', FileParser::extractNamespace($this->writeFixture("<?php\nnamespace Match {\n    class X {}\n}\n")));
    }

    public function testExtractUseStatementsIgnoresNamespaceNamedUse(): void
    {
        $this->assertSame(['Foo\\Bar'], FileParser::extractUseStatements($this->writeFixture("<?php\nnamespace Use;\nuse Foo\\Bar;\n")));
    }

    public function testExtractorsSkipFilesThatNeverMentionTheKeyword(): void
    {
        $file = $this->writeFixture("<?php\n\$x = 42;\n");

        $this->assertNull(FileParser::extractNamespace($file));
        $this->assertNull(FileParser::extractClassName($file));
        $this->assertNull(FileParser::extractFullyQualifiedClassName($file));
        $this->assertSame([], FileParser::extractUseStatements($file));
    }

    // A close tag ends a statement, like `;`.

    public function testExtractUseStatementsEndsStatementAtCloseTag(): void
    {
        $file = $this->writeFixture("<?php use Foo\\Bar ?>\n<p>hi</p>\n<?php use Baz\\Qux; ?>\n");

        $this->assertSame(['Foo\\Bar', 'Baz\\Qux'], FileParser::extractUseStatements($file));
    }

    public function testExtractUseStatementsReadsManyCloseTagTerminatedStatements(): void
    {
        $file = $this->writeFixture(str_repeat("<?php use A\\B ?>x", 2000) . "<?php ;\n");

        $this->assertSame(array_fill(0, 2000, 'A\\B'), FileParser::extractUseStatements($file));
    }

    /**
     * The walk resumes after each statement it consumed instead of rescanning from the next
     * `use`, which kept it linear: on this invalid file a rescan would yield 3000 entries
     * (and take seconds), one per `use`, each running to the final `;`.
     */
    public function testExtractUseStatementsDoesNotRescanConsumedTokens(): void
    {
        $file = $this->writeFixture("<?php\n" . str_repeat("use A\\B }\n", 3000) . ";\n");

        $uses = FileParser::extractUseStatements($file);

        $this->assertCount(1, $uses);
        $this->assertStringStartsWith("A\\B }\nuse A\\B }", $uses[0]);
    }

    public function testExtractNamespaceEndsAtCloseTag(): void
    {
        $file = $this->writeFixture("<?php namespace App ?>\n<?php class X {}\n");

        $this->assertSame('App', FileParser::extractNamespace($file));
        $this->assertSame('App\\X', FileParser::extractFullyQualifiedClassName($file));
    }

    // The class is qualified by the namespace that encloses it, not the file's first one.

    public function testExtractFullyQualifiedClassNameUsesGlobalBlockEnclosingClass(): void
    {
        $file = $this->writeFixture("<?php\nnamespace {\n    class G {}\n}\nnamespace App {\n    class X {}\n}\n");

        $this->assertSame('G', FileParser::extractFullyQualifiedClassName($file));
        $this->assertSame('App', FileParser::extractNamespace($file));
    }

    public function testExtractFullyQualifiedClassNameUsesNamespaceEnclosingClass(): void
    {
        $file = $this->writeFixture("<?php\nnamespace A;\ninterface I {}\nnamespace B;\nclass C {}\n");

        $this->assertSame('B\\C', FileParser::extractFullyQualifiedClassName($file));
        $this->assertSame('A', FileParser::extractNamespace($file));
    }

    // `namespace` also lexes as T_NAMESPACE when used as a name; only a declaration counts.

    public function testExtractFullyQualifiedClassNameSkipsNamespaceUsedAsName(): void
    {
        foreach ([
            "<?php\nnamespace App;\n\ninterface HasNs\n{\n    const NAMESPACE = 'x';\n}\n\nclass Foo implements HasNs {}\n",
            "<?php\nnamespace App;\n\nfunction prefix(): string { return Config::NAMESPACE; }\n\nclass Foo {}\n",
            "<?php\nnamespace App;\n\ntrait T { public function namespace(): string { return ''; } }\n\nclass Foo { use T; }\n",
            "<?php\nnamespace App;\n\nfoo(namespace: 1);\n\nclass Foo {}\n",
        ] as $code) {
            $this->assertSame('App\\Foo', FileParser::extractFullyQualifiedClassName($this->writeFixture($code)), $code);
        }
    }

    // --- A label is a statement boundary (`foo: use A\B;`) ---

    public function testExtractUseStatementsReadsImportAfterLabel(): void
    {
        $this->assertSame(['A\\B'], FileParser::extractUseStatements($this->writeFixture("<?php\nfoo:\nuse A\\B;\n")));
    }

    public function testExtractUseStatementsReadsImportAfterChainedLabels(): void
    {
        $this->assertSame(['A\\B'], FileParser::extractUseStatements($this->writeFixture("<?php\na: /* x */ b:\nuse A\\B;\n")));
    }

    /**
     * Only a colon ending a label is a boundary: one after a named argument, a ternary's
     * middle operand or a `case` value is not, since that word does not itself start a
     * statement; nor is a return type's or an alternative-syntax colon, which follows `)`.
     * These inputs are invalid PHP; they pin the rule, not real code.
     */
    public function testExtractUseStatementsIgnoresColonThatDoesNotEndLabel(): void
    {
        foreach ([
            "<?php\nfoo(bar: use A\\B);\n",
            "<?php\n\$x = \$a ? B : use A\\B;\n",
            "<?php\nswitch (\$x) { case B: use A\\B; }\n",
            "<?php\nfunction f(): use A\\B;\n",
            "<?php\nif (\$x): use A\\B; endif;\n",
        ] as $code) {
            $this->assertSame([], FileParser::extractUseStatementsFromSource($code), $code);
        }
    }

    // --- A trait conflict block is skipped whole ---

    public function testExtractUseStatementsSkipsTraitConflictBlockWithMethodNamedUse(): void
    {
        $this->assertSame(['T'], FileParser::extractUseStatements($this->writeFixture("<?php\nclass X { use T { use as protected foo; } }\n")));
    }

    public function testExtractUseStatementsResumesAfterTraitConflictBlock(): void
    {
        $this->assertSame(
            ['T', 'U'],
            FileParser::extractUseStatementsFromSource("<?php\nclass X { use T { T::use as protected foo; use as bar; } use U; }\n")
        );
    }

    /**
     * Regression (review of #152): an import missing its `;` runs into the class header. At
     * namespace level that `{` is no conflict block, so the class body is still read.
     */
    public function testExtractUseStatementsReadsClassBodyAfterImportMissingSemicolon(): void
    {
        $code = "<?php\nnamespace App;\nuse Foo\\Bar\nclass X { use HasFactory; }\n";

        $this->assertSame(["Foo\\Bar\nclass X", 'HasFactory'], FileParser::extractUseStatements($this->writeFixture($code)));
        $this->assertSame(["Foo\\Bar\nclass X", 'HasFactory'], FileParser::extractUseStatementsFromSource($code));
        // The swallowed header is no import, and the trait use is not one either.
        $this->assertSame([], FileParser::extractImportsFromSource($code));
    }

    public function testExtractUseStatementsSkipsConflictBlockInBracedNamespace(): void
    {
        $this->assertSame(
            ['A\\B', 'T', 'C\\D'],
            FileParser::extractUseStatementsFromSource("<?php\nnamespace N {\n    use A\\B;\n    class X { use T { use as protected foo; } }\n    use C\\D;\n}\n")
        );
    }

    /**
     * Regressions (review of #152): a `{` that is no conflict block, or a conflict block that
     * never closes, must not hide the statements after it. Each expected value is master's.
     */
    public function testExtractUseStatementsReadsPastUnclosedConflictBlock(): void
    {
        $code = "<?php\nclass V {\n    use CodeGenerator;\n    use TestGenerator {\n        handle as protected handleFromTrait;\n\n    use UsesGeneratorOverrides;\n\n    protected function configure(): void\n    {\n        parent::configure();\n    }\n}\n";

        $this->assertSame(['CodeGenerator', 'TestGenerator', 'UsesGeneratorOverrides'], FileParser::extractUseStatementsFromSource($code));
    }

    public function testExtractUseStatementsReadsPastTraitUseMissingSemicolon(): void
    {
        $code = "<?php\nclass X {\n use A\n public function f() { return new class { use B; }; }\n}\n";

        $this->assertSame(["A\n public function f()", 'B'], FileParser::extractUseStatementsFromSource($code));
    }

    public function testExtractUseStatementsReadsPastConflictBlockRunningIntoMethods(): void
    {
        $code = "<?php\nclass X {\n use A { a as b;\n public function f() { return new class { use B; }; }\n}\n";

        $this->assertSame(['A', 'B'], FileParser::extractUseStatementsFromSource($code));
    }

    public function testExtractUseStatementsStopsAtUnclosedTraitConflictBlock(): void
    {
        $this->assertSame(['T'], FileParser::extractUseStatementsFromSource("<?php\nclass X { use T { use as foo;\n"));
    }

    // --- Source-string variants ---

    public function testFromSourceVariantsReadTaggedSource(): void
    {
        $code = "<?php\nnamespace App\\Models;\n\nuse Foo\\Bar;\n\nfinal class User { use HasFactory; }\n";

        $this->assertSame('App\\Models', FileParser::extractNamespaceFromSource($code));
        $this->assertSame('User', FileParser::extractClassNameFromSource($code));
        $this->assertSame('App\\Models\\User', FileParser::extractFullyQualifiedClassNameFromSource($code));
        $this->assertSame(['Foo\\Bar', 'HasFactory'], FileParser::extractUseStatementsFromSource($code));
        $this->assertSame(['Bar' => 'Foo\\Bar'], FileParser::extractImportsFromSource($code));
        $this->assertSame([['name' => 'App\\Models\\User', 'kind' => 'class']], FileParser::extractClassLikesFromSource($code));
    }

    public function testFromSourceVariantsReadTaglessFragment(): void
    {
        $code = "namespace App;\nuse Foo\\Bar;\nclass X { use T; }\n";

        $this->assertSame('App', FileParser::extractNamespaceFromSource($code));
        $this->assertSame('X', FileParser::extractClassNameFromSource($code));
        $this->assertSame('App\\X', FileParser::extractFullyQualifiedClassNameFromSource($code));
        $this->assertSame(['Foo\\Bar', 'T'], FileParser::extractUseStatementsFromSource($code));
        $this->assertSame(['Bar' => 'Foo\\Bar'], FileParser::extractImportsFromSource($code));
        $this->assertSame([['name' => 'App\\X', 'kind' => 'class']], FileParser::extractClassLikesFromSource($code));
    }

    /**
     * stripAllComments() decides by `<?php` appearing anywhere, so this fragment would be read
     * as inline HTML. The extractors look for a real open-tag token instead.
     */
    public function testFromSourceReadsTaglessFragmentMentioningOpenTagInString(): void
    {
        $code = "\$tag = '<?php';\nclass X {}\n";

        $this->assertSame('X', FileParser::extractClassNameFromSource($code));
        $this->assertSame([['name' => 'X', 'kind' => 'class']], FileParser::extractClassLikesFromSource($code));
    }

    public function testFromSourceReadsTemplateWithOpenTagAsIs(): void
    {
        $code = "<p>class Html</p>\n<?php class X {} ?>\n<p>use Nope;</p>\n";

        $this->assertSame('X', FileParser::extractClassNameFromSource($code));
        $this->assertSame([], FileParser::extractUseStatementsFromSource($code));
    }

    public function testFromSourceVariantsReturnNothingWithoutKeyword(): void
    {
        $this->assertNull(FileParser::extractNamespaceFromSource('$a = 1;'));
        $this->assertNull(FileParser::extractClassNameFromSource('$a = 1;'));
        $this->assertNull(FileParser::extractFullyQualifiedClassNameFromSource('$a = 1;'));
        $this->assertSame([], FileParser::extractUseStatementsFromSource('$a = 1;'));
        $this->assertSame([], FileParser::extractImportsFromSource('$a = 1;'));
        $this->assertSame([], FileParser::extractClassLikesFromSource('$a = 1;'));
        $this->assertSame([], FileParser::extractClassLikesFromSource(''));
    }

    /**
     * The file-path extractors tokenize the file as it is: a file with no open tag is all
     * inline HTML and declares nothing, exactly as before the source variants existed.
     */
    public function testFilePathVariantsDoNotTreatTaglessFileAsFragment(): void
    {
        $file = $this->writeFixture("namespace App;\nuse Foo\\Bar;\nclass X {}\n");

        $this->assertNull(FileParser::extractNamespace($file));
        $this->assertNull(FileParser::extractClassName($file));
        $this->assertNull(FileParser::extractFullyQualifiedClassName($file));
        $this->assertSame([], FileParser::extractUseStatements($file));
        $this->assertSame([], FileParser::extractImports($file));
        $this->assertSame([], FileParser::extractClassLikes($file));
    }

    public function testNewFilePathVariantsReturnEmptyForNonExistentFile(): void
    {
        $this->assertSame([], FileParser::extractImports('/non/existent/file.php'));
        $this->assertSame([], FileParser::extractClassLikes('/non/existent/file.php'));
    }

    // --- extractImports(): namespace-level class imports only ---

    public function testExtractImportsExcludesTraitUse(): void
    {
        $file = $this->writeFixture("<?php\nnamespace App;\nuse Foo\\Bar;\nclass X { use HasFactory; }\n");

        $this->assertSame(['Bar' => 'Foo\\Bar'], FileParser::extractImports($file));
        // extractUseStatements() still reports the trait use alongside the import.
        $this->assertSame(['Foo\\Bar', 'HasFactory'], FileParser::extractUseStatements($file));
    }

    public function testExtractImportsExpandsAliasesListsAndGroups(): void
    {
        $code = <<<'PHP'
            <?php
            namespace App;
            use \Foo\Bar, Baz\Qux as Q;
            USE App\{Models\User, Http\Kernel AS K,};
            use Lone;
            class X {}
            PHP;

        $this->assertSame(
            ['Bar' => 'Foo\\Bar', 'Q' => 'Baz\\Qux', 'User' => 'App\\Models\\User', 'K' => 'App\\Http\\Kernel', 'Lone' => 'Lone'],
            FileParser::extractImportsFromSource($code)
        );
    }

    public function testExtractImportsSkipsFunctionAndConstImports(): void
    {
        $code = <<<'PHP'
            <?php
            use function Foo\bar;
            use const Foo\BAZ;
            use Function Foo\{a, b};
            use App\{Models\User, function helper, const VERSION, Http\Kernel};
            PHP;

        $this->assertSame(
            ['User' => 'App\\Models\\User', 'Kernel' => 'App\\Http\\Kernel'],
            FileParser::extractImportsFromSource($code)
        );
    }

    public function testExtractImportsIgnoresCommentsInsideStatement(): void
    {
        $code = "<?php\nuse Foo\\Bar /* legacy; keep */ as /** doc */ B;\nuse App\\{\n    User, // primary\n    # old\n    Post,\n};\n";

        $this->assertSame(['B' => 'Foo\\Bar', 'User' => 'App\\User', 'Post' => 'App\\Post'], FileParser::extractImportsFromSource($code));
    }

    public function testExtractImportsKeepsFirstOfCaseInsensitiveDuplicateAlias(): void
    {
        $code = "<?php\nuse A\\User;\nuse B\\user;\nuse C\\Thing as USER;\nuse D\\Other;\n";

        $this->assertSame(['User' => 'A\\User', 'Other' => 'D\\Other'], FileParser::extractImportsFromSource($code));
    }

    public function testExtractImportsReadsBracedNamespacesAndExcludesTraitUses(): void
    {
        $code = <<<'PHP'
            <?php
            namespace App\Http {
                use Foo\Bar;
                class Kernel { use Macroable; }
                trait T { use Other; }
                enum E { use Third; }
                interface I {}
            }
            namespace {
                use Global\Thing;
                class G { use Fourth; }
            }
            PHP;

        $this->assertSame(['Bar' => 'Foo\\Bar', 'Thing' => 'Global\\Thing'], FileParser::extractImportsFromSource($code));
    }

    public function testExtractImportsReadsPastNamespaceStatementThatDeclaresNothing(): void
    {
        $this->assertSame(['B' => 'A\\B'], FileParser::extractImportsFromSource("<?php\nnamespace 1;\nuse A\\B;\n"));
    }

    /**
     * Regression (review of #152): a namespace declaration is top level, so a brace left open
     * in an earlier namespace does not hide the imports of a later one.
     */
    public function testExtractImportsResetsDepthAtNamespaceDeclaration(): void
    {
        $this->assertSame(
            ['Z' => 'Y\\Z'],
            FileParser::extractImportsFromSource("<?php\nnamespace A;\nclass X { function f() {\n}\nnamespace B;\nuse Y\\Z;\n")
        );
        $this->assertSame(
            ['Z' => 'Y\\Z'],
            FileParser::extractImportsFromSource("<?php\nnamespace A {\nclass X { function f() {\n}\nnamespace B {\nuse Y\\Z;\nclass W { use T; }\n}\n")
        );
    }

    /**
     * Regression (review of #152): `as` and `insteadof` are reserved and never a name, so
     * these are neither imports nor statements (extractUseStatements() agrees).
     */
    public function testExtractImportsRejectsReservedWordAsName(): void
    {
        foreach ([
            "<?php\nuse as;\n",
            "<?php\nuse insteadof;\n",
            "<?php\nuse A\\{AS, B};\n",
            "<?php\nuse Foo as InsteadOf;\n",
        ] as $code) {
            $this->assertSame([], FileParser::extractImportsFromSource($code), $code);
        }

        // A reserved word is fine as a segment of a qualified name.
        $this->assertSame(['Foo' => 'As\\Foo'], FileParser::extractImportsFromSource("<?php\nuse As\\Foo;\n"));
    }

    /**
     * Regression (review of #152): an import missing its `;` ends at a namespace declaration,
     * so a braced namespace it runs into still opens the namespace level.
     */
    public function testExtractImportsReadsBracedNamespaceAfterImportMissingSemicolon(): void
    {
        $code = "<?php\nuse A\\B\nnamespace C {\nuse X\\Y;\n}\n";

        $this->assertSame(['Y' => 'X\\Y'], FileParser::extractImportsFromSource($code));
        // extractUseStatements() reads it as before: the statement runs to the next `;`.
        $this->assertSame(["A\\B\nnamespace C", 'X\\Y'], FileParser::extractUseStatementsFromSource($code));
    }

    public function testExtractImportsMergesNamespacesFirstWins(): void
    {
        $code = "<?php\nnamespace A;\nuse X\\User;\nnamespace B;\nuse Y\\User;\nuse Y\\Post;\n";

        $this->assertSame(['User' => 'X\\User', 'Post' => 'Y\\Post'], FileParser::extractImportsFromSource($code));
    }

    public function testExtractImportsExcludesClosureUseAndUseInsideFunctions(): void
    {
        $code = "<?php\nuse Foo\\Bar;\n\$f = function () use (\$x) { return \$x; };\nfunction g() { use Nope; }\n";

        $this->assertSame(['Bar' => 'Foo\\Bar'], FileParser::extractImportsFromSource($code));
    }

    public function testExtractImportsTracksBracesInsideInterpolatedStringsAndHeredocs(): void
    {
        $code = <<<'PHP'
            <?php
            namespace A {
                $s = "{$a} ${b} {$c['}']}";
                $h = <<<EOT
                {$d}
                use Not\Import;
                EOT;
                class X { use T; }
                use B\C;
            }
            PHP;

        $this->assertSame(['C' => 'B\\C'], FileParser::extractImportsFromSource($code));
    }

    public function testExtractImportsIgnoresCommentsAndStrings(): void
    {
        $code = "<?php\n// use Fake\\One;\n/* use Fake\\Two; */\n\$s = 'use Fake\\Three;';\nuse Real\\Four;\n";

        $this->assertSame(['Four' => 'Real\\Four'], FileParser::extractImportsFromSource($code));
    }

    public function testExtractImportsReadsImportAfterLabelAndCloseTag(): void
    {
        $this->assertSame(
            ['B' => 'A\\B', 'D' => 'C\\D'],
            FileParser::extractImportsFromSource("<?php\nfoo:\nuse A\\B ?>\n<p></p>\n<?php use C\\D;\n")
        );
    }

    public function testExtractImportsSkipsMalformedStatements(): void
    {
        $code = <<<'PHP'
            <?php
            use ;
            use A B;
            use 1;
            use A\{B;
            use C\{D}};
            use E\{F, G as};
            use H as I as J;
            use K\{L} M;
            use N\{O, P\{Q}};
            use Ok\One;
            class X {}
            use R\S }
            use Ok\Two;
            use T\U { }
            use Ok\Three;
            use Trailing
            PHP;

        $this->assertSame(
            ['One' => 'Ok\\One', 'Two' => 'Ok\\Two', 'Three' => 'Ok\\Three'],
            FileParser::extractImportsFromSource($code)
        );
    }

    /**
     * Regression (#168): each statement here is one PHP rejects (`php -l`), so it yields no
     * import, and the valid import after it is still read.
     */
    #[DataProvider('importsPhpRejects')]
    public function testExtractImportsSkipsImportsPhpRejects(string $statement): void
    {
        $code = "<?php\n{$statement}\nuse Ok\\One;\n";

        $this->assertSame(['One' => 'Ok\\One'], FileParser::extractImportsFromSource($code));
        $this->assertSame(['One' => 'Ok\\One'], FileParser::extractImports($this->writeFixture($code)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function importsPhpRejects(): array
    {
        return [
            'namespace-relative name' => ["use namespace\\Foo;"],
            'namespace-relative name in a list' => ["use A, namespace\\B;"],
            'namespace-relative name in a group' => ["use A\\{namespace\\B};"],
            'fully qualified name in a group' => ["use A\\{\\B};"],
            'bare function in a group' => ["use A\\{B, function};"],
            'bare const in a group' => ["use A\\{B, const};"],
            'alias Fn' => ["use X as Fn;"],
            'alias fn' => ["use X as fn;"],
            'alias Readonly' => ["use X as Readonly;"],
            'alias readonly' => ["use X as readonly;"],
            'alias Static' => ["use X as Static;"],
            'alias static' => ["use X as static;"],
            'alias Self' => ["use X as Self;"],
            'alias self' => ["use X as self;"],
            'alias parent' => ["use X as parent;"],
            'alias Int' => ["use X as Int;"],
            'alias Mixed' => ["use X as Mixed;"],
            'alias Never' => ["use X as Never;"],
            'alias Match' => ["use X as Match;"],
            'alias function' => ["use X as function;"],
            'alias const' => ["use X as const;"],
            'alias function in a group' => ["use A\\{B as function};"],
            'alias const in a group' => ["use A\\{B as const};"],
            'function as group prefix' => ["use function\\{X};"],
            'const as group prefix' => ["use const\\{X};"],
            'spaced function as group prefix' => ["use function \\{X};"],
            'uppercase FUNCTION as group prefix' => ["use FUNCTION\\{X};"],
            'keyword alias in a list' => ["use X\\Y as Fn, Z;"],
            'keyword alias in a group' => ["use A\\{B as Fn};"],
            'special alias in a group' => ["use A\\{B as Self};"],
            'implicit special alias' => ["use A\\Int;"],
            'implicit special alias in a group' => ["use A\\{Self};"],
            'spaced separator' => ["use A \\ B;"],
            'space before separator' => ["use A \\B;"],
            'space after separator' => ["use A\\ B;"],
            'lone leading separator' => ["use \\ A;"],
            'spaced separator in a group' => ["use A\\{B \\ C};"],
            'trailing separator in a group' => ["use A\\{B\\ C};"],
        ];
    }

    /**
     * Regression (#168 review): `function` and `const` are keywords, never an alias.
     */
    public function testFunctionOrConstAliasIsRejected(): void
    {
        $bs = chr(92);
        foreach (['use X as function;', 'use X as const;', "use A{$bs}{B as function};", "use A{$bs}{B as const};"] as $s) {
            $this->assertSame(['One' => "Ok{$bs}One"], FileParser::extractImportsFromSource("<?php\n{$s}\nuse Ok{$bs}One;\n"), $s);
        }
    }

    /**
     * Regression (#168 review): `function` and `const` are keywords, never a group prefix.
     */
    public function testKeywordGroupPrefixIsRejected(): void
    {
        $bs = chr(92);
        foreach (["use function{$bs}{X};", "use const{$bs}{X};", "use function {$bs}{X};"] as $s) {
            $this->assertSame([], FileParser::extractImportsFromSource("<?php\n{$s}\n"), $s);
        }
    }

    /**
     * Control for #168: valid imports around the rejected forms still resolve, including a
     * separator spaced from its group's `{`, which PHP accepts.
     *
     * @param  array<string, string>  $expected
     */
    #[DataProvider('importsPhpAccepts')]
    public function testExtractImportsKeepsImportsPhpAccepts(string $code, array $expected): void
    {
        $this->assertSame($expected, FileParser::extractImportsFromSource($code));
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function importsPhpAccepts(): array
    {
        return [
            'group and use function' => ["<?php\nuse A\\{B, C as D};\nuse function F\\g;\n", ['B' => 'A\\B', 'D' => 'A\\C']],
            'alias' => ["<?php\nuse X as Y;\n", ['Y' => 'X']],
            'mixed group' => ["<?php\nuse A\\{B, function c, const D};\n", ['B' => 'A\\B']],
            'trailing comma' => ["<?php\nuse A\\{B,};\n", ['B' => 'A\\B']],
            'fully qualified at top level' => ["<?php\nuse \\A\\B;\n", ['B' => 'A\\B']],
            'fully qualified group prefix' => ["<?php\nuse \\A\\{B};\n", ['B' => 'A\\B']],
            'qualified member' => ["<?php\nuse A\\{B\\C};\n", ['C' => 'A\\B\\C']],
            'space before group separator' => ["<?php\nuse A \\{B};\n", ['B' => 'A\\B']],
            'space after group separator' => ["<?php\nuse A\\ {B};\n", ['B' => 'A\\B']],
            'comment after group separator' => ["<?php\nuse A\\/* x */{B};\n", ['B' => 'A\\B']],
            'alias Enum' => ["<?php\nuse X as Enum;\n", ['Enum' => 'X']],
            'alias Resource' => ["<?php\nuse X as Resource;\n", ['Resource' => 'X']],
            'alias Enum in a group' => ["<?php\nuse A\\{B as Enum};\n", ['Enum' => 'A\\B']],
            'reserved word as last segment' => ["<?php\nuse A\\Readonly;\n", ['Readonly' => 'A\\Readonly']],
            'keyword as first segment' => ["<?php\nuse function\\X;\nuse const\\Y;\n", ['X' => 'function\\X', 'Y' => 'const\\Y']],
            'keyword as first segment of a group member' => ["<?php\nuse A\\{function\\X};\n", ['X' => 'A\\function\\X']],
        ];
    }

    /**
     * Each `use` is read once: a rescan from every `use` to the next terminator would make this
     * input quadratic.
     */
    public function testExtractImportsStaysLinearOnMalformedInput(): void
    {
        $code = "<?php\n" . str_repeat("use A\\{B, \n", 3000) . "};\n" . str_repeat("use C\\D }\n", 3000);

        $this->assertSame([], FileParser::extractImportsFromSource($code));
    }

    // --- extractClassLikes(): every named class-like declaration ---

    public function testExtractClassLikesReturnsEveryDeclarationWithKind(): void
    {
        $code = <<<'PHP'
            <?php
            namespace App;
            interface I {}
            #[Attr]
            final class A implements I {}
            abstract class B {}
            readonly class C {}
            final readonly class D {}
            trait T {}
            enum E: string { case X = 'x'; }
            enum F {}
            PHP;

        $this->assertSame([
            ['name' => 'App\\I', 'kind' => 'interface'],
            ['name' => 'App\\A', 'kind' => 'class'],
            ['name' => 'App\\B', 'kind' => 'class'],
            ['name' => 'App\\C', 'kind' => 'class'],
            ['name' => 'App\\D', 'kind' => 'class'],
            ['name' => 'App\\T', 'kind' => 'trait'],
            ['name' => 'App\\E', 'kind' => 'enum'],
            ['name' => 'App\\F', 'kind' => 'enum'],
        ], FileParser::extractClassLikesFromSource($code));
    }

    public function testExtractClassLikesQualifiesEachWithEnclosingNamespace(): void
    {
        $code = <<<'PHP'
            <?php
            namespace {
                class G {}
            }
            namespace App\Http {
                class Kernel {}
            }
            namespace Other {
                interface Contract {}
            }
            PHP;

        $file = $this->writeFixture($code);

        $this->assertSame([
            ['name' => 'G', 'kind' => 'class'],
            ['name' => 'App\\Http\\Kernel', 'kind' => 'class'],
            ['name' => 'Other\\Contract', 'kind' => 'interface'],
        ], FileParser::extractClassLikes($file));
        // extractClassName() still returns only the first class.
        $this->assertSame('G', FileParser::extractClassName($file));
    }

    public function testExtractClassLikesReadsUnbracedNamespacesAndGlobalCode(): void
    {
        $this->assertSame(
            [['name' => 'Top', 'kind' => 'class'], ['name' => 'A\\X', 'kind' => 'class'], ['name' => 'B\\Y', 'kind' => 'trait']],
            FileParser::extractClassLikesFromSource("<?php\nclass Top {}\nnamespace A;\nclass X {}\nnamespace B;\ntrait Y {}\n")
        );
    }

    public function testExtractClassNameStillReturnsFirstClassNotFirstClassLike(): void
    {
        $file = $this->writeFixture("<?php\nnamespace App;\ninterface I {}\nenum E {}\nclass C {}\nclass D {}\n");

        $this->assertSame('C', FileParser::extractClassName($file));
        $this->assertSame('App\\C', FileParser::extractFullyQualifiedClassName($file));
        $this->assertCount(4, FileParser::extractClassLikes($file));
    }

    public function testExtractClassLikesSkipsNonDeclarations(): void
    {
        $code = <<<'PHP'
            <?php
            // class InComment {}
            /** interface InDoc */
            $a = 'trait InString';
            $b = Foo::class;
            $c = new class {};
            $d = new class(1) extends Base {};
            $e = new readonly class {};
            $f = $x->enum;
            $g = $x?->class;
            $h = Enum::X;
            $i = Foo::enum;
            function enum() {}
            $j = fn(): enum => 1;
            foo(enum: 1, class: 2);
            use enum as Alias;
            Foo::enum Bar;
            $k = <<<EOT
            class InHeredoc {}
            EOT;
            class Enum extends X {}
            PHP;

        $this->assertSame([['name' => 'Enum', 'kind' => 'class']], FileParser::extractClassLikesFromSource($code));
    }

    public function testExtractClassLikesIncludesConditionalDeclarations(): void
    {
        $code = <<<'PHP'
            <?php
            namespace App;
            if (! class_exists(A::class)) {
                class A {}
            }
            if (PHP_VERSION_ID > 80100):
                enum B {}
            else:
                class B {}
            endif;
            function make() {
                interface C {}
            }
            switch ($x) {
                case 1: trait D {}
                default: class E {}
            }
            label: class F {}
            PHP;

        $this->assertSame([
            ['name' => 'App\\A', 'kind' => 'class'],
            ['name' => 'App\\B', 'kind' => 'enum'],
            ['name' => 'App\\B', 'kind' => 'class'],
            ['name' => 'App\\C', 'kind' => 'interface'],
            ['name' => 'App\\D', 'kind' => 'trait'],
            ['name' => 'App\\E', 'kind' => 'class'],
            ['name' => 'App\\F', 'kind' => 'class'],
        ], FileParser::extractClassLikesFromSource($code));
    }

    public function testExtractClassLikesSkipsNamespaceUsedAsName(): void
    {
        $code = "<?php\nnamespace App;\ninterface HasNs { const NAMESPACE = 'x'; }\nfoo(namespace: 1);\nclass Foo {}\n";

        $this->assertSame(
            [['name' => 'App\\HasNs', 'kind' => 'interface'], ['name' => 'App\\Foo', 'kind' => 'class']],
            FileParser::extractClassLikesFromSource($code)
        );
    }

    public function testExtractClassLikesIgnoresKeywordAtEndOfInput(): void
    {
        $this->assertSame([], FileParser::extractClassLikesFromSource("<?php\nclass"));
    }

    private function writeFixture(string $code): string
    {
        $file = $this->testDir . '/fixture.php';
        file_put_contents($file, $code);

        return $file;
    }

    public function testCountLinesReturnsCorrectCount(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nline 2\nline 3\nline 4");

        $count = FileParser::countLines($file);

        $this->assertEquals(4, $count);
    }

    public function testCountLinesReturnsZeroForNonExistentFile(): void
    {
        $count = FileParser::countLines('/non/existent/file.php');

        $this->assertEquals(0, $count);
    }

    public function testCountLinesReturnsZeroForUnreadableFile(): void
    {
        $file = $this->testDir . '/unreadable.php';
        file_put_contents($file, "<?php\ntest");
        chmod($file, 0000);

        $count = FileParser::countLines($file);

        $this->assertEquals(0, $count);

        chmod($file, 0644);
    }

    public function testGetFileSizeReturnsCorrectSize(): void
    {
        $file = $this->testDir . '/test.php';
        $content = "<?php\ntest content";
        file_put_contents($file, $content);

        $size = FileParser::getFileSize($file);

        $this->assertEquals(strlen($content), $size);
    }

    public function testGetFileSizeReturnsZeroForNonExistentFile(): void
    {
        $size = FileParser::getFileSize('/non/existent/file.php');

        $this->assertEquals(0, $size);
    }

    public function testReadFileReturnsContents(): void
    {
        $file = $this->testDir . '/test.php';
        $content = "<?php\ntest content";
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
        file_put_contents($file, "<?php\ntest");
        chmod($file, 0000);

        $result = FileParser::readFile($file);

        $this->assertNull($result);

        chmod($file, 0644);
    }

    public function testGetLinesReturnsAllLines(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "line 1\nline 2\nline 3");

        $lines = FileParser::getLines($file);

        $this->assertCount(3, $lines);
        $this->assertStringContainsString('line 1', $lines[0]);
        $this->assertStringContainsString('line 2', $lines[1]);
        $this->assertStringContainsString('line 3', $lines[2]);
    }

    /**
     * getLines() and countLines() split an LF or CRLF file exactly as file() does, which they
     * no longer call (#238): after each "\n", kept on its line with the "\r" before it, a
     * last line without a newline kept, and an empty file having no lines. A lone "\r" ends
     * a line too, as PHP's lexer counts lines (#258; see below).
     */
    #[DataProvider('fileLineSplits')]
    public function testGetLinesAndCountLinesSplitAsFileDoes(string $content): void
    {
        $file = $this->testDir . '/split.txt';
        file_put_contents($file, $content);
        $expected = file($file);
        $this->assertIsArray($expected);

        $this->assertSame([$expected, count($expected)], [FileParser::getLines($file), FileParser::countLines($file)]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fileLineSplits(): array
    {
        return [
            'empty' => [''],
            'one line, no newline' => ['a'],
            'one line, newline' => ["a\n"],
            'no trailing newline' => ["a\nb"],
            'only a newline' => ["\n"],
            'blank lines' => ["\n\na\n\n"],
            'CRLF' => ["a\r\nb\r\n"],
            'CRLF, no trailing newline' => ["a\r\nb"],
        ];
    }

    /**
     * PHP's lexer ends a line at "\r\n", at a lone "\r" and at "\n", so an AST line number
     * names a line of a file with lone carriage returns too. getLines(), countLines(),
     * getLine() and getLineRange() count lines the same way (#258): each line keeps its
     * own ending, a lone "\r" included, and every token sits on the line its number names.
     *
     * @param  list<string>  $expected
     */
    #[DataProvider('carriageReturnLineSplits')]
    public function testLineLookupsCountLinesAsTheParserDoes(string $content, array $expected): void
    {
        $file = $this->testDir . '/split.php';
        file_put_contents($file, $content);

        $this->assertSame($expected, FileParser::getLines($file));
        $this->assertSame(count($expected), FileParser::countLines($file));
        $this->assertSame($expected[2], FileParser::getLine($file, 3));
        $this->assertNull(FileParser::getLine($file, count($expected) + 1));
        $this->assertSame([2 => $expected[1], 3 => $expected[2]], FileParser::getLineRange($file, 2, 3));

        foreach (\PhpToken::tokenize($content) as $token) {
            if (trim($token->text) !== '' && strcspn($token->text, "\r\n") === strlen($token->text)) {
                $this->assertStringContainsString($token->text, (string) FileParser::getLine($file, $token->line));
            }
        }
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function carriageReturnLineSplits(): array
    {
        return [
            'lone CR' => ["<?php\r// @shieldci-ignore\r\$x = 1;\r", ["<?php\r", "// @shieldci-ignore\r", "\$x = 1;\r"]],
            'lone CR, no trailing line end' => ["<?php\r// a\r\$x = 1;", ["<?php\r", "// a\r", '$x = 1;']],
            'mixed CR and LF' => ["<?php\r// @shieldci-ignore\n\$x = 1;\r\$y = 2;\n", ["<?php\r", "// @shieldci-ignore\n", "\$x = 1;\r", "\$y = 2;\n"]],
            'mixed CRLF, CR and LF' => ["<?php\r\n\$a = 1;\r\$b = 2;\n\r\$c = 3;", ["<?php\r\n", "\$a = 1;\r", "\$b = 2;\n", "\r", '$c = 3;']],
            'CR then CRLF' => ["<?php\r\r\n\$x = 1;\r\n", ["<?php\r", "\r\n", "\$x = 1;\r\n"]],
        ];
    }

    /**
     * LF and CRLF files split exactly as before (#258): as file() splits them, each line
     * keeping its "\n" or "\r\n".
     */
    public function testLfAndCrlfLinesKeepTheirEndings(): void
    {
        $lf = $this->testDir . '/lf.php';
        $crlf = $this->testDir . '/crlf.php';
        file_put_contents($lf, "<?php\n// @shieldci-ignore\n\$x = 1;\n");
        file_put_contents($crlf, "<?php\r\n// @shieldci-ignore\r\n\$x = 1;\r\n");

        $this->assertSame(["<?php\n", "// @shieldci-ignore\n", "\$x = 1;\n"], FileParser::getLines($lf));
        $this->assertSame(["<?php\r\n", "// @shieldci-ignore\r\n", "\$x = 1;\r\n"], FileParser::getLines($crlf));
        $this->assertSame("\$x = 1;\n", FileParser::getLine($lf, 3));
        $this->assertSame("\$x = 1;\r\n", FileParser::getLine($crlf, 3));
        $this->assertSame([3, 3], [FileParser::countLines($lf), FileParser::countLines($crlf)]);
        $this->assertSame([file($lf), file($crlf)], [FileParser::getLines($lf), FileParser::getLines($crlf)]);
    }

    /**
     * auto_detect_line_endings (deprecated since PHP 8.1) changes how file() splits, but not
     * how PHP's lexer numbers lines, so getLines() and countLines() split the same with it on
     * or off (#258).
     */
    #[DataProvider('autoDetectedLineSplits')]
    public function testAutoDetectLineEndingsChangesNoSplit(string $content): void
    {
        $file = $this->testDir . '/split.txt';
        file_put_contents($file, $content);
        $expected = [];

        foreach (['0', '1'] as $setting) {
            $previous = @ini_set('auto_detect_line_endings', $setting);

            try {
                $this->assertSame($setting, ini_get('auto_detect_line_endings'));
                $expected[] = [FileParser::getLines($file), FileParser::countLines($file)];
            } finally {
                @ini_set('auto_detect_line_endings', $previous === false ? '0' : $previous);
            }
        }

        $this->assertSame($expected[0], $expected[1]);
        $this->assertSame(preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $content, -1, PREG_SPLIT_NO_EMPTY), $expected[0][0]);
        $this->assertCount($expected[0][1], $expected[0][0]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function autoDetectedLineSplits(): array
    {
        return [
            'empty' => [''],
            'no line end' => ['abc'],
            'CR only' => ["a\rb\rc"],
            'CR first, then LF' => ["a\rb\nc"],
            'CRLF first, then CR' => ["a\r\nb\rc"],
            'LF first, then CR' => ["a\nb\rc"],
            'trailing CR' => ["a\r"],
            'CRLF then lone CR' => ["\r\n\r"],
            'two CRs, then LF' => ["a\r\rb\n"],
            'LF then CR' => ["\n\r"],
        ];
    }

    /**
     * Each stripper replaces a removed comment, string or inline HTML by one "\n" per line
     * end it spanned, counted as PHP's lexer counts them, so a lone "\r" in it keeps its line
     * too (#258): the stripped code has as many line ends as the code, and every token after
     * the removed span stays on the line the lexer gave it.
     */
    #[DataProvider('loneCarriageReturnStripInputs')]
    public function testStrippersKeepEveryLineEndALoneCarriageReturnMakes(string $code): void
    {
        foreach (['stripAllComments', 'stripCommentsAndInlineHtml', 'stripCommentsAndStrings'] as $method) {
            $stripped = FileParser::$method($code);

            $this->assertSame(LineEnds::count($code), LineEnds::count($stripped), $method);
            // Without an open tag, stripCommentsAndInlineHtml() reads it all as inline HTML.
            if ($method !== 'stripCommentsAndInlineHtml' || str_contains($code, '<?php')) {
                $this->assertSame($this->linesOf('$z', $code), $this->linesOf('$z', $stripped), $method);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function loneCarriageReturnStripInputs(): array
    {
        $code = "<?php\n/* a\n b */\n\$x = 'one\ntwo'; // c\n\$y = \"p\nq \$x r\n\"; # d\n?>\nhtml\nmore\n<?php /** e\n */ yield /* f\n */ from \$g;\nfoo(<<<EOT\nh\ni\nEOT);\n\$z = 1;\n";

        return [
            'block comment' => ["<?php\r/* a\r b */\r\$z = 1;\r"],
            'lone CR' => [str_replace("\n", "\r", $code)],
            'mixed' => [strtr($code, ["\nb */" => "\rb */", "\ntwo" => "\r\ntwo", "\nq " => "\rq ", "\nmore" => "\rmore", "\n */ from" => "\r */ from", "\ni\n" => "\ri\r"])],
            'tagless' => ["/* a\r b */\r\$z = 1;\r"],
        ];
    }

    /**
     * LF and CRLF code strips byte for byte as it did before #258: one "\n" for each "\n" or
     * "\r\n" a removed span held.
     *
     * @param  array<string, string>  $expected
     */
    #[DataProvider('lfAndCrlfStripOutputs')]
    public function testStrippersLeaveLfAndCrlfOutputAsItWas(string $code, array $expected): void
    {
        foreach ($expected as $method => $output) {
            $this->assertSame($output, FileParser::$method($code), $method);
        }
    }

    /**
     * Outputs recorded from the strippers before #258.
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public static function lfAndCrlfStripOutputs(): array
    {
        $code = "<?php\n/* a\n b */\n\$x = 'one\ntwo'; // c\n\$y = \"p\nq \$x r\n\"; # d\n?>\nhtml\nmore\n<?php /** e\n */ yield /* f\n */ from \$g;\nfoo(<<<EOT\nh\ni\nEOT);\n\$z = 1;\n";
        $outputs = [
                'LF' => [
                    'stripAllComments' => "<?php\n\n\n\$x = 'one\ntwo'; \n\$y = \"p\nq \$x r\n\"; \n?>\nhtml\nmore\n<?php \n yield \n from \$g;\nfoo(<<<EOT\nh\ni\nEOT);\n\$z = 1;\n",
                    'stripCommentsAndInlineHtml' => "<?php\n\n\n\$x = 'one\ntwo'; \n\$y = \"p\nq \$x r\n\"; \n?>\n\n\n<?php \n yield \n from \$g;\nfoo(<<<EOT\nh\ni\nEOT);\n\$z = 1;\n",
                    'stripCommentsAndStrings' => "<?php\n\n\n\$x = '\n'; \n\$y = \"\n\$x\n\"; \n?>\n\n\n<?php \n yield \n from \$g;\nfoo(<<<EOT\n\n\nEOT);\n\$z = 1;\n",
                ],
                'CRLF' => [
                    'stripAllComments' => "<?php\r\n\n\r\n\$x = 'one\r\ntwo'; \r\n\$y = \"p\r\nq \$x r\r\n\"; \r\n?>\r\nhtml\r\nmore\r\n<?php \n yield \n from \$g;\r\nfoo(<<<EOT\r\nh\r\ni\r\nEOT);\r\n\$z = 1;\r\n",
                    'stripCommentsAndInlineHtml' => "<?php\r\n\n\r\n\$x = 'one\r\ntwo'; \r\n\$y = \"p\r\nq \$x r\r\n\"; \r\n?>\r\n\n\n<?php \n yield \n from \$g;\r\nfoo(<<<EOT\r\nh\r\ni\r\nEOT);\r\n\$z = 1;\r\n",
                    'stripCommentsAndStrings' => "<?php\r\n\n\r\n\$x = '\n'; \r\n\$y = \"\n\$x\n\"; \r\n?>\r\n\n\n<?php \n yield \n from \$g;\r\nfoo(<<<EOT\r\n\n\nEOT);\r\n\$z = 1;\r\n",
                ],
                'tagless LF' => [
                    'stripAllComments' => "\n\n\$x = 1;\n",
                    'stripCommentsAndInlineHtml' => "\n\n\n",
                    'stripCommentsAndStrings' => "\n\n\$x = 1;\n",
                ],
                'tagless CRLF' => [
                    'stripAllComments' => "\n\r\n\$x = 1;\r\n",
                    'stripCommentsAndInlineHtml' => "\n\n\n",
                    'stripCommentsAndStrings' => "\n\r\n\$x = 1;\r\n",
                ],
        ];
        $inputs = [
            'LF' => $code,
            'CRLF' => str_replace("\n", "\r\n", $code),
            'tagless LF' => "/* a\n b */\n\$x = 1;\n",
            'tagless CRLF' => "/* a\r\n b */\r\n\$x = 1;\r\n",
        ];

        $cases = [];

        foreach ($inputs as $name => $input) {
            $cases[$name] = [$input, $outputs[$name]];
        }

        return $cases;
    }

    /**
     * The lexer's line of each token spelled $text in $code.
     *
     * @return list<int>
     */
    private function linesOf(string $text, string $code): array
    {
        $prefix = ! str_contains($code, '<?php') ? '<?php ' : '';

        return array_values(array_map(
            static fn (\PhpToken $token): int => $token->line,
            array_filter(\PhpToken::tokenize($prefix.$code), static fn (\PhpToken $token): bool => $token->text === $text)
        ));
    }

    /**
     * getLines() costs about what the explode() it used to be costs, without PCRE's JIT too
     * (#258): an LF file takes explode()'s path, and a lone-CR file of the same size stays
     * within a small multiple of it. Measured in this process's CPU time against explode()
     * on the same machine, so other processes on a loaded host do not inflate either side,
     * with a ratio wide enough for noise; a split that tried a match at every byte took 30
     * times as long.
     */
    #[DataProvider('largeFileLineEnds')]
    public function testGetLinesStaysCloseToExplodeWithoutPcreJit(string $end, int $ratio): void
    {
        $line = '    $value = some_call($a, $b); // comment';
        $lf = $this->testDir . '/large-lf.php';
        $file = $this->testDir . '/large.php';
        file_put_contents($lf, "<?php\n".str_repeat($line."\n", 100000));
        file_put_contents($file, '<?php'.$end.str_repeat($line.$end, 100000));
        $previous = ini_set('pcre.jit', '0');

        try {
            $baseline = INF;
            $elapsed = INF;

            // The fastest of three runs each, so one stall does not decide it.
            for ($run = 0; $run < 3; $run++) {
                $start = $this->cpuSeconds();
                $lines = explode("\n", (string) file_get_contents($lf));
                array_pop($lines);
                foreach ($lines as $i => $exploded) {
                    $lines[$i] = $exploded."\n";
                }
                $baseline = min($baseline, $this->cpuSeconds() - $start);

                $start = $this->cpuSeconds();
                $actual = FileParser::getLines($file);
                $elapsed = min($elapsed, $this->cpuSeconds() - $start);
            }
        } finally {
            ini_set('pcre.jit', $previous === false ? '1' : $previous);
        }

        $this->assertCount(100001, $lines);
        $this->assertCount(100001, $actual);
        $this->assertSame($line.$end, $actual[100000]);
        $this->assertLessThan($ratio * $baseline, $elapsed, sprintf('%.1f ms against explode()\'s %.1f ms of CPU time', $elapsed * 1e3, $baseline * 1e3));
    }

    /**
     * CPU time used by this process. Unlike wall-clock time, other processes on a
     * loaded machine do not inflate it.
     */
    private function cpuSeconds(): float
    {
        $usage = getrusage();
        $this->assertIsArray($usage);

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
            + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function largeFileLineEnds(): array
    {
        return ['LF' => ["\n", 5], 'CRLF' => ["\r\n", 5], 'lone CR' => ["\r", 10]];
    }

    public function testGetLinesReturnsEmptyArrayForNonExistentFile(): void
    {
        $lines = FileParser::getLines('/non/existent/file.php');

        $this->assertIsArray($lines);
        $this->assertEmpty($lines);
    }

    public function testGetLineReturnsSpecificLine(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "line 1\nline 2\nline 3");

        $line = FileParser::getLine($file, 2);

        $this->assertNotNull($line);
        $this->assertStringContainsString('line 2', $line);
    }

    public function testGetLineReturnsNullForInvalidLineNumber(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "line 1\nline 2");

        $line = FileParser::getLine($file, 10);

        $this->assertNull($line);
    }

    public function testGetLineReturnsNullForNonExistentFile(): void
    {
        $line = FileParser::getLine('/non/existent/file.php', 1);

        $this->assertNull($line);
    }

    public function testGetLineRangeReturnsLinesInRange(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "line 1\nline 2\nline 3\nline 4\nline 5");

        $lines = FileParser::getLineRange($file, 2, 4);

        $this->assertCount(3, $lines);
        $this->assertArrayHasKey(2, $lines);
        $this->assertArrayHasKey(3, $lines);
        $this->assertArrayHasKey(4, $lines);
        $this->assertStringContainsString('line 2', $lines[2]);
        $this->assertStringContainsString('line 3', $lines[3]);
        $this->assertStringContainsString('line 4', $lines[4]);
    }

    public function testGetLineRangeHandlesOutOfBoundsRange(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "line 1\nline 2");

        $lines = FileParser::getLineRange($file, 1, 10);

        $this->assertCount(2, $lines);
        $this->assertArrayHasKey(1, $lines);
        $this->assertArrayHasKey(2, $lines);
    }

    /**
     * Regression (#163): the range is clamped to the file's lines, so a huge bound costs no
     * more than the file. On master each of these loops over the whole requested range.
     */
    public function testGetLineRangeClampsHugeRangeToTheFile(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "line 1\nline 2\n");

        $both = [1 => "line 1\n", 2 => "line 2\n"];

        // Bounded first, so a regression fails here (master takes seconds) rather than
        // hanging on the unbounded calls below. Post-fix this is microseconds.
        $start = microtime(true);
        $this->assertSame($both, FileParser::getLineRange($file, 1, 200_000_000));
        $this->assertLessThan(1.0, microtime(true) - $start);

        $this->assertSame($both, FileParser::getLineRange($file, 1, PHP_INT_MAX));
        $this->assertSame($both, FileParser::getLineRange($file, PHP_INT_MIN, 2));
        $this->assertSame($both, FileParser::getLineRange($file, PHP_INT_MIN, PHP_INT_MAX));
        $this->assertSame([2 => "line 2\n"], FileParser::getLineRange($file, 2, PHP_INT_MAX));
        $this->assertSame([1 => "line 1\n"], FileParser::getLineRange($file, PHP_INT_MIN, 1));
        $this->assertSame([], FileParser::getLineRange($file, 3, PHP_INT_MAX));
        $this->assertSame([], FileParser::getLineRange($file, PHP_INT_MIN, 0));
        $this->assertSame([], FileParser::getLineRange($file, 2, 1));
    }

    public function testGetLineRangeReturnsEmptyArrayForNonExistentFile(): void
    {
        $lines = FileParser::getLineRange('/non/existent/file.php', 1, 3);

        $this->assertIsArray($lines);
        $this->assertEmpty($lines);
    }

    public function testContainsReturnsTrueWhenStringIsPresent(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nclass MyClass {}");

        $result = FileParser::contains($file, 'MyClass');

        $this->assertTrue($result);
    }

    public function testContainsReturnsFalseWhenStringIsAbsent(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nclass MyClass {}");

        $result = FileParser::contains($file, 'NonExistent');

        $this->assertFalse($result);
    }

    public function testContainsReturnsFalseForNonExistentFile(): void
    {
        $result = FileParser::contains('/non/existent/file.php', 'test');

        $this->assertFalse($result);
    }

    public function testMatchesReturnsTrueWhenPatternMatches(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nclass MyClass {}");

        $result = FileParser::matches($file, '/class\s+\w+/');

        $this->assertTrue($result);
    }

    public function testMatchesReturnsFalseWhenPatternDoesNotMatch(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\n\$x = 42;");

        $result = FileParser::matches($file, '/class\s+\w+/');

        $this->assertFalse($result);
    }

    public function testMatchesReturnsFalseForNonExistentFile(): void
    {
        $result = FileParser::matches('/non/existent/file.php', '/test/');

        $this->assertFalse($result);
    }

    public function testCountOccurrencesReturnsCorrectCount(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\ntest test test other test");

        $count = FileParser::countOccurrences($file, 'test');

        $this->assertEquals(4, $count);
    }

    public function testCountOccurrencesReturnsZeroWhenStringNotFound(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nsome content");

        $count = FileParser::countOccurrences($file, 'nonexistent');

        $this->assertEquals(0, $count);
    }

    public function testCountOccurrencesReturnsZeroForNonExistentFile(): void
    {
        $count = FileParser::countOccurrences('/non/existent/file.php', 'test');

        $this->assertEquals(0, $count);
    }

    /**
     * Regression (#162): substr_count() throws ValueError on an empty needle.
     */
    public function testCountOccurrencesReturnsZeroForEmptyNeedle(): void
    {
        $file = $this->testDir . '/test.php';
        file_put_contents($file, "<?php\nsome content");

        $this->assertSame(0, FileParser::countOccurrences($file, ''));
    }

    // --- stripComments ---

    public function testStripCommentsRemovesDoubleSlashAndHashComments(): void
    {
        $this->assertSame("    'a' => 1, ", FileParser::stripComments("    'a' => 1, // note"));
        $this->assertSame("    'b' => 2, ", FileParser::stripComments("    'b' => 2, # note"));
    }

    public function testStripCommentsLeavesALineWithoutCommentsUnchanged(): void
    {
        $this->assertSame("    'a' => 1,", FileParser::stripComments("    'a' => 1,"));
    }

    // --- stripAllComments ---

    public function testStripAllCommentsRemovesSingleLineDoubleSlash(): void
    {
        $code = "<?php\n\$a = 1; // this is a comment\n\$b = 2;";
        $result = FileParser::stripAllComments($code);

        $this->assertStringNotContainsString('this is a comment', $result);
        $this->assertStringContainsString('$a = 1;', $result);
        $this->assertStringContainsString('$b = 2;', $result);
    }

    public function testStripAllCommentsRemovesHashComment(): void
    {
        $code = "<?php\n# hash comment\n\$a = 1;";
        $result = FileParser::stripAllComments($code);

        $this->assertStringNotContainsString('hash comment', $result);
        $this->assertStringContainsString('$a = 1;', $result);
    }

    public function testStripAllCommentsRemovesMultilineComment(): void
    {
        $code = "<?php\n/* multi\n   line\n   comment */\n\$a = 1;";
        $result = FileParser::stripAllComments($code);

        $this->assertStringNotContainsString('multi', $result);
        $this->assertStringContainsString('$a = 1;', $result);
    }

    public function testStripAllCommentsRemovesDocblock(): void
    {
        $code = "<?php\n/** @param string \$x */\nfunction foo(\$x) {}";
        $result = FileParser::stripAllComments($code);

        $this->assertStringNotContainsString('@param', $result);
        $this->assertStringContainsString('function foo', $result);
    }

    public function testStripAllCommentsPreservesUrlsInsideStrings(): void
    {
        $code = '<?php $url = "https://example.com/path";';
        $result = FileParser::stripAllComments($code);

        $this->assertStringContainsString('https://example.com/path', $result);
    }

    public function testStripAllCommentsPreservesLineCount(): void
    {
        $code = "<?php\n// line 2 comment\n\$a = 1;\n// line 4 comment\n\$b = 2;";
        $result = FileParser::stripAllComments($code);

        $this->assertSame(substr_count($code, "\n"), substr_count($result, "\n"));
    }

    public function testStripAllCommentsWorksWithoutPhpTag(): void
    {
        $code = "\$a = 1; // comment\n\$b = 2;";
        $result = FileParser::stripAllComments($code);

        $this->assertStringNotContainsString('comment', $result);
        $this->assertStringContainsString('$a = 1;', $result);
        $this->assertStringNotContainsString('<?php', $result);
    }

    public function testStripAllCommentsPreservesCodeWithNoComments(): void
    {
        $code = "<?php\n\$a = 1;\n\$b = 2;";
        $result = FileParser::stripAllComments($code);

        $this->assertStringContainsString('$a = 1;', $result);
        $this->assertStringContainsString('$b = 2;', $result);
    }

    public function testStripAllCommentsStillPreservesStringContent(): void
    {
        // Regression lock-in: stripAllComments() MUST preserve string literal content
        // (consumers like SessionTimeoutAnalyzer parse config array keys from strings).
        $code = "<?php Log::info('User::all()');";
        $result = FileParser::stripAllComments($code);

        $this->assertStringContainsString('User::all()', $result);
    }

    // --- stripCommentsAndInlineHtml ---

    public function testStripCommentsAndInlineHtmlRemovesCommentsAndKeepsStrings(): void
    {
        $code = "<?php\n\$url = 'http://x//y'; // note\n/* block */ \$b = \"# not a comment\";";

        $this->assertSame(
            "<?php\n\$url = 'http://x//y'; \n \$b = \"# not a comment\";",
            FileParser::stripCommentsAndInlineHtml($code)
        );
    }

    public function testStripCommentsAndInlineHtmlBlanksInlineHtmlToItsNewlines(): void
    {
        $code = "<p>a\nb</p>\n<?php \$a = 1; // end ?> tail\n<?php \$b = 2;";

        $this->assertSame(
            "\n\n<?php \$a = 1; ?>\n<?php \$b = 2;",
            FileParser::stripCommentsAndInlineHtml($code)
        );
    }

    public function testStripCommentsAndInlineHtmlReadsSourceWithoutAnOpenTagAsInlineHtml(): void
    {
        $this->assertSame("\n", FileParser::stripCommentsAndInlineHtml("\$a = 'x'; // c\nfoo();"));
    }

    public function testStripCommentsAndInlineHtmlLeavesTheOtherStrippersAsTheyWere(): void
    {
        $code = "<p>x</p>\n<?php \$a = 'y'; // c";

        $this->assertSame("<p>x</p>\n<?php \$a = 'y'; ", FileParser::stripAllComments($code));
        $this->assertSame("\n<?php \$a = ''; ", FileParser::stripCommentsAndStrings($code));
    }

    // --- stripCommentsAndStrings ---

    public function testStripCommentsAndStringsRemovesPatternsFromSingleQuotedStrings(): void
    {
        $code = "<?php Log::info('Avoid using User::all() in production');";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('User::all()', $result);
        $this->assertStringNotContainsString('Avoid using', $result);
        $this->assertStringContainsString('Log::info', $result);
    }

    public function testStripCommentsAndStringsRemovesPatternsFromDoubleQuotedStrings(): void
    {
        $code = '<?php throw new \Exception("Do not use ->get()->count()");';
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('->get()->count()', $result);
        $this->assertStringNotContainsString('Do not use', $result);
        $this->assertStringContainsString('throw new', $result);
    }

    public function testStripCommentsAndStringsRemovesPatternsFromHeredocs(): void
    {
        $code = "<?php\n\$sql = <<<SQL\nSELECT * FROM users WHERE User::all()\nSQL;\n";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('User::all()', $result);
        $this->assertStringNotContainsString('SELECT *', $result);
        $this->assertStringContainsString('$sql', $result);
    }

    public function testStripCommentsAndStringsRemovesPatternsFromNowdocs(): void
    {
        $code = "<?php\n\$doc = <<<'EOT'\nUser::all() inside nowdoc\nEOT;\n";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('User::all()', $result);
        $this->assertStringNotContainsString('inside nowdoc', $result);
        $this->assertStringContainsString('$doc', $result);
    }

    public function testStripCommentsAndStringsRemovesPatternsFromBacktickExec(): void
    {
        $code = '<?php $output = `echo User::all()`;';
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('User::all()', $result);
        $this->assertStringNotContainsString('echo', $result);
        $this->assertStringContainsString('$output', $result);
    }

    public function testStripCommentsAndStringsPreservesRealCodeReferences(): void
    {
        $code = "<?php User::all();";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringContainsString('User::all()', $result);
    }

    public function testStripCommentsAndStringsPreservesInterpolatedVariables(): void
    {
        // Interpolated variables like $x->foo are real code references and must survive.
        // The surrounding literal text ("hello ") should be stripped.
        $code = '<?php echo "hello $x->foo world";';
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('hello', $result);
        $this->assertStringNotContainsString('world', $result);
        $this->assertStringContainsString('$x', $result);
        $this->assertStringContainsString('foo', $result);
    }

    public function testStripCommentsAndStringsPreservesLineNumbering(): void
    {
        $code = "<?php\n\$sql = <<<SQL\nline1\nline2\nline3\nSQL;\n\$x = 1;\n";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertSame(substr_count($code, "\n"), substr_count($result, "\n"));
    }

    public function testStripCommentsAndStringsHandlesMultiLineSingleQuotedString(): void
    {
        $code = "<?php \$x = 'line1\nline2\nUser::all()';";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('User::all()', $result);
        $this->assertStringNotContainsString('line1', $result);
        $this->assertSame(substr_count($code, "\n"), substr_count($result, "\n"));
    }

    public function testStripCommentsAndStringsHandlesEmptyStrings(): void
    {
        $code = "<?php \$a = ''; \$b = \"\";";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringContainsString('$a', $result);
        $this->assertStringContainsString('$b', $result);
    }

    public function testStripCommentsAndStringsStripsInlineHtml(): void
    {
        $code = "<p>Avoid User::all() in loops</p>\n<?php \$x = 1; ?>";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('User::all()', $result);
        $this->assertStringNotContainsString('Avoid', $result);
        $this->assertStringContainsString('$x = 1;', $result);
    }

    public function testStripCommentsAndStringsStripsCommentsAlongsideStrings(): void
    {
        $code = "<?php\n// User::all() in comment\n\$x = 'User::all() in string';\nUser::all();";
        $result = FileParser::stripCommentsAndStrings($code);

        // Only the real call should survive — one occurrence total.
        $this->assertSame(1, substr_count($result, 'User::all()'));
    }

    public function testStripCommentsAndStringsWorksWithoutPhpTag(): void
    {
        $code = "\$x = 'User::all()'; User::all();";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertSame(1, substr_count($result, 'User::all()'));
        $this->assertStringNotContainsString('<?php', $result);
    }

    public function testStripCommentsAndStringsWorksWithShortEchoTag(): void
    {
        $code = "<?= 'User::all()' ?>";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertStringNotContainsString('User::all()', $result);
    }

    public function testStripCommentsAndStringsHandlesMalformedInput(): void
    {
        // Unterminated string literal — token_get_all is called with @ suppression,
        // so this should return a string without throwing.
        $code = "<?php \$x = 'unterminated";
        $result = FileParser::stripCommentsAndStrings($code);

        $this->assertIsString($result);
    }

    /**
     * Regression (#161): a comment with no newline that sits between two non-whitespace
     * characters becomes one space, so the tokens either side are not joined into one word.
     */
    #[DataProvider('commentsBetweenTokens')]
    public function testStripCommentsKeepsTokensApartWhereAnInlineCommentJoinedThem(string $code, string $expected): void
    {
        $this->assertSame($expected, FileParser::stripAllComments($code));
        $this->assertSame($expected, FileParser::stripCommentsAndStrings($code));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function commentsBetweenTokens(): array
    {
        return [
            'block comment' => ['<?php $u = new/* x */User;', '<?php $u = new User;'],
            'docblock' => ['<?php $u = new/** x */User;', '<?php $u = new User;'],
            'tagless fragment' => ['$u = new/* x */User;', '$u = new User;'],
            'instanceof' => ['<?php $ok = $a instanceof/* x */Foo;', '<?php $ok = $a instanceof Foo;'],
            'operators' => ['<?php $b = $a -/**/- $c;', '<?php $b = $a - - $c;'],
            'adjacent comments' => ['<?php $u = new/* a *//* b */User;', '<?php $u = new User;'],
            'digit before dot' => ['<?php echo 1/* n */.$s;', '<?php echo 1 .$s;'],
            'dot before digit' => ['<?php $s = $a ./* x */5;', '<?php $s = $a . 5;'],
            'digit before spaced dot' => ['<?php $s = 1/* x */. 5;', '<?php $s = 1 . 5;'],
            'namespace separator' => ['<?php $o = new/* x */\\Foo;', '<?php $o = new \\Foo;'],
        ];
    }

    /**
     * Control for #161: a comment with whitespace on either side, at either end of the
     * input, or containing a newline is replaced exactly as before.
     */
    #[DataProvider('commentsBesideWhitespace')]
    public function testStripCommentsLeavesCommentsBesideWhitespaceAsBefore(string $code, string $expected): void
    {
        $this->assertSame($expected, FileParser::stripAllComments($code));
        $this->assertSame($expected, FileParser::stripCommentsAndStrings($code));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function commentsBesideWhitespace(): array
    {
        return [
            'trailing comment' => ["<?php\n\$a = 1; /* c */", "<?php\n\$a = 1; "],
            'space before comment' => ['<?php foo( /* x */ $a);', '<?php foo(  $a);'],
            'space after comment' => ['<?php foo(/* x */ $a);', '<?php foo( $a);'],
            'tagless leading comment' => ['/* x */User;', 'User;'],
            'multi-line comment' => ["<?php \$u = new/* a\n b */User;", "<?php \$u = new\nUser;"],
            'line comment' => ["<?php \$a = 1; // c\n\$b = 2;", "<?php \$a = 1; \n\$b = 2;"],
            'empty call' => ['<?php $q->get(/* cols */);', '<?php $q->get();'],
            'empty array' => ['<?php $a = [/* none */];', '<?php $a = [];'],
            'static call' => ['<?php User::/* x */all();', '<?php User::all();'],
            'attribute' => ['<?php #[Attr/* x */] class X {}', '<?php #[Attr] class X {}'],
            'before close tag' => ['<?php $x = 1;/* x */?>', '<?php $x = 1;?>'],
            'before semicolon' => ['<?php $a/* x */;', '<?php $a;'],
            'paren after word' => ['<?php echo/* x */(1);', '<?php echo(1);'],
            'variable after keyword' => ['<?php $o = new/* x */$cls;', '<?php $o = new$cls;'],
            'short ternary' => ['<?php $x = $a ?/* c */: $b;', '<?php $x = $a ?: $b;'],
            'negative number' => ['<?php $x =/* neg */-1;', '<?php $x =-1;'],
            'double negation' => ['<?php $x = !/* c */!$y;', '<?php $x = !!$y;'],
            'alternative syntax before close tag' => ['<?php if ($a): else:/* c */?>', '<?php if ($a): else:?>'],
            'heredoc' => ["<?php \$x =/* c */<<<EOT\nEOT;\n", "<?php \$x =<<<EOT\nEOT;\n"],
            'adjacent comments before a space' => ['<?php $a/* x *//* y */ $b;', '<?php $a $b;'],
            'line comment after a block comment' => ["<?php \$a/* x */// y\n\$b;", "<?php \$a\n\$b;"],
            'adjacent comments, one multi-line' => ["<?php \$u = new/* a *//* b\n */User;", "<?php \$u = new\nUser;"],
        ];
    }

    /**
     * Regression (#161 review): punctuation that cannot join keeps no space between it.
     */
    public function testCommentInsideEmptyParensLeavesThemEmpty(): void
    {
        $this->assertSame('<?php $q->get();', FileParser::stripAllComments('<?php $q->get(/* cols */);'));
        $this->assertSame('<?php $q->get();', FileParser::stripCommentsAndStrings('<?php $q->get(/* cols */);'));
    }

    /**
     * Regression (#161 review): stripCommentsAndStrings() decides the space by what it
     * emits for the next token, so a blanked `b'...'` string, emitted from its quote, takes
     * none, while stripAllComments() keeps the `b` and the space.
     */
    public function testCommentBeforeBlankedBinaryStringIsJudgedByTheEmittedQuote(): void
    {
        $this->assertSame("<?php echo'';", FileParser::stripCommentsAndStrings("<?php echo/* x */b'x';"));
        $this->assertSame("<?php echo b'x';", FileParser::stripAllComments("<?php echo/* x */b'x';"));
    }

    /**
     * Regression (#161 review): a digit and a dot either side of a comment lex as a float
     * when joined, so they are kept apart; compared by token signature, as the reviewer did.
     */
    public function testDigitAndDotAcrossCommentStayApart(): void
    {
        foreach (['stripAllComments', 'stripCommentsAndStrings'] as $fn) {
            foreach ([
                "<?php echo 1/* n */.\$s;" => "<?php echo 1 .\$s;",
                "<?php \$s = \$a ./* x */5;" => "<?php \$s = \$a . 5;",
                "<?php \$s = 1/* x */. 5;" => "<?php \$s = 1 . 5;",
            ] as $in => $ideal) {
                $this->assertSame(self::sig($ideal), self::sig(FileParser::$fn($in)), $fn . ' ' . $in);
            }
        }
    }

    /**
     * Regression (#161 review): operators that lex the same joined or apart keep master's
     * output, with no space added.
     */
    public function testNoSpaceWhereOperatorsCannotJoin(): void
    {
        foreach ([
            '<?php $x = $a ?/* c */: $b;' => '<?php $x = $a ?: $b;',
            '<?php $x =/* neg */-1;' => '<?php $x =-1;',
            '<?php $x = !/* c */!$y;' => '<?php $x = !!$y;',
        ] as $in => $master) {
            $this->assertSame($master, FileParser::stripAllComments($in), $in);
        }
    }

    /**
     * The decision is made once per run of comments: a rescan from every comment in the run
     * would be quadratic (about 6k^2 / 2 token visits per call, several seconds), while one
     * scan takes milliseconds. Sized, and each call timed on its own, so a regression fails
     * rather than stalls the suite.
     */
    public function testLongCommentRunBetweenWordsStaysLinear(): void
    {
        $code = '<?php $u = new' . str_repeat('/**/', 6000) . 'User;';

        foreach (['stripAllComments', 'stripCommentsAndStrings'] as $method) {
            $start = microtime(true);
            $this->assertSame('<?php $u = new User;', FileParser::$method($code), $method);
            $this->assertLessThan(1.0, microtime(true) - $start, $method);
        }
    }

    /**
     * Code tokens of $code, whitespace dropped, as `NAME:text` or the bare character.
     *
     * @return list<string>
     */
    private static function sig(string $code): array
    {
        $out = [];
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && $token[0] === T_WHITESPACE) {
                continue;
            }
            $out[] = is_array($token) ? token_name($token[0]) . ':' . $token[1] : $token;
        }

        return $out;
    }

    /**
     * Regression (#161 review): a run of comments that a multi-line comment ends is
     * remembered only up to that comment, so later comments are still decided.
     */
    public function testLaterCommentStillKeepsWordsApart(): void
    {
        foreach (['stripAllComments', 'stripCommentsAndStrings'] as $fn) {
            $code = "<?php \$a = 1;/* x *//* note\n */\$u = new/* y */User;\n";
            $this->assertSame("<?php \$a = 1;\n\$u = new User;\n", FileParser::$fn($code), $fn);
            $code2 = "<?php \$u = new/* a *//* b\n */User;\n\$v = new/**/Post;\n";
            $this->assertSame("<?php \$u = new\nUser;\n\$v = new Post;\n", FileParser::$fn($code2), $fn);
        }
    }

    /**
     * Regression (#161 review): the space is decided by the first token kept after a run of
     * comments, not by the next comment.
     */
    public function testAdjacentCommentsBesideWhitespaceAreByteIdenticalToMaster(): void
    {
        foreach (['stripAllComments', 'stripCommentsAndStrings'] as $method) {
            $this->assertSame('<?php $a $b;', FileParser::$method('<?php $a/* x *//* y */ $b;'), $method);
            $this->assertSame("<?php \$a\n\$b;", FileParser::$method("<?php \$a/* x */// y\n\$b;"), $method);
        }
    }

    /**
     * Regression (#212): on PHP 8.3+ `yield`, a block comment and `from` lex as one
     * T_YIELD_FROM token holding the comment, which is stripped as on PHP 8.1 and 8.2,
     * where the comment is a token of its own.
     */
    public function testStripAllCommentsRemovesBlockCommentBetweenYieldAndFrom(): void
    {
        $this->assertSame(
            '<?php function g() { yield  from $g; }',
            FileParser::stripAllComments('<?php function g() { yield /* User::all() */ from $g; }')
        );
    }

    /**
     * Regression (#212): a `//` comment between `yield` and `from` leaves its newline.
     */
    public function testStripAllCommentsRemovesLineCommentBetweenYieldAndFrom(): void
    {
        $this->assertSame(
            "<?php function g() { yield \nfrom \$g; }",
            FileParser::stripAllComments("<?php function g() { yield // User::all()\nfrom \$g; }")
        );
    }

    /**
     * Regression (#212): a `#` comment between `yield` and `from` leaves its newline.
     */
    public function testStripAllCommentsRemovesHashCommentBetweenYieldAndFrom(): void
    {
        $this->assertSame(
            "<?php function g() { yield \nfrom \$g; }",
            FileParser::stripAllComments("<?php function g() { yield # User::all()\nfrom \$g; }")
        );
    }

    /**
     * Regression (#212): a doc comment between `yield` and `from` is removed.
     */
    public function testStripAllCommentsRemovesDocCommentBetweenYieldAndFrom(): void
    {
        $this->assertSame(
            '<?php function g() { yield  from $g; }',
            FileParser::stripAllComments('<?php function g() { yield /** User::all() */ from $g; }')
        );
    }

    /**
     * Regression (#212): a multi-line comment between `yield` and `from` becomes its
     * newlines, so the line count is kept.
     */
    public function testStripAllCommentsKeepsLinesOfMultiLineCommentBetweenYieldAndFrom(): void
    {
        $code = "<?php function g() {\nyield /* User::all()\n Post::all()\n */ from \$g;\n}";
        $result = FileParser::stripAllComments($code);

        $this->assertSame("<?php function g() {\nyield \n\n from \$g;\n}", $result);
        $this->assertSame(substr_count($code, "\n"), substr_count($result, "\n"));
    }

    /**
     * Regression (#212): `yield`, an empty comment and `from` with no whitespace between
     * keep a space, so the words are not joined into `yieldfrom`.
     */
    public function testStripAllCommentsKeepsYieldAndFromApartWhereOnlyACommentSeparatesThem(): void
    {
        $this->assertSame(
            '<?php function g() { yield from $g; }',
            FileParser::stripAllComments('<?php function g() { yield/**/from $g; }')
        );
    }

    /**
     * Regression (#212): the keywords keep the case they were written in.
     */
    public function testStripAllCommentsKeepsCaseOfYieldFromAroundAComment(): void
    {
        $this->assertSame(
            '<?php function g() { YIELD  FROM $g; }',
            FileParser::stripAllComments('<?php function g() { YIELD /* c */ FROM $g; }')
        );
    }

    /**
     * Regression (#212): stripCommentsAndStrings() strips a comment between `yield` and `from`.
     */
    public function testStripCommentsAndStringsRemovesCommentBetweenYieldAndFrom(): void
    {
        $this->assertSame(
            "<?php function g() { yield  from \$g; echo ''; }",
            FileParser::stripCommentsAndStrings("<?php function g() { yield /* User::all() */ from \$g; echo 'x'; }")
        );
    }

    /**
     * Regression (#212): stripCommentsAndInlineHtml() strips a comment between `yield` and `from`.
     */
    public function testStripCommentsAndInlineHtmlRemovesCommentBetweenYieldAndFrom(): void
    {
        $this->assertSame(
            "\n<?php function g() { yield  from \$g; }",
            FileParser::stripCommentsAndInlineHtml("<p>\n<?php function g() { yield /* User::all() */ from \$g; }")
        );
    }

    /**
     * Control for #212: a plain `yield from` is left as written by every stripper.
     */
    public function testStrippersLeavePlainYieldFromUnchanged(): void
    {
        $code = "<?php function g() { yield from \$g; yield  from \$h; yield\nfrom \$i; }";

        $this->assertSame($code, FileParser::stripAllComments($code));
        $this->assertSame($code, FileParser::stripCommentsAndStrings($code));
        $this->assertSame($code, FileParser::stripCommentsAndInlineHtml($code));
    }

    /**
     * Control for #212: a plain `yield` is left as written by every stripper.
     */
    public function testStrippersLeavePlainYieldUnchanged(): void
    {
        $code = '<?php function g() { yield $x; $from = yield; }';

        $this->assertSame($code, FileParser::stripAllComments($code));
        $this->assertSame($code, FileParser::stripCommentsAndStrings($code));
        $this->assertSame($code, FileParser::stripCommentsAndInlineHtml($code));
    }

    /**
     * Control for #212: a comment after `yield from` is a token of its own and is stripped as
     * any other comment.
     */
    public function testStrippersStillRemoveCommentAfterYieldFrom(): void
    {
        $code = '<?php function g() { yield from /* User::all() */ $g; }';
        $expected = '<?php function g() { yield from  $g; }';

        $this->assertSame($expected, FileParser::stripAllComments($code));
        $this->assertSame($expected, FileParser::stripCommentsAndStrings($code));
        $this->assertSame($expected, FileParser::stripCommentsAndInlineHtml($code));
    }

    /**
     * A path outside open_basedir is one FileParser cannot read: each reader answers its
     * unreadable value - 0, null, [], false - instead of letting the refusal reach the
     * host's error handler, which would turn it into an exception (#121). A readable file
     * inside open_basedir still reads, and a missing one still answers null.
     */
    public function test_readers_answer_their_unreadable_value_for_a_path_outside_open_basedir(): void
    {
        $root = $this->makeOpenBasedirFixture([
            'in/readable.php' => "<?php\nnamespace In;\n",
            'out/refused.php' => "<?php\nnamespace Out;\n",
        ]);

        try {
            $in = var_export($root . '/in/readable.php', true);
            $out = var_export($root . '/out/refused.php', true);
            $missing = var_export($root . '/in/missing.php', true);
            $parser = '\\' . FileParser::class . '::';

            $cases = [
                'countLines' => "{$parser}countLines({$out})",
                'getFileSize' => "{$parser}getFileSize({$out})",
                'readFile' => "{$parser}readFile({$out})",
                'getLines' => "{$parser}getLines({$out})",
                'getLine' => "{$parser}getLine({$out}, 1)",
                'contains' => "{$parser}contains({$out}, 'Out')",
                'extractNamespace' => "{$parser}extractNamespace({$out})",
                'getCodeSnippet' => "{$parser}getCodeSnippet({$out}, 1)",
                'readable-countLines' => "{$parser}countLines({$in})",
                'readable-getFileSize' => "{$parser}getFileSize({$in})",
                'readable-readFile' => "{$parser}readFile({$in})",
                'readable-getLines' => "{$parser}getLines({$in})",
                'readable-extractNamespace' => "{$parser}extractNamespace({$in})",
                'readable-getCodeSnippet' => "{$parser}getCodeSnippet({$in}, 1) !== null",
                'missing-readFile' => "{$parser}readFile({$missing})",
            ];
            $expected = [
                'countLines' => '0',
                'getFileSize' => '0',
                'readFile' => 'null',
                'getLines' => '[]',
                'getLine' => 'null',
                'contains' => 'false',
                'extractNamespace' => 'null',
                'getCodeSnippet' => 'null',
                'readable-countLines' => '2',
                'readable-getFileSize' => '20',
                'readable-readFile' => '"<?php\nnamespace In;\n"',
                'readable-getLines' => '["<?php\n","namespace In;\n"]',
                'readable-extractNamespace' => '"In"',
                'readable-getCodeSnippet' => 'true',
                'missing-readFile' => 'null',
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
     * A file that passes the guard but is refused at the read - swapped for a link out of
     * open_basedir in between - answers the unreadable value, not an exception from a host
     * handler that throws on every warning (#121). The refusal is staged with
     * RefusingStreamWrapper, since nothing can pause a reader between its guard and its read.
     */
    public function test_readers_answer_their_unreadable_value_when_the_read_is_refused_after_the_guard(): void
    {
        $file = $this->testDir . '/swapped.php';
        file_put_contents($file, "<?php\nnamespace Swapped;\n");
        $url = RefusingStreamWrapper::url($file);

        $answers = $this->underStrictHandlerWithRefusedReads(static fn (): array => [
            'readFile' => FileParser::readFile($url),
            'getLines' => FileParser::getLines($url),
            'countLines' => FileParser::countLines($url),
            'contains' => FileParser::contains($url, 'Swapped'),
            'extractNamespace' => FileParser::extractNamespace($url),
        ]);

        $this->assertSame([
            'readFile' => null,
            'getLines' => [],
            'countLines' => 0,
            'contains' => false,
            'extractNamespace' => null,
        ], $answers);
    }
}
