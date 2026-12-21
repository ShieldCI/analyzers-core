<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\CodeHelper;

class CodeHelperTest extends TestCase
{
    public function testCalculatesComplexity(): void
    {
        $simpleCode = 'function test() { return true; }';
        $complexCode = '
            function test($x) {
                if ($x > 0) {
                    while ($x > 10) {
                        for ($i = 0; $i < 5; $i++) {
                            echo $i;
                        }
                    }
                } else if ($x < 0) {
                    return false;
                }
                return true;
            }
        ';

        $this->assertEquals(1, CodeHelper::calculateComplexity($simpleCode));
        $this->assertGreaterThan(1, CodeHelper::calculateComplexity($complexCode));
    }

    public function testFindsDangerousFunctions(): void
    {
        $code = '
            $result = eval($input);
            exec("ls -la");
            $data = unserialize($_POST["data"]);
        ';

        $dangerous = CodeHelper::findDangerousFunctions($code);

        $this->assertContains('eval', $dangerous);
        $this->assertContains('exec', $dangerous);
        $this->assertContains('unserialize', $dangerous);
    }

    public function testDetectsSqlQueries(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('SELECT * FROM users'));
        $this->assertTrue(CodeHelper::looksLikeSql('INSERT INTO table VALUES'));
        $this->assertFalse(CodeHelper::looksLikeSql('Just a normal string'));
    }

    public function testValidatesVariableNames(): void
    {
        $this->assertTrue(CodeHelper::isValidVariableName('camelCase', 'camelCase'));
        $this->assertTrue(CodeHelper::isValidVariableName('snake_case', 'snake_case'));
        $this->assertTrue(CodeHelper::isValidVariableName('PascalCase', 'PascalCase'));

        $this->assertFalse(CodeHelper::isValidVariableName('PascalCase', 'camelCase'));
        $this->assertFalse(CodeHelper::isValidVariableName('123invalid', 'camelCase'));
    }

    public function testValidatesClassNames(): void
    {
        $this->assertTrue(CodeHelper::isValidClassName('MyClass'));
        $this->assertTrue(CodeHelper::isValidClassName('UserController'));

        $this->assertFalse(CodeHelper::isValidClassName('myClass'));
        $this->assertFalse(CodeHelper::isValidClassName('my_class'));
    }

    public function testValidatesMethodNames(): void
    {
        $this->assertTrue(CodeHelper::isValidMethodName('myMethod'));
        $this->assertTrue(CodeHelper::isValidMethodName('__construct'));

        $this->assertFalse(CodeHelper::isValidMethodName('MyMethod'));
        $this->assertFalse(CodeHelper::isValidMethodName('my_method'));
    }

    public function testCountsTodoComments(): void
    {
        $code = '
            // TODO: Fix this
            /* FIXME: Broken code */
            // NOTE: Important
        ';

        $count = CodeHelper::countTodoComments($code);
        $this->assertEquals(3, $count);
    }

    public function testExtractsPhpDocComments(): void
    {
        $code = '
            /**
             * This is a class.
             */
            class MyClass {
                /**
                 * This is a method.
                 */
                public function myMethod() {}
            }
        ';

        $docs = CodeHelper::extractPhpDocComments($code);
        $this->assertCount(2, $docs);
    }

    public function testExtractStringLiterals(): void
    {
        $code = "<?php \$x = 'single'; \$y = \"double\"; \$z = 'escaped\\'quote';";

        $strings = CodeHelper::extractStringLiterals($code);

        $this->assertCount(3, $strings);
        $this->assertContains('single', $strings);
        $this->assertContains('double', $strings);
    }

    public function testExtractStringLiteralsReturnsEmptyArrayWhenNoStrings(): void
    {
        $code = '<?php $x = 42;';

        $strings = CodeHelper::extractStringLiterals($code);

        $this->assertIsArray($strings);
        $this->assertEmpty($strings);
    }

    public function testIsValidVariableNameWithInvalidConvention(): void
    {
        $this->assertFalse(CodeHelper::isValidVariableName('anything', 'invalid_convention'));
    }

    public function testCalculateSimilarityForIdenticalCode(): void
    {
        $code = 'function test() { return true; }';

        $similarity = CodeHelper::calculateSimilarity($code, $code);

        $this->assertEquals(100.0, $similarity);
    }

    public function testCalculateSimilarityForDifferentCode(): void
    {
        $code1 = 'function test() { return true; }';
        $code2 = 'function demo() { return false; }';

        $similarity = CodeHelper::calculateSimilarity($code1, $code2);

        $this->assertLessThan(100.0, $similarity);
        $this->assertGreaterThan(0.0, $similarity);
    }

    public function testCalculateSimilarityForEmptyStrings(): void
    {
        $similarity = CodeHelper::calculateSimilarity('', '');

        $this->assertEquals(100.0, $similarity);
    }

    public function testNormalizeCodeRemovesComments(): void
    {
        $code = '<?php
            // Single line comment
            /* Multi-line
               comment */
            $x = 42;
        ';

        $normalized = CodeHelper::normalizeCode($code);

        $this->assertStringNotContainsString('//', $normalized);
        $this->assertStringNotContainsString('/*', $normalized);
        $this->assertStringContainsString('$x = 42', $normalized);
    }

    public function testNormalizeCodeRemovesExtraWhitespace(): void
    {
        $code = "<?php\n\n\n    \$x    =     42;    ";

        $normalized = CodeHelper::normalizeCode($code);

        $this->assertStringNotContainsString('    ', $normalized);
        $this->assertEquals('<?php $x = 42;', $normalized);
    }

    public function testHasPhpDocForClass(): void
    {
        $codeWithDoc = '
            /**
             * Class description
             */
            class MyClass {}
        ';

        $codeWithoutDoc = '
            class MyClass {}
        ';

        $this->assertTrue(CodeHelper::hasPhpDoc($codeWithDoc, 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc($codeWithoutDoc, 'class'));
    }

    public function testHasPhpDocForMethod(): void
    {
        $codeWithDoc = '
            /**
             * Method description
             */
            public function myMethod() {}
        ';

        $codeWithoutDoc = '
            public function myMethod() {}
        ';

        $this->assertTrue(CodeHelper::hasPhpDoc($codeWithDoc, 'method'));
        $this->assertFalse(CodeHelper::hasPhpDoc($codeWithoutDoc, 'method'));
    }

    public function testHasPhpDocForProperty(): void
    {
        $codeWithDoc = '
            /**
             * Property description
             */
            private $myProperty;
        ';

        $codeWithoutDoc = '
            private $myProperty;
        ';

        $this->assertTrue(CodeHelper::hasPhpDoc($codeWithDoc, 'property'));
        $this->assertFalse(CodeHelper::hasPhpDoc($codeWithoutDoc, 'property'));
    }

    public function testExtractMethodParameters(): void
    {
        $signature = 'function test($param1, $param2, $param3)';

        $params = CodeHelper::extractMethodParameters($signature);

        $this->assertCount(3, $params);
        $this->assertEquals('$param1', $params[0]);
        $this->assertEquals('$param2', $params[1]);
        $this->assertEquals('$param3', $params[2]);
    }

    public function testExtractMethodParametersWithTypes(): void
    {
        $signature = 'function test(string $name, int $age, bool $active)';

        $params = CodeHelper::extractMethodParameters($signature);

        $this->assertCount(3, $params);
    }

    public function testExtractMethodParametersReturnsEmptyArrayForNoParams(): void
    {
        $signature = 'function test()';

        $params = CodeHelper::extractMethodParameters($signature);

        $this->assertIsArray($params);
        $this->assertEmpty($params);
    }

    public function testExtractMethodParametersReturnsEmptyArrayForInvalidSignature(): void
    {
        $signature = 'not a valid signature';

        $params = CodeHelper::extractMethodParameters($signature);

        $this->assertIsArray($params);
        $this->assertEmpty($params);
    }

    public function testCountMethodParameters(): void
    {
        $signature1 = 'function test($a, $b, $c)';
        $signature2 = 'function test()';

        $this->assertEquals(3, CodeHelper::countMethodParameters($signature1));
        $this->assertEquals(0, CodeHelper::countMethodParameters($signature2));
    }

    public function testCalculateComplexityWithNullCoalescing(): void
    {
        $code = '$value = $data ?? $default;';
        $complexity = CodeHelper::calculateComplexity($code);

        $this->assertGreaterThan(1, $complexity); // Base + null coalescing
    }

    public function testCalculateComplexityWithTernary(): void
    {
        $code = '$result = $condition ? $true : $false;';
        $complexity = CodeHelper::calculateComplexity($code);

        $this->assertGreaterThan(1, $complexity); // Base + ternary
    }

    public function testCalculateComplexityWithLogicalOperators(): void
    {
        $code = 'if ($a && $b || $c) { return true; }';
        $complexity = CodeHelper::calculateComplexity($code);

        $this->assertGreaterThan(1, $complexity); // Base + if + && + ||
    }

    public function testCalculateComplexityWithCatch(): void
    {
        $code = 'try { } catch (Exception $e) { }';
        $complexity = CodeHelper::calculateComplexity($code);

        $this->assertGreaterThan(1, $complexity); // Base + catch
    }

    public function testCalculateComplexityWithCase(): void
    {
        $code = 'switch ($x) { case 1: break; case 2: break; }';
        $complexity = CodeHelper::calculateComplexity($code);

        $this->assertGreaterThan(1, $complexity); // Base + 2 cases
    }

    public function testFindsDangerousFunctionsWithCaseVariations(): void
    {
        $code = 'EVAL($input); Exec("ls"); SYSTEM("rm");';
        $dangerous = CodeHelper::findDangerousFunctions($code);

        $this->assertContains('eval', $dangerous);
        $this->assertContains('exec', $dangerous);
        $this->assertContains('system', $dangerous);
    }

    public function testFindsDangerousFunctionsWithWhitespace(): void
    {
        $code = 'eval  ($input); exec  ("ls");';
        $dangerous = CodeHelper::findDangerousFunctions($code);

        $this->assertContains('eval', $dangerous);
        $this->assertContains('exec', $dangerous);
    }

    public function testFindsDangerousFunctionsReturnsEmptyForSafeCode(): void
    {
        $code = 'function safeFunction() { return true; }';
        $dangerous = CodeHelper::findDangerousFunctions($code);

        $this->assertEmpty($dangerous);
    }

    public function testLooksLikeSqlWithLowercase(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('select * from users'));
        $this->assertTrue(CodeHelper::looksLikeSql('insert into table'));
    }

    public function testLooksLikeSqlWithMixedCase(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('Select * From Users'));
        $this->assertTrue(CodeHelper::looksLikeSql('INSERT INTO table'));
    }

    public function testLooksLikeSqlNeedsWholeKeywords(): void
    {
        // SELECT inside SELECTION is not the keyword.
        $this->assertFalse(CodeHelper::looksLikeSql('SELECTION process'));
        $this->assertFalse(CodeHelper::looksLikeSql('Updated profile from settings'));
        $this->assertFalse(CodeHelper::looksLikeSql('Deleted items'));
        $this->assertFalse(CodeHelper::looksLikeSql('Inserted into the queue'));
        $this->assertFalse(CodeHelper::looksLikeSql('Rejoined the team'));
    }

    public function testLooksLikeSqlNeedsAStatementOrClauseShape(): void
    {
        // A lone keyword, or one not followed by the rest of its statement, is prose.
        $this->assertFalse(CodeHelper::looksLikeSql('Please join us where we meet'));
        $this->assertFalse(CodeHelper::looksLikeSql('Join us on Discord'));
        $this->assertFalse(CodeHelper::looksLikeSql('Delete the old ones'));
        $this->assertFalse(CodeHelper::looksLikeSql('Update your settings'));
        $this->assertFalse(CodeHelper::looksLikeSql('Insert coin'));
        $this->assertFalse(CodeHelper::looksLikeSql('Select one'));
        $this->assertFalse(CodeHelper::looksLikeSql('Tell me where it is'));
        $this->assertFalse(CodeHelper::looksLikeSql('Where people like cats'));
        $this->assertFalse(CodeHelper::looksLikeSql('Join the club using your email'));
        $this->assertFalse(CodeHelper::looksLikeSql(''));
    }

    public function testLooksLikeSqlAcceptsSelectFromInProse(): void
    {
        // SELECT ... FROM is matched however far apart the two words are; this is accepted.
        $this->assertTrue(CodeHelper::looksLikeSql('Select a country from the list'));
    }

    public function testLooksLikeSqlDetectsEachStatementShape(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('select count(*) from t'));
        $this->assertTrue(CodeHelper::looksLikeSql('SELECT*FROM t'));
        $this->assertTrue(CodeHelper::looksLikeSql('UPDATE users SET a = 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('update `users` u set u.a = 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('UPDATE users AS u SET a = 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('DELETE FROM users'));
        $this->assertTrue(CodeHelper::looksLikeSql('delete from users where id = ?'));
    }

    public function testLooksLikeSqlDetectsAWhereClauseFragment(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE id = ?'));
        $this->assertTrue(CodeHelper::looksLikeSql('where users.id=:id'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE `status` <> 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE age >= 18'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE deleted_at IS NULL'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE deleted_at is not null'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE id IN (1, 2)'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE id NOT IN (?)'));
        $this->assertTrue(CodeHelper::looksLikeSql("WHERE name LIKE '%a%'"));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE name not like ?'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cssWherePseudoClassProvider(): array
    {
        return [
            'compound selector with a rule' => ['.btn:where(p) > a { color: red; }'],
            'compound selector alone' => ['.btn:where(p) > a'],
            'leading pseudo-class with a rule' => [':where(p) > a { color: red; }'],
            'uppercase pseudo-class' => ['.btn:WHERE(p) > a'],
            'pseudo-class after a type selector' => ['a:where(.x) > b {}'],
            'selector list argument' => [':where(.a, .b) > p'],
            'nested :not()' => ['li:where(:not(.x)) > a'],
            'a double colon is straight after a colon too' => ['.btn::where(p) > a'],
            'a comment between the colon and where' => ['.btn:/**/where(p) > a'],
            'several comments between the colon and where' => ['.btn:/* a */WHERE/* b */(p) > a'],
            'a comment spanning lines, with nothing after it' => [".btn:/*\n*/where(p) > a"],
        ];
    }

    #[DataProvider('cssWherePseudoClassProvider')]
    public function testLooksLikeSqlIgnoresTheCssWherePseudoClass(string $css): void
    {
        $this->assertFalse(CodeHelper::looksLikeSql($css));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function whereNotAfterAColonProvider(): array
    {
        return [
            'full query' => ['SELECT * FROM users WHERE id > 5'],
            'placeholder after >' => ['WHERE id > ?'],
            'placeholder after =' => ['WHERE id = ?'],
            'greater or equal' => ['WHERE age >= 18'],
            'bracketed condition, no space' => ['WHERE(id > 5)'],
            'bracketed condition' => ['WHERE (id > 5)'],
            'a colon then a space is not a pseudo-class' => ['.btn: where(p) > a'],
            'a colon with a space before WHERE' => ['a : where id > 5'],
            'a colon then a line break' => [".btn:\nwhere id > 5"],
            'a comment then a space after the colon' => ['.btn:/**/ where id > 5'],
            'a space then a comment after the colon' => ['.btn: /**/where id > 5'],
            'a comment spanning lines after the colon' => [".btn:/*\n*/ where id > 5"],
            'a :name placeholder in the condition' => ['select * from t where a = :x'],
            'a :where placeholder before a real WHERE' => ['x = :where AND WHERE id = 1'],
        ];
    }

    #[DataProvider('whereNotAfterAColonProvider')]
    public function testLooksLikeSqlStillReadsWhereNotStraightAfterAColon(string $sql): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql($sql));
    }

    public function testLooksLikeSqlDetectsAJoinClauseFragment(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('LEFT JOIN posts ON posts.user_id = users.id'));
        $this->assertTrue(CodeHelper::looksLikeSql('join posts p on p.user_id = u.id'));
        $this->assertTrue(CodeHelper::looksLikeSql('INNER JOIN posts AS p ON p.id=c.post_id'));
        $this->assertTrue(CodeHelper::looksLikeSql('LEFT OUTER JOIN posts USING (user_id)'));
        $this->assertTrue(CodeHelper::looksLikeSql('RIGHT JOIN posts USING(user_id)'));
        $this->assertTrue(CodeHelper::looksLikeSql('FULL OUTER JOIN posts ON posts.id = x.id'));
        $this->assertTrue(CodeHelper::looksLikeSql('CROSS JOIN sizes'));
        $this->assertTrue(CodeHelper::looksLikeSql('natural join `sizes`'));
    }

    public function testLooksLikeSqlDetectsMultiLineSql(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql("SELECT id,\n       name\nFROM users\nWHERE id = ?"));
        $this->assertTrue(CodeHelper::looksLikeSql("UPDATE users\n   SET name = ?"));
        $this->assertTrue(CodeHelper::looksLikeSql("DELETE\nFROM users"));
        $this->assertTrue(CodeHelper::looksLikeSql("INSERT\n  INTO users (id) VALUES (?)"));
        $this->assertTrue(CodeHelper::looksLikeSql("LEFT JOIN posts\n  ON posts.user_id = users.id"));
    }

    public function testExtractStringLiteralsWithEscapedQuotes(): void
    {
        $code = '$x = "He said \"Hello\""; $y = \'It\\\'s great\';';
        $strings = CodeHelper::extractStringLiterals($code);

        $this->assertCount(2, $strings);
    }

    public function testExtractStringLiteralsWithNestedQuotes(): void
    {
        $code = '$x = "String with \'nested\' quotes";';
        $strings = CodeHelper::extractStringLiterals($code);

        // The regex extracts the content between quotes, so nested quotes are part of the string
        $this->assertGreaterThanOrEqual(1, count($strings));
    }

    public function testExtractStringLiteralsWithEmptyStrings(): void
    {
        $code = '$x = ""; $y = \'\';';
        $strings = CodeHelper::extractStringLiterals($code);

        $this->assertCount(2, $strings);
        $this->assertContains('', $strings);
    }

    public function testIsValidVariableNameWithUnderscore(): void
    {
        $this->assertTrue(CodeHelper::isValidVariableName('my_variable', 'snake_case'));
        $this->assertFalse(CodeHelper::isValidVariableName('my_variable', 'camelCase'));
    }

    public function testIsValidVariableNameWithNumbers(): void
    {
        $this->assertTrue(CodeHelper::isValidVariableName('var123', 'camelCase'));
        $this->assertTrue(CodeHelper::isValidVariableName('var_123', 'snake_case'));
    }

    public function testIsValidVariableNameWithLeadingUnderscore(): void
    {
        $this->assertFalse(CodeHelper::isValidVariableName('_private', 'camelCase'));
        $this->assertFalse(CodeHelper::isValidVariableName('_private', 'snake_case'));
    }

    public function testIsValidClassNameWithNumbers(): void
    {
        $this->assertTrue(CodeHelper::isValidClassName('Class123'));
        $this->assertFalse(CodeHelper::isValidClassName('123Class'));
    }

    public function testIsValidMethodNameWithNumbers(): void
    {
        $this->assertTrue(CodeHelper::isValidMethodName('method123'));
        $this->assertFalse(CodeHelper::isValidMethodName('Method123'));
    }

    public function testIsValidMethodNameWithUnderscore(): void
    {
        $this->assertFalse(CodeHelper::isValidMethodName('my_method'));
    }

    public function testIsValidMethodNameAcceptsEveryMagicMethod(): void
    {
        $magic = [
            '__construct', '__destruct', '__call', '__callStatic', '__get', '__set', '__isset',
            '__unset', '__sleep', '__wakeup', '__serialize', '__unserialize', '__toString',
            '__invoke', '__set_state', '__clone', '__debugInfo',
        ];

        foreach ($magic as $name) {
            $this->assertTrue(CodeHelper::isValidMethodName($name), $name);
        }
    }

    public function testIsValidMethodNameComparesMagicMethodsCaseInsensitively(): void
    {
        // PHP method names are case-insensitive, so these declare the magic methods.
        $this->assertTrue(CodeHelper::isValidMethodName('__tostring'));
        $this->assertTrue(CodeHelper::isValidMethodName('__CONSTRUCT'));
        $this->assertTrue(CodeHelper::isValidMethodName('__Set_State'));
    }

    public function testIsValidMethodNameRejectsOtherDoubleUnderscoreNames(): void
    {
        $this->assertFalse(CodeHelper::isValidMethodName('__not valid!'));
        $this->assertFalse(CodeHelper::isValidMethodName('__foo'));
        $this->assertFalse(CodeHelper::isValidMethodName('__'));
        $this->assertFalse(CodeHelper::isValidMethodName('__construct '));
        $this->assertFalse(CodeHelper::isValidMethodName('__constructor'));
    }

    public function testCalculateSimilarityWithOneEmptyString(): void
    {
        $similarity = CodeHelper::calculateSimilarity('', 'test');
        $this->assertLessThan(100.0, $similarity);
        $this->assertGreaterThanOrEqual(0.0, $similarity);
    }

    public function testCalculateSimilarityWithVeryDifferentCode(): void
    {
        $code1 = 'function a() { return 1; }';
        $code2 = 'class B { public function c() { return 2; } }';
        $similarity = CodeHelper::calculateSimilarity($code1, $code2);

        // After normalization, some similarity may exist (e.g., "function", "return")
        $this->assertLessThan(100.0, $similarity);
        $this->assertGreaterThanOrEqual(0.0, $similarity);
    }

    public function testNormalizeCodeHandlesNestedComments(): void
    {
        $code = '/* Outer /* Inner */ comment */ $x = 42;';
        $normalized = CodeHelper::normalizeCode($code);

        $this->assertStringContainsString('$x = 42', $normalized);
    }

    public function testNormalizeCodePreservesCodeStructure(): void
    {
        $code = 'function test($x) { return $x; }';
        $normalized = CodeHelper::normalizeCode($code);

        $this->assertStringContainsString('function', $normalized);
        $this->assertStringContainsString('test', $normalized);
    }

    public function testCountTodoCommentsWithDifferentFormats(): void
    {
        $code = '@TODO Fix this
                 // TODO: Another
                 /* FIXME: Broken */
                 # HACK: Workaround
                 // XXX: Temporary';
        $count = CodeHelper::countTodoComments($code);

        $this->assertEquals(5, $count);
    }

    public function testExtractPhpDocCommentsWithMultipleDocs(): void
    {
        $code = '/**
                  * Class doc
                  */
                 class A {
                     /**
                      * Method doc
                      */
                     function b() {}
                 }';
        $docs = CodeHelper::extractPhpDocComments($code);

        $this->assertCount(2, $docs);
    }

    public function testExtractPhpDocCommentsReturnsEmptyForNoDocs(): void
    {
        $code = 'class A { function b() {} }';
        $docs = CodeHelper::extractPhpDocComments($code);

        $this->assertEmpty($docs);
    }

    public function testHasPhpDocWithDefaultType(): void
    {
        $code = '/** Doc */ $x = 42;';
        // Default type pattern matches any PHPDoc, so this should be true
        $this->assertTrue(CodeHelper::hasPhpDoc($code, 'default'));
    }

    public function testExtractMethodParametersWithDefaultValues(): void
    {
        $signature = 'function test($a = 1, $b = "test", $c = null)';
        $params = CodeHelper::extractMethodParameters($signature);

        $this->assertCount(3, $params);
        $this->assertEquals('$a = 1', trim($params[0]));
    }

    public function testExtractMethodParametersWithTypeHints(): void
    {
        $signature = 'function test(string $name, int $age, ?bool $active)';
        $params = CodeHelper::extractMethodParameters($signature);

        $this->assertCount(3, $params);
    }

    public function testExtractMethodParametersWithVariadic(): void
    {
        $signature = 'function test(...$args)';
        $params = CodeHelper::extractMethodParameters($signature);

        $this->assertCount(1, $params);
        $this->assertEquals('...$args', $params[0]);
    }

    public function testExtractNamespaceReturnsTheDeclaredNamespace(): void
    {
        $this->assertSame(
            'App\\Providers\\Filament',
            CodeHelper::extractNamespace("<?php\n\nnamespace App\\Providers\\Filament;\n\nclass X {}\n")
        );
    }

    public function testExtractNamespaceReturnsNullWhenNoneIsDeclared(): void
    {
        $this->assertNull(CodeHelper::extractNamespace("<?php\n\nclass X {}\n"));
    }

    /**
     * Requiring namespace-legal characters is what skips the comment below: a looser `[^;]+`
     * pattern would yield "to Foo". Loosening the regex is a silent regression.
     */
    public function testExtractNamespaceSkipsTheWordNamespaceInAComment(): void
    {
        $code = "<?php\n\n// TODO: change namespace to Foo;\nnamespace App\\Real;\n";

        $this->assertSame('App\\Real', CodeHelper::extractNamespace($code));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function documentedDeclarationsWithModifiersProvider(): array
    {
        return [
            'public static method' => ["/** Doc */\npublic static function f() {}", 'method'],
            'abstract public method' => ["/** Doc */\nabstract public function f();", 'method'],
            'final public method' => ["/** Doc */\nfinal public function f() {}", 'method'],
            'final public static method' => ["/** Doc */\nfinal public static function f() {}", 'method'],
            'static method without visibility' => ["/** Doc */\nstatic function f() {}", 'method'],
            'by-reference method' => ["/** Doc */\npublic function &f() {}", 'method'],
            'by-reference method with space' => ["/** Doc */\npublic static function & f() {}", 'method'],
            'final class' => ["/** Doc */\nfinal class A {}", 'class'],
            'abstract class' => ["/** Doc */\nabstract class A {}", 'class'],
            'readonly class' => ["/** Doc */\nreadonly class A {}", 'class'],
            'final readonly class' => ["/** Doc */\nfinal readonly class A {}", 'class'],
            'public static property' => ["/** Doc */\npublic static \$x;", 'property'],
            'var property' => ["/** Doc */\nvar \$x;", 'property'],
            'nullable typed property' => ["/** Doc */\nprivate ?int \$x;", 'property'],
            'readonly union typed property' => ["/** Doc */\npublic readonly int|string \$x;", 'property'],
            'qualified class typed property' => ["/** Doc */\nprotected \\Foo\\Bar \$x;", 'property'],
            'intersection typed property' => ["/** Doc */\nprivate A&B \$x;", 'property'],
            'DNF typed property' => ["/** Doc */\nprivate (A&B)|null \$x;", 'property'],
            'asymmetric visibility property' => ["/** Doc */\npublic private(set) string \$x;", 'property'],
        ];
    }

    #[DataProvider('documentedDeclarationsWithModifiersProvider')]
    public function testHasPhpDocAcceptsAnySequenceOfModifiers(string $code, string $elementType): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc($code, $elementType));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function undocumentedDeclarationsWithModifiersProvider(): array
    {
        return [
            'undocumented static method' => ["public static function f() {}", 'method'],
            'undocumented final class' => ["final class A {}", 'class'],
            'undocumented typed property' => ["private ?int \$x;", 'property'],
            'docblock not followed by a method' => ["/** Doc */\n\$x = 1;", 'method'],
            'parameter of a documented function is not a property' => ["/** Doc */\nfunction f(int \$a) {}", 'property'],
            'functionname without a space' => ["/** Doc */\npublic functionf() {}", 'method'],
        ];
    }

    #[DataProvider('undocumentedDeclarationsWithModifiersProvider')]
    public function testHasPhpDocRejectsUndocumentedDeclarations(string $code, string $elementType): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc($code, $elementType));
    }

    public function testCountMethodParametersIgnoresCommaInsideArrayDefault(): void
    {
        $this->assertSame(1, CodeHelper::countMethodParameters('function f($a = [1, 2])'));
        $this->assertSame(['$a = [1, 2]'], CodeHelper::extractMethodParameters('function f($a = [1, 2])'));
    }

    public function testExtractMethodParametersIgnoresCommaInsideCallDefault(): void
    {
        $this->assertSame(['$a = foo(1, 2)'], CodeHelper::extractMethodParameters('function f($a = foo(1, 2))'));
    }

    public function testExtractMethodParametersIgnoresCommaInsideAttribute(): void
    {
        $this->assertSame(
            ['#[A(1, 2)] $a', '$b'],
            CodeHelper::extractMethodParameters('function f(#[A(1, 2)] $a, $b)')
        );
    }

    public function testExtractMethodParametersIgnoresCommaInsideStringDefault(): void
    {
        $this->assertSame(
            ['$a = "x, y"', "\$b = 'p, q'"],
            CodeHelper::extractMethodParameters("function f(\$a = \"x, y\", \$b = 'p, q')")
        );
    }

    public function testExtractMethodParametersIgnoresCommaInsideInterpolation(): void
    {
        $this->assertSame(
            ['$a = "{$x}, ${y}"', '$b'],
            CodeHelper::extractMethodParameters('function f($a = "{$x}, ${y}", $b)')
        );
    }

    public function testExtractMethodParametersHandlesNestedArraysAndBraces(): void
    {
        $this->assertSame(
            ["\$a = ['k' => [1, 2]]", '$b = 2'],
            CodeHelper::extractMethodParameters("function f(\$a = ['k' => [1, 2]], \$b = 2)")
        );
    }

    public function testExtractMethodParametersDropsTrailingComma(): void
    {
        $this->assertSame(['$a', '$b'], CodeHelper::extractMethodParameters("function f(\n    \$a,\n    \$b,\n)"));
    }

    public function testExtractMethodParametersReadsToTheEndOfAnUnclosedList(): void
    {
        $this->assertSame(['$a', '$b'], CodeHelper::extractMethodParameters('function f($a, $b'));
    }

    public function testCountMethodParametersCountsPlainParameters(): void
    {
        $this->assertSame(2, CodeHelper::countMethodParameters('function f($a, $b)'));
        $this->assertSame(0, CodeHelper::countMethodParameters('function f( )'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function bracketInsideInterpolatedStringProvider(): array
    {
        return [
            '( after a braced interpolation' => ['function f($a = "{$x}(", $b) {}', ['$a = "{$x}("', '$b']],
            ') after a simple interpolation' => ['function f($a = "$x)", $b) {}', ['$a = "$x)"', '$b']],
            ') after a braced interpolation' => ['function f($a = "{$x})", $b) {}', ['$a = "{$x})"', '$b']],
            ', after a braced interpolation' => ['function f($a = "{$x},", $b) {}', ['$a = "{$x},"', '$b']],
            ') after a ${} interpolation' => ['function f($a = "${x})", $b) {}', ['$a = "${x})"', '$b']],
            ') in a backtick string' => ['function f($a = `{$x})`, $b) {}', ['$a = `{$x})`', '$b']],
            '] in an attribute string' => ['#[A("{$x}]"), B(1, 2)] function f($a, $b) {}', ['$a', '$b']],
            '( in a plain string' => ['function f($a = "(", $b) {}', ['$a = "("', '$b']],
            ') in a heredoc' => ["function f(\$a = <<<EOT\n)\nEOT, \$b) {}", ["\$a = <<<EOT\n)\nEOT", '$b']],
            ') in an interpolated heredoc' => ["function f(\$a = <<<EOT\n{\$x})\nEOT, \$b) {}", ["\$a = <<<EOT\n{\$x})\nEOT", '$b']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('bracketInsideInterpolatedStringProvider')]
    public function testExtractMethodParametersIgnoresBracketsAndCommasInInterpolatedStringText(string $signature, array $expected): void
    {
        $this->assertSame($expected, CodeHelper::extractMethodParameters($signature));
        $this->assertSame(count($expected), CodeHelper::countMethodParameters($signature));
    }

    public function testNormalizeCodeKeepsDoubleSlashInsideAString(): void
    {
        $this->assertSame('$u = "http://a.b"; $x = 1;', CodeHelper::normalizeCode('$u = "http://a.b"; $x = 1;'));
    }

    public function testNormalizeCodeKeepsCommentMarkersInsideStrings(): void
    {
        $this->assertSame(
            '$p = "/*"; $x = 1; $q = "*/"; $y = 2;',
            CodeHelper::normalizeCode('$p = "/*"; $x = 1; $q = "*/"; $y = 2;')
        );
    }

    public function testNormalizeCodeStillStripsRealComments(): void
    {
        $this->assertSame(
            '$x = 1; $y = 2;',
            CodeHelper::normalizeCode("\$x = 1; // note\n/* block */ \$y = 2; # hash")
        );
    }

    public function testCalculateSimilarityIsNotFooledByDoubleSlashInAString(): void
    {
        $this->assertLessThan(
            100.0,
            CodeHelper::calculateSimilarity('$u = "http://a.b"; $x = 1;', '$u = "http://a.b"; $y = 2;')
        );
    }

    public function testCalculateComplexityIgnoresKeywordsInAComment(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity("<?php\n// if (x) for (y)\n\$a = 1;"));
        $this->assertSame(1, CodeHelper::calculateComplexity("/* while (x) && y */ \$a = 1;"));
    }

    public function testCalculateComplexityIgnoresKeywordsInAString(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('<?php $s = "if (x) while (y)";'));
        $this->assertSame(1, CodeHelper::calculateComplexity("\$s = 'a ? b : c || d';"));
    }

    public function testCalculateComplexityStillCountsRealDecisionPoints(): void
    {
        $this->assertSame(3, CodeHelper::calculateComplexity("<?php\nif (\$a) { foreach (\$b as \$c) {} } // if (x)\n"));
    }

    public function testCalculateComplexityTreatsATaglessFragmentAsPhpEvenWhenItMentionsATag(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) { \$t = '<?php'; }"));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) { \$t = '<?='; }"));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) {} // see <?php docs"));
        $this->assertSame(3, CodeHelper::calculateComplexity("if (\$a) {} ?>\n<div><?php if (\$b) {} ?>"));
    }

    public function testCalculateComplexityKeepsReadingInputThatStartsWithATagOrMarkup(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("<?php\nif (\$a) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("<div><?php if (\$a) {} ?></div>"));
        $this->assertSame(2, CodeHelper::calculateComplexity("  <?php if (\$a) {} // if (x)"));
        $this->assertSame(2, CodeHelper::calculateComplexity("<!DOCTYPE html><?= \$a ? 1 : 2 ?>"));
    }

    public function testNormalizeCodeTreatsATaglessFragmentAsPhpEvenWhenItMentionsATag(): void
    {
        $this->assertSame("\$t = '<?php';", CodeHelper::normalizeCode("// note\n\$t = '<?php';"));
        $this->assertSame('$a = 1; $b = 2;', CodeHelper::normalizeCode("\$a = 1; // see <?php\n\$b = 2;"));
        $this->assertSame(100.0, CodeHelper::calculateSimilarity("// x\n\$t = '<?php';", "\$t = '<?php';"));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function statementsAfterADocblockProvider(): array
    {
        return [
            'return' => ["/** @var Foo */\nreturn \$x;", 'property'],
            'echo' => ["/** Doc */\necho \$x;", 'property'],
            'uppercase echo' => ["/** Doc */\nECHO \$x;", 'property'],
            'function keyword before a variable' => ["/** Doc */ public function \$x;", 'property'],
            'method is not a property' => ["/** Doc */\nfinal public function f(int \$a) {}", 'property'],
            'global' => ["/** @var Foo \$x */\nglobal \$x;", 'property'],
        ];
    }

    #[DataProvider('statementsAfterADocblockProvider')]
    public function testHasPhpDocDoesNotTakeAKeywordForAPropertyType(string $code, string $elementType): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc($code, $elementType));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function documentedDeclarationsWithAttributesProvider(): array
    {
        return [
            'method with Override' => ["/** Doc */\n#[\\Override]\npublic function f() {}", 'method'],
            'final class with attribute' => ["/** Doc */\n#[Attr]\nfinal class A {}", 'class'],
            'property with attribute' => ["/** Doc */\n#[Attr]\nprivate ?int \$x;", 'property'],
            'nested brackets and strings' => ["/** Doc */\n#[Route('/x]', methods: ['GET'], n: \"a]\\\"b\")]\npublic function index() {}", 'method'],
            'several attribute groups' => ["/** Doc */\n#[A] #[B([1, [2]])]\n#[C, D(\$x)]\nfinal public static function f() {}", 'method'],
            'escaped quote in single-quoted argument' => ["/** Doc */\n#[A('it\\'s]')]\npublic function f() {}", 'method'],
        ];
    }

    #[DataProvider('documentedDeclarationsWithAttributesProvider')]
    public function testHasPhpDocLooksPastAttributes(string $code, string $elementType): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc($code, $elementType));
    }

    public function testHasPhpDocAttributeWithUnterminatedStringDoesNotMatch(): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc("/** Doc */\n#[A('x)]\npublic function f() {}"));
    }

    public function testHasPhpDocRejectsAMethodBehindManyUnclosedAttributes(): void
    {
        $code = "/** Doc */\n".str_repeat('#[A([[', 20000).' public function f() {}';

        $this->assertFalse(CodeHelper::hasPhpDoc($code));
    }

    public function testCountMethodParametersSkipsAttributesBeforeTheList(): void
    {
        $this->assertSame(1, CodeHelper::countMethodParameters("#[Route('/x', methods: ['GET'])] public function index(Request \$r)"));
        $this->assertSame(
            ['$a', '$b'],
            CodeHelper::extractMethodParameters("#[A] #[B([1, 2], C(3))]\n#[D('(')] function f(\$a, \$b)")
        );
        $this->assertSame(1, CodeHelper::countMethodParameters('function f(#[A(1, 2)] $a)'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function documentedClassLikesProvider(): array
    {
        return [
            'enum' => ["/** Doc */\nenum E {}"],
            'backed enum' => ["/** Doc */\nenum E: string {}"],
            'interface' => ["/** Doc */\ninterface I {}"],
            'trait' => ["/** Doc */\ntrait T {}"],
        ];
    }

    #[DataProvider('documentedClassLikesProvider')]
    public function testHasPhpDocClassCoversEveryClassLike(string $code): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc($code, 'class'));
    }

    public function testHasPhpDocAcceptsPhp84PropertyModifiers(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("/** Doc */\nfinal public string \$x;", 'property'));
        $this->assertTrue(CodeHelper::hasPhpDoc("/** Doc */\nabstract public string \$x { get; }", 'property'));
    }

    /**
     * A docblock that no declaration follows used to be scanned from every `/**` to the end of
     * the input; on a large interface that exhausted PCRE's backtrack limit and the documented
     * property at the end was reported undocumented. Deterministic: no timing involved.
     */
    public function testHasPhpDocFindsADocumentedPropertyAfterThousandsOfDocumentedMethods(): void
    {
        $code = "<?php\n/** File doc */\ndeclare(strict_types=1);\ninterface I {\n";
        for ($i = 0; $i < 17000; $i++) {
            $code .= "    /** Get {$i}. @return mixed */\n    public function thing{$i}(string \$key);\n";
        }
        $code .= "}\nclass P {\n    /** The id. */\n    public int \$id;\n}\n";

        $this->assertTrue(CodeHelper::hasPhpDoc($code, 'property'));
    }

    public function testHasPhpDocDocblockEndsAtItsOwnCloser(): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc("/** Class doc */\nclass X {\n    /* helper */\n    public function f() {}\n}", 'method'));
    }

    public function testCalculateComplexityCountsElseIfOnce(): void
    {
        $this->assertSame(3, CodeHelper::calculateComplexity('if ($a) {} elseif ($b) {}'));
        $this->assertSame(3, CodeHelper::calculateComplexity('if ($a) {} else if ($b) {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity('if ($a) {} else {}'));
    }

    public function testHasPhpDocKeywordsAreCaseInsensitive(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc('/** d */ PUBLIC STATIC FUNCTION f() {}'));
        $this->assertTrue(CodeHelper::hasPhpDoc('/** d */ FINAL CLASS X {}', 'class'));
        $this->assertTrue(CodeHelper::hasPhpDoc('/** d */ Private ReadOnly Int $x;', 'property'));
        $this->assertFalse(CodeHelper::hasPhpDoc('/** d */ Return $x;', 'property'));
    }

    public function testHasPhpDocAllowsLineCommentsBeforeTheDeclaration(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("/** d */\n// note\npublic function f() {}"));
        $this->assertTrue(CodeHelper::hasPhpDoc("/** d */\n#[\\Deprecated] // why\npublic function g() {}"));
        $this->assertTrue(CodeHelper::hasPhpDoc("/** d */\n# note\n#[A]\n// more\nfinal class X {}", 'class'));
        $this->assertTrue(CodeHelper::hasPhpDoc("/** d */\n// note\nprivate int \$x;", 'property'));
    }

    public function testHasPhpDocFindsNoDocblockAmongManyDocblockOpeners(): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc(str_repeat('/** ', 32000).' class Foo', 'class'));

        $code = "<?php\n\$p = [".str_repeat("'app/**', ", 16000)."];\nclass Foo {}";

        $this->assertFalse(CodeHelper::hasPhpDoc($code, 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc($code, 'property'));
    }

    /**
     * PHP keeps the docblock across a block comment (ReflectionMethod::getDocComment() returns
     * it), so a block comment between the two does not undocument the method.
     */
    public function testHasPhpDocLooksPastABlockComment(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("/** Doc */\n/* note */\npublic function f() {}"));
    }

    public function testHasPhpDocDoesNotTakeACastForAPropertyType(): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc("/** @var int */\n(int) \$y;", 'property'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notADocblockProvider(): array
    {
        return [
            'empty /***/' => ["/***/\npublic function f() {}"],
            'no space after the opener' => ["/**Doc*/\npublic function f() {}"],
            'inside a line comment' => ["// see /** x */\nfunction f() {}"],
            'inside a string' => ["\$s = '/** x */ public function f() {}';"],
        ];
    }

    #[DataProvider('notADocblockProvider')]
    public function testHasPhpDocOnlyCountsRealDocComments(string $code): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc($code));
    }

    public function testHasPhpDocAcceptsASoftKeywordAsAPropertyType(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("/** @var Enum */\npublic Enum \$status;", 'property'));
    }

    public function testHasPhpDocTreatsCommentsInsideAnAttributeAsInert(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("/** c */\n#[A(/* ] */)]\npublic function f() {}"));
    }

    public function testHasPhpDocLooksPastADeeplyNestedAttribute(): void
    {
        $code = "/** d */\n#[A(".str_repeat('[', 5000).str_repeat(']', 5000).")]\npublic function f(){}";

        $this->assertTrue(CodeHelper::hasPhpDoc($code));
    }

    public function testHasPhpDocAcceptsASemiReservedMethodName(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("/** d */\npublic function list() {}"));
        $this->assertFalse(CodeHelper::hasPhpDoc("/** d */\n\$f = function () {};"));
    }

    public function testHasPhpDocUsesTheSameTagRuleAsTheOtherMethods(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("\$t = '<?php';\n/** d */\nfunction f() {}"));
        $this->assertFalse(CodeHelper::hasPhpDoc("<div>/** d */ function f() {}</div>"));
    }

    public function testCountMethodParametersDropsSegmentsWithOnlyComments(): void
    {
        $this->assertSame(1, CodeHelper::countMethodParameters("function f(\n    \$a,\n    // \$b,\n)"));
        $this->assertSame(0, CodeHelper::countMethodParameters('function f(/* none */)'));
        $this->assertSame(1, CodeHelper::countMethodParameters('function f($a, /* $b */)'));
        $this->assertSame(['$a /* first */', '$b'], CodeHelper::extractMethodParameters('function f($a /* first */, $b)'));
    }

    public function testHasPhpDocDoesNotTakeACallForATypedProperty(): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc("/** @var Foo \$x */\nfoo(\$x);", 'property'));
        $this->assertFalse(CodeHelper::hasPhpDoc("/** @var Foo \$x */\n(\$x);", 'property'));
        $this->assertTrue(CodeHelper::hasPhpDoc("/** d */\nprivate null|(A&B) \$x;", 'property'));
    }

    public function testHasPhpDocRejectsADeclarationCutOffBeforeItsName(): void
    {
        $this->assertFalse(CodeHelper::hasPhpDoc("/** d */\nprivate ?int", 'property'));
        $this->assertFalse(CodeHelper::hasPhpDoc("/** d */\nfinal class", 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc("/** d */\npublic function", 'method'));
        $this->assertFalse(CodeHelper::hasPhpDoc('/** d */', 'method'));
    }

    /**
     * A fragment is PHP unless it starts as a file or template: a `<?php` that starts a line
     * further down, here inside a heredoc or a string, does not make the text before it markup.
     */
    public function testATagStartingALineInsideAFragmentDoesNotMakeItATemplate(): void
    {
        $stub = "/** Make the stub. */\npublic function stub(): string\n{\n    if (\$this->force) {}\n\n"
            ."    return <<<'PHP'\n    <?php\n    namespace App;\n    PHP;\n}";

        $this->assertTrue(CodeHelper::hasPhpDoc($stub));
        $this->assertSame(2, CodeHelper::calculateComplexity($stub));
        $this->assertStringNotContainsString('/** Make', CodeHelper::normalizeCode($stub));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) {}\n\$s = '\n<?php\n';"));
    }

    /**
     * Markup with no PHP tag is inline HTML: nothing in it is a comment or a string.
     */
    public function testNormalizeCodeLeavesMarkupWithoutATagAlone(): void
    {
        $this->assertSame('<style>#main { color: red }</style>', CodeHelper::normalizeCode('<style>#main { color: red }</style>'));
        $this->assertSame('<a href=#top>Top // x</a>', CodeHelper::normalizeCode('<a href=#top>Top // x</a>'));
        $this->assertSame('<p>a</p> <?php $x = 1; ?>', CodeHelper::normalizeCode("<p>a</p>\n<?php \$x = 1; // c\n?>"));
        $this->assertNotSame(
            100.0,
            CodeHelper::calculateSimilarity('<style>#main { color: red }</style>', '<style>#side { color: blue }</style>')
        );
        $this->assertSame(1, CodeHelper::calculateComplexity('<p>if (a) || b ?: c</p>'));
    }

    /**
     * A nullable type's `?` is not a ternary, wherever the type sits (#220).
     */
    public function testCalculateComplexityDoesNotCountANullableTypeAsATernary(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('function f(?int $a): int { return 1; }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('function f(): ?int { return null; }'));
        $this->assertSame(1, CodeHelper::calculateComplexity("class A {\n    private ?Foo \$p = null;\n    public function b(): Foo { return \$x; }\n}"));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(#[Attr] ?\Foo\Bar $a, ?array ...$rest) {} }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { const ?int X = null; public static ?self $i = null; }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public private(set) ?int $x = null; }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('$f = function (?int $a, int|null $b): ?int { return $a; };'));
        $this->assertSame(1, CodeHelper::calculateComplexity('$f = fn(?int $a, ?Foo $b): ?int => $a;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$f = fn(?int $a): ?int => $a ? 1 : 2;'));
    }

    /**
     * The `?` of a nullsafe `?->` is not a ternary, even with a `:` later on the line (#220).
     */
    public function testCalculateComplexityDoesNotCountANullsafeOperatorAsATernary(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('$u = $x?->name; $y = Foo::bar();'));
        $this->assertSame(1, CodeHelper::calculateComplexity('$u = $x?->profile?->address?->city(); $y = Foo::bar();'));
    }

    /**
     * An enum's `case` is a member, not a branch; a switch's `case` still is, also inside an
     * enum's method (#221).
     */
    public function testCalculateComplexityDoesNotCountAnEnumCase(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('enum Suit { case Hearts; case Spades; }'));
        $this->assertSame(1, CodeHelper::calculateComplexity("enum Suit: string implements HasLabel { case Hearts = 'H'; case Spades = 'S'; }"));

        $enum = 'enum Suit { case Hearts; case Spades;'
            .' public function label(): string { switch ($this) { case self::Hearts: return "h"; case self::Spades: return "s"; } }'
            .' const Wild = self::Spades; }';
        $this->assertSame(3, CodeHelper::calculateComplexity($enum));
    }

    /**
     * A decision keyword used as a name, a method, a static method, a declared method or
     * constant, or a named argument, is not a decision point (#221).
     */
    public function testCalculateComplexityDoesNotCountAKeywordUsedAsAName(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('User::factory()->for($team)->create();'));
        $this->assertSame(1, CodeHelper::calculateComplexity('$q?->if($a)->while($b)->and($c)->or($d)->match($e);'));
        $this->assertSame(1, CodeHelper::calculateComplexity('Foo::for($a); Foo::foreach($b); Foo::case(); Foo::match($c); Foo::or();'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function for() {} public function &if() {} const CATCH = 1; }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('f(for: 1, if: $b, while: 3);'));
    }

    /**
     * Every ternary counts, two on one line included.
     */
    public function testCalculateComplexityCountsEveryTernaryOnALine(): void
    {
        $this->assertSame(3, CodeHelper::calculateComplexity('$a = $b ? 1 : 2; $c = $d ? 3 : 4;'));
        $this->assertSame(3, CodeHelper::calculateComplexity('$a = $b ? ($c ? 1 : 2) : 3;'));
        $this->assertSame(3, CodeHelper::calculateComplexity('$a = $b ?: $c ?: 3;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = $b instanceof static ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = f() ? Foo::X : B;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = $b[0] ? FOO : BAR;'));
    }

    /**
     * The `?` of an open tag on the same line is not a ternary.
     */
    public function testCalculateComplexityDoesNotCountAnOpenTagAsATernary(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('<?php $x = Foo::bar();'));
        $this->assertSame(1, CodeHelper::calculateComplexity('<div><?= Foo::bar() ?></div>'));
    }

    /**
     * The `and` and `or` keywords count like `&&` and `||`; `xor` evaluates both sides and
     * does not.
     */
    public function testCalculateComplexityCountsTheLogicalKeywords(): void
    {
        $this->assertSame(4, CodeHelper::calculateComplexity('if ($a and $b or $c) {}'));
        $this->assertSame(4, CodeHelper::calculateComplexity('if ($a AND $b OR $c) {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity('if ($a xor $b) {}'));
    }

    /**
     * Each match arm but `default` counts once, as a switch `case` does, however many
     * conditions it lists; a comma or `=>` inside an arm does not start another.
     */
    public function testCalculateComplexityCountsMatchArms(): void
    {
        $this->assertSame(3, CodeHelper::calculateComplexity("\$r = match(\$x) { 1 => 'a', 2 => 'b', default => 'c' };"));
        $this->assertSame(3, CodeHelper::calculateComplexity("\$r = match(\$x) {\n    1, 2 => 'a',\n    3 => 'b',\n};"));
        $this->assertSame(3, CodeHelper::calculateComplexity('$r = match(true) { $a => f(1, 2), default => [1 => 2, 3 => 4], $b => fn($y) => $y };'));
        $this->assertSame(3, CodeHelper::calculateComplexity('$r = match($x) { 1 => $a ? 2 : 3, default => 4 };'));
        $this->assertSame(5, CodeHelper::calculateComplexity('$r = match(match($x) { 1 => 2, default => 3 }) { 2 => 4, 3 => match($y) { default => 5, 6 => 7 } };'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$r = match(f(function () { return 1; })) { 1 => function () { return [2]; }, default => 3 };'));
        $this->assertSame(1, CodeHelper::calculateComplexity('$r = match($x) { default => 1 };'));
    }

    /**
     * A `case` inside a closure, or in the alternative switch syntax, still counts; a brace
     * in an interpolated string or an attribute does not upset which construct owns a `case`.
     */
    public function testCalculateComplexityCountsSwitchCasesInsideNestedConstructs(): void
    {
        $this->assertSame(4, CodeHelper::calculateComplexity('switch ($x) { case 1: $f = function () { if ($a) {} }; break; case 2: break; }'));
        $this->assertSame(3, CodeHelper::calculateComplexity("switch (\$x):\n    case 1: break;\n    case 2: break;\nendswitch;"));
        $this->assertSame(2, CodeHelper::calculateComplexity('enum E { #[Attr([1])] case A; public function f() { return "{$this->a} ${b}" ?? 1; } case B; }'));
    }

    /**
     * Counts that were already right stay so.
     */
    public function testCalculateComplexityKeepsTheBasicCounts(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity('$a ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a ?: 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a ?? 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a ??= 2;'));
        $this->assertSame(3, CodeHelper::calculateComplexity('switch ($x) { case 1: break; case 2: break; default: break; }'));
        $this->assertSame(2, CodeHelper::calculateComplexity('foreach ($a as $b) {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity('for ($i = 0; $i < 3; $i++) {}'));
        $this->assertSame(4, CodeHelper::calculateComplexity('if ($a && $b || $c) {}'));
        $this->assertSame(3, CodeHelper::calculateComplexity('do { if ($a) {} } while ($b);'));
        $this->assertSame(3, CodeHelper::calculateComplexity('try {} catch (A $e) {} catch (B $e) {} finally {}'));
        $this->assertSame(1, CodeHelper::calculateComplexity('}} if'.'_x();'));
    }

    /**
     * A piece of string text that reads `?`, `,`, `(`, `)` or `]` is not punctuation.
     */
    public function testCalculateComplexityIgnoresPunctuationInsideInterpolatedStrings(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('$u = "{$base}?{$query}";'));
        $this->assertSame(1, CodeHelper::calculateComplexity('$u = "$base?$query";'));
        $this->assertSame(1, CodeHelper::calculateComplexity("\$u = <<<EOT\n{\$a}?{\$b}\nEOT;\n"));
        $this->assertSame(1, CodeHelper::calculateComplexity("\$u = `{\$a}?{\$b}`;"));
        $this->assertSame(2, CodeHelper::calculateComplexity('$r = match(true) { $a => "{$x},{$y}", default => \'z\' };'));
        $this->assertSame(3, CodeHelper::calculateComplexity('$r = match($t) { \'a\' => "x ({$i})", \'b\' => "y ({$i})", default => \'z\' };'));
        $this->assertSame(1, CodeHelper::calculateComplexity('enum E { case A; public function f() { return "{$this->name})"; } case B; }'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$s = "$a[0] {$b}{" ?? "]";'));
    }

    /**
     * A shebang line or a UTF-8 byte order mark before the open tag does not hide it.
     */
    public function testCalculateComplexityHonoursAnOpenTagAfterAShebangOrBom(): void
    {
        $bom = chr(0xEF).chr(0xBB).chr(0xBF);

        $this->assertSame(2, CodeHelper::calculateComplexity("#!/usr/bin/env php\n<?php\nif (\$a) {}\n"));
        $this->assertSame(2, CodeHelper::calculateComplexity($bom.'<?php if ($a) {} ?>'));
        $this->assertSame(2, CodeHelper::calculateComplexity($bom."#!/usr/bin/env php\n<?php if (\$a) {}"));
    }

    /**
     * A keyword naming an enum case, a constant or a trait alias is not a decision point;
     * `case match (...)` in a switch is still a case and a match.
     */
    public function testCalculateComplexityDoesNotCountAKeywordNamingAMember(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity("enum Op: string { case AND = 'and'; case OR = 'or'; }"));
        $this->assertSame(2, CodeHelper::calculateComplexity('enum Kw { case MATCH; public function f() { yield 1 => 2; if ($a) {} } }'));
        $this->assertSame(1, CodeHelper::calculateComplexity("class A { const AND = 'and', OR = 'or'; }"));
        $this->assertSame(1, CodeHelper::calculateComplexity("class A { const string OR = 'or'; }"));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { use T { T::x as for; if as protected y; } }'));
        $this->assertSame(3, CodeHelper::calculateComplexity('switch ($x) { case match ($y) { 1 => 2, default => 3 }: break; }'));
    }

    /**
     * The `?` of a nullable by-reference parameter after a modifier or an attribute is a type.
     */
    public function testCalculateComplexityDoesNotCountANullableByReferenceParameter(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(private ?Foo &$a) {} }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('function f(#[A] ?int &$a) {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $a[0] ? FOO &$b : 2;'));
    }

    /**
     * Input that opens with a bare `<?` is read as PHP reads it, as hasPhpDoc() does since #219:
     * PHP code when short_open_tag is on, inline HTML when it is off.
     */
    public function testCalculateComplexityReadsAShortOpenTagAsPhpDoes(): void
    {
        $expected = filter_var(ini_get('short_open_tag'), FILTER_VALIDATE_BOOLEAN) ? 2 : 1;

        $this->assertSame($expected, CodeHelper::calculateComplexity('<? if ($a) {} ?>'));
    }

    /**
     * A class constant or property named like a modifier (`Modifiers::PUBLIC`) is an operand:
     * the `?` after it is a ternary.
     */
    public function testCalculateComplexityCountsATernaryAfterAConstantNamedLikeAModifier(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = $m & Modifiers::PUBLIC ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = $v === Visibility::PRIVATE ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = Foo::PROTECTED ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = Foo::READONLY ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = Foo::VAR ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = Foo::CONST ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = $o->public ? 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$a = $o?->private ? 1 : 2;'));
    }

    /**
     * A keyword naming a trait alias after a modifier is not a decision point.
     */
    public function testCalculateComplexityDoesNotCountAKeywordAliasAfterAModifier(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { use T { T::for as public if; } }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { use T { T::x as final for; } }'));
    }

    /**
     * A leading byte order mark is dropped before a tagless fragment too, and a `#` comment
     * line that is not followed by an open tag stays a comment.
     */
    public function testCalculateComplexityReadsAFragmentAfterABomOrAHashComment(): void
    {
        $bom = chr(0xEF).chr(0xBB).chr(0xBF);

        $this->assertSame(2, CodeHelper::calculateComplexity($bom.'if ($a) {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity("#!important\nif (\$a) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("#!/usr/bin/env php\n  <?php if (\$a) {}"));
        $this->assertSame(1, CodeHelper::calculateComplexity('#!/usr/bin/env php'));
    }

    /**
     * Only calculateComplexity() looks past a shebang or byte order mark: hasPhpDoc() and
     * normalizeCode() read such input as they always have.
     */
    public function testAShebangOrBomDoesNotChangeHowOtherMethodsReadInput(): void
    {
        $bom = chr(0xEF).chr(0xBB).chr(0xBF);
        $markup = "#! note\n<b>bold</b> /** D */ function f() {}";
        $script = "#!/usr/bin/env php\n<?php /** D */ function f() {}";

        $this->assertTrue(CodeHelper::hasPhpDoc($markup));
        $this->assertSame('<b>bold</b> function f() {}', CodeHelper::normalizeCode($markup));
        $this->assertTrue(CodeHelper::hasPhpDoc($script));
        $this->assertSame('<?php function f() {}', CodeHelper::normalizeCode($script));
        $this->assertTrue(CodeHelper::hasPhpDoc($bom.$script));
        $this->assertSame($bom.' <?php function f() {}', CodeHelper::normalizeCode($bom.$script));
    }

    /**
     * A `#!` line before markup is dropped as it is before an open tag.
     */
    public function testCalculateComplexityReadsMarkupAfterAShebang(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("#!/usr/bin/env php\n<div><?php if (\$a) {} ?></div>"));
        $this->assertSame(2, CodeHelper::calculateComplexity("#!/x\n<!DOCTYPE html><?php if (\$a) {} ?>"));
        $this->assertSame(2, CodeHelper::calculateComplexity("#!important\nif (\$a) {}"));
    }

    /**
     * In a fragment, an open tag after leading text lexes as `<`, `?` and `php` or `=`; that
     * `?` is not a ternary. A `?` after a real `<` comparison still is.
     */
    public function testCalculateComplexityDoesNotCountAnOpenTagAfterLeadingTextAsATernary(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("Title\n<?php if (\$a) {} ?>"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Title\n<?PHP if (\$a) {} ?>"));
        $this->assertSame(1, CodeHelper::calculateComplexity('Title <?= $a ?>'));
        $this->assertSame(2, CodeHelper::calculateComplexity("Report\n<?php echo \$a ?: 'x'; ?>"));
        $this->assertSame(2, CodeHelper::calculateComplexity('$x = $a < $b ? $c : $d;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$x = $a < PHP ? $c : $d;'));
    }

    /**
     * Leading text with an apostrophe before an open tag is the text of a template, not the
     * start of a string that swallows the PHP after it (#222).
     */
    public function testHasPhpDocReadsATemplateWhoseLeadingTextHasAnApostrophe(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("It's <?php /** d */ function f() {} ?>"));
    }

    public function testCalculateComplexityReadsATemplateWhoseLeadingLineHasAnApostrophe(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("Don't panic\n<?php if (\$a) { } ?>"));
    }

    public function testCalculateComplexityReadsATemplateWhoseLeadingTextOnTheTagsLineHasAnApostrophe(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("Don't panic <?php if (\$a) {} ?>"));
    }

    /**
     * Words in the leading text of a template are not operators (#222).
     */
    public function testCalculateComplexityDoesNotCountWordsInTheLeadingTextOfATemplate(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity('Terms and conditions <?php if ($a) {} ?>'));
    }

    public function testCalculateComplexityDoesNotCountWordsBeforeAnEchoTag(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('Pay now or later <?= $a ?>'));
    }

    /**
     * A bare `<?` after leading text makes the input a template, read as PHP reads it: the tag
     * opens PHP when short_open_tag is on, and is inline HTML when it is off. Either way the
     * `<`, `?` and the PHP after it are not code.
     */
    public function testCalculateComplexityReadsABareShortTagAfterLeadingTextAsPhpDoes(): void
    {
        $expected = filter_var(ini_get('short_open_tag'), FILTER_VALIDATE_BOOLEAN) ? 2 : 1;

        $this->assertSame($expected, CodeHelper::calculateComplexity('Title <? if ($a) {} ?>'));
    }

    /**
     * An open tag right after a `<`, which the fragment reading lexes as `<<` and `?`.
     */
    public function testCalculateComplexityReadsAnOpenTagRightAfterALessThanSign(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity('Title<<?php if ($a) {} ?>'));
    }

    /**
     * A fragment cut out of the middle of a string starts inside it: the quote that closes the
     * string does not open one that swallows the code after it (#223).
     */
    public function testNormalizeCodeReadsAFragmentThatStartsInsideAString(): void
    {
        $this->assertSame("bar', \$x = 1;", CodeHelper::normalizeCode("  bar',\n// note\n\$x = 1;"));
    }

    /**
     * A fragment cut out of the middle of a docblock, with an apostrophe in it (#223).
     */
    public function testCalculateComplexityReadsAFragmentThatStartsInsideADocblock(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity(" * Don't call this\n */\npublic function f() { if (\$a) {} }"));
    }

    /**
     * Each kind of start: a double-quoted string, interpolated or not, and a block comment,
     * which is stripped with the rest of the comment.
     */
    public function testNormalizeCodeReadsAFragmentThatStartsInsideADoubleQuotedStringOrAComment(): void
    {
        $this->assertSame('bar", $x = 1;', CodeHelper::normalizeCode("  bar\",\n// note\n\$x = 1;"));
        $this->assertSame('{$a} bar", $x = 1;', CodeHelper::normalizeCode("  {\$a} bar\",\n// note\n\$x = 1;"));

        $docblock = " * Don't, it's\n */\n\$a = 1;\n\$b = 2;";
        $this->assertSame('$a = 1; $b = 2;', CodeHelper::normalizeCode($docblock));
        $this->assertSame(1, CodeHelper::calculateComplexity($docblock));

        // Its only quote escaped, the input cannot start inside a `'` string.
        $this->assertSame('it'.chr(92)."'s", CodeHelper::normalizeCode('x */ it'.chr(92)."'s"));
    }

    /**
     * A fragment with nothing in it that PHP could not have keeps the fragment reading, even
     * when it might be the tail of a docblock: here the only quote is escaped, so the reading
     * ends in a string cut off at the end, which a fragment may.
     */
    public function testAFragmentEndingInAStringItCannotCloseKeepsTheFragmentReading(): void
    {
        $escaped = ' * Use '.chr(92)."'x".chr(92)."' here\n */\n\$a = 1;";

        $this->assertSame('* Use '.chr(92)."'x".chr(92)."' here */ \$a = 1;", CodeHelper::normalizeCode($escaped));
    }

    /**
     * What the start-inside readings do not change: a clean fragment, a template that opens
     * with its tag, a stub whose heredoc holds a `<?php` line (closed or cut off, which leaves
     * the rest inside it), and a fragment cut off inside a string or comment at its end rather
     * than its start.
     */
    public function testFragmentReadingsKeepTheirMeaningWhereTheStartIsUnambiguous(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc('<?php /** d */ function f() {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity('<?php if ($a) {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity("\$s = <<<EOT\n<?php if (\$a) {}\nEOT;\nif (\$b) {}"));
        $this->assertSame(1, CodeHelper::calculateComplexity("\$s = <<<EOT\n<?php if (\$a) {}\nif (\$b) {}"));
        $this->assertSame('$x = 1;', CodeHelper::normalizeCode("// note\n\$x = 1;"));
        $this->assertSame("\$a = 1; \$s = 'abc", CodeHelper::normalizeCode("\$a = 1; // x\n\$s = 'abc"));
        $this->assertSame('$a = 1; $s = "abc $x', CodeHelper::normalizeCode("\$a = 1; // x\n\$s = \"abc \$x"));
        $this->assertSame('$a = 1;', CodeHelper::normalizeCode("\$a = 1; /* x\n'y"));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) {} \$s = 'it"));
        $this->assertSame(
            "\$sql = \"SELECT * FROM t WHERE a = ?\"; \$x = \"y.\";",
            CodeHelper::normalizeCode("\$sql = \"SELECT *\nFROM t\nWHERE a = ?\";\n// c\n\$x = \"y.\";")
        );
    }

    /**
     * normalizeCode() reads a template with leading text as calculateComplexity() does, and
     * takes off only what it put in front.
     */
    public function testNormalizeCodeReadsATemplateWhoseLeadingTextHasAnApostrophe(): void
    {
        $this->assertSame("It's <?php \$a = 1; ?>", CodeHelper::normalizeCode("It's <?php // c\n\$a = 1; ?>"));
        $this->assertSame("Don't <?php \$a = 1; ?>", CodeHelper::normalizeCode("Don't\n<?php /* c */\$a = 1; ?>"));
    }

    /**
     * A `*` + `/` lexed as code is never PHP, so a reading that leaves one there is wrong: the
     * tail of a docblock with an apostrophe in it starts inside the comment, not inside a
     * string that the apostrophe closes.
     */
    public function testNormalizeCodeDropsTheTextOfADocblockAFragmentStartsInside(): void
    {
        $code = " * Don't call this\n */\npublic function f() { if (\$a) {} }";

        $this->assertSame('public function f() { if ($a) {} }', CodeHelper::normalizeCode($code));
        $this->assertSame(2, CodeHelper::calculateComplexity($code));
    }

    /**
     * With no quote in it, a fragment whose only flaw is a `*` + `/` in code starts inside a
     * comment too.
     */
    public function testNormalizeCodeReadsAFragmentWithACommentCloserInCodeAsStartingInsideTheComment(): void
    {
        $this->assertSame('$a = 1;', CodeHelper::normalizeCode("x */ \$a = 1; // c"));
        $this->assertSame('$a = 1;', CodeHelper::normalizeCode("*/\n\$a = 1;"));
    }

    /**
     * A `*` + `/` inside a string or comment is not lexed as code and changes nothing.
     */
    public function testACommentCloserInsideAStringOrCommentLeavesAFragmentClean(): void
    {
        $this->assertSame("\$s = '*/'; \$x = 1;", CodeHelper::normalizeCode("\$s = '*/'; // c\n\$x = 1;"));
        $this->assertSame('$x = 1;', CodeHelper::normalizeCode("// a */ b\n\$x = 1;"));
        $this->assertSame(2, CodeHelper::calculateComplexity("\$s = \"*/\"; if (\$a) {}"));
    }

    /**
     * A fragment cut from inside a string has some of the string before its closing quote, so
     * a quote that opens the input (`'abc def`) is not read as closing an empty string.
     */
    public function testAQuoteThatOpensAFragmentStillOpensAString(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity("'SELECT * FROM t WHERE a and b"));
        $this->assertSame(1, CodeHelper::calculateComplexity("  \"if (\$a) {} and b"));
        $this->assertSame("'abc def", CodeHelper::normalizeCode("'abc def"));
    }

    /**
     * An open tag inside a string or comment that the fragment is cut off in, as in a stub, is
     * text: the code before it stays code.
     */
    public function testAnOpenTagInAStringOrCommentCutOffAtTheEndKeepsAFragment(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) { \$stub = '<?php\nnamespace App;"));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) { \$stub = \"<?php\nnamespace App;"));
        $this->assertSame("\$a = 1; \$s = '<?php echo 1;", CodeHelper::normalizeCode("\$a = 1; // x\n\$s = '<?php echo 1;"));
        $this->assertSame('$a = 1; $s = "<?php echo 1;', CodeHelper::normalizeCode("\$a = 1; // x\n\$s = \"<?php echo 1;"));
        $this->assertSame(2, CodeHelper::calculateComplexity("\$a = 1; // x\nif (\$b) {} /* see <?php docs"));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) { \$s = '<?xml version=\"1.0\"?>\n<root>"));
    }

    /**
     * A long string cut off at the end is not outweighed by a short closed one before it.
     */
    public function testALongStringCutOffAtTheEndKeepsAFragment(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("\$a = 'x'; if (\$b) { \$c = 'Please log in or sign up to continue and then try again"));
        $this->assertSame(2, CodeHelper::calculateComplexity("\$a = \"x\"; if (\$b) { \$c = \"Please log in or sign up to continue and then try again"));
        $this->assertSame(
            "\$a = 'x'; \$c = 'This is a long message that was cut off right here ok",
            CodeHelper::normalizeCode("\$a = 'x'; // note\n\$c = 'This is a long message that was cut off right here ok")
        );
        $this->assertSame(
            '$a = "x"; $c = "This is a long message that was cut off right here ok',
            CodeHelper::normalizeCode("\$a = \"x\"; // note\n\$c = \"This is a long message that was cut off right here ok")
        );
    }

    /**
     * A bare `<?` after leading text with an apostrophe is read as PHP reads it: inline HTML
     * when short_open_tag is off, a tag when it is on.
     */
    public function testCalculateComplexityReadsABareShortTagAfterAnApostropheAsPhpDoes(): void
    {
        $expected = filter_var(ini_get('short_open_tag'), FILTER_VALIDATE_BOOLEAN) ? 2 : 1;

        $this->assertSame($expected, CodeHelper::calculateComplexity("Don't panic <? if (\$a) {} ?>"));
    }

    /**
     * A `*` right before a comment is an operator, not the end of a comment.
     */
    public function testAMultiplicationBeforeACommentIsNotACommentCloser(): void
    {
        $this->assertSame(3, CodeHelper::calculateComplexity("if (\$a) { \$y = \$b*/* c */\$d; \$s = 'x'; if (\$c) {} }"));
        $this->assertSame(3, CodeHelper::calculateComplexity("if (\$a) { \$y = \$b**/* e */2; \$s = \"x\"; if (\$c) {} }"));
    }

    /**
     * Fragments that start inside a string or a docblock, whatever the length of the head and
     * whatever strings follow (#223).
     */
    public function testFragmentsThatStartInsideAStringOrADocblock(): void
    {
        $this->assertSame("bar', \$x = 'abc';", CodeHelper::normalizeCode("  bar',\n// note\n\$x = 'abc';"));
        $this->assertSame(
            "the quick brown fox jumps over the lazy dog', \$x = 1;",
            CodeHelper::normalizeCode("  the quick brown fox jumps over the lazy dog',\n// note\n\$x = 1;")
        );
        $this->assertSame(2, CodeHelper::calculateComplexity(" * Don't call this\n */\npublic function f() { if (\$a) { return 'x'; } }"));
        $this->assertSame("ünïcödé — bar', \$x = 1;", CodeHelper::normalizeCode("  ünïcödé — bar',\n// note\n\$x = 1;"));
        $this->assertSame(
            "public function f() { return 'a'; }",
            CodeHelper::normalizeCode(" * @return string it's\n */\npublic function f() { return 'a'; }")
        );
    }

    /**
     * A template with apostrophes after its PHP as well as before it (#222).
     */
    public function testTemplatesWithApostrophesOnBothSidesOfTheirPhp(): void
    {
        $this->assertTrue(CodeHelper::hasPhpDoc("It's <?php /** d */ function f() {} ?> That's all"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Don't panic\n<?php if (\$a) { } ?>\nIt's fine"));
        $this->assertSame(2, CodeHelper::calculateComplexity("It's <?php if (\$a) {} ?> and it's done"));
        $this->assertSame(2, CodeHelper::calculateComplexity('He said "hi {$name} <?php if ($a) {} ?>'));
    }

    /**
     * A `//` or `#` in the leading text of a template would comment out its tag up to the
     * `?>`; the input is a template when the text before the comment is no PHP (`See https`,
     * two names side by side). `Issue #5 <?php … ?>` is valid PHP as it stands and keeps that
     * reading, and a tag in a comment with no `?>` after it is a mention.
     */
    public function testATemplateWhoseLeadingTextHoldsALineComment(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity('See https://example.com <?php if ($a) {} ?>'));
        $this->assertSame('See https://example.com <?php if ($a) {} ?>', CodeHelper::normalizeCode('See https://example.com <?php if ($a) {} ?>'));
        $this->assertSame(1, CodeHelper::calculateComplexity('Issue #5 <?php if ($a) {} ?>'));
        $this->assertSame('$x = 1;', CodeHelper::normalizeCode('$x = 1; // use <?php here'));
    }

    /**
     * The comment a fragment might start inside ends at the first `*` + `/`; when the input
     * opens a comment of its own before that, the closer is that comment's, and the reading
     * would swallow the code before it.
     */
    public function testAFragmentDoesNotStartInsideACommentWhoseCloserBelongsToALaterOne(): void
    {
        $code = "urn 'a';\n}\nif (\$b) {}\n/** Doc */\nfunction f() {}";

        $this->assertSame(2, CodeHelper::calculateComplexity($code));
        $this->assertTrue(CodeHelper::hasPhpDoc($code));
        $this->assertSame("urn 'a'; } if (\$b) {} function f() {}", CodeHelper::normalizeCode($code));
        $this->assertSame(40.54, CodeHelper::calculateSimilarity($code, 'function f() {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity("Say \"hi\" to {\$name}\nEOT;\nif (\$a) {}\n/** Doc */\nfunction f() {}"));
        $this->assertTrue(CodeHelper::hasPhpDoc("Usage \"foo\"\n\$x = 1; // note\n/** Doc */\nfunction f() {}"));
    }

    /**
     * Between start-inside readings with as many line breaks in strings, the one whose string
     * or comment closes first wins: here the docblock tail, not a string from its `'` on.
     */
    public function testTheStartInsideReadingThatClosesFirstWinsATie(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity(" */\n\$s = 'run {x ? y : z}\n{w}';"));
        $this->assertSame(1, CodeHelper::calculateComplexity(" */\nprotected \$signature = 'app:sync\n {--force : if set, or not}';"));
        $this->assertSame("\$s = 'run {a} {b // c}'; \$x = 1;", CodeHelper::normalizeCode(" */\n\$s = 'run {a}\n{b // c}'; \$x = 1;"));
    }

    /**
     * An open tag in a string opened after a word reads as a template only when the fragment
     * cannot start inside a string or comment instead: here it starts inside a string, and
     * the tag is in a string of its own.
     */
    public function testAStartInsideReadingOutranksATagInAStringAfterAWord(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity("php';\n\$code = \"<?php if (\$a) {} if (\$b) {}\";\n\$x = 1;"));
    }

    /**
     * Valid PHP keeps its reading: a `?>` ends a line comment holding a tag, and a string may
     * follow `)` (`if ($d) 'x';`).
     */
    public function testValidPhpWithATagInALineCommentOrAStringAfterAParenthesisKeepsItsReading(): void
    {
        $this->assertSame(3, CodeHelper::calculateComplexity("if (\$a) {} // see <?php docs ?>\n<p><?php if (\$b) {} ?></p>"));
        $this->assertSame('$x = 1; ?> <p>Hi</p>', CodeHelper::normalizeCode("\$x = 1; // see <?= \$y ?>\n<p>Hi</p>"));
        $this->assertSame(3, CodeHelper::calculateComplexity("if (\$d) '<?php echo 1;'; if (\$b) {}"));
    }

    /**
     * Prose with a single apostrophe and no PHP in it keeps the fragment reading: a fragment
     * that starts inside a string has statements after its closing quote.
     */
    public function testProseWithAnApostropheAndNoStatementsKeepsTheFragmentReading(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity("Don't use if statements or loops here."));
        $this->assertSame(1, CodeHelper::calculateComplexity("     * Get the class name of the given parameter's type, if possible.\n     *\n"));
        $this->assertSame(1, CodeHelper::calculateComplexity(" * (c) Colin O'Dell <colinodell@gmail.com>\n *\n * For the full copyright and license information, please view the LICENSE\n"));
        $this->assertSame(1, CodeHelper::calculateComplexity("    |\n    | This key is utilized by Laravel's encryption services and should be set\n"));
        $this->assertSame(
            "application's actual behavior. ## Tenant Isolation Assert the status code",
            CodeHelper::normalizeCode("application's actual behavior.\n\n## Tenant Isolation\n\nAssert the status code")
        );
    }

    /**
     * A tag lexed as code only after the fragment reading has already broken at a quote is
     * evidence of a shifted quote, not of a template: the start-inside reading is tried first.
     */
    public function testAStartInsideReadingIsTriedBeforeATagLexedAfterTheFirstBreak(): void
    {
        $bs = chr(92);
        $code = "n</div>{$bs}n\"],\n    'raw' => [\"<div>{$bs}n<?php{$bs}n    {$bs}\$s = 1;{$bs}n?>{$bs}n\"],\n    \$y = \$x ?? null;";
        $this->assertSame(2, CodeHelper::calculateComplexity($code));

        $stub = "ello world';\n\$stub = '<?php return [];';\n// note\nif (\$x) {}";
        $this->assertSame("ello world'; \$stub = '<?php return [];'; if (\$x) {}", CodeHelper::normalizeCode($stub));
        $this->assertSame(2, CodeHelper::calculateComplexity($stub));
    }

    /**
     * A string cut off at the end is no evidence against a reading, so its line breaks do not
     * count: the docblock tail wins over a string from the head's `'`.
     */
    public function testLineBreaksInAStringCutOffAtTheEndDoNotCount(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity(
            "     */\n    protected \$signature = 'db:seed\n                    {class? : The class name of the root seeder}\n                    {--database= : The database con"
        ));
    }

    /**
     * A start-inside reading that makes code of prose, with two words side by side, is out:
     * here the `'` start would read a closed multi-line string as code and beat the docblock
     * tail on line breaks.
     */
    public function testAStartInsideReadingThatMakesCodeOfProseIsOut(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity(
            "     */\n    protected \$signature = 'make:interface\n                    {name : The name of the interface}\n"
            ."                    {--f|force : Create the interface even if the interface already exists}';\n\n"
        ));
        $this->assertTrue(CodeHelper::hasPhpDoc(
            "     * @var string\n     */\n    protected \$signature = 'model:prune\n                                {--model=* : Class names of the models to be pruned}\n"
            ."                                {--pretend : Display the number of prunable records found instead of deleting them}';\n\n    /**\n",
            'function'
        ));
        $this->assertSame(1, CodeHelper::calculateComplexity(
            "     *   this handler's multi handle. The eager, wait, and required modes are\n     *   request options, not handler options; Multiplexing::NONE is also\n"
        ));
    }

    public function testAFragmentStartsInsideADocblockWithAnApostropheAfterAKeyword(): void
    {
        $code = " * Returns the class's name\n */\npublic function f() { if (\$a) {} }";

        $this->assertSame(2, CodeHelper::calculateComplexity($code));
        $this->assertSame('public function f() { if ($a) {} }', CodeHelper::normalizeCode($code));
        $this->assertSame(2, CodeHelper::calculateComplexity(" * Use an array's keys\n */\nif (\$a) {}"));
    }

    /**
     * A quote before a `b` opens a string with a binary prefix (`b' => …`), which after another
     * string is no PHP either (#285).
     */
    public function testAStringOpenedWithABinaryPrefixAfterAnOperandIsNoPhp(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("  world.', 'b' => \$c ? 1 : 2];"));
        $this->assertSame(2, CodeHelper::calculateComplexity("  world.', 'B' => \$c ? 1 : 2];"));
        $this->assertSame(2, CodeHelper::calculateComplexity("  world\", 'b' => \$c ? 1 : 2];"));
    }

    /**
     * A stub cut off inside a string at its end keeps the fragment reading, also when the text
     * of that string would read as code.
     */
    public function testAStringCutOffAtTheEndWhoseTextReadsAsCodeKeepsTheFragment(): void
    {
        $this->assertSame('if ($a) { $css = \'.foo { b: c; } // d', CodeHelper::normalizeCode('if ($a) { $css = \'.foo { b: c; } // d'));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) { \$out .= ');"));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) { \$x = implode(', ', \$b); \$y = ';"));
        $this->assertSame(1, CodeHelper::calculateComplexity("return '; if (\$a) {}"));
        $this->assertSame(1, CodeHelper::calculateComplexity("echo \"; if (\$a) {}"));
        $this->assertSame(1, CodeHelper::calculateComplexity("foo('); if (\$a) {}"));
        $this->assertSame(1, CodeHelper::calculateComplexity('$x = `ls; if ($a) {}'));
        $this->assertSame("FOO.'.a { b: c; } // d", CodeHelper::normalizeCode("FOO.'.a { b: c; } // d"));
        $this->assertSame("message: '.a { b: c; } // d", CodeHelper::normalizeCode("message: '.a { b: c; } // d"));
        $this->assertSame("FOO . '; url(http://x.y/z", CodeHelper::normalizeCode("FOO . '; url(http://x.y/z"));
        $this->assertSame("name: 'function() { return 1; } // js", CodeHelper::normalizeCode("name: 'function() { return 1; } // js"));
        $this->assertSame("FOO . ') { // c", CodeHelper::normalizeCode("FOO . ') { // c"));
        $this->assertSame(1, CodeHelper::calculateComplexity('FOO.";?'));
    }

    /**
     * A keyword cut at the start leaves a word before another (`w Foo(`, `eturn 1`), which is
     * no sign of prose, whatever the strings after it hold.
     */
    public function testAKeywordCutBeforeANameKeepsTheFragment(): void
    {
        $code = "w Foo(\sprintf('Invalid \"#%s\" color.', \$x));\nif (\$a) {}";
        $this->assertSame("w Foo(\sprintf('Invalid \"#%s\" color.', \$x)); if (\$a) {}", CodeHelper::normalizeCode($code));
        $this->assertSame(2, CodeHelper::calculateComplexity($code));

        $this->assertSame("eturn 1; \$x = ['.', ';", CodeHelper::normalizeCode("eturn 1; // c\n\$x = ['.', ';"));
        $this->assertSame("ublic function f() { return ';'; }", CodeHelper::normalizeCode("ublic function f() { return ';'; } // c"));
    }

    /**
     * Two words side by side do not move the start when no other reading is better: the code
     * after them is closed as it stands, and is not once the start is inside a string.
     */
    public function testTwoWordsSideBySideKeepTheFragmentReadingWhenNoOtherIsClean(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("foo bar; \$x = '*/'; if (\$a) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("foo bar; \$x = ['.', '/']; if (\$a) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("foo bar(';'); if (\$a) {}"));
        $this->assertSame('$a = 1; foo bar', CodeHelper::normalizeCode("\$a = 1; // c\nfoo bar"));
    }

    /**
     * Keywords next to names and strings where PHP allows them.
     */
    public function testKeywordsNextToNamesAndStringsInValidPhpKeepTheReading(): void
    {
        $this->assertSame('const int ARRAY = 1; const string CLASS_NAME = "a";', CodeHelper::normalizeCode("const int ARRAY = 1; // it's\nconst string CLASS_NAME = \"a\";"));
        $this->assertSame("function f(Foo \$x = ';') {}", CodeHelper::normalizeCode("function f(Foo \$x = ';') {} // '"));
        $this->assertSame("\$y * foo(';');", CodeHelper::normalizeCode("\$y * foo(';'); // '"));
        $this->assertSame("const int NEW = 1; \$x = '; ';", CodeHelper::normalizeCode("const int NEW = 1; \$x = '; '; // '"));
        $this->assertSame(2, CodeHelper::calculateComplexity("if (\$a) return 'x'; echo 'y'; throw 'z';"));
        $this->assertSame(2, CodeHelper::calculateComplexity("#[A] public function f(int \$a) { if (\$a) {} } // it's"));
        $this->assertSame('* $b + 1;', CodeHelper::normalizeCode(" * \$b /* note\n * more\n */ + 1;"));
    }

    /**
     * Lines that start with `*` up to a `*` + `/` on a line of its own are the tail of a
     * docblock whatever its text holds: a comment opener, an unpaired quote or backtick, a
     * glob (#286).
     */
    public function testTheTailOfADocblockMayHoldACommentOpenerABacktickOrAGlob(): void
    {
        $function = 'function f() { if ($a) {} }';

        foreach ([
            ' * Ignore files matching "vendor/*".',
            ' * ```',
            " * ```php\n * \$x = 'a';\n * ```\n *\n * It's `x",
            ' * see /* nested',
            ' * Matches app/**/*.php files',
            " * Matches '**/foo' and \"**/*.js\"",
            "\n     * Ignore \"vendor/*\".\r\n     * More",
            ' * "quoted',
            " * Don't use \"vendor/*\".",
            " * Class's \"vendor/*\".",
        ] as $text) {
            $code = "{$text}\n */\n{$function}";
            $this->assertSame($function, CodeHelper::normalizeCode($code), $code);
            $this->assertSame(2, CodeHelper::calculateComplexity($code), $code);
            $this->assertTrue(CodeHelper::hasPhpDoc("{$text}\n */\n\$x;\n/** D */\n{$function}"), $code);
        }

        $this->assertSame('$x = 1;', CodeHelper::normalizeCode(" * see /* nested\n */\n\$x = 1;"));
        $this->assertSame('#[A] function f() {}', CodeHelper::normalizeCode(" * see /* nested\n */\n#[A]\nfunction f() {}"));
        $this->assertSame('return $x;', CodeHelper::normalizeCode(" * see /* nested\n **/\nreturn \$x;"));

        $this->assertSame('$x = 1;', CodeHelper::normalizeCode(" ** see /* nested\n */\n\$x = 1;"));
        $this->assertSame("\$x = foo 'bar';", CodeHelper::normalizeCode(" */\n\$x = foo 'bar'; // c"));

        // A closer further on in its line may be in a string cut off at the end.
        $this->assertSame('* $b . "a */ c', CodeHelper::normalizeCode('* $b . "a */ c'));

        // A line that does not start with `*` belongs to no docblock.
        $this->assertSame('foo bar baz; $x = 1;', CodeHelper::normalizeCode("foo bar baz; /* c\n */\n\$x = 1;"));

        // The first closer ends the docblock, and code follows it on its line.
        $this->assertSame('public $x; function f() {}', CodeHelper::normalizeCode(" * It's x */ public \$x; /**\n * D\n */\nfunction f() {}"));
    }

    /**
     * A keyword cut at the start (`turn` of `return`) before a string holding an open tag is
     * the one thing wrong with the fragment: it is no template (#288).
     */
    public function testAKeywordCutBeforeAStringHoldingAnOpenTagKeepsTheFragment(): void
    {
        $rest = ";\n}\n\n/** Doc */\npublic function f() { if (\$a) {} }";

        foreach (["'<?php echo 1; ?>'", '"<?php echo {$x}; ?>"', '"<?= 1 ?>"'] as $string) {
            $this->assertTrue(CodeHelper::hasPhpDoc('turn '.$string.$rest), $string);
            $this->assertSame(2, CodeHelper::calculateComplexity('turn '.$string.$rest), $string);
            $this->assertSame("turn {$string}; } public function f() { if (\$a) {} }", CodeHelper::normalizeCode('turn '.$string.$rest));
        }

        // A keyword names a typed constant: nothing else is wrong.
        $this->assertSame(1, CodeHelper::calculateComplexity("turn '<?php if (\$a) {} ?>';\nconst int ARRAY = 1;"));
    }

    /**
     * Prose with an apostrophe stays a template: the string its apostrophes make is followed
     * by prose, or by no code at all, or never closes.
     */
    public function testProseWithApostrophesAroundAnOpenTagStaysATemplate(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("Dogs' <?php if (\$a) {} ?> and cats'"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Dogs' <?php if (\$a) {} ?> and cats' food; {x}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("It's <?php if (\$a) {} ?> <b class='{{ x }}'>"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Don't <?php if (\$a) { echo ''; } ?>"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Note: Users '<?php if (\$a) {} ?>'; {x}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("\$x '<?php if (\$a) {} ?>'; {x}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Dogs' <?php if (\$a) {} ?> cats' 'x'; {y}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Dogs' <?php if (\$a) {} ?> cats'! {y}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Dogs' <?php if (\$a) {} ?>'; \$x = 'y"));
        $this->assertSame(2, CodeHelper::calculateComplexity("Dogs' <?php if (\$a) {} ?>'; \$x = \"y"));
        $this->assertSame(2, CodeHelper::calculateComplexity("He said \"<?php if (\$a) {} ?>\"; {x}"));
    }

    /**
     * A fragment cut inside a `//` comment has words side by side and then code, whose quotes
     * further down do not close a string the fragment starts inside: that string's head would
     * run over a line break.
     */
    public function testWordsOfALineCommentDoNotMakeAQuoteOnALaterLineCloseAString(): void
    {
        $bs = chr(92);

        foreach (["\n", "\r\n", "\r"] as $eol) {
            $code = "strip the quotes here{$eol}if (\$a) {}{$eol}\$v = str_replace('{$bs}'', '', \$v);";
            $this->assertSame(2, CodeHelper::calculateComplexity($code), bin2hex($eol));

            $code = " no-op patterns{$eol}if (\$a) {}{$eol}\$x = preg_match('/[\"{$bs}']/', \$b);{$eol}if (\$b) {}";
            $this->assertSame(3, CodeHelper::calculateComplexity($code), bin2hex($eol));
        }

        $this->assertTrue(CodeHelper::hasPhpDoc(
            "ment about the thing\n/** Doc */\npublic function f() { return addcslashes(\$x, '{$bs}'{$bs}{$bs}'); }"
        ));

        // A closer in a string further down ends no comment either.
        $this->assertSame(3, CodeHelper::calculateComplexity("see the note here\nif (\$a) {}\nif (\$b) {}\n\$x = \"*/; f(); /*\";"));

        // The comment ends in a quote, and the code after it starts with a keyword.
        $this->assertSame(2, CodeHelper::calculateComplexity("r compose\"\nforeach (\$a as \$b) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("r compose'\nif (\$a) {}"));
    }

    /**
     * Quotes in a `//` comment and in the code after it pair up across the lines between. A
     * fragment cut inside that comment does not start inside a string, though its quotes
     * close when read so.
     */
    public function testQuotesOfALineCommentDoNotPairUpWithThoseOfLaterLines(): void
    {
        $code = "string separators (\"=\", \"&\") and literal plus signs (\"+\") within the\n"
            ."    throw new E('must not start with two slashes \"//\"');\n}\nif (\$a) {} // c";
        $this->assertStringEndsWith("within the throw new E('must not start with two slashes \"//\"'); } if (\$a) {}", CodeHelper::normalizeCode($code));
        $this->assertSame(3, CodeHelper::calculateComplexity($code)); // the comment's `and` counts

        $bs = chr(92);
        foreach (["call the foo(';'); // old", "split the line on (';') here", "split the line, ';' first", "old code = ';'; here"] as $text) {
            foreach (["\n", "\r\n", "\r"] as $eol) {
                $this->assertSame(2, CodeHelper::calculateComplexity("{$text}{$eol}if (\$a) {}{$eol}\$x = '{$bs}'';"), $text.bin2hex($eol));
            }
        }
    }

    /**
     * Each keyword that starts something is a sign of text after a word, and so is the quote
     * after one that no string follows: the lines that start with `*` are a docblock's (#285).
     */
    public function testEachKeywordOfProseMarksTheTailOfADocblock(): void
    {
        $noStringAfter = [
            'if', 'for', 'foreach', 'while', 'switch', 'try', 'function', 'class', 'interface', 'trait', 'namespace', 'use',
            'public', 'protected', 'private', 'static', 'abstract', 'final', 'readonly', 'var', 'const', 'default',
            '#[', 'new', 'array', 'list', 'isset', 'empty', 'callable',
        ];

        foreach ([...$noStringAfter, 'return', 'echo', 'throw', 'case', 'do', 'else'] as $keyword) {
            $this->assertSame('$x = 1;', CodeHelper::normalizeCode(" * The {$keyword} /* x\n */\n\$x = 1;"), $keyword);
        }

        foreach ($noStringAfter as $keyword) {
            $this->assertSame('$x = 1;', CodeHelper::normalizeCode(" * {$keyword}'s x\n */\n\$x = 1;"), $keyword);
        }

        $this->assertSame('$x = 1;', CodeHelper::normalizeCode(" * Done! /* x\n */\n\$x = 1;"));
    }

    /**
     * A name cut at a digit (`64_encode(`) lexes as a number and a name, which together are the
     * one word at the start: no sign of prose, nor is the name after it.
     */
    public function testANameCutAtADigitKeepsTheFragment(): void
    {
        $this->assertSame("64_encode( 'x');", CodeHelper::normalizeCode("64_encode(// */\n'x');"));
        $this->assertSame("64_encode('/*' );", CodeHelper::normalizeCode("64_encode('/*'// */\n);"));

        foreach (['64_encode', '5Hash', '2e5foo', '0x1fName', '0b1x', '1_000a', '8_encode', '7Zip\Foo', '2if', '8é'] as $name) {
            $this->assertSame("{$name}(\$x); if (\$a) {}", CodeHelper::normalizeCode("{$name}(\$x); // see */\nif (\$a) {}"));
            $this->assertSame("{$name}('}'); if (\$a) {}", CodeHelper::normalizeCode("{$name}('}'); // the users'\nif (\$a) {}"));
        }

        foreach (['8b', '0x1fName', '2e5foo'] as $type) {
            $this->assertSame("{$type} NAME = ';';", CodeHelper::normalizeCode("{$type} NAME = ';'; // the users'"));
        }

        // The digit may stand alone, before a `\`, or before a variable or constant name.
        $this->assertSame('7\Foo($x); if ($a) {}', CodeHelper::normalizeCode("7\\Foo(\$x); // see */\nif (\$a) {}"));
        $this->assertSame("7\\Uri('//'.\$host); \$x = '.';", CodeHelper::normalizeCode("7\\Uri('//'.\$host); \$x = '.';"));
        $this->assertSame('8 $x) {} if ($a) {}', CodeHelper::normalizeCode("8 \$x) {} // see */\nif (\$a) {}"));
        $this->assertSame("2 NAME = ';'; if (\$a) {}", CodeHelper::normalizeCode("2 NAME = ';'; // the users'\nif (\$a) {}"));
    }

    /**
     * When the fragment reading is broken, the words of a comment after the closing quote rule
     * out no start inside the string, though one is a keyword or a `!` follows one.
     */
    public function testAKeywordInTheTextAfterAClosingQuoteDoesNotRuleOutTheStartInsideAString(): void
    {
        foreach (['use the class', 'works!', "class 'x';", '2 * int $y;'] as $text) {
            $code = "bar', {$text}\n\$x = 1; // c\nif (\$a) {}";
            $this->assertSame(2, CodeHelper::calculateComplexity($code), $text);
            $this->assertSame("bar', {$text} \$x = 1; if (\$a) {}", CodeHelper::normalizeCode($code));
        }

        $this->assertTrue(CodeHelper::hasPhpDoc("ew\" for anonymous class\nif (\$a) {}\n\$x = \"b\";\n/** D */\nfunction f() {}"));
    }

    /**
     * A fragment cut inside a string at or before a `*` + `/` in it starts inside that string,
     * not in a docblock, when the string closes after the `*` + `/`.
     */
    public function testACommentCloserInsideAStringIsNoDocblockTail(): void
    {
        foreach (["*/';", "*/5');", "*/\", \$x);", " * @var string\n */\n  ')];", " * Don't\n */\nclass Foo\";"] as $text) {
            $code = "{$text} // c\nfunction f() { return \$a ? '1' : \"2\"; } // d";
            $kept = (string) preg_replace('/\s+/', ' ', trim($text));

            $this->assertSame("{$kept} function f() { return \$a ? '1' : \"2\"; }", CodeHelper::normalizeCode($code));
            $this->assertSame(2, CodeHelper::calculateComplexity($code), $code);
            $this->assertTrue(CodeHelper::hasPhpDoc("{$text}\n/** D */\nfunction f() { return '1'.\"2\"; }"), $code);
        }

        // The strings after a docblock do not make it one.
        $this->assertSame("\$x = [';', ';'];", CodeHelper::normalizeCode(" * Text\n */\n\$x = [';', ';']; // c"));
        $this->assertSame("\$x = [';', ';'];", CodeHelper::normalizeCode(" * Don't\n */\n\$x = [';', ';']; // c"));
    }

    /**
     * Words side by side are no sign of a string: a `const` or an open tag cut in the middle
     * leaves them in valid PHP too.
     */
    public function testACutConstOrOpenTagKeepsTheFragment(): void
    {
        $this->assertSame("st ?string A = ';'; if (\$a) {}", CodeHelper::normalizeCode("st ?string A = ';'; // the users'\nif (\$a) {}"));
        $this->assertSame("nst string A = '#^-\"?(?<f>[^\"]+)#'; if (\$a) {}", CodeHelper::normalizeCode("nst string A = '#^-\"?(?<f>[^\"]+)#';\nif (\$a) {}"));
        $this->assertSame('?php namespace Foo; if ($b) {}', CodeHelper::normalizeCode("?php namespace Foo; // see */\nif (\$b) {}"));
    }

    /**
     * Words side by side in a fragment that leaves a string open at its end are the text of a
     * string the fragment starts inside, when that string closes on the first line and all the
     * rest is PHP (#285).
     */
    public function testAFragmentStartsInsideAStringOfPlainWords(): void
    {
        $bs = chr(92);

        foreach (["ile was not found.'", 'ile was not found."', "he file isn{$bs}'t found.'", "he {$bs}\"file{$bs}\" was not found.\""] as $text) {
            foreach (["\n", "\r\n", "\r"] as $eol) {
                $code = "{$text}, 404); // c{$eol}if (\$a) {}";
                $this->assertSame("{$text}, 404); if (\$a) {}", CodeHelper::normalizeCode($code), bin2hex($eol));
                $this->assertSame(2, CodeHelper::calculateComplexity($code), $text.bin2hex($eol));
                $this->assertTrue(CodeHelper::hasPhpDoc("{$text}, 404);{$eol}/** D */{$eol}function f() {}"), $text.bin2hex($eol));
            }
        }
    }

    /**
     * Words side by side and an open end are not enough: the string must close on the first
     * line, have text in it, and not be that of a docblock's tail.
     */
    public function testWordsBeforeAStringCutOffAtTheEndKeepTheFragmentReading(): void
    {
        $bs = chr(92);

        // The quote is on a later line: the words are those of a comment.
        $this->assertSame(2, CodeHelper::calculateComplexity("strip words here\nif (\$a) {}\n\$v = '; \$y = 1;"));
        $this->assertSame(2, CodeHelper::calculateComplexity("strip words here\nif (\$a) {}\n\$v = \"; \$y = 1;"));
        $this->assertSame(
            "of the ('x {$bs}\" y \$v = \"; \$y = 1; // c",
            CodeHelper::normalizeCode("of the ('x {$bs}\" y\n\$v = \"; \$y = 1; // c")
        );

        // The quote opens the input.
        $this->assertSame("\"; 'x \" b c '; // z", CodeHelper::normalizeCode("\"; 'x \" b c '; // z"));

        // The words are those of a docblock at the end of a class.
        $this->assertSame('} if ($a) {}', CodeHelper::normalizeCode(" * The foo bar.' /* x\n */\n}\nif (\$a) {} // c"));

        // What follows the string is no PHP, or has no statement.
        $this->assertSame("The foo class's own name; // c", CodeHelper::normalizeCode("The foo class's own name; // c"));
        $this->assertSame("The foo class's // c", CodeHelper::normalizeCode("The foo class's // c"));
    }

    /**
     * A fragment cut from inside a heredoc or nowdoc starts in its body, which runs up to the
     * line its label is on (#287).
     */
    public function testAFragmentStartsInsideAHeredoc(): void
    {
        foreach ([";\n", ");\n", "\n);\n", "\n    , 1);\n", ", 1);\n", "\n];\n", "];\n", " . 'x';\n", "\n;\n"] as $after) {
            foreach (["\n", "\r\n", "\r"] as $eol) {
                foreach (["  It's text", "  A \"quoted\" word, a `tick, it's <b>bold</b>"] as $text) {
                    $head = str_replace("\n", $eol, "{$text}\n  if (\$z) {} and so on\n  EOT{$after}");
                    $kept = trim((string) preg_replace('/\s+/', ' ', $head));
                    $label = $text.bin2hex($eol.$after);

                    $this->assertSame(2, CodeHelper::calculateComplexity("{$head}if (\$a) {}"), $label);
                    $this->assertSame("{$kept} if (\$a) {}", CodeHelper::normalizeCode("{$head}if (\$a) {} // c"), $label);
                    $this->assertTrue(CodeHelper::hasPhpDoc("{$head}/** D */{$eol}function f() {}"), $label);
                    $this->assertFalse(CodeHelper::hasPhpDoc("  /** D */ function f() {}{$eol}{$head}"), $label);
                }
            }
        }
    }

    /**
     * A word on a line of its own is the label of a heredoc only in capitals, and not when the
     * heredoc opens in the fragment itself.
     */
    public function testALineThatLooksLikeAHeredocLabelIsNotAlwaysOne(): void
    {
        $this->assertSame('return; if ($a) {}', CodeHelper::normalizeCode("ment, don't\nreturn;\nif (\$a) {}"));

        foreach (['EOT', '"EOT"', "'EOT'", ' EOT'] as $opener) {
            $this->assertSame(
                "\$s = <<<{$opener} x EOT; if (\$a) {}",
                CodeHelper::normalizeCode("ment, don't\n\$s = <<<{$opener}\nx\nEOT;\nif (\$a) {}")
            );
        }

        // A constant on a line of its own.
        $code = "\$x = [\n    FOO,\n    BAR\n];\n\$y = \$a ??\nBAZ;";
        $this->assertSame(2, CodeHelper::calculateComplexity($code));
        $this->assertSame('$x = [ FOO, BAR ]; $y = $a ?? BAZ;', CodeHelper::normalizeCode($code));
        $this->assertSame('$x = [ FOO, ]; if ($a) {}', CodeHelper::normalizeCode("ment, don't\n\$x = [\nFOO,\n];\nif (\$a) {}"));
    }

    /**
     * A constant alone on its line, where the code before it goes on, is no heredoc label: the
     * fragment starts inside a comment.
     */
    public function testAConstantAloneOnItsLineIsNoHeredocLabel(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("the \"x\" flag\n\$y = f(\$a ?? 1,\n    FOO\n);"));
        $this->assertSame(2, CodeHelper::calculateComplexity("se `foo` here\n\$x = json_encode(\n    \$a ?? 1,\n    JSON_PRETTY_PRINT\n);\n"));
        $this->assertSame(2, CodeHelper::calculateComplexity("ment, don't care\n\$x = json_encode(\n    \$a ?? 1,\n    JSON_PRETTY_PRINT\n);\n"));
        $this->assertTrue(CodeHelper::hasPhpDoc("the \"x\" flag\n/** D */\nfunction f() { return g(1,\n    FOO\n); }"));

        foreach (['f(', '[', '$b |', '$b &&', '$b =', "['k' =>", '$b ??'] as $before) {
            foreach (["\n", "\r\n", "\r"] as $eol) {
                $code = "ment, don't care{$eol}if (\$a) {}{$eol}{$before}{$eol}  FOO;";
                $this->assertSame(
                    "if (\$a) {} {$before} FOO;",
                    CodeHelper::normalizeCode($code),
                    $before.bin2hex($eol)
                );
            }
        }

        // A heredoc of markup, with nothing else wrong.
        $this->assertSame(
            'it</return> # 1 HELP ); if ($a) {}',
            CodeHelper::normalizeCode("it</return>\n# 1\nHELP\n );\nif (\$a) {} // c")
        );

        // After the tail of a docblock it is code.
        $this->assertSame('BAR; $x = 1;', CodeHelper::normalizeCode(" * The foo bar </b> /* x\n */\nBAR;\n\$x = 1; // c"));

        // On the first line, or after a `>`, such a character may well be text.
        $this->assertSame("It's a, EOT; if (\$a) {}", CodeHelper::normalizeCode("It's a,\nEOT;\nif (\$a) {}"));
        $this->assertSame("Don't <b>x</b> EOT; if (\$a) {}", CodeHelper::normalizeCode("Don't\n<b>x</b>\nEOT;\nif (\$a) {}"));
    }

    /**
     * A `</` in HTML further on says nothing about where a fragment starts, unless that is
     * inside a quoted attribute.
     */
    public function testAClosingTagFurtherOnLeavesTheStartOfAFragmentAlone(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("white',\n 'b' => \$x ? 'c' : 'd',\n];\n@endphp\n<b>{{ \$y }}</b>"));
        $this->assertSame('Name</label> <script> foo();', CodeHelper::normalizeCode("Name</label>\n<script>\nfoo();"));
    }

    /**
     * A keyword cut at the start puts a word beside the next one, which is no sign of a string
     * of words, though the fragment is cut off in a string at its end.
     */
    public function testAKeywordCutBeforeANameAndAStringCutOffAtTheEndKeepTheFragment(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity("eturn foo('; if (\$a) {}"));
        $this->assertSame(1, CodeHelper::calculateComplexity("eturn preg_match('/{.*?}/"));
        $this->assertSame(1, CodeHelper::calculateComplexity('eturn foo("; if ($a) {}'));
    }

    /**
     * A quote after any number of backslashes opens the input too.
     */
    public function testAQuoteAfterSeveralBackslashesOpensTheInput(): void
    {
        $quote = str_repeat(chr(92), 3)."'";

        $this->assertSame(
            "{$quote}, 'a' => \$a ? 1 : 2]; if (\$b) {}",
            CodeHelper::normalizeCode("{$quote}, 'a' => \$a ? 1 : 2];\nif (\$b) {}")
        );
    }

    /**
     * A fragment cut from inside a `//` or `#` comment starts in it, and its first line is
     * text (#287).
     */
    public function testAFragmentStartsInsideALineComment(): void
    {
        foreach (["ment here, don't care", "ment: the user's `name", '/ a "quoted" 5" word', "don't see <b>x</b> here", 'run `ls` first'] as $text) {
            foreach (["\n", "\r\n", "\r"] as $eol) {
                $label = $text.bin2hex($eol);
                $this->assertSame(2, CodeHelper::calculateComplexity("{$text}{$eol}if (\$a) {}"), $label);
                $this->assertSame('if ($a) {}', CodeHelper::normalizeCode("{$text}{$eol}if (\$a) {} // c"), $label);
                $this->assertTrue(CodeHelper::hasPhpDoc("{$text}{$eol}/** D */{$eol}function f() {}"), $label);
            }
        }
    }

    /**
     * Text of a template with HTML or Blade echoes after it is no `//` comment before PHP.
     */
    public function testTextBeforeHtmlOrBladeIsNoLineComment(): void
    {
        $this->assertSame("Don't panic <p>{{ \$x }}</p>", CodeHelper::normalizeCode("Don't panic\n<p>{{ \$x }}</p>"));
        $this->assertSame("Don't panic {!! f(\$x) !!}", CodeHelper::normalizeCode("Don't panic\n{!! f(\$x) !!}"));
        $this->assertSame("Don't panic <p>\$x;</p>", CodeHelper::normalizeCode("Don't panic\n<p>\$x;</p>"));

        $attribute = "btn\"\n   id=\"x\">\n  {{ \$head ?? '' }}\n</a>";
        $this->assertSame("btn\" id=\"x\"> {{ \$head ?? '' }} </a>", CodeHelper::normalizeCode($attribute));
        $this->assertSame(1, CodeHelper::calculateComplexity($attribute));

        $this->assertSame(1, CodeHelper::calculateComplexity("You can't\n{{ \$a ?? '' }}"));
        $this->assertSame(1, CodeHelper::calculateComplexity("Don't panic\n@foreach (\$a as \$b)\n  <li>{{ \$b }}</li>\n@endforeach"));
    }

    /**
     * HTML or Blade echoes on the comment's own line, or in the strings and comments of the PHP
     * after it, do not make it a template.
     */
    public function testALineCommentBeforePhpWhoseStringsHoldMarkupIsStillOne(): void
    {
        $code = "ment, don't use <b>{{ \$x }}</b> {!! here\n\$a = '<p>{{ x }}</p>'; \$b = \"see this {\$a}{{ y }}<i>{{\$a}} {!! \$a !!}</i>\"; // </b> {{ y }}\nif (\$a) { { \$c = ! ! \$b; } }";

        $this->assertSame(2, CodeHelper::calculateComplexity($code));
        $this->assertSame(
            "\$a = '<p>{{ x }}</p>'; \$b = \"see this {\$a}{{ y }}<i>{{\$a}} {!! \$a !!}</i>\"; if (\$a) { { \$c = ! ! \$b; } }",
            CodeHelper::normalizeCode($code)
        );

        // Markup after the PHP says nothing against a start inside a command.
        $this->assertSame('ls -la`; if ($a) {} @endphp <b>x</b>', CodeHelper::normalizeCode("ls -la`; if (\$a) {} // c\n@endphp\n<b>x</b>"));
    }

    /**
     * A keyword cut at the start before a backtick command keeps its line, as before a string.
     */
    public function testAKeywordCutBeforeABacktickCommandKeepsTheFragment(): void
    {
        $this->assertSame('turn `ls $x`; if ($a) {}', CodeHelper::normalizeCode("turn `ls \$x`;\nif (\$a) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("cho `ls` ?: 'x';\nfoo();"));
    }

    /**
     * The `>` of `->`, `?->` or `=>` ends no HTML tag, so a string before one is no attribute.
     */
    public function testAnArrowAfterAStringDoesNotMakeItAnAttribute(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("\$x = \$r[\"a\"]->b ? 1 : 2;\n@endphp\n<b>{{ \$y }}</b>"));

        foreach (['$u["x"]->name;', '$u["x"]?->name;', '$x, "a" => $b;'] as $line) {
            $this->assertSame("{$line} @endphp <b>x</b>", CodeHelper::normalizeCode("{$line} // note\n@endphp\n<b>x</b>"), $line);
        }
    }

    /**
     * A comparison or a ternary after `"key"]` ends no HTML tag either, while a tag does that
     * has further attributes.
     */
    public function testAComparisonAfterAStringDoesNotMakeItAnAttribute(): void
    {
        $blade = "\n@endphp\n<b>{{ \$y }}</b>";

        foreach ([
            'if ($u["n"] > 1) { $y = 1; }' => 2,
            'if ($u["n"]>1) { $y = 1; }' => 2,
            'if (count($u["n"]) > 1) { $y = $b ?? 1; }' => 3,
            'if (count($u["n"])>1) { $y = $b ?? 1; }' => 3,
            '$x = $r["a"] >= 1 ? 1 : 2;' => 2,
            '$x = $r["a"]>=1 ? 1 : 2;' => 2,
            'if ("a" . B>=$c) { $y = 1; }' => 2,
        ] as $line => $complexity) {
            $this->assertSame($complexity, CodeHelper::calculateComplexity("{$line} // note{$blade}"), $line);
            $this->assertSame("{$line} @endphp <b>{{ \$y }}</b>", CodeHelper::normalizeCode("{$line} // note{$blade}"), $line);
        }

        foreach (['1">', 'btn" id="x">', "btn\" id='x' disabled>", 'btn"/>', 'btn" x-data="{ a: [1] }">'] as $tag) {
            $this->assertSame(1, CodeHelper::calculateComplexity("{$tag}\n  {{ \$a ?? '' }}\n</a>"), $tag);
        }
    }

    /**
     * An attribute in the markup of a heredoc is followed by the label and PHP, which is read
     * also when the fragment ends inside a later string.
     */
    public function testAnAttributeInAHeredocLeavesThePhpAfterItWhenTheEndIsOpen(): void
    {
        $code = "btn\">\n  <b>x</b>\nHTML;\n\$z = \$b ?? 1; // c\n\$y = 'b";
        $this->assertSame(2, CodeHelper::calculateComplexity($code));
        $this->assertSame("btn\"> <b>x</b> HTML; \$z = \$b ?? 1; \$y = 'b", CodeHelper::normalizeCode($code));

        $code = "mx-2\">\n  <b>x</b>\n</div>\nHTML;\n/** D */\nfunction f() { if (\$a) {} return 'b";
        $this->assertSame(2, CodeHelper::calculateComplexity($code));
        $this->assertTrue(CodeHelper::hasPhpDoc($code));

        // With a closed end, and with the label as an argument.
        $this->assertSame(
            'btn"> <b>x</b> HTML; if ($a) {}',
            CodeHelper::normalizeCode("btn\">\n  <b>x</b>\nHTML;\nif (\$a) {} // c")
        );
        $this->assertSame(2, CodeHelper::calculateComplexity("btn\">\n  <b>x</b>\nHTML, \$b ?? 1);\n\$y = 'b"));
    }

    /**
     * A close tag ends a `//` comment, so a first line that holds one is not text up to its end.
     */
    public function testALineWithACloseTagIsNoLineComment(): void
    {
        $code = "don`t ?>\n<b>x</b>\n<?php if (\$a) {}";

        $this->assertSame('don`t ?> <b>x</b> <?php if ($a) {}', CodeHelper::normalizeCode($code));
        $this->assertSame(2, CodeHelper::calculateComplexity($code));
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function firstLinesThatAreNoLineCommentProvider(): array
    {
        return [
            // #335: the first line opens a heredoc or nowdoc, whose body follows.
            'a nowdoc opened in an array' => [
                "input' => [<<<'PHP'\n  \$x = f(\$a) ? 1 : 2;\nPHP],\n",
                1,
                "input' => [<<<'PHP' \$x = f(\$a) ? 1 : 2; PHP],",
            ],
            'a nowdoc opened as an argument, cut off' => [
                "ame', <<<'PHP'\n  if (\$a) {}\n  ",
                1,
                "ame', <<<'PHP' if (\$a) {}",
            ],
            // #337: prose before a lone word, code on the first line, or markup after it.
            'prose before a lone name' => ["Don't panic.\nRelax;", 1, "Don't panic. Relax;"],
            'a concatenation' => ["1.':'.(\$a ? 1 : 2);\nif (\$b) {}", 3, "1.':'.(\$a ? 1 : 2); if (\$b) {}"],
            'prose before Blade directives' => ["You can't\n@php\n\$x = \$a ?? 1;\n@endphp", 1, "You can't @php \$x = \$a ?? 1; @endphp"],
            'prose before indented Blade directives' => ["You can't\n  \t@php\n  \$x = \$a ?? 1;\n  \t@endphp", 1, "You can't @php \$x = \$a ?? 1; @endphp"],
            'markup before a word that closes a bracket' => [
                "text of <b>it's</b>\nrequirement);\n\$x = 1; // c",
                1,
                "text of <b>it's</b> requirement); \$x = 1; // c",
            ],
            'braces and variables' => ["if (\$a ?? 1) { \$x = \$y 'z'; }\nfoo();", 3, "if (\$a ?? 1) { \$x = \$y 'z'; } foo();"],
        ];
    }

    /**
     * A first line that opens a heredoc (#335), or reads as code, or whose rest is no PHP of its
     * own (#337), is no `//` comment's tail: the fragment reads as it did before that reading.
     */
    #[DataProvider('firstLinesThatAreNoLineCommentProvider')]
    public function testAFirstLineThatOpensAHeredocOrReadsAsCodeIsNoLineComment(string $code, int $complexity, string $normalized): void
    {
        $this->assertSame($complexity, CodeHelper::calculateComplexity($code));
        $this->assertSame($normalized, CodeHelper::normalizeCode($code));
    }

    /**
     * A first line of prose before PHP of its own is still a `//` comment's tail, and one that
     * closes a string is still read as the string's tail.
     */
    public function testAFirstLineOfProseBeforePhpIsStillALineComment(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity("don't care\nif (\$a) {}"));
        $this->assertSame('if ($a) {}', CodeHelper::normalizeCode("don't care\nif (\$a) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("ile was not found.', 404);\nif (\$a) {}"));
    }

    /**
     * A comment inside an array or a closure argument is followed by the `]`, `)` or `}` that
     * ends what the cut started inside, which closes nothing the fragment opened: it is still
     * a `//` comment's tail.
     */
    public function testALineCommentInsideAnArrayOrClosureIsStillOne(): void
    {
        $code = "r each of the view's engines.\n    foreach (\$a as \$e) { if (\$e) {} }\n});";
        $this->assertSame(3, CodeHelper::calculateComplexity($code));
        $this->assertSame('foreach ($a as $e) { if ($e) {} } });', CodeHelper::normalizeCode($code));

        $code = "don't change\n    'b' => \$x ?: 2,\n];";
        $this->assertSame(2, CodeHelper::calculateComplexity($code));
        $this->assertSame("'b' => \$x ?: 2, ];", CodeHelper::normalizeCode($code));

        $this->assertTrue(CodeHelper::hasPhpDoc("r each of the view's engines.\n    /** Doc */\n    function f() {}\n});", 'function'));

        // A constant PHP has, before the `)` that ends an argument list, is no word of text.
        $this->assertSame('null); if ($a) {}', CodeHelper::normalizeCode("don't care\n    null);\nif (\$a) {}"));
    }

    /**
     * A fragment cut from inside a backtick command starts in it: a backtick right after an
     * operand opens no command (#287).
     */
    public function testAFragmentStartsInsideABacktickCommand(): void
    {
        foreach (['ls -la`', "ls\n  'a'`", 'ls $dir[0]`', 'ls $dir`'] as $text) {
            $kept = (string) preg_replace('/\s+/', ' ', $text);
            $this->assertSame(2, CodeHelper::calculateComplexity("{$text}; if (\$a) {}"), $text);
            $this->assertSame("{$kept}; if (\$a) {}", CodeHelper::normalizeCode("{$text}; if (\$a) {} // c"), $text);
            $this->assertTrue(CodeHelper::hasPhpDoc("{$text}; /** D */ function f() {}"), $text);
        }

        // A keyword is no operand: the backtick after it opens a command.
        $this->assertSame('class`; // z', CodeHelper::normalizeCode('class`; // z'));

        // A backtick that closes a command, or is text of a string.
        $this->assertSame(2, CodeHelper::calculateComplexity('$x = `ls $a`; if ($b) {}'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$x = "$a`$b`"; if ($b) {}'));
    }

    /**
     * A fragment cut from inside a quoted HTML attribute is the rest of a template, when a
     * closing tag in it would be code otherwise (#287).
     */
    public function testAFragmentStartsInsideAnHtmlAttribute(): void
    {
        $code = "1\">\n    {{ \$head ?? '' }}\n</head>\n<body>{{ \$slot ?? '' }}";

        $this->assertSame(1, CodeHelper::calculateComplexity($code));
        $this->assertSame("1\"> {{ \$head ?? '' }} </head> <body>{{ \$slot ?? '' }}", CodeHelper::normalizeCode($code));
        $this->assertSame('btn"> # 1 </a> // x', CodeHelper::normalizeCode("btn\">\n# 1\n</a> // x"));
        $this->assertFalse(CodeHelper::hasPhpDoc("btn\" id=\"x\">\n/** D */ function f() {}\n</a>"));

        // No closing tag, or no attribute the input starts in.
        $this->assertSame('x "a">', CodeHelper::normalizeCode('x "a"> // z'));
        $this->assertSame(2, CodeHelper::calculateComplexity('x</b> $y ?? 1'));
        $this->assertSame("x 'a' </b>", CodeHelper::normalizeCode("x 'a' </b> // z"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function templatesCutInsideAnAttributeOrAnEchoProvider(): array
    {
        return [
            // #331: a cut inside a quoted attribute.
            'an attribute with no closing tag after it' => ["btn\">\n {{ \$a ?? '' }}\n"],
            'a space before the end of the tag' => ["btn\" >\n {{ \$a ?? '' }}\n</a>"],
            'a single-quoted attribute' => ["1'>\n  {{ \$head ?? '' }}\n</head>"],
            'a single-quoted attribute with no closing tag' => ["btn'>\n {{ \$a ?? '' }}\n"],
            'a tag before the echo' => ["btn\" >\n  <b>{{ \$a ?? 1 }}"],
            'a directive after the tag' => ["btn\">\n  @if (\$a)\n  - x; y\n  @endif\n"],
            // #336: a cut inside a string in an echo.
            'an echo, then a directive' => ["words in here.') }}</p>\n<p>@if (\$a) {{ \$b ?? 1 }} @endif"],
            'an echo, then an unfinished directive' => ["here to send the email.') }}\n </button>\n @if (\$x"],
            'an echo in an attribute' => ["ssword.request') }}\">\n  {{ __('Forgot your password?') }}\n</a>\n@endif\n\n<x class=\"a"],
            'an unescaped echo' => ["some words') !!}\n <b>{{ \$b ?? 1 }}</b>"],
            'an echo after words and a comma' => ["Sorry, no words.') }}\n <b>{{ \$b ?? 1 }}</b>"],
            'an echo of an array item' => ["key'] }}\n <b>{{ \$b ?? 1 }}</b>"],
            'a double-quoted string in an echo' => ["it's here\") }}\n <b>{{ \$b ?? 1 }}</b>"],
        ];
    }

    /**
     * A template cut inside a quoted attribute whose tag has markup or Blade after it (#331), or
     * inside a string that ends its Blade echo (#336), is text up to its first PHP tag.
     */
    #[DataProvider('templatesCutInsideAnAttributeOrAnEchoProvider')]
    public function testATemplateCutInsideAnAttributeOrAnEchoIsText(string $code): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity($code));
        $this->assertSame(
            trim((string) preg_replace('/\s+/', ' ', $code)).' // x',
            CodeHelper::normalizeCode("{$code} // x")
        );
        $this->assertFalse(CodeHelper::hasPhpDoc("{$code}\n<i>\n/** D */ function f() {}\n</i>"));
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function phpLikeAnAttributeOrAnEchoEndProvider(): array
    {
        $blade = "\n@endphp\n<b>{{ \$y }}</b>";

        return [
            'a comparison' => ['foo" > $b ? 1 : 2; // c', 2, 'foo" > $b ? 1 : 2;'],
            'a comparison before a template' => ["foo\" > \$b ? 1 : 2; // c{$blade}", 2, 'foo" > $b ? 1 : 2; @endphp <b>{{ $y }}</b>'],
            'a comparison with a constant' => ["foo' > BAR ? 1 : 2; // c{$blade}", 2, "foo' > BAR ? 1 : 2; @endphp <b>{{ \$y }}</b>"],
            'a comparison with a string of Blade' => ["foo\" > BAR ? '{{ x }}' : '<b>'; // c", 2, "foo\" > BAR ? '{{ x }}' : '<b>';"],
            'a double arrow' => ["foo' => \$b ? 1 : 2, 'c' => '<b>{{ x }}</b>']; // c", 2, "foo' => \$b ? 1 : 2, 'c' => '<b>{{ x }}</b>'];"],
            'an object arrow' => ["foo')->b(\$c ?? 1, '<b>{{ x }}</b>'); // c", 2, "foo')->b(\$c ?? 1, '<b>{{ x }}</b>');"],
            'a string that builds HTML' => ["btn\">' . (\$a ? 1 : 2) . '</a>'; // c", 2, "btn\">' . (\$a ? 1 : 2) . '</a>';"],
            'a string that builds Blade' => ["btn\">{{ x }}' . (\$a ? 1 : 2) . '</a>'; // c", 2, "btn\">{{ x }}' . (\$a ? 1 : 2) . '</a>';"],
            'Blade in a later heredoc' => ["foo');\n\$x = \$a ?? <<<HTML\n<b>{{ x }}</b>\nHTML;\nif (\$a) {} // c", 3, "foo'); \$x = \$a ?? <<<HTML <b>{{ x }}</b> HTML; if (\$a) {}"],
            'an attribute in a heredoc' => ["btn'>\n  {{ x }}\nHTML;\nif (\$a) {} // c\n\$y = 'b", 2, "btn'> {{ x }} HTML; if (\$a) {} \$y = 'b"],
            'a brace after an interpolation in a heredoc' => ["x']}}\nJSON;\nif (\$a) {} // c", 2, "x']}} JSON; if (\$a) {}"],
            'a brace after an interpolation' => ['x\']}}" . ($a ? "b" : "c"); // c', 2, 'x\']}}" . ($a ? "b" : "c");'],
            'nested matches' => ["x' }}; // c\nif (\$a) {}", 2, "x' }}; if (\$a) {}"],
            'nested matches before a template' => ["x' }};\nif (\$a) {} // c{$blade}", 2, "x' }}; if (\$a) {} @endphp <b>{{ \$y }}</b>"],
            'nested matches in a call' => ["x') }}); // c\nif (\$a) {}", 2, "x') }}); if (\$a) {}"],
            'an unfinished string after an echo in a line comment' => ["x') }} note\nif (\$a) {} // c\n\$y = 'b", 2, "x') }} note if (\$a) {} \$y = 'b"],
            'an echo that ends a line comment' => ["btn\">{{ x }}\nif (\$a) {} // c", 2, 'btn">{{ x }} if ($a) {}'],
            'a string of an echo end' => ["\$x . ' }}'; if (\$a) {} // c", 2, "\$x . ' }}'; if (\$a) {}"],
            'an echo in a line comment' => ["words') }} here\nif (\$a) {} // c", 2, "words') }} here if (\$a) {}"],
            'a tag in a line comment' => ["btn\">{{ x }}</a> here\nif (\$a) {} // c", 2, 'if ($a) {}'],
        ];
    }

    /**
     * PHP that looks like the end of an attribute or of an echo is still read as PHP.
     */
    #[DataProvider('phpLikeAnAttributeOrAnEchoEndProvider')]
    public function testPhpLikeAnAttributeOrAnEchoEndIsNoTemplate(string $code, int $complexity, string $normalized): void
    {
        $this->assertSame($complexity, CodeHelper::calculateComplexity($code));
        $this->assertSame($normalized, CodeHelper::normalizeCode($code));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function phpAfterAHeredocOrAnOpenedStringProvider(): array
    {
        $rest = "\n}\nfunction f() { if (\$a) {} }";

        return [
            // The cut is inside the markup of a heredoc, whose label is in lower case, or has its
            // `;`, `)` or `->` on the next line or right after it, or starts with a non-ASCII letter.
            'an indented label in lower case' => ["btn\">\n    {{ \$slot }}\n        blade;\n    }\n\n    public function f() { return \$a ? 1 : 2; }\n}"],
            'a single-quoted attribute' => ["btn'>\n  {{ \$slot }}\n</div>\nblade;{$rest}"],
            'a space before the end of the tag' => ["btn\" >\n  {{ \$slot }}\n</div>\nblade;{$rest}"],
            'an echo' => ["Save') }}\n</div>\nblade;{$rest}"],
            'a label in lower case as an argument' => ["btn\">\n    {{ \$slot }}\n        blade, \$a ? 1 : 2);"],
            'a label before an arrow on the next line' => ["btn'>\n  {{ \$slot }}\n</div>\nHTML\n    ->foo(\$a ? 1 : 2);"],
            'a label before a dot on the next line' => ["btn'>\n  {{ \$slot }}\n</div>\nHTML\n    . (\$a ? 1 : 2);"],
            'a label as an array key' => ["Save') }}\n</div>\nBLADE => \$a ? 1 : 2];"],
            'a bracket on the line after the label' => ["btn\">\n  {{ \$s }}\nHTML\n);\nif (\$a) {}\necho 'cut"],
            'a bracket on the line after a label in lower case' => ["btn'>\n  {{ \$s }}\nhtml\n);\nif (\$a) {}"],
            'an echo, then a bracket on the line after the label' => ["Save') }}\n  <b>x</b>\nblade\n);\nif (\$a) {}"],
            'an arrow after the label' => ["btn'>\n  {{ \$s }}\nHTML->foo();\nif (\$a) {}"],
            'an arrow after a label in lower case' => ["btn'>\n  {{ \$s }}\nblade->foo();\nif (\$a) {}"],
            'a label that starts with a non-ASCII letter' => ["btn'>\n  {{ \$s }}\n".chr(0xC3).chr(0xA9).'t'.chr(0xC3).chr(0xA9).";\nif (\$a) {}"],
            // The first quote opens a string, and the code is cut off in a later one.
            'a cut keyword before a single-quoted tag end' => ["cho '></div>';\nif (\$a) { echo 'x"],
            'a cut keyword before a double-quoted tag end' => ["cho \"></div>\";\nif (\$a) { echo \"x"],
            'a cut keyword before a return value' => ["eturn '></option>';\n}\nfunction f() { return \$a ? 'x"],
            'a cut keyword before an echo end' => ["eturn ' }}';\n}\nfunction f() { return \$a ? 'x"],
            'a cut keyword before a string of several lines' => ["cho '>\n<b>{{ x }}</b>\n';\nif (\$a) { echo 'x"],
            'a string after a concatenation' => ["eturn 'a'.\"><b>\";\nif (\$a) { echo 'x"],
            'words before a quoted tag end' => ["n the tag '>{{ x }}' is used\n\$y = \$a ? 1 : 2;\n\$z = 'b"],
            'words before a call' => ["foo bar baz('><b>'); if (\$a) { echo 'x"],
            'words before a statement' => ["n is text; echo '><b>'; if (\$a) {} \$z = 'b"],
            'words before an echo end' => ["onst A string B = '}}'; if (\$a) {} \$z = 'b"],
        ];
    }

    /**
     * The PHP after a heredoc the fragment starts inside, or after a string its first quote
     * opens, still counts.
     */
    #[DataProvider('phpAfterAHeredocOrAnOpenedStringProvider')]
    public function testPhpAfterAHeredocOrAnOpenedStringIsStillRead(string $code): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity($code));
    }

    /**
     * Its doc comments and comments are found too.
     */
    public function testCommentsAfterAHeredocOrAnOpenedStringAreStillRead(): void
    {
        foreach (["btn'>\n  {{ \$slot }}\n</div>\nblade;\n}\n", "Save') }}\n</div>\nblade;\n}\n"] as $start) {
            $code = "{$start}/** Doc */ public function f() { return 1; } // note";

            $this->assertTrue(CodeHelper::hasPhpDoc($code), $start);
            $this->assertSame(trim((string) preg_replace('/\s+/', ' ', $start)).' public function f() { return 1; }', CodeHelper::normalizeCode($code), $start);
        }

        $code = "Save') }}\n  <b>x</b>\nblade\n);\n/** Doc */\nfunction f() { return \$a ? 1 : 2; }\n";
        $this->assertTrue(CodeHelper::hasPhpDoc($code));
        $this->assertSame("Save') }} <b>x</b> blade ); function f() { return \$a ? 1 : 2; }", CodeHelper::normalizeCode($code));

        $code = "cho '></div>';\n/** Doc */\nfunction f() {} // note\necho 'x";
        $this->assertTrue(CodeHelper::hasPhpDoc($code));
        $this->assertSame("cho '></div>'; function f() {} echo 'x", CodeHelper::normalizeCode($code));
    }

    /**
     * The first line of a template is not dropped as the end of a `//` comment for what follows.
     */
    public function testTheFirstLineOfATemplateIsKept(): void
    {
        foreach ([
            "btn\">{{ \$x }}\n&nbsp;",
            "btn\">{{ \$x }}\n<br>&nbsp;",
            "btn\">{!! \$x !!}\n&nbsp;",
            "Save') }}</b>\n&nbsp;",
            "Save') }}</b>\nblade;\n}\nfunction f() { if (\$a) {} }",
        ] as $code) {
            $this->assertSame((string) preg_replace('/\s+/', ' ', $code), CodeHelper::normalizeCode($code));
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function operatorsAfterAHeredocLabelProvider(): array
    {
        $rest = "\nif (\$a) {}";
        $attribute = "btn'>\n  {{ \$s }}\n";
        $echo = "Save') }}\n<b>{{ \$y }}</b>\n";

        return [
            'a dot after a label in lower case' => ["Save') }}\n</div>\nhtml . \$x;\nif (\$a) { \$b = \$c ? 1 : 2; }", 3],
            'a dot after a label' => ["e logged in!\") }}\n</x-app-layout>\nEOT . \$x;\nif (\$a) { \$b = \$c ? 1 : 2; }", 3],
            'a null coalescing operator' => ["{$attribute}HTML ?? 1;{$rest}", 3],
            'a double colon' => ["{$attribute}HTML::x;{$rest}", 2],
            'a nullsafe arrow' => ["{$attribute}HTML?->x;{$rest}", 2],
            'an identity comparison' => ["{$attribute}HTML === \$x;{$rest}", 2],
            'a dot before a constant' => ["x')) }}\n<b>{{ \$y }}</b>\nblade . PHP_EOL;{$rest}", 2],
            'a dot before a constant, with CRLF' => ["x')) }}\r\n<b>{{ \$y }}</b>\r\nblade . PHP_EOL;\r\nif (\$a) {}", 2],
            'a space before the semicolon' => ["{$echo}EOT ;{$rest}", 2],
            'a label that starts with an underscore' => ["{$echo}    _blade;{$rest}", 2],
        ];
    }

    /**
     * Any operator after a label on its line may close a heredoc the fragment starts inside,
     * so the PHP after it still counts.
     */
    #[DataProvider('operatorsAfterAHeredocLabelProvider')]
    public function testAnOperatorAfterAHeredocLabelKeepsThePhpAfterIt(string $code, int $complexity): void
    {
        $this->assertSame($complexity, CodeHelper::calculateComplexity($code));
    }

    /**
     * The comments after such a heredoc are found too.
     */
    public function testCommentsAfterAnOperatorAfterAHeredocLabelAreRead(): void
    {
        $code = "Save') }}\n</div>\nhtml . \$x;\n/** Doc */ function f() {} // note";

        $this->assertTrue(CodeHelper::hasPhpDoc($code));
        $this->assertSame("Save') }} </div> html . \$x; function f() {}", CodeHelper::normalizeCode($code));
    }

    /**
     * A string the input starts inside that runs over lines of markup and ends the fragment's
     * echo is read as master reads it when its first word may be a cut keyword.
     */
    public function testAStringThatEndsAnEchoAfterACutKeywordIsAString(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity("Save') }}\n  <b>{{ \$y }}</b>\n  ';\nif (\$a) {}"));
        $this->assertSame(1, CodeHelper::calculateComplexity("x') }}\n  <b>{{ \$y }}</b>\n  ', \$a ? 1 : 2);"));
    }

    /**
     * The text readings are for input no other reading explains: not for a keyword cut at the
     * start before a string, for input that opens with a quote, escaped or not, or for prose.
     */
    public function testInputThatIsNoTextUpToACloserKeepsTheFragmentReading(): void
    {
        $bs = chr(92);

        $this->assertSame("turn 'x'; if (\$a) {}", CodeHelper::normalizeCode("turn 'x';\nif (\$a) {}"));
        $this->assertSame("cho \"x\"; EOT; if (\$a) {}", CodeHelper::normalizeCode("cho \"x\";\nEOT;\nif (\$a) {}"));

        foreach (["'a' 'b;", "{$bs}'a' 'b;", ' "a" "b;', " {$bs}\"a\" \"b;"] as $start) {
            $this->assertSame(
                trim($start).' if ($a) {} // c',
                CodeHelper::normalizeCode("{$start}\nif (\$a) {} // c"),
                $start
            );
        }

        // The code after the first line is cut off in a string, or a tag is lexed as code in it.
        $this->assertSame("It's if (\$a) {} \$s = 'x;", CodeHelper::normalizeCode("It's\nif (\$a) {}\n\$s = 'x; // z"));
        $this->assertSame('don`t; <?php // z', CodeHelper::normalizeCode('don`t; <?php // z'));

        $this->assertSame("Don't panic", CodeHelper::normalizeCode("Don't\npanic"));
        $this->assertSame("I can't say, # it is so", CodeHelper::normalizeCode("I can't say,\n# it is so"));
        $this->assertSame(1, CodeHelper::calculateComplexity("It's the `if` or the\n`else` of it"));
    }

    /**
     * Each start reads the same in input longer than the piece TokenPieces lexes at a time.
     */
    public function testAFragmentThatStartsInsideTextIsReadBeyondOnePiece(): void
    {
        $code = str_repeat("\$x = foo('a', 1); // c\n", 4000);
        $stripped = rtrim(str_repeat("\$x = foo('a', 1); ", 4000));

        foreach (["ile was not found.', 404);" => true, "It's\nEOT;" => true, "ment, don't care" => false] as $head => $kept) {
            $input = "{$head}\n{$code}if (\$a) {}";
            $this->assertSame(2, CodeHelper::calculateComplexity($input), $head);
            $this->assertSame(
                ($kept ? strtr($head, "\n", ' ').' ' : '').$stripped.' if ($a) {}',
                CodeHelper::normalizeCode($input),
                $head
            );
            $this->assertTrue(CodeHelper::hasPhpDoc("{$head}\n{$code}/** D */\nfunction f() {}"), $head);
        }

        $this->assertSame(2, CodeHelper::calculateComplexity(str_repeat("It's text, if any\n", 8000)."EOT;\nif (\$a) {}"));

        $calls = str_repeat("\$x = foo('a', 1); ", 4000);
        $this->assertSame(2, CodeHelper::calculateComplexity('ls -la`; '.$calls.'if ($a) {}'));
        $this->assertSame('ls -la`; '.$calls.'if ($a) {}', CodeHelper::normalizeCode('ls -la`; '.$calls.'if ($a) {} // c'));
    }

    /**
     * Lines of an expression that start with `*` are no docblock tail for what comes after
     * them: a string cut off at the end, words side by side or a quote after a word.
     */
    public function testAMultiplicationBeforeACommentIsNoDocblockTailForWhatFollowsIt(): void
    {
        $head = "* \$price /*\n* net\n*/ * 2; // c\n";

        foreach (['$s = "cut', '$s = `cut', "\$s = <<<EOT\ncut", 'foo bar baz;', "foo('a' 'b');"] as $rest) {
            $this->assertSame(
                (string) preg_replace('/\s+/', ' ', '* $price * 2; '.$rest),
                CodeHelper::normalizeCode($head.$rest),
                $rest
            );
        }
    }

    /**
     * PHP lexes an empty piece of string text under `"…$a[…`; reading its first character must
     * raise no warning.
     */
    public function testAQuotedKeyWithASpaceInsideAnInterpolatedStringRaisesNoWarning(): void
    {
        $code = '$s = "$row["first name"]";';
        $this->assertSame(1, CodeHelper::calculateComplexity($code));
        $this->assertSame($code, CodeHelper::normalizeCode($code));
        $this->assertFalse(CodeHelper::hasPhpDoc($code));
        $this->assertSame(1, CodeHelper::calculateComplexity('Name: $row["first name"]"; if ($a) {}'));
        $this->assertSame(1, CodeHelper::calculateComplexity('x "$a["b c"]'));
    }

    public function testALessThanInsideAnInterpolatedOffsetRaisesNoWarning(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('$s = "$a[< 1";'));
        $this->assertSame(1, CodeHelper::calculateComplexity("\"`\$a[<\n"));
    }

    /**
     * A byte order mark before markup or a tag does not hide that the input is a file or
     * template.
     */
    public function testNormalizeCodeLeavesMarkupAfterAByteOrderMarkAlone(): void
    {
        $bom = chr(0xEF).chr(0xBB).chr(0xBF);

        $this->assertSame($bom.'<style>#main {}</style>', CodeHelper::normalizeCode($bom.'<style>#main {}</style>'));
        $this->assertTrue(CodeHelper::hasPhpDoc($bom.'<?php /** d */ function f() {}'));
    }

    /**
     * A nullable by-reference promoted parameter after a PHP 8.4 set visibility is a type; it
     * reads like the ternary `$c ? FOO &$b : 2` up to the variable, and only the parameter goes
     * on with `)`, `,` or a default.
     */
    public function testCalculateComplexityDoesNotCountANullableByReferenceParameterAfterSetVisibility(): void
    {
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(private(set) ?int &$x) {} }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(public protected(set) ?Foo &$x) {} }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(private(set) ?int &$x = null, int $y = 0) {} }'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $a[0] ? FOO &$b : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $c ? Foo &$b : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $c ? Foo & 1 : 2;'));
    }

    /**
     * After `? Type &$var`, what follows at the same depth decides: an unclaimed `:` makes the
     * `?` a ternary (an assignment may come first), while `,`, `)`, a property hook's `{` or
     * the end of the input make it a by-reference parameter's type. A ternary in the
     * parameter's default claims its own `:`.
     */
    public function testCalculateComplexityReadsPastAByReferenceOperandToTellATernaryFromAType(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $c ? FOO &$b = 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $c ? FOO & $b = $d : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $c ? \Foo\BAR & $b = 1 : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $c ? FOO &$b =& $d : 2;'));
        $this->assertSame(2, CodeHelper::calculateComplexity('f($c ? FOO &$b = 1 : 2, 1);'));
        $this->assertSame(2, CodeHelper::calculateComplexity('$v = $c ? FOO &$b = function () { return 1; } : 2;'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(private(set) ?int &$x { set => $value; }) {} }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(private(set) ?int &...$x) {} }'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(private(set) ?int &$x = [1, 2], $y = 0) {} }'));
        $this->assertSame(2, CodeHelper::calculateComplexity('class A { public function __construct(private(set) ?int &$x = A ? 1 : 2) {} }'));
        $this->assertSame(2, CodeHelper::calculateComplexity('function f(?int &$x = A ? 1 : 2) {}'));
        $this->assertSame(1, CodeHelper::calculateComplexity('class A { public function __construct(private(set) ?int &$x'));
    }

    /**
     * About 3 MB of classmap with no doc comment in it, as a file, as a tagless fragment and as
     * a fragment whose first reading breaks: hasPhpDoc() answers false within a 32 MB memory
     * limit. Their tokens took about 46 MB (#224). In a fresh PHP, so that running out of
     * memory fails this test rather than the suite.
     */
    public function testHasPhpDocReadsAMultiMegabyteInputWithoutDocCommentsWithinA32MegabyteLimit(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $results = [];
            foreach (ShieldCI\AnalyzersCore\Tests\Unit\Support\CodeHelperTest::docFreeClassmaps() as $label => $input) {
                foreach (['class', 'method', 'property'] as $type) {
                    $results[] = [$label.' '.$type, ShieldCI\AnalyzersCore\Support\CodeHelper::hasPhpDoc($input, $type)];
                }
            }
            echo "\nRESULT> ", json_encode($results), "\n";
            PHP;

        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'xdebug.mode=off', '-d', 'display_errors=stderr', '-r', $script, dirname(__DIR__, 3).'/vendor/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);

        $lines = array_values(preg_grep('/^RESULT> /', explode("\n", $output)) ?: []);
        $this->assertCount(1, $lines, $output);

        /** @var list<array{string, bool}> $results */
        $results = json_decode(substr($lines[0], strlen('RESULT> ')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(9, $results);
        foreach ($results as [$label, $documented]) {
            $this->assertFalse($documented, $label);
        }
    }

    /**
     * A Composer-style classmap of about 3 MB, with a glob holding `/**` but no doc comment,
     * made one at a time so that only one is held.
     *
     * @return \Generator<string, string>
     */
    public static function docFreeClassmaps(): \Generator
    {
        $bs = chr(92);
        $body = "return array(\n    'Glob' => 'app/**',\n";
        for ($i = 0; $i < 28000; $i++) {
            $body .= "    'Vendor{$bs}{$bs}Package{$bs}{$bs}Sub{$bs}{$bs}Class{$i}' => __DIR__ . '/..' . '/vendor/package/src/Sub/Class{$i}.php',\n";
        }
        $body .= ");\n";

        yield 'file' => "<?php\n\n".$body;
        yield 'fragment' => $body;
        yield 'fragment read inside a docblock' => " * Don't call this\n */\n".$body;
    }

    /**
     * The lexer makes a doc comment of `/**` followed by a space, tab, line feed or carriage
     * return and of nothing else, wherever the input is read after: no prefix a tagless input
     * gets (`<?php `, `<?php ?>`, a quote, `<?php /* `, a heredoc's first line) ends in a way that completes a `/**`
     * the input does not hold (#224).
     */
    public function testHasPhpDocFindsADocCommentOpenedByAnyWhitespace(): void
    {
        foreach ([' ', "\t", "\n", "\r"] as $space) {
            $this->assertTrue(CodeHelper::hasPhpDoc("/**{$space}D */\nclass A {}", 'class'), bin2hex($space));
            $this->assertTrue(CodeHelper::hasPhpDoc("<?php\n/**{$space}D */\nfunction f() {}"), bin2hex($space));
        }

        $this->assertTrue(CodeHelper::hasPhpDoc("/** D */\nfinal class A {}", 'class'));
        $this->assertTrue(CodeHelper::hasPhpDoc("class A {\n    /** D */\n    public function f() {}\n}", 'method'));
        $this->assertTrue(CodeHelper::hasPhpDoc("class A {\n    /** @var int */\n    private ?int \$x;\n}", 'property'));
        $this->assertTrue(CodeHelper::hasPhpDoc('Hello <?php /** D */ function f() {} ?>'));
        $this->assertTrue(CodeHelper::hasPhpDoc(" * Don't call this\n */\n/** D */\nclass A {}", 'class'));
        $this->assertTrue(CodeHelper::hasPhpDoc(" * Don't call this\n */\n/** D */\nfunction f() {}", 'other'));

        $this->assertFalse(CodeHelper::hasPhpDoc("/**\x0BD */\nclass A {}", 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc("/**\fD */\nclass A {}", 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc("/**D */\nclass A {}", 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc("/**/\nclass A {}", 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc("* D */\nclass A {}", 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc("** D */\nclass A {}", 'class'));
        $this->assertFalse(CodeHelper::hasPhpDoc("\$glob = 'app/**';\nclass A {}", 'class'));
    }

    /**
     * Complexity reads the same with token ids compared in place of PhpToken::is() (#224).
     */
    public function testCalculateComplexityCountsTheSameOverAMixOfConstructs(): void
    {
        $this->assertSame(2, CodeHelper::calculateComplexity(
            '#[A] ?int $x; #[A] public ?Foo $y; function f(?int $a, #[B] ?string $b): ?int { return $a?->b ? 1 : 2; }'
        ));
        $this->assertSame(2, CodeHelper::calculateComplexity(
            'enum E: string { case A = "a"; case B = "b"; public function f() { return match($this) { self::A, self::B => 1, default => 2 }; } }'
        ));
        $this->assertSame(10, CodeHelper::calculateComplexity(
            "\$a = \"x {\$b} \${c} {\$d[1]}\" . <<<EOT\n{\$e} ? ( ] , \nEOT;\n"
            .'if ($a && $b) { $c = $d ?? $e; } elseif ($x || $y and $z) {} while ($q) {} foreach ($l as $v) { try {} catch (E $e) {} }'
        ));
        $this->assertSame(2, CodeHelper::calculateComplexity(
            'class A { public function for() {} const IF = 1; } $x->if()->match(); Foo::case(); f(while: 1); switch ($x) { case 1: break; default: }'
        ));
        $this->assertSame(4, CodeHelper::calculateComplexity(
            " * Don't call this\n */\npublic function f() { if (\$a) { return \$b ? 'x' : match(\$c) { 1 => 2, default => 3 }; } }"
        ));
        $this->assertSame(3, CodeHelper::calculateComplexity("Hello it's <?php if (\$a) { echo \$b ?: \$c; } ?> done"));
    }

    /**
     * A reading that starts inside a string or comment is passed over unlexed when what decides
     * against it can be read off the input: a `'` that never closes (`\'` only) or closes after
     * whitespace alone, or, against a reading already chosen that has no line break in its
     * strings, a string or comment that closes no sooner than that one's. The answer is the
     * one lexing every reading gives (#224).
     */
    public function testAStartInsideReadingThatCannotWinGivesTheSameAnswer(): void
    {
        $bs = chr(92);

        $this->assertSame(2, CodeHelper::calculateComplexity(" */\nif (\$a) {} // it{$bs}'s"));
        $this->assertSame('if ($a) {}', CodeHelper::normalizeCode(" */\nif (\$a) {} // it{$bs}'s"));
        $this->assertSame(2, CodeHelper::calculateComplexity("  'a' */ if (\$a) {}"));
        $this->assertSame('if ($a) {}', CodeHelper::normalizeCode("  'a' */ if (\$a) {}"));
        $this->assertSame(2, CodeHelper::calculateComplexity("bar', \$s = \"q\"; \$x = \$y ? 1 : 2;"));
        $this->assertSame("bar', \$s = \"q\"; \$x = \$y ? 1 : 2;", CodeHelper::normalizeCode("bar', \$s = \"q\"; \$x = \$y ? 1 : 2;"));
        $this->assertSame(2, CodeHelper::calculateComplexity("bar', \$x = \$a ?? 1; // */"));
        $this->assertSame("bar', \$x = \$a ?? 1;", CodeHelper::normalizeCode("bar', \$x = \$a ?? 1; // */"));
        $this->assertSame(1, CodeHelper::calculateComplexity("Don't panic, it{$bs}'s fine"));
        $this->assertFalse(CodeHelper::hasPhpDoc("Don't panic, it{$bs}'s fine /** D */ class A {}", 'class'));
    }

    /**
     * Two inputs of `$v = 1;` statements, the first statement differing, built so the
     * normalized form (statements joined by one space) is exactly $length bytes long.
     *
     * @return array{string, string}
     */
    private static function similarityPairOfNormalizedLength(int $length): array
    {
        $filler = array_fill(0, 511, '$v = 1;');
        $first = $length - 8 * 511;

        return [
            implode("\n", ['$x = 1'.str_repeat('0', $first - 7).';', ...$filler]),
            implode("\n", ['$x = 2'.str_repeat('0', $first - 7).';', ...$filler]),
        ];
    }

    /**
     * @return list<string>
     */
    private static function numberedStatements(int $count): array
    {
        $statements = [];
        for ($i = 0; $i < $count; $i++) {
            $statements[] = "\$v{$i} = {$i};";
        }

        return $statements;
    }

    /**
     * $count functions, with the opening brace on its own line (Allman) or on the signature
     * line (K&R).
     */
    private static function functions(int $count, bool $allman): string
    {
        $code = '';
        for ($i = 0; $i < $count; $i++) {
            $code .= $allman
                ? "function f{$i}(\$x)\n{\n    return \$x + {$i};\n}\n"
                : "function f{$i}(\$x) {\n    return \$x + {$i};\n}\n";
        }

        return $code;
    }

    public function testCalculateSimilarityAtTheCapComparesCharacters(): void
    {
        [$code1, $code2] = self::similarityPairOfNormalizedLength(4096);
        $this->assertSame(4096, strlen(CodeHelper::normalizeCode($code1)));

        // One character in 4096 differs.
        $this->assertSame(99.98, CodeHelper::calculateSimilarity($code1, $code2));
    }

    /**
     * The similarity master computed for any input: levenshtein() over the whole normalized
     * codes.
     */
    private static function characterSimilarity(string $code1, string $code2): float
    {
        $code1 = CodeHelper::normalizeCode($code1);
        $code2 = CodeHelper::normalizeCode($code2);
        $maxLength = max(strlen($code1), strlen($code2));

        return $maxLength === 0 ? 100.0 : round((1 - (levenshtein($code1, $code2) / $maxLength)) * 100, 2);
    }

    public function testCalculateSimilarityJustOverTheCapMatchesCharactersForANearDuplicate(): void
    {
        [$code1, $code2] = self::similarityPairOfNormalizedLength(4097);
        $this->assertSame(4097, strlen(CodeHelper::normalizeCode($code1)));

        // Only one character differs, so the differing middle is under the cap.
        $this->assertSame(self::characterSimilarity($code1, $code2), CodeHelper::calculateSimilarity($code1, $code2));
        $this->assertSame(99.98, CodeHelper::calculateSimilarity($code1, $code2));
    }

    public function testCalculateSimilarityOfALargeConfigArrayMatchesCharacters(): void
    {
        $entries = '';
        for ($i = 0; $i < 150; $i++) {
            $entries .= "    'key_{$i}' => env('APP_KEY_{$i}', 'default-value-{$i}'),\n";
        }
        $code1 = "<?php\n\nreturn [\n{$entries}];\n";
        $code2 = str_replace("'default-value-75'", "'default-value-76'", $code1);
        $this->assertGreaterThan(4096, strlen(CodeHelper::normalizeCode($code1)));

        // A single statement, with one character changed.
        $this->assertSame(self::characterSimilarity($code1, $code2), CodeHelper::calculateSimilarity($code1, $code2));
        $this->assertSame(99.99, CodeHelper::calculateSimilarity($code1, $code2));
    }

    public function testCalculateSimilarityOfLargeHtmlMatchesCharacters(): void
    {
        $html = '';
        for ($i = 0; $i < 120; $i++) {
            $html .= "<li class=\"item\">Item {$i} description</li>\n";
        }
        $changed = str_replace('Item 60 ', 'Item 61 ', $html);
        $this->assertGreaterThan(4096, strlen(CodeHelper::normalizeCode($html)));

        $this->assertSame(self::characterSimilarity($html, $changed), CodeHelper::calculateSimilarity($html, $changed));
        $this->assertSame(99.98, CodeHelper::calculateSimilarity($html, $changed));

        $php = '<?php $x = 1; ?>';
        $this->assertSame(
            self::characterSimilarity($php.$html, $php.$changed),
            CodeHelper::calculateSimilarity($php.$html, $php.$changed)
        );
        $this->assertSame(99.98, CodeHelper::calculateSimilarity($php.$html, $php.$changed));
    }

    public function testCalculateSimilarityComparesStatementsWhenTheDifferingMiddleIsOverTheCap(): void
    {
        $statements = self::numberedStatements(900);
        $changed = $statements;
        $changed[0] = '$first = 0;';
        $changed[899] = '$last = 0;';
        $this->assertGreaterThan(4096, strlen(CodeHelper::normalizeCode(implode("\n", $statements))));

        // The two changes span the whole input; 2 of 900 statements differ.
        $this->assertSame(99.78, CodeHelper::calculateSimilarity(implode("\n", $statements), implode("\n", $changed)));
    }

    public function testCalculateSimilarityComparesStatementsBetweenASharedStartAndEnd(): void
    {
        $statements = self::numberedStatements(910);
        $changed = $statements;
        $changed[5] = '$first = 0;';
        $changed[904] = '$last = 0;';

        // Five statements match at each end, and the span between the two changes is over the cap.
        $this->assertSame(99.78, CodeHelper::calculateSimilarity(implode("\n", $statements), implode("\n", $changed)));
        $this->assertSame(99.78, CodeHelper::calculateSimilarity(implode("\n", $changed), implode("\n", $statements)));
    }

    public function testCalculateSimilarityOfTheIssueInputIsFastAndComparesStatements(): void
    {
        $start = microtime(true);
        $similarity = CodeHelper::calculateSimilarity(str_repeat('$a = 1; ', 2500), str_repeat('$b = 2; ', 2500));
        $elapsed = microtime(true) - $start;

        // 2500 statements each, none in common.
        $this->assertSame(0.0, $similarity);
        $this->assertLessThan(1.0, $elapsed);
    }

    public function testCalculateSimilarityOfLargeIdenticalInputs(): void
    {
        $code = implode("\n", self::numberedStatements(5000));

        $this->assertSame(100.0, CodeHelper::calculateSimilarity($code, $code));
    }

    public function testCalculateSimilarityAboveTheCapIgnoresBraceStyle(): void
    {
        $allman = self::functions(120, true);
        $kr = self::functions(120, false);
        $this->assertGreaterThan(4096, strlen(CodeHelper::normalizeCode($kr)));
        $this->assertSame(CodeHelper::normalizeCode($allman), CodeHelper::normalizeCode($kr));

        $this->assertSame(100.0, CodeHelper::calculateSimilarity($allman, $kr));
        $this->assertSame(100.0, CodeHelper::calculateSimilarity($kr, str_replace("\n", ' ', $kr)));
    }

    public function testCalculateSimilarityAboveTheCapIgnoresLayoutForANearDuplicate(): void
    {
        $allman = self::functions(120, true);
        $kr = str_replace('return $x + 7;', 'return $x - 7;', self::functions(120, false));

        // One character differs, whatever the layout.
        $expected = self::characterSimilarity(self::functions(120, false), $kr);
        $this->assertSame(99.98, $expected);
        $this->assertSame($expected, CodeHelper::calculateSimilarity($allman, $kr));
        $this->assertSame($expected, CodeHelper::calculateSimilarity($allman, str_replace("\n", ' ', $kr)));
    }

    public function testCalculateSimilarityOfLargeInputsDifferingInOneStatement(): void
    {
        $statements = self::numberedStatements(2000);
        $changed = $statements;
        $changed[1000] = '$changed = true;';

        $code1 = implode("\n", $statements);
        $code2 = implode("\n", $changed);
        $this->assertSame(self::characterSimilarity($code1, $code2), CodeHelper::calculateSimilarity($code1, $code2));
        $this->assertSame(99.96, CodeHelper::calculateSimilarity($code1, $code2));
    }

    public function testCalculateSimilarityOfLargeInputsWhereOneHasExtraStatements(): void
    {
        $statements = self::numberedStatements(2000);
        $longer = [...array_slice($statements, 0, 1000), ...array_fill(0, 10, '$extra = 1;'), ...array_slice($statements, 1000)];

        $code1 = implode("\n", $statements);
        $code2 = implode("\n", $longer);
        $this->assertSame(self::characterSimilarity($code1, $code2), CodeHelper::calculateSimilarity($code1, $code2));
        $this->assertSame(99.57, CodeHelper::calculateSimilarity($code1, $code2));
        $this->assertSame(99.57, CodeHelper::calculateSimilarity($code2, $code1));
    }

    public function testCalculateSimilarityOfLargeInputsIgnoresCommentsBlankLinesAndSpacing(): void
    {
        $statements = self::numberedStatements(1000);
        $noisy = array_map(static fn (string $line): string => "   {$line}   // note\n\n", $statements);
        $noisy[500] = "/* a block\n   comment */\n  \$v500   =\t500;";
        $noisy[501] = "\$v501\n=\n501;";

        $this->assertSame(
            100.0,
            CodeHelper::calculateSimilarity(implode("\n", $statements), implode("\r\n", $noisy))
        );
    }

    public function testCalculateSimilarityAboveTheCapComparesStatementsInOrder(): void
    {
        $x = '$x = "'.str_repeat('x', 2000).'";';
        $m = '$m = "'.str_repeat('m', 2000).'";';
        $y = '$y = "'.str_repeat('y', 2000).'";';

        // The first and last statements swap places: two substitutions over three.
        $this->assertSame(33.33, CodeHelper::calculateSimilarity("{$x}{$m}{$y}", "{$y}\n{$m}\n{$x}"));
    }

    public function testCalculateSimilarityComparesUpToAMillionStatementPairsInOrder(): void
    {
        $statements = self::numberedStatements(1000);

        // 1000 x 1000 statements after the common ends are trimmed is within the budget, and
        // a reversal of distinct statements costs one edit per statement.
        $this->assertSame(0.0, CodeHelper::calculateSimilarity(implode("\n", $statements), implode("\n", array_reverse($statements))));
    }

    public function testCalculateSimilarityComparesStatementsAsABagBeyondTheBudget(): void
    {
        $statements = self::numberedStatements(1001);

        // 1001 x 1001 statements exceeds the budget, so their order is no longer compared.
        $this->assertSame(100.0, CodeHelper::calculateSimilarity(implode("\n", $statements), implode("\n", array_reverse($statements))));

        $other = $statements;
        $other[0] = '$first = 0;';
        $other[1000] = '$last = 0;';
        $this->assertSame(99.8, CodeHelper::calculateSimilarity(implode("\n", $statements), implode("\n", array_reverse($other))));
    }

    /**
     * @param  list<string>  $statements1
     * @param  list<string>  $statements2
     */
    #[DataProvider('statementLists')]
    public function testCalculateSimilarityScoresTheStatementsThatDiffer(array $statements1, array $statements2, float $expected): void
    {
        $this->assertSame($expected, CodeHelper::calculateSimilarity(implode("\n", $statements1), implode("\n", $statements2)));
        $this->assertSame($expected, CodeHelper::calculateSimilarity(implode("\n", $statements2), implode("\n", $statements1)));
    }

    /**
     * @return array<string, array{list<string>, list<string>, float}>
     */
    public static function statementLists(): array
    {
        $shared = array_map(static fn (string $statement): string => str_replace('$v', '$shared', $statement), self::numberedStatements(300));
        $between = static fn (string ...$middle): array => [...$shared, ...array_values($middle), ...$shared];
        $v = self::numberedStatements(2001);
        $reversed = static fn (int $count): array => array_reverse(array_slice($v, 0, $count));
        $repeated = static fn (int $a, int $b): array => [...array_fill(0, $a, '$a = 1;'), ...array_fill(0, $b, '$b = 2;')];

        return [
            // In order, two reversed lists have one statement in place; as a bag they are the same.
            'under the budget, between shared ends' => [$between(...array_slice($v, 0, 999)), $between(...$reversed(999)), 37.59],
            'at the budget, between shared ends' => [$between(...array_slice($v, 0, 1000)), $between(...$reversed(1000)), 37.5],
            'over the budget, between shared ends' => [$between(...array_slice($v, 0, 1001)), $between(...$reversed(1001)), 100.0],
            'at the budget, of two lengths' => [array_slice($v, 0, 500), $reversed(2000), 0.05],
            'over the budget, of two lengths' => [array_slice($v, 0, 500), $reversed(2001), 24.99],
            'statements repeated a different number of times' => [$repeated(1500, 700), ['$c = 3;', ...$repeated(900, 1200)], 72.73],
            'only insertions between shared ends' => [$between(), $between(...array_slice($v, 0, 900)), 40.0],
            'only insertions next to repeats of them' => [array_fill(0, 600, '$a = 1;'), array_fill(0, 2000, '$a = 1;'), 30.0],
            'numbers for a last statement, in order' => [[...array_slice($v, 0, 900), '7'], [...$reversed(900), '07'], 0.0],
            'numbers for a last statement, as a bag' => [[...array_slice($v, 0, 1100), '7'], [...$reversed(1100), '07'], 99.91],
            'the same number for a last statement' => [['$x = 0;', ...array_slice($v, 0, 1100), '7'], ['$y = 0;', ...$reversed(1100), '7'], 99.91],
        ];
    }

    public function testCalculateSimilarityOfLargeMultiLineInputsIsFast(): void
    {
        $statements = self::numberedStatements(8000);
        $other = array_map(static fn (string $line): string => str_replace('$v', '$w', $line).' // x', $statements);

        $start = microtime(true);
        $similarity = CodeHelper::calculateSimilarity(implode("\n", $statements), implode("\n", $other));
        $elapsed = microtime(true) - $start;

        $this->assertSame(0.0, $similarity);
        $this->assertLessThan(2.0, $elapsed);
    }

    public function testNamingChecksRejectATrailingNewline(): void
    {
        $this->assertFalse(CodeHelper::isValidMethodName("getName\n"));
        $this->assertFalse(CodeHelper::isValidMethodName("__construct\n"));
        $this->assertFalse(CodeHelper::isValidClassName("Foo\n"));
        $this->assertFalse(CodeHelper::isValidVariableName("camelCase\n", 'camelCase'));
        $this->assertFalse(CodeHelper::isValidVariableName("snake_case\n", 'snake_case'));
        $this->assertFalse(CodeHelper::isValidVariableName("PascalCase\n", 'PascalCase'));
    }

    /**
     * Inputs looksLikeSql() must answer false on in linear time. Public so that the subprocess
     * in runLooksLikeSqlInASubprocess() can read the same list.
     *
     * @return list<string>
     */
    public static function adversarialSqlInputs(): array
    {
        return [
            // About 300 KB each: unclosed quotes, brackets and comments.
            str_repeat('where [', 43000),
            str_repeat('cross join [', 27000),
            str_repeat('join t on [', 27000),
            str_repeat('update "a', 36000),
            str_repeat('update `a', 36000),
            str_repeat('where "a b', 30000),
            str_repeat('/* where ', 33000),
            'where '.str_repeat('a', 1000000),
            // About 100,000 tokens each, keyword-dense or keyword-free.
            str_repeat('select ', 100000).'m',
            str_repeat('update ', 100000).'m',
            str_repeat('update t ', 50000).'m',
            str_repeat('where ', 100000).'m',
            str_repeat('where a ', 50000).'m',
            str_repeat('xwhere ', 100000),
            str_repeat('join ', 100000).'m',
            str_repeat('join t ', 50000).'m',
            str_repeat('join t on ', 35000),
            str_repeat('cross join ', 35000),
            str_repeat('cross join, ', 35000).'m',
            str_repeat('delete ', 100000).'m',
            str_repeat('delete t, ', 35000).'m',
            str_repeat('insert ', 100000).'m',
            str_repeat('where (', 50000),
            str_repeat('update {', 50000),
            str_repeat('lorem ipsum dolor ', 35000),
            'update '.str_repeat('a, ', 50000),
            'where '.str_repeat('(', 100000).'a',
            str_repeat('(', 100000),
            str_repeat("it's -- a\n", 50000),
            // Nested calls, each closing run walked once rather than once per nesting level.
            str_repeat('where a(', 50000).str_repeat(')', 50000),
            str_repeat('join t on a(', 50000).str_repeat(')', 50000),
            str_repeat('join t on t.a(', 50000).str_repeat(')', 50000),
            str_repeat('where (a(', 50000).str_repeat(')', 100000),
            str_repeat('join t on (a(', 50000).str_repeat(')', 100000),
            // Runs of `[`, each of which once searched on past the next for its `]`.
            str_repeat('[', 300000),
            str_repeat('a[', 150000),
            'where '.str_repeat('[', 300000),
            str_repeat('`[', 150000),
            str_repeat('"[', 150000),
            // A printf placeholder's flags and width, once read twice over on each `0`.
            '%'.str_repeat('0', 300000).'z',
            '%'.str_repeat(' ', 600000).'z',
        ];
    }

    private const LARGE_SQL_INPUT_COUNT = 10;

    /**
     * About 3 MB each, answered false within a 128 MB memory limit. Made one at a time, so
     * that only one is held.
     *
     * @return \Generator<int, string>
     */
    public static function largeSqlInputs(): \Generator
    {
        $inputs = [
            static fn (): string => str_repeat('lorem (ipsum) dolor, sit amet; ', 100000),
            static fn (): string => str_repeat('$a->b()', 430000),
            static fn (): string => 'where '.str_repeat('$a->b(', 500000),
            static fn (): string => str_repeat('where a((', 330000),
            static fn (): string => str_repeat('a.', 1500000),
            // Brackets after a name, every one of them searched for its pair.
            static fn (): string => 'where a'.str_repeat('(', 2999993),
            static fn (): string => 'update '.str_repeat('{', 2999993),
            // A byte order mark and a no-break space ahead of a million quoted names.
            static fn (): string => chr(0xEF).chr(0xBB).chr(0xBF).chr(0xC2).chr(0xA0).str_repeat('"A"', 999998),
            // About 750,000 distinct three-character words.
            static function (): string {
                $c = array_merge(range('a', 'z'), range('0', '9'), ['_'], array_map('chr', range(0x80, 0xFF)));
                $f = array_merge(range('a', 'z'), ['_'], array_map('chr', range(0x80, 0xFF)));
                $s = '';
                foreach ($f as $a) {
                    foreach ($c as $b) {
                        foreach ($c as $d) {
                            $s .= $a.$b.$d.' ';
                            if (strlen($s) >= 3000000) {
                                return $s;
                            }
                        }
                    }
                }

                return $s;
            },
            static function (): string {
                $distinct = '';
                for ($i = 1; $i <= 400000; $i++) {
                    $distinct .= "w{$i} ";
                }

                return $distinct;
            },
        ];

        foreach ($inputs as $input) {
            yield $input();
        }
    }

    public function testLooksLikeSqlStaysLinearWithTheJit(): void
    {
        $this->assertLinearRun($this->runLooksLikeSqlInASubprocess(['pcre.jit=1'], 'adversarial'), '1');
    }

    /**
     * In a fresh PHP: setting pcre.jit in this process would not affect a pattern it has
     * already compiled.
     */
    public function testLooksLikeSqlStaysLinearWithoutTheJit(): void
    {
        $this->assertLinearRun($this->runLooksLikeSqlInASubprocess(['pcre.jit=0'], 'adversarial'), '0');
    }

    /**
     * @param  array{jit: string, results: list<array{string, bool, float}>}  $run
     */
    private function assertLinearRun(array $run, string $jit): void
    {
        $this->assertSame($jit, $run['jit']);
        $this->assertCount(count(self::adversarialSqlInputs()), $run['results']);

        // Each took at most about 550 ms on a machine under a load of 12; a scan that restarted
        // per keyword, per quote or per nesting level took from 13 seconds to minutes on these.
        foreach ($run['results'] as [$label, $result, $seconds]) {
            $this->assertFalse($result, $label);
            $this->assertLessThan(8.0, $seconds, $label);
        }
    }

    public function testLooksLikeSqlReadsThreeMegabytesWithinA128MegabyteLimit(): void
    {
        $run = $this->runLooksLikeSqlInASubprocess(['memory_limit=128M'], 'large');

        $this->assertCount(self::LARGE_SQL_INPUT_COUNT, $run['results']);
        foreach ($run['results'] as [$label, $result]) {
            $this->assertFalse($result, $label);
        }
    }

    /**
     * @param  list<string>  $ini
     * @return array{jit: string, results: list<array{string, bool, float}>}
     */
    private function runLooksLikeSqlInASubprocess(array $ini, string $inputs): array
    {
        $script = <<<'PHP'
            require $argv[1];
            $inputs = $argv[2] === 'large'
                ? ShieldCI\AnalyzersCore\Tests\Unit\Support\CodeHelperTest::largeSqlInputs()
                : ShieldCI\AnalyzersCore\Tests\Unit\Support\CodeHelperTest::adversarialSqlInputs();
            $results = [];
            foreach ($inputs as $input) {
                $start = microtime(true);
                $result = ShieldCI\AnalyzersCore\Support\CodeHelper::looksLikeSql($input);
                $results[] = [substr($input, 0, 20), $result, microtime(true) - $start];
            }
            echo "\nRESULT> ", json_encode(['jit' => (string) ini_get('pcre.jit'), 'results' => $results], JSON_INVALID_UTF8_SUBSTITUTE), "\n";
            PHP;

        $command = [PHP_BINARY];
        foreach ([...$ini, 'xdebug.mode=off', 'display_errors=stderr'] as $setting) {
            $command[] = '-d';
            $command[] = $setting;
        }
        array_push($command, '-r', $script, dirname(__DIR__, 3).'/vendor/autoload.php', $inputs);

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + 120;
        $output = '';
        while (proc_get_status($process)['running']) {
            $output .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                $this->fail("The subprocess did not finish within 120 s:\n".$output);
            }
            usleep(50_000);
        }
        $output .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);

        $lines = array_values(preg_grep('/^RESULT> /', explode("\n", $output)) ?: []);
        $this->assertCount(1, $lines, $output);

        /** @var array{jit: string, results: list<array{string, bool, float}>} $run */
        $run = json_decode(substr($lines[0], strlen('RESULT> ')), true, 512, JSON_THROW_ON_ERROR);

        return $run;
    }

    public function testLooksLikeSqlReadsConcatenatedAndSprintfNames(): void
    {
        $sql = [
            "'UPDATE '.\$this->table.' SET a = ?'",
            '$sql = "UPDATE " . $table . " SET a = ?";',
            "' WHERE '.\$col.' = ?'",
            "'JOIN '.\$t.' ON a = b'",
            "'UPDATE '.self::TABLE.' SET a = ?'",
            "'UPDATE '.static::\$table.' SET a = ?'",
            "'UPDATE '.\$this->table().' SET a = ?'",
            "'DELETE FROM '.\$t",
            "'UPDATE '.table().' SET a = ?'",
            "'UPDATE ' . \$tables['users'] . ' SET a = 1'",
            '"UPDATE " . $tables[\'users\'] . " SET a = 1"',
            "'UPDATE ' . \$this->tables[0] . ' SET a = 1'",
            "'UPDATE ' . \$tables[ 'users' ] . ' SET a = 1'",
            "'UPDATE ' . \$rows[\$i]['table'] . ' SET a = 1'",
            "'UPDATE ' . Model::query()->getModel()->getTable() . ' SET a = 1'",
            "'UPDATE ' . \$this->model::TABLE . ' SET a = 1'",
            "'UPDATE ' . \$this?->table . ' SET a = 1'",
            "'UPDATE ' . \\App\\Models\\User::TABLE . ' SET a = 1'",
            "'UPDATE ' . App\\Models\\User::\$table . ' SET a = 1'",
            "'UPDATE ' . config('db.table') . ' SET a = 1'",
            // Quoted around the concatenation.
            '"UPDATE `" . $table . "` SET a = 1"',
            "'UPDATE `' . \$table . '` SET a = 1'",
            '"WHERE `" . $col . "` = ?"',
            '"JOIN `" . $t . "` ON a = b"',
            "'UPDATE [' . \$table . '] SET a = 1'",
            "'UPDATE \"' . \$table . '\" SET a = 1'",
            // Glued to a word, so an alias can follow.
            '"LEFT JOIN {$wpdb->prefix}postmeta pm ON pm.post_id = p.ID"',
            '"UPDATE {$wpdb->prefix}users AS u SET u.a = 1"',
            "'UPDATE ' . \$prefix . 'users u SET u.a = 1'",
            "sprintf('JOIN %susers u ON u.id = p.uid', \$prefix)",
            '"UPDATE wp_{$suffix} SET a = 1"',
            '"UPDATE {$a}{$b} t SET a = 1"',
            "sprintf('UPDATE %s SET a = 1', \$t)",
            "sprintf('WHERE %s = ?', \$c)",
            "sprintf('JOIN %s ON a = b', \$t)",
            "sprintf('UPDATE %1\$s SET a = %2\$d', \$t, 1)",
            "sprintf('DELETE %s FROM %s', \$a, \$t)",
        ];

        foreach ($sql as $string) {
            $this->assertTrue(CodeHelper::looksLikeSql($string), $string);
        }

        $notSql = [
            "'UPDATE '.\$t.' now'",
            "'UPDATE '. ' SET a = 1'",
            "'UPDATE '.\$t.\" SET a = 1\"",
            "'UPDATE '.\$t",
            "'UPDATE '.\$t->(",
            "'UPDATE '.f(.' SET a = 1'",
            "'UPDATE '.X::.' SET a = 1'",
            'It is 100% sure',
            "UPDATE 'x' SET a = 1",
            "'UPDATE `' . \$table . '\" SET a = 1'",
            "'UPDATE `' . \$table SET a = 1'",
            '"UPDATE {$p} users x y SET a = 1"',
            "'UPDATE ' . \$tables[ 'users' . ' SET a = 1'",
            "'UPDATE ' . \$this? . ' SET a = 1'",
            "'UPDATE ' . \\ . ' SET a = 1'",
            "'UPDATE ' . A\\ . ' SET a = 1'",
            "'UPDATE ' . \$a-> . ' SET a = 1'",
            "'UPDATE ' . \$a:: . ' SET a = 1'",
        ];

        foreach ($notSql as $string) {
            $this->assertFalse(CodeHelper::looksLikeSql($string), $string);
        }
    }

    public function testLooksLikeSqlReadsALongPrintfFlagRunOnce(): void
    {
        $start = microtime(true);
        $this->assertFalse(CodeHelper::looksLikeSql('%'.str_repeat('0', 512000).'z'));
        $this->assertFalse(CodeHelper::looksLikeSql('%'.str_repeat(' ', 600000).'z'));
        // Microseconds now; it took seconds, then failed on the backtrack limit.
        $this->assertLessThan(2.0, microtime(true) - $start);

        foreach (['%05d', '%-010.2f', '%1$s', '%2$05d', '%0d', '% d', '%+d', '%x'] as $placeholder) {
            $this->assertTrue(CodeHelper::looksLikeSql("UPDATE {$placeholder} SET a = 1"), $placeholder);
        }
        $this->assertFalse(CodeHelper::looksLikeSql('UPDATE %% SET a = 1'));
    }

    public function testLooksLikeSqlReadsADoubleDashAsACommentOnlyWhenSqlWould(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql("\$counts[\$k]-- ; DB::select('SELECT * FROM t');"));
        $this->assertTrue(CodeHelper::looksLikeSql("\$counts[ \$k ]-- ; DB::select('SELECT * FROM t');"));
        $this->assertTrue(CodeHelper::looksLikeSql("for (\$i = 9; \$i > 0; \$i--) { DB::select('SELECT * FROM t'); }"));
        $this->assertTrue(CodeHelper::looksLikeSql("\$i-- ; DB::select('SELECT * FROM t');"));
        $this->assertTrue(CodeHelper::looksLikeSql("f(x)-- SELECT * FROM t"));
        $this->assertTrue(CodeHelper::looksLikeSql("a --b SELECT * FROM t"));
        $this->assertFalse(CodeHelper::looksLikeSql("a -- SELECT * FROM t"));
        $this->assertFalse(CodeHelper::looksLikeSql("--\tSELECT * FROM t"));
        $this->assertFalse(CodeHelper::looksLikeSql("x --"));
        $this->assertFalse(CodeHelper::looksLikeSql('--'));
    }

    public function testLooksLikeSqlEndsALineCommentAtACarriageReturn(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql("-- note\rSELECT * FROM t"));
        $this->assertTrue(CodeHelper::looksLikeSql("-- note\r\nSELECT * FROM t"));
        $this->assertFalse(CodeHelper::looksLikeSql("It's done\r-- SELECT * FROM t"));
    }

    public function testLooksLikeSqlReadsANoBreakSpaceAsWhitespace(): void
    {
        $nbsp = chr(0xC2).chr(0xA0);

        $this->assertTrue(CodeHelper::looksLikeSql("WHERE{$nbsp}id = 1"));
        $this->assertTrue(CodeHelper::looksLikeSql("SELECT{$nbsp}*{$nbsp}FROM{$nbsp}t"));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE café = 1'));
    }

    public function testLooksLikeSqlReadsAClauseAfterWhereNotOnlyWithItsContinuation(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE NOT deleted AND a = 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE NOT deleted OR a IS NULL'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE NOT deleted ORDER BY id'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE NOT deleted GROUP BY a'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE NOT deleted LIMIT 10'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE NOT deleted LIMIT ?'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE NOT deleted HAVING x'));
        $this->assertFalse(CodeHelper::looksLikeSql('WHERE NOT deleted AND'));
    }

    public function testLooksLikeSqlReadsAGluedLessThanAsAnHtmlTag(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE a < b'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE a<5'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE a <= b'));
        $this->assertTrue(CodeHelper::looksLikeSql('JOIN t ON a < b'));
        // A `<` with a letter or `/` straight after it opens a tag.
        $this->assertFalse(CodeHelper::looksLikeSql('WHERE a<b'));
        $this->assertFalse(CodeHelper::looksLikeSql('JOIN t ON a</b>'));
    }

    public function testLooksLikeSqlReadsPhpAroundCommentMarkers(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql("\$x = \$y -- 1; \$q = 'SELECT * FROM t';"));
        $this->assertTrue(CodeHelper::looksLikeSql("\$x = f(\$y) -- 2; \$q = 'SELECT * FROM t';"));
        $this->assertTrue(CodeHelper::looksLikeSql("\$msg = \"Use /* for all\";\n\$q = 'SELECT * FROM t';"));
        $this->assertTrue(CodeHelper::looksLikeSql('SELECT "a /* b" FROM t'));
        $this->assertTrue(CodeHelper::looksLikeSql('SELECT "it\'s -- here" FROM t'));
        $this->assertTrue(CodeHelper::looksLikeSql("SELECT 'say \"hi' FROM t"));
        // Still comments: a word before `--`, or no digit after it.
        $this->assertFalse(CodeHelper::looksLikeSql("a -- 1 SELECT * FROM t"));
        $this->assertFalse(CodeHelper::looksLikeSql("\$y -- SELECT * FROM t"));
        $this->assertFalse(CodeHelper::looksLikeSql("\$y --"));
        // A double quote that never closes is closed by the end of its line.
        $this->assertFalse(CodeHelper::looksLikeSql("He said \"stop\n/* SELECT * FROM t */"));
    }

    public function testLooksLikeSqlSkipsAByteOrderMark(): void
    {
        $bom = chr(0xEF).chr(0xBB).chr(0xBF);

        $this->assertTrue(CodeHelper::looksLikeSql($bom.'SELECT * FROM t'));
        $this->assertTrue(CodeHelper::looksLikeSql($bom.'WHERE id = 1'));
    }

    public function testLooksLikeSqlReportsATokenizerFailureInsteadOfAnsweringFalse(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $this->expectException(\RuntimeException::class);
            CodeHelper::looksLikeSql('SELECT * FROM t');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    /**
     * A bracket pair is found once and remembered: a later search from an earlier `(` jumps
     * over a remembered pair, or stops at a remembered unclosed one, as the WHERE inside the
     * interpolation searches after the outer WHERE's call has already been read.
     */
    public function testLooksLikeSqlReusesBracketPairsFoundEarlier(): void
    {
        $this->assertFalse(CodeHelper::looksLikeSql('WHERE {x where a(} (b) c'));
        $this->assertFalse(CodeHelper::looksLikeSql('WHERE {x where a(} (b = 1'));
        // The inner WHERE's call was read as part of the outer one's.
        $this->assertFalse(CodeHelper::looksLikeSql('WHERE a(WHERE b(c)) x'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE a(WHERE b(c) = 1) x'));
        // The first brace's search records the second brace as unclosed; the inner WHERE then looks it up.
        $this->assertFalse(CodeHelper::looksLikeSql('WHERE {a WHERE {b'));
    }

    public function testLooksLikeSqlFindsSqlInsideDoubleQuotedStrings(): void
    {
        $sql = [
            '$sql = "SELECT * FROM users WHERE id = $id";',
            'DB::select("select * from users where id = ?", [$id]);',
            'sprintf("DELETE FROM %s", $t)',
            '$q = "UPDATE users SET a = 1";',
            'query: "select * from t"',
            '{"sql":"select * from t"}',
            '" WHERE id = 1',
            '$rows = [\'sql\' => \'SELECT * FROM t WHERE a = 1\'];',
            'Run `select * from t` first',
            'UPDATE "my table" SET a=1',
            'UPDATE `my table` SET a=1',
            'UPDATE [my table] SET a=1',
            'UPDATE "users" SET a=1',
        ];

        foreach ($sql as $string) {
            $this->assertTrue(CodeHelper::looksLikeSql($string), $string);
        }
    }

    public function testLooksLikeSqlRejectsProseAroundWhereAndJoin(): void
    {
        $prose = [
            'Leave blank where not applicable',
            'Hidden where not supported',
            'Only shown where not empty',
            'where not now',
            'WHERE NOT deleted',
            'Show where it is null',
            'the case where it is true',
            'Click where you like?',
            'Go where you like "most"',
            'join me on x = y',
            'Join us on 1 = 1',
            'Join them using (email)',
            'Shown where each is distinct',
            'Shown where each is not distinct',
            'Enter N/A (where not applicable)',
            'Leave blank where not applicable or unknown',
            'Leave blank where not applicable; thanks',
            'Shown where not sure order online',
            'Shown where not set limit reached',
            '<td>Where applicable</td>',
            'Leave blank where applicable</p>',
            '<li>Join us on <b>Friday</b></li>',
            '<a href="/select">Select</a> from',
            '<option value="1">Select from</option>',
        ];

        foreach ($prose as $string) {
            $this->assertFalse(CodeHelper::looksLikeSql($string), $string);
        }
    }

    public function testLooksLikeSqlAcceptsAWhereClauseOnAShortName(): void
    {
        // WHERE, a name, a comparison and a value is the clause shape, in prose or not.
        $this->assertTrue(CodeHelper::looksLikeSql('Pick where x > 5'));
    }

    public function testLooksLikeSqlReadsCommentMarkersInsideSingleQuotesAsText(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql("SELECT CONCAT(a, ' -- ', b) FROM t"));
        $this->assertTrue(CodeHelper::looksLikeSql("SELECT REPLACE(p, '/*', '') FROM t"));
        $this->assertTrue(CodeHelper::looksLikeSql("SELECT '--' AS x FROM t"));
        $this->assertTrue(CodeHelper::looksLikeSql("UPDATE t SET a = '--' WHERE b = 1"));
        // A single quote is closed by the end of its line, as a prose apostrophe never closes.
        $this->assertFalse(CodeHelper::looksLikeSql("It's done\n-- SELECT * FROM t"));
        $this->assertFalse(CodeHelper::looksLikeSql("-- it's\nSELECT 1"));
    }

    public function testLooksLikeSqlAcceptsMoreLikeAndInOperands(): void
    {
        $sql = [
            "WHERE name LIKE CONCAT('%', ?, '%')",
            'WHERE name LIKE LOWER(?)',
            'WHERE name LIKE {$q}',
            'WHERE name LIKE %s',
            'WHERE id IN :ids',
            'WHERE id IN ?',
            "sprintf('WHERE id IN %s', \$list)",
            'WHERE id IN $ids',
            "'WHERE id IN ' . \$list",
            'WHERE id IN {$ids}',
            'WHERE 1.5 = x',
        ];

        foreach ($sql as $string) {
            $this->assertTrue(CodeHelper::looksLikeSql($string), $string);
        }

        $this->assertFalse(CodeHelper::looksLikeSql('Where people like cats'));
        $this->assertFalse(CodeHelper::looksLikeSql('where people like cats (a lot)'));
        $this->assertFalse(CodeHelper::looksLikeSql('The cats where in it'));
    }

    public function testLooksLikeSqlFindsSqlAroundLongParts(): void
    {
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE '.str_repeat('a', 10000).' = 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('WHERE '.str_repeat('a', 100000).' = 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('UPDATE '.str_repeat('a', 100000).' SET b = 1'));
        $this->assertTrue(CodeHelper::looksLikeSql('DELETE '.implode(', ', array_fill(0, 3000, 'tbl_name')).' FROM t'));
        $this->assertTrue(CodeHelper::looksLikeSql('SELECT '.str_repeat('x ', 500000).'FROM t'));
        $this->assertTrue(CodeHelper::looksLikeSql('UPDATE `'.str_repeat('a', 100000).'` SET b = 1'));
    }

    public function testLooksLikeSqlIgnoresAnHtmlSelect(): void
    {
        $this->assertFalse(CodeHelper::looksLikeSql('<select name="c"><option>Pick from list</option></select>'));
        $this->assertFalse(CodeHelper::looksLikeSql('</select> from'));
    }

    public function testLooksLikeSqlDetectsFurtherForms(): void
    {
        $sql = [
            'UPDATE {$this->getTable()} SET a = 1',
            'UPDATE $this->table SET a = 1',
            'UPDATE $this->table() SET a = 1',
            'JOIN {$this->posts()} p ON p.id = 1',
            'INSERT OR IGNORE INTO t',
            'INSERT OR REPLACE INTO t',
            'INSERT /* x */ INTO t',
            "INSERT -- x\nINTO t",
            'DELETE /* x */ FROM t',
            'DELETE t1.* FROM t1',
            'DELETE QUICK FROM t',
            'WHERE café = 1',
            'WHERE NOT (a = 1)',
            'WHERE (id) = 1',
            'JOIN t ON t.id IN (1)',
            'JOIN t ON t.id IS NULL',
            'WHERE name LIKE $1',
            'WHERE name LIKE :name',
            'WHERE name LIKE "x%"',
            'WHERE a IS TRUE',
            'WHERE a IS NOT FALSE',
            'WHERE a IS DISTINCT FROM b',
            'WHERE a REGEXP ?',
            'WHERE a <=> ?',
            'STRAIGHT_JOIN t ON a = b',
            'UPDATE t SET a := ?',
            'UPDATE [dbo].[t] SET a = 1',
            'NATURAL LEFT OUTER JOIN t',
            'WHERE 1 = 1',
            'WHERE 1=1 AND a = ?',
        ];

        foreach ($sql as $string) {
            $this->assertTrue(CodeHelper::looksLikeSql($string), $string);
        }
    }

    public function testLooksLikeSqlRejectsIncompleteForms(): void
    {
        $notSql = [
            'UPDATE $table SET ',
            'UPDATE t SET a',
            'UPDATE [t SET a = 1',
            'UPDATE {$t SET a = 1',
            'JOIN t ON',
            'JOIN t USING',
            'WHERE',
            'WHERE a',
            'WHERE NOT',
            'WHERE a LIKE',
            'WHERE a IS',
            'WHERE a IN',
            'INSERT',
            'INSERT OR',
            'DELETE',
            'DELETE t,',
            'DELETE t.',
            'CROSS JOIN',
            'NATURAL INNER',
            'Join "us on a = 1',
            'where `a = 1',
            '/* SELECT * FROM t */',
            '-- SELECT * FROM t',
            'DELETE * FROM t',
        ];

        foreach ($notSql as $string) {
            $this->assertFalse(CodeHelper::looksLikeSql($string), $string);
        }
    }

    public function testLooksLikeSqlAcceptsInterpolatedNamesAndRicherClauses(): void
    {
        $sql = [
            'UPDATE $table SET a = 1',
            'UPDATE {$table} SET a = 1',
            'UPDATE `{$this->table}` SET a = 1',
            'WHERE {$col} = ?',
            'JOIN {$t} ON a = b',
            'UPDATE t1, t2 SET t1.a = t2.a',
            'UPDATE "my table" SET a=1',
            'UPDATE LOW_PRIORITY IGNORE t SET a=1',
            'DELETE t1 FROM t1',
            'DELETE t1, t2 FROM t1 INNER JOIN t2',
            'WHERE LOWER(email) = ?',
            'WHERE (a = 1 OR b = 2)',
            'WHERE x BETWEEN 1 AND 2',
            'WHERE NOT deleted AND a = 1',
            'WHERE EXISTS (select 1)',
            'WHERE NOT EXISTS (select 1)',
            'WHERE name ILIKE ?',
            'LEFT JOIN t ON (t.id = u.id)',
            'JOIN `t` `x` ON x.id = 1',
            'INSERT IGNORE INTO t',
            'Failed where status=500',
            'Delete from cart',
            'Insert into clipboard',
        ];

        foreach ($sql as $string) {
            $this->assertTrue(CodeHelper::looksLikeSql($string), $string);
        }
    }

    public function testLooksLikeSqlRejectsProseNearTheClauseShapes(): void
    {
        $prose = [
            'Update profile set',
            'Update the set list',
            'Natural join of two tables',
            'Cross join forces with them',
            'Go where not many have gone',
            'SELECT 1',
            'select now()',
        ];

        foreach ($prose as $string) {
            $this->assertFalse(CodeHelper::looksLikeSql($string), $string);
        }
    }

    public function testLooksLikeSqlCannotTellACrossJoinAtTheEndFromProse(): void
    {
        // `a CROSS JOIN b` and `Cross join forces` have the same shape.
        $this->assertTrue(CodeHelper::looksLikeSql('Cross join forces'));
        $this->assertTrue(CodeHelper::looksLikeSql('SELECT * FROM a CROSS JOIN b'));
        $this->assertTrue(CodeHelper::looksLikeSql('CROSS JOIN sizes s WHERE'));
        $this->assertTrue(CodeHelper::looksLikeSql('NATURAL LEFT JOIN t, u'));
    }
}
