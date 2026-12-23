<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\MessageHelper;

class MessageHelperTest extends TestCase
{
    private const REDACTION_FAILED = '[error message withheld: redaction failed]';

    public function testShortMessageReturnedUnchanged(): void
    {
        $message = 'This is a short error message';
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function keyLookbehindCases(): array
    {
        return [
            'key in prose' => ['Connection failed: password=hunter2 for user bob', 'Connection failed: password=*** for user bob'],
            'key after an escape run' => ["abc\e[0mapi_key: hunter2", 'abc api_key: ***'],
        ];
    }

    /**
     * The key patterns once put a case-insensitive group of different-length words
     * inside a lookbehind, which PCRE2 before 10.43 (PHP 8.1 to 8.3) cannot compile,
     * so every message was withheld there (#275). LookbehindPortabilityTest guards
     * the pattern shape where CI's PCRE2 is newer.
     */
    #[DataProvider('keyLookbehindCases')]
    public function testKeyPatternsCompileOnPcre2Before1043(string $message, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($message));
    }

    public function testTruncatesLongMessage(): void
    {
        $result = MessageHelper::sanitizeErrorMessage(str_repeat('a', 250));

        $this->assertSame(203, strlen($result));
        $this->assertStringEndsWith('...', $result);
    }

    public function testRespectsCustomMaxLength(): void
    {
        $result = MessageHelper::sanitizeErrorMessage(str_repeat('b', 150), 100);

        $this->assertSame(103, strlen($result));
        $this->assertStringEndsWith('...', $result);
    }

    public function testExactMaxLengthNotTruncated(): void
    {
        $message = str_repeat('c', 200);
        $result = MessageHelper::sanitizeErrorMessage($message);

        $this->assertSame($message, $result);
        $this->assertStringEndsNotWith('...', $result);
    }

    public function testEmptyStringReturned(): void
    {
        $this->assertSame('', MessageHelper::sanitizeErrorMessage(''));
    }

    public function testRedactsRedisConnectionString(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('redis://myuser:mypassword@localhost:6379');

        $this->assertStringContainsString('redis://***:***@localhost:6379', $result);
        $this->assertStringNotContainsString('mypassword', $result);
    }

    public function testRedactsMysqlConnectionString(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('mysql://root:secret123@localhost/mydb');

        $this->assertStringContainsString('mysql://***:***@localhost/mydb', $result);
        $this->assertStringNotContainsString('secret123', $result);
    }

    public function testRedactsPasswordParameters(): void
    {
        $cases = [
            'password=secret123' => 'password=***',
            'pwd=mypassword' => 'pwd=***',
            'pass=12345' => 'pass=***',
            'passwd=admin123' => 'passwd=***',
            'PASSWORD=CAPS' => 'PASSWORD=***',
        ];

        foreach ($cases as $input => $expected) {
            $this->assertStringContainsString($expected, MessageHelper::sanitizeErrorMessage("Error: $input"));
        }
    }

    public function testRedactsApiKeysAndTokens(): void
    {
        $cases = [
            'api_key=sk_live_abc123' => 'api_key=***',
            'apikey=1234567890' => 'apikey=***',
            'token=bearer_abc123' => 'token=***',
            'auth_token=xyz789' => 'auth_token=***',
            'bearer abc123xyz' => 'bearer ***',
        ];

        foreach ($cases as $input => $expected) {
            $this->assertStringContainsString($expected, MessageHelper::sanitizeErrorMessage("Auth: $input"));
        }
    }

    public function testRedactsPrivateKeysAndSecrets(): void
    {
        $cases = [
            'private_key=-----BEGIN' => 'private_key=***',
            'secret=supersecret123' => 'secret=***',
            'client_secret=oauth' => 'client_secret=***',
        ];

        foreach ($cases as $input => $expected) {
            $this->assertStringContainsString($expected, MessageHelper::sanitizeErrorMessage("Error: $input"));
        }
    }

    public function testRedactsAwsAccessKeys(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('AWS Error with key AKIAIOSFODNN7EXAMPLE');

        $this->assertStringContainsString('AKIA***', $result);
        $this->assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $result);
    }

    public function testRedactsInternalIpAddresses(): void
    {
        $cases = [
            'Connection to 10.0.0.5 failed',
            'Server at 192.168.1.100 unreachable',
            'Host 172.16.0.1 timeout',
            'Network 172.31.255.255 error',
        ];

        foreach ($cases as $input) {
            $this->assertStringContainsString('***.*.*.*', MessageHelper::sanitizeErrorMessage($input));
        }
    }

    public function testPreservesPublicIps(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('Connection to 8.8.8.8 failed');

        $this->assertStringContainsString('8.8.8.8', $result);
    }

    public function testRedactsMultipleSensitivePatternsAtOnce(): void
    {
        $message = 'Failed to connect redis://admin:pass123@10.0.0.5:6379 with token=secret_abc';
        $result = MessageHelper::sanitizeErrorMessage($message);

        $this->assertStringContainsString('redis://***:***@', $result);
        $this->assertStringContainsString('***.*.*.*', $result);
        $this->assertStringContainsString('token=***', $result);
        $this->assertStringNotContainsString('pass123', $result);
        $this->assertStringNotContainsString('secret_abc', $result);
    }

    public function testRedactsThenTruncates(): void
    {
        $message = 'Error with redis://user:password@localhost '.str_repeat('x', 200);
        $result = MessageHelper::sanitizeErrorMessage($message);

        $this->assertStringContainsString('redis://***:***@localhost', $result);
        $this->assertStringNotContainsString('password', $result);
        $this->assertStringEndsWith('...', $result);
        $this->assertLessThanOrEqual(203, strlen($result));
    }

    public function testTruncationDoesNotSplitTwoByteCharacter(): void
    {
        $result = MessageHelper::sanitizeErrorMessage(str_repeat('a', 199).'é'.'tail');

        $this->assertSame(str_repeat('a', 199).'...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testTruncationDoesNotSplitThreeByteCharacter(): void
    {
        $result = MessageHelper::sanitizeErrorMessage(str_repeat('a', 198).'€'.'tail');

        $this->assertSame(str_repeat('a', 198).'...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testTruncationDoesNotSplitFourByteCharacterAtAnyOffset(): void
    {
        // The cut falls after 1, 2 and 3 of the emoji's 4 bytes.
        foreach ([199, 198, 197] as $prefixLength) {
            $result = MessageHelper::sanitizeErrorMessage(str_repeat('a', $prefixLength).'😀'.'tail');

            $this->assertSame(str_repeat('a', $prefixLength).'...', $result, "prefix {$prefixLength}");
            $this->assertSame(1, preg_match('//u', $result), "prefix {$prefixLength}");
        }
    }

    public function testTruncationOnCharacterBoundaryKeepsWholeCharacter(): void
    {
        // 'é' ends exactly at the cut, so nothing is stepped back over.
        $result = MessageHelper::sanitizeErrorMessage(str_repeat('a', 198).'é'.'tail');

        $this->assertSame(str_repeat('a', 198).'é...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testTruncationAtZeroLengthReturnsOnlyEllipsis(): void
    {
        $this->assertSame('...', MessageHelper::sanitizeErrorMessage('é', 0));
    }

    public function testTruncationWithSmallLengthDropsSplitCharacter(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('é€', 3);

        $this->assertSame('é...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testTruncationCutsStrayContinuationBytesWhereTheyFall(): void
    {
        // Invalid input: a run of bare continuation bytes has no character to protect,
        // so the cut stays at the byte budget, as it did before the UTF-8 fix.
        $message = str_repeat('a', 10).str_repeat(chr(0x80), 10);

        $this->assertSame(
            str_repeat('a', 10).str_repeat(chr(0x80), 5).'...',
            MessageHelper::sanitizeErrorMessage($message, 15)
        );
    }

    public function testTruncationOfLeadingStrayContinuationBytesStaysInsideTheString(): void
    {
        $this->assertSame(
            chr(0x80).chr(0x80).'...',
            MessageHelper::sanitizeErrorMessage(str_repeat(chr(0x80), 4), 2)
        );
    }

    public function testNegativeMaxLengthIsTreatedAsZeroForMultibyteInput(): void
    {
        // substr() with a negative length counts from the end of the string, which
        // split 'é' and kept text instead of dropping it.
        $result = MessageHelper::sanitizeErrorMessage('aé', -1);

        $this->assertSame('...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testNegativeMaxLengthIsTreatedAsZeroForAsciiInput(): void
    {
        $this->assertSame('...', MessageHelper::sanitizeErrorMessage('abc', -1));
    }

    public function testNegativeMaxLengthLeavesEmptyStringUnchanged(): void
    {
        $this->assertSame('', MessageHelper::sanitizeErrorMessage('', -1));
    }

    public function testTruncationKeepsWholeCharacterBeforeStrayContinuationByte(): void
    {
        // Invalid input: a complete emoji, then a stray continuation byte at the cut.
        // The step-back must not walk into the emoji and leave its bare lead byte.
        $emoji = chr(0xF0).chr(0x9F).chr(0x98).chr(0x80);
        $result = MessageHelper::sanitizeErrorMessage($emoji.chr(0x80).'tail', 4);

        $this->assertSame($emoji.'...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testTruncationKeepsWholeCharacterBeforeStrayContinuationByteAfterPrefix(): void
    {
        $emoji = chr(0xF0).chr(0x9F).chr(0x98).chr(0x80);
        $result = MessageHelper::sanitizeErrorMessage('a'.$emoji.chr(0x80).'tail', 5);

        $this->assertSame('a'.$emoji.'...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testTruncationKeepsTwoByteCharacterBeforeStrayContinuationByte(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('é'.chr(0x80).'x', 2);

        $this->assertSame('é...', $result);
        $this->assertSame(1, preg_match('//u', $result));
    }

    public function testTruncationDoesNotDropAsciiBeforeStrayContinuationBytes(): void
    {
        $this->assertSame(
            'ab'.chr(0x80).'...',
            MessageHelper::sanitizeErrorMessage('ab'.chr(0x80).chr(0x80), 3)
        );
    }

    // ---------------------------------------------------------------------
    // Keyed secrets: one key=value / key: value rule for every sensitive key
    // ---------------------------------------------------------------------

    public function testRedactsAppKey(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('Bad env APP_KEY=base64:c2VjcmV0c2VjcmV0c2VjcmV0c2VjcmV0MTI=');

        $this->assertSame('Bad env APP_KEY=***', $result);
    }

    public function testRedactsSpaceSeparatedClientSecretWithColon(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('client secret: hunter2');

        $this->assertSame('client secret: ***', $result);
    }

    public function testReplacesNewlinesAndControlCharactersWithASingleSpace(): void
    {
        $this->assertSame('line one line two', MessageHelper::sanitizeErrorMessage("line one\nline two"));
        $this->assertSame('a b c d e', MessageHelper::sanitizeErrorMessage("a\r\nb\tc\x00\x01d\x7Fe"));
        $this->assertSame('x y', MessageHelper::sanitizeErrorMessage("x\r\n\r\n\t\ty"));
    }

    public function testDoesNotTakeAValueFromTheNextLine(): void
    {
        // A value must sit on the same line as its separator. The line break is still
        // folded to a space afterwards, so the output stays on one line.
        $result = MessageHelper::sanitizeErrorMessage("password:\n  host: db");

        $this->assertSame('password:   host: db', $result);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function underscoreTokenKeys(): array
    {
        return [
            'access_token' => ['access_token=abc123', 'access_token=***'],
            'refresh_token' => ['refresh_token=abc123', 'refresh_token=***'],
            'id_token' => ['id_token=abc123', 'id_token=***'],
        ];
    }

    #[DataProvider('underscoreTokenKeys')]
    public function testRedactsTokenKeysWithAPrefix(string $input, string $expected): void
    {
        $result = MessageHelper::sanitizeErrorMessage("OAuth failed: {$input}&scope=read");

        $this->assertSame("OAuth failed: {$expected}&scope=read", $result);
    }

    public function testRedactsKeyThatContainsSecretBeforeOtherWords(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('aws_secret_access_key=wJalrXUtnFEMI/K7MDENG');

        $this->assertSame('aws_secret_access_key=***', $result);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function colonSeparatedSecrets(): array
    {
        return [
            'password' => ['password: hunter2', 'password: ***'],
            'token' => ['token: abc123', 'token: ***'],
            'client_secret' => ['client_secret: abc123', 'client_secret: ***'],
        ];
    }

    #[DataProvider('colonSeparatedSecrets')]
    public function testRedactsColonSeparatedSecrets(string $input, string $expected): void
    {
        $this->assertSame("Config error ({$expected})", MessageHelper::sanitizeErrorMessage("Config error ({$input})"));
    }

    public function testRedactsJsonEncodedSecret(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('Response: {"user":"bob","password":"hunter2"}');

        $this->assertSame('Response: {"user":"bob","password":"***"}', $result);
    }

    public function testRedactsWholeQuotedValueContainingSpaces(): void
    {
        $this->assertSame("password='***' rejected", MessageHelper::sanitizeErrorMessage("password='correct horse' rejected"));
        $this->assertSame('password="***" rejected', MessageHelper::sanitizeErrorMessage('password="correct horse" rejected'));
    }

    public function testRedactsQuotedValueHonouringBackslashEscapes(): void
    {
        $bs = chr(92);
        $result = MessageHelper::sanitizeErrorMessage('{"password":"a'.$bs.'"b c'.$bs.$bs.'","user":"bob"}');

        $this->assertSame('{"password":"***","user":"bob"}', $result);
    }

    public function testRedactsUnterminatedQuotedValueToTheEnd(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('Parse error near password="correct horse battery');

        $this->assertSame('Parse error near password="***', $result);
    }

    public function testRedactsPhpArraySyntax(): void
    {
        $result = MessageHelper::sanitizeErrorMessage("Invalid config ['password' => 'hunter2', 'host' => 'db']");

        $this->assertSame("Invalid config ['password' => '***', 'host' => 'db']", $result);
    }

    public function testRedactsCamelCaseJsonKeys(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('{"accessToken":"abc","clientSecret":"def","apiKey":"ghi"}');

        $this->assertSame('{"accessToken":"***","clientSecret":"***","apiKey":"***"}', $result);
    }

    public function testRedactsDottedAndDashedKeys(): void
    {
        $this->assertSame('database.connections.mysql.password=***', MessageHelper::sanitizeErrorMessage('database.connections.mysql.password=hunter2'));
        $this->assertSame('X-Api-Key: ***', MessageHelper::sanitizeErrorMessage('X-Api-Key: abc123'));
        $this->assertSame('DB_PASS=***', MessageHelper::sanitizeErrorMessage('DB_PASS=hunter2'));
    }

    public function testRedactsNestedSecretAssignmentKeepingInnerKey(): void
    {
        $this->assertSame('Auth: api_key=***', MessageHelper::sanitizeErrorMessage('Auth: api_key=sk_live_abc123'));
        $this->assertSame('Auth: bearer ***', MessageHelper::sanitizeErrorMessage('Auth: bearer abc123xyz'));
    }

    public function testRedactsSqlComparisonOnSecretColumn(): void
    {
        $result = MessageHelper::sanitizeErrorMessage("SQLSTATE[42000] (SQL: select * from users where password = 'hunter2')");

        $this->assertSame("SQLSTATE[42000] (SQL: select * from users where password = '***')", $result);
    }

    public function testKeepsMysqlUsingPasswordYesNoIndicator(): void
    {
        $yes = "SQLSTATE[HY000] [1045] Access denied for user 'root'@'localhost' (using password: YES)";
        $no = "SQLSTATE[HY000] [1045] Access denied for user 'root'@'localhost' (using password: NO)";

        $this->assertSame($yes, MessageHelper::sanitizeErrorMessage($yes));
        $this->assertSame($no, MessageHelper::sanitizeErrorMessage($no));
    }

    // ---------------------------------------------------------------------
    // Connection strings
    // ---------------------------------------------------------------------

    public function testRedactsDsnPasswordContainingSlash(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('Could not connect to mysql://root:pa/ss@db:3306/app');

        $this->assertSame('Could not connect to mysql://***:***@db:3306/app', $result);
    }

    public function testRedactsDsnPasswordUpToTheLastAtSign(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('mysql://root:p@ss/w@rd@db/app failed');

        $this->assertSame('mysql://***:***@db/app failed', $result);
    }

    public function testRedactsDsnWithEmptyUser(): void
    {
        $this->assertSame('redis://***:***@cache:6379', MessageHelper::sanitizeErrorMessage('redis://:s3cret@cache:6379'));
    }

    public function testRedactsUrlWithTokenOnlyUserinfo(): void
    {
        $this->assertSame(
            'fatal: https://***:***@github.com/org/repo.git not found',
            MessageHelper::sanitizeErrorMessage('fatal: https://ghp_abc123@github.com/org/repo.git not found')
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function urlsWithoutCredentials(): array
    {
        return [
            'plain path' => ['GET https://example.com/path/to/thing failed'],
            'at sign in path' => ['GET https://example.com/user@x failed'],
            'scoped package path' => ['GET https://registry.npmjs.org/@scope/pkg failed'],
            'email in query' => ['GET https://example.com/path?email=a@b.c failed'],
            'email in query with port' => ['GET https://example.com:8080/path?email=a@b.c failed'],
        ];
    }

    #[DataProvider('urlsWithoutCredentials')]
    public function testLeavesUrlsWithoutCredentialsUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message));
    }

    public function testRedactsCredentialedUrlWhoseQueryAlsoHasAnAtSign(): void
    {
        // A password may contain '/', so with a ':' in the userinfo the credentials run to
        // the last '@' of the word. That over-redacts the host here, but leaks nothing.
        $result = MessageHelper::sanitizeErrorMessage('GET https://u:p@example.com/x?email=a@b.c failed');

        $this->assertStringNotContainsString('u:p', $result);
        $this->assertSame('GET https://***:***@b.c failed', $result);
    }

    // ---------------------------------------------------------------------
    // Authorization schemes
    // ---------------------------------------------------------------------

    public function testRedactsAuthorizationBasicHeader(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('Request failed with header Authorization: Basic dXNlcjpwYXNz');

        $this->assertSame('Request failed with header Authorization: Basic ***', $result);
    }

    public function testRedactsBareBasicCredentials(): void
    {
        $this->assertSame('sent Basic *** to proxy', MessageHelper::sanitizeErrorMessage('sent Basic dXNlcjpwYXNz to proxy'));
        $this->assertSame('sent basic *** to proxy', MessageHelper::sanitizeErrorMessage('sent basic YWRtaW46c2VjcmV0MTIz to proxy'));
    }

    public function testRedactsAuthorizationBearerHeaderKeepingScheme(): void
    {
        $result = MessageHelper::sanitizeErrorMessage('Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.abc.def');

        $this->assertSame('Authorization: Bearer ***', $result);
    }

    public function testLeavesAuthorizationWithOnlyASchemeWordUnchanged(): void
    {
        // A scheme word with no token after it carries no credential.
        $this->assertSame('Authorization: Basic', MessageHelper::sanitizeErrorMessage('Authorization: Basic'));
    }

    // ---------------------------------------------------------------------
    // No false positives on benign text
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function benignMessages(): array
    {
        $bs = chr(92);

        return [
            'class not found' => ['Class "App'.$bs.'Models'.$bs.'User" not found'],
            'sql error' => ['SQLSTATE[HY000] [2002] Connection refused (SQL: select * from users where id = 1)'],
            'undefined array key' => ['Undefined array key "token"'],
            'validation message' => ['The password field is required.'],
            'undefined method' => ['Call to undefined method Foo::secret()'],
            'file path' => ['file_get_contents(/var/www/app/config/secrets.php): Failed to open stream'],
            'generic error prefix' => ['Error: Connection refused'],
            'url' => ['https://example.com/path/to/thing'],
            'token mismatch' => ['Token mismatch: expected X'],
            'csrf token mismatch' => ['CSRF token mismatch.'],
            'author is not auth' => ['author: Jane Doe'],
            'bypass is not pass' => ['bypass: enabled'],
            'passed is not pass' => ['passed: 3 of 4'],
            'basic prose' => ['Basic authentication failed for user'],
            'basic short word' => ['Basic AUTH not supported'],
            'static secret call' => ['Foo::secret::bar is invalid'],
            'git ssh remote' => ['git@github.com:org/repo.git: Permission denied'],
        ];
    }

    #[DataProvider('benignMessages')]
    public function testLeavesBenignMessagesUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    // ---------------------------------------------------------------------
    // Pathological input
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function pathologicalInputs(): array
    {
        return [
            'repeated password=' => [str_repeat('password=', 12000)],
            'repeated password="' => [str_repeat('password="', 10000)],
            'repeated a:' => [str_repeat('a:', 50000)],
            'repeated double quote' => [str_repeat('"', 100000)],
            'repeated single quote after key' => ['token=\''.str_repeat("'", 100000)],
            'repeated scheme without at sign' => [str_repeat('a://b:', 17000)],
            'repeated scheme after at sign' => ['x@'.str_repeat('a://b:', 17000)],
            'repeated scheme then distant at sign' => [str_repeat('a://b:', 17000).' @'],
            'long key identifier' => [str_repeat('password', 12500).'='],
            'long non-key identifier' => [str_repeat('a', 100000).':x'],
            'repeated basic' => [str_repeat('Basic ', 17000)],
            'repeated pem header' => [str_repeat('-----BEGIN PRIVATE KEY-----', 3800)],
            'repeated jwt prefix' => [str_repeat('eyJ.', 25000)],
            'repeated cookie header' => [str_repeat('Cookie: a=', 10000)],
            'repeated bracket quote' => [str_repeat('["', 50000)],
            'repeated bracket quote after key' => ['secret='.str_repeat('["', 50000)],
            'repeated authorization header' => [str_repeat('Authorization: ', 6700)],
            'repeated mysql command' => [str_repeat('mysql ', 17000)],
            'repeated password flag' => [str_repeat('--password ', 9100)],
            'long cookie name without equals' => ['Cookie: '.str_repeat('a', 100000)],
        ];
    }

    #[DataProvider('pathologicalInputs')]
    public function testPathologicalInputCompletesQuicklyWithoutFailingRedaction(string $input): void
    {
        $this->assertGreaterThanOrEqual(100000, strlen($input));

        $start = $this->cpuSeconds();
        $result = MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX);
        $elapsed = $this->cpuSeconds() - $start;

        // Each input takes a few milliseconds of CPU; a catastrophic pattern takes seconds
        // or hits the backtrack limit. CPU time is not inflated by other load.
        $this->assertLessThan(5.0, $elapsed);
        $this->assertNotSame(self::REDACTION_FAILED, $result);
    }

    public function testFailsClosedWhenTheRegexEngineGivesUp(): void
    {
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');

        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');

            $result = MessageHelper::sanitizeErrorMessage('password=hunter2 and more text');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame(self::REDACTION_FAILED, $result);
    }

    // ---------------------------------------------------------------------
    // Round 2: false positives that must pass through unchanged
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function reviewFalsePositives(): array
    {
        return [
            // A1: file paths and file names
            'A1 middleware path with line' => ['/app/Http/Middleware/VerifyCsrfToken.php:12'],
            'A1 array key then config path' => ['Undefined array key "password" in /app/config/auth.php:12'],
            'A1 service path with line' => ['/var/www/app/Services/PasswordService.php:88'],
            'A1 relative path with line' => ['config/secrets.php:3: syntax error'],
            'A1 yaml file name' => ['secrets.yml: permission denied'],
            'A1 guard file name' => ['TokenGuard.php: Undefined index'],
            'A1 auth file name' => ['auth.php: config missing'],
            // A2: keys that are not secrets, and values that are code
            'A2 max_tokens colon' => ['max_tokens: 4096'],
            'A2 max_tokens equals' => ['max_tokens=4096'],
            'A2 too many tokens' => ['Too many tokens: 5000 > 4096'],
            'A2 token_count' => ['token_count: 12'],
            'A2 TOKEN_TTL' => ['TOKEN_TTL=60'],
            'A2 password_timeout' => ["'password_timeout' => 10800"],
            'A2 passwords broker' => ["'passwords' => 'users'"],
            'A2 auth map' => ["'auth' => ['guard' => 'web']"],
            'A2 secret from env call' => ["'secret' => env('JWT_SECRET')"],
            'A2 secret from static call' => ['"secret" => Config::get($key)'],
            'A2 validation errors json' => ['{"errors":{"password":["The password field is required."]}}'],
            // A3: prose after a colon
            'A3 invalid token' => ['Invalid token: expected string'],
            'A3 unexpected token' => ['Unexpected token: punc ())'],
            'A3 auth failed' => ['auth: failed for user root'],
            'A3 credentials invalid' => ['credentials: invalid'],
            'A3 pass fail counts' => ['pass: 3, fail: 1'],
            'A3 token count' => ['Token: 3 of 4'],
            'A3 password validation sentence' => ['password: The password must be at least 8 characters.'],
            // A4: bare Basic that does not decode to user:password
            'A4 basic word' => ['Basic Laravel123 setup failed'],
            // C1/C4 negatives
            'C1 stripe prefix alone' => ['Set sk_test in your env'],
            'C1 github prefix alone' => ['Tokens look like ghp_ followed by 36 characters'],
            'C1 short github token' => ['ghp_abc is too short'],
            'C1 short slack token' => ['xoxb-123 is invalid'],
            'C1 jwt prefix alone' => ['JWTs start with eyJ'],
            'C4 pdo flag elsewhere' => ['Run phpunit -pdo-tests first'],
            'C4 mysql port flag' => ['mysql -P3306 -uroot app'],
        ];
    }

    #[DataProvider('reviewFalsePositives')]
    public function testLeavesReviewFalsePositivesUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    public function testColonFormStopWordValueIsProse(): void
    {
        $this->assertSame('token: expected ")" got "]"', MessageHelper::sanitizeErrorMessage('token: expected ")" got "]"'));
    }

    // ---------------------------------------------------------------------
    // Round 2: leaks
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function reviewLeaks(): array
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sig';

        return [
            // B1: bracketed lists and single-entry objects of quoted scalars
            'B1 list after equals' => ['secret=["hunter2"]', 'secret=["***"]'],
            'B1 list after colon' => ['api_key: ["abc123"]', 'api_key: ["***"]'],
            'B1 parenthesised value' => ['password=("hunter2")', 'password=("***")'],
            'B1 value object' => ['"secret":{"value":"hunter2"}', '"secret":{"value":"***"}'],
            'B1 list of two' => ["secret=['a b', 'c']", "secret=['***', '***']"],
            // B2: unquoted values run through quote and brace characters
            'B2 double quote inside' => ['password=ab"cd', 'password=***'],
            'B2 quote and brace inside' => ['DB_PASSWORD=Xy"9}k', 'DB_PASSWORD=***'],
            'B2 brace inside' => ['password=ab}cd', 'password=***'],
            'B2 single quote inside' => ["token=abc'def", 'token=***'],
            'B2 parenthesis inside' => ['password=hunter2(x)', 'password=***)'],
            // B3: Authorization with any scheme
            'B3 github token scheme' => ['Authorization: token ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'Authorization: token ***'],
            'B3 Token scheme' => ['Authorization: Token abc123', 'Authorization: Token ***'],
            'B3 Negotiate scheme' => ['Authorization: Negotiate YIIabc', 'Authorization: Negotiate ***'],
            'B3 AWS signature' => ['Authorization: AWS4-HMAC-SHA256 Credential=AKIA/x, Signature=abc', 'Authorization: AWS4-HMAC-SHA256 ***'],
            'B3 Digest' => ['Authorization: Digest username="u", response="abc"', 'Authorization: Digest ***'],
            'B3 proxy authorization' => ['Proxy-Authorization: Basic dXNlcjpwYXNz', 'Proxy-Authorization: Basic ***'],
            'B3 quoted json header' => ['{"Authorization":"Bearer abc123","Accept":"json"}', '{"Authorization":"Bearer ***","Accept":"json"}'],
            'B3 bare bearer' => ['sent Bearer abc123 upstream', 'sent Bearer *** upstream'],
            // C1: known token prefixes with no key
            'C1 ghp' => ['token ghp_abcdefghijklmnopqrstuvwxyz0123456789 rejected', 'token ghp_*** rejected'],
            'C1 gho' => ['gho_abcdefghijklmnopqrstuvwxyz0123456789', 'gho_***'],
            'C1 ghu' => ['ghu_abcdefghijklmnopqrstuvwxyz0123456789', 'ghu_***'],
            'C1 ghs' => ['ghs_abcdefghijklmnopqrstuvwxyz0123456789', 'ghs_***'],
            'C1 ghr' => ['ghr_abcdefghijklmnopqrstuvwxyz0123456789', 'ghr_***'],
            'C1 github_pat' => ['github_pat_11ABCDEFG0123456789_abcdefghij', 'github_pat_***'],
            'C1 stripe live secret' => ['key sk_live_51Habcdefghijklmnop failed', 'key sk_live_*** failed'],
            'C1 stripe test restricted' => ['rk_test_51Habcdefghijklmnop', 'rk_test_***'],
            'C1 slack bot token' => ['xoxb-1234-5678-abcdef', 'xoxb-***'],
            'C1 jwt' => ["Invalid JWT {$jwt} given", 'Invalid JWT eyJ*** given'],
            'C1 slack webhook' => ['POST https://hooks.slack.com/services/T000/B000/XXXXXXXXXXXXXXXXXXXXXXXX failed', 'POST https://hooks.slack.com/services/*** failed'],
            // C2: cookies and session keys
            'C2 cookie header' => ['Cookie: laravel_session=eyJpdiI6abc; XSRF-TOKEN=def', 'Cookie: laravel_session=***; XSRF-TOKEN=***'],
            'C2 set-cookie header' => ['Set-Cookie: laravel_session=abc; path=/; httponly', 'Set-Cookie: laravel_session=***; path=***; httponly'],
            'C2 bare session key' => ['session laravel_session=abc expired', 'session laravel_session=*** expired'],
            // C3: PEM private key bodies
            'C3 private key' => ['-----BEGIN PRIVATE KEY----- MIIEvQIBADANBg -----END PRIVATE KEY-----', '-----BEGIN PRIVATE KEY----- *** -----END PRIVATE KEY-----'],
            'C3 rsa multi-line' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIEow\nIBAAKC\n-----END RSA PRIVATE KEY-----", '-----BEGIN RSA PRIVATE KEY----- *** -----END RSA PRIVATE KEY-----'],
            'C3 ec' => ['x -----BEGIN EC PRIVATE KEY----- MHc -----END EC PRIVATE KEY----- y', 'x -----BEGIN EC PRIVATE KEY----- *** -----END EC PRIVATE KEY----- y'],
            'C3 openssh' => ['-----BEGIN OPENSSH PRIVATE KEY----- b3Bl -----END OPENSSH PRIVATE KEY-----', '-----BEGIN OPENSSH PRIVATE KEY----- *** -----END OPENSSH PRIVATE KEY-----'],
            'C3 encrypted' => ['-----BEGIN ENCRYPTED PRIVATE KEY----- MIIF -----END ENCRYPTED PRIVATE KEY-----', '-----BEGIN ENCRYPTED PRIVATE KEY----- *** -----END ENCRYPTED PRIVATE KEY-----'],
            'C3 unterminated' => ["Bad key: -----BEGIN PRIVATE KEY-----\nMIIEvQ-IBAD", 'Bad key: -----BEGIN PRIVATE KEY----- ***'],
            // C4: CLI password forms
            'C4 mysql attached p' => ['mysql -uroot -phunter2 app', 'mysql -uroot -p*** app'],
            'C4 mysqldump quoted p' => ["mysqldump -u root -p'pa ss' db", 'mysqldump -u root -p*** db'],
            'C4 mysqladmin' => ['mysqladmin -uroot -phunter2 status', 'mysqladmin -uroot -p*** status'],
            'C4 mariadb' => ['mariadb -h db -phunter2', 'mariadb -h db -p***'],
            'C4 password flag with space' => ['mysql --password hunter2', 'mysql --password ***'],
            'C4 password flag with equals' => ['pg_tool --password=hunter2 --verbose', 'pg_tool --password=*** --verbose'],
        ];
    }

    #[DataProvider('reviewLeaks')]
    public function testRedactsReviewLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    public function testRedactionFailedPlaceholderIsNotPublicApi(): void
    {
        $constant = new \ReflectionClassConstant(MessageHelper::class, 'REDACTION_FAILED');

        $this->assertTrue($constant->isPrivate());
    }

    // ---------------------------------------------------------------------
    // Round 3: leaks and regressions against master
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function roundThreeLeaks(): array
    {
        $bs = chr(92);

        return [
            // 1: key word glued to a prefix
            'R1 PGPASSWORD' => ['The command "PGPASSWORD=hunter2 pg_dump app" failed.', 'The command "PGPASSWORD=*** pg_dump app" failed.'],
            'R1 dbpassword' => ['dbpassword=hunter2', 'dbpassword=***'],
            'R1 newpassword' => ['newpassword=hunter2', 'newpassword=***'],
            'R1 clientsecret' => ['clientsecret=hunter2', 'clientsecret=***'],
            'R1 authtoken' => ['authtoken=hunter2', 'authtoken=***'],
            'R1 oauthtoken' => ['oauthtoken=hunter2', 'oauthtoken=***'],
            'R1 DBPASS' => ['DBPASS=hunter2', 'DBPASS=***'],
            'R1 rootpwd' => ['rootpwd=hunter2', 'rootpwd=***'],
            'R1 REDISPASSWORD' => ['REDISPASSWORD=hunter2', 'REDISPASSWORD=***'],
            'R1 appsecret' => ['appsecret=hunter2', 'appsecret=***'],
            'R1 userpass' => ['userpass=hunter2', 'userpass=***'],
            'R1 glued quoted key' => ["'dbpassword' => 'hunter2'", "'dbpassword' => '***'"],
            // 2: string literal inside a call
            'R2 bcrypt' => ["password=bcrypt('hunter2')", "password=bcrypt('***')"],
            'R2 Hash::make' => ['secret=Hash::make("hunter2")', 'secret=Hash::make("***")'],
            'R2 sha1' => ["password=sha1('hunter2')", "password=sha1('***')"],
            'R2 array bcrypt' => ["'password' => bcrypt('hunter2')", "'password' => bcrypt('***')"],
            // 3: master regressions
            'R3 unquoted list' => ['password=[hunter2]', 'password=[***]'],
            'R3 unquoted object' => ['password={hunter2}', 'password={***}'],
            'R3 two-entry object' => ['password={"v":"hunter2","w":"b"}', 'password={"v":"***","w":"***"}'],
            'R3 double equals' => ['password==hunter2', 'password==***'],
            'R3 bearer tail after quote' => ['Bearer abc"hunter2', 'Bearer ***'],
            'R3 concatenated literals' => ["password='a'.'hunter2'", "password='***'.'***'"],
            // 5: Authorization prose around a real header
            'R5 scheme prose keeps tail' => ['The Authorization: Bearer scheme is required', 'The Authorization: Bearer *** is required'],
            'R5 curl header in quotes' => ['curl -H "Authorization: Bearer abc" x failed', 'curl -H "Authorization: Bearer ***" x failed'],
            'R5 raw token without scheme' => ['Authorization: abc123xyz', 'Authorization: ***'],
            // 6: the enclosing quote stays
            'R6 json cookie key' => ['"Cookie":"laravel_session=abc"', '"Cookie":"laravel_session=***"'],
            'R6 brace kept' => ['{password: hunter2}', '{password: ***}'],
            // 9: SQL identifiers
            'R9 backtick column' => ["select * from `users` where `api_token` = 'hunter2' limit 1", "select * from `users` where `api_token` = '***' limit 1"],
            'R9 backtick unquoted binding' => ['(Connection: mysql, SQL: update `users` set `password` = hunter2 where `id` = 1)', '(Connection: mysql, SQL: update `users` set `password` = *** where `id` = 1)'],
            'R9 sqlsrv bracket column' => ["select * from [users] where [password] = 'hunter2'", "select * from [users] where [password] = '***'"],
            // 10: print_r / var_dump
            'R10 print_r' => ["Array\n(\n    [password] => hunter2\n)\n", 'Array (     [password] => *** ) '],
            'R10 var_dump' => ['["password"]=> string(7) "hunter2"', '["password"]=> string(7) "***"'],
            // 11: _confirmation suffix
            'R11 confirmation form' => ['password=x&password_confirmation=hunter2', 'password=***&password_confirmation=***'],
            'R11 confirmation json' => ['{"password_confirmation":"hunter2"}', '{"password_confirmation":"***"}'],
            // 12: escaped JSON inside a JSON string
            'R12 escaped json' => ['{"data":"{'.$bs.'"password'.$bs.'":'.$bs.'"hunter2'.$bs.'"}"}', '{"data":"{'.$bs.'"password'.$bs.'":'.$bs.'"***'.$bs.'"}"}'],
        ];
    }

    #[DataProvider('roundThreeLeaks')]
    public function testRedactsRoundThreeLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roundThreeFalsePositives(): array
    {
        return [
            // 1: glued key words that are not keys
            'R1 passed' => ['passed=3'],
            // 5: Authorization prose
            'R5 missing header' => ['Missing Authorization: header in request to https://api'],
            'R5 denied' => ['Authorization: denied'],
            // 6: literal non-secrets
            'R6 php null' => ["'secret' => null"],
            'R6 yaml null' => ['token: null'],
            'R6 yaml true' => ['secret: true'],
            'R6 json null' => ['{"password":null}'],
            'R6 json false' => ['{"secret":false}'],
            'R6 yaml tilde' => ['password: ~'],
            'R6 brace not eaten' => ['errors: {password: required}'],
            // 7: Laravel code and prose
            'R7 hashed cast' => ["protected \$casts = ['password' => 'hashed'];"],
            'R7 encrypted cast' => ["'api_token' => 'encrypted'"],
            'R7 validation rules' => ["'password' => 'required|string|min:8|confirmed'"],
            'R7 cookie prose' => ['cookie: name=value pairs must not contain spaces'],
            'R7 password flag prose' => ['Error: --password requires a value'],
            'R7 sql placeholder' => ['update users set remember_token = ? where id = 1'],
            'R7 env lookup kept' => ["'secret' => getenv('JWT_SECRET')"],
            'R7 config lookup kept' => ["'secret' => config('services.jwt.secret')"],
            'R7 superglobal lookup kept' => ["'secret' => \$_ENV['JWT_SECRET']"],
            // 8: colon-form prose
            'R8 mid-message colon prose' => ['Validation failed (password: must be 8+ chars)'],
            'R8 quoted config key' => ['Config key "services.stripe.secret": missing'],
            'R8 json path' => ['Error at path $.credentials.password: expected string'],
            'R8 env not set' => ['DB_PASSWORD: not set'],
            'R8 invalid' => ['token: invalid'],
            // 4: long runs stay intact
            'R4 600 KB word' => ['Error: '.str_repeat('a', 600000)],
            'R4 1 MB word' => ['Error: '.str_repeat('a', 1048576)],
        ];
    }

    #[DataProvider('roundThreeFalsePositives')]
    public function testLeavesRoundThreeFalsePositivesUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX));
    }

    public function testLongDottedNumberRunDoesNotFailClosed(): void
    {
        $result = MessageHelper::sanitizeErrorMessage(str_repeat('10.1.1.', 38600), PHP_INT_MAX);

        $this->assertNotSame(self::REDACTION_FAILED, $result);
        $this->assertStringContainsString('***.*.*.*', $result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function largePathologicalSeeds(): array
    {
        $bs = chr(92);

        return [
            'long word' => ['a'],
            'dotted numbers' => ['10.1.1.'],
            'glued keys' => ['dbpassword='],
            'quoted key colon' => ['"a":'],
            'quoted secret key colon' => ['"password":'],
            'secret list' => ['password=['],
            'secret object' => ['password={'],
            'secret call' => ["password=f('"],
            'concatenation' => ["password='a'."],
            'escaped json key' => [$bs.'"password'.$bs.'":'.$bs.'"'],
            'var_dump' => ['["password"]=> string(1) "'],
            'print_r' => ['[password] => '],
            'backtick key' => ['`password` = '],
            'colon prose' => ['password: not '],
            'map list' => ["'auth' => ['a' => "],
            'authorization prose' => ['Authorization: header '],
            'cookie prose' => ['cookie: a=b c '],
            'cookie chain' => ['cookie:'],
            'cookie pair chain' => ['cookie:a='],
            'password flag prose' => ['--password requires a '],
            'bearer quote' => ['Bearer a"'],
            'jwt prefix chain' => ['eyJ-'],
            'spaced password flag' => ['--password = '],
            'repeated secret value' => ['password=hunter2 hunter2 '],
            'sentence under a secret key' => ['{"token":"The token has '],
            'authorization status words' => ['Authorization: Token has expired '],
            'authorization status code' => ['Authorization: HTTP 403 forbidden '],
            'spaced equals prose' => ['password = This is '],
            'print_r empty value' => ["[token] => \n"],
            'empty key before an item' => ['["token: ", '],
            'escaped empty key' => [$bs.'"token: '.$bs.'",'],
            'variable with a lookup' => ["password = \$request->input('password') "],
        ];
    }

    #[DataProvider('largePathologicalSeeds')]
    public function testLargePathologicalInputScalesLinearlyWithoutFailingRedaction(string $seed): void
    {
        $small = str_repeat($seed, intdiv(102400, strlen($seed)) + 1);
        $large = str_repeat($seed, intdiv(1048576, strlen($seed)) + 1);

        [$smallElapsed, $smallResult] = $this->fastestOfTwo($small);
        [$largeElapsed, $largeResult] = $this->fastestOfTwo($large);

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);

        // About 10x the input should take about 10x the CPU time; a quadratic pattern
        // takes about 100x. A ratio holds whether or not a coverage driver slows every
        // line, and CPU time is not inflated by other load the way wall-clock time is.
        // The best of two runs and the 30x bound absorb what noise remains, and the
        // 3-second floor keeps timer resolution on very fast inputs out of the result.
        $this->assertLessThan(max(30 * $smallElapsed, 3.0), $largeElapsed, sprintf('100 KB: %.3fs, 1 MB: %.3fs', $smallElapsed, $largeElapsed));
        $this->assertLessThan(60.0, $largeElapsed);
    }

    /**
     * @return array{float, string} the lower CPU time of two runs, and the result
     */
    private function fastestOfTwo(string $input): array
    {
        $best = INF;
        $result = '';

        for ($run = 0; $run < 2; $run++) {
            $start = $this->cpuSeconds();
            $result = MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX);
            $best = min($best, $this->cpuSeconds() - $start);
        }

        return [$best, $result];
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

    // ---------------------------------------------------------------------
    // Round 4: never redact less than master
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function roundFourLeaks(): array
    {
        return [
            // 1: a word in front of a compound key
            'R1 word before api_key' => ['Invalid api_key: abc123xyz789', 'Invalid api_key: ***'],
            'R1 words before auth_token' => ['Request rejected for auth_token: abc123xyz789', 'Request rejected for auth_token: ***'],
            // 2: rule/cast words do not protect unquoted values
            'R2 Password@123' => ['password=Password@123', 'password=***'],
            'R2 Password!' => ['password=Password!', 'password=***'],
            'R2 Email#2024' => ['password=Email#2024', 'password=***'],
            'R2 False#99' => ['password=False#99', 'password=***'],
            'R2 Sail default' => ['DB_PASSWORD=password', 'DB_PASSWORD=***'],
            'R2 quoted password word' => ["'password' => 'password'", "'password' => '***'"],
            // 3: other master regressions
            'R3 port-like password with hash' => ['postgres://app:1234#Secret@db/app', 'postgres://***:***@db/app'],
            'R3 port-like password with query' => ['mysql://root:2024?x@db', 'mysql://***:***@db'],
            'R3 port-like with email query' => ['GET https://example.com:8080?email=a@b.c failed', 'GET https://***:***@b.c failed'],
            'R3 glued authtoken colon' => ['authtoken: abc123xyz789', 'authtoken: ***'],
            'R3 glued apikey' => ['myapikey=abc123xyz789', 'myapikey=***'],
            'R3 number after compound key' => ['api_key: 12345', 'api_key: ***'],
            'R3 key after path' => ['path /login/password=hunter2', 'path /login/password=***'],
            'R3 value on next line' => ["password=\nhunter2", 'password= ***'],
        ];
    }

    #[DataProvider('roundFourLeaks')]
    public function testRedactsRoundFourLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roundFourUnchanged(): array
    {
        return [
            'bare token after word' => ['Invalid token: expected string'],
            'compound key with stop word' => ['DB_PASSWORD: not set'],
            'bare token count' => ['token: 3'],
            'port before path' => ['https://host:8080/a?e=x@y'],
            'file line' => ['/app/Http/Middleware/VerifyCsrfToken.php:12'],
            'colon key after path' => ['/var/secrets/token:12'],
            'hashed cast' => ["['password' => 'hashed']"],
            'rule list' => ["'password' => 'required|string|min:8|confirmed'"],
            'json null' => ['{"password":null}'],
            'colon value on next line' => ["password:\n  host: db"],
        ];
    }

    #[DataProvider('roundFourUnchanged')]
    public function testLeavesRoundFourControlsUnchanged(string $message): void
    {
        $expected = str_replace("\n", ' ', $message);

        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    public function testEveryPatternFailsClosedWhenTheRegexEngineGivesUp(): void
    {
        // Sweep the limit, so the run gives up inside each pattern in turn (with
        // pcre.jit=0 and a limit of 16, the key check used to read a failure as "not a
        // secret"). Whatever pattern gives up, the secret must not come back.
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        $leaks = [];

        try {
            ini_set('pcre.jit', '0');

            foreach (range(1, 400) as $limit) {
                ini_set('pcre.backtrack_limit', (string) $limit);

                if (str_contains(MessageHelper::sanitizeErrorMessage('x DB_PASSWORD=hunter2'), 'hunter2')) {
                    $leaks[] = $limit;
                }
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame([], $leaks);
    }

    /**
     * The same sweep where the Bearer pass, or the guard view of a value after a
     * coloured key, is the pattern that gives up (pcre.jit=0, small limits).
     *
     * @return array<string, array{string, string}>
     */
    public static function failClosedPassInputs(): array
    {
        return [
            'bearer pass' => ['x bearer abc123def456', 'abc123def456'],
            'guard view after a coloured key' => ["\e[1mpassword: hunter2".str_repeat("\e[0m", 50), 'hunter2'],
        ];
    }

    #[DataProvider('failClosedPassInputs')]
    public function testPassFailsClosedWhenTheRegexEngineGivesUp(string $input, string $secret): void
    {
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        $leaks = [];
        $withheld = 0;

        try {
            ini_set('pcre.jit', '0');

            foreach (range(1, 400) as $limit) {
                ini_set('pcre.backtrack_limit', (string) $limit);
                $output = MessageHelper::sanitizeErrorMessage($input);
                $withheld += $output === self::REDACTION_FAILED ? 1 : 0;

                if (str_contains($output, $secret)) {
                    $leaks[] = $limit;
                }
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame([], $leaks);
        $this->assertGreaterThan(0, $withheld);
    }

    public function testJwtPrefixChainWithTrailingDotScalesLinearly(): void
    {
        [$smallElapsed, $smallResult] = $this->fastestOfTwo(str_repeat('eyJ-', 25600).'.');
        [$largeElapsed, $largeResult] = $this->fastestOfTwo(str_repeat('eyJ-', 262144).'.');

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(30 * $smallElapsed, 3.0), $largeElapsed, sprintf('100 KB: %.3fs, 1 MB: %.3fs', $smallElapsed, $largeElapsed));
    }

    // ---------------------------------------------------------------------
    // Round 5: never redact less than master
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}> input, the secret fragment master hides
     */
    public static function masterRedacts(): array
    {
        $bs = chr(92);

        return [
            'escaped newline in json env' => ['{"env":"DB_HOST=127.0.0.1'.$bs.'nDB_PASSWORD=hunter2xyz'.$bs.'nDB_PORT=3306"}', 'hunter2xyz'],
            'escaped newline before colon key' => ['body: "ok'.$bs.'napi_key: sk9f8e7d6c"', 'sk9f8e7d6c'],
            'escaped tab before key' => ['x'.$bs.'tclient_secret=Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'windows path before key' => ['C:'.$bs.'app'.$bs.'pass=Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'glued private key' => ['sshprivatekey=Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'path before colon key' => ['GET /api_key: Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'colon key value on next line' => ["api_key:\n  Zq8Wv7Ux", 'Zq8Wv7Ux'],
            'bearer token on next line' => ["Authorization: Bearer\nZq8Wv7Ux", 'Zq8Wv7Ux'],
            'bearer token with quote' => ["Authorization: Bearer ab'Zq8Wv7Ux", 'Zq8Wv7Ux'],
            'dsn password with hash' => ['redis://Zq8#Wv7Ux@cache:6379', 'Wv7Ux'],
            'url userinfo with query mark' => ['https://Zq8?Wv7Ux@git.example.com/r.git', 'Wv7Ux'],
            'stop word glued to secret' => ['api_key: none!Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'triple equals' => ['password===Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'double equals arrow' => ['password==>Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'colon after equals' => ['password=:Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'call-shaped value' => ['password=Zq8Wv7Ux()', 'Zq8Wv7Ux'],
            'quote then tail' => ["password='ab'Zq8Wv7Ux", 'Zq8Wv7Ux'],
            'bracket then paren' => ['password=[ab(Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'quoted pair then tail' => ['"password=ab"Zq8Wv7Ux', 'Zq8Wv7Ux'],
            'separator on next line' => ["password\n=x9Zq8Wv7", 'x9Zq8Wv7'],
            'bearer value on next line' => ["bearer\nx9Zq8Wv7", 'x9Zq8Wv7'],
        ];
    }

    /**
     * Inputs the previous release redacted although they hold no secret. The
     * compatibility floor still hides every value of 4 bytes or more that it hid.
     * (A shorter value, as in "bypass=1", is the floor's documented exception.)
     *
     * @return array<string, array{string, string}>
     */
    public static function masterOverRedactions(): array
    {
        return [
            'url email query without path' => ['GET https://example.com?email=a@b.c failed', 'GET https://***@b.c failed'],
            'url at sign in fragment' => ['GET https://example.com#a@b failed', 'GET https://***@b failed'],
            'empty call' => ['secret=random()', 'secret=***)'],
            'sql named binding' => ['update users set password = :password where id = 1', 'update users set password = *** where id = 1'],
        ];
    }

    #[DataProvider('masterOverRedactions')]
    public function testKeepsHidingWhatMasterOverRedacted(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    #[DataProvider('masterRedacts')]
    public function testNeverRedactsLessThanMaster(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, self::masterRedact($input), 'master hides it');
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    public function testHidesEveryValueMasterHidesAcrossGeneratedInputs(): void
    {
        $bs = chr(92);
        $keys = ['password', 'PASSWORD', 'passwd', 'pwd', 'pass', 'DB_PASSWORD', 'dbpassword', 'api_key', 'apikey', 'myapikey', 'api-key', 'auth_token', 'authtoken', 'token', 'secret', 'client_secret', 'private_key', 'privatekey', '--password'];
        $separators = ['=', ' = ', "=\n", '==', ': ', ':', ":\n", '=>', ' =  '];
        $prefixes = ['', ' ', '/', $bs, '"', $bs.'"', '_', 'x', 'by', '--', "\t", '(', 'Error: ', $bs.'n'];
        $values = ['Zq8Wv7Ux', "'Zq8Wv7Ux'", '"Zq8Wv7Ux"', $bs.'"Zq8Wv7Ux'.$bs.'"', "ab'Zq8Wv7Ux", '[Zq8Wv7Ux', 'none!Zq8Wv7Ux', 'Zq8Wv7Ux()'];
        $misses = [];
        $checked = 0;

        foreach ($keys as $key) {
            foreach ($separators as $separator) {
                foreach ($prefixes as $prefix) {
                    foreach ($values as $value) {
                        $input = $prefix.$key.$separator.$value;
                        $hidden = self::masterHiddenValues($input);

                        if ($hidden === []) {
                            continue;
                        }

                        $checked++;
                        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

                        foreach ($hidden as $secret) {
                            if (self::containsValue($output, $secret)) {
                                $misses[] = [$input, $secret, $output];
                            }
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(300, $checked);
        $this->assertSame([], $misses);
    }

    /**
     * The values the previous release's patterns hide in the original message, as the
     * floor promises them: 4 bytes or more, and not a literal such as null.
     *
     * @return list<string>
     */
    private static function masterHiddenValues(string $message): array
    {
        $patterns = [
            ['#(\w+://)([^/\s]+)@#i', 2],
            ['/(password|passwd|pwd|pass)(\s*=\s*)([^\s&;,)\]]+)/i', 3],
            ['/(api[_-]?key|auth[_-]?token)(\s*[=:]\s*)([^\s&;,)\]]+)/i', 3],
            ['/\bbearer\s+([^\s&;,)\]]+)/i', 1],
            ['/\btoken\s*=\s*([^\s&;,)\]]+)/i', 1],
            ['/(private[_-]?key|secret|client[_-]?secret)(\s*=\s*)([^\s&;,)\]]+)/i', 3],
            ['/AKIA[0-9A-Z]{16}/i', 0],
        ];
        $values = [];

        foreach ($patterns as [$pattern, $group]) {
            preg_match_all($pattern, $message, $matches);

            foreach ($matches[$group] ?? [] as $value) {
                if (strlen($value) >= 4 && ! in_array(strtolower($value), ['null', 'true', 'false', 'none', 'undefined'], true)) {
                    $values[] = $value;
                }
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * Whether a hidden value survives in the output; a value made only of word
     * characters counts only as a whole word, the way the scrub matches it.
     */
    private static function containsValue(string $output, string $value): bool
    {
        if (strspn($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_') === strlen($value)) {
            return preg_match('/(?<![A-Za-z0-9_])'.preg_quote($value, '/').'(?![A-Za-z0-9_])/', $output) === 1;
        }

        return str_contains($output, $value);
    }

    // ---------------------------------------------------------------------
    // Round 6: the scrub, and the review's regressions
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function roundSixRedactions(): array
    {
        return [
            'M1 password flag with spaced equals' => ['--password = hunter2', '--password = ***'],
            'M1 mysqldump spaced equals' => ['mysqldump --password = hunter2 db', 'mysqldump --password = *** db'],
            'M1 spaced equals quoted value' => ['--password =  "hunter 2"', '--password =  ***'],
        ];
    }

    #[DataProvider('roundSixRedactions')]
    public function testRedactsRoundSixInputs(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roundSixUnchanged(): array
    {
        $bs = chr(92);
        $q = $bs.'"';

        return [
            'M2 escaped validation errors' => ['{"message":"{'.$q.'errors'.$q.':{'.$q.'password'.$q.':['.$q.'The password field is required.'.$q.']}}"}'],
            'M2 escaped token error' => ['{"message":"{'.$q.'token'.$q.':['.$q.'This password reset token is invalid.'.$q.']}"}'],
            'M2 escaped confirmation error' => ['{"message":"{'.$q.'password_confirmation'.$q.':['.$q.'The password confirmation does not match.'.$q.']}"}'],
            'M3 shell command not found' => ['.env: line 12: DB_PASSWORD: command not found'],
            'M3 unbound variable' => ['DB_PASSWORD: unbound variable'],
            'M3 readonly variable' => ['APP_KEY: readonly variable'],
            'M4 empty json password' => ['{"password":"","email":"a@b.c"}'],
            'M4 empty json token' => ['{"token":""}'],
            'M4 empty var_dump string' => ['["password"]=> string(0) ""'],
            'M5 camel token undefined' => ['accessToken: undefined'],
            'M5 token undefined' => ['token: undefined'],
            'M5 password incorrect' => ['password: incorrect'],
            'M5 passphrase incorrect' => ['Passphrase: incorrect'],
            'M5 auth driver none' => ['{"auth":"none","driver":"session"}'],
            'M5 auth driver basic' => ['{"auth":"basic"}'],
            'short value under the floor' => ['bypass=1'],
        ];
    }

    #[DataProvider('roundSixUnchanged')]
    public function testLeavesRoundSixInputsUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    /**
     * @return array<string, array{string, string}> input, the secret that must not survive
     */
    public static function scrubbedLeaks(): array
    {
        $bs = chr(92);

        return [
            'dotted scheme before bearer' => ['Authorization: X-Api.Bearer hunter2', 'hunter2'],
            'comma scheme before bearer' => ['Authorization: Custom,Bearer hunter2', 'hunter2'],
            'stripe token glued to key' => ['sk_live_abcdefghijbypass=hunter2', 'hunter2'],
            'github token glued to key' => ['ghp_abcdefghijklmnopqrstbypass=hunter2', 'hunter2'],
            'key glued after colon value' => ['password:abcapi_key = hunter2', 'hunter2'],
            'value after newline under a colon key' => ["secret: AUTH_TOKEN=\nhunter2", 'hunter2'],
            'escaped quote before key' => ['passphrase='.$bs.'":\'x secret=("hunter2"', 'hunter2'],
        ];
    }

    #[DataProvider('scrubbedLeaks')]
    public function testScrubsValuesThePreviousReleaseHid(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    public function testScrubLeavesAWordValueInsideALongerWord(): void
    {
        // "pass=word1" hides "word1"; "password" elsewhere is a different word.
        $this->assertSame('pass=*** password', MessageHelper::sanitizeErrorMessage('pass=word1 password', 1000));
        // A scrubbed value is replaced wherever it reappears in the message.
        $this->assertSame('token=*** (***)', MessageHelper::sanitizeErrorMessage('token=abc1234 (abc1234)', 1000));
    }

    public function testScrubHandlesUpToTheValueCap(): void
    {
        $pairs = [];

        for ($i = 1; $i <= 1000; $i++) {
            $pairs[] = "password=value{$i}x";
        }

        $result = MessageHelper::sanitizeErrorMessage(implode(' ', $pairs), PHP_INT_MAX);

        $this->assertNotSame(self::REDACTION_FAILED, $result);
        $this->assertStringNotContainsString('value', $result);
    }

    public function testScrubFailsClosedAboveTheValueCap(): void
    {
        $pairs = [];

        for ($i = 1; $i <= 100000; $i++) {
            $pairs[] = "password=value{$i}";
        }

        $start = $this->cpuSeconds();
        $result = MessageHelper::sanitizeErrorMessage(implode(' ', $pairs), PHP_INT_MAX);

        $this->assertSame(self::REDACTION_FAILED, $result);
        $this->assertLessThan(10.0, $this->cpuSeconds() - $start);
    }

    // ---------------------------------------------------------------------
    // Issues #143-#146: false positives of the redaction rewrite
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function issueFalsePositives(): array
    {
        return [
            // #143: prose after an Authorization label
            '#143 capitalised word then prose' => ['Authorization: Failed to verify the signature'],
            '#143 sentence' => ['Authorization: This action is unauthorized.'],
            '#143 status code' => ['Authorization: 403 Forbidden'],
            '#143 gate prose' => ['Gate authorization: User 5 cannot update Post 3'],
            // #144: a sentence or a symbol name as the value
            '#144 json sentence' => ['{"token":"The token has expired."}'],
            '#144 translation key list' => ['{"password":["validation.min.string"]}'],
            '#144 spaced equals sentence' => ['password = The thing'],
            '#144 env var name' => ['Secret: AWS_SECRET_ACCESS_KEY'],
            '#144 no such file' => ["env: 'DB_PASSWORD': No such file or directory"],
            // #145: a PHP expression as the value
            '#145 property access' => ['\'api_key\' => $this->apiKey,'],
            '#145 named argument variable' => ['Foo::make(token: $token) failed'],
            '#145 var_dump bool' => ['["token"]=> bool(false)'],
            '#145 symfony env placeholder' => ['Unable to parse at line 3 (near "password: %env(DB_PASSWORD)%").'],
            // #146: an empty key at the end of a quoted string
            '#146 empty token' => ['{"message":"token: "}'],
            '#146 empty password' => ['{"message":"Password:"}'],
            // Neighbours of the guards
            'status code alone' => ['Authorization: 401'],
            'error code then short number' => ['Authorization: Error 500 Internal Server Error'],
            'static property' => ["'secret' => self::\$secret,"],
            'nullsafe property' => ['"token" => $user?->token)'],
            'array element' => ["'password' => \$config['password'];"],
            'var_dump true' => ['["password"]=> bool(true)'],
            'var_dump null' => ['["token"]=> NULL'],
            'symfony env processor' => ['password: %env(resolve:DB_PASSWORD)%'],
            'auth translation keys' => ['{"password":["auth.failed", "passwords.token"]}'],
            'sentence with apostrophe' => ["{\"password\":\"The password doesn't match.\"}"],
            'php sentence' => ["'token' => 'This password reset token is invalid.',"],
            'empty key before comma' => ['["token: ", "x"]'],
        ];
    }

    #[DataProvider('issueFalsePositives')]
    public function testLeavesIssueFalsePositivesUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function issueControls(): array
    {
        return [
            // #143: real credentials after an Authorization label
            'bearer' => ['Authorization: Bearer abc123def456ghi', 'Authorization: Bearer ***'],
            'basic' => ['Authorization: Basic dXNlcjpwYXNzd29yZA==', 'Authorization: Basic ***'],
            'token scheme' => ['Authorization: Token abc123def456', 'Authorization: Token ***'],
            'custom scheme' => ['Authorization: Custom abc123def456', 'Authorization: Custom ***'],
            'custom scheme with trailing prose' => ['Authorization: MyScheme abc123def456 was rejected', 'Authorization: MyScheme ***'],
            'shared key' => ['Authorization: SharedKey account:c2lnbmF0dXJl', 'Authorization: SharedKey ***'],
            'hawk params' => ['Authorization: Hawk id="dh37", ts="1353832234", mac="6R4rV5"', 'Authorization: Hawk ***'],
            'google login' => ['Authorization: GoogleLogin auth=abc123def456', 'Authorization: GoogleLogin ***'],
            'digest' => ['Authorization: Digest username="u", realm="r", response="abc"', 'Authorization: Digest ***'],
            'long number after scheme' => ['Authorization: Custom 1234567890', 'Authorization: Custom ***'],
            'gate label with credential' => ['Gate authorization: User abc123def456', 'Gate authorization: User ***'],
            'lone long number' => ['Authorization: 123456789', 'Authorization: ***'],
            // #144: credentials, not sentences or names
            'json token' => ['{"token":"abc123def456ghi789"}', '{"token":"***"}'],
            'json jwt' => ['{"token":"eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sig"}', '{"token":"***"}'],
            'json passphrase without full stop' => ['{"password":"Correct horse battery staple"}', '{"password":"***"}'],
            'json two-word sentence' => ['{"password":"Hunter two."}', '{"password":"***"}'],
            'json sentence holding a secret' => ['{"password":"The password is hunter2."}', '{"password":"***"}'],
            'list of secret' => ['{"password":["hunter2xyz"]}', '{"password":["***"]}'],
            'translation key then secret' => ['{"password":["validation.min.string","hunter2xyz"]}', '{"password":["***","***"]}'],
            'unknown dotted list entry' => ['{"password":["hunter.two.xyz"]}', '{"password":["***"]}'],
            'spaced equals' => ['password = hunter2', 'password = ***'],
            'spaced equals capitalised' => ['password = Hunter2', 'password = ***'],
            'spaced equals capitalised then word' => ['password = Hunter2 extra', 'password = *** extra'],
            'unspaced equals sentence' => ['secret=The thing', 'secret=*** thing'],
            'aws key after colon' => ['secret: AKIAABCDEFGHIJKLMNOP', 'secret: ***'],
            'mixed-case underscore value' => ['api_key: SK_LIVE_abc123', 'api_key: ***'],
            'env name shape with equals' => ['token=AWS_SECRET_KEY', 'token=***'],
            'quoted key colon' => ["'DB_PASSWORD': hunter2xyz", "'DB_PASSWORD': ***"],
            'no glued to secret' => ['password: no!secret', 'password: ***'],
            'colon token' => ['token: hunter2xyz', 'token: ***'],
            // #145: literals, not expressions
            'php array literal' => ["'api_key' => 'sk_live_abc123def456',", "'api_key' => '***',"],
            'named argument literal' => ["Foo::make(token: 'abc123def456')", "Foo::make(token: '***')"],
            'json password' => ['{"password":"hunter2"}', '{"password":"***"}'],
            'variable key literal' => ["\$token = 'abc123def456'", "\$token = '***'"],
            'dollar value with digits' => ['token = $abc123', 'token = ***'],
            'dollar value with symbol' => ['password: $ecret!x', 'password: ***'],
            'variable followed by word' => ['password: $pass word', 'password: *** word'],
            'var_dump long int' => ['["token"]=> int(123456789)', '["token"]=> ***)'],
            'percent value' => ['password: %hunter2%', 'password: ***'],
            // #146: a value after the key inside a quoted string
            'value inside a quoted string' => ['{"message":"token: abc123def456"}', '{"message":"token: ***"}'],
            'closing quote then a space' => ['"PGPASSWORD=" hunter2xyz', '"PGPASSWORD="***'],
            'quoted value inside a quoted string' => ['The command "PGPASSWORD="hunter2xyz" pg_dump" failed', 'The command "PGPASSWORD="***" pg_dump" failed'],
        ];
    }

    #[DataProvider('issueControls')]
    public function testStillRedactsIssueControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Credentials the previous release redacted that the first cut of the #143-#146
     * guards let through.
     *
     * @return array<string, array{string, string}>
     */
    public static function issueGuardLeaks(): array
    {
        return [
            // F1: a declined scheme must not leave the lone-token branch to redact the scheme word
            'F1 api key scheme' => ['Authorization: ApiKey hunterpassword', 'Authorization: ApiKey ***'],
            'F1 all-caps scheme' => ['Authorization: SSWS abcdefghijklmnopqrstuvwxyz', 'Authorization: SSWS ***'],
            // F2: one word after a scheme is a credential, not prose
            'F2 lowercase word' => ['Authorization: Custom secretvalue', 'Authorization: Custom ***'],
            'F2 word then credential' => ['Authorization: Custom key abc123secret', 'Authorization: Custom ***'],
            'F2 quoted capitalised word' => ['"Authorization":"Key Hunterpassword"', '"Authorization":"Key ***"'],
            'F2 five digits after scheme' => ['Authorization: Custom 12345', 'Authorization: Custom ***'],
            'F2 lone five digits' => ['Authorization: 12345', 'Authorization: ***'],
            'F2 digest with spaced params' => ['Authorization: Digest username = "admin", response="6629fae4"', 'Authorization: Digest ***'],
            // F3: an upper-case value is a symbol name only when it names a secret
            'F3 digits in parts' => ['password: P4SS_W0RD', 'password: ***'],
            'F3 key-like' => ['token: SK_LIVE_ABC123DEF456', 'token: ***'],
            'F3 placeholder words' => ['secret: CHANGE_ME_NOW', 'secret: ***'],
            'F3 compound key' => ['DB_PASSWORD: S3CR3T_PASS', 'DB_PASSWORD: ***'],
            'F3 quoted key' => ['"password": PROD_DB_PASS', '"password": ***'],
            'F3 single-quoted key' => ["'client_secret': ABC_DEF_GHI", "'client_secret': ***"],
            // F4: a passphrase with an end mark is not a message
            'F4 exclamation in array' => ["'password' => 'My dog has fleas!',", "'password' => '***',"],
            'F4 digits and exclamation' => ['{"password":"Welcome to 2024!"}', '{"password":"***"}'],
            'F4 unquoted key' => ["token: 'Ilove my cat.'", "token: '***'"],
            'F4 passphrase with full stop' => ['{"passphrase":"Correct horse battery staple."}', '{"passphrase":"***"}'],
            'F4 equals form' => ['password="Summer 2024 vacation!"', 'password="***"'],
            // F5: a capitalised word after a spaced '=' is a value
            'F5 passphrase' => ['passphrase = Correct horse battery staple', 'passphrase = *** horse battery staple'],
            'F5 access key' => ['access_key = Abcdef ghijk', 'access_key = *** ghijk'],
            'F5 credential' => ['credential = Opensesame now', 'credential = *** now'],
            'F5 double equals' => ['token == Abc def', 'token == *** def'],
            // F6: a value that only starts with '$' is not a variable
            'F6 dollar word' => ['secret: $ecretvalue', 'secret: ***'],
            'F6 capitalised dollar word' => ['token: $Hunter;', 'token: ***;'],
            'F6 unquoted index' => ['token: $x[hunter2secret]', 'token: ***]'],
            'F6 unrelated static property' => ['passphrase: Foo::$barbaz', 'passphrase: ***'],
            'F6 closing quote kept' => ['"PGPASSWORD=$ecretpw" psql', '"PGPASSWORD=***" psql'],
            // F7
            'F7 var_dump int' => ['["password"]=> int(12345)', '["password"]=> ***)'],
            'F7 no then word' => ['password: no thanks', 'password: *** thanks'],
            'F7 env placeholder with a literal' => ['password: %env(hunter2)%', 'password: ***)%'],
        ];
    }

    /**
     * Credentials the previous release redacted, kept redacted by the narrowed guards.
     *
     * @return array<string, array{string, string}>
     */
    public static function narrowedGuardLeaks(): array
    {
        $bs = chr(92);

        return [
            // R1: a sentence is a message only when it names what its key holds
            'R1 array sentence' => ["'password' => 'My dog has fleas.',", "'password' => '***',"],
            'R1 passphrase sentence' => ['{"passphrase":"My cat is called fluffy."}', '{"passphrase":"***"}'],
            'R1 password sentence' => ['{"password":"Life is a long walk."}', '{"password":"***"}'],
            'R1 escaped json sentence' => [$bs.'"password'.$bs.'":'.$bs.'"My dog is cute.'.$bs.'"', $bs.'"password'.$bs.'":'.$bs.'"***'.$bs.'"'],
            'R1 api key sentence' => ['{"api_key":"Correct horse is staple."}', '{"api_key":"***"}'],
            // R2: a scheme and one token, then prose
            'R2 proxy custom scheme' => ['Proxy-Authorization: Custom abcdefghijkl was not accepted', 'Proxy-Authorization: Custom ***'],
            'R2 quoted key scheme' => ['"Authorization": "Key abcdefghij is wrong"', '"Authorization": "Key ***"'],
            'R2 capitalised token' => ['Authorization: Custom Hunter was not accepted', 'Authorization: Custom ***'],
            'R2 equals form' => ['authorization=Custom hunter was not accepted', 'authorization=Custom ***'],
            'R2 apikey scheme' => ['Authorization: Apikey abcdefghijklmnopqrst for user bob', 'Authorization: Apikey ***'],
            // R3: an upper-case value is a symbol name only when it names a key
            'R3 secret password name' => ['password: MY_SECRET_PASSWORD', 'password: ***'],
            'R3 super secret' => ['token: SUPER_SECRET', 'token: ***'],
            'R3 change me secret' => ['DB_PASSWORD: CHANGE_ME_SECRET', 'DB_PASSWORD: ***'],
            'R3 default admin password' => ['password: DEFAULT_ADMIN_PASSWORD', 'password: ***'],
            // R4: a secret word inside an ordinary word does not make a variable
            'R4 monkey' => ['password: $monkey', 'password: ***'],
            'R4 whiskey' => ['client_secret: $whiskey', 'client_secret: ***'],
            'R4 passport' => ['GITHUB_TOKEN: $passport', 'GITHUB_TOKEN: ***'],
            'R4 equals form' => ['AWS_SESSION_TOKEN=$monkey', 'AWS_SESSION_TOKEN=***'],
            'R4 glued lower-case word' => ['token: $mytoken', 'token: ***'],
            // R5: a translation-key list under an unquoted key keeps the previous output
            'R5 token list' => ['token=["validation.required"]', 'token=["***"]'],
            'R5 password list' => ['password=["validation.min.string"]', 'password=["***"]'],
        ];
    }

    #[DataProvider('narrowedGuardLeaks')]
    public function testRedactsNarrowedGuardLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function narrowedGuardNeighbours(): array
    {
        return [
            'snake case variable' => ["'api_key' => \$api_key,"],
            'camel case variable' => ['"token" => $tokenValue,'],
            'camel case suffix variable' => ['token: $myToken)'],
            'quoted key translation list' => ['{"token":["validation.required"]}'],
            'sentence naming the key' => ['{"password":"The password field is required."}'],
            'secret access key name' => ['secret: AWS_SECRET_ACCESS_KEY'],
            'api key name' => ['secret: STRIPE_API_KEY'],
        ];
    }

    #[DataProvider('narrowedGuardNeighbours')]
    public function testLeavesNarrowedGuardNeighboursUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    /**
     * A literal concatenated after a kept sentence, and text after an empty value, that the previous release hid.
     *
     * @return array<string, array{string, string}> input, the secret that must not survive
     */
    public static function concatenatedAndTrailingValueLeaks(): array
    {
        return [
            'sentence then concatenated literal' => ["'token' => 'The token has expired.' . 'abc123secret',", 'abc123secret'],
            'json sentence then concatenated literal' => ['"token": "The token has expired." . "abc123secret"', 'abc123secret'],
            'enclosing quote then semicolon and value' => ["'password=';hunter2xyz", 'hunter2xyz'],
            'enclosing quote then comma and value' => ['"password:" , hunter2', 'hunter2'],
        ];
    }

    #[DataProvider('concatenatedAndTrailingValueLeaks')]
    public function testRedactsConcatenatedAndTrailingValueLeaks(string $input, string $secret): void
    {
        $result = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertStringNotContainsString($secret, $result);
        $this->assertSame(substr_count($input, "'") % 2, substr_count($result, "'") % 2, 'single quotes stay balanced');
        $this->assertSame(substr_count($input, '"') % 2, substr_count($result, '"') % 2, 'double quotes stay balanced');
    }

    public function testWordBeforeABareKeyIsJudgedTheSameInEveryLocale(): void
    {
        $locale = setlocale(LC_CTYPE, '0');

        try {
            if (setlocale(LC_CTYPE, 'C.UTF-8') === false) {
                $this->markTestSkipped('The C.UTF-8 locale is not available.');
            }

            // A non-ASCII byte is not a word character, so the key is not "after a word".
            $this->assertSame("\xe9 password: ***", MessageHelper::sanitizeErrorMessage("\xe9 password: hunter2xyz", 1000));
        } finally {
            setlocale(LC_CTYPE, $locale === false ? 'C' : $locale);
        }

        $this->assertSame("\xe9 password: ***", MessageHelper::sanitizeErrorMessage("\xe9 password: hunter2xyz", 1000));
    }

    #[DataProvider('issueGuardLeaks')]
    public function testRedactsIssueGuardLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function issueGuardUnchanged(): array
    {
        return [
            '#146 space before closing brace' => ['{"message": "token: " }'],
            '#146 pretty-printed json' => ["{\n  \"message\": \"token: \"\n}"],
            '#146 pretty-printed list' => ["[\n  \"Password:\",\n  \"x\"\n]"],
            'status with reason' => ['Authorization: 401 Unauthorized'],
            'var_dump zero' => ['["token"]=> int(0)'],
        ];
    }

    #[DataProvider('issueGuardUnchanged')]
    public function testLeavesIssueGuardNeighboursUnchanged(string $message): void
    {
        $this->assertSame(str_replace("\n", ' ', $message), MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    // ---------------------------------------------------------------------
    // #147: ANSI escape sequences are removed before redaction
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function ansiEscapeSequences(): array
    {
        $st = "\e".chr(92); // String Terminator: ESC then a backslash

        return [
            'sgr colour' => ["\e[31mError\e[0m", 'Error'],
            'sgr reset without parameters' => ["\e[1mbold\e[m text", 'bold text'],
            '256 colours' => ["\e[38;5;196mred\e[39m", 'red'],
            'true colour' => ["\e[38;2;255;0;0mred\e[0m", 'red'],
            'private mode' => ["\e[?25lhidden cursor\e[?25h", 'hidden cursor'],
            'erase line' => ["progress\e[2K\rdone", 'progress done'],
            'osc 8 hyperlink' => ["\e]8;;https://example.com".$st.'link'."\e]8;;".$st, 'link'],
            'osc ended by bel' => ["\e]0;window title\x07text", 'text'],
            'tput sgr0 charset select' => ["\e[31mError\e(B\e[m: done", 'Error: done'],
            'two-byte sequences' => ["\e7saved\e8 done\eM\ec", 'saved done'],
            'dcs string' => ["\eP1\$r0m".$st.'after', 'after'],
            'between words' => ["Error: \e[1mconnection refused\e[0m by host", 'Error: connection refused by host'],
        ];
    }

    #[DataProvider('ansiEscapeSequences')]
    public function testRemovesAnsiEscapeSequences(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ansiColouredSecrets(): array
    {
        return [
            'coloured key' => ["\e[33mpassword\e[0m: hunter2", 'password: ***'],
            'coloured compound key' => ["\e[1mDB_PASSWORD\e[22m=hunter2", 'DB_PASSWORD=***'],
            'reset glued to the key' => ["password\e[0m: hunter2", 'password: ***'],
            'coloured key and value' => ["\e[33mapi_key\e[0m: \e[1mabc123xyz789\e[0m", 'api_key: ***'],
            'coloured value after colon' => ["password: \e[1mhunter2\e[0m", 'password: ***'],
            'coloured value after equals' => ["password=\e[1mhunter2\e[0m", 'password=***'],
            'coloured authorization header' => ["\e[36mAuthorization\e[0m: Bearer abc123def456", 'Authorization: Bearer ***'],
        ];
    }

    #[DataProvider('ansiColouredSecrets')]
    public function testRedactsSecretsWrappedInAnsiColour(string $input, string $expected): void
    {
        $result = MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX);

        $this->assertSame($expected, $result);
        $this->assertStringNotContainsString("\e", $result);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function incompleteAnsiEscapeSequences(): array
    {
        return [
            // A sequence cut off before its final byte is not removed: its ESC is folded
            // like any other control character, and the text after it is kept.
            'truncated csi' => ["Error \e[31", 'Error  [31'],
            'csi cut off by a line break' => ["\e[31\nnext", ' [31 next'],
            'lone escape at the end' => ["Error\e", 'Error '],
            // A letter right after ESC [ with a word character after it may be a stray ESC
            // before "[done" or "[password", so it is folded rather than read as a sequence;
            // except m and K, which grep --color emits bare before a word (#209).
            'bare letter csi before a word' => ["\e[done", ' [done'],
            // A string sequence must end on its own line, so it never takes the next one.
            'osc across a line break' => ["\e]0;title\nnext line\x07", ' ]0;title next line '],
            'unterminated osc' => ["\e]8;;https://example.com link", ' ]8;;https://example.com link'],
        ];
    }

    #[DataProvider('incompleteAnsiEscapeSequences')]
    public function testFoldsTheEscapeOfAnIncompleteSequenceAndKeepsTheTextAfterIt(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX));
    }

    public function testAnsiEscapeControls(): void
    {
        $this->assertSame('password=***', MessageHelper::sanitizeErrorMessage('password=hunter2'));
        $this->assertSame('line1 line2', MessageHelper::sanitizeErrorMessage("line1\nline2"));
        $this->assertSame('key AKIA*** here', MessageHelper::sanitizeErrorMessage('key AKIAIOSFODNN7EXAMPLE here'));
        $this->assertSame('key AKIA*** here', MessageHelper::sanitizeErrorMessage('key akiaiosfodnn7example here'));
        $this->assertSame('key AKIA*** here', MessageHelper::sanitizeErrorMessage('key AkIaIOSFODNN7EXAMPLE here'));
    }

    public function testEscapeRemovalFailsClosedWhenTheRegexEngineGivesUp(): void
    {
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        $leaks = [];

        try {
            ini_set('pcre.jit', '0');

            foreach (range(1, 400) as $limit) {
                ini_set('pcre.backtrack_limit', (string) $limit);

                if (str_contains(MessageHelper::sanitizeErrorMessage("x \e[31mDB_PASSWORD\e[0m=\e[1mhunter2\e[0m"), 'hunter2')) {
                    $leaks[] = $limit;
                }
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame([], $leaks);
    }

    /**
     * Inputs where removing an escape sequence used to expose a value: a letter after
     * a stray ESC read as a sequence (F1), a string sequence that held the key (F2),
     * two words joined so the key lost its word boundary (F3), and a value joined to
     * the text after it (F4).
     *
     * @return array<string, array{string, string}>
     */
    public static function escapeRemovalLeaks(): array
    {
        $st = "\e".chr(92);

        return [
            'F1 aws key after esc' => ["\eAKIAIOSFODNN7EXAMPLE", 'IOSFODNN7EXAMPLE'],
            'F1 password after esc' => ["\epassword=hunter2", 'hunter2'],
            'F1 bearer after esc' => ["\eBearer abc123def456", 'abc123def456'],
            'F1 api key after esc' => ["\eapi_key=abcdefgh", 'abcdefgh'],
            'F1 paren after esc' => ["\e(password=hunter2", 'hunter2'],
            'F1 space after esc' => ["\e password=hunter2", 'hunter2'],
            'F1 hash after esc' => ["\e#password=hunter2", 'hunter2'],
            'F1 charset letter before a word' => ["\e(Bearer abc123def456", 'abc123def456'],
            'F2 key in osc ended by bel' => ["\e]0;password=\x07hunter2", 'hunter2'],
            'F2 key in osc ended by st' => ["\e]0;DB_PASSWORD=".$st.'hunter2xyz', 'hunter2xyz'],
            'F3 bearer after a csi' => ["x\e[2~bearer abcdefgh", 'abcdefgh'],
            'F3 bearer after two sequences' => ["out\e[?1h\e=Bearer abcdefgh", 'abcdefgh'],
            'F3 password after a csi' => ["x\e[2~password: hunter2", 'hunter2'],
            'F4 value before a call' => ["password: hunter2\e[0m()", 'hunter2'],
            'F1 csi letter before a colon key' => ["\e[password: hunter2", 'hunter2'],
            'F1 csi letter before a token prefix' => ["\e[ghp_abcdefghijklmnopqrstuvwxyz", 'abcdefghijklmnopqrstuvwxyz'],
            'F1 csi intermediate before a key' => ["\e[ api_key: abcdefgh", 'abcdefgh'],
            'floor on the original message' => ["\e[token=abcdefgh1", 'abcdefgh1'],
            // Round 2: a stray or truncated ESC eats real text, so the first pass runs on
            // the message as given and escapes are removed only from its redacted result.
            'R2 csi digit before an aws key' => ["\e[3AKIAIOSFODNN7EXAMPLE", 'IOSFODNN7EXAMPLE'],
            'R2 pem after a csi' => ["\e[1;2-----BEGIN RSA PRIVATE KEY-----\nLy4fDX9LP5KxH\n-----END RSA PRIVATE KEY-----", 'Ly4fDX9LP5KxH'],
            'R2 json key after a csi' => ["\e[1;2\"token\": \"Y85gD5YcWKnn\"", 'Y85gD5YcWKnn'],
            'R2 php array after a csi' => ["\e[: 'password' => '83fP9Ss3XBKenH2Wm'", '83fP9Ss3XBKenH2Wm'],
            'R2 password flag after a csi' => ["\e[1;2 (--password 6qrJwrgp6rgVWaxnG", '6qrJwrgp6rgVWaxnG'],
            'R2 cookie with a keypad mode' => ["Set-Cookie: XSRF-TOKEN\e=qmMusH2Qtz7; path=/", 'qmMusH2Qtz7'],
            'R2 slack hook after a csi' => ["\e[1;2https://hooks.slack.com/services/T0/B0/ZzZWiA3WSxN2", 'ZzZWiA3WSxN2'],
            'R2 jwt after a csi' => ["Failed\e[1;2 (eyJhbGciOiJIUzI1.eyJBYAW6bzu3Cv58XLJWJKJ.sig", 'BYAW6bzu3Cv58XLJWJKJ'],
            'R2 colon secret after a csi' => ["x\e[2~ secret: tKJ3SxShGrzun", 'tKJ3SxShGrzun'],
            'R2 colon token after an osc 8' => ["Error\e]8;;".$st.' token: abc123def456ghi', 'abc123def456ghi'],
            'R2 colon token after a keypad mode' => ["x \e=token: gkxm9Xs5", 'gkxm9Xs5'],
            // Round 3: an escape before punctuation splits a second copy of a value the
            // floor hides; removing it joins the copy again, so the second pass scrubs too.
            'R3 second copy split by a reset' => ["password=abc.def and again abc\e[0m.def", 'abc.def'],
            'R3 second copy after a short key' => ["bypass=hunter.twox; retry hunter\e[0m.twox", 'hunter.twox'],
            'R3 coloured second copy' => ["password=hunter2.x, see \e[1mhunter2\e[0m.x", 'hunter2.x'],
            // Round 4: the floor captures a value with the escape glued to it, so the second
            // pass also scrubs each value with its escape sequences removed.
            'R4 reset glued to the value' => ["password=abc.def\e[0m and again abc\e[0m.def", 'abc.def'],
            'R4 coloured short key' => ["\e[31mbypass=hunter.twox\e[0m; retry hunter\e[0m.twox", 'hunter.twox'],
            'R4 reset before a comma' => ["password=hunter2.x\e[0m, see \e[1mhunter2\e[0m.x", 'hunter2.x'],
            'R4 coloured token value' => ["token=\e[1mabc.def\e[0m then abc\e[0m.def", 'abc.def'],
            'R4 bearer value with a reset' => ["Authorization: Bearer abc.def\e[0m retry abc\e[2m.def", 'abc.def'],
        ];
    }

    #[DataProvider('escapeRemovalLeaks')]
    public function testEscapeRemovalNeverExposesAValue(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function escapeRemovalSpacing(): array
    {
        return [
            // Between two other characters a removed run leaves a separator, folded to a
            // space at the end, so no word or value is joined to another.
            'between two words' => ["x\e[2~bearer abcdefgh", 'x bearer ***'],
            'key after a word' => ["x\e[2~password: hunter2", 'x password: ***'],
            'value before a call' => ["password: hunter2\e[0m()", 'password: ***)'],
            // At an edge, next to a space, or before punctuation that ends a value, nothing.
            'before a colon' => ["\e[33mpassword\e[0m: hunter2", 'password: ***'],
            'before a full stop' => ["\e[1mDone\e[0m.", 'Done.'],
            // A stray ESC before a letter is not a sequence: it is folded, the letter kept.
            'stray esc before a word' => ["\eMysql error", ' Mysql error'],
            'stray esc before a key' => ["\epassword=hunter2", ' password=***'],
            // A string sequence holding a key is left for the rules, as before.
            'key in a window title' => ["\e]0;password=\x07hunter2", ' ]0;password=***'],
        ];
    }

    #[DataProvider('escapeRemovalSpacing')]
    public function testEscapeRemovalKeepsWordsAndValuesApart(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX));
    }

    public function testSecondPassLeavesMarkersOfTheFirstWhole(): void
    {
        // A value captured from an original that already held a marker ("***'") is left
        // out of the second pass, so it cannot eat the character after a new marker.
        $message = "Bearer ***' seen; secret=hunter22 and 'hunter22' done";

        $this->assertSame('Bearer *** seen; secret=*** and \'***\' done', MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX));
        $this->assertSame('Bearer *** seen; secret=*** and \'***\' done', MessageHelper::sanitizeErrorMessage($message."\e[0m", PHP_INT_MAX));
    }

    public function testFloorHoldsAgainstTheOriginalMessage(): void
    {
        // The previous release read "bearer" after "~" as a whole word and hid the token;
        // the floor captures on the original message as well as on the stripped one.
        $this->assertStringNotContainsString('abcdefgh', MessageHelper::sanitizeErrorMessage("x\e[2~bearer abcdefgh"));
        $this->assertStringNotContainsString('hunter2xyz', MessageHelper::sanitizeErrorMessage("\e]0;x=\e]0;password=\x07hunter2xyz"));
    }

    public function testManyColouredValuesAreNotWithheld(): void
    {
        // 600 distinct values, under the floor's cap of 1000. Capturing on the original
        // and on the message without escapes counted each one twice.
        $message = '';

        for ($i = 0; $i < 600; $i++) {
            $message .= "password=v{$i}abc\e[31mx ";
        }

        $result = MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX);

        $this->assertNotSame(self::REDACTION_FAILED, $result);
        $this->assertStringNotContainsString('v599abc', $result);
        $this->assertStringNotContainsString("\e", $result);
    }

    // ---------------------------------------------------------------------
    // #206–#210: escape sequences next to keys, in prose, and over-long ones
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function escapeIssueRows(): array
    {
        $st = "\e".chr(92);

        return [
            '#206 colour code before an empty key in a json string' => ["{\"message\":\"\e[1mtoken: \"}", '{"message":"token: "}'],
            '#206 colour code before an empty key in a list' => ["[\"\e[31mpassword:\", \"x\"]", '["password:", "x"]'],
            '#206 colour code before a key with a value in a json string' => ["{\"message\":\"\e[1mtoken: abc123def456\"}", '{"message":"token: ***"}'],
            '#207 authorization prose with a trailing reset' => ["Authorization: This action is unauthorized.\e[0m", 'Authorization: This action is unauthorized.'],
            '#207 colon prose with a colour code' => ["password: The \e[1mthing", 'password: The thing'],
            '#208 ordinary word value' => ['Login failed: token=invalid (the session is invalid)', 'Login failed: token=*** (the session is invalid)'],
            '#208 coloured ordinary word value' => ["Login failed: token=\e[33minvalid\e[0m (the session is invalid)", 'Login failed: token=*** (the session is invalid)'],
            '#208 ordinary word after a colon key' => ['api_key: invalid and invalid', 'api_key: *** and invalid'],
            '#208 ordinary word after a spaced key' => ['auth_token=expired; expired', 'auth_token=***; expired'],
            '#209 bare reset before a word' => ["\e[mdone", 'done'],
            '#209 grep colour codes between words' => ["match\e[m\e[Krest", 'match rest'],
            '#209 bare reset before a key' => ["\e[mpassword=hunter2xyz", 'password=***'],
            '#210 csi with over 64 parameter bytes' => ["\e[".str_repeat('1;', 40).'31mError', 'Error'],
            '#210 osc 8 with a url over 4096 bytes' => ["\e]8;;https://example.com/".str_repeat('a', 4100).$st.'link'."\e]8;;".$st, 'link'],
            '#210 osc 8 around a token' => ["\e]8;;https://example.com/".$st.'token=abc123def456'."\e]8;;".$st, 'token=***'],
        ];
    }

    #[DataProvider('escapeIssueRows')]
    public function testEscapeSequencesLeaveTheMessageAsWithoutThem(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 10000));
    }

    /**
     * Secrets around the #206–#210 changes, each still hidden.
     *
     * @return array<string, array{string, string}>
     */
    public static function escapeIssueControls(): array
    {
        $st = "\e".chr(92);

        return [
            'coloured key and value' => ["\e[1mtoken: abc123def456\e[0m", 'token: ***'],
            'coloured value after a colon' => ["password: \e[1mhunter2xyz\e[0m", 'password: ***'],
            'bearer with a trailing reset' => ["Authorization: Bearer abc123def456ghi\e[0m", 'Authorization: Bearer ***'],
            'reset splitting a value' => ["password=hunter\e[0m2xyz", 'password=***'],
            'reset splitting a colon value' => ["password: hunter\e[0m2xyz rest", 'password: *** rest'],
            'coloured credential in authorization prose' => ["Authorization: This action is \e[1mabc123def\e[0m", 'Authorization: This ***'],
            'escape inside an authorization word' => ["Authorization: This action is unauth\e[1morized", 'Authorization: This ***'],
            'osc in authorization prose' => ["Authorization: This action is \e]0;abc123def".$st.'unauthorized', 'Authorization: This ***'],
            'word value' => ['password=sunshine, then sunshine', 'password=***, then ***'],
            'token value' => ['token=abc123def456 and abc123def456', 'token=*** and ***'],
            'mixed case word value' => ['password=Invalid1 and Invalid1', 'password=*** and ***'],
            'capitalised ordinary word' => ['password=Invalid and Invalid', 'password=*** and ***'],
            'coloured word value' => ["token=\e[33msunshine\e[0m (sunshine)", 'token=*** (***)'],
            'bare reset before a colon key' => ["\e[mtoken: abc123def456", 'token: ***'],
            'stray esc before a bracketed key' => ["\e[password: hunter2", ' [password: ***'],
            'long csi before a key' => ["\e[".str_repeat('1;', 40).'31mpassword=hunter2xyz', 'password=***'],
            'long osc before a key' => ["\e]8;;".str_repeat('a', 5000).$st.'api_key: abc123def456', 'api_key: ***'],
            'osc 8 around a token after a space' => ['x token=abc123def456'."\e]8;;".$st, 'x token=***'],
            'colour code between a separator and a quoted value' => ["password=\e[1m\"hunter2xyz\"", 'password="***"'],
            'colour code after a colon before a key' => ["Error:\e[1mpassword: hunter2xyz", 'Error:password: ***'],
        ];
    }

    #[DataProvider('escapeIssueControls')]
    public function testEscapeIssueControlsStayHidden(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 10000));
    }

    /**
     * Colour codes between a key's separator and its value, as Symfony's OutputFormatter
     * and VarDumper write them: the value is read past them, not as their first bytes.
     *
     * @return array<string, array{string, string}> input, the secret that must not show
     */
    public static function escapesBeforeAValue(): array
    {
        return [
            'formatter env password' => ["\e[32mDB_PASSWORD=\e[39m\e[37;41mSunshinex\e[39;49m", 'Sunshinex'],
            'formatter app key' => ["\e[33mAPP_KEY=\e[39m\e[32;1mbase64:c2VjcmV0a2V5Zm9yYXBw\e[39;22m", 'c2VjcmV0a2V5Zm9yYXBw'],
            'formatter token after prose' => ["Error: \e[32mtoken=\e[39m\e[1;31mabc123def456\e[0m", 'abc123def456'],
            'resets around a password' => ["\e[0mpassword=\e[0m\e[1;31mSunshinex\e[0m", 'Sunshinex'],
            'multi-parameter sgr at the value start' => ["password=\e[1;31mhunter2xyz\e[0m", 'hunter2xyz'],
            'short key then a reset and a colour' => ["\e[22mpass=\e[0m\e[1;31mWv7Ux", 'Wv7Ux'],
            'short key then a key code and a colour' => ["\e[0mpass=\e[2~\e[38;5;196mWv7Ux", 'Wv7Ux'],
            'vardumper coloured array entry' => ["\e[33m'password' =>\e[39m \e[32m'Sunshinex'\e[39m", 'Sunshinex'],
            // A colour code between a value and the next key does not make the key part of the value.
            'key after a value and a colour code' => ["x token=abc123\e[1mDB_PASSWORD: Zq8Wv7Ux", 'Zq8Wv7Ux'],
            'authorization after a value and a reset' => ["token=\e]0;t\x07Kqwertyu\e[0mAuthorization:\e[38;5;196mSunshinex", 'Sunshinex'],
        ];
    }

    #[DataProvider('escapesBeforeAValue')]
    public function testValueIsReadPastTheEscapesBeforeIt(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, 10000));
    }

    /**
     * A colour code at a value's start leaves no residue of its parameters (F2).
     *
     * @return array<string, array{string, string}>
     */
    public static function colouredValueResidue(): array
    {
        return [
            'formatter env password' => ["\e[32mDB_PASSWORD=\e[39m\e[37;41mSunshinex\e[39;49m", 'DB_PASSWORD=***'],
            'ordinary word on a red background' => ["client_secret=\e[37;41minvalid\e[39;49m", 'client_secret=***'],
            '256-colour api key' => ["api_key=\e[38;5;196mabc123\e[0m", 'api_key=***'],
            'grep match at the value start' => ["DB_PASSWORD=\e[01;31m\e[Khunter\e[m\e[K2xyz", 'DB_PASSWORD=***'],
        ];
    }

    #[DataProvider('colouredValueResidue')]
    public function testColouredValueLeavesNoResidue(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 10000));
    }

    /**
     * A multi-parameter colour code inside a value (grep --color=always), and a coloured
     * Authorization scheme word.
     *
     * @return array<string, array{string, string}> input, the secret that must not show
     */
    public static function escapesInsideAValue(): array
    {
        return [
            'grep match inside a value' => ["DB_PASSWORD=Zq8\e[01;31m\e[KWv7\e[m\e[KUx", 'Wv7'],
            'grep match inside a colon value' => ["password: abc\e[01;31m\e[Kdef\e[m\e[Kghi123", 'ghi123'],
            'grep match inside an aws secret' => ["AWS_SECRET_ACCESS_KEY=wJalr\e[01;31m\e[KXUtn\e[m\e[KFEMI/K7MDENG", 'FEMI/K7MDENG'],
            '256 colours inside a value' => ["DB_PASSWORD=hunter\e[38;5;196m2xyz\e[0m", '2xyz'],
            'reset after an authorization scheme' => ["Authorization: Token\e[0m abc123def456", 'abc123def456'],
            'coloured authorization scheme' => ["Authorization: \e[1mApiKey\e[0m abc123def456", 'abc123def456'],
        ];
    }

    #[DataProvider('escapesInsideAValue')]
    public function testEscapesInsideAValueDoNotExposeItsTail(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, 10000));
    }

    /**
     * Round 3: a token split by colour codes after an Authorization scheme.
     *
     * @return array<string, array{string}>
     */
    public static function splitAuthorizationTokens(): array
    {
        $bs = chr(92);

        return [
            'bearer split by colour codes' => ["Authorization: Bearer Zq8Wv7".$bs."/Ux3kPq9\e[0m\e[1m\e[31mLm4\e[0mRt6Yh2"],
            'bearer split in json' => ["{\"Authorization\":\"Bearer Zq8Wv7".$bs."/Ux3kPq9\e[0m\e[1m\e[31mLm4\e[0mRt6Yh2\"}"],
            'proxy authorization split' => ["Proxy-Authorization: Bearer Zq8Wv7".$bs."/Ux3kPq9\e[0m\e[1m\e[31mLm4\e[0mRt6Yh2"],
            'bearer split by bold' => ["Authorization: Bearer Zq8Wv7".$bs."/Ux3kPq9\e[1mLm4\e[22mRt6Yh2"],
            'bearer with a quote and bold' => ["Authorization: Bearer abc123'def\e[1m456ghi"],
            'bearer with grep codes' => ["Authorization: Bearer abc123".$bs."/def\e[m\e[K456ghi"],
        ];
    }

    /**
     * Round 6: a second grep-highlighted copy of a secret, in git grep's style or after a
     * longer visible start.
     *
     * @return array<string, array{string}>
     */
    public static function highlightedSecondCopies(): array
    {
        return [
            'git grep colours' => ["DB_PASSWORD=my\e[1;31mdatabase\e[mpass\nlog: using password 'my\e[1;31mdatabase\e[mpass'"],
            'longer visible start' => ["DB_PASSWORD=hunter\e[01;31m\e[Kdatabase\e[m\e[Kpass\nlog: using password 'hunter\e[01;31m\e[Kdatabase\e[m\e[Kpass'"],
            'prose copy after a colon' => ["DB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass\nlog: my\e[01;31m\e[Kdatabase\e[m\e[Kpass rejected"],
        ];
    }

    #[DataProvider('highlightedSecondCopies')]
    public function testHighlightedSecondCopyStaysHidden(string $input): void
    {
        $result = MessageHelper::sanitizeErrorMessage($input, 10000);

        // "pass" alone is part of the word "password" in the prose around the copy.
        foreach (['database', ';31m', "pass'", 'pass rejected'] as $piece) {
            $this->assertStringNotContainsString($piece, $result);
        }
    }

    #[DataProvider('splitAuthorizationTokens')]
    public function testSplitAuthorizationTokenStaysHidden(string $input): void
    {
        $result = MessageHelper::sanitizeErrorMessage($input, 10000);

        foreach (['Lm4', 'Rt6Yh2', '456ghi'] as $piece) {
            $this->assertStringNotContainsString($piece, $result);
        }
    }

    /**
     * Round 3: a key word or a highlighted word is not scrubbed from the rest of the
     * message, and an ordinary-word value followed by an escape keeps the prose (#208).
     *
     * @return array<string, array{string, string}>
     */
    public static function roundThreeEscapeOutputs(): array
    {
        $st = "\e".chr(92);

        return [
            'two coloured token pairs' => ["\e[32mtoken=abc123def456\e[39m\e[33mtoken=zzz999yyy888\e[39m and token rotation", 'token=*** and token rotation'],
            'two token pairs in hyperlinks' => ["\e]8;;https://x.test".$st."token=abc123def456\e]8;;".$st."token=zzz999yyy888", 'token=***'],
            'grep match inside a password' => ["DB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass (could not connect to database)", 'DB_PASSWORD=*** (could not connect to database)'],
            'grep match inside a secret' => ["JWT_SECRET=my\e[01;31m\e[Ksecret\e[m\e[Kvalue: the secret was rejected", 'JWT_SECRET=*** the secret was rejected'],
            'coloured ordinary word value' => ["\e[31mLogin failed: token=invalid\e[0m (the session is invalid)", 'Login failed: token=*** (the session is invalid)'],
            'ordinary word value before a full stop' => ["token=invalid\e[0m. The session is invalid", 'token=*** The session is invalid'],
            'grep match in another key on the line before' => [".env:12:DB_DATABASE=laravel_\e[01;31m\e[Kdatabase\e[m\e[K\n.env:15:DB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass", '.env:12:DB_DATABASE=laravel_ database .env:15:DB_PASSWORD=***'],
            'grep match inside another value' => ["DB_DATABASE=app_\e[01;31m\e[Kdatabase\e[m\e[K_main\nDB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass", 'DB_DATABASE=app_ database _main DB_PASSWORD=***'],
            'grep match inside another key' => ["DB_CONNECTION_\e[01;31m\e[Kdatabase\e[m\e[K=mysql\nDB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass", 'DB_CONNECTION_ database=mysql DB_PASSWORD=***'],
            'grep-split password copied with another split' => ["DB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass, retry with my\e[1mdatabasepass", 'DB_PASSWORD=***, retry with ***'],
            'grep-split password copied with a bold split' => ["DB_PASSWORD=Zq8\e[01;31m\e[KWv7\e[m\e[KUx and Zq\e[1m8Wv7Ux", 'DB_PASSWORD=*** and ***'],
            'second grep-highlighted copy of the password' => [".env:15:DB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass\nstorage/logs/laravel.log:3:SQLSTATE[HY000] [1045] Access denied (using password 'my\e[01;31m\e[Kdatabase\e[m\e[Kpass')", ".env:15:DB_PASSWORD=*** storage/logs/laravel.log:3:SQLSTATE[HY000] [1045] Access denied (using password '***')"],
            'grep-split password with a copy of its start' => ["DB_PASSWORD=Zq8\e[01;31m\e[KWv7\e[m\e[KUx9 and Zq\e[1m8Wv7.", 'DB_PASSWORD=*** and ***.'],
            'ordinary word value before a colon' => ["\e[1mapi_key=missing\e[22m: the api_key is missing", 'api_key=*** the api_key is missing'],
        ];
    }

    #[DataProvider('roundThreeEscapeOutputs')]
    public function testRoundThreeEscapeOutputs(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 10000));
    }

    public function testSecondPassFailsClosedAboveTheValueCapWithoutEscapes(): void
    {
        // An escape between each key and its '=' hides every value from the capture on
        // the original; without the escapes there are more than the cap of 1000.
        $message = '';

        for ($i = 0; $i < 1001; $i++) {
            $message .= "password\e[2~=v{$i}abc ";
        }

        $this->assertSame(self::REDACTION_FAILED, MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX));
    }

    public function testOrdinaryWordScrubFailsClosedWhenTheRegexEngineGivesUp(): void
    {
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        $results = [];

        try {
            ini_set('pcre.jit', '0');

            foreach (range(1, 400) as $limit) {
                ini_set('pcre.backtrack_limit', (string) $limit);
                $results[] = MessageHelper::sanitizeErrorMessage('Login failed: auth_token=invalid; retry with token=invalid', 1000);
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }

        foreach ($results as $result) {
            $this->assertStringNotContainsString('=invalid', $result);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function longEscapeSeeds(): array
    {
        return [
            'csi introducers' => ["\e["],
            'csi parameters' => ["\e[1;"],
            'osc 8 introducers' => ["\e]8;;"],
            'bare resets before words' => ["\e[mword "],
            'colon prose with colour codes' => ["password: The \e[1mthing "],
            'authorization prose with colour codes' => ["Authorization: This action is \e[1mdenied\e[0m "],
            'ordinary word values' => ['token=invalid invalid '],
            'values each followed by a reset' => ["token=abc\e[0m"],
            'values each followed by a colour' => ["DB_PASSWORD=Zq8\e[32m"],
            'colon values each followed by a reset' => ["api_key:abc\e[0m"],
            'keys each followed by a colour' => ["password=\e[1m"],
        ];
    }

    #[DataProvider('longEscapeSeeds')]
    public function testLongEscapeInputScalesLinearly(string $seed): void
    {
        [$small, $smallResult] = $this->fastestOfTwo(str_repeat($seed, intdiv(131072, strlen($seed)) + 1));
        [$large, $largeResult] = $this->fastestOfTwo(str_repeat($seed, intdiv(524288, strlen($seed)) + 1));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);

        // 4x the input: about 4x the CPU time when linear, about 16x when quadratic.
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function splitCopyScalingShapes(): array
    {
        return [
            'long word run before an escape' => ['run'],
            'many word runs in a split value' => ['runs'],
        ];
    }

    #[DataProvider('splitCopyScalingShapes')]
    public function testSplitCopyScrubScalesLinearly(string $shape): void
    {
        $build = static function (int $bytes) use ($shape): string {
            $value = "DB_PASSWORD=my\e[01;31m\e[Kdatabase\e[m\e[Kpass\n";

            if ($shape === 'run') {
                return $value.str_repeat('a', $bytes)."-\e[1mb";
            }

            $words = [];

            for ($i = 0, $length = 0; $length < intdiv($bytes, 2); $i++) {
                $words[] = 'w'.$i;
                $length += strlen('w'.$i) + 1;
            }

            return "DB_PASSWORD=a\e[01;31m\e[Kb\e[m\e[K".implode('.', $words)."\n".str_repeat("zz\e[1mq ", intdiv($bytes, 16));
        };

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    public function testUnterminatedLongStringSequenceScalesLinearly(): void
    {
        [$small, $smallResult] = $this->fastestOfTwo("\e]".str_repeat('a', 131072));
        [$large, $largeResult] = $this->fastestOfTwo("\e]".str_repeat('a', 524288));

        $this->assertSame(' ]'.str_repeat('a', 524288), $largeResult);
        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    /**
     * ESC-free inputs from the data providers above, which all ran on master.
     *
     * @return array<string, array{string}>
     */
    public static function escapeFreeInputs(): array
    {
        $inputs = [];

        foreach (['benignMessages', 'reviewFalsePositives', 'reviewLeaks', 'roundThreeLeaks', 'roundThreeFalsePositives', 'roundFourLeaks',
            'roundFourUnchanged', 'masterRedacts', 'masterOverRedactions', 'roundSixRedactions', 'roundSixUnchanged', 'scrubbedLeaks',
            'issueFalsePositives', 'issueControls', 'issueGuardLeaks', 'narrowedGuardLeaks', 'narrowedGuardNeighbours',
            'concatenatedAndTrailingValueLeaks', 'issueGuardUnchanged', 'colonSeparatedSecrets', 'underscoreTokenKeys'] as $provider) {
            foreach (self::$provider() as $name => $row) {
                if (! str_contains($row[0], "\e")) {
                    $inputs[$provider.': '.$name] = [$row[0]];
                }
            }
        }

        return $inputs;
    }

    #[DataProvider('escapeFreeInputs')]
    public function testEscapeFreeMessageIsRedactedInOnePass(string $message): void
    {
        $once = self::redactOnce($message, true);
        $this->assertNotNull($once);

        $this->assertSame(preg_replace('/[\x00-\x1F\x7F]++/', ' ', $once), MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX));
    }

    #[DataProvider('escapeFreeInputs')]
    public function testSecondPassLeavesRedactedTextUnchanged(string $message): void
    {
        // The second pass (run only when the message holds an ESC) must not redact the
        // first pass's markers again: '***', AKIA***, Bearer ***, ***:***@, PEM bodies.
        $once = self::redactOnce($message, true);
        $this->assertNotNull($once);

        $this->assertSame($once, self::redactOnce($once, false, $message));
    }

    public function testSecondPassLeavesEveryRedactionMarkerUnchanged(): void
    {
        $bs = chr(92);
        $markers = [
            'key AKIA*** here', 'Authorization: Bearer ***', 'bearer ***', 'mysql://***:***@db/app', 'https://***:***@host',
            "-----BEGIN RSA PRIVATE KEY----- *** -----END RSA PRIVATE KEY-----", 'password=***', "password='***'", '{"token":"***"}',
            'Cookie: a=***; b=***', '***.*.*.*', 'ghp_***', 'eyJ***', 'Basic ***', 'mysql -u root -p***', '--password=***',
            $bs.'"password'.$bs.'":'.$bs.'"***'.$bs.'"', '["password"]=> string(7) "***"', 'token=[***]', 'password=bcrypt(\'***\')',
        ];

        foreach ($markers as $marker) {
            $this->assertSame($marker, self::redactOnce($marker, false), $marker);
        }
    }

    /**
     * One pass of redact(), with the floor values captured on $original (the message
     * itself for a first pass; none for a lone marker).
     */
    private static function redactOnce(string $message, bool $firstPass, ?string $original = null): ?string
    {
        $values = $firstPass || $original !== null
            ? (new \ReflectionMethod(MessageHelper::class, 'previousReleaseValues'))->invoke(null, $original ?? $message)
            : [];
        self::assertIsArray($values);

        $result = (new \ReflectionMethod(MessageHelper::class, 'redact'))->invoke(null, $message, $values, $firstPass);
        self::assertTrue($result === null || is_string($result));

        return $result;
    }

    // ---------------------------------------------------------------------
    // #148: the AWS key and bearer patterns stay linear with pcre.jit=0
    // #347: so do the token, password, API key, Basic and Slack webhook patterns
    // ---------------------------------------------------------------------

    public function testEveryQuadraticPatternDisablesStartOptimisations(): void
    {
        // With pcre.jit=0, PCRE2's start-of-match optimisations search ahead from every
        // start: for the pattern's required last code unit, which a run of 'a' or of
        // "bearer " makes it rescan to the end of the subject, and, for a caseless
        // pattern with one fixed first letter, for each case of that letter apart, which
        // runs to the end of the subject when one case never occurs again. Either costs
        // quadratic time; (*NO_START_OPT) skips both. Checked on the source text because
        // the second copies are inline in redact(), and because a runtime
        // ini_set('pcre.jit', '0') does not reach a pattern PHP has already compiled.
        $source = file_get_contents(dirname(__DIR__, 3).'/src/Support/MessageHelper.php');
        $this->assertIsString($source);

        foreach (self::START_OPTIMISED_PATTERN_STARTS as $pattern) {
            $this->assertGreaterThanOrEqual(1, substr_count($source, $pattern), $pattern);
            $this->assertSame(substr_count($source, $pattern), substr_count($source, '(*NO_START_OPT)'.$pattern), $pattern);
        }
    }

    /**
     * The start of each redaction pattern that must disable PCRE2's start-of-match
     * optimisations, as written in MessageHelper.php.
     */
    private const START_OPTIMISED_PATTERN_STARTS = [
        'AKIA[0-9A-Z]{16}/i',
        '\\bbearer\\s+',
        '\\b(bearer)[ \\t]++',
        '\\btoken\\s*=\\s*',
        '(password|passwd|pwd|pass)(\\s*=\\s*)',
        '(api[_-]?key|auth[_-]?token)(\\s*[=:]\\s*)',
        '\\b((?i:basic))',
        '(https?://hooks\\.slack\\.com/services/)',
        '(?<![\\w.\\/\\\\\\\\-])(["\\\']?)((?:proxy-)?authorization',
        '(?<![\\w-])(--password',
    ];

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function quadraticFloorPatterns(): array
    {
        return [
            'aws key on a run of a' => [self::previousReleasePattern(6), 'a', 65536],
            'bearer on a run of bearer' => [self::previousReleasePattern(3), 'bearer ', 524288],
            'token on token=1.0' => [self::previousReleasePattern(4), 'token=1.0 ', 262144],
            'token on a/token="1.0"' => [self::previousReleasePattern(4), 'a/token="1.0" ', 262144],
            'password on password=1.0' => [self::previousReleasePattern(1), 'password=1.0 ', 262144],
            'api key on api_key=1.0' => [self::previousReleasePattern(2), 'api_key=1.0 ', 262144],
            'basic on basic aaaaaaaa' => [self::redactPattern('\\b((?i:basic))'), 'basic aaaaaaaa ', 524288],
            'slack webhook on its url' => [self::redactPattern('hooks\\.slack\\.com'), 'https://hooks.slack.com/services/x ', 524288],
            'authorization on aN' => [self::redactPattern('(?:proxy-)?authorization('), 'aN', 262144],
            '--password on -D' => [self::redactPattern('(--password'), '-D', 262144],
        ];
    }

    #[DataProvider('quadraticFloorPatterns')]
    public function testRedactionPatternIsLinearWithoutJit(string $pattern, string $seed, int $bytes): void
    {
        // PHP caches each compiled pattern by its text, with the JIT setting it was
        // compiled under, so the same regex is compiled afresh under other delimiters.
        $close = (int) strrpos($pattern, $pattern[0]);
        $body = substr($pattern, 1, $close - 1);
        $this->assertStringNotContainsString('%', $body);
        $fresh = '%'.$body.'%'.substr($pattern, $close + 1);
        $jit = ini_get('pcre.jit');

        try {
            ini_set('pcre.jit', '0');

            $small = $this->fastestMatchAll($fresh, str_repeat($seed, intdiv($bytes, strlen($seed))));
            $large = $this->fastestMatchAll($fresh, str_repeat($seed, intdiv(4 * $bytes, strlen($seed))));
        } finally {
            ini_set('pcre.jit', (string) $jit);
        }

        // 4x the input: about 4x the CPU time when linear, about 16x when quadratic
        // (before: AKIA on 64/256 KB of 'a' about 0.14 s and 2.2 s, bearer on 512 KB/2 MB of
        // "bearer " about 0.13 s and 2.7 s; #347: the token, password and API key patterns
        // on 256 KB/1 MB about 0.06 s and 0.8-1.0 s, Basic and the Slack webhook on 512 KB/
        // 2 MB about 0.18/0.08 s and 2.8/1.2 s; fixed: 0.03 s or less). The 0.3 s floor
        // keeps timer resolution on a fast run out of the result.
        $this->assertLessThan(max(8 * $small, 0.3), $large, sprintf('%d KB: %.3fs, %d KB: %.3fs', $bytes / 1024, $small, 4 * $bytes / 1024, $large));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function linearWithoutJitMessages(): array
    {
        return [
            'a and uppercase N' => ['aN', 'aN', 131072],
            'basic credentials' => ['Basic dXNlcjpwYXNz ', 'Basic *** ', 262144],
            'dash and uppercase D' => ['-D', '-D', 131072],
            'token' => ['token=1.0 ', 'token=*** ', 131072],
            'rule object lists' => ["'password' => array('required', Password::min(8)->letters()), ", "'password' => array('required', Password::min(8)->letters()), ", 131072],
        ];
    }

    /**
     * The whole helper, so that a slow pattern not listed in quadraticFloorPatterns()
     * is caught too. In a fresh PHP, because pcre.jit set in this process would not
     * reach a pattern it has already compiled.
     */
    #[DataProvider('linearWithoutJitMessages')]
    public function testSanitizeErrorMessageIsLinearWithoutJit(string $unit, string $expected, int $bytes): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $unit = $argv[2];
            $bytes = (int) $argv[3];
            $cpu = static function (): float {
                $usage = getrusage();
                return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
            };
            $times = [];
            foreach ([$bytes, 4 * $bytes] as $size) {
                $message = str_repeat($unit, intdiv($size, strlen($unit)));
                $best = INF;
                for ($run = 0; $run < 2; $run++) {
                    $start = $cpu();
                    ShieldCI\AnalyzersCore\Support\MessageHelper::sanitizeErrorMessage($message);
                    $best = min($best, $cpu() - $start);
                }
                $times[] = $best;
            }
            $single = ShieldCI\AnalyzersCore\Support\MessageHelper::sanitizeErrorMessage($unit);
            echo "\nRESULT> ", json_encode(['jit' => (string) ini_get('pcre.jit'), 'single' => $single, 'times' => $times]), "\n";
            PHP;

        $command = [PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'xdebug.mode=off', '-d', 'display_errors=stderr'];
        array_push($command, '-r', $script, dirname(__DIR__, 3).'/vendor/autoload.php', $unit, (string) $bytes);

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        proc_close($process);

        $lines = array_values(preg_grep('/^RESULT> /', explode("\n", $output)) ?: []);
        $this->assertCount(1, $lines, $output);

        /** @var array{jit: string, single: string, times: array{float, float}} $run */
        $run = json_decode(substr($lines[0], strlen('RESULT> ')), true, 512, JSON_THROW_ON_ERROR);
        [$small, $large] = $run['times'];

        $this->assertSame('0', $run['jit']);
        $this->assertSame($expected, $run['single']);

        // 4x the input: about 4x the CPU time when linear (before #347, from 128 KB to
        // 512 KB: "aN" about 13x, "Basic dXNlcjpwYXNz " and "-D" more than 8x).
        $this->assertLessThan(max(8 * $small, 0.3), $large, sprintf('%d KB: %.3fs, %d KB: %.3fs', $bytes / 1024, $small, 4 * $bytes / 1024, $large));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function repeatedKeyedValues(): array
    {
        return [
            'token' => ['token=1.0 ', 'token=*** token=*** token=*** '],
            'token after a path' => ['a/token="1.0" ', 'a/token="***" a/token="***" a/token="***" '],
            'password' => ['password=1.0 ', 'password=*** password=*** password=*** '],
            'api key' => ['api_key=1.0 ', 'api_key=*** api_key=*** api_key=*** '],
            'basic that is not credentials' => ['basic aaaaaaaa ', 'basic aaaaaaaa basic aaaaaaaa basic aaaaaaaa '],
            'slack webhook' => ['https://hooks.slack.com/services/x ', str_repeat('https://hooks.slack.com/services/*** ', 3)],
        ];
    }

    #[DataProvider('repeatedKeyedValues')]
    public function testRepeatedKeyedValuesAreRedactedAsBefore(string $unit, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage(str_repeat($unit, 3)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function startOptimisedPatternSubjects(): array
    {
        $patterns = [
            'token' => [self::previousReleasePattern(4), 'tToOkKeEnN= 1.;&/"'],
            'password' => [self::previousReleasePattern(1), 'pPaAsSwWoOrRdD= 1;&'],
            'api key' => [self::previousReleasePattern(2), 'aApPiI_-kKeEyYuUtThHoO=: 1;'],
            'basic' => [self::redactPattern('\\b((?i:basic))'), "bBaAsSiIcC \tdXNlcjpwYXNz=+/x"],
            'slack webhook' => [self::redactPattern('hooks\\.slack\\.com'), 'hHtTpPsS:/.kKoOlLaAcCmMvVeEiI x'],
            'authorization' => [self::redactPattern('(?:proxy-)?authorization('), 'aAuUtThHoOrRiIzZnNpPyY-"\'=>: x'],
            '--password' => [self::redactPattern('(--password'), '-pPaAsSwWoOrRdD= "\'xy'],
        ];
        $subjects = [];

        mt_srand(347);

        foreach ($patterns as $name => [$pattern, $alphabet]) {
            $subjects[$name.' empty'] = [$pattern, ''];

            for ($i = 0; $i < 100; $i++) {
                $subject = '';

                for ($length = mt_rand(0, 60); $length > 0; $length--) {
                    $subject .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
                }

                $subjects[$name.' random '.$i] = [$pattern, $subject];
            }
        }

        $subjects['token runs'] = [self::previousReleasePattern(4), 'Token=a TOKEN=b xtoken=c token = d a/token="e"'];
        $subjects['password runs'] = [self::previousReleasePattern(1), 'PASSWORD=a Passwd=b pwd = c xpass=d'];
        $subjects['api key runs'] = [self::previousReleasePattern(2), 'API_KEY=a Api-Key: b apikey=c AUTH_TOKEN=d auth-token:e'];
        $subjects['basic runs'] = [self::redactPattern('\\b((?i:basic))'), "BASIC dXNlcjpwYXNz Basic\tdXNlcjpwYXNz= xbasic dXNlcjpwYXNz"];
        $subjects['authorization runs'] = [self::redactPattern('(?:proxy-)?authorization('), 'AUTHORIZATION: Bearer x "Proxy-Authorization" => \'y\' xauthorization=z'];
        $subjects['--password runs'] = [self::redactPattern('(--password'), '--PASSWORD=a --Password "b c" x--password d --password requires a value'];
        $subjects['slack runs'] = [self::redactPattern('hooks\\.slack\\.com'), 'HTTPS://HOOKS.SLACK.COM/SERVICES/T0/B1 http://hooks.slack.com/services/x'];

        return $subjects;
    }

    #[DataProvider('startOptimisedPatternSubjects')]
    public function testDisablingStartOptimisationsChangesNoMatch(string $pattern, string $subject): void
    {
        $this->assertNotFalse(preg_match_all(str_replace('(*NO_START_OPT)', '', $pattern), $subject, $expected, PREG_OFFSET_CAPTURE));
        $this->assertNotFalse(preg_match_all($pattern, $subject, $actual, PREG_OFFSET_CAPTURE));
        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function awsKeyMatchSubjects(): array
    {
        $subjects = [
            'upper' => ['key AKIAIOSFODNN7EXAMPLE here'],
            'lower' => ['key akiaiosfodnn7example here'],
            'mixed' => ['key AkIaIOSFODNN7EXAMPLE here'],
            'too short' => ['AKIAIOSFODNN7EXAMPL'],
            'glued to words' => ['xAKIAIOSFODNN7EXAMPLEXYZ'],
            'repeated prefix' => ['AKIAAKIAAKIAIOSFODNN7EXAMPLE'],
            'two keys' => ['AKIAIOSFODNN7EXAMPLEakiaiosfodnn7example'],
            'run of a' => [str_repeat('a', 1000)],
        ];

        mt_srand(148);

        for ($i = 0; $i < 200; $i++) {
            $subject = '';

            for ($length = mt_rand(0, 60); $length > 0; $length--) {
                $subject .= 'aAkKiI0Z9- '[mt_rand(0, 10)];
            }

            $subjects['random '.$i] = [$subject];
        }

        return $subjects;
    }

    #[DataProvider('awsKeyMatchSubjects')]
    public function testAwsKeyPatternMatchesExactlyWhatThePreviousReleaseMatched(string $subject): void
    {
        $this->assertNotFalse(preg_match_all('/AKIA[0-9A-Z]{16}/i', $subject, $expected, PREG_OFFSET_CAPTURE));
        $this->assertNotFalse(preg_match_all(self::previousReleasePattern(6), $subject, $actual, PREG_OFFSET_CAPTURE));
        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bearerMatchSubjects(): array
    {
        $subjects = [
            'header' => ['Authorization: Bearer abc123def456'],
            'lower' => ['bearer abc123def456'],
            'redacted' => ['Bearer ***'],
            'tab' => ["bearer\tabc"],
            'glued' => ['xbearer abc'],
            'run' => [str_repeat('bearer ', 100)],
        ];

        mt_srand(1481);

        for ($i = 0; $i < 200; $i++) {
            $subject = '';

            for ($length = mt_rand(0, 40); $length > 0; $length--) {
                $subject .= "bBeEaArR \t*x;"[mt_rand(0, 12)];
            }

            $subjects['random '.$i] = [$subject.(mt_rand(0, 1) === 1 ? ' bearer '.str_repeat('*', mt_rand(0, 4)) : '')];
        }

        return $subjects;
    }

    #[DataProvider('bearerMatchSubjects')]
    public function testBearerPatternsMatchExactlyWhatTheyMatchedBefore(string $subject): void
    {
        $this->assertNotFalse(preg_match_all('/\bbearer\s+([^\s&;,)\]]+)/i', $subject, $expected, PREG_OFFSET_CAPTURE));
        $this->assertNotFalse(preg_match_all(self::previousReleasePattern(3), $subject, $actual, PREG_OFFSET_CAPTURE));
        $this->assertSame($expected, $actual);

        // The Bearer rule, as written in redact().
        $this->assertNotFalse(preg_match_all('/\b(bearer)[ \t]++(?!\*\*\*)(?:[^\s&;,)\]\x1B]++|\x1B(?:\[[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E]|[\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\))(?=[^\s&;,)\]])|\x1B(?![\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\)))++/i', $subject, $expected, PREG_OFFSET_CAPTURE));
        $this->assertNotFalse(preg_match_all('/(*NO_START_OPT)\b(bearer)[ \t]++(?!\*\*\*)(?:[^\s&;,)\]\x1B]++|\x1B(?:\[[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E]|[\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\))(?=[^\s&;,)\]])|\x1B(?![\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\)))++/i', $subject, $actual, PREG_OFFSET_CAPTURE));
        $this->assertSame($expected, $actual);
    }

    // ---------------------------------------------------------------------
    // #200-#204: messages, prose, PHP expressions and empty keys as values
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function proseAndCodeValues(): array
    {
        $bs = chr(92);

        return [
            // #200: a message as the value of a secret-named key
            '#200 laravel min message' => ['{"password":"The password field must be at least 8 characters."}'],
            '#200 csrf mismatch' => ['{"token":"CSRF token mismatch."}'],
            '#200 sentence without full stop' => ['{"token":"Your token has expired"}'],
            '#200 translation key' => ['{"password":"validation.required"}'],
            '#200 print_r sentence' => ['[token] => The token has expired.'],
            // #201: prose after an Authorization label
            '#201 unauthenticated' => ['Authorization: Unauthenticated.'],
            '#201 access denied for an email' => ['Authorization: Access denied for user admin@example.com'],
            '#201 http status' => ['Authorization: HTTP 403 Forbidden'],
            '#201 lower-case reason' => ['Authorization: 403 forbidden'],
            '#201 reason then code' => ['Authorization: Forbidden (403)'],
            '#201 token has expired' => ['Authorization: Token has expired'],
            // #202: PHP expressions and placeholders
            '#202 null coalescing' => ["'password' => \$data['password'] ?? null,"],
            '#202 request input' => ["'password' => \$request->input('password'),"],
            '#202 random string' => ["'token' => Str::random(60),"],
            '#202 php constant' => ["'password' => PASSWORD_DEFAULT,"],
            '#202 var_dump array' => ['["token"]=> array(0) {}'],
            '#202 var_dump float' => ['["password"]=> float(1.5)'],
            '#202 env placeholder' => ['password = ${DB_PASSWORD}'],
            '#202 property after colon' => ['api_key: $this->apiKey'],
            '#202 named argument' => ['Foo::make(api_key: $apiKey) failed'],
            // #203: a four-letter demonstrative opening a sentence
            '#203 this' => ['password = This is wrong'],
            '#203 these' => ['token = These are invalid'],
            // #204: an empty key before the next item or escaped text
            '#204 number item' => ['["token: ", 42]'],
            '#204 null item' => ['["token:",null]'],
            '#204 json inside a json string' => ['{'.$bs.'"message'.$bs.'":'.$bs.'"token: '.$bs.'",'.$bs.'"code'.$bs.'":401}'],
            '#204 literal backslash n' => ['{"message":"Password:'.$bs.'n"}'],
            '#204 print_r next entry' => ["[token] => \n    [user] => bob"],
        ];
    }

    #[DataProvider('proseAndCodeValues')]
    public function testLeavesProseAndCodeValuesUnchanged(string $message): void
    {
        $this->assertSame(str_replace("\n", ' ', $message), MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    /**
     * Secrets of the same shape as the values the #200-#204 guards keep, and the
     * non-English prose the guards deliberately do not read.
     *
     * @return array<string, array{string, string}>
     */
    public static function proseAndCodeControls(): array
    {
        $bs = chr(92);

        return [
            // #204: an escaped closing quote stays whole after a redacted value
            '#204 escaped json value' => [
                '{'.$bs.'"message'.$bs.'":'.$bs.'"token: abc123def456'.$bs.'",'.$bs.'"code'.$bs.'":401}',
                '{'.$bs.'"message'.$bs.'":'.$bs.'"token: ***'.$bs.'",'.$bs.'"code'.$bs.'":401}',
            ],
            '#204 escaped backslash before the closing quote' => [
                '{'.$bs.'"message'.$bs.'":'.$bs.'"token: abc'.$bs.$bs.$bs.'",'.$bs.'"code'.$bs.'":401}',
                '{'.$bs.'"message'.$bs.'":'.$bs.'"token: ***'.$bs.'",'.$bs.'"code'.$bs.'":401}',
            ],
            '#204 value after a literal backslash n' => ['{"message":"Password:'.$bs.'nhunter2xyz"}', '{"message":"Password:***"}'],
            '#204 value in the item' => ['["token: abc123def456", 42]', '["token: ***", 42]'],
            '#204 word after the empty key' => ['"password:" , hunter2', '"password:"***'],
            '#204 print_r value' => ['[token] => abc123def456', '[token] => ***'],
            '#204 print_r value on the next line' => ["[token] => \n    abc123def456", '[token] =>      ***'],
            // Non-English prose stays redacted (user decision)
            '#200 french sentence' => ['{"token":"Le jeton a expiré."}', '{"token":"***"}'],
            '#201 french prose' => ['Authorization: Échec de la vérification', 'Authorization: *** de la vérification'],
            // #200: secrets under a secret key
            'json token' => ['{"token":"abc123def456"}', '{"token":"***"}'],
            'json password' => ['{"password":"hunter2xyz"}', '{"password":"***"}'],
            'json passphrase' => ['{"password":"Correct horse battery staple"}', '{"password":"***"}'],
            'json passphrase with full stop' => ['{"password":"Correct horse battery staple."}', '{"password":"***"}'],
            'json sentence with a verb but not the key' => ['{"token":"Your secret is hunterxyz"}', '{"token":"***"}'],
            'json sentence with a long number' => ['{"password":"The password is 12345678."}', '{"password":"***"}'],
            'json two words' => ['{"token":"Token hunterxyz"}', '{"token":"***"}'],
            'unknown dotted value' => ['{"password":"hunter.two.xyz"}', '{"password":"***"}'],
            'translation key under an equals key' => ['password="validation.required"', 'password="***"'],
            'print_r passphrase' => ['[password] => Correct horse battery staple', '[password] => *** horse battery staple'],
            'print_r constant-shaped value' => ['[password] => HUNTER_PASS', '[password] => ***'],
            'php literal' => ["'password' => 'hunter2xyz',", "'password' => '***',"],
            // #201: credentials after an Authorization label
            'bearer' => ['Authorization: Bearer abc123def456ghi', 'Authorization: Bearer ***'],
            'token scheme' => ['Authorization: Token abc123def456ghi', 'Authorization: Token ***'],
            'basic' => ['Authorization: Basic dXNlcjpwYXNzd29yZA==', 'Authorization: Basic ***'],
            'passphrase after authorization' => ['Authorization: Correct horse battery staple', 'Authorization: Correct ***'],
            'status code then a credential' => ['Authorization: 403 abcdefsecret', 'Authorization: 403 ***'],
            'status word then a credential' => ['Authorization: Forbidden abc123def456', 'Authorization: Forbidden ***'],
            'scheme then a credential then prose' => ['Authorization: Custom Hunter was not accepted', 'Authorization: Custom ***'],
            // #202: values that only look like code
            'call on a variable with a non-key literal' => ["'password' => \$request->input('hunterxyz'),", "'password' => ***),"],
            'shell default in a placeholder' => ['password=${DB_PASSWORD:-hunter2}', 'password=***'],
            'lower-case placeholder' => ['password = ${hunter2xyz}', 'password = ***'],
            'variable not naming the key' => ['password = $uperSecret', 'password = ***'],
            'property on a variable not naming the key' => ['password = $uperSecret->x', 'password = ***'],
            'long var_dump float' => ['["password"]=> float(12345678.5)', '["password"]=> ***)'],
            'call with a long number' => ["'password' => bcrypt(12345678),", "'password' => ***),"],
            // #203: a capitalised word after a spaced '=' is still a value
            'spaced equals word' => ['password = hunter2xyz', 'password = ***'],
            'spaced equals capitalised word' => ['password = Sunshine99', 'password = ***'],
            'spaced equals demonstrative alone' => ['password = This', 'password = ***'],
            'unspaced equals demonstrative' => ['password=This is wrong', 'password=*** is wrong'],
        ];
    }

    #[DataProvider('proseAndCodeControls')]
    public function testStillRedactsProseAndCodeControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets the first cut of the #200-#204 guards let through, each with the
     * output master gives.
     *
     * @return array<string, array{string, string}>
     */
    public static function proseAndCodeGuardLeaks(): array
    {
        return [
            // L1: the floor must keep scrubbing a '$' value that only contains the key's word
            'L1 dollar password word' => ['password=$ecretPassword', 'password=***'],
            'L1 jwt secret' => ['JWT_SECRET=$uperSecret', 'JWT_SECRET=***'],
            'L1 capitalised secret' => ['secret=$Secret', 'secret=***'],
            'L1 capitalised token' => ['token=$Token', 'token=***'],
            'L1 db password' => ['DB_PASSWORD=$Password', 'DB_PASSWORD=***'],
            'L1 auth token' => ['auth_token=$uperToken', 'auth_token=***'],
            'L1 api key colon' => ['api_key: $uperApiKey', 'api_key: ***'],
            'L1 property' => ['password=$my->Password', 'password=***'],
            'L1 comment spaced equals' => ['// password = $ecretPassword', '// password = ***'],
            // L2: a mixed-case credential before a verb is not a sentence
            'L2 invalid' => ['Authorization: qWeRtYuIoPaSdFgHjKl is invalid', 'Authorization: *** is invalid'],
            'L2 revoked' => ['Authorization: ghpAbCdEfGhIjKlMnOpQ was revoked', 'Authorization: *** was revoked'],
            'L2 proxy' => ['Proxy-Authorization: mYsEcReTaPiKeY is not valid', 'Proxy-Authorization: *** is not valid'],
            'L2 rejected for an email' => ['Authorization: mYsEcReTaPiKeY rejected for user admin@example.com', 'Authorization: *** rejected for user admin@example.com'],
            'L2 json' => ['"Authorization":"qWeRtYuIoPaSdFgH is invalid"', '"Authorization":"*** is invalid"'],
            'L2 arrow' => ['Authorization => qWeRtYuIoPaSdFgH denied', 'Authorization => *** denied'],
            // L3: a call with a short number is code only as Class::method(N)
            'L3 troubador' => ['DB_PASSWORD: Tr0ub4dor(3)', 'DB_PASSWORD: ***)'],
            'L3 digits in name' => ['DB_PASSWORD: s3cr3t(42)', 'DB_PASSWORD: ***)'],
            'L3 token' => ['token: abc123def(99)', 'token: ***)'],
            'L3 underscore' => ['secret: Xy7_qwe(0)', 'secret: ***)'],
            'L3 capitalised word' => ['password: Hunter(12)', 'password: ***)'],
            'L3 json' => ['{"password": Pa55w0rd(123)}', '{"password": ***)}'],
            'L3 php array' => ["'password' => Pa55w0rd(123),", "'password' => ***),"],
            // L4b: a translation key is a whole quoted value of a known shape
            'L4b mismatched quote' => ['{"password":"validation.required\'hunter2xyz"}', '{"password":"***"}'],
            'L4b concatenated literal' => ["'password' => 'auth.x' . 'hunter2xyz'", "'password' => '***' . '***'"],
            'L4b unknown auth line' => ['{"password":"auth.hunterxyz"}', '{"password":"***"}'],
            // L4c: a sentence is a message only in master's form or ending in a status word
            'L4c passphrase sentence' => ['{"password":"My password is correct horse battery staple"}', '{"password":"***"}'],
            'L4c two words' => ['{"password":"Password is sunshine"}', '{"password":"***"}'],
            'L4c print_r' => ['[password] => Password must be correcthorsebatterystaple', '[password] => *** must be correcthorsebatterystaple'],
            'L4c long acronym' => ['{"token":"ABCDEFGH token expired"}', '{"token":"***"}'],
        ];
    }

    #[DataProvider('proseAndCodeGuardLeaks')]
    public function testRedactsProseAndCodeGuardLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    // ---------------------------------------------------------------------
    // #215-#218: short messages, outcome phrases, more PHP forms, decimal items
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function shortMessagesAndCodeForms(): array
    {
        $bs = chr(92);

        return [
            // #215: a short or multi-sentence message under a secret key
            '#215 status word alone' => ['{"token":"Unauthenticated."}'],
            '#215 key then status' => ['{"token":"Token expired"}'],
            '#215 status then key' => ['{"token":"Invalid token"}'],
            '#215 password mismatch' => ['{"password":"Password mismatch"}'],
            '#215 api key' => ['{"api_key":"Invalid API key."}'],
            '#215 uncompromised' => ['{"password":"The given password has appeared in a data leak. Please choose a different password."}'],
            '#215 auth failed' => ['{"password":"These credentials do not match our records."}'],
            '#215 auth throttle' => ['{"password":"Too many login attempts. Please try again in 60 seconds."}'],
            // #216: a short outcome phrase after an Authorization label
            '#216 invalid token' => ['Authorization: Invalid token.'],
            '#216 not authorized' => ['Authorization: Not authorized'],
            '#216 jwt expired' => ['Authorization: JWT expired'],
            '#216 jwt has expired' => ['Authorization: JWT has expired'],
            // #217: PHP expressions and dump values
            '#217 no-argument call in the chain' => ["'password' => \$request->string('password')->toString(),"],
            '#217 validated' => ["'password' => \$request->validated('password'),"],
            '#217 empty string fallback' => ["'password' => \$request['password'] ?? '',"],
            '#217 empty string default argument' => ["'password' => \$request->input('password', ''),"],
            '#217 hash algorithm' => ["'token' => hash('sha256', \$token),"],
            '#217 self constant' => ["'password' => self::DEFAULT_PASSWORD,"],
            '#217 static constant' => ["'token' => static::TOKEN,"],
            '#217 global constant' => ["'password' => ".$bs.'PASSWORD_DEFAULT,'],
            '#217 var_dump int' => ['["token"]=> int(42)'],
            '#217 var_dump float' => ['["token"]=> float(1234.5)'],
            '#217 var_dump object' => ['["token"]=> object(stdClass)#1 (0) {}'],
            '#217 print_r array' => ["[token] => Array\n(\n)"],
            '#217 print_r object' => ["[token] => stdClass Object\n(\n)"],
            // #218: an empty key before a decimal item or double-escaped text
            '#218 negative decimal item' => ['["token: ", -1.5]'],
            '#218 decimal item' => ['["token: ", 42.0]'],
            '#218 double-escaped backslash n' => ['{'.$bs.'"message'.$bs.'":'.$bs.'"Password:'.$bs.$bs.'n'.$bs.'"}'],
        ];
    }

    #[DataProvider('shortMessagesAndCodeForms')]
    public function testLeavesShortMessagesAndCodeFormsUnchanged(string $message): void
    {
        $this->assertSame(str_replace("\n", ' ', $message), MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    /**
     * Secrets of the same shape as the values the #215-#218 guards keep.
     *
     * @return array<string, array{string, string}>
     */
    public static function shortMessagesAndCodeControls(): array
    {
        $bs = chr(92);

        return [
            // #215: a status phrase holds only status words, the key's word and a few fillers
            'json token' => ['{"token":"abc123def456"}', '{"token":"***"}'],
            'json capitalised word' => ['{"token":"Sunshine"}', '{"token":"***"}'],
            'json lower-case status word' => ['{"token":"invalid"}', '{"token":"***"}'],
            'json word with a digit' => ['{"password":"Password1"}', '{"password":"***"}'],
            'json status phrase not naming the key' => ['{"password":"Sunshine expired"}', '{"password":"***"}'],
            'json status phrase with another word' => ['{"token":"Invalid hunter token"}', '{"token":"***"}'],
            'json status phrase then a credential' => ['{"token":"Invalid token abc123def456"}', '{"token":"***"}'],
            'json passphrase' => ['{"password":"My dog has fleas."}', '{"password":"***"}'],
            'json passphrase with full stop' => ['{"password":"Correct horse battery staple."}', '{"password":"***"}'],
            'json two sentences not naming the key' => ['{"password":"My dog has fleas. My cat has none."}', '{"password":"***"}'],
            'json two stops, one not a sentence' => ['{"password":"Correct horse battery. Staple password."}', '{"password":"***"}'],
            'json credentials under a token key' => ['{"token":"These credentials do not match our records."}', '{"token":"***"}'],
            // #216: credentials after an Authorization label
            'bearer' => ['Authorization: Bearer abc123def456', 'Authorization: Bearer ***'],
            'jwt scheme' => ['Authorization: JWT eyJhbGciOiJIUzI1NiJ9.e30.abc', 'Authorization: JWT ***'],
            'jwt word' => ['Authorization: JWT hunterxyz', 'Authorization: JWT ***'],
            'token scheme' => ['Authorization: Token hunter2xyz', 'Authorization: Token ***'],
            'status word then a credential' => ['Authorization: Invalid abc123def456', 'Authorization: Invalid ***'],
            'negation then a word' => ['Authorization: Not hunterxyz', 'Authorization: Not ***'],
            'status phrase then a credential' => ['Authorization: Invalid token abc123def456', 'Authorization: Invalid ***'],
            'acronym, verb and a word' => ['Authorization: ABCDE is hunterpassword', 'Authorization: ABCDE ***'],
            'status prefix then bearer' => ['Authorization: Unauthenticated. Bearer abc123def456', 'Authorization: Unauthenticated. Bearer ***'],
            'status prefix then token' => ['Authorization: Unauthenticated. Token hunter2xyz', 'Authorization: Unauthenticated. Token ***'],
            'status prefix then a lone credential' => ['Authorization: Unauthenticated. abc123def456', 'Authorization: Unauthenticated. ***'],
            'status prefix with a colon' => ['Authorization: Expired: Bearer abc123def456', 'Authorization: Expired: Bearer ***'],
            // #217: literals and values that only look like code
            'hash with a non-algorithm literal' => ["'token' => hash('abc123def456', \$x),", "'token' => hash('***', \$x),"],
            'algorithm name as the only argument' => ["'password' => Hash::make('bcrypt'),", "'password' => Hash::make('***'),"],
            'algorithm then a literal' => ["'token' => hash('sha256', 'hunter2xyz'),", "'token' => hash('sha256', '***'),"],
            'hmac key literal' => ["'token' => hash_hmac('sha256', \$data, 'hunter2xyz'),", "'token' => hash_hmac('sha256', \$data, '***'),"],
            'lookup default literal' => ["'password' => \$request->input('password', 'hunter2xyz'),", "'password' => \$request->input('password', '***'),"],
            'fallback literal' => ["'password' => \$request['password'] ?? 'hunter2xyz',", "'password' => \$request['password'] ?? '***',"],
            'call with a digit in its name' => ["'password' => \$request->hunter2xyz(),", "'password' => ***),"],
            'lower-case class constant' => ["'password' => self::hunter2xyz,", "'password' => ***,"],
            'long var_dump int' => ['["password"]=> int(12345678)', '["password"]=> ***)'],
            'six-digit var_dump float' => ['["token"]=> float(123456.5)', '["token"]=> ***)'],
            'object without a handle' => ['["token"]=> object(hunter2xyz)', '["token"]=> ***)'],
            // #218: a value in the item, a long decimal, a value after the escaped newline
            'value in the item' => ['["token: abc123def456", 1]', '["token: ***", 1]'],
            'six-digit decimal item' => ['["token: ", 123456.5]', '["token: "***'],
            'double-escaped value' => [
                '{'.$bs.'"message'.$bs.'":'.$bs.'"Password: hunter2xyz'.$bs.'"}',
                '{'.$bs.'"message'.$bs.'":'.$bs.'"Password: ***'.$bs.'"}',
            ],
            'value after a double-escaped backslash n' => [
                '{'.$bs.'"message'.$bs.'":'.$bs.'"Password:'.$bs.$bs.'nhunter2xyz'.$bs.'"}',
                '{'.$bs.'"message'.$bs.'":'.$bs.'"Password:***'.$bs.'"}',
            ],
        ];
    }

    #[DataProvider('shortMessagesAndCodeControls')]
    public function testStillRedactsShortMessagesAndCodeControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Values the #215-#218 guards keep after review: var_dump ints of up to three
     * digits (user decision, which also keeps #199's int(3)), the #215 phrases in dump
     * forms, and hash calls after an '=' key.
     *
     * @return array<string, array{string}>
     */
    public static function shortMessagesReviewUnchanged(): array
    {
        return [
            'F7 short var_dump int' => ['["token"]=> int(3)'],
            'negative three-digit var_dump int' => ['["token"]=> int(-999)'],
            'var_dump string phrase' => ['["token"]=> string(13) "Invalid token"'],
            'print_r status then key' => ['[token] => Invalid token'],
            'print_r key then status' => ['[token] => Token expired'],
            'equals hash call' => ["token=hash('sha256', \$token)"],
            'spaced equals hash call' => ["password = hash('sha256', \$x)"],
            'api key hash call' => ["api_key=hash('sha256', \$x)"],
            'upper-case key hash call' => ["PASSWORD=hash('sha256', \$x)"],
        ];
    }

    #[DataProvider('shortMessagesReviewUnchanged')]
    public function testLeavesShortMessagesReviewNeighboursUnchanged(string $message): void
    {
        $this->assertSame($message, MessageHelper::sanitizeErrorMessage($message, 1000));
    }

    /**
     * Secrets the first cut of the #215-#218 guards let through, each with master's
     * output or a better one.
     *
     * @return array<string, array{string, string}>
     */
    public static function shortMessagesReviewLeaks(): array
    {
        $bs = chr(92);

        return [
            // var_dump ints of four digits or more stay redacted
            'four-digit var_dump int' => ['["token"]=> int(1234)', '["token"]=> ***)'],
            // 1: two sentences that state the secret
            'sentences stating a number' => ['{"password":"Your new password is 482 913. Please change it."}', '{"password":"***"}'],
            'sentences stating a word' => ['{"password":"Your new password is sunshine. Please change it."}', '{"password":"***"}'],
            'sentences stating a token' => ['{"token":"Your token is qwertyuiopasdfgh. Keep it secret."}', '{"token":"***"}'],
            'sentences stating a key' => ['{"api_key":"Your key is abcdefghijklmnop. Keep it safe."}', '{"api_key":"***"}'],
            // 2: "login" and "credentials" name a password only in Laravel's own texts
            'login sentence' => ['{"password":"Admin login is hunter."}', '{"password":"***"}'],
            'login under pwd' => ['{"pwd":"Login code is 482 913."}', '{"pwd":"***"}'],
            'credentials sentences' => ['{"password":"Credentials sunshine rainbow. Credentials horse battery."}', '{"password":"***"}'],
            'login in a second sentence' => ['{"password":"My dog has fleas. My cat has login."}', '{"password":"***"}'],
            'print_r login sentence' => ['[password] => My login is sunshine.', '[password] => *** login is sunshine.'],
            // 3: a fallback is not a name of the variable
            'fallback naming a key word' => ["'password' => \$hunterxyz ?? 'token',", "'password' => *** ?? 'token',"],
            'fallback with a secret word' => ["'password' => \$hunterxyz ?? 'my-secret',", "'password' => *** ?? 'my-secret',"],
            'fallback with an arrow' => ["'password' => \$hunterxyz ?? '->',", "'password' => *** ?? '->',"],
            'colon fallback' => ["password: \$hunterxyz ?? 'key'", "password: *** ?? 'key'"],
            'json fallback' => ['{"password": $hunterxyz ?? "session"}', '{"password": *** ?? "session"}'],
            // 4: dump keeps only in dump forms and for class-name shapes
            'colon print_r object' => ["password: hunter2xyz Object\n(", 'password: *** Object ('],
            'print_r credential-like class' => ["[password] => Zq8Wv7Ux3k Object\n(", '[password] => *** Object ('],
            'arrow print_r object' => ["'password' => Zq8Wv7Ux3k Object\n(", "'password' => *** Object ("],
            'colon namespaced print_r object' => ['password: Zq8Wv7Ux3k'.$bs."Foo Object\n(", 'password: *** Object ('],
            'colon var_dump object' => ['password: object(hunter2xyz)#1 (0) {', 'password: ***)#1 (0) {'],
            'colon float' => ['token: float(12345.6789)', 'token: ***)'],
            // 5: a class constant's class is a class-name shape
            'credential-like class constant' => ["'password' => Zq8Wv7Ux3k::A,", "'password' => ***,"],
            'class with digits' => ["'password' => Hunter2xyz::A,", "'password' => ***,"],
            'namespace with digits' => ["'password' => Hunter2xyz".$bs.'Abc::X,', "'password' => ***,"],
            // 6: an algorithm is kept only as the first argument of a hash function
            'password_hash literal' => ["'password' => password_hash('md5', PASSWORD_DEFAULT),", "'password' => password_hash('***', PASSWORD_DEFAULT),"],
            'crypt literal' => ["'password' => crypt('sha512', \$x),", "'password' => crypt('***', \$x),"],
            'spaced equals hash literal' => ["token = hash('sha256', 'hunter2xyz')", "token = hash('sha256', '***')"],
            // 7: the dump forms of #215's phrases stay narrow
            'var_dump string credential' => ['["token"]=> string(12) "abc123def456"', '["token"]=> string(12) "***"'],
            'print_r phrase with another word' => ['[token] => Invalid hunter token', '[token] => *** hunter token'],
            'print_r phrase then a word' => ['[token] => Token expired abc', '[token] => *** expired abc'],
        ];
    }

    /**
     * Credentials inside multi-sentence values, which are redacted as master did unless
     * the value is one of Laravel's stock texts, and PIN-length whole floats in a dump.
     *
     * @return array<string, array{string, string}>
     */
    public static function shortMessagesFinalReviewLeaks(): array
    {
        $rows = [
            'use instead' => '{"password":"The password has expired. Use sunshine instead."}',
            'token use instead' => '{"token":"The token has expired. Use qwertyuiopasdfgh instead."}',
            'key revoked, new one' => '{"api_key":"The key was revoked. New one qwertyuiopasdfgh."}',
            'new one is' => '{"password":"The password has expired. The new one is sunshine."}',
            'reset to' => '{"password":"Your password has been reset to sunshine. Please change it after login."}',
            'is now' => '{"password":"Your new password is now sunshine. Please change it."}',
            'being set to' => '{"password":"Your password is being set to sunshine. Please change it."}',
            'will be' => '{"password":"Your temporary password will be sunshine. Please change it."}',
            'for admin is' => '{"password":"The password for admin is sunshine. Please change it."}',
            'apposition' => '{"password":"Your password, sunshine, has expired. Please reset it."}',
            'changed to a number' => '{"password":"Your password has been changed to 482 913. Please log in."}',
        ];
        $cases = [];

        foreach ($rows as $name => $input) {
            $cases[$name] = [$input, (string) preg_replace('/:"[^"]*+"\}\z/', ':"***"}', $input)];
        }

        return $cases + [
            'var_dump string' => [
                '["password"]=> string(41) "Your password has been reset to sunshine. Please log in."',
                '["password"]=> string(41) "***"',
            ],
            'php array literal' => ["'password' => 'The password has expired. Use sunshine instead.',", "'password' => '***',"],
            'four-digit whole float' => ['["password"]=> float(1234)', '["password"]=> ***)'],
            'five-digit whole float' => ['["password"]=> float(12345)', '["password"]=> ***)'],
        ];
    }

    /**
     * A lookup call whose quoted name is not a key word is not kept as code; only the
     * secret's absence is asserted, since the redaction leaves the call unbalanced.
     */
    public function testLookupOfANonKeyNameHidesTheName(): void
    {
        $this->assertStringNotContainsString('hunterxyz', MessageHelper::sanitizeErrorMessage("'password' => \$request->input('hunterxyz', ''),", 1000));
    }

    /**
     * Narrow round: var_dump's string(N) is read past only by the status-phrase guard,
     * and a double-escaped newline is skipped only after a ':' key. Each expected
     * output is master's.
     *
     * @return array<string, array{string, string}>
     */
    public static function shortMessagesNarrowRoundLeaks(): array
    {
        $bs = chr(92);

        return [
            'var_dump sentence stating the password' => ['["password"]=> string(25) "The password is sunshine."', '["password"]=> string(25) "***"'],
            'var_dump sentence with a token inside' => ['["token"]=> string(33) "Token qwertyuiopasdfgh is invalid"', '["token"]=> string(33) "***"'],
            'var_dump sentence with a word inside' => ['["token"]=> string(28) "Your token hunter was revoked"', '["token"]=> string(28) "***"'],
            'multi-line var_dump sentence' => [
                "array(1) {\n  [\"password\"]=>\n  string(25) \"The password is sunshine.\"\n}",
                'array(1) {   ["password"]=>   string(25) "***" }',
            ],
            'escaped equals key before a double-escaped newline' => [
                '{'.$bs.'"message'.$bs.'":'.$bs.'"password='.$bs.$bs.'n'.$bs.'"}',
                '{'.$bs.'"message'.$bs.'":'.$bs.'"password=***'.$bs.'"}',
            ],
            'equals key before a double-escaped newline' => ['{"message":"password='.$bs.$bs.'n"}', '{"message":"password=***"}'],
            'equals key before a double-escaped newline and more' => ['{"message":"token='.$bs.$bs.'n","code":401}', '{"message":"token=***","code":401}'],
            'equals key in a list before a double-escaped newline' => ['["password='.$bs.$bs.'n", "x"]', '["password=***", "x"]'],
        ];
    }

    #[DataProvider('shortMessagesNarrowRoundLeaks')]
    public function testRedactsShortMessagesNarrowRoundLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    #[DataProvider('shortMessagesFinalReviewLeaks')]
    public function testRedactsShortMessagesFinalReviewLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    #[DataProvider('shortMessagesReviewLeaks')]
    public function testRedactsShortMessagesReviewLeaks(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    // ---------------------------------------------------------------------
    // #228–#230: highlights hidden elsewhere, escape residue, slow and withheld inputs
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function escapeGapRows(): array
    {
        $st = "\e".chr(92);

        return [
            '#228 ripgrep highlight in another line' => ["DB_PASSWORD=my\e[0m\e[1m\e[31mdatabase\e[0mpass\nDB_DATABASE=laravel_\e[0m\e[1m\e[31mdatabase\e[0m", 'DB_PASSWORD=*** DB_DATABASE=laravel_ database'],
            '#228 plain copy of a ripgrep-split password' => ["DB_PASSWORD=my\e[0m\e[1m\e[31mdatabase\e[0mpass\nlog: mydatabasepass end", 'DB_PASSWORD=*** log: *** end'],
            '#228 highlight at the start of a value' => ["DB_USERNAME=\e[01;31m\e[Kforge\e[m\e[K\nDB_PASSWORD=\e[01;31m\e[Kforge\e[m\e[K123", 'DB_USERNAME=forge DB_PASSWORD=***'],
            '#228 tag around a coloured value' => ["<error>pass=Zq8\e[37;41mWv7Ux\e[39;49m</error>", '<error>pass=*** </error>'],
            '#228 coloured key before an ordinary word and a full stop' => ["\e[33mtoken\e[0m=invalid. (the session is invalid)", 'token=*** (the session is invalid)'],
            '#228 ordinary word and a full stop' => ['token=invalid. (the session is invalid)', 'token=*** (the session is invalid)'],
            '#229 token in an osc 8 url' => ["\e]8;;https://x/?token=abc123def456".$st.'link'."\e]8;;".$st.' more', 'link more'],
            '#229 osc 8 inside a quoted value' => ['{"token":"'."\e]8;;u".$st.'abc123def456'."\e]8;;".$st.'"}', '{"token":"***"}'],
            '#229 colour code between a quote and a key' => ['{"message":"'."\e[1mtoken=abc123def456\e[0m".'"}', '{"message":"token=***"}'],
            '#229 stray esc before a bracketed word' => ["\e[mysql] connection refused", ' [mysql] connection refused'],
            '#229 bearer token before an osc 8 end' => ['Bearer abc123def456'."\e]8;;".$st, 'Bearer ***'],
        ];
    }

    #[DataProvider('escapeGapRows')]
    public function testEscapeGapsLeaveNoResidueAndKeepOtherLines(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 100000));
    }

    /**
     * Secrets next to the #228/#229 rows, each still hidden.
     *
     * @return array<string, array{string, string}> input, the secret that must not show
     */
    public static function escapeGapControls(): array
    {
        $st = "\e".chr(92);

        return [
            'ripgrep-split password copied with the same colours' => ["DB_PASSWORD=my\e[0m\e[1m\e[31mdatabase\e[0mpass\nlog: my\e[0m\e[1m\e[31mdatabase\e[0mpass rejected", 'database'],
            'ripgrep-split password copied with a grep split' => ["DB_PASSWORD=my\e[0m\e[1m\e[31mdatabase\e[0mpass\nlog: my\e[1mdatabase\e[0mpass rejected", 'database'],
            'grep highlight at the start of a password, copied plain' => ["DB_PASSWORD=\e[01;31m\e[Kforge\e[m\e[K123\nlog: forge123 rejected", 'forge123'],
            'grep highlight at the start of a password, copied coloured' => ["DB_PASSWORD=\e[01;31m\e[Kforge\e[m\e[K123\nlog: \e[01;31m\e[Kforge\e[m\e[K123 rejected", '123 rejected'],
            'coloured pass value inside a tag' => ["<error>pass=Zq8\e[37;41mWv7Ux\e[39;49m</error>", 'Wv7Ux'],
            'coloured pass value inside a tag, copied' => ["<error>pass=Zq8\e[37;41mWv7Ux\e[39;49m</error> and Zq8Wv7Ux", 'Zq8Wv7Ux'],
            'ordinary word and a full stop after a colon key' => ['api_key: invalid. and more', 'invalid.'],
            'token in an osc 8 url' => ["\e]8;;https://x/?token=abc123def456".$st.'link'."\e]8;;".$st.' more', 'abc123def456'],
            'token in an osc 8 url, copied' => ["\e]8;;https://x/?token=abc123def456".$st.'link'."\e]8;;".$st.' abc123def456', 'abc123def456'],
            'osc 8 inside a quoted value' => ['{"token":"'."\e]8;;u".$st.'abc123def456'."\e]8;;".$st.'"}', 'abc123def456'],
            'colour code between a quote and a key' => ['{"message":"'."\e[1mtoken=abc123def456\e[0m".'"}', 'abc123def456'],
            'colour code between a single quote and a key' => ["['\e[1mpassword=hunter2xyz\e[0m']", 'hunter2xyz'],
            'bearer token before an osc 8 end' => ['Bearer abc123def456'."\e]8;;".$st, 'abc123def456'],
            'bearer token split by bold' => ["Bearer abc123\e[1mdef456ghi\e[0m", 'def456ghi'],
            'bare reset before a bracketed secret' => ["\e[mpassword=hunter2xyz]", 'hunter2xyz'],
        ];
    }

    #[DataProvider('escapeGapControls')]
    public function testEscapeGapControlsStayHidden(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, 100000));
    }

    public function testEscapeSplitWordsSharingAPrefixScaleLinearly(): void
    {
        // One value of many dash-joined words with the same first 4 bytes, then as many
        // escape-split words that start the same way: each split word was compared with
        // every value word that shares those bytes.
        $build = static function (int $bytes): string {
            $count = intdiv($bytes, 24);
            $words = '';

            for ($i = 0; $i < $count; $i++) {
                $words .= sprintf('-abcd%06dq', $i);
            }

            return "pass\e[2~=x\e[2~y".$words.' '.str_repeat("abcdZ\e[2~Yqq ", $count);
        };

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertStringNotContainsString('abcd000001q', $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    /**
     * @return array<string, array{int, string, bool}> count, value template, withheld
     */
    public static function valueCapWithAndWithoutColour(): array
    {
        return [
            '1000 plain values' => [1000, 'password=v%dabcd ', false],
            '1000 coloured values' => [1000, "password=\e[1mv%dabcd\e[0m ", false],
            '1000 values coloured from the key' => [1000, "\e[33mpassword=\e[39m\e[37;41mv%dabcd\e[39;49m ", false],
            '1001 plain values' => [1001, 'password=v%dabcd ', true],
            '1001 coloured values' => [1001, "password=\e[1mv%dabcd\e[0m ", true],
        ];
    }

    #[DataProvider('valueCapWithAndWithoutColour')]
    public function testValueCapIsTheSameWithAndWithoutColour(int $count, string $template, bool $withheld): void
    {
        $message = '';

        for ($i = 0; $i < $count; $i++) {
            $message .= sprintf($template, $i);
        }

        $result = MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX);

        if ($withheld) {
            $this->assertSame(self::REDACTION_FAILED, $result);

            return;
        }

        $this->assertNotSame(self::REDACTION_FAILED, $result);
        $this->assertStringNotContainsString('v'.($count - 1).'abcd', $result);
        $this->assertStringNotContainsString("\e", $result);
    }

    /**
     * @return array<string, array{int, bool}> distinct values, withheld
     */
    public static function valuesInManyColourings(): array
    {
        return [
            'under four times the cap as written' => [600, false],
            'over four times the cap as written' => [800, true],
        ];
    }

    #[DataProvider('valuesInManyColourings')]
    public function testValuesInManyColouringsAreBoundedAsWritten(int $count, bool $withheld): void
    {
        // Each value in five colourings counts once against the cap, but is six values
        // as written (five coloured, one past the colour), which are bounded too.
        $message = '';

        for ($i = 0; $i < $count; $i++) {
            foreach ([31, 32, 33, 34, 35] as $colour) {
                $message .= "password=\e[{$colour}mv{$i}abcd\e[0m ";
            }
        }

        $result = MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX);

        $this->assertSame($withheld, $result === self::REDACTION_FAILED);
        $this->assertStringNotContainsString('abcd', $result);
    }

    public function testRepeatedColouredValuesCountOnce(): void
    {
        // 128 KB of 800 distinct values, each written twice in colour.
        $message = '';

        for ($i = 0; $i < 800; $i++) {
            $value = sprintf('v%03d', $i).str_repeat('k', 64);
            $message .= "token=\e[1m{$value}\e[0m token=\e[1m{$value}\e[0m ";
        }

        $result = MessageHelper::sanitizeErrorMessage($message, PHP_INT_MAX);

        $this->assertGreaterThan(128000, strlen($message));
        $this->assertNotSame(self::REDACTION_FAILED, $result);
        $this->assertStringNotContainsString('kkkk', $result);
    }

    /**
     * Review of the #228–#230 fix: secrets the first version of it showed.
     *
     * @return array<string, array{string, string}> input, the secret that must not show
     */
    public static function escapeGapReviewLeaks(): array
    {
        $st = "\e".chr(92);

        return [
            'copy of a value split by a colour before a 7' => ["token=Zq8Wv\e[1;31m7Ux3kPq\e[0m\nlog: Zq8Wv7Ux3kPq rejected", 'Zq8Wv7Ux3kPq'],
            'copy of a quoted value with a reset before an E' => ["auth_token=\"Q2P_s7\e[1;31mxaE23vzD\e[0mE\"\nlog: Q2P_s7xaE23vzDE rejected", 'Q2P_s7xaE23vzDE'],
            'bare reset inside a bracketed value' => ["[password=forge\e[mSecretTail99]", 'SecretTail99'],
            'grep highlight inside a bracketed value' => ["[DB_PASSWORD=\e[01;31m\e[Kforge\e[m\e[K123]", '123]'],
            'grep highlight in a print_r style value' => ["Array ( [secret: \e[01;31m\e[KQV6ZbQ5b_TSW3tH]]", 'QV6ZbQ5b_TSW3tH'],
            'stray st before the quote in a json value' => ['{"token":"abc'.$st.'"def456ghi"}', 'def456ghi'],
            'stray st before the quote in a php literal' => ["'password' => 'abc{$st}'hunter2xyz'", 'hunter2xyz'],
            'stray st in an authorization bearer token' => ["Authorization: Bearer abc123{$st}def456ghi more", 'def456ghi'],
            'text glued after a closing tag' => ["password=hunter\e[0m</b>2xyzsecret", '2xyzsecret'],
            'second half of a split secret, highlighted' => ["password=abcd1234\e[1mefgh5678\e[0m and efgh5678", 'efgh5678'],
            'first half of a split secret, highlighted' => ["password=abcd1234\e[1mefgh5678\e[0m and abcd1234", 'abcd1234'],
            'second half of a secret split by a stray esc' => ["password=abcd1234\eefgh5678 and efgh5678", 'efgh5678'],
            'first half of a secret split by a stray esc' => ["password=abcd1234\eefgh5678 and abcd1234", 'abcd1234'],
            // Found by fuzzing the fix against the previous release.
            'copy split by a colour, of a value cut before a closing tag' => ["\"secret=\e[1;31mQsXskWTfe6tNiQ\e[0m</b> tail\nlog: QsXskWTfe6tNi\e[39;49mQ rejected", 'QsXskWTfe6tNi'],
            'copy split by a key code, of a value cut before a closing tag' => ["(\"auth_token: QEEijDzEJsskTY\e[39;49m</error>\nlog: \e[0mQEEijDz\e[2~EJsskTY rejected", 'EJsskTY'],
            'bare reset after a stray esc in a bracketed value' => ["[auth_token=QBeUVWDs\e\e[01;31m\e[K[mzBd4uN]", 'zBd4uN'],
            'plain copy of a bearer token that starts with grep codes' => ["{Authorization: Bearer \e[m\e[KQKtvqK\e(B\e[m5zc\e[01;31m\e[Kk6hbg\"}\nlog: \e[m\e[KQKtvqK5zck6hbg rejected", 'QKtvqK5zck6hbg'],
            'bearer token with a title sequence and a colour inside' => ["x \"Bearer Q9\e]0;t\x07h94MKE\e[0;38;5;113mMBFxM2)", 'MBFxM2'],
            'plain copy of a quoted value split by a hyperlink and stray escapes' => ["x \"api_key=\"QX\e]8;;u{$st}7{$st}F\e[39;49m+BRQmjd97xY;\nlog: QX7F+BRQmjd97xY rejected", 'BRQmjd97xY'],
            'bel inside a value' => ["password=hunter\x07xyz123", 'xyz123'],
        ];
    }

    #[DataProvider('escapeGapReviewLeaks')]
    public function testEscapeGapReviewLeaksStayHidden(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, 100000));
    }

    /**
     * Review of the #228–#230 fix: residue and words hidden that the first version of it
     * left or hid, and a BEL-terminated hyperlink around a token.
     *
     * @return array<string, array{string, string}>
     */
    public static function escapeGapReviewOutputs(): array
    {
        return [
            'grep highlight at the start of a bracketed word' => ["[\e[01;31m\e[Kuser\e[m\e[Kname] logged in", '[ user name] logged in'],
            'grep highlight at the start of a bracketed key' => ["config[\e[01;31m\e[Kpass\e[m\e[Kword] = x", 'config[ pass word] = x'],
            'start of a split password highlighted before an at sign' => ["DB_PASSWORD=forge\e[1m123\e[0m\nDB_USERNAME=\e[1mforge\e[0m@host", 'DB_PASSWORD=*** DB_USERNAME=forge @host'],
            'start of a split password highlighted before a tag' => ["DB_PASSWORD=forge\e[1m123\e[0m\nDB_USERNAME=\e[1mforge\e[0m</x>", 'DB_PASSWORD=*** DB_USERNAME=forge </x>'],
            'start of a split password highlighted before a plus' => ["DB_PASSWORD=forge\e[1m123\e[0m\nDB_USERNAME=\e[1mforge\e[0m+x", 'DB_PASSWORD=*** DB_USERNAME=forge +x'],
            'both halves of a split secret' => ["password=abcd1234\e[1mefgh5678\e[0m and efgh5678 and abcd1234", 'password=*** and *** and ***'],
            'a split secret with punctuation in its first half' => ["password=abcd-1234\e[1mefgh5678\e[0m and abcd-1234", 'password=*** and ***-***'],
            'a short letters-only half stays' => ["DB_USERNAME=\e[01;31m\e[Kforge\e[m\e[K\nDB_PASSWORD=\e[01;31m\e[Kforge\e[m\e[K123", 'DB_USERNAME=forge DB_PASSWORD=***'],
            'token in a bel-terminated osc 8 url' => ["\e]8;;https://x/?token=abc123def456\x07link\e]8;;\x07 more", 'link more'],
        ];
    }

    #[DataProvider('escapeGapReviewOutputs')]
    public function testEscapeGapReviewOutputs(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 100000));
    }

    /**
     * Second review of the #228–#230 fix: secrets its first revision showed.
     *
     * @return array<string, array{string, string}> input, the secret that must not show
     */
    public static function escapeGapSecondReviewLeaks(): array
    {
        $st = "\e".chr(92);

        return [
            'git color-words copy after a bare reset' => ["password=hunter2xyz\nlist[\e[31m-\e[mhunter2xyz]", 'hunter2xyz'],
            'bare reset before a bracketed copy' => ["password=hunter2xyz\n[\e[mhunter2xyz]", 'hunter2xyz'],
            'keyed value in parentheses after a bare reset' => ["password=(\e[mhunter2xyz])", 'hunter2xyz'],
            'bold inside a parenthesised value' => ["api_key=(Zq8\e[1mWv7Ux3kPq9\e[0m)", 'Wv7Ux3kPq9'],
            'colour inside a bracketed value' => ["password=[\e[31mhunter2xyz\e[0m]", 'hunter2xyz'],
            'colour inside a bracketed colon value' => ["api_key: [Q\e[32mPapCqQg6YGgng\e[m]", 'PapCqQg6YGgng'],
            'colour inside a json list value' => ["{\"password\":[\e[0;32m\"abc123def456\"\e[0m]}", 'abc123def456'],
            'colour inside a list after a colon key' => ["password: [\e[31mhunter2xyz\e[0m]", 'hunter2xyz'],
            'stray esc before p in a bearer token' => ["Bearer abc123\ePdefghijkl", 'defghijkl'],
            'stray esc before x in a quoted bearer token' => ["curl -H 'Bearer abc123\eXdefghijkl'", 'defghijkl'],
            'stray st in an authorization bearer token' => ["Authorization: Bearer Qs{$st}enfSegwffcuj", 'enfSegwffcuj'],
        ];
    }

    #[DataProvider('escapeGapSecondReviewLeaks')]
    public function testEscapeGapSecondReviewLeaksStayHidden(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, 100000));
    }

    /**
     * Second review of the #228–#230 fix: residue, a list hidden whole, and console tags
     * kept without escapes too.
     *
     * @return array<string, array{string, string}>
     */
    public static function escapeGapSecondReviewOutputs(): array
    {
        return [
            'bare reset inside a bracketed word' => ["[\e[mlocal] password reset", '[ local] password reset'],
            'bare reset after a blank inside a value' => ["password=abc \e[m123xyz]", 'password=*** 123xyz]'],
            'colour inside a bracketed value' => ["password=[\e[31mhunter2xyz\e[0m]", 'password=[***]'],
            'colour inside a json list value' => ["{\"password\":[\e[0;32m\"abc123def456\"\e[0m]}", '{"password":[ "***"]}'],
            'console tag around a value' => ['<error>pass=Zq8Wv7Ux</error>', '<error>pass=***</error>'],
            'console tag around a colon value' => ['<info>token: abc123def456</info>', '<info>token: ***</info>'],
            'console tag around a coloured value' => ["<error>pass=Zq8\e[37;41mWv7Ux\e[39;49m</error>", '<error>pass=*** </error>'],
        ];
    }

    #[DataProvider('escapeGapSecondReviewOutputs')]
    public function testEscapeGapSecondReviewOutputs(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 100000));
    }

    /**
     * @return array<string, array{string, int}> repeated text, small size in bytes (the large one is four times as many)
     */
    public static function escapeGapScalingShapes(): array
    {
        return [
            'values each before a bel' => ["token=a\x07 ", 131072],
            'values before a bel after a long open hyperlink' => ['belfar', 131072],
            'values cut at a semicolon inside a colour code' => [">pass=a\e[1;2mb", 8192],
            'values cut at a semicolon before a reset' => ["(token=ab\e[0;1mc", 8192],
            'tagged values cut at a semicolon' => ["pass=Zq8\e[37;41mWv\e[39;49m</error>", 8192],
            'values each ending at a bel' => ["password=ab\x07", 262144],
            'values each ending at an st' => ["password=ab\e".chr(92), 262144],
            'values each in a dcs' => ["\ePtoken=ab\e".chr(92), 65536],
            'values each in a pm' => ["\e^token=ab\e".chr(92), 65536],
            'values each in an apc' => ["\e_api_key=ab\e".chr(92), 65536],
            'values each in a pm with a colour after its st' => ["\e^token=ab\e".chr(92)."\e[0m", 65536],
            'values each in an osc 0' => ["\e]0;password=ab\e".chr(92), 65536],
        ];
    }

    /**
     * Fourth review of the #228–#230 fix: a closing tag inside a value does not end it.
     *
     * @return array<string, array{string}>
     */
    public static function closingTagInsideAValue(): array
    {
        return [
            'empty closing tag before a dash' => ['password=Zq8W</>-v7Ux9'],
            'closing tag before a full stop' => ['password=Zq8W</a>.v7Ux9'],
            'closing tag before a slash' => ['api_key=Zq8W</x>/v7Ux9 done'],
            'empty closing tag after a colon key' => ['password: Zq8W</>-v7Ux9'],
            'closing tag after a colour code' => ["secret=Zq8W\e[1m</b>-v7Ux9"],
            'closing tag in a value and its copy' => ['password=Zq8W</>-v7Ux9 and Zq8W</>-v7Ux9'],
        ];
    }

    #[DataProvider('closingTagInsideAValue')]
    public function testClosingTagInsideAValueDoesNotShowItsTail(string $input): void
    {
        $this->assertStringNotContainsString('v7Ux9', MessageHelper::sanitizeErrorMessage($input, 100000));
    }

    #[DataProvider('escapeGapScalingShapes')]
    public function testEscapeGapShapesScaleLinearly(string $seed, int $bytes): void
    {
        $build = static fn (int $size): string => $seed === 'belfar'
            ? "\e]8;;".str_repeat('x', intdiv($size, 2)).str_repeat(" token=ab\x07", intdiv($size, 20))
            : str_repeat($seed, intdiv($size, strlen($seed)) + 1);

        [$small, $smallResult] = $this->fastestOfTwo($build($bytes));
        [$large, $largeResult] = $this->fastestOfTwo($build(4 * $bytes));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('%d KB: %.3fs, %d KB: %.3fs', $bytes / 1024, $small, 4 * $bytes / 1024, $large));
    }

    /**
     * A credential inside a string sequence (a hyperlink's URL, a window title) is
     * removed with the sequence, leaving none of its text, also when the rule that
     * redacts it would read past the sequence's BEL or ST; and an empty key keeps the
     * closing console tag after it (issue #269).
     *
     * @return array<string, array{string, string}>
     */
    public static function stringSequenceResidue(): array
    {
        return [
            'bearer in a hyperlink url, bel' => ["\e]8;;https://x/?h=Bearer abc123\x07link\e]8;;\x07 more", 'link more'],
            'bearer in a hyperlink url, st' => ["\e]8;;https://x/?h=Bearer abc123def456\e\\link\e]8;;\e\\ more", 'link more'],
            'authorization in a window title, bel' => ["\e]0;Authorization: Bearer abc123def456\x07 rest text", ' rest text'],
            'authorization in a window title, st' => ["\e]0;Authorization: Bearer abc123def456\e\\ rest text", ' rest text'],
            'cookie in a window title' => ["\e]0;Cookie: a=hunter2xyz; b=hunter3xyz\x07 rest", ' rest'],
            'mysql password in a window title' => ["\e]0;mysql -phunter2xyz\x07 rest", ' rest'],
            'password flag in a window title' => ["\e]0;x --password=".'hunter2xyz'."\x07 rest", ' rest'],
            'bearer copy after a window title' => ["\e]0;Authorization: Bearer abc123def456\x07 then abc123def456 again", ' then *** again'],
            'empty key before a closing tag' => ['<comment>password:</comment> <info>hidden</info>', '<comment>password:</comment> <info>hidden</info>'],
            'empty equals key before a closing tag' => ['<error>token=</error> retry', '<error>token=</error> retry'],
            'key value before a closing tag' => ['<comment>password:hunter2xyz</comment> <info>hidden</info>', '<comment>password:***</comment> <info>hidden</info>'],
        ];
    }

    #[DataProvider('stringSequenceResidue')]
    public function testStringSequenceLeavesNoResidue(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX));
    }

    /**
     * A string sequence whose text ends in a key, a separator or a scheme may have its
     * value after its BEL or ST, which stays hidden.
     *
     * @return array<string, array{string, string}>
     */
    public static function valueAfterAStringSequence(): array
    {
        return [
            'equals key' => ["\e]0;password=\x07hunter2xyz", 'hunter2xyz'],
            'colon key' => ["\e]0;token: \x07hunter2xyz", 'hunter2xyz'],
            'quoted colon key' => ["\e]0;\"token\": \x07\"hunter2xyz\"", 'hunter2xyz'],
            'arrow key' => ["\e]0;secret_key => \x07hunter2xyz", 'hunter2xyz'],
            'scheme' => ["\e]0;x Bearer \x07hunter2xyz end", 'hunter2xyz'],
            'st after a colon key' => ["\e]0;token: \e\\hunter2xyz", 'hunter2xyz'],
            'value glued after a closing tag' => ['<comment>password:</comment>hunter2xyz', 'hunter2xyz'],
            'mysql password flag' => ["\e]0;mysql -p\x07hunter2xyz end", 'hunter2xyz'],
            'mysql password flag after a tab' => ["\e]0;mysql\t-p\x07hunter2xyz end", 'hunter2xyz'],
        ];
    }

    #[DataProvider('valueAfterAStringSequence')]
    public function testValueAfterAStringSequenceStaysHidden(string $input, string $secret): void
    {
        $this->assertStringNotContainsString($secret, MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX));
    }

    /**
     * A very long unbroken run of escape sequences is removed and the message returned,
     * rather than hitting pcre.backtrack_limit and failing closed (issue #270). Each run
     * is longer than one match of the whole run could take with or without the JIT.
     *
     * @return array<string, array{string, string}>
     */
    public static function longEscapeRuns(): array
    {
        return [
            'bare resets before text' => [str_repeat("\e[m", 260000).str_repeat('a', 1000), str_repeat('a', 1000)],
            'resets after a keyed value' => ['token=ab'.str_repeat("\e[0m", 400000), 'token=***'],
            'colours before a secret' => [str_repeat("\e[1;31m", 400000).'password=hunter2xyz', 'password=***'],
            'hyperlinks before text' => [str_repeat("\e]8;;\x07", 400000).'done', 'done'],
        ];
    }

    #[DataProvider('longEscapeRuns')]
    public function testLongEscapeRunIsNotWithheld(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, PHP_INT_MAX));
    }

    public function testEscapeRunReadersFailClosedWhenTheRegexEngineGivesUp(): void
    {
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        $results = [];

        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');

            foreach (['removeEscapes', 'guardView'] as $method) {
                $results[$method] = (new \ReflectionMethod(MessageHelper::class, $method))->invoke(null, "x \e[1mhunter2\e[0m y");
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame(['removeEscapes' => null, 'guardView' => null], $results);
    }

    // ---------------------------------------------------------------------
    // #264–#266: more status messages kept, coloured or unquoted ones too, a
    // status phrase before an Authorization scheme, and the enclosing string's end
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function statusPhraseRows(): array
    {
        $bs = chr(92);

        return [
            // #264: other outcome words
            '#264 wrong' => ['{"password":"Wrong password"}', '{"password":"Wrong password"}'],
            '#264 not found' => ['{"token":"Token not found"}', '{"token":"Token not found"}'],
            '#264 or' => ['{"token":"Invalid or expired token"}', '{"token":"Invalid or expired token"}'],
            '#264 client' => ['{"client_secret":"Invalid client secret"}', '{"client_secret":"Invalid client secret"}'],
            // #264: a print_r value inside a JSON string, and the stock text unquoted or after a colon
            '#264 print_r in a json string' => ['{"msg":"[token] => Invalid token"}', '{"msg":"[token] => Invalid token"}'],
            '#264 print_r stock text' => [
                '[password] => These credentials do not match our records.',
                '[password] => These credentials do not match our records.',
            ],
            '#264 colon stock text' => [
                'password: "These credentials do not match our records."',
                'password: "These credentials do not match our records."',
            ],
            // #264: coloured forms of kept values
            '#264 coloured phrase' => ["{\"token\":\"Invalid token\e[0m\"}", '{"token":"Invalid token"}'],
            '#264 colour before a quoted key' => ["\e[31m'password' => self::DEFAULT_PASSWORD,", "'password' => self::DEFAULT_PASSWORD,"],
            '#264 coloured var_dump float' => ["[\"token\"]=> float(1234.5)\e[0m", '["token"]=> float(1234.5)'],
            '#264 coloured hash algorithm' => ["'token' => hash(\e[32m'sha256'\e[39m, \$token)", "'token' => hash('sha256', \$token)"],
            // #265: a status phrase or a coloured status word before a scheme
            '#265 status phrase' => ['Authorization: Invalid token. Bearer abc123def456', 'Authorization: Invalid token. Bearer ***'],
            '#265 negation phrase' => ['Authorization: Not authorized: Bearer abc123def456', 'Authorization: Not authorized: Bearer ***'],
            '#265 coloured status word' => ["Authorization: Unauthenticated.\e[0m Bearer abc123def456", 'Authorization: Unauthenticated. Bearer ***'],
            'colour before the scheme' => ["Authorization: \e[0m Bearer abc123def456", 'Authorization:  Bearer ***'],
            // #266: the closing quote of the string around the value is kept
            '#266 class constant in a json string' => ['{"msg":"\'password\' => self::DEFAULT_PASSWORD"}', '{"msg":"\'password\' => self::DEFAULT_PASSWORD"}'],
            '#266 constant in a json string' => ['{"msg":"\'password\' => PASSWORD_DEFAULT"}', '{"msg":"\'password\' => PASSWORD_DEFAULT"}'],
            '#266 escaped authorization header' => [
                '{'.$bs.'"Authorization'.$bs.'":'.$bs.'"Bearer abc123def456'.$bs.'"}',
                '{'.$bs.'"Authorization'.$bs.'":'.$bs.'"Bearer ***'.$bs.'"}',
            ],
            'print_r value in a json string' => ['{"msg":"[password] => hunter2xyz"}', '{"msg":"[password] => ***"}'],
            'php array value in a json string' => ['{"msg":"\'password\' => hunter2xyz"}', '{"msg":"\'password\' => ***"}'],
            'bearer in a json string' => ['{"msg":"Bearer abc123def456"}', '{"msg":"Bearer ***"}'],
            // No key before the quote shows that it closes a string: the token is taken whole.
            'bearer before an escaped quote' => ['x Bearer abc123def456'.$bs.'"}', 'x Bearer ***'],
        ];
    }

    #[DataProvider('statusPhraseRows')]
    public function testKeepsStatusPhrasesAndTheStringAroundAValue(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets in the positions the #264–#266 guards read.
     *
     * @return array<string, array{string, string}>
     */
    public static function statusPhraseControls(): array
    {
        $bs = chr(92);

        return [
            // #264: the wider vocabulary stays a phrase of known words that names the key
            'wrong alone' => ['{"password":"Wrong"}', '{"password":"***"}'],
            'wrong then a credential' => ['{"password":"Wrong Zq8Wv7Ux3k"}', '{"password":"***"}'],
            'wrong then a word' => ['{"password":"Wrong hunter"}', '{"password":"***"}'],
            'wrong password then a credential' => ['{"password":"Wrong password Zq8Wv7Ux3k"}', '{"password":"***"}'],
            'wrong password then a word' => ['{"password":"Wrong password hunter"}', '{"password":"***"}'],
            'found without not' => ['{"token":"Token found"}', '{"token":"***"}'],
            'not found without the key' => ['{"token":"Hunter not found"}', '{"token":"***"}'],
            'or then a word' => ['{"token":"Invalid or hunter token"}', '{"token":"***"}'],
            'client then a word' => ['{"client_secret":"Invalid client hunter"}', '{"client_secret":"***"}'],
            'json secret' => ['{"password":"hunter2xyz"}', '{"password":"***"}'],
            // #264: print_r in a JSON string, unquoted stock text, the colon form
            'print_r phrase with another word in a json string' => ['{"msg":"[token] => Invalid hunter token"}', '{"msg":"[token] => *** hunter token"}'],
            'print_r stock text then a credential' => [
                '[password] => These credentials do not match our records. hunter2xyz',
                '[password] => *** credentials do not match our records. hunter2xyz',
            ],
            'colon quoted secret' => ['password: "hunter2xyz"', 'password: "***"'],
            'colon quoted status word alone' => ['password: "Expired"', 'password: "***"'],
            'colon quoted sentence stating the password' => ['password: "The password is sunshine."', 'password: "***"'],
            'colon quoted phrase with another word' => ['password: "Wrong hunter password"', 'password: "***"'],
            // #264: coloured values and keys
            'coloured json secret' => ["{\"token\":\"abc123def456\e[0m\"}", '{"token":"***"}'],
            'coloured phrase then a credential' => ["{\"token\":\"Invalid token\e[0m abc123def456\"}", '{"token":"***"}'],
            'coloured quoted key' => ["\e[31m'password' => hunter2xyz,", "'password' => ***,"],
            'coloured var_dump secret' => ["[\"token\"]=> string(12) \"abc123def456\"\e[0m", '["token"]=> string(12) "***"'],
            'coloured four-digit var_dump int' => ["[\"token\"]=> int(1234)\e[0m", '["token"]=> ***)'],
            'coloured hash algorithm then a literal' => ["'token' => hash(\e[32m'sha256'\e[39m, 'hunter2xyz')", "'token' => hash('sha256', '***')"],
            'coloured hash literal' => ["'token' => hash(\e[32m'abc123def456'\e[39m, \$x)", "'token' => ***, \$x)"],
            // #265: a credential after the phrase, with or without a scheme
            'status phrase then a credential' => ['Authorization: Invalid token. abc123def456', 'Authorization: Invalid ***'],
            'status phrase then a word' => ['Authorization: Invalid token. hunterpassword', 'Authorization: Invalid ***'],
            'status phrase with another word' => ['Authorization: Invalid hunter. Bearer abc123def456', 'Authorization: Invalid ***'],
            'status phrase then a basic credential' => ['Authorization: Invalid credentials. Basic dXNlcjpwYXNz', 'Authorization: Invalid credentials. Basic ***'],
            'coloured status word then a credential' => ["Authorization: Unauthenticated.\e[0m abc123def456", 'Authorization: Unauthenticated. ***'],
            'colour before a lone credential' => ["Authorization: \e[0m abc123def456", 'Authorization:  ***'],
            // #266: the whole secret is hidden, with an escaped quote inside it too
            'escaped quote in a value in a json string' => ['{"msg":"[password] => ab'.$bs.'"cdefgh"}', '{"msg":"[password] => ***"}'],
            'quote in a bearer token' => ['{"msg":"Bearer ab"cdefgh"}', '{"msg":"Bearer ***'],
            'escaped authorization header before another key' => [
                '{'.$bs.'"Authorization'.$bs.'":'.$bs.'"Bearer abc123def456'.$bs.'","x":1}',
                '{'.$bs.'"Authorization'.$bs.'":'.$bs.'"Bearer ***'.$bs.'","x":1}',
            ],
            'bare quote in a value in a json string' => ['{"msg":"[password] => ab"cdef"}', '{"msg":"[password] => ***"}'],
            'quote and brace in a value in a json string' => ['{"msg":"[password] => ab"}cd"}', '{"msg":"[password] => ***"}'],
            'quote and brace in a bearer token' => ['{"msg":"Bearer ab"}cd"}', '{"msg":"Bearer ***'],
            'bare quote in a value without a closing one' => ['"[password] => hun"ter2xyz', '"[password] => ***'],
            'quote after a constant in a string' => ['"\'password\' => HUNTER_PASS"xyz', '"\'password\' => ***'],
            'quote after a phrase in a string' => ['"[token] => Invalid token"hunter2xyz', '"[token] => *** token"hunter2xyz'],
            'single status word in a json string' => ['{"msg":"[password] => Expired"}', '{"msg":"[password] => ***"}'],
            'constant with a digit in a json string' => ['{"msg":"\'password\' => hunter2::A1"}', '{"msg":"\'password\' => ***"}'],
        ];
    }

    #[DataProvider('statusPhraseControls')]
    public function testStillRedactsStatusPhraseControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * First review of the #264–#266 fix: a Bearer value under a secret key, a key word or
     * scheme with a ':' as an Authorization value's first word, and what follows a kept
     * status phrase and its scheme.
     *
     * @return array<string, array{string, string}>
     */
    public static function statusPhraseReviewLeaks(): array
    {
        $bs = chr(92);

        return [
            // F1: the closing quote of a Bearer token is not the end of a secret key's value
            'bearer value before a bracket' => ['{"password":"Bearer ab"]cdefgh"}', 'cdefgh'],
            'bearer value before a comma' => ['{"password":"Bearer ab",cdefgh"}', 'cdefgh'],
            'escaped bearer value before a bracket' => ['{'.$bs.'"password'.$bs.'":'.$bs.'"Bearer ab'.$bs.'"]cdefgh'.$bs.'"}', 'cdefgh'],
            'colon bearer value then a word' => ['password: "Bearer abc"] hunter2xyz', 'hunter2xyz'],
            // F2: colour codes before a key word in an Authorization value
            'colour before a token label' => ["Authorization: \e[0m token: Wm4Rt8Ny", 'Wm4Rt8Ny'],
            'colour before a secret label' => ["Authorization: \e[0m secret: Wm4Rt8Ny", 'Wm4Rt8Ny'],
            'colour glued to the label before a token label' => ["Authorization:\e[0m token: Wm4Rt8Ny", 'Wm4Rt8Ny'],
            'colour after a status word before a token label' => ["Authorization: Unauthenticated. \e[0m token: Wm4Rt8Ny", 'Wm4Rt8Ny'],
            // G1: a first word with a ':' is not a scheme
            'token label' => ['Authorization: token: Wm4Rt8Ny', 'Wm4Rt8Ny'],
            'bearer label' => ['Authorization: Bearer: Wm4Rt8Ny', 'Wm4Rt8Ny'],
            'status word then a token label' => ['Authorization: Unauthenticated. token: Wm4Rt8Ny', 'Wm4Rt8Ny'],
            'coloured token label' => ["Authorization: \e[33mtoken\e[0m: Wm4Rt8Ny", 'Wm4Rt8Ny'],
            // F3: after a kept status phrase and its scheme the rest of the value is hidden
            'status phrase, scheme, status word and a colon' => ['Authorization: Invalid token. Token Expired: abc123def456', 'abc123def456'],
            'negation phrase, scheme and a phrase' => ['Authorization: Not authorized: Token not found Zq8Wv7Ux3k', 'Zq8Wv7Ux3k'],
            'status phrase twice' => ['Authorization: Invalid token. Bearer Invalid token. abc123def456', 'abc123def456'],
            'status phrase, bearer and two words' => ['Authorization: Invalid token. Bearer abc123def456 Zq8Wv7', 'Zq8Wv7'],
        ];
    }

    #[DataProvider('statusPhraseReviewLeaks')]
    public function testStatusPhraseReviewLeaksStayHidden(string $input, string $secret): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertNotSame(self::REDACTION_FAILED, $output);
        $this->assertStringNotContainsString($secret, $output);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function statusPhraseReviewOutputs(): array
    {
        $bs = chr(92);

        return [
            'bearer value before a bracket' => ['{"password":"Bearer ab"]cdefgh"}', '{"password":"***"}'],
            'bearer value before a comma' => ['{"password":"Bearer ab",cdefgh"}', '{"password":"***"}'],
            'escaped bearer value before a bracket' => [
                '{'.$bs.'"password'.$bs.'":'.$bs.'"Bearer ab'.$bs.'"]cdefgh'.$bs.'"}',
                '{'.$bs.'"password'.$bs.'":'.$bs.'"***'.$bs.'"}',
            ],
            'token label' => ['Authorization: token: Wm4Rt8Ny', 'Authorization: token: ***'],
            'status phrase, scheme, status word and a colon' => ['Authorization: Invalid token. Token Expired: abc123def456', 'Authorization: Invalid token. Token ***'],
            'negation phrase, scheme and a phrase' => ['Authorization: Not authorized: Token not found Zq8Wv7Ux3k', 'Authorization: Not authorized: Token ***'],
        ];
    }

    #[DataProvider('statusPhraseReviewOutputs')]
    public function testStatusPhraseReviewOutputs(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Second review of the #264–#266 fix: a word before ':' that is no scheme or key word
     * is no label, a Bearer token's closing quote is kept only after a non-secret key, and
     * a key inside a call's arguments hides the arguments.
     *
     * @return array<string, array{string, string}>
     */
    public static function statusPhraseSecondReviewLeaks(): array
    {
        $bs = chr(92);
        $cases = [
            // F1: a credential before ':' is not a label
            'credential before a colon' => ['Authorization: abc123def456: token expired', 'abc123def456'],
            'stripe key before a colon' => ['Authorization: sk_live_51Habc123: invalid api key', 'sk_live_51Habc123'],
            'credential before a colon and a scheme' => ['Authorization: Zq8Wv7Ux3kPq: Bearer abc123def456', 'Zq8Wv7Ux3kPq'],
            'json credential before a colon' => ['{"Authorization":"Zq8Wv7Ux3k: more"}', 'Zq8Wv7Ux3k'],
            'capitalised word with a digit before a colon' => ['Authorization: Hunter2: x', 'Hunter2'],
            'word before a colon' => ['Authorization: hunter: x', 'hunter'],
            'equals form' => ['authorization=Zq8Wv7Ux3k: more', 'Zq8Wv7Ux3k'],
            'proxy authorization' => ['Proxy-Authorization: Zq8Wv7Ux3k: more', 'Zq8Wv7Ux3k'],
            // F2: a Bearer value that may be a secret key's is taken whole
            'secret value with a word before bearer' => ['{"password":"pass Bearer ab"]cdefgh123"}', 'cdefgh123'],
            'secret value with a status word before bearer' => ['{"password":"Invalid. Bearer ab"]cdefgh123"}', 'cdefgh123'],
            'quoted bearer after a word under a secret key' => ['{"password":"x Bearer ab",cdefgh123"}', 'cdefgh123'],
            'var_dump bearer value' => ['["password"]=> string(20) "Bearer ab"]cdefgh123"', 'cdefgh123'],
            'coloured key and value' => ["{\e[34;1m\"password\"\e[0m:\e[0;32m\"Bearer ab\"]cdefgh123\"\e[0m}", 'cdefgh123'],
            'coloured value' => ["{\"password\":\e[32m\"Bearer ab\"]cdefgh123\"}", 'cdefgh123'],
            'spaces before the value' => ['{"password":'.str_repeat(' ', 130).'"Bearer ab"]cdefgh123"}', 'cdefgh123'],
            'nested object under a secret key' => ['{"password":{"v":"Bearer ab"]cdefgh123"}}', 'cdefgh123'],
            // F3, G2: keys inside a call's arguments
            'coloured hash with a php array' => ["'token' => hash(\e[32m'sha256'\e[39m, json_encode(['password' => Zq8Wv7Ux3k]))", 'Zq8Wv7Ux3k'],
            'coloured hash with a named argument' => ["'token' => hash(\e[32m'sha256'\e[39m, \$t, secret: Zq8Wv7Ux3k)", 'Zq8Wv7Ux3k'],
            'coloured hash with a json key' => ["'token' => hash(\e[32m'sha256'\e[39m, \$t, \"secret\": Zq8Wv7Ux3k)", 'Zq8Wv7Ux3k'],
            'hash with a php array entry' => ["'token' => hash('sha256', \$t, 'password' => hunter2xyz)", 'hunter2xyz'],
        ];
        $cases['bearer value under an escaped secret key'] = ['{'.$bs.'"password'.$bs.'":'.$bs.'"pass Bearer ab'.$bs.'"]cdefgh123'.$bs.'"}', 'cdefgh123'];

        return $cases;
    }

    #[DataProvider('statusPhraseSecondReviewLeaks')]
    public function testStatusPhraseSecondReviewLeaksStayHidden(string $input, string $secret): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertNotSame(self::REDACTION_FAILED, $output);
        $this->assertStringNotContainsString($secret, $output);
    }

    /**
     * A word before ':' that is neither a scheme nor a key word is read as master read it.
     */
    public function testOnlyASchemeOrKeyWordIsAnAuthorizationLabel(): void
    {
        $this->assertSame('Authorization: *** token expired', MessageHelper::sanitizeErrorMessage('Authorization: abc123def456: token expired'));
        $this->assertSame('Authorization: *** foo', MessageHelper::sanitizeErrorMessage('Authorization: Zq8Wv7Ux3kPq: foo'));
        $this->assertSame('Authorization: api_key: ***', MessageHelper::sanitizeErrorMessage('Authorization: api_key: Zq8Wv7Ux3kPq'));
    }

    /**
     * Third review of the #264–#266 fix: only a scheme, a bare key word or a known
     * compound key is an Authorization label, and only colour codes are passed over
     * before an Authorization value.
     *
     * @return array<string, array{string}>
     */
    public static function statusPhraseThirdReviewLeaks(): array
    {
        $bs = chr(92);

        return [
            'credential before a token suffix' => ['Authorization: Zq8Wv7Ux3k_token: abc'],
            'credential before a pwd suffix' => ['Authorization: Zq8Wv7Ux3k-pwd: abc'],
            'credential before a camelCase password' => ['Authorization: Zq8Wv7UxPassword: abc'],
            'credential glued to api_key' => ['Authorization: Zq8Wv7Ux3kapi_key: x'],
            'json credential before a token suffix' => ['{"Authorization":"Zq8Wv7Ux3k_token: abc"}'],
            'hyperlinked value' => ["Authorization: \e]8;;https://x\e".$bs.'Zq8Wv7Ux3k more'."\e]8;;\e".$bs],
            'titled value' => ["Authorization: \e]0;title\x07Zq8Wv7Ux3k more"],
        ];
    }

    /**
     * Fourth review: after colour codes, a first word with a ':' that is no label, or
     * another escape, is read as without the skip, so the keyed rule hides its value.
     *
     * @return array<string, array{string, string}>
     */
    public static function statusPhraseFourthReviewLeaks(): array
    {
        $bs = chr(92);

        return [
            'compound token key after a colour' => ["Authorization: \e[0m my_token: Zq8Wv7Ux3k", 'Zq8Wv7Ux3k'],
            'upper-case token key after a colour' => ["Authorization: \e[0m _TOKEN: Zq8Wv7Ux3k", 'Zq8Wv7Ux3k'],
            'compound password key after a colour' => ["Authorization: \e[0m user_password: Zq8Wv7Ux3k", 'Zq8Wv7Ux3k'],
            'dashed password key after a colour' => ["Authorization: \e[0m db-password: Zq8Wv7Ux3k more", 'Zq8Wv7Ux3k'],
            'dcs after a colour' => ["Authorization: \e[0m \eP1\$r\e".$bs.'Client-Secret: Zq8Wv7Ux3k', 'Zq8Wv7Ux3k'],
            'json value with a dcs' => ["{\"Authorization\":\"\e[0m bearer_token: Zq8Wv7Ux3kZq8Wv7Ux3kAPI-KEY: \eP1\$r\e".$bs, 'Zq8Wv7Ux3k'],
            'charset designation after a colour' => ["Authorization=\e[ q\e(Bbearer_token: s3cr3tP4ssXyz", 's3cr3tP4ss'],
            'dotted key after a colour' => ["Authorization: \e[0m db.password: abc123def456 tail", 'abc123def456'],
            'bracket before a key after a colour' => ["authorization: \e[0m )token:\tabc123def456", 'abc123def456'],
            'parenthesis before a key after a colour' => ["Authorization: \e[0m (token: abc123def456", 'abc123def456'],
            'square bracket before a key after a colour' => ["Authorization: \e[0m [token: abc123def456", 'abc123def456'],
            'brace before a key after a colour' => ["Authorization: \e[0m {token: abc123def456", 'abc123def456'],
            'charset designation after a status prefix' => ["Proxy-Authorization: Unauthenticated. \e[?25l  \e(Brefresh_token: abc123def456token_x: ", 'abc123def456'],
            'dotted key after a status phrase' => ["Authorization: Invalid token. \e[0m db.password: abc123def456", 'abc123def456'],
        ];
    }

    #[DataProvider('statusPhraseFourthReviewLeaks')]
    public function testStatusPhraseFourthReviewLeaksStayHidden(string $input, string $secret): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertNotSame(self::REDACTION_FAILED, $output);
        $this->assertStringNotContainsString($secret, $output);
    }

    /**
     * Fuzz rows of the fourth review: an Authorization value in none of the new shapes
     * is redacted exactly as the previous release did, and a call whose name only ends
     * in "hash" is no hash call.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function authorizationAsBeforeRows(): array
    {
        $bs = chr(92);

        return [
            'status word before a token and a reset' => ["Proxy-Authorization: Unauthenticated. hunter2xyz\e[K", 'hunter2xyz', 'Proxy-Authorization: Unauthenticated. ***'],
            'status word before a token glued to a key' => ['x Authorization: Unauthenticated. abc123def456token: ', 'abc123def456', 'x Authorization: Unauthenticated. *** '],
            'json status word before a credential glued to a key' => ['{"Authorization":"Unauthenticated. Zq8Wv7Ux3kclient_secret: ', 'Zq8Wv7Ux3k', ''],
            'status word before a status phrase' => ['authorization: Unauthenticated. Invalid token. hunter2xyz', 'hunter2xyz', 'authorization: Unauthenticated. Invalid ***'],
            'status word with a colon before a dcs' => ["Authorization=expired: hunter2xyz\eP1\$r\e".$bs, 'hunter2xyz', ''],
            'status word before a token and a comma' => ['Proxy-Authorization: Unauthenticated. s3cr3tP4ss,', 's3cr3tP4ss', ''],
            'colour before basic and a key' => ["x authorization: \e[0m Basic refresh_token: abc123def456", 'abc123def456', ''],
            // Same as the previous release, which shows the value: not one of the new shapes.
            'charset designation before a key after a status prefix' => ["Authorization: Unauthenticated. \e(Bmy_token: abc123def456", '', 'Authorization: Unauthenticated. *** abc123def456'],
            'call whose name ends in hash' => ["\e[31msecret: abc123def456abc123def456hash(\e[32m'sha256'\e[39m, => token: 'abc123def456", 'abc123def456', ''],
        ];
    }

    #[DataProvider('authorizationAsBeforeRows')]
    public function testAuthorizationOutsideTheNewShapesIsRedactedAsBefore(string $input, string $secret, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertNotSame(self::REDACTION_FAILED, $output);

        if ($secret !== '') {
            $this->assertStringNotContainsString($secret, $output);
        }

        if ($expected !== '') {
            $this->assertSame($expected, $output);
        }
    }

    #[DataProvider('statusPhraseThirdReviewLeaks')]
    public function testStatusPhraseThirdReviewLeaksStayHidden(string $input): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertNotSame(self::REDACTION_FAILED, $output);
        $this->assertStringNotContainsString('Zq8Wv7Ux3k', $output);
    }

    /**
     * A Bearer token whose string closes only at a later quote is taken as the previous
     * release took it; the text after its ']' or ',' shows there as it did.
     */
    public function testBearerTokenWithoutAClosingQuoteIsReadAsBefore(): void
    {
        $this->assertSame('"x Bearer ***,cdefgh123"', MessageHelper::sanitizeErrorMessage('"x Bearer ab",cdefgh123"'));
        $this->assertSame('{"a":"Bearer ***]hunter2xyz"}', MessageHelper::sanitizeErrorMessage('{"a":"Bearer x"}{"password":"]hunter2xyz"}'));
    }

    /**
     * A long run of quotes after a Bearer token is read in linear time, also without
     * PCRE JIT, and does not withhold the message.
     */
    public function testBearerTokenWithALongRunOfQuotesIsNotWithheld(): void
    {
        $this->assertSame('Bearer ***', MessageHelper::sanitizeErrorMessage('Bearer x'.str_repeat('"', 300000), 60));
        $this->assertSame('Bearer ***', MessageHelper::sanitizeErrorMessage('Bearer x'.str_repeat(chr(92).'"', 150000), 60));
    }

    // ---------------------------------------------------------------------
    // #307–#309: an outcome phrase after an unquoted key and ':', a key inside a
    // call's string argument, and a Bearer token in a single-quoted string
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function phraseCallAndBearerRows(): array
    {
        $bs = chr(92);

        return [
            '#307 wrong' => ['password: "Wrong password"', 'password: "Wrong password"'],
            '#307 invalid' => ['password: "Invalid password"', 'password: "Invalid password"'],
            '#307 single quotes' => ["password: 'Wrong password'", "password: 'Wrong password'"],
            '#307 four words' => ['token: "Invalid or expired token."', 'token: "Invalid or expired token."'],
            '#307 not found' => ['token: "Token not found"', 'token: "Token not found"'],
            '#307 json-escaped' => [
                '{"msg":"password: '.$bs.'"Wrong password'.$bs.'""}',
                '{"msg":"password: '.$bs.'"Wrong password'.$bs.'""}',
            ],
            '#307 floor api_key' => ['api_key: "Invalid API key"', 'api_key: "Invalid API key"'],
            '#307 floor auth_token' => ["auth_token: 'Token expired', x", "auth_token: 'Token expired', x"],
            '#307 phrase then a colon' => ['password: "Wrong password": login failed', 'password: "Wrong password": login failed'],
            '#307 phrase then an arrow' => ['password: "Wrong password" => 422', 'password: "Wrong password" => 422'],
            '#307 token phrase then a colon' => ['token: "Invalid token": user 5 not found', 'token: "Invalid token": user 5 not found'],
            '#307 json-escaped phrase then a colon' => [
                'password: '.$bs.'"Wrong password'.$bs.'": login failed',
                'password: '.$bs.'"Wrong password'.$bs.'": login failed',
            ],
            '#307 phrase under a quoted key then a colon' => ['"password":"Wrong password": login failed', '"password":"Wrong password": login failed'],
            '#307 phrase under a quoted key then an arrow' => ["'password' => 'Wrong password' => 422", "'password' => 'Wrong password' => 422"],
            '#307 sentence under a quoted key then a colon' => [
                '"password":"Your password has expired": login failed',
                '"password":"Your password has expired": login failed',
            ],
            '#307 phrase then another key' => ['password: "Wrong password", token: hunter2xyz', 'password: "Wrong password", token: ***'],
            '#308 key in a string argument' => ["'token' => foo('token: x', \$y) more", "'token' => foo('***', \$y) more"],
            '#308 double quotes' => ["'token' => foo(\"token: x\", \$y) more", "'token' => foo(\"***\", \$y) more"],
            '#308 every literal' => ["'token' => foo('token: hunter2', 'abc')", "'token' => foo('***', '***')"],
            '#308 hash call' => ["'token' => hash('sha256', 'token: x', \$y)", "'token' => hash('sha256', '***', \$y)"],
            '#308 literals and a property read' => [
                "'token' => foo('token: x', null, 123, [\$this->id, \$a?->b]) more",
                "'token' => foo('***', null, 123, [\$this->id, \$a?->b]) more",
            ],
            '#309 single quotes' => ["{'msg':'Bearer abc123def456'}", "{'msg':'Bearer ***'}"],
            '#309 spaced' => ["{'a': 1, 'msg': 'Bearer abc123def456', 'b': 2}", "{'a': 1, 'msg': 'Bearer ***', 'b': 2}"],
        ];
    }

    #[DataProvider('phraseCallAndBearerRows')]
    public function testKeepsColonPhrasesCallArgumentsAndSingleQuotes(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets in the positions the #307–#309 guards read: the output is the same as before them.
     *
     * @return array<string, array{string, string}>
     */
    public static function phraseCallAndBearerControls(): array
    {
        $bs = chr(92);

        return [
            // #307
            'colon secret of two words' => ['password: "hunter2 rocks"', 'password: "***"'],
            'colon phrase then a word' => ['password: "Wrong password hunter"', 'password: "***"'],
            'colon phrase with a word inside' => ['password: "Wrong hunter password"', 'password: "***"'],
            'colon phrase then a concatenated literal' => ['password: "Wrong password" . "abc123"', 'password: "***" . "***"'],
            'colon single status word' => ['token: "Expired"', 'token: "***"'],
            'colon single status word under password' => ['password: "Forbidden"', 'password: "***"'],
            'colon sentence' => ['password: "The password has expired."', 'password: "***"'],
            'colon sentence without a full stop' => ['password: "The password is wrong"', 'password: "***"'],
            'equals phrase' => ['password="Wrong password"', 'password="***"'],
            'floor secret' => ['api_key: "hunter2 rocks"', 'api_key: "***"'],
            'floor phrase with a word inside' => ['api_key: "Invalid hunter key"', 'api_key: "***"'],
            'floor sentence' => ['api_key: "The key has expired"', 'api_key: "***"'],
            'floor equals phrase' => ['api_key="Invalid API key"', 'api_key="***"'],
            'colour before an api_key phrase' => ["api_key: \e[31m\"Invalid API key\"\e[0m", 'api_key: "***"'],
            'colour inside an api_key phrase' => ["api_key: \"Invalid \e[31mAPI\e[0m key\"", 'api_key: "***"'],
            'colour before a password phrase' => ["password: \e[31m\"Wrong password\"\e[0m", 'password: "***"'],
            'colour inside a password phrase' => ["password: \"Wrong \e[31mpassword\e[0m\"", 'password: "***"'],
            'string sequence with a key in a phrase under a quoted key' => ["\"password\":\"Wrong\e]8;;token: hunter2xyz/\x07 password\"", '"password":"***"'],
            // #308
            'quoted key in an array argument' => ["'token' => foo('a', ['password' => hunter2], \$y)", "'token' => foo(***)"],
            'quoted key with a colon' => ["'token' => foo('a', {\"password\": hunter2}, \$y)", "'token' => foo(***)"],
            'bracketed key' => ["'token' => foo('a', \$a['password'] = hunter2)", "'token' => foo(***)"],
            'bracketed key as the first argument' => ["'token' => foo('password'] = hunter2, \$y)", "'token' => foo(***)"],
            'quoted key as the first argument' => ["'token' => foo('password' => hunter2, \$y)", "'token' => foo(***)"],
            'named argument' => ["'token' => foo('a', secret: hunter2)", "'token' => foo(***)"],
            'named argument after a key in a string' => ["'token' => foo('token: x', secret: hunter2)", "'token' => foo(***)"],
            'key in an unterminated string' => ["'token' => foo('a', 'token: hunter2", "'token' => foo(***"],
            'key in a string in an unterminated one' => ["'token' => foo('a', \"it 'token: x', hunter2", "'token' => foo(***"],
            'apostrophe before a key' => ["'token' => foo('a', it's token: x, 'hunter2')", "'token' => foo(***)"],
            'escaped quotes around a key' => [
                "'token' => foo('a', ".$bs.'"a'.$bs.'", secret: x, "hunter2")',
                "'token' => foo(***)",
            ],
            'key in a concatenated string' => ["'token' => foo('token: ' . hunter2)", "'token' => foo(***)"],
            'four-digit number after a key in a string' => ["'token' => verify('token: ', 4821)", "'token' => verify(***)"],
            'numbers without a comma' => ["'token' => foo('token: x' 123 678)", "'token' => foo(***)"],
            'strings without a comma' => ["'token' => foo('token: x' 'b')", "'token' => foo(***)"],
            'bare argument after a key in a string' => ["'token' => foo('token: x', hunter2)", "'token' => foo(***)"],
            'long number after a key in a string' => ["'token' => foo('token: x', 123456)", "'token' => foo(***)"],
            'misplaced quotes around a key' => ["'token' => foo('a', it 's token: x, ', hunter2')", "'token' => foo(***)"],
            'named argument in a hash call' => ["'token' => hash('sha256', secret: hunter2)", "'token' => hash('sha256', ***)"],
            // #309
            'single-quoted bearer under a secret key' => ["{'password':'Bearer ab'cd'}", "{'password':'***"],
            'single-quoted bearer nested under a secret key' => ["{'password':{'v':'Bearer ab']cd'}}", "{'password':{'v':'***'}}"],
            'single-quoted bearer with a quote inside' => ["{'msg':'Bearer ab'cdefgh'}", "{'msg':'Bearer ***"],
            // #334: the closing quote stays, also with mixed quotes and with no key
            'mixed quotes around a bearer' => ["{\"msg\":'Bearer abc123def456'}", "{\"msg\":'Bearer ***'}"],
            'single-quoted bearer without a key' => ["'Bearer abc123def456', 'x'", "'Bearer ***', 'x'"],
        ];
    }

    #[DataProvider('phraseCallAndBearerControls')]
    public function testStillRedactsPhraseCallAndBearerControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * A quote inside an escape sequence of a Bearer token does not close the string
     * around it, so what follows it in the sequence is not shown.
     */
    public function testQuoteInAnEscapeSequenceOfABearerTokenDoesNotCloseTheString(): void
    {
        $st = "\e".chr(92);

        $this->assertSame("{'msg':'Bearer ***", MessageHelper::sanitizeErrorMessage("{'msg':'Bearer abc\e]8;;https://x/';hunter2xyz/{$st}def'}"));
        $this->assertSame("{'msg':'Bearer ***", MessageHelper::sanitizeErrorMessage("{'msg':'Bearer abc\e[1',mhunter2xyz'}"));
    }

    /** A colour code cut off before the closing quote runs on into the next key, which still counts as one. */
    public function testACutOffColourCodeAfterABearerTokenDoesNotHideTheNextKey(): void
    {
        foreach (["\e[", "\e[1", "\e[31"] as $cut) {
            $this->assertSame('{"msg":"Bearer ***", "password": "***"}', MessageHelper::sanitizeErrorMessage("{\"msg\":\"Bearer abc123def456{$cut}\", \"password\": \"hunter2xyz\"}"));
            $this->assertSame('{"msg":"Bearer ***","password":"***"}', MessageHelper::sanitizeErrorMessage("{\"msg\":\"Bearer abc123def456{$cut}\",\"password\":\"correct horse battery\"}"));
        }
    }

    public function testAnEscapeBeforeAKeptMessagesClosingQuoteDoesNotHideALaterKey(): void
    {
        // Without the stray ST the quote closes the message; with it, backslash + quote reads as an escaped one.
        foreach (['"password":"Wrong password', 'password: "These credentials do not match our records.'] as $start) {
            $this->assertStringNotContainsString(
                'hunter2xyz',
                MessageHelper::sanitizeErrorMessage($start."\e".chr(92)."\", \e[1;token: hunter2xyz, \"a\"", 1000)
            );
        }
    }

    // ---------------------------------------------------------------------
    // #320, #321: a full stop after a kept message's closing quote, and a Bearer
    // token in a string under '=>' or an unquoted key
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function fullStopAndBearerPairRows(): array
    {
        $bs = chr(92);
        $kept = [
            '#320 colon form' => 'password: "Wrong password".',
            '#320 quoted key' => '{"password":"Wrong password".',
            '#320 single quotes' => "password: 'Wrong password'.",
            '#320 sentence' => '{"token":"The token has expired.".',
            '#320 stock message' => 'password: "These credentials do not match our records.".',
            '#320 stock message under a quoted key' => "['password' => 'These credentials do not match our records.'.]",
            '#320 floor api_key' => 'api_key: "Invalid API key".',
            '#320 floor auth_token' => "auth_token: 'Token expired'. Retry",
            '#320 then a word' => 'password: "Wrong password". Try again',
            '#320 then a bracket' => '(password: "Wrong password".) Try again',
            '#320 then a brace' => '{"password":"Wrong password".}',
            '#320 json-escaped' => 'password: '.$bs.'"Wrong password'.$bs.'". Try again',
            '#320 json-escaped at the end of the string' => '{"msg":"password: '.$bs.'"Wrong password'.$bs.'"."}',
            '#320 json-escaped before another entry' => '{"msg":"password: '.$bs.'"Wrong password'.$bs.'".","code":422}',
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept) + [
            '#320 then a line break' => ["password: \"Wrong password\".\nTry again", 'password: "Wrong password". Try again'],
            '#320 then a reset' => ["{\"password\":\"Wrong password\".\e[0m", '{"password":"Wrong password".'],
            '#320 then another key' => ['password: "Wrong password". token: hunter2xyz', 'password: "Wrong password". token: ***'],
            '#321 arrow' => ["['msg'=>'Bearer abc123def']", "['msg'=>'Bearer ***']"],
            '#321 arrow, double quotes' => ['{"msg"=>"Bearer abc123"}', '{"msg"=>"Bearer ***"}'],
            '#321 arrow, spaced' => ["['a' => 1, 'msg' => 'Bearer abc123def', 'b' => 2]", "['a' => 1, 'msg' => 'Bearer ***', 'b' => 2]"],
            '#321 arrow, mixed quotes' => ["['msg' => \"Bearer abc123def\"]", "['msg' => \"Bearer ***\"]"],
            '#321 arrow in a call' => ["array('msg' => 'Bearer abc123def')", "array('msg' => 'Bearer ***')"],
            '#321 arrow, json-escaped' => [
                '['.$bs.'"msg'.$bs.'" => '.$bs.'"Bearer abc123def'.$bs.'"]',
                '['.$bs.'"msg'.$bs.'" => '.$bs.'"Bearer ***'.$bs.'"]',
            ],
            '#321 unquoted key' => ["{msg:'Bearer abc123'}", "{msg:'Bearer ***'}"],
            '#321 unquoted key, double quotes' => ['{a: 1, msg: "Bearer abc123", b: 2}', '{a: 1, msg: "Bearer ***", b: 2}'],
            '#321 unquoted key with an arrow' => ["[msg => 'Bearer abc123']", "[msg => 'Bearer ***']"],
            '#321 unquoted key at the start' => ["msg: 'Bearer abc123' sent", "msg: 'Bearer ***' sent"],
            '#321 unquoted key at offset 128' => [str_repeat('m', 126).":'Bearer abc123'", str_repeat('m', 126).":'Bearer ***'"],
        ];
    }

    #[DataProvider('fullStopAndBearerPairRows')]
    public function testKeepsAFullStopAfterAMessageAndTheQuoteOfABearerPair(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets in the positions the #320 and #321 guards read: the output is the same as before them.
     *
     * @return array<string, array{string, string}>
     */
    public static function fullStopAndBearerPairControls(): array
    {
        $bs = chr(92);

        return [
            // #320
            'second literal' => ['password: "Wrong password" . "abc123"', 'password: "***" . "***"'],
            'second literal, no blanks' => ['password: "Wrong password"."abc123"', 'password: "***"."***"'],
            'second literal, single quotes' => ["'password' => 'Wrong password'.'abc123'", "'password' => '***'.'***'"],
            'second literal after a blank' => ['password: "Wrong password". "abc123"', 'password: "***". "***"'],
            'second literal after a sentence' => ['{"token":"The token has expired.". "abc123"', '{"token":"***". "***"'],
            'second literal after a stock message' => ['password: "These credentials do not match our records."."abc123"', 'password: "***"."***"'],
            'second literal after a floor phrase' => ['api_key: "Invalid API key". "abc123"', 'api_key: "***". "***"'],
            'second literal on the next line' => ["password: \"Wrong password\".\n  'abc123'", "password: \"***\".   'abc123'"],
            'second literal, json-escaped' => [
                'password: '.$bs.'"Wrong password'.$bs.'".'.$bs.'"abc123'.$bs.'"',
                'password: '.$bs.'"***'.$bs.'".'.$bs.'"abc123'.$bs.'"',
            ],
            'second literal, json-escaped after a blank' => [
                'password: '.$bs.'"Wrong password'.$bs.'". '.$bs.'"abc123'.$bs.'"',
                'password: '.$bs.'"***'.$bs.'". '.$bs.'"abc123'.$bs.'"',
            ],
            'plain literal after a json-escaped one' => ['password: '.$bs.'"Wrong password'.$bs.'"."abc123"', 'password: '.$bs.'"***'.$bs.'"."abc123"'],
            'colour before the second literal' => ["\"password\":\"Wrong password\".\e[0m\"abc123\"", '"password":"***". "abc123"'],
            'colour and blanks before the second literal' => ["password: \"Wrong password\". \e[31m 'abc123'", "password: \"***\".  '***'"],
            'colour before the full stop' => ["\"password\":\"Wrong password\"\e[0m.\"abc123\"", '"password":"***"."***"'],
            'variable' => ['password: "Wrong password" . $x', 'password: "***" . $x'],
            'variable after a full stop' => ['password: "Wrong password". $x', 'password: "***". $x'],
            'bracketed expression' => ['password: "Wrong password". ($x)', 'password: "***". ($x)'],
            'word joined to the full stop' => ['password: "Wrong password".hunter2', 'password: "***".hunter2'],
            'blank before the full stop' => ['password: "Wrong password" .', 'password: "***" .'],
            'secret before a full stop' => ['password: "hunter2 rocks".', 'password: "***".'],
            'floor secret before a full stop' => ['api_key: "Invalid hunter key".', 'api_key: "***".'],
            'json-escaped phrase, brace and a word' => ["'token'=>".$bs."'Expired".$bs."'.}hunter2xyz", "'token'=>***"],
            'json-escaped phrase under a json-escaped key, brace and a word' => [
                $bs."'token".$bs."' => ".$bs."'Expired".$bs."'.}hunter2xyz",
                $bs."'token".$bs."' => ***",
            ],
            'json-escaped phrase, two braces and a word' => ["'token'=>".$bs."'Expired".$bs."'.}}hunter2xyz", "'token'=>***"],
            'brace and a word after a phrase' => ['password: "Wrong password".}hunter2', 'password: "***".}hunter2'],
            // #321
            'bearer nested under a coloured secret key' => [
                "\e[32mpassword\e[39m: { v: 'Bearer abc123', pin: 48151623 }",
                "password: { v: '***",
            ],
            'bearer in a list under a coloured secret key' => ["\e[32mpassword\e[39m: [v: 'Bearer abc123', hunter2xyz]", "password: [v: '***"],
            'bearer nested under a coloured secret key, then a word' => ["\e[33mpassword\e[0m: {v:'Bearer abc123'} hunter2xyz", "password: {v:'***"],
            'arrow bearer nested under a coloured secret key' => ["\e[33mpassword\e[0m: ['v'=>'Bearer abc123', hunter2xyz]", "password: ['v'=>'Bearer ***, hunter2xyz]"],
            'escaped quote inside a bearer under an unquoted key' => ['msg: "Bearer abc'.$bs.'" more hunter"', 'msg: "Bearer *** more hunter"'],
            'escaped quote inside an arrow bearer' => ["['msg' => 'Bearer abc".$bs."' more hunter']", "['msg' => 'Bearer *** more hunter']"],
            'bearer under a secret key and an arrow' => ["['password'=>'Bearer ab'cd']", "['password'=>'***"],
            'bearer nested under a secret key and an arrow' => ["['password'=>['v'=>'Bearer abc123']]", "['password'=>['v'=>'Bearer ***]]"],
            'bearer after an earlier secret key' => ["{token: x, msg: 'Bearer abc123'}", "{token: ***, msg: 'Bearer ***"],
            'quote inside an arrow bearer' => ["['msg'=>'Bearer ab'cdefgh']", "['msg'=>'Bearer ***]"],
            'double quote inside an arrow bearer' => ['{"msg"=>"Bearer ab"cdefgh"}', '{"msg"=>"Bearer ***'],
            'quote inside a bearer under an unquoted key' => ['{msg:"Bearer ab"cdefgh"}', '{msg:"Bearer ***'],
            'bearer under a key after a slash' => ["x/msg:'Bearer abc123'", "x/msg:'Bearer ***"],
            'bearer under a key longer than the window' => ['x/'.str_repeat('m', 200).":'Bearer abc123'", 'x/'.str_repeat('m', 200).":'Bearer ***"],
            // #334: the closing quote stays after '=' and with mixed quotes
            'bearer after an equals sign' => ["msg='Bearer abc123'", "msg='Bearer ***'"],
            'bearer in a double-quoted string under a quoted key' => ["{'msg':\"Bearer abc123\"}", "{'msg':\"Bearer ***\"}"],
        ];
    }

    #[DataProvider('fullStopAndBearerPairControls')]
    public function testStillRedactsFullStopAndBearerPairControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * A double quote inside an escape sequence does not close the string either, under
     * '=>' or an unquoted key, so what follows it in the sequence is not shown.
     */
    public function testDoubleQuoteInAnEscapeSequenceOfABearerPairDoesNotCloseTheString(): void
    {
        $st = "\e".chr(92);

        foreach (['{"msg"=>"', '{msg:"', "{'msg' => \"", '{msg => "'] as $start) {
            $this->assertSame($start.'Bearer ***', MessageHelper::sanitizeErrorMessage("{$start}Bearer abc\e]8;;https://x/\";hunter2xyz/{$st}def\"}"));
            $this->assertSame($start.'Bearer ***', MessageHelper::sanitizeErrorMessage("{$start}Bearer abc\e[1\",mhunter2xyz\"}"));
        }
    }

    // ---------------------------------------------------------------------
    // #338, #339: Laravel's current_password rule with a stock guard, and a
    // quoted Composer package name as a key
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function guardRuleAndPackageNameRows(): array
    {
        $bs = chr(92);
        $kept = [
            '#338 quoted rule in prose' => "Route uses 'current_password:web' rule",
            '#338 api guard at the end' => "validation rule 'current_password:api'",
            '#338 rule list' => 'required|current_password:web',
            '#338 sanctum guard before another rule' => 'required|current_password:sanctum|min:8',
            '#338 bare rule' => 'current_password:web',
            '#338 rule before a comma' => 'rules: current_password:web, then',
            '#338 rule in brackets' => '[current_password:api]',
            '#338 rule in parentheses' => '(current_password:sanctum)',
            '#338 rule in a json-escaped string' => '{"msg":"rule '.$bs.'"current_password:web'.$bs.'" failed"}',
            '#338 rule list under a secret key' => "'password' => 'required|current_password:web'",
            '#338 guard rule under a secret key' => "'password' => 'current_password:api|min:8'",
            '#338 rule list under a quoted key' => '{"password":"required|current_password:sanctum"}',
            '#338 floor keeps a short guard elsewhere' => 'Use current_password:web on the web guard',
            '#339 package abandoned' => 'Package "vendor/jwt-auth": abandoned',
            '#339 token package' => 'Package "vendor/jwt-token": abandoned',
            '#339 password package' => 'Package "vendor/oauth2-password": abandoned',
            '#339 require map' => '"vendor/jwt-auth": "^2.0"',
            '#339 php array' => "'vendor/jwt-auth' => '^2.0'",
            '#339 json' => '{"tymon/jwt-auth":"2.1.1"}',
            '#339 json-escaped' => '{'.$bs.'"tymon/jwt-auth'.$bs.'":'.$bs.'"2.1.1'.$bs.'"}',
            '#339 double dash and dotted vendor' => '{"my.vendor/jwt--auth": "^1.0", "acme/jwt_auth": "^3.0"}',
            '#339 abandoned before a full stop' => 'Package "vendor/jwt-auth": abandoned.',
            '#339 constraint shapes' => '{"a/jwt-auth": ">=1.0 <2.0", "b/jwt-auth": "~1.2 || ^2.0", "c/jwt-auth": "1.x-dev", "d/jwt-auth": "dev-main",'
                .' "e/jwt-auth": "^1.0@beta", "f/jwt-auth": "v2.1.0-RC1", "g/jwt-auth": "1.0 - 2.0", "h/jwt-auth": "*", "i/jwt-auth": ">= 1.2, != 1.5 | 2.*"}',
            'R2 print_r' => '[tymon/jwt-auth] => 2.1.1',
            'R2 var_dump' => '["tymon/jwt-auth"]=> string(5) "2.1.1"',
            'R2 backticks' => '`vendor/jwt-auth`: abandoned',
            'R2 bracketed single quotes' => "['tymon/jwt-auth'] => '^2.0'",
            'F2 guard rule before another rule' => 'required|current_password:web|string',
            // Review round 2, F-D
            'F-D full stop after the guard' => 'current_password:web.',
            'F-D full stop ending a sentence' => 'The rule is current_password:web.',
            'F-D full stop after a rule tail' => 'Use required|current_password:api|string. Then',
            'F-D quoted abandoned' => '"vendor/jwt-auth": "abandoned"',
            'F-D single-quoted abandoned' => "'vendor/jwt-auth' => 'abandoned'",
            'F-D numbered pre-release' => '{"a/jwt-auth": "1.0.0-beta.1", "b/jwt-auth": "2.0.0-RC.1"}',
            'F-A guard rules under a secret key' => "'password' => 'current_password:web|current_password:api|required'",
            // Review round 4: more Composer version forms
            'R4 patch suffix p' => '"tymon/jwt-auth": "1.0.0-p1"',
            'R4 patch suffix' => '"tymon/jwt-auth": "1.0.0-patch1"',
            'R4 patch suffix pl' => '"tymon/jwt-auth": "1.0.0-pl2"',
            'R4 alpha suffix a' => '"tymon/jwt-auth": "1.0.0-a1"',
            'R4 beta suffix b' => '"tymon/jwt-auth": "1.0.0-b2"',
            'R4 build metadata' => '"tymon/jwt-auth": "1.0.0+build"',
            'R4 stability flag alone' => '"tymon/jwt-auth": "@dev"',
            'R4 RC flag alone' => '"tymon/jwt-auth": "@RC"',
            'R4 self.version' => '"tymon/jwt-auth": "self.version"',
            'R4 four-digit first part' => '"tymon/jwt-auth": "2024.1.3"',
            'R4 single digits joined by pipes' => '"vendor/x-auth": "1|2|3|4"',
            // Review round 5: build metadata
            'R5 build metadata with a digit run and letters' => '"tymon/jwt-auth": "1.0.0-beta1+exp.sha.5114f85"',
            'R5 short numeric build metadata' => '"tymon/jwt-auth": "1.0.0+123"',
            'R5 short numeric build metadata before a full stop' => 'Package "acme/access-token": 1.0.0+123. Next',
            'R5 build metadata before a full stop' => 'Package "acme/access-token": 1.0.0+build. Next',
            'R5 print_r build metadata' => '[tymon/jwt-auth] => 1.0.0+exp.sha.5114f85',
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept) + [
            '#338 rule before a secret' => ['current_password:web token=hunter2xyz', 'current_password:web token=***'],
            '#338 floor value of 3 bytes is not scrubbed' => ['password=web current_password:web', 'password=*** current_password:web'],
            '#339 package before a secret' => ['"vendor/jwt-auth": "^2.0", "password": "hunter2xyz"', '"vendor/jwt-auth": "^2.0", "password": "***"'],
            'R2 var_dump on the next line' => ["[\"tymon/jwt-auth\"]=>\n  string(5) \"2.1.1\"", '["tymon/jwt-auth"]=>   string(5) "2.1.1"'],
        ];
    }

    #[DataProvider('guardRuleAndPackageNameRows')]
    public function testKeepsAStockGuardRuleAndAPackageNameKey(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets in the positions the #338 and #339 guards read: the output is the same as before them.
     *
     * @return array<string, array{string, string}>
     */
    public static function guardRuleAndPackageNameControls(): array
    {
        $bs = chr(92);

        return [
            // Review round 1, F1: a package-shaped key is kept only before a Composer value
            'F1 json path key' => ['{"db/password": "hunter2xyz"}', '{"db/password": "***"}'],
            'F1 php array path key' => ["'db/password' => 'hunter2xyz'", "'db/password' => '***'"],
            'F1 vault token' => ['{"secret/token":"s.Zq8Wv7Ux3kPq9Lm4"}', '{"secret/token":"***"}'],
            'F1 aws secret' => ['"aws/secret_access_key": "wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY"', '"aws/secret_access_key": "***"'],
            'F1 client secret' => ['{"app/client_secret":"abcdef123456XYZ"}', '{"app/client_secret":"***"}'],
            'F1 json-escaped' => ['{'.$bs.'"db/password'.$bs.'":'.$bs.'"hunter2xyz'.$bs.'"}', '{'.$bs.'"db/password'.$bs.'":'.$bs.'"***'.$bs.'"}'],
            'F1 coloured key' => ["\e[32m\"db/password\"\e[0m: \"hunter2xyz\"", '"db/password": "***"'],
            'F1 double equals' => ['"db/password" == hunter2xyz', '"db/password" == ***'],
            'F1 quote of an earlier string' => ['"x"vendor/password": "hunter2xyz"', '"x"vendor/password": "***"'],
            'F1 package-named secret' => ['"vendor/jwt-auth": "hunter2xyz"', '"vendor/jwt-auth": "***"'],
            'F1 package-named bare secret' => ['"vendor/jwt-auth": hunter2xyz', '"vendor/jwt-auth": ***'],
            'F1 other branch' => ['"vendor/jwt-auth": "dev-feature-x"', '"vendor/jwt-auth": "***"'],
            'F1 commit reference' => ['"vendor/jwt-auth": "dev-main#abc123"', '"vendor/jwt-auth": "***"'],
            'F1 version glued to a word' => ['"vendor/jwt-auth": "1.0abc"', '"vendor/jwt-auth": "***"'],
            'F1 word after the closing quote' => ['"vendor/jwt-auth": "^2.0"hunter2xyz', '"vendor/jwt-auth": "***"hunter2xyz'],
            'F1 bare version glued to a word' => ['"vendor/jwt-auth": 2.0hunter', '"vendor/jwt-auth": ***'],
            'F1 abandoned glued to a word' => ['"vendor/jwt-auth": abandonedhunter', '"vendor/jwt-auth": ***'],
            // Review round 1, F2: the rest of a guard rule must be rules
            'F2 guard then pipe' => ['current_password:web|hunter2xyz', 'current_password:***'],
            'F2 guard then quote' => ['current_password:web"hunter2xyz"', 'current_password:***'],
            'F2 guard then single quote' => ["current_password:web'hunter2xyz", 'current_password:***'],
            'F2 guard then a short word' => ["current_password:web'x", 'current_password:***'],
            'F2 quoted guard then pipe' => ['"current_password:api|hunter2xyz"', '"current_password:***"'],
            'F2 rule glued to a word' => ['current_password:web|stringhunter', 'current_password:***'],
            // Review round 1, R2: print_r, var_dump and backtick keys hold the same value rule
            'R2 print_r secret' => ['[tymon/jwt-auth] => hunter2xyz', '[tymon/jwt-auth] => ***'],
            'R2 var_dump secret' => ['["tymon/jwt-auth"]=> string(10) "hunter2xyz"', '["tymon/jwt-auth"]=> string(10) "***"'],
            'R2 backtick secret' => ['`vendor/jwt-auth`: hunter2xyz', '`vendor/jwt-auth`: ***'],
            'R2 mismatched bracket quote' => ['[tymon/jwt-auth"] => 2.1.1', '[tymon/jwt-auth"] => ***'],
            'R2 mismatched backtick' => ['"tymon/jwt-auth`: 2.1.1', '"tymon/jwt-auth`: ***'],
            // #338
            'secret after current_password' => ['current_password:hunter2xyz', 'current_password:***'],
            'space after the colon' => ['current_password: hunter2xyz', 'current_password: ***'],
            'guard after a space' => ['current_password: web', 'current_password: ***'],
            'guard after an equals sign' => ['current_password=web', 'current_password=***'],
            'quoted current_password key' => ["'current_password' => 'hunter2xyz'", "'current_password' => '***'"],
            'custom guard' => ['current_password:admin', 'current_password:***'],
            'guard glued to a secret' => ['current_password:webhunter2', 'current_password:***'],
            'guard with a digit' => ['current_password:web2', 'current_password:***'],
            'guard as a prefix' => ['current_password:webhook123', 'current_password:***'],
            'guard before a dash' => ['current_password:web-x', 'current_password:***'],
            'capitalised guard' => ['current_password:Web', 'current_password:***'],
            'password key' => ['password:web', 'password:***'],
            'upper-case key' => ['CURRENT_PASSWORD:web', 'CURRENT_PASSWORD:***'],
            'prefixed key' => ['db.current_password:web', 'db.current_password:***'],
            'custom guard in a rule list' => ["'password' => 'required|current_password:admin'", "'password' => '***'"],
            'longer guard in a rule list' => ["'password' => 'required|current_password:webx'", "'password' => '***'"],
            'upper-case guard rule in a rule list' => ["'password' => 'CURRENT_PASSWORD:web'", "'password' => '***'"],
            'floor value after the guard rule' => ['current_password=sanctum; current_password:sanctum', 'current_password=***; current_password:***'],
            // #339
            'quoted key without a vendor' => ['"jwt-auth": hunter2xyz', '"jwt-auth": ***'],
            'quoted auth key' => ['"auth": hunter2xyz', '"auth": ***'],
            'quoted snake-case key' => ['"jwt_auth": hunter2xyz', '"jwt_auth": ***'],
            'quoted basic-auth key' => ['"basic-auth": dXNlcjpwYXNz', '"basic-auth": ***'],
            'two slashes' => ['"secret/data/token": hunter2xyz', '"secret/data/token": ***'],
            'slash before the vendor' => ['"a/vendor/jwt-auth": hunter2xyz', '"a/vendor/jwt-auth": ***'],
            'upper-case vendor and name' => ['"Vendor/Token": hunter2xyz', '"Vendor/Token": ***'],
            'upper-case name' => ['"vendor/Jwt-auth": hunter2xyz', '"vendor/Jwt-auth": ***'],
            'three dashes' => ['"vendor/jwt---auth": hunter2xyz', '"vendor/jwt---auth": ***'],
            'vendor starting with a dash' => ['"-vendor/jwt-auth": hunter2xyz', '"-vendor/jwt-auth": ***'],
            'mismatched quotes' => ['"vendor/jwt-auth\': hunter2xyz', '"vendor/jwt-auth\': ***'],
            'unquoted package name' => ['vendor/jwt-auth=hunter2xyz', 'vendor/jwt-auth=***'],
            'unquoted secret path' => ['/run/secrets/db_password=hunter2xyz', '/run/secrets/db_password=***'],
            // Review round 2, F-B: digits alone, and a secret word as the package name
            'F-B digits under a path key' => ['"db/password": "48151623"', '"db/password": "***"'],
            'F-B print_r digits under a path key' => ['[db/password] => 123456', '[db/password] => ***'],
            'F-B long bare integer' => ['"vendor/x-auth": 48151623', '"vendor/x-auth": ***'],
            'F-B two four-digit integers' => ['"vendor/db-password": "1234 5678"', '"vendor/db-password": "***"'],
            'F-B digit list under a path key' => ['"db/password": "1|2|3|4"', '"db/password": "***"'],
            'F-B v and four digits' => ['"vendor/x-auth": "v1234"', '"vendor/x-auth": "***"'],
            'F-B var_dump digits' => ['["x/token"]=> string(8) "99887766"', '["x/token"]=> string(8) "***"'],
            'F-B secret word as the name' => ['"acme/token": "^2.0"', '"acme/token": "***"'],
            // Review round 2, F-C: a bare value ends only where a plain value does
            'F-C brace glued to a word' => ['"vendor/x-auth": 1234}hunter2zz', '"vendor/x-auth": ***'],
            'F-C brace after a version' => ['"vendor/x-auth": 1.0}hunter2zz', '"vendor/x-auth": ***'],
            'F-C two braces' => ['"vendor/jwt-auth": 1.0}}hunter2zz', '"vendor/jwt-auth": ***'],
            'F-C full stop and dash under a path key' => ['[db/password] => 1.0.-hunter2zz', '[db/password] => ***'],
            'F-C full stop and dash' => ['[vendor/jwt-auth] => 1.0.-hunter2zz', '[vendor/jwt-auth] => ***'],
            // Review round 2, F-D controls
            'F-D full stop then a letter' => ['current_password:web.x', 'current_password:***'],
            'F-D full stop then a word' => ['current_password:web.hunter', 'current_password:***'],
            // Review round 4: digit-shaped values that are no Composer version
            'R4 four digits on both sides of a dot' => ['"vendor/db-password": "4815.1623"', '"vendor/db-password": "***"'],
            'R4 long first part' => ['{"x/api_key":"48151623.42"}', '{"x/api_key":"***"}'],
            'R4 five-digit first part' => ['"vendor/x-auth": "12345.1"', '"vendor/x-auth": "***"'],
            'R4 four-digit later part' => ['"vendor/x-auth": "1.0.1234"', '"vendor/x-auth": "***"'],
            'R4 long stability number' => ['"app/api-key": "1.0-beta48151623"', '"app/api-key": "***"'],
            'R4 long dotted stability number' => ['[x/db-password] => 1.0-dev.48151623', '[x/db-password] => ***'],
            'R4 numbers side by side' => ['"vendor/db-password": "481 516 234 2"', '"vendor/db-password": "***"'],
            'R4 two short numbers side by side' => ['"vendor/x-auth": "12 34"', '"vendor/x-auth": "***"'],
            'R4 bare number after a version' => ['"vendor/x-auth": "1.0 2"', '"vendor/x-auth": "***"'],
            'R4 hyphen range of bare numbers' => ['"vendor/x-auth": "1 - 2"', '"vendor/x-auth": "***"'],
            'R4 build metadata alone' => ['"vendor/x-auth": "+hunter2xyz"', '"vendor/x-auth": "***"'],
            'R4 build metadata then a slash' => ['"vendor/x-auth": "1.0.0+hunter2xyz/x"', '"vendor/x-auth": "***"'],
            'R4 digit-only build metadata' => ['"vendor/x-auth": "1.0.0+12345"', '"vendor/x-auth": "***"'],
            'R4 self.version glued to a word' => ['"vendor/x-auth": "self.versionx"', '"vendor/x-auth": "***"'],
            'R4 flag that is no stability' => ['"vendor/x-auth": "@hunter"', '"vendor/x-auth": "***"'],
        ] + self::fullStopPunctuationControls() + self::buildMetadataControls();
    }

    /**
     * F-C: a full stop after a bare kept value, then punctuation and a secret.
     *
     * @return array<string, array{string, string}>
     */
    private static function fullStopPunctuationControls(): array
    {
        $rows = [];

        foreach (['!', '+', '/', '@', '#', '%', "'", '"', ':', '=', '*'] as $mark) {
            foreach (['abandoned', '1.0'] as $value) {
                $rows["F-C {$value} then '.{$mark}'"] = ["\"vendor/jwt-auth\": {$value}.{$mark}hunter2zz", '"vendor/jwt-auth": ***'];
            }
        }

        return $rows;
    }

    /**
     * Review round 5: build metadata that is digits alone (4 or more in a run), starts with
     * a '.' or '-', or would take a sentence's full stop, in a bare, a quoted and a
     * print_r value: hidden as before.
     *
     * @return array<string, array{string, string}>
     */
    private static function buildMetadataControls(): array
    {
        $rows = [];

        foreach (['1+48151623.', '1+.48151623', '1+-48151623', '1.0.0+20240101.', '1+481516234242424242.', '^2.0+4815162342.', '1+4815-1623-4242', '1.0+4815.1623', '1+48151623'] as $value) {
            $rows["R5 bare {$value}"] = ["Package \"acme/access-token\": {$value} Next", 'Package "acme/access-token": *** Next'];
            $rows["R5 quoted {$value}"] = ["{\"tymon/jwt-auth\": \"{$value}\"}", '{"tymon/jwt-auth": "***"}'];
            $rows["R5 print_r {$value}"] = ["[tymon/jwt-auth] => {$value}", '[tymon/jwt-auth] => ***'];
        }

        return $rows;
    }

    #[DataProvider('guardRuleAndPackageNameControls')]
    public function testStillRedactsGuardRuleAndPackageNameControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * A chain of guard rules: each current_password: in it is a key candidate of its own.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function guardRuleChains(): array
    {
        return [
            'bare chain' => ['', 'required', true],
            'quoted chain' => ["'", "required' rule", true],
            'chain under a secret key' => ["'password' => '", "required'", true],
            'chain before a secret' => ['', 'hunter2zz', false],
            'chain before a quote and a word' => ['', "'hunter2zz", false],
            'chain before a full stop and a word' => ['', '.hunter2zz', false],
        ];
    }

    /**
     * Review round 2, F-A: a long chain of guard rules is read once, not again from
     * each current_password: in it.
     */
    #[DataProvider('guardRuleChains')]
    public function testGuardRuleChainScalesLinearly(string $before, string $after, bool $kept): void
    {
        $build = static fn (int $bytes): string => $before.str_repeat('current_password:web|', intdiv($bytes, 21)).$after;

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);

        if ($kept) {
            $this->assertSame($build(524288), $largeResult);
        } else {
            $this->assertStringNotContainsString('hunter2zz', $largeResult);
        }

        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    // ---------------------------------------------------------------------
    // #333, #334, #346: where a value ends: a full stop after a kept message, the
    // closing quote after a Bearer token, and after a key inside a quoted string
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function valueEndRows(): array
    {
        $bs = chr(92);
        $esc = chr(27);
        $kept = [
            '#333 inside a plain quoted string' => "['msg' => 'password: \"Wrong password\".']",
            '#333 inside a double-quoted string' => "[\"msg\" => \"password: 'Wrong password'.\"]",
            '#333 inside a string at the end' => "'password: \"Wrong password\".'",
            '#333 inside a string, then a word and no other quote' => "'password: \"Wrong password\".' sent",
            '#333 then a bracket' => 'password: "Wrong password". (HTTP 401)',
            '#333 then a bracket with a word' => 'password: "Wrong password". (see the log)',
            '#333 then a bracket glued' => 'password: "Wrong password".(HTTP 401)',
            '#333 then an ellipsis' => 'password: "Wrong password"...',
            '#333 then an ellipsis and a word' => 'password: "Wrong password"... Try again',
            '#333 then a closing tag' => 'password: "Wrong password".</error>',
            '#333 then a tag' => 'password: "Wrong password".<br>',
            '#333 quoted key, then a closing tag' => '{"password":"Wrong password".</error>',
            '#333 stock message then a bracket' => 'password: "These credentials do not match our records.". (HTTP 401)',
            '#333 floor phrase then an ellipsis' => 'api_key: "Invalid API key"...',
        ];

        // #334: only the token is replaced, its string's closing quote stays.
        $bearer = [
            '#334 call argument' => "log('Bearer abc123')",
            '#334 call argument, double quotes' => 'log("Bearer abc123")',
            '#334 second call argument' => "log(1, 'Bearer abc123')",
            '#334 list item' => "['Bearer abc123']",
            '#334 second list item' => "['a', 'Bearer abc123']",
            '#334 list item, json-escaped' => '['.$bs.'"Bearer abc123'.$bs.'"]',
            '#334 after =' => "msg='Bearer abc123'",
            '#334 after =, double quotes' => 'msg="Bearer abc123" sent',
            '#334 quoted key, other quote' => "{'msg': \"Bearer abc123\"}",
            '#334 double-quoted key, single-quoted value' => "{\"msg\": 'Bearer abc123'}",
            '#334 after a key such as primary_key' => "['primary_key' => 'id', 'msg' => 'Bearer abc123']",
            '#334 after an unquoted key such as primary_key' => "primary_key=id log('Bearer abc123')",
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept)
            + array_map(static fn (string $message): array => [$message, str_replace('Bearer abc123', 'Bearer ***', $message)], $bearer) + [
            '#346 after a colour code' => ["'password' {$esc}[0m=> 'a|token:b', x", "'password' => '***', x"],
            '#346 after a colour code, before an entry' => ["'password' {$esc}[0m=> 'a|token:b', 'user' => 'bob'", "'password' => '***', 'user' => 'bob'"],
            '#346 double quotes' => ["\"password\" {$esc}[0m=> \"a|token:b\", x", '"password" => "***", x'],
            '#346 api_key and =' => ["'password' {$esc}[0m=> 'a|api_key=b', x", "'password' => '***', x"],
            '#346 colour after the key' => ["'password'{$esc}[0m => 'a|token:b', x", "'password' => '***', x"],
            '#346 key after a pipe in a string' => ["['msg' => 'a|token:b', 'x' => 1]", "['msg' => 'a|token:***', 'x' => 1]"],
            '#346 key after a pipe in a call' => ["log('a|token:b', 1)", "log('a|token:***', 1)"],
            '#346 key after a pipe in json' => ['{"msg":"a|token:b","x":1}', '{"msg":"a|token:***","x":1}'],
            '#346 key after a pipe in escaped json' => [
                '{'.$bs.'"msg'.$bs.'":'.$bs.'"a|token:b'.$bs.'",'.$bs.'"x'.$bs.'":1}',
                '{'.$bs.'"msg'.$bs.'":'.$bs.'"a|token:***'.$bs.'",'.$bs.'"x'.$bs.'":1}',
            ],
            '#346 key after a pipe at the end of a string' => ["msg='x|token:b'", "msg='x|token:***'"],
        ];
    }

    #[DataProvider('valueEndRows')]
    public function testEndsAValueWhereItsStringOrMessageEnds(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets in the positions the #333, #334 and #346 guards read: redacted as before them.
     *
     * @return array<string, array{string, string}>
     */
    public static function valueEndControls(): array
    {
        $esc = chr(27);

        return [
            // #333: another literal, a cast, a call or a word joined by the full stop
            'literal after the closing quote of a string' => ["['msg' => 'password: \"Wrong password\".'hunter2xyz']", "['msg' => 'password: \"***\".'***']"],
            // Review round 1: a closing quote of the string's own kind that may open a
            // second literal, with a word in it, closed later on the line
            'spaced literal of the string\'s kind' => ["'password: \"Wrong password\".' hunter2xyz'", "'password: \"***\".'***'"],
            'spaced literal of the string\'s kind under a key' => ["['msg' => 'password: \"Wrong password\".' hunter2xyz']", "['msg' => 'password: \"***\".'***']"],
            'spaced literal of the string\'s kind, then an entry' => ["'password: \"Wrong password\".' hunter2xyz', 'b'", "'password: \"***\".'***', 'b'"],
            'double-quoted literal of the string\'s kind' => ["\"password: 'Wrong password'.\" hunter2xyz\"", "\"password: '***'.\"***\""],
            'double-quoted literal of the string\'s kind in json' => ["{\"msg\": \"password: 'Wrong password'.\" hunter2xyz\"}", "{\"msg\": \"password: '***'.\"***\"}"],
            'literal after a semicolon' => ["'password: \"Wrong password\".'; hunter2xyz'", "'password: \"***\".'***'"],
            'literal of the string\'s kind, colour before the key' => ["'{$esc}[31mpassword: \"Wrong password\".' hunter2xyz'", "'password: \"***\".'***'"],
            'literal of the string\'s kind, colour after the key' => ["'password{$esc}[0m: \"Wrong password\".' hunter2xyz'", "'password: \"***\".'***'"],
            'literal of the string\'s kind, colour before the full stop' => ["'password: \"Wrong password\"{$esc}[0m.' hunter2xyz'", "'password: \"***\".'***'"],
            // Review round 2: a literal joined after the next quote of the closer's kind
            'empty literal, then a joined one' => ["'password: \"Wrong password\".'' . 'hunter2xyz'", "'password: \"***\".'***' . '***'"],
            'bracket literal, then a joined one' => ["'password: \"Wrong password\".')' . 'hunter2xyz'", "'password: \"***\".'***' . '***'"],
            'empty literal, then a joined one under a key' => ["['msg' => 'password: \"Wrong password\".'' . 'a hunter2xyz']", "['msg' => 'password: \"***\".'***' . '***']"],
            'empty double-quoted literal, then a joined one in json' => ["{\"msg\":\"password: 'Wrong password'.\"\" . \"hunter2xyz\"}", "{\"msg\":\"password: '***'.\"***\" . \"***\"}"],
            'spaced literal, no string around' => ["password: \"Wrong password\".' hunter2xyz'", "password: \"***\".'***'"],
            'spaced literal of the other kind' => ["\"password: 'Wrong password'.' hunter2xyz'\"", "\"password: '***'.'***'\""],
            'spaced literal of the other kind under a key' => ["['msg' => \"password: 'Wrong password'.' hunter2xyz'\"]", "['msg' => \"password: '***'.'***'\"]"],
            'cast and a variable' => ['password: "Wrong password". (int) $x', 'password: "***". (int) $x'],
            'cast and a literal' => ["password: \"Wrong password\". (string) 'hunter2xyz'", "password: \"***\". (string) 'hunter2xyz'"],
            'bracketed call' => ['password: "Wrong password". (foo($x))', 'password: "***". (foo($x))'],
            'bracket and a literal' => ["password: \"Wrong password\". (X) 'hunter2xyz'", "password: \"***\". (X) 'hunter2xyz'"],
            'two full stops' => ['password: "Wrong password"..hunter2xyz', 'password: "***"..hunter2xyz'],
            'ellipsis and a variable' => ['password: "Wrong password"...$x', 'password: "***"...$x'],
            'ellipsis and a word' => ['password: "Wrong password"...hunter2xyz', 'password: "***"...hunter2xyz'],
            'heredoc' => ['password: "Wrong password".<<<EOT', 'password: "***".<<<EOT'],
            'less-than and a word' => ['password: "Wrong password".<hunter2xyz', 'password: "***".<hunter2xyz'],
            'secret then an ellipsis' => ['password: "hunter2 rocks"...', 'password: "***"...'],
            'secret then a bracket' => ['password: "hunter2 rocks". (HTTP 401)', 'password: "***". (HTTP 401)'],
            'secret then a closing tag' => ['password: "hunter2 rocks".</error>', 'password: "***".</error>'],
            // #334: a token in a secret's value, or with a quote in it
            'quote inside a token after =' => ["msg='Bearer abc'def'", "msg='Bearer ***"],
            'quote inside a call argument' => ["log('Bearer ab'cd')", "log('Bearer ***)"],
            'quote inside a list item' => ["['Bearer ab'cd']", "['Bearer ***]"],
            'secret key after primary_key' => ["['primary_key' => 'id', 'password' => 'Bearer ab'cd']", "['primary_key' => 'id', 'password' => '***"],
            'api_key' => ["['api_key' => 'Bearer ab'cd']", "['api_key' => '***"],
            'token after =' => ["token='Bearer abc123'", "token='***"],
            'call under a secret key' => ["password: log('Bearer abc123')", "password: log('***"],
            'other quote under a secret key' => ["{'password': \"Bearer ab\"cd\"}", "{'password': \"***"],
            'list under a coloured secret key' => ["{$esc}[1mpassword{$esc}[0m: ['Bearer ab'cd']", "password: ['***"],
            // #346: a quote inside the value, or one that opened no string around the key
            'quote inside the value' => ["['msg' => 'a|token:ab'cd', 'x' => 1]", "['msg' => 'a|token:***', 'x' => 1]"],
            'quote inside the value in json' => ['{"msg":"a|token:ab"cd","x":1}', '{"msg":"a|token:***","x":1}'],
            'string ending in a bracket' => ["('(', b|token: hunter'2xyz)", "('(', b|token: ***)"],
            'empty string before' => ["x = '', a|token: hunter'2xyz", "x = '', a|token: ***"],
            'no colour code' => ["'password' => 'a|token:b', x", "'password' => '***', x"],
            'colour code, quote inside the value' => ["'password' {$esc}[0m=> 'a|token:ab'cd', x", "'password' => '***', x"],
            'colour code, secret and a later key' => ["'password' {$esc}[0m=> 'a|token:hunter2xyz', 'b' => hunter3xyz", "'password' => '***', 'b' => hunter3xyz"],
        ];
    }

    #[DataProvider('valueEndControls')]
    public function testStillRedactsValueEndControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Runs that the #333, #334 and #346 guards read at each step: a key after a quote,
     * keys that name no secret before a Bearer token, and kept messages with a note.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function valueEndRuns(): array
    {
        return [
            'keys after a quote' => ['', "'x', a|token:b ", ''],
            'keys naming no secret before a bearer' => ['', 'primary_key=1 ', "log('Bearer abc123')"],
            'bearers in calls' => ['', "log('Bearer abc123') ", ''],
            'messages with a note' => ['', 'password: "Wrong password". (HTTP 401) ', ''],
            'messages with an ellipsis' => ['', 'password: "Wrong password"... ', ''],
            'messages before a closing quote' => ['', "'password: \"Wrong password\".' ", ''],
            'messages before a closing quote and a word' => ['', "'password: \"Wrong password\".' x", ''],
        ];
    }

    #[DataProvider('valueEndRuns')]
    public function testValueEndRunsScaleLinearly(string $before, string $unit, string $after): void
    {
        $build = static fn (int $bytes): string => $before.str_repeat($unit, intdiv($bytes, strlen($unit))).$after;

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    /**
     * A bare "key: value" right after a space-separated key=value pair, or after a
     * redacted value: the pair's value, or the redacted value, is not a word of prose
     * in front of the key ("Invalid token:").
     *
     * @return array<string, array{string, string}>
     */
    public static function keyAfterKeyedValueRows(): array
    {
        return [
            'password after a pair' => ['user=bob password: hunter2xyz', 'user=bob password: ***'],
            'password after a short pair' => ['x=abc123 password: hunter2xyz', 'x=abc123 password: ***'],
            'password after a token pair' => ['token=abc123 password: hunter2xyz', 'token=*** password: ***'],
            'secret after a token pair' => ['token=abc123 secret: hunter2xyz', 'token=*** secret: ***'],
            'secret after a pair' => ['user=bob secret: hunter2xyz', 'user=bob secret: ***'],
            'token after a pair' => ['user=bob token: hunter2xyz', 'user=bob token: ***'],
            'password after two pairs' => ['user=bob host=db password: hunter2xyz', 'user=bob host=db password: ***'],
            'password after a path pair' => ['path=/a/b password: hunter2xyz', 'path=/a/b password: ***'],
            'password after an option pair' => ['--user=bob password: hunter2xyz', '--user=bob password: ***'],
            'password after a bracketed pair' => ['(user=bob password: hunter2xyz', '(user=bob password: ***'],
            'password after a pair and a tab' => ["user=bob\tpassword: hunter2xyz", 'user=bob password: ***'],
            'password after a pair in a sentence' => ['Login failed for user=bob password: hunter2xyz', 'Login failed for user=bob password: ***'],
            'password before more words' => ['user=bob password: hunter2xyz connection refused', 'user=bob password: *** connection refused'],
            'double-quoted password' => ['user=bob password: "hunter2xyz"', 'user=bob password: "***"'],
            'single-quoted password before more words' => ["user=bob password: 'hunter2xyz' rest", "user=bob password: '***' rest"],
            'status phrase under secret after a pair' => ['user=bob secret: "Wrong password"', 'user=bob secret: "***"'],
            'token after a redacted value' => ['password: hunter2xyz token: abc123def', 'password: *** token: ***'],
            'secret after a redacted pair value' => ['api_key: abc123def secret: hunter2xyz', 'api_key: *** secret: ***'],
            'quoted password holding a word and colon' => ["user=bob password: 'p@ss word: x'", "user=bob password: '***'"],
            'quoted password holding a key' => ['user=bob password: "hunter2xyz token: abc"', 'user=bob password: "***"'],
            'password after a variable pair' => ['$user=bob password: hunter2xyz', '$user=bob password: ***'],
            'password after a query pair' => ['GET /login?user=bob password: hunter2xyz', 'GET /login?user=bob password: ***'],
            'password after a url query pair' => ['https://h/p?a=b password: hunter2xyz', 'https://h/p?a=b password: ***'],
            'password after an ampersand pair' => ['&a=b password: hunter2xyz', '&a=b password: ***'],
            'unclosed quoted password holding a key' => ['user=bob password: "hunter2xyz token: abc123def', 'user=bob password: "***'],
            'unclosed quoted password holding a key before more' => ["user=bob password: \"p4ss secret: q', retry", 'user=bob password: "***'],
            'password after a query array pair' => ['user[name]=bob password: hunter2xyz', 'user[name]=bob password: ***'],
            'pair in a JSON string' => ['{"message":"user=bob password: hunter2xyz"}', '{"message":"user=bob password: ***"}'],
            'pair in a double-quoted string' => ['"user=bob password: hunter2xyz"', '"user=bob password: ***"'],
            'pair in a single-quoted array value' => ["['msg' => 'user=bob password: hunter2xyz']", "['msg' => 'user=bob password: ***']"],
            // The plain value takes the closing ` or >, as it does alone (password: x> -> password: ***).
            'pair in backticks' => ['`user=bob password: hunter2xyz`', '`user=bob password: ***'],
            'pair in angle brackets' => ['<user=bob password: hunter2xyz>', '<user=bob password: ***'],
            'pair in an escaped string' => ['\\"user=bob password: hunter2xyz\\"', '\\"user=bob password: ***\\"'],
            'quoted password holding a key before a full stop' => ['user=bob password: "my key: abc123def".', 'user=bob password: "***".'],
            'quoted password holding a key before an exclamation mark' => ['user=bob password: "hunter2xyz token: abc"!', 'user=bob password: "***"!'],
            'unclosed quoted password ending in a key before a line break' => ["user=bob password: \"hunter2xyz token: \nabc123def", 'user=bob password: "*** abc123def'],
            'unclosed quoted password ending in a key before a CRLF' => ["user=bob password: \"hunter2xyz token: \r\nabc123def", 'user=bob password: "*** abc123def'],
            'unclosed quoted password ending in a key at the end' => ['user=bob password: "hunter2xyz token: ', 'user=bob password: "***'],
            'unclosed quoted password ending in = after a key' => ["user=bob password: \"x secret: =\nabc", 'user=bob password: "*** abc'],
            'unclosed quoted password ending in a non-secret assignment' => ["user=bob password: \"x key=\nabc", 'user=bob password: "*** abc'],
        ];
    }

    #[DataProvider('keyAfterKeyedValueRows')]
    public function testRedactsABareKeyAfterAKeyedValue(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Shapes near those rows that master already handles: a comma or '=' before the
     * key, prose in front of it, and the keep rules that read the value (each kept the
     * same with and without the pair in front).
     *
     * @return array<string, array{string, string}>
     */
    public static function keyAfterKeyedValueControls(): array
    {
        return [
            'alone' => ['password: hunter2xyz', 'password: ***'],
            'after a comma' => ['token=abc123, password: hunter2xyz', 'token=***, password: ***'],
            'after a pair, with =' => ['token=abc123 password=hunter2xyz', 'token=*** password=***'],
            'compound key after a pair' => ['user=bob api_key: hunter2xyz', 'user=bob api_key: ***'],
            'client secret after a pair' => ['user=bob client secret: hunter2xyz', 'user=bob client secret: ***'],
            'prose' => ['Invalid token: hunter2xyz', 'Invalid token: hunter2xyz'],
            'prose after a pair' => ['user=bob Invalid token: hunter2xyz', 'user=bob Invalid token: hunter2xyz'],
            'prose after a word' => ['Expected token: identifier', 'Expected token: identifier'],
            'prose after a pair and a word' => ['user=bob Expected token: identifier', 'user=bob Expected token: identifier'],
            'status phrase' => ['password: "Wrong password"', 'password: "Wrong password"'],
            'status phrase after a pair' => ['user=bob password: "Wrong password"', 'user=bob password: "Wrong password"'],
            'bare status phrase after a pair' => ['user=bob password: Wrong password', 'user=bob password: Wrong password'],
            'status phrase with a full stop after a pair' => ['user=bob password: Wrong password.', 'user=bob password: Wrong password.'],
            'stop word after a pair' => ['user=bob password: not set', 'user=bob password: not set'],
            'status word after a pair' => ['user=bob token: Invalid', 'user=bob token: Invalid'],
            'rule word after a pair' => ['user=bob password: required', 'user=bob password: required'],
            'short number after a pair' => ['user=bob token: 3', 'user=bob token: 3'],
            'sentence after a pair' => ['user=bob password: The password is sunshine.', 'user=bob password: The password is sunshine.'],
            'stock text after a pair' => ['user=bob password: These credentials do not match our records.', 'user=bob password: These credentials do not match our records.'],
            'guard rule after a pair' => ['user=bob current_password:web', 'user=bob current_password:web'],
            'guard rule before a short number' => ['current_password:web token: 3', 'current_password:web token: 3'],
            'kept phrase before a key' => ['password: "Wrong password" token: abc123def', 'password: "Wrong password" token: ***'],
            // A value holding another key, or a kept message, is left to be read as before.
            'key as the value after a pair' => ['user=bob secret: password: hunter2xyz', 'user=bob secret: password: ***'],
            'bracketed key as the value after a pair' => ['user=bob token: [token] => "hunter2xyz"', 'user=bob token: [token] => "***"'],
            'key after an escape as the value after a pair' => ["user=bob secret: \e[0m password=hunter2xyz", 'user=bob secret:  ***'],
            'key after an escape as the value alone' => ["secret: \e[0m password=hunter2xyz", 'secret:  ***'],
            // A pair whose value starts prose: a quote, or one capitalised word.
            'logfmt message' => ['level=error msg="Invalid token: expired"', 'level=error msg="Invalid token: expired"'],
            'capitalised pair value' => ['error=Expected token: identifier', 'error=Expected token: identifier'],
            'capitalised pair value before a brace' => ['msg=Unexpected token: }', 'msg=Unexpected token: }'],
            'capitalised pair value before words' => ['reason=Invalid token: signature mismatch', 'reason=Invalid token: signature mismatch'],
            'prose after a number pair' => ['status=500 Invalid token: expired', 'status=500 Invalid token: expired'],
            'prose after a short pair' => ['code=1 Expected token: identifier', 'code=1 Expected token: identifier'],
            'colon pair' => ['host: db password: hunter2xyz', 'host: db password: hunter2xyz'],
            'prose after a label' => ['Error: Invalid token: expired', 'Error: Invalid token: expired'],
            // A pair under a message key (error=invalid) carries prose, as it would alone.
            'lowercase message value' => ['level=error error=invalid token: abc', 'level=error error=invalid token: abc'],
            'lowercase message value before a brace' => ['error=unexpected token: }', 'error=unexpected token: }'],
            'lowercase reason value' => ['reason=bad token: expired', 'reason=bad token: expired'],
            'upper-case message value' => ['error=INVALID token: abc', 'error=INVALID token: abc'],
            'word under a message key, as master' => ['msg=foo password: hunter2xyz', 'msg=foo password: hunter2xyz'],
            'compound message key' => ['error_msg=invalid token: abc', 'error_msg=invalid token: abc'],
            'glued message key' => ['errmsg=bad token: abc', 'errmsg=bad token: abc'],
            'exception key' => ['exception=invalid token: abc', 'exception=invalid token: abc'],
            'dotted message key' => ['error.message=invalid token: abc', 'error.message=invalid token: abc'],
            'plural message key' => ['errors=invalid token: abc', 'errors=invalid token: abc'],
            'failure key' => ['failure=invalid token: abc', 'failure=invalid token: abc'],
            'option message key' => ['--error=invalid token: abc', '--error=invalid token: abc'],
            'event key' => ['event=unexpected token: }', 'event=unexpected token: }'],
            'camel-case message key' => ['errorMessage=invalid token: abc', 'errorMessage=invalid token: abc'],
            'id pair' => ['user_id=7 password: hunter2xyz', 'user_id=7 password: ***'],
            'logfmt message in a string' => ['"level=error msg=\\"Invalid token: expired\\""', '"level=error msg=\\"Invalid token: expired\\""'],
            'secret assignment ending an unclosed quote' => ["user=bob password: \"x token=\nabc123def", "user=bob password: \"x token= ***"],
            'quote closed and glued, as master' => ['user=bob token: "hunter2xyz token: "abc123def', 'user=bob token: "hunter2xyz token: "abc123def'],
            'unclosed quoted password alone' => ['password: "hunter2xyz token: abc123def', 'password: "***'],
        ];
    }

    #[DataProvider('keyAfterKeyedValueControls')]
    public function testKeyAfterKeyedValueControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keyAfterKeyedValueRuns(): array
    {
        return [
            'keys after pairs' => ['user=bob password: hunter2xyz '],
            'keys after redacted values' => ['password: hunter2xyz '],
            'keys after a long word' => ['abcdefghijklmnopqrstuvwxyz0123456789 token: x '],
            'logfmt messages' => ['level=error msg="Invalid token: expired" '],
            'keys after query words' => ['/a?b&c&d&e&f&g&h&i&j token: x '],
            'unclosed quoted values holding a key' => ["user=bob password: \"hunter2xyz token: abc123def\n"],
            'pairs in JSON strings' => ['{"message":"user=bob password: hunter2xyz"} '],
        ];
    }

    #[DataProvider('keyAfterKeyedValueRuns')]
    public function testKeyAfterKeyedValueRunsScaleLinearly(string $unit): void
    {
        $build = static fn (int $bytes): string => str_repeat($unit, intdiv($bytes, strlen($unit)));

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    // ---------------------------------------------------------------------
    // #357, #358: an outcome word as the whole value after an unquoted key and
    // ':', and a kept message after a key=value pair
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function outcomeWordRows(): array
    {
        $rows = [];

        foreach (['refreshed', 'changed', 'updated', 'rotated', 'expired', 'revoked', 'rejected', 'denied', 'failed', 'regenerated',
            'generated', 'created', 'deleted', 'removed', 'renewed', 'reset', 'sent', 'verified', 'validated', 'accepted',
            'unauthorized', 'unauthorised', 'unauthenticated', 'forbidden', 'mismatch'] as $word) {
            $rows[$word] = ['token: '.$word, 'token: '.$word];
        }

        foreach ([
            'before more words' => 'token: refreshed successfully',
            'after a pair, before more words' => 'component=auth token: refreshed successfully',
            'after two pairs' => 'level=info user_id=42 password: changed',
            'password key' => 'password: changed',
            'secret key' => 'secret: rotated',
            'api key' => 'api_key: expired',
            'api key before more words' => 'api_key: rotated successfully',
            'auth token' => 'auth_token: refreshed',
            'compound token key' => 'access_token: refreshed successfully',
            'no blank after the colon' => 'token:expired',
            'capitalised' => 'token: Refreshed',
            'capitalised under an api key' => 'api_key: Expired',
            'before a full stop' => 'password: changed. Log in again',
            'before a full stop at the end' => 'api_key: expired.',
            'before an exclamation mark' => 'password: changed!',
            'before a colon' => 'token: rejected: signature',
            'before a comma' => 'token: expired, retry',
            'before a semicolon' => 'token: expired; retry',
            'before an ampersand' => 'token: expired&x=1',
            'in parentheses' => '(token: expired)',
            'in brackets' => '[api_key: expired]',
            'in a JSON string' => '{"msg":"token: refreshed"}',
            'in a JSON string under an api key' => '{"msg":"api_key: refreshed"}',
            'in a JSON string after a pair' => '{"msg":"user_id=42 password: changed"}',
            'in a JSON string before a full stop' => '{"msg":"auth_token: refreshed."}',
            'in an escaped JSON string' => '{\\"msg\\":\\"token: refreshed\\"}',
            'in a single-quoted array value' => "['msg' => 'password: changed']",
            'in a quoted list item' => '["token: refreshed", "x"]',
            'in a quoted string after a word' => 'said "api_key: refreshed" twice',
            'twice' => 'token: expired password: changed',
            'before a full stop in parentheses' => '(password: changed.)',
            'before an exclamation mark in brackets' => '[api_key: rotated!]',
            'before a question mark and a comma' => 'token: expired?, retry',
            'before a colon and a semicolon' => 'token: expired:; retry',
            'before three full stops' => 'token: expired...',
            'before three full stops and words' => 'api_key: expired... retrying',
            'before an ellipsis character' => "token: expired\u{2026}",
            'before a question mark' => 'password: sent?',
            'before two exclamation marks' => 'password: failed!!',
            'in a console tag' => '<error>token: expired</error>',
            'in a console tag under an api key' => '<error>api_key: expired.</error> retry',
            'in backticks' => '`token: expired`',
            'in backticks under an api key' => 'Got `api_key: expired`, retry',
        ] as $name => $message) {
            $rows[$name] = [$message, $message];
        }

        return $rows + [
            'on two lines' => ["password: changed\ntoken: refreshed", 'password: changed token: refreshed'],
            'under a coloured key' => ["\e[33mapi_key\e[0m: refreshed ok", 'api_key: refreshed ok'],
        ];
    }

    #[DataProvider('outcomeWordRows')]
    public function testKeepsAnOutcomeWordAfterAnUnquotedKeyAndColon(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * A key after a kept outcome word is still a key, as it was after a redacted value.
     *
     * @return array<string, array{string, string}>
     */
    public static function keyAfterOutcomeWordRows(): array
    {
        return [
            'password' => ['token: expired password: hunter2xyz', 'token: expired password: ***'],
            'password after a pair' => ['user=bob token: expired password: hunter2xyz', 'user=bob token: expired password: ***'],
            'quoted password' => ['token: expired password: "hunter2xyz"', 'token: expired password: "***"'],
            'password after a full stop' => ['token: expired. password: hunter2xyz', 'token: expired. password: ***'],
            'password after a colon' => ['token: expired: password: hunter2xyz', 'token: expired: password: ***'],
            'password after a comma' => ['token: expired, password: hunter2xyz', 'token: expired, password: ***'],
            'token after an api key' => ['api_key: refreshed token: hunter2xyz', 'api_key: refreshed token: ***'],
            'chain' => ['token: expired secret: rotated password: hunter2xyz', 'token: expired secret: rotated password: ***'],
            'chain after a pair' => ['user=bob token: expired secret: rotated password: hunter2xyz', 'user=bob token: expired secret: rotated password: ***'],
            'chain through a redacted value' => ['token: expired secret: abc123def password: changed token: hunter2xyz', 'token: expired secret: *** password: changed token: ***'],
            // Where the message holds an ESC the word is redacted, as before (keptOutcome()).
            'capitalised under an api key after a colour code' => ["\e[33mapi_key: Expired password: hunter2xyz", 'api_key: *** password: ***'],
            'password parted by a colour code' => ["Invalid \e]8;;\x07token: expired password\e[0m: hunter2xyz", 'Invalid token: *** password: ***'],
            'password parted by a colour code, after an api key' => ["secret: api_key: refreshed password\e[0m: hunter2xyz", 'secret: *** *** password: ***'],
            // Another rule takes the only ESC before the keyed rule reads the message.
            'ESC in a URL password' => ["token: expired password: hunter2xyz/token=abc123 https://u:s3c\e[0mret@h/", 'token: *** password: *** https://***:***@h/'],
            'ESC in a Bearer token' => ["{\"m\":\"token: expired password: hunter2xyz\"}password: abc123\nAuthorization: Bearer abc\e[0mdef12345", '{"m":"token: *** password: *** *** Authorization: Bearer ***'],
            'ESC in a URL password after an object value' => ["token: expired password: {\"v\":\"hunter2xyz\",\"token\":\"abc123def\"} x https://u:s3c\e[0mret@h/", 'token: *** password: {"v":"***","token":"***"} x https://***:***@h/'],
            'under a coloured key' => ["\e[33mtoken\e[0m: expired password: hunter2xyz", 'token: expired password: ***'],
            'in a JSON string' => ['{"msg":"token: expired password: hunter2xyz"}', '{"msg":"token: expired password: ***"}'],
        ];
    }

    #[DataProvider('keyAfterOutcomeWordRows')]
    public function testRedactsAKeyAfterAKeptOutcomeWord(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Values near those that stay as they were: no outcome word, one that is only part of
     * the value, a quoted one, and the '=' forms.
     *
     * @return array<string, array{string, string}>
     */
    public static function outcomeWordControls(): array
    {
        return [
            'password' => ['password: hunter2xyz', 'password: ***'],
            'token before a word' => ['token: abc123 successfully', 'token: *** successfully'],
            'password after a pair' => ['user=bob password: hunter2xyz', 'user=bob password: ***'],
            'weak password' => ['password: changeme', 'password: ***'],
            'weak password, ok' => ['password: ok', 'password: ***'],
            'weak password, valid' => ['password: valid', 'password: ***'],
            'all capitals' => ['password: CHANGED', 'password: ***'],
            'mixed case' => ['password: chanGed', 'password: ***'],
            'before @' => ['password: changed@123', 'password: ***'],
            'before ! and text' => ['password: changed!x9', 'password: ***'],
            'before . and text' => ['api_key: changed.x9', 'api_key: ***'],
            'before : and text' => ['password: changed:x9', 'password: ***'],
            'before ... and text' => ['password: changed...hunter2xyz', 'password: ***'],
            'before . and a word' => ['api_key: changed.hunter2xyz', 'api_key: ***'],
            'before ? and text' => ['password: changed?hunter2xyz', 'password: ***'],
            'before an ellipsis character and text' => ["password: changed\u{2026}hunter2xyz", 'password: ***'],
            'before four full stops' => ['password: changed....', 'password: ***'],
            'before an unclosed tag' => ['password: changed</hunter2xyz', 'password: ***'],
            'before a closing tag and text' => ['password: changed</b>hunter2xyz', 'password: ***'],
            'before a backtick and text' => ['password: changed`hunter2xyz', 'password: ***'],
            'before a backtick none opened' => ['password: changed`', 'password: ***'],
            'before the closing backtick and text' => ['`password: changed`hunter2xyz', '`password: ***`hunter2xyz'],
            'in a quoted key' => ['"token: expired": retry', '"token: ***": retry'],
            'path key' => ['x/api_key: changed', 'x/api_key: ***'],
            'path key before a quote' => ['x/api_key: changed"', 'x/api_key: ***'],
            'backslash path key' => ['x\\api_key: changed', 'x\\api_key: ***'],
            'before -' => ['password: expired-abc', 'password: ***'],
            'before a digit' => ['api_key: expired1', 'api_key: ***'],
            'before a quote and text' => ['password: changed"x', 'password: ***'],
            'before a quote no string opened' => ['password: changed"', 'password: ***'],
            'before a quote no string opened, under an api key' => ['api_key: changed"', 'api_key: ***'],
            'before the closing quote and text' => ['{"msg":"password: changed"x"}', '{"msg":"password: ***"x"}'],
            'before the other quote' => ['{"msg":"password: changed\'"}', '{"msg":"password: ***"}'],
            'in braces' => ['{password: changed}', '{password: ***}'],
            'before an escape sequence and text' => ["password: changed\e[31mhunter2xyz", 'password: ***'],
            'before a full stop, an escape sequence and text' => ["api_key: changed.\e[31mhunter2xyz", 'api_key: ***'],
            'before a stray escape and text' => ["password: changed\x1Bhunter2xyz", 'password: ***'],
            'under a coloured key, before an escape sequence and text' => ["\e[33mpassword\e[0m: changed\e[31mhunter2xyz", 'password: ***'],
            'coloured' => ["password: \e[31mchanged\e[0m", 'password: ***'],
            'coloured password' => ["password: \e[31mhunter2xyz\e[0m", 'password: ***'],
            'double-quoted' => ['password: "changed"', 'password: "***"'],
            'quoted key' => ['{"token":"refreshed"}', '{"token":"***"}'],
            'quoted key, bare value' => ['"token": refreshed', '"token": ***'],
            'quoted key, password' => ['"password": hunter2xyz', '"password": ***'],
            'assignment' => ['password=changed', 'password=***'],
            'spaced assignment' => ['token = expired', 'token = ***'],
            'arrow' => ['token => refreshed', 'token => ***'],
            'assigned elsewhere' => ['api_key: changed password=changed', 'api_key: *** password=***'],
            'assigned elsewhere, an ordinary word' => ['api_key: expired token=expired', 'api_key: *** token=***'],
            'stop word' => ['token: invalid', 'token: invalid'],
            'other stop word' => ['token: missing', 'token: missing'],
            'prose' => ['Invalid token: expired', 'Invalid token: expired'],
            'prose of three words' => ['Password reset token: sent', 'Password reset token: sent'],
            // A capitalised word and a lower-case one start a sentence (BARE_COLON_PROSE), as before.
            'capitalised before prose' => ['token: Expired token: please log in', 'token: Expired token: please log in'],
            'capitalised before prose, password' => ['password: Reset password: link sent', 'password: Reset password: link sent'],
            'capitalised before a key, as master' => ['token: Expired password: hunter2xyz', 'token: Expired password: hunter2xyz'],
            'capitalised before a key and a quoted value, as master' => ['token: Expired password: "p4ss word: hunter2xyz"', 'token: Expired password: "p4ss word: hunter2xyz"'],
            'capitalised under an api key before a key, as master' => ['api_key: Expired password: hunter2xyz', 'api_key: *** password: hunter2xyz'],
            'capitalised under an api key before prose, as master' => ['api_key: Expired token: please log in', 'api_key: *** token: please log in'],
            // A word that blanks and '(' follow may name a call, whose strings are redacted, as before.
            'before a call' => ['token: expired ("hunter2xyz")', 'token: expired ("***")'],
            'before a call, single-quoted' => ["password: changed ('hunter2xyz')", "password: changed ('***')"],
            'before a call with two strings' => ['password: changed ("hunter2xyz", "x")', 'password: changed ("***", "***")'],
            'before an unclosed call' => ['api_key: expired ("hunter2xyz', 'api_key: *** ("***'],
            'before a call after a pair' => ['user=bob token: expired ("hunter2xyz")', 'user=bob token: expired ("***")'],
            'before a call after a capitalised word' => ['api_key: Reset auth_token: Reset ("hunter2xyz', 'api_key: *** auth_token: *** ("***'],
            'before a call in a JSON string, as master' => ['{"m":"token: expired (\\"hunter2xyz\\")"}', '{"m":"token: *** (\\"hunter2xyz\\")"}'],
            'before a parenthesised note' => ['token: expired (see log)', 'token: *** (see log)'],
            'before a full stop and a parenthesised note' => ['token: expired. (see log)', 'token: *** (see log)'],
            'prose in a logfmt message' => ['level=error msg="Invalid token: expired"', 'level=error msg="Invalid token: expired"'],
        ];
    }

    #[DataProvider('outcomeWordControls')]
    public function testOutcomeWordControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * A message kept after a key is kept whole after a pair too, so its last word and
     * closing quote are not read as a quoted key; what follows it is judged as it is
     * without the pair.
     *
     * @return array<string, array{string, string}>
     */
    public static function keptMessageAfterAPairRows(): array
    {
        return [
            'before a colon' => ['password: "Wrong password": login failed', 'password: "Wrong password": login failed'],
            'before an arrow' => ['password: "Wrong password" => 422', 'password: "Wrong password" => 422'],
            'before an equals sign' => ['password: "Wrong password" = hunter2xyz', 'password: "Wrong password" = hunter2xyz'],
            'before a colon and a value' => ['password: "Wrong password": hunter2xyz', 'password: "Wrong password": hunter2xyz'],
            'single-quoted' => ["token: 'Invalid token': retry", "token: 'Invalid token': retry"],
            'stock message' => ['password: "These credentials do not match our records.": bob', 'password: "These credentials do not match our records.": bob'],
            'before a comma and a key' => ['password: "Wrong password", token: abc123def', 'password: "Wrong password", token: ***'],
            'before a key' => ['password: "Wrong password" token: abc123def', 'password: "Wrong password" token: ***'],
            'before a colon and a key' => ['password: "Wrong password": token: abc123def', 'password: "Wrong password": token: ***'],
            'before an outcome word' => ['password: "Wrong password" token: expired', 'password: "Wrong password" token: expired'],
        ];
    }

    /**
     * The same after a redacted value or a kept outcome word, which make the key after
     * them a key as a pair does.
     *
     * @return array<string, array{string, string}>
     */
    public static function keptMessageAfterAValueRows(): array
    {
        return [
            'after a redacted value' => ['token: abc123def password: "Wrong password": login failed', 'token: *** password: "Wrong password": login failed'],
            'after an outcome word' => ['token: expired password: "Wrong password": login failed', 'token: expired password: "Wrong password": login failed'],
        ];
    }

    #[DataProvider('keptMessageAfterAValueRows')]
    public function testKeepsAMessageWholeAfterARedactedValueOrOutcomeWord(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    #[DataProvider('keptMessageAfterAPairRows')]
    public function testKeepsAMessageWholeAfterAPairAsWithoutIt(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
        $this->assertSame('user=bob '.$expected, MessageHelper::sanitizeErrorMessage('user=bob '.$input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outcomeWordRuns(): array
    {
        return [
            'outcome words' => ['token: expired '],
            'outcome words under an api key' => ['api_key: refreshed '],
            'outcome words in JSON strings' => ['{"msg":"api_key: refreshed"} '],
            'kept messages after pairs' => ['user=bob password: "Wrong password": x '],
        ];
    }

    #[DataProvider('outcomeWordRuns')]
    public function testOutcomeWordRunsScaleLinearly(string $unit): void
    {
        $build = static fn (int $bytes): string => str_repeat($unit, intdiv($bytes, strlen($unit)));

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    // ---------------------------------------------------------------------
    // #340, #342, #345: Laravel rules written as an array under a secret key,
    // composer audit maps under a package name, and an inline alias
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function ruleListAuditMapAndAliasRows(): array
    {
        $kept = [
            '#340 php rule list' => "'password' => ['required', 'string']",
            '#340 json rule list' => '{"password":["required","confirmed"]}',
            '#340 stock guard in a rule list' => "'password' => ['required', 'current_password:api']",
            '#340 sanctum guard and web guard' => "'password' => ['current_password:sanctum', 'current_password:web']",
            '#340 pipe-joined element' => "'password' => ['required|string', 'min:8']",
            '#340 double-quoted php rule list' => '"password" => ["required", "string", "confirmed"]',
            '#340 trailing comma' => "'password' => ['required', 'string',]",
            '#340 single rule' => "'password' => ['required']",
            '#340 in a validate call' => "\$request->validate(['password' => ['required', 'string', 'min:8']]);",
            '#340 confirmation key' => "'password_confirmation' => ['required', 'string']",
            '#340 spaced json' => '{"password": [ "required" , "string" ]}',
            '#340 rules any case' => "'password' => ['Required', 'MIN:8']",
            '#340 before another key' => "['password' => ['required', 'string'], 'email' => ['required', 'email']]",
            '#340 path-style key, as with a single rule' => '{"db/password": ["required"]}',
            '#342 abandoned replacement' => '{"abandoned":{"tymon/jwt-auth":"php-open-source-saver/jwt-auth"}}',
            '#342 abandoned replacement after a null and before another' => '{"abandoned":{"acme/old-token":null, "tymon/jwt-auth": "php-open-source-saver/jwt-auth", "a/b":"c/d"}}',
            '#342 advisories' => '{"advisories":{"tymon/jwt-auth":[{"advisoryId":"PKSA-1","title":"x"}]}}',
            '#342 full advisory' => '{"advisories":{"tymon/jwt-auth":[{"advisoryId":"PKSA-n2f8-ab12-cd34","packageName":"tymon/jwt-auth",'
                .'"affectedVersions":">=1.0,<1.0.2","title":"Signature bypass","cve":null,"link":"https://symfony.com/blog/cve-2024-1234-signature-bypass",'
                .'"reportedAt":"2024-01-02T03:04:05+00:00","sources":[{"name":"GitHub","remoteId":"GHSA-xxxx"}],"severity":"high"}]}}',
            '#342 advisories with numbered keys' => '{"advisories":{"tymon/jwt-auth":{"1":{"advisoryId":"PKSA-1","cve":null},"3":{"title":"y"}}}}',
            '#342 composer audit sample' => self::composerAuditSample(),
            'R3 sections side by side' => '{"advisories":{"tymon/jwt-auth":[{"title":"x"}]}, "abandoned":{"tymon/jwt-auth":"a/b"}}',
            'R3 section after prose' => 'Audit {"advisories":{"tymon/jwt-auth":[{"title":"x"}]}}',
            'R3 rule list after a spaced arrow' => "password=> ['required', 'string']",
            'R5 real link 1' => '{"advisories":{"tymon/jwt-auth":[{"link":"https://github.com/advisories/GHSA-2wrf-9xmh-3pqv"}]}}',
            'R5 real link 2' => '{"advisories":{"tymon/jwt-auth":[{"link":"https://github.com/FriendsOfPHP/security-advisories/blob/master/tymon/jwt-auth/CVE-2024-1234.yaml"}]}}',
            'R5 real link 3' => '{"advisories":{"tymon/jwt-auth":[{"link":"https://symfony.com/blog/cve-2023-46734-security-fix"}]}}',
            'R5 short advisory id' => '{"advisories":{"tymon/jwt-auth":[{"advisoryId":"PKSA-1"}]}}',
            'R5 GHSA advisory id and a seven-digit cve' => '{"advisories":{"tymon/jwt-auth":[{"advisoryId":"GHSA-2wrf-9xmh-3pqv","cve":"CVE-2024-1234567"}]}}',
            'R6 escaped GitHub link' => '{"advisories":{"tymon/jwt-auth":[{"link":"https:\\/\\/github.com\\/advisories\\/GHSA-2wrf-9xmh-3pqv"}]}}',
            'R6 FriendsOfPHP date file' => '{"advisories":{"tymon/jwt-auth":[{"link":"https://github.com/FriendsOfPHP/security-advisories/blob/main/tymon/jwt-auth/2024-01-15-2.yaml"}]}}',
            'R6 symfony link without words' => '{"advisories":{"tymon/jwt-auth":[{"link":"https://symfony.com/blog/cve-2023-46734"}]}}',
            // Review round 4: a title is free text, so it is kept as written (by design)
            'R4 title is free text' => '{"advisories":{"a/x-token":[{"title":"hunter2xyz"}]}}',
            // Review round 4: a full stop and the closing quote of the string around the rule
            'R4 rule before a full stop and the closing quote' => "['msg' => 'Rule \"password\" => \"required\".']",
            'R4 colon rule before a full stop and the closing quote' => "'Rule \"password\": \"required\".'",
            'R4 single-quoted rule before a full stop and the closing quote' => "\"Rule 'password' => 'required'.\"",
            'R4 rule before a full stop in a call' => "log('\"password\" => \"required\".')",
            '#345 inline alias' => '"tymon/jwt-auth": "dev-main as 1.0"',
            '#345 dev alias' => '"tymon/jwt-auth": "dev-master as 2.0.x-dev"',
            '#345 version alias' => '{"tymon/jwt-auth":"1.0.x-dev as 1.0.0"}',
            '#345 php array alias' => "'tymon/jwt-auth' => 'dev-develop as 1.2.3'",
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept) + [
            '#340 rule list before a secret' => ["'password' => ['required'], 'token' => 'hunter2xyz'", "'password' => ['required'], 'token' => '***'"],
            '#342 pretty-printed composer audit sample' => [self::composerAuditSample(true), str_replace("\n", ' ', self::composerAuditSample(true))],
            '#345 alias before a secret' => ['"tymon/jwt-auth": "dev-main as 1.0", "password": "hunter2xyz"', '"tymon/jwt-auth": "dev-main as 1.0", "password": "***"'],
        ];
    }

    /**
     * composer audit --format=json for two packages with advisories, an abandoned package
     * with a replacement and one without, compact or pretty-printed as Composer writes it.
     */
    private static function composerAuditSample(bool $pretty = false): string
    {
        $audit = [
            'advisories' => [
                'tymon/jwt-auth' => [[
                    'advisoryId' => 'PKSA-2wrf-1xmk-1pky', 'packageName' => 'tymon/jwt-auth', 'affectedVersions' => '>=1.0.0,<1.0.2',
                    'title' => 'Signature verification bypass', 'cve' => 'CVE-2024-12345', 'link' => 'https://github.com/advisories/GHSA-2wrf-9xmh-3pqv',
                    'reportedAt' => '2024-01-02T03:04:05+00:00', 'sources' => [['name' => 'GitHub', 'remoteId' => 'GHSA-abcd-efgh-ijkl']], 'severity' => 'high',
                ]],
                'league/oauth2-server-auth' => [[
                    'advisoryId' => 'PKSA-y3bz-4rgv-8xq1', 'packageName' => 'league/oauth2-server-auth', 'affectedVersions' => '<8.3.2',
                    'title' => 'Private key exposed in logs', 'cve' => null, 'link' => 'https://github.com/FriendsOfPHP/security-advisories/blob/master/league/oauth2-server-auth/2023-06-07.yaml',
                    'reportedAt' => '2023-06-07T08:09:10+00:00', 'sources' => [['name' => 'GitHub', 'remoteId' => 'GHSA-mnop-qrst-uvwx'], ['name' => 'FriendsOfPHP/security-advisories', 'remoteId' => 'league/oauth2-server-auth/CVE.yaml']], 'severity' => 'medium',
                ]],
            ],
            'abandoned' => ['tymon/jwt-auth' => 'php-open-source-saver/jwt-auth', 'acme/legacy-token' => null],
        ];

        return (string) json_encode($audit, JSON_UNESCAPED_SLASHES | ($pretty ? JSON_PRETTY_PRINT : 0));
    }

    #[DataProvider('ruleListAuditMapAndAliasRows')]
    public function testKeepsARuleListAnAuditMapAndAnInlineAlias(string $input, string $expected): void
    {
        // The composer audit samples are longer than the 1000 bytes the other groups allow.
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 4000));
    }

    /**
     * Secrets in the positions the #340, #342 and #345 guards read: the output is the same as before them.
     *
     * @return array<string, array{string, string}>
     */
    public static function ruleListAuditMapAndAliasControls(): array
    {
        return [
            // #340: one element that is no rule hides the whole list, as before
            '#340 secret alone in a list' => ["'password' => ['hunter2xyz']", "'password' => ['***']"],
            '#340 secret after a rule' => ["'password' => ['required', 'hunter2xyz']", "'password' => ['***', '***']"],
            '#340 json secret alone in a list' => ['{"password":["hunter2xyz"]}', '{"password":["***"]}'],
            '#340 custom guard' => ["'password' => ['required', 'current_password:admin']", "'password' => ['***', '***']"],
            '#340 json secret' => ['{"password":"hunter2xyz"}', '{"password":"***"}'],
            '#340 plain secret' => ['password=hunter2xyz', 'password=***'],
            '#340 rule glued to a word' => ["'password' => ['required', 'stringhunter']", "'password' => ['***', '***']"],
            '#340 mismatched quotes' => ["'password' => ['required', \"string']", "'password' => ['***', \"***"],
            '#340 missing comma' => ["'password' => ['required' 'string']", "'password' => ['***' '***']"],
            '#340 unterminated list' => ["'password' => ['required', 'string'", "'password' => ['***', '***'"],
            '#340 equals form' => ["password=['required']", "password=['***']"],
            '#340 bare colon form' => ["password: ['required', 'string']", "password: ['***', '***']"],
            // #342
            // Review round 2: outside composer audit's "abandoned" and "advisories" maps, as before
            // Review round 3, F1: a joined literal that is a key is read as one, as before
            'R3 joined key after a constraint' => ['"tymon/jwt-auth": "^2.0" . "password": "hunter2xyz"', '"tymon/jwt-auth": "^2.0" . "password": "***"'],
            'R3 joined php key after a constraint' => ["'x/api-token' => '^2.0' . 'password' => 'hunter2xyz'", "'x/api-token' => '^2.0' . 'password' => '***'"],
            'R3 joined secret key after a constraint' => ['Package "tymon/jwt-auth": "^2.0" . "secret": "hunter2xyz"', 'Package "tymon/jwt-auth": "^2.0" . "secret": "***"'],
            'R3 joined literal after a constraint' => ["'vendor/x-token' => '^2.0' . 'hunter2xyz'", "'vendor/x-token' => '***' . '***'"],
            // Review round 3, F2b: a section is trusted only as a member of an outermost object
            'R3 advisories under a password' => ['{"password":{"advisories":{"tymon/jwt-auth":[{"title":"hunter2xyz"}]}}}', '{"password":{"advisories":{"tymon/jwt-auth":[{"title":"***"}]}}}'],
            'R3 advisories under a bare password' => ['password: {"advisories":{"x/y-token":[{"title":"hunter2xyz"}]}}', 'password: {"advisories":{"x/y-token":[{"title":"***"}]}}'],
            'R3 abandoned under a password' => ['{"password":{"abandoned":{"tymon/jwt-auth":"hunter2/xyz"}}}', '{"password":{"abandoned":{"tymon/jwt-auth":"***"}}}'],
            'R3 advisories after another member' => ['{"x":1,"advisories":{"tymon/jwt-auth":[{"title":"hunter2xyz"}]}}', '{"x":1,"advisories":{"tymon/jwt-auth":[{"title":"***"}]}}'],
            'R3 advisories in a list' => ['[{"advisories":{"tymon/jwt-auth":[{"title":"hunter2xyz"}]}}]', '[{"advisories":{"tymon/jwt-auth":[{"title":"***"}]}}]'],
            'R3 advisories after a colon' => ['Audit: {"advisories":{"tymon/jwt-auth":[{"title":"hunter2xyz"}]}}', 'Audit: {"advisories":{"tymon/jwt-auth":[{"title":"***"}]}}'],
            // Review round 3, F3: a rule string or list with a literal joined to it
            'R3 coloured rule with a joined literal' => ["\e[1mpassword\e[0m => 'required' . 'hunter2xyz', password=>['required']", "password => '***' . '***', password=>['***']"],
            'R3 rule with a joined literal' => ["'password' => 'required' . 'hunter2xyz'", "'password' => '***' . '***'"],
            // The list is no longer kept; the literal after it is shown on master too.
            'R3 rule list with a joined literal' => ["'password' => ['required'] . 'hunter2xyz'", "'password' => ['***'] . 'hunter2xyz'"],
            'R3 rule before a joined key' => ["'password' => 'required' . 'password' => 'hunter2xyz'", "'password' => 'required' . 'password' => '***'"],
            // Review round 3, R1: an unquoted key with "=>" glued to the list, as before
            'R3 glued arrow' => ["password=>['required','string']", "password=>['***','***']"],
            'R3 glued arrow after pwd' => ["pwd=>['required']", "pwd=>['***']"],
            'R3 glued arrow after another key' => ["token=abc password=>['required','string']", "token=*** password=>['***','***']"],
            'R3 spaced key and glued list' => ["password =>['required']", "password =>['***']"],
            'R5 link with a token-like segment' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://x.com/abc123def456"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R5 link with a fragment' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://x.com/r#abc123def456"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R5 link with a query' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://x.com/r?X-Amz-Signature=abc123def456"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R5 link to a host without a dot' => ['{"advisories":{"tymon/jwt-auth":[{"link":"http://hunter2xyz"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R5 link with a port' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://hunter2xyz:abc123def456/x"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R5 json-escaped link with a token-like segment' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https:\\/\\/x.com\\/abc123def456"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R5 advisory id of six groups' => ['{"advisories":{"tymon/jwt-auth":[{"advisoryId":"PKSA-hunt-er2x-yzab-c123-def4-56"}]}}', '{"advisories":{"tymon/jwt-auth":[{"advisoryId":"***"}]}}'],
            'R5 advisory id of seven groups' => ['{"advisories":{"tymon/jwt-auth":[{"advisoryId":"PKSA-2wrf-dead-beef-cafe-babe-1234"}]}}', '{"advisories":{"tymon/jwt-auth":[{"advisoryId":"***"}]}}'],
            'R5 cve with a long number' => ['{"advisories":{"tymon/jwt-auth":[{"cve":"CVE-2024-1234567890123"}]}}', '{"advisories":{"tymon/jwt-auth":[{"cve":"***"}]}}'],
            'R6 link 1' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 2' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/glpat' . '-xY12abCD34efGH56ijKL"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 3' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/AIza' . 'SyA-1234567890abcdefghijklmnopqrstu"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 4' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://discord.com/api/webhooks/' . '123456789012345678/AbCdEfGh-IjKlMnOp_QrStUvWx1234567890abcdefghijklmnop"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 5' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/npm' . '_AbCdEf1234567890AbCdEf1234567890abcd"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 6' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/shpat' . '_0123456789abcdef0123456789abcdef"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 7' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/SG' . '.abcdefghijklmnop.qrstuvwxyz0123456789"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 8' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/ghp_abcdef123456"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 9' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https:\\/\\/example.com\\/ghp_abcdef123456"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 10' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/abc123-def456-ghi789-jkl012"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 11' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/hunter2xyz"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 12' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/deadbeefcafebabefeedface"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 13' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/token/supersecretvalue"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 14' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://a1b2c3d4e5f6a7b8c9d0.ngrok.io/x"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 link 15' => ['{"advisories":{"tymon/jwt-auth":[{"link":"https://example.com/s/a1b2c3d4-e5f6-a7b8-c9d0-e1f2a3b4c5d6"}]}}', '{"advisories":{"tymon/jwt-auth":[{"link":"***"}]}}'],
            'R6 GHSA id outside GitHub\'s alphabet' => ['{"advisories":{"tymon/jwt-auth":[{"advisoryId":"GHSA-sk11-ve12-ab34"}]}}', '{"advisories":{"tymon/jwt-auth":[{"advisoryId":"***"}]}}'],
            // Review round 4: each advisory field but the title has Composer's own shape
            'R4 advisory fields of no shape' => ['{"advisories":{"a/x-token":[{"cve":"hunter2xyz","reportedAt":"hunter2xyz2","severity":"hunter2xyz3","affectedVersions":"hunter2xyz4","packageName":"hunter2xyz5"}]}}',
                '{"advisories":{"a/x-token":[{"cve":"***","reportedAt":"***","severity":"***","affectedVersions":"***","packageName":"***"}]}}'],
            'R4 advisory id of no shape' => ['{"advisories":{"a/x-token":[{"advisoryId":"hunter2xyz"}]}}', '{"advisories":{"a/x-token":[{"advisoryId":"***"}]}}'],
            'R4 link with credentials' => ['{"advisories":{"a/x-token":[{"link":"https://u:hunter2xyz@x.io"}]}}', '{"advisories":{"a/x-token":[{"link":"***"}]}}'],
            'R4 link that is no URL' => ['{"advisories":{"a/x-token":[{"link":"hunter2xyz"}]}}', '{"advisories":{"a/x-token":[{"link":"***"}]}}'],
            'R4 cve after a dash' => ['password - {"advisories":{"a/x-token":[{"cve":"hunter2xyz"}]}}', 'password - {"advisories":{"a/x-token":[{"cve":"***"}]}}'],
            'R4 cve after a semicolon' => ['password; {"advisories":{"a/x-token":[{"cve":"hunter2xyz"}]}}', 'password; {"advisories":{"a/x-token":[{"cve":"***"}]}}'],
            'R4 cve on the next line' => ["password\n".'{"advisories":{"a/x-token":[{"cve":"hunter2xyz"}]}}', 'password {"advisories":{"a/x-token":[{"cve":"***"}]}}'],
            'R4 cve after prose' => ['Audit {"advisories":{"a/x-token":[{"cve":"hunter2xyz"}]}}', 'Audit {"advisories":{"a/x-token":[{"cve":"***"}]}}'],
            'R4 title beside a field of no shape' => ['{"advisories":{"a/x-token":[{"title":"x","severity":"hunter2xyz"}]}}', '{"advisories":{"a/x-token":[{"title":"***","severity":"***"}]}}'],
            // Review round 4: a real joined literal is still read as one
            'R4 rule, full stop and a joined literal' => ["'password' => 'required'. 'hunter2xyz'", "'password' => '***'. '***'"],
            'R4 rule, full stop and a joined literal with a blank' => ["'password' => 'required'.' hunter2xyz'", "'password' => '***'.'***'"],
            'R4 alias with a joined literal' => ['"a/x-token": "dev-main as 1.0" . "hunter2xyz"', '"a/x-token": "***" . "***"'],
            // Review round 4 fuzz: an id that only starts like Composer's, and a run of joined literals ending in a key
            'R4 advisory id with a long group' => ['{"advisories":{"a/x-token":[{"advisoryId":"PKSA-hunter2xyz"}]}}', '{"advisories":{"a/x-token":[{"advisoryId":"***"}]}}'],
            'R4 joined run ending in a key' => ['"password": "required". \'Done\' . \'password\' => \'hunter2xyz\'', '"password": "required". \'Done\' . \'password\' => \'***\''],
            // Stays redacted: keeping it would also keep 'required'. 'hunter2xyz'
            'R4 rule, full stop and a joined word' => ["'password' => 'required'. 'Done'", "'password' => '***'. '***'"],
            'R2 audit map under a stripe secret' => ['{"myapp/stripe-secret":{"live":"hunter2xyz"}}', '{"myapp/stripe-secret":{"live":"***"}}'],
            'R2 audit map under a github token' => ['{"config/github-token": {"github.com": "hunter2xyz"}}', '{"config/github-token": {"github.com": "***"}}'],
            'R2 audit list under a deploy password' => ['Config: {"acme/deploy-password": [{"host": "prod", "value": "hunter2xyz"}]}', 'Config: {"acme/deploy-password": [{"host": "***", "value": "***"}]}'],
            'R2 escape in an audit map' => ["{\"a/x-token\":{\"k\":\"\e[0mhunter2xyz\"}}", '{"a/x-token":{"k":"***"}}'],
            'R2 text after an audit map' => ['[{"a/x-token":{"k":"hunter2xyz"}}x]', '[{"a/x-token":{"k":"***"}}x]'],
            'R2 php package value' => ["'a/x-token' => 'b/hunter2xyz'", "'a/x-token' => '***'"],
            'R2 single-quoted package value' => ['"a/x-token": \'b/hunter2xyz\'', '"a/x-token": \'***\''],
            'R2 json-escaped package value' => ['\\"a/x-token\\": \\"b/hunter2xyz\\"', '\\"a/x-token\\": \\"***\\"'],
            'R2 dumped package value' => ['string(10) "a/x-token": "b/hunter2xyz"', 'string(10) "a/x-token": "***"'],
            'R2 package value after equals' => ['"a/x-token" = "b/hunter2xyz"', '"a/x-token" = "***"'],
            'R2 package-shaped secret' => ['{"myapp/db-password":"hunter2/xyz"}', '{"myapp/db-password":"***"}'],
            'R2 concatenation after a package value' => ["'a/x-token' => 'b/c' . 'hunter2xyz'", "'a/x-token' => '***' . '***'"],
            'R2 concatenation without a space' => ["'a/x-token' => 'b/c' .'hunter2xyz'", "'a/x-token' => '***' .'***'"],
            'R2 concatenation of a double-quoted string' => ["'a/x-token' => 'b/c' . \"hunter2xyz\"", "'a/x-token' => '***' . \"***\""],
            'R2 concatenation in an abandoned map' => ['{"abandoned":{"a/x-token":"b/c" . "hunter2xyz"}}', '{"abandoned":{"a/x-token":"***" . "***"}}'],
            'R2 abandoned entry beside one that does not fit' => ['{"abandoned":{"x":1,"a/x-token":"b/c"}}', '{"abandoned":{"x":1,"a/x-token":"***"}}'],
            'R2 abandoned map nested deeper' => ['{"abandoned":{"a":{"a/x-token":"b/c"}}}', '{"abandoned":{"a":{"a/x-token":"***"}}}'],
            'R2 abandoned map JSON-escaped' => ['{\\"abandoned\\":{\\"a/x-token\\":\\"b/c\\"}}', '{\\"abandoned\\":{\\"a/x-token\\":\\"***\\"}}'],
            'R2 advisory field outside the schema' => ['{"advisories":{"a/x-token":[{"title":"x","password":"hunter2xyz"}]}}', '{"advisories":{"a/x-token":[{"title":"***","password":"***"}]}}'],
            'R2 advisory with an unknown field' => ['{"advisories":{"a/x-token":[{"title":"x","value":"hunter2xyz"}]}}', '{"advisories":{"a/x-token":[{"title":"***","value":"***"}]}}'],
            'R2 text after an advisory list' => ['{"advisories":{"a/x-token":[{"title":"hunter2xyz"}]x}}', '{"advisories":{"a/x-token":[{"title":"***"}]x}}'],
            'R2 escape in an advisory' => ["{\"advisories\":{\"a/x-token\":[{\"title\":\"\e[0mhunter2xyz\"}]}}", '{"advisories":{"a/x-token":[{"title":"***"}]}}'],
            'R2 advisory list under an abandoned key' => ['{"abandoned":{"a/x-token":[{"title":"hunter2xyz"}]}}', '{"abandoned":{"a/x-token":[{"title":"***"}]}}'],
            'R2 replacement under an advisories key' => ['{"advisories":{"a/x-token":"b/hunter2xyz"}}', '{"advisories":{"a/x-token":"***"}}'],
            '#342 vendor token package' => ['"vendor/jwt-token": "hunter2xyz"', '"vendor/jwt-token": "***"'],
            '#342 abandoned secret' => ['{"abandoned":{"tymon/jwt-auth":"hunter2xyz"}}', '{"abandoned":{"tymon/jwt-auth":"***"}}'],
            '#342 upper-case replacement' => ['"vendor/jwt-auth": "Hunter/2xyz"', '"vendor/jwt-auth": "***"'],
            '#342 two slashes' => ['"vendor/jwt-auth": "a/b/c"', '"vendor/jwt-auth": "***"'],
            '#342 trailing slash' => ['"vendor/jwt-auth": "hunter2/"', '"vendor/jwt-auth": "***"'],
            '#342 path key with a replacement' => ['{"db/password": "a/b"}', '{"db/password": "***"}'],
            '#342 package name before a separator is the next key' => ['"a/x-token" => "vendor/jwt-auth" => "password": "hunter2xyz"', '"a/x-token" => "***" => "password": "***"'],
            '#342 string in the list' => ['{"tymon/jwt-auth":["hunter2xyz"]}', '{"tymon/jwt-auth":["***"]}'],
            '#342 string after an object' => ['{"tymon/jwt-auth":[{"a":"b"},"hunter2xyz"]}', '{"tymon/jwt-auth":[{"a":"***"},"***"]}'],
            '#342 inner password' => ['{"tymon/jwt-auth":[{"password":"hunter2xyz"}]}', '{"tymon/jwt-auth":[{"password":"***"}]}'],
            '#342 bare word in the list' => ['{"tymon/jwt-auth":[hunter2xyz]}', '{"tymon/jwt-auth":[***]}'],
            '#342 string without a key' => ['{"tymon/jwt-auth":{"x":"a","hunter2xyz"}}', '{"tymon/jwt-auth":{"x":"***","***"}}'],
            '#342 path key with a map' => ['{"db/password":[{"a":"hunter2xyz"}]}', '{"db/password":[{"a":"***"}]}'],
            '#342 unterminated map' => ['{"tymon/jwt-auth":[{"a":"hunter2xyz"}', '{"tymon/jwt-auth":[{"a":"***"}'],
            '#342 single-quoted map' => ["{\"tymon/jwt-auth\":[{'a':'hunter2xyz'}]}", "{\"tymon/jwt-auth\":[{'a':'***'}]}"],
            '#342 two values for a key' => ['{"tymon/jwt-auth":{"a":"b":"hunter2xyz"}}', '{"tymon/jwt-auth":{"a":"b":"***"}}'],
            // #345
            '#345 secret as the branch' => ['"tymon/jwt-auth": "hunter2xyz as 1.0"', '"tymon/jwt-auth": "***"'],
            '#345 secret as the alias' => ['"tymon/jwt-auth": "dev-main as hunter2xyz"', '"tymon/jwt-auth": "***"'],
            '#345 word after the alias' => ['"tymon/jwt-auth": "dev-main as 1.0 hunter2xyz"', '"tymon/jwt-auth": "***"'],
            '#345 upper-case as' => ['"tymon/jwt-auth": "dev-main AS 1.0"', '"tymon/jwt-auth": "***"'],
            '#345 other branch' => ['"tymon/jwt-auth": "dev-feature-x as 1.0"', '"tymon/jwt-auth": "***"'],
            '#345 two aliases' => ['"tymon/jwt-auth": "dev-main as 1.0 as 2.0"', '"tymon/jwt-auth": "***"'],
            '#345 digits as the alias' => ['"tymon/jwt-auth": "dev-main as 48151623"', '"tymon/jwt-auth": "***"'],
            '#345 constraint as the alias' => ['"tymon/jwt-auth": "dev-main as ^1.0 || 2.0"', '"tymon/jwt-auth": "***"'],
            'R2 concatenation after an alias' => ['"vendor/jwt-auth": "dev-main as 1.0" . "hunter2xyz"', '"vendor/jwt-auth": "***" . "***"'],
            'R2 concatenation after a constraint (shown on master)' => ["'vendor/jwt-auth' => '^2.0' . 'hunter2xyz'", "'vendor/jwt-auth' => '***' . '***'"],
            '#345 alias under a path key' => ['"db/password": "dev-main as 1.0"', '"db/password": "***"'],
        ];
    }

    #[DataProvider('ruleListAuditMapAndAliasControls')]
    public function testStillRedactsRuleListAuditMapAndAliasControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * A key inside a string of an advisory the #342 guard keeps is still read as a key:
     * its value is hidden.
     */
    public function testKeyInsideAStringOfAKeptAdvisoryIsStillRead(): void
    {
        $bs = chr(92);
        $input = '{"advisories":{"tymon/jwt-auth":[{"title":"'.$bs.'"c/d-auth'.$bs.'": [hunter2xyz]"}]}}';

        $this->assertStringNotContainsString('hunter2xyz', MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Runs that the #340, #342 and #345 guards read at each step.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function ruleListAuditMapAndAliasRuns(): array
    {
        return [
            'long rule list' => ["'password' => [", "'required', ", ']'],
            'long rule list ending in a secret' => ["'password' => [", "'required', ", "'hunter2zz']"],
            'many rule lists' => ['', "'password' => ['required', 'string'], ", ''],
            'long abandoned map' => ['{"abandoned":{', '"a/jwt-auth":"b/c-d",', '"z/y":null}}'],
            'long abandoned map ending in a secret' => ['{"abandoned":{', '"a/jwt-auth":"b/c-d",', '"z/x-token":"hunter2zz"}}'],
            'many abandoned maps' => ['', '{"abandoned":{"a/jwt-auth":"b/c"}} ', ''],
            'many aliases' => ['', '"a/jwt-auth": "dev-main as 1.0", ', ''],
            'long alias constraint' => ['"a/jwt-auth": "', '1.0 ', 'as 1.0"'],
            'long advisories map' => ['{"advisories":{', '"a/jwt-auth":[{"advisoryId":"P","sources":[{"name":"G","remoteId":"x"}]}],', '"z/y":[{"cve":null}]}}'],
            'long advisory list' => ['{"advisories":{"a/jwt-auth":[', '{"title":"x","cve":null},', '{"title":"y"}]}}'],
            'long advisory list ending badly' => ['{"advisories":{"a/jwt-auth":[', '{"title":"x","cve":null},', '{"value":"hunter2zz"}]}}'],
            'nested sections' => ['', '{"advisories":{"abandoned":', '1'],
            'long joined run after a rule' => ["'password' => 'required'", " . 'x'", " . 'hunter2zz'"],
            'many rules before a full stop and the closing quote' => ['', "['msg' => 'Rule \"password\" => \"required\".'] ", ''],
            'many joined keys after a constraint' => ['', "'a/x-token' => '^2.0' . 'password' => 'x', ", ''],
            'many rules with a joined literal' => ['', "'password' => 'required' . 'x', ", ''],
            'many glued arrows' => ['', "password=>['required','string'] ", ''],
            'many audit objects' => ['', 'a {"advisories":{"x/y-auth":[{"title":"t"}]}, "abandoned":{"x/y-auth":null}} ', ''],
            'long blanks before a brace' => ['a', ' ', '{"advisories":{}}'],
            'many sections in values' => ['', '{"password":{"advisories":{"x/y-auth":[{"title":"hunter2zz"}]}}} ', ''],
            'nested package keys' => ['', '{"a/jwt-auth":', '1'],
            'long string in an advisory' => ['{"advisories":{"a/jwt-auth":[{"title":"', 'x'.chr(92).'"', '"}]}}'],
            // #360, #361
            'long rule object list' => ["'password' => [", "'required', Password::min(8)->letters(), ", ']'],
            // A list with a call in it ends at its '(' on master, so a secret after the call is not
            // the value (shown on master, see ruleObjectAndEscapedListControls()): this run ends in a
            // rule object the guard rejects, read once.
            'long rule object list ending in a long number' => ["'password' => array(", "'required', new Password(8), ", 'Password::min(48151623))'],
            'many array-form rule lists' => ['', "'password' => array('required', Password::defaults()), ", ''],
            'long escaped rule list' => ['{'.chr(92).'"password'.chr(92).'":[', chr(92).'"required'.chr(92).'",', chr(92).'"string'.chr(92).'"]}'],
            'long escaped list ending in a secret' => ['{'.chr(92).'"password'.chr(92).'":[', chr(92).'"required'.chr(92).'",', chr(92).'"hunter2zz'.chr(92).'"]}'],
            'long rule object chain' => ["'password' => [Password::defaults()", '->letters()', ']'],
            'long escaped string with double-encoded quotes' => ['{'.chr(92).'"password'.chr(92).'":['.chr(92).'"', 'a'.str_repeat(chr(92), 3).'"', chr(92).'"]}'],
            'long escaped list ending in a bare word' => ['{'.chr(92).'"password'.chr(92).'":[', chr(92).'"a'.chr(92).'",', 'hunter2zz]}'],
            // #367-#372
            'long regex body' => ["'password' => ['required', 'regex:/[", 'a', "]/']"],
            'long regex body without its closing quote' => ["'password' => 'regex:/[", 'a', 'hunter2zz'],
            'long plain regex body' => ["'password' => 'regex:/", 'a', "hunter2zz/'"],
            'long regex body of escapes' => ["'password' => 'regex:/", chr(92).'d', "/'"],
            'many regex rules' => ['', "'password' => 'regex:/^[a-z]+$/', ", ''],
            'many new passwords without parentheses' => ['', "'password' => ['required', new Password], ", ''],
            'long rule object chain with named arguments' => ["'password' => [Password::defaults()", '->uncompromised(threshold: 3)', ']'],
            'many coloured rule lists' => ['', "'password' => array(\e[31m'required'\e[0m, 'string'), ", ''],
            'long coloured rule list' => ["'password' => [", "\e[1m'required'\e[22m, ", ']'],
            'long escaped list of numbers' => ['{'.chr(92).'"password'.chr(92).'":['.chr(92).'"x'.chr(92).'"', ',481', ']}'],
            'long list with brackets in strings' => ["'password' => [", "'a[b]', ", "'hunter2zz']"],
            'long list of unterminated quotes' => ["'password' => [", '"a'.chr(92), "hunter2zz]"],
            'long quoted string list with brackets' => ["'password' => [", "'a[b]', ", "'hunter2zz']"],
            // Falls back to the previous reading at the end, after reading the list once.
            'long quoted string list ending in an arrow' => ["'password' => [", "'a[b]', ", "'b' => 1]"],
            'many escaped values with tails' => ['', '{'.chr(92).'"password'.chr(92).'":'.chr(92).'"a'.chr(92).'"b'.chr(92).'" . '.chr(92).'"c'.chr(92).'" == d} ', ''],
        ];
    }

    #[DataProvider('ruleListAuditMapAndAliasRuns')]
    public function testRuleListAuditMapAndAliasRunsScaleLinearly(string $before, string $unit, string $after): void
    {
        $build = static fn (int $bytes): string => $before.str_repeat($unit, intdiv($bytes, strlen($unit))).$after;

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertStringNotContainsString('hunter2zz', $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    // ---------------------------------------------------------------------
    // #360, #361: a rule list holding a Password rule object or written with
    // array( ... ), and a JSON-escaped list under a secret key
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function ruleObjectAndEscapedListRows(): array
    {
        $bs = chr(92);
        $escaped = static fn (string ...$entries): string => '{'.$bs.'"password'.$bs.'":['.implode(',', array_map(static fn (string $entry): string => $bs.'"'.$entry.$bs.'"', $entries)).']}';

        $kept = [
            '#360 password defaults' => "'password' => ['required', Password::defaults()]",
            '#360 password min after rules' => "'password' => ['required', 'string', Password::min(8)]",
            '#360 new password' => "\"password\" => ['required', new Password(8)]",
            '#360 array form' => "'password' => array('required', 'string')",
            '#360 chained password rule' => "'password' => ['required', Password::min(8)->mixedCase()->uncompromised()]",
            'R2 chain of Password API methods alone' => "'password' => [Password::min(8)->mixedCase()->uncompromised()]",
            '#360 rule object alone' => "'password' => [Password::defaults()]",
            '#360 rule object first' => "'password' => [Password::min(12), 'confirmed']",
            '#360 array form with a rule object' => "'password' => array('required', Password::defaults())",
            '#360 fully qualified rule object' => "'password' => ['required', ".$bs.'Illuminate'.$bs.'Validation'.$bs.'Rules'.$bs.'Password::defaults()]',
            '#360 rule object with a trailing comma' => "'password' => ['required', Password::defaults(),]",
            '#360 spaced array form' => "'password' => array ( 'required' , 'string' )",
            '#360 in a validate call' => "\$request->validate(['password' => ['required', Password::min(8)->letters()]]);",
            '#361 escaped rule list' => $escaped('required', 'string'),
            '#361 escaped single rule' => $escaped('required'),
            '#361 escaped rule list in a string' => '"'.$escaped('required', 'confirmed').'"',
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept) + [
            '#360 rule object list before a secret' => ["'password' => ['required', Password::min(8)], 'token' => 'hunter2xyz'", "'password' => ['required', Password::min(8)], 'token' => '***'"],
            '#360 array form before a secret' => ["'password' => array('required', 'string'), 'token' => 'hunter2xyz'", "'password' => array('required', 'string'), 'token' => '***'"],
            '#361 escaped secrets' => [$escaped('hunter2xyz', 'abc123def'), str_replace(['hunter2xyz', 'abc123def'], '***', $escaped('hunter2xyz', 'abc123def'))],
            '#361 escaped rule and secret' => [$escaped('required', 'hunter2xyz'), str_replace(['required', 'hunter2xyz'], '***', $escaped('required', 'hunter2xyz'))],
            '#361 escaped secret alone' => [$escaped('hunter2xyz'), str_replace('hunter2xyz', '***', $escaped('hunter2xyz'))],
            '#361 escaped secrets before more text' => [$escaped('hunter2xyz', 'abc123def').' done', str_replace(['hunter2xyz', 'abc123def'], '***', $escaped('hunter2xyz', 'abc123def')).' done'],
        ];
    }

    #[DataProvider('ruleObjectAndEscapedListRows')]
    public function testKeepsARuleObjectListAndAnEscapedRuleList(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets in the positions the #360 and #361 guards read. "(shown on master)": a
     * list with a call in it ends at its '(' as before, so what follows is not read as
     * the value; the output is master's, not made worse.
     *
     * @return array<string, array{string, string}>
     */
    public static function ruleObjectAndEscapedListControls(): array
    {
        $bs = chr(92);

        return [
            '#360 array form with a secret' => ["'password' => array('required', 'hunter2xyz')", "'password' => array('***', '***')"],
            '#360 secret before a rule object' => ["'password' => ['hunter2xyz', Password::defaults()]", "'password' => ['***', Password::defaults()]"],
            '#360 rule object with a long number' => ["'password' => [Password::min(48151623)]", "'password' => [***(48151623)]"],
            'R2 static method outside the Password API' => ["'password' => [Password::abc123def456()]", "'password' => [***()]"],
            'R2 chained method outside the Password API' => ["'password' => [Password::min(8)->abc123def456()]", "'password' => [***(8)->abc123def456()]"],
            '#360 rule object glued arrow' => ["password=>['required', Password::defaults()]", "password=>['***', Password::defaults()]"],
            '#360 rule object bare colon form' => ["password: ['required', Password::defaults()]", "password: ['***', Password::defaults()]"],
            '#360 other class' => ["'password' => ['required', Hunter2xyz::defaults()]", "'password' => ['***', Hunter2xyz::defaults()]"],
            '#360 rule in with a string (shown on master)' => ["'password' => ['required', Rule::in(['hunter2xyz'])]", "'password' => ['***', Rule::in(['hunter2xyz'])]"],
            '#360 rule object with a string (shown on master)' => ["'password' => [Password::min('hunter2xyz')]", "'password' => [***('hunter2xyz')]"],
            '#360 new rule object with a string (shown on master)' => ["'password' => ['required', new Password('hunter2xyz')]", "'password' => ['***', new Password('hunter2xyz')]"],
            '#360 chained call with a string (shown on master)' => ["'password' => ['required', Password::min(8)->rules('hunter2xyz')]", "'password' => ['***', Password::min(8)->rules('hunter2xyz')]"],
            '#360 chained call with a word (shown on master)' => ["'password' => ['required', Password::min(8)->max(hunter2xyz)]", "'password' => ['***', Password::min(8)->max(hunter2xyz)]"],
            '#360 rule object with a variable (shown on master)' => ["'password' => ['required', Password::min(\$hunter2xyz)]", "'password' => ['***', Password::min(\$hunter2xyz)]"],
            '#360 secret after a rule object (shown on master)' => ["'password' => ['required', Password::defaults(), 'hunter2xyz']", "'password' => ['***', Password::defaults(), 'hunter2xyz']"],
            '#360 bare secret after a rule object (shown on master)' => ["'password' => ['required', Password::min(8), hunter2xyz]", "'password' => ['***', Password::min(8), hunter2xyz]"],
            '#360 joined literal after a list (shown on master)' => ["'password' => ['required'] . 'hunter2xyz'", "'password' => ['***'] . 'hunter2xyz'"],
            '#360 joined literal after an array form (shown on master)' => ["'password' => array('required', 'string') . 'hunter2xyz'", "'password' => array('***', '***') . 'hunter2xyz'"],
            '#360 joined literal after a rule object list (shown on master)' => ["'password' => ['required', Password::defaults()] . 'hunter2xyz'", "'password' => ['***', Password::defaults()] . 'hunter2xyz'"],
            '#361 escaped secret' => ['{'.$bs.'"password'.$bs.'":'.$bs.'"hunter2xyz'.$bs.'"}', '{'.$bs.'"password'.$bs.'":'.$bs.'"***'.$bs.'"}'],
            '#361 plain json secret in a list' => ['{"password":["hunter2xyz"]}', '{"password":["***"]}'],
            '#361 escaped literal joined after an escaped rule list' => ['{'.$bs.'"password'.$bs.'":['.$bs.'"required'.$bs.'"] . '.$bs.'"hunter2xyz'.$bs.'"}', '{'.$bs.'"password'.$bs.'":['.$bs.'"***'.$bs.'"] . '.$bs.'"hunter2xyz'.$bs.'"}'],
        ];
    }

    /**
     * Review round 1: a JSON-escaped string is read on its own only in a value that holds
     * nothing else but structure and bare JSON scalars, each then redacted on its own (A,
     * since #371), and a quote encoded twice (\\\" in the message) is text, not the
     * closing \" (B). The rest of each value is hidden as before.
     *
     * @return array<string, array{string, string}>
     */
    public static function escapedStringReviewControls(): array
    {
        $bs = chr(92);
        $q = $bs.'"';
        $dq = $bs.$bs.$q;

        return [
            'A number after an escaped string in an object' => ["{{$q}auth{$q}:{{$q}password{$q}:481516234,{$q}user{$q}:{$q}bob{$q}}}", "{{$q}auth{$q}:{{$q}***{$q}:***,{$q}***{$q}:{$q}***{$q}}}"],
            'A number under an escaped secret key' => ["{{$q}password{$q}:{{$q}password{$q}:481516234}}", "{{$q}password{$q}:{{$q}***{$q}:***}}"],
            'A number under an escaped key in a secret' => ["{{$q}token{$q}:{{$q}pin{$q}:481516234}}", "{{$q}token{$q}:{{$q}***{$q}:***}}"],
            'A escaped object under an arrow' => ["\"password\" => {{$q}password{$q}:481516234}", "\"password\" => {{$q}***{$q}:***}"],
            'A bare word in an escaped object under an arrow' => ["'api_key' => {{$q}password{$q}:Zq9sEcReT}", "'api_key' => {{$q}***"],
            'A number after an escaped string in a list' => ["{{$q}password{$q}:[{$q}x{$q},481516234]}", "{{$q}password{$q}:[{$q}***{$q},***]}"],
            'A literal and a number after an escaped string' => ["{{$q}password{$q}:[{$q}x{$q},true,481516234]}", "{{$q}password{$q}:[{$q}***{$q},***,***]}"],
            'A bare word after an escaped string, colon key' => ["token: [{$q}a{$q}, hunter2xyz]", "token: [{$q}***"],
            'A bare word after an escaped string, equals key' => ["password=[{$q}a{$q}, hunter2xyz]", "password=[{$q}***"],
            'A bare word between escaped strings' => ["{{$q}password{$q}:[{$q}x{$q} hunter2xyz {$q}y{$q}]}", "{{$q}password{$q}:[{$q}***}"],
            'A bare word after an escaped call argument' => ["'token' => md5('a', {$q}x{$q}, hunter2xyz)", "'token' => md5('***', {$q}***"],
            'A secret as an escaped key' => ["{{$q}password{$q}:{{$q}hunter2xyz{$q}:1}}", "{{$q}password{$q}:{{$q}***{$q}:***}}"],
            'A secret as an escaped key of a string' => ["{{$q}password{$q}:{{$q}hunter2xyz{$q}:{$q}a{$q}}}", "{{$q}password{$q}:{{$q}***{$q}:{$q}***{$q}}}"],
            'A bare word after an escaped string and a colon' => ["{{$q}password{$q}:[{$q}x{$q} : hunter2xyz]}", "{{$q}password{$q}:[{$q}***}"],
            'B double-encoded quote in an escaped entry' => ["{{$q}password{$q}:[{$q}hunter2{$dq}xyz98765{$q}]}", "{{$q}password{$q}:[{$q}***{$q}]}"],
            'B double-encoded quote before another entry' => ["{{$q}password{$q}:[{$q}p{$dq}q{$q},{$q}hunter2xyz{$q}]}", "{{$q}password{$q}:[{$q}***{$q},{$q}***{$q}]}"],
            'B double-encoded quote in an escaped object' => ["{{$q}password{$q}:{{$q}v{$q}:{$q}p{$dq} hunter2xyz{$q}}}", "{{$q}password{$q}:{{$q}***{$q}:{$q}***{$q}}}"],
            'B double-encoded quote in an escaped scalar (shown on master)' => ["{{$q}password{$q}:{$q}p{$dq} hunter2xyz{$q}}", "{{$q}password{$q}:{$q}***{$q}}"],
            'B double-encoded backslash before the closing quote' => ["{{$q}password{$q}:[{$q}hunter2{$bs}{$bs}{$bs}{$bs}{$q},{$q}abc123def{$q}]}", "{{$q}password{$q}:[{$q}***{$q},{$q}***{$q}]}"],
            'escaped secrets still redacted one by one' => ["{{$q}password{$q}:[{$q}hunter2xyz{$q},{$q}abc123def{$q}]}", "{{$q}password{$q}:[{$q}***{$q},{$q}***{$q}]}"],
        ];
    }

    #[DataProvider('escapedStringReviewControls')]
    public function testHidesWhatFollowsAnEscapedStringAndADoubleEncodedQuote(string $input, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        foreach (['hunter2xyz', '481516234', 'Zq9sEcReT', 'xyz98765', 'abc123def'] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }

        $this->assertSame($expected, $output);
    }

    #[DataProvider('ruleObjectAndEscapedListControls')]
    public function testStillRedactsRuleObjectAndEscapedListControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    // ---------------------------------------------------------------------
    // #367-#372: more Password rule object spellings, regex:, different: and
    // same: rules, a single JSON-escaped rule, scalars in a JSON-escaped list
    // and a coloured array( ... ) under a secret key
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function moreRuleShapeRows(): array
    {
        $bs = chr(92);
        $q = $bs.'"';
        $e = "\e";

        $kept = [
            '#367 new password without parentheses' => "'password' => ['required', new Password]",
            '#367 new password without parentheses first' => "'password' => [new Password, 'confirmed']",
            '#367 four-digit argument' => "'password' => ['required', Password::min(10)->max(1000)]",
            '#367 named argument' => "'password' => ['required', Password::defaults()->uncompromised(threshold: 3)]",
            '#367 named argument without a blank' => "'password' => ['required', Password::min(min:8)]",
            '#368 regex rule in a list' => "'password' => ['required', 'regex:/[a-z]/']",
            '#368 regex rule alone' => "'password' => 'regex:/[a-z]/'",
            '#368 not_regex rule' => "'password' => ['required', 'not_regex:/^[0-9]+$/']",
            '#368 regex rule with a hash delimiter and flags' => "'password' => ['required', 'regex:#[A-Z]#iu']",
            '#368 regex rule with a tilde delimiter' => "'password' => ['required', 'regex:~\\d~']",
            '#368 regex rule with an alternation' => "'password' => 'regex:/a|b/'",
            '#368 regex rule under a quoted json key' => '{"password":["required","regex:/[a-z]/"]}',
            '#368 escaped regex rule' => '{'.$q.'password'.$q.':['.$q.'required'.$q.','.$q.'regex:/[a-z]/'.$q.']}',
            '#369 different rule in a list' => "'password' => ['required', 'different:current_password']",
            '#369 different rule alone' => "'password' => 'different:current_password'",
            '#369 same rule' => "'password' => ['required', 'same:password_confirmation']",
            '#369 different rule in a pipe run' => "'password' => 'required|different:old_password|min:8'",
            '#369 same rule with a field name' => "'password' => 'same:username'",
            '#370 escaped single rule' => '{'.$q.'password'.$q.':'.$q.'required'.$q.'}',
            '#370 escaped pipe-joined rules' => '{'.$q.'password'.$q.':'.$q.'required|string'.$q.'}',
            '#370 escaped rule before another key' => '{'.$q.'password'.$q.':'.$q.'required'.$q.','.$q.'name'.$q.':'.$q.'string'.$q.'}',
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept) + [
            '#371 number after an escaped string in a list' => ['{'.$q.'password'.$q.':['.$q.'x'.$q.',481516234]}', '{'.$q.'password'.$q.':['.$q.'***'.$q.',***]}'],
            '#371 literal and number after an escaped string' => ['{'.$q.'password'.$q.':['.$q.'x'.$q.',true,481516234]}', '{'.$q.'password'.$q.':['.$q.'***'.$q.',***,***]}'],
            '#371 null and a decimal in an escaped list' => ['{'.$q.'password'.$q.':['.$q.'x'.$q.', null, -12.5e3]}', '{'.$q.'password'.$q.':['.$q.'***'.$q.', ***, ***]}'],
            '#372 coloured array form' => ["'password' => array({$e}[31m'required'{$e}[0m, 'string')", "'password' => array('required', 'string')"],
            '#372 coloured bracketed list' => ["'password' => [{$e}[1m'required'{$e}[22m, 'string']", "'password' => ['required', 'string']"],
        ];
    }

    #[DataProvider('moreRuleShapeRows')]
    public function testKeepsMoreRuleShapes(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Secrets in the positions the #367-#372 guards read.
     *
     * @return array<string, array{string, string}>
     */
    public static function moreRuleShapeControls(): array
    {
        $bs = chr(92);
        $q = $bs.'"';
        $e = "\e";

        return [
            'secret after rules' => ["'password' => ['required', 'hunter2xyz']", "'password' => ['***', '***']"],
            'secret alone' => ["'password' => 'hunter2xyz'", "'password' => '***'"],
            '#370 escaped secret' => ['{'.$q.'password'.$q.':'.$q.'hunter2xyz'.$q.'}', '{'.$q.'password'.$q.':'.$q.'***'.$q.'}'],
            '#370 escaped rule joined to a secret' => ['{'.$q.'password'.$q.':'.$q.'required|hunter2xyz'.$q.'}', '{'.$q.'password'.$q.':'.$q.'***'.$q.'}'],
            '#369 different with a secret' => ["'password' => 'different:hunter2xyz'", "'password' => '***'"],
            '#369 same with a secret' => ["'password' => ['required', 'same:hunter_two']", "'password' => ['***', '***']"],
            '#369 different with an upper-case field' => ["'password' => 'different:Password'", "'password' => '***'"],
            '#369 different with a longer field' => ["'password' => 'different:passwords'", "'password' => '***'"],
            '#368 regex with a plain word' => ["'password' => 'regex:hunter2xyz'", "'password' => '***'"],
            '#368 delimited regex with a plain word' => ["'password' => 'regex:/hunter2xyz/'", "'password' => '***'"],
            '#368 delimited regex with a plain word in a list' => ["'password' => ['required', 'regex:/hunter2xyz/']", "'password' => ['***', '***']"],
            '#368 regex with an unknown flag' => ["'password' => 'regex:/[a-z]/q'", "'password' => '***'"],
            '#368 regex with mismatched delimiters' => ["'password' => 'regex:/[a-z]#'", "'password' => '***'"],
            '#368 regex with text after its closing delimiter' => ["'password' => 'regex:/[a-z]/hunter2xyz'", "'password' => '***'"],
            '#368 regex in a pipe run beside a secret' => ["'password' => 'required|regex:/[a-z]/|hunter2xyz'", "'password' => '***'"],
            '#368 regex beside a secret, redacted whole' => ["'password' => ['x', 'regex:/[a-z]/']", "'password' => ['***', '***']"],
            '#368 bracket in a secret, redacted whole' => ["'password' => ['x', 'hunter[2]xyz']", "'password' => ['***', '***']"],
            '#367 new password before a secret' => ["'password' => ['required', new Password, 'hunter2xyz']", "'password' => ['***', new Password, '***']"],
            '#367 five-digit argument' => ["'password' => ['required', Password::min(48151)]", "'password' => ['***', Password::min(48151)]"],
            '#367 upper-case argument label' => ["'password' => ['required', Password::min(Hunter: 8)]", "'password' => ['***', Password::min(Hunter: 8)]"],
            '#367 label with a digit' => ["'password' => ['required', Password::min(hunter2: 8)]", "'password' => ['***', Password::min(hunter2: 8)]"],
            '#367 label with a string' => ["'password' => ['required', Password::min(min: 'hunter2xyz')]", "'password' => ['***', Password::min(min: 'hunter2xyz')]"],
            '#367 two arguments' => ["'password' => ['required', Password::min(8, 9)]", "'password' => ['***', Password::min(8, 9)]"],
            '#367 string argument (shown on master)' => ["'password' => [Password::min('hunter2xyz')]", "'password' => [***('hunter2xyz')]"],
            '#367 long number (shown on master)' => ["'password' => [Password::min(48151623)]", "'password' => [***(48151623)]"],
            '#371 bare word in an escaped list' => ['{'.$q.'password'.$q.':['.$q.'x'.$q.',hunter2xyz]}', '{'.$q.'password'.$q.':['.$q.'***}'],
            '#372 coloured secret in an array form' => ["'password' => array({$e}[31m'hunter2xyz'{$e}[0m, 'string')", "'password' => ***, 'string')"],
            '#372 coloured secret after a rule' => ["'password' => ['required', {$e}[31m'hunter2xyz'{$e}[0m]", "'password' => ['***', '***']"],
        ];
    }

    #[DataProvider('moreRuleShapeControls')]
    public function testStillRedactsMoreRuleShapeControls(string $input, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        foreach (['hunter2xyz', '481516234', 'hunter_two'] as $secret) {
            if (! str_contains($expected, $secret)) {
                $this->assertStringNotContainsString($secret, $output);
            }
        }

        $this->assertSame($expected, $output);
    }

    /**
     * Review round 2 of #367-#372: shapes around the guards, with the secret each must
     * keep hidden ('' where master shows it too) and the exact output (the previous
     * release's where it hid the secret).
     *
     * @return array<string, array{string, string, string}>
     */
    public static function moreRuleShapeReviewControls(): array
    {
        $bs = chr(92);
        $q = $bs.'"';

        return [
            'H1 escaped list before a plain key' => ['{"password":['.$q.'x'.$q.'],"token":"zz2secret"}', 'zz2secret', '{"password":['.$q.'***'.$q.'],"token":"***"}'],
            'H1 escaped list in an object before a plain key' => ['{"context":{"password":['.$q.'x'.$q.']},"api_key":"zz2secret"}', 'zz2secret', '{"context":{"password":['.$q.'***'.$q.']},"api_key":"***"}'],
            'H1 json in a json string' => ['{"data":"{'.$q.'password'.$q.':['.$q.'hunter2xyz'.$q.']}","user":"bob"}', 'hunter2xyz', '{"data":"{'.$q.'password'.$q.':['.$q.'***'.$q.']}","user":"bob"}'],
            'H2 backslash in a list string' => ['secret: ["C:'.$bs.$bs.'x"] user="bob" password: hunter2xyz', 'hunter2xyz', 'secret: ["***"] user="bob" password: ***'],
            'H2 backslash in regex strings' => ["token: ('not_regex:#{$bs}d#' , 'not_regex:#{$bs}d#'), token: zz4secret'", 'zz4secret', "token: ('***' , '***'), token: ***"],
            'M1 key inside a list after a quoted bracket' => ["token: ['a]', password: hunter2xyz]", 'hunter2xyz', "token: ['***', password: ***]"],
            'M1 key after an unclosed list' => ["'password' => [\"x]\", token: zz4secret", 'zz4secret', "'password' => [\"***\", token: ***"],
            'M1 keyed pair inside a list after a quoted bracket' => ["token: ['a]', user=bob password: hunter2xyz]", 'hunter2xyz', "token: ['***', user=bob password: ***]"],
            'M2 arrow after a bracket in a string' => ["'api_key' => ['hunter2xyz', 'https://x/?a[]=1', 'b' => 'c']", 'hunter2xyz', "'api_key' => ['***', '***[]=1', 'b' => 'c']"],
            'M2 arrow after a quoted bracket in json' => ['{"token":["abc123def456","x]","y"=>1]}', 'abc123def456', '{"token":["***","***","y"=>1]}'],
            'M2 arrow after a parenthesis in a string' => ["token: ('hunter2xyz', 'a(b)', 'x' => 1)", 'hunter2xyz', "token: ('***', '***(b)', 'x' => 1)"],
            '#368 escaped regex rule beside a secret' => ['{'.$q.'password'.$q.':['.$q.'regex:/[a-z]/'.$q.','.$q.'hunter2xyz'.$q.']}', 'hunter2xyz', '{'.$q.'password'.$q.':['.$q.'***'.$q.','.$q.'***'.$q.']}'],
            '#368 parenthesis in a secret' => ["'password' => ('x', 'hunter(2)xyz')", 'hunter2xyz', "'password' => ('***', '***')"],
            // The escaped rule is not kept before them; what follows is read as on master.
            '#370 escaped rule joined to an escaped literal (same as master)' => ['{'.$q.'password'.$q.':'.$q.'required'.$q.' . '.$q.'hunter2xyz'.$q.'}', '', '{'.$q.'password'.$q.':'.$q.'***'.$q.' . '.$q.'hunter2xyz'.$q.'}'],
            '#370 escaped rule glued to a word (same as master)' => ['{'.$q.'password'.$q.':'.$q.'required'.$q.'hunter2xyz'.$q.'}', '', '{'.$q.'password'.$q.':'.$q.'***'.$q.'hunter2xyz'.$q.'}'],
            '#370 escaped rule compared to a word (same as master)' => ["'password' => {$q}required{$q} == hunter2xyz", '', "'password' => {$q}***{$q} == hunter2xyz"],
            '#370 escaped rule compared to an escaped string (same as master)' => ["'password' => {$q}required{$q} !== {$q}hunter2xyz{$q}", '', "'password' => {$q}***{$q} !== {$q}hunter2xyz{$q}"],
            // Round 4: a secret key glued to an escaped value is still read as a key.
            'escaped value before a glued colon key' => ["token: {$q}x{$q}password: hunter2xyz", 'hunter2xyz', "token: {$q}***{$q}password: ***"],
            'escaped value before a glued arrow key' => ["token: {$q}x{$q}password => hunter2xyz", 'hunter2xyz', "token: {$q}***{$q}password => ***"],
            'escaped value before a glued key and an escaped secret' => ["token: {$q}x{$q}password: {$q}hunter2xyz{$q}", 'hunter2xyz', "token: {$q}***{$q}password: {$q}***{$q}"],
            'escaped value before a glued key, an escape and a comparison' => ["token: {$q}x{$q}password\e[0m == hunter2xyz", 'hunter2xyz', "token: {$q}***{$q}password == ***"],
            'escaped value before a glued quoted key and a comparison' => ["token: {$q}x{$q}password{$q} == a{$bs}hunter2xyz", 'hunter2xyz', "token: {$q}***{$q}password{$q} == ***"],
            // Round 4: under a quoted key a kept rule leaves a compared operand as on master.
            'quoted key, rule list compared (same as master)' => ["'password' => ['required'] == hunter2xyz", '', "'password' => ['required'] == hunter2xyz"],
            'quoted key, rule value compared (same as master)' => ["'password' => 'required' === 'hunter2xyz'", '', "'password' => 'required' === 'hunter2xyz'"],
            'json key, rule value compared (same as master)' => ['{"password":"required" == "hunter2xyz"}', '', '{"password":"required" == "hunter2xyz"}'],
            'quoted key, rule object compared (same as master)' => ["'password' => [new Password(8)] !== hunter2xyz", '', "'password' => [new Password(8)] !== hunter2xyz"],
            // Under an unquoted key the rule is not kept; the operand reads as on master.
            'unquoted key, rule list compared (operand shown on master)' => ["password => ['required'] == zz1secret", '', "password => ['***'] == zz1secret"],
        ];
    }

    #[DataProvider('moreRuleShapeReviewControls')]
    public function testHidesTheSecretAroundMoreRuleShapes(string $input, string $secret, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        if ($secret !== '') {
            $this->assertStringNotContainsString($secret, $output);
        }

        $this->assertSame($expected, $output);
    }

    /**
     * Review round 3 of #367-#372: an escape sequence or base-kept punctuation after a
     * JSON-escaped value, a comparison after a kept rule, and a named argument with no
     * number. Each row: input, the secret that must stay hidden ('' for none), and the
     * exact output or null where only the secret and escape residue are asserted.
     *
     * @return array<string, array{string, string, ?string}>
     */
    public static function moreRuleShapeRoundThreeControls(): array
    {
        $bs = chr(92);
        $q = $bs.'"';

        return [
            'escape after an escaped value' => ["password={$q}x{$q}\e[0mzz2secret", 'zz2secret', null],
            'escape after glued text' => ["password={$q}x{$q}x\e[0mzz2secret", 'zz2secret', null],
            'coloured secret after an escaped value' => ["password={$q}x{$q}\e[1mzz2secret\e[0m", 'zz2secret', null],
            'escape after a glued rule' => ["secret={$q}same:password_confirmation{$q}x\e[1mzz2secret", 'zz2secret', null],
            'osc after an escaped value' => ["password={$q}x{$q}\e]0;zz2secret\x07", 'zz2secret', null],
            'escape before a json pair' => ["password={$q}x{$q}\e[0m,{$q}user{$q}:{$q}bob{$q}", '', null],
            'comparison after a rule object list' => ["password => [Password::defaults()->uncompromised(threshold: 3) , 'same:password_confirmation'] == zz1secret", 'zz1secret', null],
            'comparison after a coloured rule list' => ["'token' => ['regex:~(x)~', \e[0m\"different:current_password\"]=={$q}zz1secret{$q}", 'zz1secret', null],
            'comparison after a rule value (same as master)' => ["'password' => 'required' != zz1secret", '', "'password' => 'required' != zz1secret"],
            'query pair after an escaped value' => ["password={$q}x{$q}&remember=1", '', "password={$q}***{$q}&remember=1"],
            'question mark after an escaped value' => ["password={$q}x{$q}?", '', "password={$q}***{$q}?"],
            'exclamation mark after an escaped value' => ["password={$q}x{$q}!", '', "password={$q}***{$q}!"],
            'pipe pair after an escaped value' => ["password: {$q}x{$q}|user=bob", '', "password: {$q}***{$q}|user=bob"],
            'slash between escaped values' => ["password: {$q}x{$q}/{$q}y{$q}", '', "password: {$q}***{$q}/{$q}y{$q}"],
            'comparison without blanks in an escaped object (same as master)' => ["{{$q}password{$q}:{$q}x{$q}=={$q}zz1secret{$q}}", '', "{{$q}password{$q}:{$q}***{$q}=={$q}zz1secret{$q}}"],
            'word glued to an escaped value' => ["password={$q}x{$q}zz2secret", 'zz2secret', "password={$q}***{$q}***"],
            'named argument without a number' => ["'password' => [Password::min(hunter:)]", 'hunter', "'password' => [***(hunter:)]"],
            'chained named argument without a number' => ["'password' => [Password::min(8)->max(hunter:)]", '', "'password' => [***(8)->max(hunter:)]"],
        ];
    }

    #[DataProvider('moreRuleShapeRoundThreeControls')]
    public function testHidesTheSecretAfterMoreRuleShapes(string $input, string $secret, ?string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        if ($secret !== '' && $expected === null) {
            $this->assertStringNotContainsString($secret, $output);
        }

        foreach (['[0m', '[1m', ']0;'] as $residue) {
            $this->assertStringNotContainsString($residue, $output);
        }

        if ($expected !== null) {
            $this->assertSame($expected, $output);
        }
    }

    /**
     * A quoted bracket that ends a list early, with a secret glued to the string: shown
     * by the previous release too, and the list reads as before.
     */
    public function testKeepsThePreviousReadingOfAStringGluedToAQuotedBracket(): void
    {
        $this->assertSame("token: ['***'hunter2xyz']", MessageHelper::sanitizeErrorMessage("token: ['a]'hunter2xyz']", 1000));
    }

    // ---------------------------------------------------------------------
    // #374, #375, #381: an outcome word before a closing console tag, a kept
    // message under a coloured key, and a regex rule in a pipe-joined run
    // ---------------------------------------------------------------------

    /**
     * An outcome word before a whole closing console tag, the bare "</>" and Symfony's
     * style tags included.
     *
     * @return array<string, array{string, string}>
     */
    public static function outcomeWordBeforeACloserRows(): array
    {
        $kept = [
            '#374 bare closing tag' => '<info>token: expired</>',
            '#374 bare closing tag under an api key' => '<info>api_key: refreshed</>',
            '#374 bare closing tag before words' => '<info>token: expired</> retry',
            '#374 bare closing tag after a full stop' => '<info>token: expired.</>',
            '#374 bare closing tag after a style tag' => '<fg=red>token: expired</>',
            '#374 style closing tag' => '<fg=red;options=bold>token: expired</fg=red;options=bold>',
            '#374 two closing tags' => '<info><b>password: changed</b></>',
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept);
    }

    #[DataProvider('outcomeWordBeforeACloserRows')]
    public function testKeepsAnOutcomeWordBeforeAClosingTag(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Values near those, which stay as they were: a secret before the same closers, text
     * glued to a closing tag, and the shapes left out of #374 (a brace, a quote and colon,
     * and a JSON escape of a line break before anything but prose, redacted as on master).
     *
     * @return array<string, array{string, string}>
     */
    public static function outcomeWordBeforeACloserControls(): array
    {
        $bs = chr(92);
        $q = $bs.'"';

        return [
            'secret before a bare closing tag' => ['<info>token: hunter2xyz</>', '<info>token: ***'],
            'secret before a style closing tag' => ['<fg=red>token: hunter2xyz</fg=red>', '<fg=red>token: ***'],
            'secret before an escaped line break' => ['{"message":"token: hunter2xyz'.$bs.'nretry"}', '{"message":"token: ***"}'],
            'text glued to a closing tag' => ['token: expired</a>hunter2xyz', 'token: ***'],
            'text glued to a bare closing tag' => ['token: expired</>hunter2xyz', 'token: ***'],
            'text glued to a style closing tag' => ['token: expired</fg=red>hunter2xyz', 'token: ***'],
            'quote glued to a bare closing tag' => ['token: expired</>"hunter2xyz', 'token: ***'],
            'unclosed tag' => ['token: expired</fg=red hunter2xyz', 'token: *** hunter2xyz'],
            'escaped line break outside a string' => ['token: expired'.$bs.'nretry', 'token: ***'],
            'escaped line break in a single-quoted string' => ["'token: expired".$bs."nretry'", "'token: ***'"],
            'escaped line break in an escaped JSON string' => ['{'.$q.'message'.$q.':'.$q.'token: expired'.$bs.'nretry'.$q.'}', '{'.$q.'message'.$q.':'.$q.'token: ***'.$q.'}'],
            'other escape' => ['{"message":"token: expired'.$bs.'xhunter"}', '{"message":"token: ***"}'],
            'escaped quote and text (shown on master)' => ['{"message":"token: expired'.$bs.'"hunter2xyz"}', '{"message":"token: ***"hunter2xyz"}'],
            'brace (dropped from #374)' => ['{token: expired}', '{token: ***}'],
            'quote and colon (dropped from #374)' => ['"token: expired": retry', '"token: ***": retry'],
            'coloured, before a bare closing tag' => ["<info>token: \e[31mexpired\e[0m</>", '<info>token: ***'],
            // A word before a JSON escape and anything but prose is redacted with what follows it
            // (the prose after one is kept, see outcomeWordBeforeAJsonEscapeRows()).
            'escaped line break before a word' => ['{"message":"token: expired'.$bs.'nhunter2xyz"}', '{"message":"token: ***"}'],
            'HTTP client exception body' => [
                "HTTP request returned status code 401:\n".'{"message":"token: expired'.$bs.'nplease re-authenticate"}',
                'HTTP request returned status code 401: {"message":"token: *** re-authenticate"}',
            ],
            // A key right after the escape is not read: its value shows, on master too.
            'key after an escaped line break (shown on master)' => ['{"message":"token: expired'.$bs.'npassword: hunter2xyz"}', '{"message":"token: *** hunter2xyz"}'],
        ];
    }

    #[DataProvider('outcomeWordBeforeACloserControls')]
    public function testStillRedactsNearAnOutcomeWordBeforeACloser(string $input, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        if (! str_contains($expected, 'hunter2xyz')) {
            $this->assertStringNotContainsString('hunter2xyz', $output);
        }

        $this->assertSame($expected, $output);
    }

    /**
     * An outcome word in a double-quoted JSON string before a JSON escape of a line break,
     * carriage return or tab, when only prose follows up to the string's closing quote
     * (OUTCOME_JSON_TAIL): Laravel's HTTP client puts a JSON API body in its exception
     * message ("HTTP request returned status code 401:\n{...}").
     *
     * @return array<string, array{string, string}>
     */
    public static function outcomeWordBeforeAJsonEscapeRows(): array
    {
        $bs = chr(92);
        $kept = [
            '#374 line break' => '{"message":"token: refreshed'.$bs.'nretry"}',
            '#374 carriage return and line break' => '{"message":"token: expired'.$bs.'r'.$bs.'nretry"}',
            '#374 tab' => '{"message":"token: expired'.$bs.'tretry"}',
            '#374 after a full stop' => '{"message":"token: expired.'.$bs.'nretry"}',
            '#374 after a question mark' => '{"message":"token: expired?'.$bs.'nretry"}',
            '#374 after a pair' => '{"message":"user=bob password: changed'.$bs.'nretry"}',
            '#374 capitalised sentence after it' => '{"message":"token: expired'.$bs.'nPlease log in again"}',
            '#374 capitalised word' => '{"message":"token: Expired'.$bs.'nPlease log in again"}',
            '#374 under an api key' => '{"message":"api_key: expired'.$bs.'nPlease rotate it."}',
            '#374 trailing line break' => '{"message":"token: expired'.$bs.'n"}',
            '#374 prose with punctuation over lines' => '{"message":"token: expired'.$bs.'n'.$bs.'nPlease log in again, or ask an admin; we are sorry!'.$bs.'n"}',
            '#374 before another member' => '{"message":"token: expired'.$bs.'nretry","code":401}',
            '#374 in a JSON array' => '["token: expired'.$bs.'nretry"]',
            '#374 sentence with a full stop' => '{"message":"token: expired'.$bs.'nPlease log in again."}',
            '#374 comma and exclamation mark' => '{"message":"token: expired'.$bs.'nOops, retry!"}',
            '#374 ellipsis before a word' => '{"message":"token: expired'.$bs.'nretry... later"}',
            '#374 exclamation mark before an escape' => '{"message":"token: expired'.$bs.'nretry!'.$bs.'nok"}',
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept) + [
            '#374 HTTP client exception' => [
                "HTTP request returned status code 401:\n".'{"message":"token: expired'.$bs.'nPlease log in again"}'."\n",
                'HTTP request returned status code 401: {"message":"token: expired'.$bs.'nPlease log in again"} ',
            ],
        ];
    }

    #[DataProvider('outcomeWordBeforeAJsonEscapeRows')]
    public function testKeepsAnOutcomeWordBeforeAJsonEscapeAndProse(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Values near those, which stay as on master byte for byte: a secret or anything but
     * prose after the escape, any other escape, no closing quote, and a string that is not
     * a double-quoted one (an escaped JSON string, a single-quoted one, bare text), or a
     * message with an ESC in it.
     *
     * @return array<string, array{string, string}>
     */
    public static function outcomeWordBeforeAJsonEscapeControls(): array
    {
        $bs = chr(92);
        $q = $bs.'"';
        $redacted = '{"message":"token: ***"}';

        return [
            'secret glued after the escape' => ['{"message":"token: expired'.$bs.'nsk-proj-abcdefghijklmnopqrstuvwx"}', $redacted],
            'URL with a password after the escape' => ['{"message":"token: expired'.$bs.'nhttps:'.$bs.'/'.$bs.'/u:hunter2xyz@h"}', $redacted],
            'secret before the escape' => ['{"message":"token: hunter2xyz'.$bs.'nretry"}', $redacted],
            'digit in the tail' => ['{"message":"token: expired'.$bs.'nhunter2xyz"}', $redacted],
            'pair in the tail' => ['{"message":"token: expired'.$bs.'npassword=hunter2xyz"}', $redacted],
            'key in the tail (shown on master)' => ['{"message":"token: expired'.$bs.'npassword: hunter2xyz"}', '{"message":"token: *** hunter2xyz"}'],
            'hyphen in the tail' => ['{"message":"token: expired'.$bs.'nplease re-authenticate"}', '{"message":"token: *** re-authenticate"}'],
            'underscore in the tail' => ['{"message":"token: expired'.$bs.'nhunter_xyz"}', $redacted],
            'slash in the tail' => ['{"message":"token: expired'.$bs.'nhunter/xyz"}', $redacted],
            'at sign in the tail' => ['{"message":"token: expired'.$bs.'nhunter@xyz"}', $redacted],
            'colon in the tail' => ['{"message":"token: expired'.$bs.'nhunter:xyz"}', $redacted],
            'tag in the tail' => ['{"message":"token: expired'.$bs.'n<b>hunterxyz"}', $redacted],
            'parenthesis in the tail' => ['{"message":"token: expired'.$bs.'n(hunterxyz)"}', '{"message":"token: ***)"}'],
            'escaped slash in the tail' => ['{"message":"token: expired'.$bs.'nhunter'.$bs.'/xyz"}', $redacted],
            'escaped quote in the tail (shown on master)' => ['{"message":"token: expired'.$bs.'nhunter'.$bs.'"xyz"}', '{"message":"token: ***"xyz"}'],
            'escaped backslash in the tail' => ['{"message":"token: expired'.$bs.'nhunter'.$bs.$bs.'xyz"}', $redacted],
            'unicode escape in the tail' => ['{"message":"token: expired'.$bs.'nhunter'.$bs.'u0041xyz"}', $redacted],
            'other escape first' => ['{"message":"token: expired'.$bs.'bhunterxyz"}', $redacted],
            'ESC in the tail' => ['{"message":"token: expired'.$bs."nhunter\e[31mxyz\"}", $redacted],
            'ESC elsewhere in the message' => ["\e[31m".'{"message":"token: expired'.$bs.'nretry"}', $redacted],
            'no closing quote' => ['{"message":"token: expired'.$bs.'nretry', '{"message":"token: ***'],
            'quote and text after the tail' => ['{"message":"token: expired'.$bs.'nretry"hunterxyz"}', '{"message":"token: ***"hunterxyz"}'],
            'escaped JSON string' => ['{'.$q.'message'.$q.':'.$q.'token: expired'.$bs.'nretry'.$q.'}', '{'.$q.'message'.$q.':'.$q.'token: ***'.$q.'}'],
            'JSON string inside a JSON string' => ['{"message":"{'.$q.'m'.$q.':'.$q.'token: expired'.$bs.'nretry'.$q.'}"}', '{"message":"{'.$q.'m'.$q.':'.$q.'token: ***'.$q.'}"}'],
            'single-quoted string' => ["'token: expired".$bs."nretry'", "'token: ***'"],
            'bare' => ['token: expired'.$bs.'nretry', 'token: ***'],
            'bare before a stray quote' => ['token: expired'.$bs.'nretry"', 'token: ***'],
            'bare before a stray quote under an api key' => ['api_key: expired'.$bs.'nretry"', 'api_key: ***'],
            'bare before a stray quote under an api key, with a copy' => ['api_key: expired'.$bs.'nretry" then expired'.$bs.'nretry again', 'api_key: *** then ***'.$bs.'*** again'],
            'capitals' => ['{"message":"token: EXPIRED'.$bs.'nretry"}', $redacted],
            'path key' => ['{"message":"x/api_key: expired'.$bs.'nretry"}', '{"message":"x/api_key: ***'],
            'assignment' => ['{"message":"token=expired'.$bs.'nretry"}', '{"message":"token=***"}'],
            'quoted key' => ['{"token":"expired'.$bs.'nretry"}', '{"token":"***"}'],
            // Anything else redacted in the message: the whole message is redacted as on master.
            'before a secret member' => ['{"message":"token: expired'.$bs.'n","password":"hunter2xyz"}', '{"message":"token: ***","password":"***"}'],
            'before a key after the string' => ['{"m":"token: expired'.$bs.'nretry"} password: hunter2xyz', '{"m":"token: ***"} password: ***'],
            'before a pair after the string, under an api key' => ['{"m":"api_key: expired'.$bs.'nretry"} api_key=hunter2xyz', '{"m":"api_key: ***"} api_key=***'],
            'a marker in the message already' => ['password=*** {"message":"token: expired'.$bs.'nretry"}', 'password=*** {"message":"token: ***"}'],
            'dotted token after the escape' => ['{"message":"token: expired'.$bs.'neyJabcdefghijkl.eyJabcdefgh.sigsigsig"}', $redacted],
        ];
    }

    #[DataProvider('outcomeWordBeforeAJsonEscapeControls')]
    public function testStillRedactsAnOutcomeWordBeforeAJsonEscapeAndNoProse(string $input, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        foreach (['hunter2xyz', 'hunterxyz', 'hunter_xyz', 'sk-proj'] as $secret) {
            if (! str_contains($expected, $secret)) {
                $this->assertStringNotContainsString($secret, $output);
            }
        }

        $this->assertSame($expected, $output);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function outcomeWordBeforeAJsonEscapeRuns(): array
    {
        $bs = chr(92);

        return [
            'outcome words and escapes in one string' => ['{"message":"', 'token: expired'.$bs.'n', '"}'],
            'outcome words and escapes in one unclosed string' => ['{"message":"', 'token: expired'.$bs.'n', ''],
            'a long prose tail' => ['{"message":"token: expired'.$bs.'n', 'please log in again'.$bs.'n', '"}'],
            'a long prose tail with no closing quote' => ['{"message":"token: expired'.$bs.'n', 'please log in again'.$bs.'n', ''],
            'a long prose tail under an api key' => ['{"message":"api_key: expired'.$bs.'n', 'please log in again ', '"}'],
            'kept words in strings' => ['', '{"m":"token: expired'.$bs.'nretry now"} ', ''],
        ];
    }

    #[DataProvider('outcomeWordBeforeAJsonEscapeRuns')]
    public function testOutcomeWordBeforeAJsonEscapeScalesLinearly(string $before, string $unit, string $after): void
    {
        $build = static fn (int $bytes): string => $before.str_repeat($unit, intdiv($bytes, strlen($unit))).$after;

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    /**
     * Review rounds 1 to 3 of #374: a copy of a value redacted elsewhere in the message,
     * after a JSON escape and prose an outcome word would be kept before, stays hidden: a
     * message where anything else is redacted, by any rule, in either pass, is redacted as
     * on master, byte for byte. Each row: input, the secret, master's exact output.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function copyAfterAKeptJsonEscapeRows(): array
    {
        $bs = chr(92);
        $e = "\e";
        $m = static fn (string $tail): string => '{"message":"token: expired'.$bs.'n'.$tail.'"}';

        return [
            'pair before' => ['password=sunshine {"message":"token: expired'.$bs.'nsunshine"}', 'sunshine', 'password=*** {"message":"token: ***"}'],
            'colon pair before' => ['password: sunshine; {"message":"token: expired'.$bs.'nsunshine"}', 'sunshine', 'password: ***; {"message":"token: ***"}'],
            'command-line flag before' => ['--password=sunshine {"message":"token: expired'.$bs.'nsunshine"}', 'sunshine', '--password=*** {"message":"token: ***"}'],
            'api key before, carriage return' => ['api_key=sunshine {"message":"token: revoked'.$bs.'r'.$bs.'nsunshine"}', 'sunshine', 'api_key=*** {"message":"token: ***"}'],
            'Bearer token before' => ['Authorization: Bearer abcdefghij {"message":"token: expired'.$bs.'nabcdefghij"}', 'abcdefghij', 'Authorization: Bearer *** {"message":"token: ***"}'],
            'JSON member before' => ['{"password":"sunshine","message":"token: expired'.$bs.'nsunshine"}', 'sunshine', '{"password":"***","message":"token: ***"}'],
            'JSON member after' => ['{"message":"token: expired'.$bs.'nsunshine","password":"sunshine"}', 'sunshine', '{"message":"token: ***","password":"***"}'],
            'R3 colour code before the key' => ['password: hunterxyzq {"message":"'.$e.'[1mtoken: expired'.$bs.'nhunterxyzq"}', 'hunterxyzq', 'password: *** {"message":"token: ***"}'],
            'R3 colour code after the key' => ['password: hunterxyzq {"message":"token'.$e.'[0m: expired'.$bs.'nhunterxyzq"}', 'hunterxyzq', 'password: *** {"message":"token: ***"}'],
            'R3 coloured key after a JSON member' => ['{"password":"hunterxyzq"} {"message":"'.$e.'[31mtoken'.$e.'[0m: expired'.$bs.'nhunterxyzq"}', 'hunterxyzq', '{"password":"***"} {"message":"token: ***"}'],
            'R3 hyperlink around the key' => ['password: hunterxyzq {"message":"'.$e.']8;;https://x'.$e.$bs.'token'.$e.']8;;'.$e.$bs.': expired'.$bs.'nhunterxyzq"}', 'hunterxyzq', 'password: *** {"message":"token: ***"}'],
            'R3 mysql password flag' => ['mysql -u root -phunterxyzq '.$m('hunterxyzq'), 'hunterxyzq', 'mysql -u root -p*** {"message":"token: ***"}'],
            'R3 password flag and a space' => ['--password hunterxyzq '.$m('hunterxyzq'), 'hunterxyzq', '--password *** {"message":"token: ***"}'],
            'R3 Authorization Token' => ['Authorization: Token hunterxyzq '.$m('hunterxyzq'), 'hunterxyzq', 'Authorization: Token *** {"message":"token: ***"}'],
            'R3 Authorization Basic, decoded password' => ['Authorization: Basic dXNlcjpodW50ZXJ4eXpx '.$m('hunterxyzq'), 'hunterxyzq', 'Authorization: Basic *** {"message":"token: ***"}'],
            'R3 cookie after' => [$m('hunterxyzq').' Cookie: laravel_session=hunterxyzq', 'hunterxyzq', '{"message":"token: ***"} Cookie: laravel_session=***'],
            'R3 Digest response after' => [$m('hunterxyzq').' Authorization: Digest username="u", response="hunterxyzq"', 'hunterxyzq', '{"message":"token: ***"} Authorization: Digest ***'],
            'R3 PEM body' => ["-----BEGIN PRIVATE KEY-----\nhunterxyzq\n-----END PRIVATE KEY----- ".$m('hunterxyzq'), 'hunterxyzq', '-----BEGIN PRIVATE KEY----- *** -----END PRIVATE KEY----- {"message":"token: ***"}'],
            'R3 copy in other case' => ['password: HUNTERXYZQ '.$m('hunterxyzq'), 'hunterxyzq', 'password: *** {"message":"token: ***"}'],
            'R3 copy inside a longer word' => ['password: hunterxyzq {"message":"token: expired'.$bs.'thunterxyzqs"}', 'hunterxyzq', 'password: *** {"message":"token: ***"}'],
            'R3 dotted token after the escape, with a copy' => ['jwt eyJabcdefghijkl.eyJabcdefgh.sigsigsig '.$m('eyJabcdefghijkl.eyJabcdefgh.sigsigsig'), 'abcdefghijkl', 'jwt eyJ*** {"message":"token: ***"}'],
            'two kept words, one with a copy' => ['{"a":"token: expired'.$bs.'nretry","password":"sunshine","b":"token: expired'.$bs.'nsunshine"}', 'sunshine', '{"a":"token: ***","password":"***","b":"token: ***"}'],
        ];
    }

    /**
     * Review round 4 of #374: punctuation between two letters after the escape
     * ("Pa!ss?word", "we're", "ab.cd") makes it no prose (OUTCOME_JSON_TAIL), so the word
     * is redacted with what follows it, as on master. Each row: input, the secret, master's
     * exact output.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function punctuationInsideAWordAfterAJsonEscapeRows(): array
    {
        $bs = chr(92);

        return [
            'exclamation and question marks' => ['{"message":"token: expired'.$bs.'nPa!ss?word"}', 'ss?word', '{"message":"token: ***"}'],
            'every mark under an api key' => ['{"message":"api_key: expired'.$bs.'nab!cd?ef\'gh;ij"}', 'ef\'gh', '{"message":"api_key: ***;ij"}'],
            'apostrophe and full stop in a string' => ['"token: expired'.$bs.'nPa\'ss."', 'Pa\'ss', '"token: ***"'],
            'contraction' => ['{"message":"token: expired'.$bs.'nwe\'re sorry"}', 'we\'re', '{"message":"token: *** sorry"}'],
            'full stop between letters' => ['{"message":"token: expired'.$bs.'nab.cd"}', 'ab.cd', '{"message":"token: ***"}'],
        ];
    }

    #[DataProvider('punctuationInsideAWordAfterAJsonEscapeRows')]
    public function testRedactsAnOutcomeWordBeforePunctuationInsideAWord(string $input, string $secret, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertStringNotContainsString($secret, $output);
        $this->assertSame($expected, $output);
    }

    #[DataProvider('copyAfterAKeptJsonEscapeRows')]
    public function testHidesACopyAfterAKeptJsonEscape(string $input, string $secret, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertStringNotContainsString($secret, $output);
        $this->assertSame($expected, $output);
    }

    /**
     * Review round 1 of #374: the floor scrubs a copy of a value it knows glued after a
     * JSON escape of a line break, carriage return or tab ("\nhunter2xyz"), and keeps the
     * escape.
     *
     * @return array<string, array{string, string}>
     */
    public static function floorCopyAfterAJsonEscapeRows(): array
    {
        $bs = chr(92);

        return [
            'line break' => ['password=hunter2xyz {"message":"hello'.$bs.'nhunter2xyz"}', 'password=*** {"message":"hello'.$bs.'n***"}'],
            'tab' => ['password=hunter2xyz {"message":"Login failed'.$bs.'thunter2xyz'.$bs.'n"}', 'password=*** {"message":"Login failed'.$bs.'t***'.$bs.'n"}'],
            'carriage return and line break' => ['password=hunter2xyz {"message":"Login failed'.$bs.'r'.$bs.'nhunter2xyz"}', 'password=*** {"message":"Login failed'.$bs.'r'.$bs.'n***"}'],
            'after an escaped backslash' => ['password=hunter2xyz {"message":"Login failed'.$bs.$bs.$bs.'nhunter2xyz"}', 'password=*** {"message":"Login failed'.$bs.$bs.$bs.'n***"}'],
            'Bearer token' => ['Authorization: Bearer abcdefghij x'.$bs.'nabcdefghij', 'Authorization: Bearer *** x'.$bs.'n***'],
            'value of word pieces' => ['password=hunter2xyz/abcdefgh {"message":"x'.$bs.'nabcdefgh"}', 'password=*** {"message":"x'.$bs.'n***"}'],
        ];
    }

    #[DataProvider('floorCopyAfterAJsonEscapeRows')]
    public function testScrubsAFloorCopyAfterAJsonEscape(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Values near those, which stay as on master: a backslash and then n (an even run of
     * backslashes), another escape, a longer word, a value that starts with the escape's
     * letter, a value no floor pattern takes, and prose with no copy.
     *
     * @return array<string, array{string, string}>
     */
    public static function floorCopyAfterAJsonEscapeControls(): array
    {
        $bs = chr(92);

        return [
            'escaped backslash, then n' => ['password=hunter2xyz {"message":"Login failed'.$bs.$bs.'nhunter2xyz"}', 'password=*** {"message":"Login failed'.$bs.$bs.'nhunter2xyz"}'],
            'other escape' => ['password=hunter2xyz {"message":"hello'.$bs.'bhunter2xyz"}', 'password=*** {"message":"hello'.$bs.'bhunter2xyz"}'],
            'longer word' => ['password=sunshine {"message":"hello'.$bs.'nsunshiney"}', 'password=*** {"message":"hello'.$bs.'nsunshiney"}'],
            'value with the escape letter' => ['password=nsunshine {"message":"hello'.$bs.'nsunshine"}', 'password=*** {"message":"hello'.$bs.'***"}'],
            'value with the escape letter, bare copy' => ['password=sunshine {"message":"hello nsunshine"}', 'password=*** {"message":"hello nsunshine"}'],
            'no floor pattern (shown on master, also after a space)' => ['{"password":"hunter2xyz","message":"Login failed'.$bs.'nhunter2xyz"}', '{"password":"***","message":"Login failed'.$bs.'nhunter2xyz"}'],
            'copy after a space' => ['password=sunshine {"message":"token: expired sunshine"}', 'password=*** {"message":"token: expired ***"}'],
            // The word takes its redaction as on master, which shows a copy after a space.
            'copy in later prose (shown on master)' => ['{"password":"sunshine","message":"token: expired'.$bs.'nPlease use sunshine"}', '{"password":"***","message":"token: *** use sunshine"}'],
            'prose with no copy, a secret elsewhere (as master)' => ['{"password":"sunshine","message":"token: expired'.$bs.'nPlease log in again"}', '{"password":"***","message":"token: *** log in again"}'],
        ];
    }

    #[DataProvider('floorCopyAfterAJsonEscapeControls')]
    public function testFloorCopyAfterAJsonEscapeControls(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function copyAfterAKeptJsonEscapeRuns(): array
    {
        $bs = chr(92);

        return [
            'kept words with copies' => ['{"password":"sunshine","m":"token: expired'.$bs.'nsunshine"} '],
            'floor copies after escapes' => ['password=hunter2xyz x'.$bs.'nhunter2xyz '],
            'escapes after backslash runs' => [str_repeat($bs, 7).'nhunter2xyz password=hunter2xyz '],
        ];
    }

    /**
     * Review round 2 of #374: many kept outcome words before JSON escapes, alone or with a
     * secret that makes the message take its redaction as before, cost linear time: at most
     * two runs (sanitizeErrorMessage()). 128 KB against 2 MB, so a cost that grows with the
     * square of the kept words (2 MB in 22 s against 1.3 s) cannot pass under the floor.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function manyKeptJsonTailRuns(): array
    {
        $bs = chr(92);
        $unit = '"token: expired'.$bs.'nretry",';

        return [
            'kept words' => ['[', $unit, '""]'],
            'kept words and a secret before them' => ['password=hunter2xyz [', $unit, '""]'],
            'kept words and a secret after them' => ['[', $unit, '""] password=hunter2xyz'],
        ];
    }

    #[DataProvider('manyKeptJsonTailRuns')]
    public function testManyKeptJsonTailsScaleLinearly(string $before, string $unit, string $after): void
    {
        $build = static fn (int $bytes): string => $before.str_repeat($unit, intdiv($bytes, strlen($unit))).$after;

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(2097152));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertStringNotContainsString('hunter2xyz', $largeResult);
        $this->assertSame($before === '[' && $after === '""]', str_contains($largeResult, 'expired'));
        $this->assertLessThan(max(40 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 2 MB: %.3fs', $small, $large));
    }

    #[DataProvider('copyAfterAKeptJsonEscapeRuns')]
    public function testCopyAfterAJsonEscapeScalesLinearly(string $unit): void
    {
        $build = static fn (int $bytes): string => str_repeat($unit, intdiv($bytes, strlen($unit)));

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    /**
     * A kept message after a key or a key=value pair that a colour code starts reads as it
     * does without the code: passed over whole, so its last word and closing quote are not
     * a key, and what follows is judged as in the uncoloured message.
     *
     * @return array<string, array{string, string}>
     */
    public static function keptMessageUnderAColourCodeRows(): array
    {
        return [
            '#375 colour code glued to the key' => ["\e[31mpassword: \"Wrong password\": login failed\e[0m", 'password: "Wrong password": login failed'],
            '#375 colour code before a pair' => ["\e[31muser=bob password: \"Wrong password\": login failed\e[0m", 'user=bob password: "Wrong password": login failed'],
            'single-quoted message under a coloured key' => ["\e[31mtoken: 'Invalid token': retry\e[0m", "token: 'Invalid token': retry"],
            'stock message under a coloured key' => ["\e[1mpassword: \"These credentials do not match our records.\": bob\e[22m", 'password: "These credentials do not match our records.": bob'],
            'colour code glued to a pair key after a word' => ["Login \e[33muser=bob password: \"Wrong password\": login failed", 'Login user=bob password: "Wrong password": login failed'],
            'colour code before two pairs' => ["\e[31mlevel=error user=bob password: \"Wrong password\": login failed\e[0m", 'level=error user=bob password: "Wrong password": login failed'],
            // By decision (#373), the text after a kept message is shown, as without the code.
            'colour code glued to the key, before a value' => ["\e[31mpassword: \"Wrong password\": hunter2xyz\e[0m", 'password: "Wrong password": hunter2xyz'],
            'colour code before a pair, before a value' => ["\e[31muser=bob password: \"Wrong password\": hunter2xyz\e[0m", 'user=bob password: "Wrong password": hunter2xyz'],
        ];
    }

    #[DataProvider('keptMessageUnderAColourCodeRows')]
    public function testKeepsAMessageUnderAColourCodeAsWithoutIt(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
        $this->assertSame(MessageHelper::sanitizeErrorMessage((string) preg_replace('/\x1B\[[\d;]*+m/', '', $input), 1000), $expected);
    }

    /**
     * Secrets under a coloured key or pair that the kept-message rule must not pass over.
     *
     * @return array<string, array{string, string}>
     */
    public static function keptMessageUnderAColourCodeControls(): array
    {
        return [
            'secret under a coloured key' => ["\e[31mpassword: hunter2xyz\e[0m", 'password: ***'],
            'secret after a coloured pair' => ["\e[31muser=bob password: hunter2xyz\e[0m", 'user=bob password: ***'],
            'quoted secret under a coloured key' => ["\e[31mpassword: \"hunter2xyz\"\e[0m", 'password: "***"'],
            'sentence under a coloured key' => ["\e[31mpassword: \"The password is hunter2xyz.\"\e[0m", 'password: "***"'],
            'key after a kept message under a coloured key' => ["\e[31mpassword: \"Wrong password\" token: hunter2xyz", 'password: "Wrong password" token: ***'],
            'colour code inside the message' => ["\e[31mpassword: \"Wrong \e[1mpassword\": hunter2xyz", 'password: "Wrong password": ***'],
            'prose before a coloured key' => ["x \e[31mpassword: \"Wrong password\": hunter2xyz", 'x password: "Wrong password": ***'],
            'coloured word that is no pair' => ["\e[31mbob password: \"Wrong password\": hunter2xyz", 'bob password: "Wrong password": ***'],
            'coloured key parted from its separator (as master)' => ["\e[31mpassword\e[0m: \"Wrong password\": hunter2xyz", 'password: "Wrong password": ***'],
            'compound key glued to a colour code' => ["\e[31mxpassword: \"Wrong password\": hunter2xyz", 'xpassword: "Wrong password": ***'],
        ];
    }

    #[DataProvider('keptMessageUnderAColourCodeControls')]
    public function testStillRedactsNearAMessageUnderAColourCode(string $input, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertStringNotContainsString('hunter2xyz', $output);
        $this->assertSame($expected, $output);
    }

    /**
     * A pipe-joined rule string under a secret key whose every segment is a kept rule, a
     * regex: or not_regex: one among them as #368 keeps one alone.
     *
     * @return array<string, array{string, string}>
     */
    public static function pipedRegexRuleRows(): array
    {
        $bs = chr(92);
        $q = $bs.'"';

        $kept = [
            '#381 regex rule after a rule' => "'password' => 'required|regex:/[a-z]/'",
            '#381 regex rule in a list entry' => "'password' => ['required|regex:/^[a-z]+$/']",
            '#381 regex rule before a rule' => "'password' => 'regex:/[a-z]/|required'",
            '#381 not_regex rule between rules' => "'password' => 'required|not_regex:/^[0-9]+$/|min:8'",
            '#381 hash delimiter and flags' => "'password' => 'required|regex:#[A-Z]#iu'",
            '#381 tilde delimiter and an escape' => "\"password\" => \"required|regex:~{$bs}d~\"",
            '#381 two regex rules' => "'password' => 'required|regex:/[a-z]/|regex:/[0-9]/'",
            '#381 under a quoted json key' => '{"password":"required|regex:/[a-z]/"}',
            '#381 json list entry' => '{"password":["required","string|regex:/[0-9]/"]}',
            '#381 escaped json value' => '{'.$q.'password'.$q.':'.$q.'required|regex:/[a-z]/'.$q.'}',
            '#381 second list entry' => "'password' => ['required', 'string|regex:/[0-9]/']",
            // A pipe inside a pattern is fine where the rule is the whole string (#368).
            'regex rule alone with an alternation' => "'password' => 'regex:/a|b/'",
        ];

        return array_map(static fn (string $message): array => [$message, $message], $kept);
    }

    #[DataProvider('pipedRegexRuleRows')]
    public function testKeepsARegexRuleInAPipeJoinedRun(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    /**
     * Pipe-joined strings that hold a secret, or a regex: rule that a '|' in its pattern
     * makes ambiguous to split: redacted as before.
     *
     * @return array<string, array{string, string}>
     */
    public static function pipedRegexRuleControls(): array
    {
        $bs = chr(92);

        return [
            'secret after a rule' => ["'password' => 'required|hunter2xyz'", "'password' => '***'"],
            'plain regex pattern' => ["'password' => 'required|regex:hunter2xyz'", "'password' => '***'"],
            'delimited plain word' => ["'password' => 'required|regex:/hunter2xyz/'", "'password' => '***'"],
            'delimited plain word in a list entry' => ["'password' => ['required|regex:/hunter2xyz/']", "'password' => ['***']"],
            'secret after a regex rule' => ["'password' => 'regex:/[a-z]/|hunter2xyz'", "'password' => '***'"],
            'secret between rules' => ["'password' => 'required|hunter2xyz|regex:/[a-z]/'", "'password' => '***'"],
            'alternation in a run' => ["'password' => 'required|regex:/a|hunter2xyz/'", "'password' => '***'"],
            'escaped pipe in a run' => ["'password' => 'required|regex:/a{$bs}|hunter2xyz/'", "'password' => '***'"],
            'alternation in a run, in a list entry' => ["'password' => ['required|regex:/(a|hunter2xyz)/']", "'password' => ['***']"],
            'empty segment' => ["'password' => 'required||regex:/[a-z]/hunter2xyz'", "'password' => '***'"],
            'text after the pattern' => ["'password' => 'required|regex:/[a-z]/hunter2xyz'", "'password' => '***'"],
            'upper-case rule name' => ["'password' => 'required|REGEX:/[a-z]hunter2xyz/'", "'password' => '***'"],
        ];
    }

    #[DataProvider('pipedRegexRuleControls')]
    public function testStillRedactsAnUnkeptPipeJoinedRun(string $input, string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        $this->assertStringNotContainsString('hunter2xyz', $output);
        $this->assertSame($expected, $output);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function closerColourAndPipedRuleRuns(): array
    {
        return [
            'outcome words before bare closing tags' => ['', '<info>token: expired</> ', ''],
            'outcome words before style closing tags' => ['', '<fg=red>token: expired</fg=red;options=bold> ', ''],
            'outcome words before closing tags and text' => ['', 'token: expired</></>x ', ''],
            'long run of closing tags after an outcome word' => ['token: expired', '</fg=red>', 'x'],
            'kept messages after coloured pairs' => ['', "\e[31muser=bob password: \"Wrong password\": x\e[0m ", ''],
            'colour codes glued to unkept keys' => ['', "\e[31mpassword: hunter2zz\e[0m ", ''],
            'many piped regex rules' => ['', "'password' => 'required|regex:/^[a-z]+$/|min:8', ", ''],
            'long piped run of regex rules' => ["'password' => '", 'regex:/[a-z]/|', "hunter2zz'"],
            'long piped regex body' => ["'password' => 'required|regex:/[", 'a', "]/'"],
            'long piped regex body with an alternation at the end' => ["'password' => 'required|regex:/[", 'a', "]|hunter2zz/'"],
            // Review round 1 of #374, #375, #381
            'long style closing tag' => ['token: expired</fg=red', ';options=bold', '>'],
            'long style closing tag ending badly' => ['token: expired</fg=red', ';options=bold', ';x>'],
            'many glued arrows before piped regex rules' => ['', "password=>'required|regex:/(x)/' ", ''],
            // Review round 4
            'many literals joined after piped regex rules' => ['', "'password' => 'required|regex:/[a-z]/' . 'x': ", ''],
            'many piped regex rule lists before a comma' => ['', "'password' => ['required|regex:/[a-z]/'], ", ''],
        ];
    }

    #[DataProvider('closerColourAndPipedRuleRuns')]
    public function testCloserColourAndPipedRuleRunsScaleLinearly(string $before, string $unit, string $after): void
    {
        $build = static fn (int $bytes): string => $before.str_repeat($unit, intdiv($bytes, strlen($unit))).$after;

        [$small, $smallResult] = $this->fastestOfTwo($build(131072));
        [$large, $largeResult] = $this->fastestOfTwo($build(524288));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertStringNotContainsString('hunter2zz', $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('128 KB: %.3fs, 512 KB: %.3fs', $small, $large));
    }

    /**
     * A kept message under a colour code glued to its key is read as the uncoloured
     * message is ("password: \"Wrong password\": x" repeated), whose run time with JIT
     * jumps between 128 KB and 512 KB on master too and grows linearly after. So it is
     * measured from 512 KB to 2 MB, where it stays linear with JIT on and off.
     */
    public function testKeptMessagesUnderColourCodesScaleLinearly(): void
    {
        $unit = "\e[31mpassword: \"Wrong password\": x\e[0m ";
        $build = static fn (int $bytes): string => str_repeat($unit, intdiv($bytes, strlen($unit)));

        [$small, $smallResult] = $this->fastestOfTwo($build(524288));
        [$large, $largeResult] = $this->fastestOfTwo($build(2097152));

        $this->assertNotSame(self::REDACTION_FAILED, $smallResult);
        $this->assertNotSame(self::REDACTION_FAILED, $largeResult);
        $this->assertLessThan(max(10 * $small, 1.0), $large, sprintf('512 KB: %.3fs, 2 MB: %.3fs', $small, $large));
    }

    /**
     * Review round 1 of #374, #375 and #381: a call after an outcome word and escaped
     * blanks, a value inside a closing tag, and a rule string after a glued "=>". Each row:
     * input, the secret that must stay hidden, and the exact output or null where only the
     * secret is asserted.
     *
     * @return array<string, array{string, string, ?string}>
     */
    public static function closerColourAndPipedRuleReviewControls(): array
    {
        $b = chr(92);

        return [
            'H1 call after two escaped tabs' => ['{"message":"token: expired'.$b.'t'.$b."t('hunter2xyz')\"}", 'hunter2xyz', null],
            'H1 call after an escaped tab and a blank' => ['"token: expired'.$b."t ('hunter2xyz')\"", 'hunter2xyz', null],
            'H1 call after an escaped line break' => ['"token: expired'.$b."n('hunter2xyz')\"", 'hunter2xyz', null],
            'H1 call after an escaped carriage return and line break' => ['"token: expired'.$b.'r'.$b."n('hunter2xyz')\"", 'hunter2xyz', null],
            'H1 call after a capitalised word under an api key' => ['msg="api_key: Rejected'.$b.'t ("hunter2xyz")', 'hunter2xyz', null],
            'H2 value as a tag attribute' => ['password: expired</a=hunter2xyz>', 'hunter2xyz', 'password: ***'],
            'H2 value as a colour' => ['token: changed</fg=hunter2xyz;bg=x>', 'hunter2xyz', null],
            'H2 value as an option' => ['token: changed</options=hunter2xyz>', 'hunter2xyz', null],
            // The value stops at the ';' and the rest shows, on master too.
            'H2 value after a style (as master)' => ['token: changed</fg=red;hunter2xyz>', '', 'token: ***;hunter2xyz>'],
            'H2 link closing tag' => ['token: changed</href=hunter2xyz>', 'hunter2xyz', null],
            'H2 style closing tag still accepted' => ['<fg=red;options=bold>token: expired</fg=red;options=bold>', '', '<fg=red;options=bold>token: expired</fg=red;options=bold>'],
            'H2 bright colour and hex closing tags accepted' => ['<info>token: expired</fg=bright-cyan;bg=#ff0000;options=bold,underscore>', '', '<info>token: expired</fg=bright-cyan;bg=#ff0000;options=bold,underscore>'],
            'M1 piped regex rule after a glued arrow' => ["password=>'required|regex:/(x)/'", '', "password=>'***'"],
            'M1 piped hash regex rule after a glued arrow' => ["password=>'required|regex:#[a-z]#'", '', "password=>'***'"],
            // The second string is shown on master too: after a glued "=>" only the first is the value.
            'M1 piped regex rule and a string after a glued arrow (as master)' => ["password=>'regex:/(x)/|required', 'hunter2xyz'", '', "password=>'***', 'hunter2xyz'"],
        ];
    }

    #[DataProvider('closerColourAndPipedRuleReviewControls')]
    public function testHidesTheSecretAroundACloserColourOrPipedRule(string $input, string $secret, ?string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        if ($secret !== '') {
            $this->assertStringNotContainsString($secret, $output);
        }

        if ($expected !== null) {
            $this->assertSame($expected, $output);
        }
    }

    /**
     * Review round 2 of #374, #375 and #381: a key, or an Authorization scheme, after a JSON
     * escape that follows an outcome word, which reads as on master (the word is not kept
     * there), and a regex rule with a backslash after a glued "=>". Each row: input, the
     * secret that must stay hidden ('' where master shows it too), and the exact output or
     * null where only the secret is asserted.
     *
     * @return array<string, array{string, string, ?string}>
     */
    public static function closerColourAndPipedRuleSecondReviewControls(): array
    {
        $bs = chr(92);
        $e = "\e";

        return [
            'H1 token pair after an escaped line break' => ['{"message":"token: expired'.$bs.'ntoken=hunter2xyz"}', 'hunter2xyz', '{"message":"token: ***"}'],
            // Shown on master too: the scheme or key glued to the escape is not read.
            'H1 Bearer token after an escaped line break (shown on master)' => ['{"message":"password: expired'.$bs.'nBearer hunter2xyz"}', '', '{"message":"password: *** hunter2xyz"}'],
            'H1 password after an escaped line break (shown on master)' => ['{"message":"token: expired'.$bs.'npassword: hunter2xyz"}', '', '{"message":"token: *** hunter2xyz"}'],
            'H1 token pair after an escaped tab' => ['{"message":"token: expired'.$bs.'ttoken=hunter2xyz"}', 'hunter2xyz', null],
            'H1 token pair after an escaped carriage return and line break' => ['{"message":"secret: rotated'.$bs.'r'.$bs.'ntoken=hunter2xyz"}', 'hunter2xyz', null],
            'H1 token pair after an escaped line break and tab' => ['{"message":"token: expired'.$bs.'n'.$bs.'ttoken=hunter2xyz"}', 'hunter2xyz', null],
            'H1 Basic credentials after an escaped line break (shown on master)' => ['["password: changed'.$bs.'nAuthorization: Basic hunter2xyz"]', '', '["password: *** Basic hunter2xyz"]'],
            'H1 spaced key after an escaped line break' => ['Error: "token: refreshed'.$bs.'n token = hunter2xyz"', 'hunter2xyz', null],
            'H1 later key after prose after an escaped line break' => ['{"message":"token: expired'.$bs.'nretry with password=hunter2xyz"}', 'hunter2xyz', null],
            'H1 URL credentials after an escaped line break' => ['{"message":"token: expired'.$bs.'nhttps://bob:hunter2xyz@h/"}', 'hunter2xyz', null],
            'H1 coloured, token pair after an escaped line break' => ["{$e}[31m".'{"message":"token: expired'.$bs.'ntoken=hunter2xyz"}'."{$e}[0m", 'hunter2xyz', null],
            'H2 api key pair after an escaped line break' => ['{"message":"api_key: expired'.$bs.'napi_key=hunter2xyz"}', 'hunter2xyz', '{"message":"api_key: ***"}'],
            'H2 auth token pair after an escaped line break' => ['{"message":"auth_token: revoked'.$bs.'nauth_token=hunter2xyz"}', 'hunter2xyz', null],
            'H2 camelCase api key after an escaped line break' => ['{"message":"api_key: expired'.$bs.'napiKey=hunter2xyz"}', 'hunter2xyz', null],
            'H2 api key colon after an escaped line break' => ['{"message":"api_key: expired'.$bs.'napi_key:hunter2xyz"}', 'hunter2xyz', null],
            'H2 api key pair after an escaped tab' => ['{"message":"api_key: expired'.$bs.'tapi_key=hunter2xyz"}', 'hunter2xyz', null],
            // Kept by the #374 decision: only prose follows the escape (OUTCOME_JSON_TAIL).
            'kept before an escaped line break and prose' => ['{"message":"token: refreshed'.$bs.'nretry"}', '', '{"message":"token: refreshed'.$bs.'nretry"}'],
            'redacted before an escaped line break, prose and another string' => ['{"message":"token: expired'.$bs.'nplease re-authenticate","code":401}', '', '{"message":"token: *** re-authenticate","code":401}'],
            'H1 quoted value after an escaped line break' => ['["auth_token: failed!'.$bs.'n token:"hunter2xyz""]', 'hunter2xyz', '["auth_token: *** token:"***""]'],
            'H1 two keys in a string a quote with text ends' => ['{"m":"token: expired'.$bs.'n x api_key: expired'.$bs.'n token=hunter2xyz "y z', 'hunter2xyz', '{"m":"token: *** x api_key: *** token=*** "y z'],
            'M backslash regex rule after a glued arrow' => ["password=>'required|regex:/".$bs."d/'", '', "password=>'***'"],
            'M backslash not_regex rule after a glued arrow' => ["password=>'required|not_regex:#".$bs."d#'", '', "password=>'***'"],
            'M plain regex rule after a glued arrow' => ["password=>'required|regex:/x+/'", '', "password=>'***'"],
        ];
    }

    #[DataProvider('closerColourAndPipedRuleSecondReviewControls')]
    public function testHidesTheSecretAfterAnEscapeOrAGluedArrow(string $input, string $secret, ?string $expected): void
    {
        $output = MessageHelper::sanitizeErrorMessage($input, 1000);

        if ($secret !== '') {
            $this->assertStringNotContainsString($secret, $output);
        }

        if ($expected !== null) {
            $this->assertSame($expected, $output);
        }
    }

    /**
     * Review round 4 of #374, #375 and #381: a literal joined after a rule string that holds
     * a piped regex rule, before a key separator, is redacted as the previous release did.
     *
     * @return array<string, array{string, string}>
     */
    public static function joinedLiteralAfterPipedRegexRows(): array
    {
        $e = "\e";

        return [
            'before a colon' => ["'password' => 'required|regex:/[a-z]/' . 'hunter2xyz':", "'password' => '***' . '***':"],
            'before an arrow' => ["password => 'required|regex:/[a-z]/' . 'hunter2xyz' => x", "password => '***' . '***' => x"],
            'coloured, before a colon' => ["{$e}[33mpassword{$e}[0m => {$e}[32m'required|regex:/[a-z]/'{$e}[0m . {$e}[32m'hunter2xyz'{$e}[0m:", "password => '***' . '***':"],
            'regex rule first, before a colon' => ["'password' => 'regex:/[a-z]/|required' . 'hunter2xyz':", "'password' => '***' . '***':"],
            // After a list the joined literal shows on master too; the list is read as there.
            'in a list, before a colon (as master)' => ["'password' => ['required|regex:/[a-z]/'] . 'hunter2xyz':", "'password' => ['***'] . 'hunter2xyz':"],
            'plain rules, before a colon (as master)' => ["'password' => 'required|min:8' . 'x':", "'password' => 'required|min:8' . 'x':"],
        ];
    }

    #[DataProvider('joinedLiteralAfterPipedRegexRows')]
    public function testRedactsALiteralJoinedAfterAPipedRegexRule(string $input, string $expected): void
    {
        $this->assertSame($expected, MessageHelper::sanitizeErrorMessage($input, 1000));
    }

    private static function previousReleasePattern(int $index): string
    {
        $patterns = (new \ReflectionClassConstant(MessageHelper::class, 'PREVIOUS_RELEASE_PATTERNS'))->getValue();
        self::assertIsArray($patterns);
        self::assertIsArray($patterns[$index]);
        self::assertIsString($patterns[$index][0]);

        return $patterns[$index][0];
    }

    /**
     * The single-quoted pattern literal in MessageHelper.php that contains $needle,
     * for a pattern written inline in redact().
     */
    private static function redactPattern(string $needle): string
    {
        $source = file_get_contents(dirname(__DIR__, 3).'/src/Support/MessageHelper.php');
        self::assertIsString($source);

        $found = [];

        foreach (explode("\n", $source) as $line) {
            self::assertNotFalse(preg_match_all("/'((?:[^'\\\\]|\\\\.)*+)'/", $line, $literals));

            foreach ($literals[1] as $literal) {
                if (str_contains($literal, $needle)) {
                    $found[] = strtr($literal, ['\\\\' => '\\', "\\'" => "'"]);
                }
            }
        }

        self::assertCount(1, $found, $needle);

        return $found[0];
    }

    private function fastestMatchAll(string $pattern, string $subject): float
    {
        $best = INF;

        for ($run = 0; $run < 2; $run++) {
            $start = $this->cpuSeconds();
            $this->assertNotFalse(preg_match_all($pattern, $subject));
            $best = min($best, $this->cpuSeconds() - $start);
        }

        return $best;
    }

    /**
     * The previous release's redaction, embedded verbatim (without truncation), as
     * the reference the current helper must never fall below.
     */
    private static function masterRedact(string $message): string
    {
        $message = preg_replace('#(\w+://)([^/\s]+)@#i', '$1***:***@', $message) ?? $message;
        $message = preg_replace('/(password|passwd|pwd|pass)(\s*=\s*)[^\s&;,)\]]+/i', '$1$2***', $message) ?? $message;
        $message = preg_replace('/(api[_-]?key|auth[_-]?token)(\s*[=:]\s*)[^\s&;,)\]]+/i', '$1$2***', $message) ?? $message;
        $message = preg_replace('/\bbearer\s+[^\s&;,)\]]+/i', 'bearer ***', $message) ?? $message;
        $message = preg_replace('/\btoken\s*=\s*[^\s&;,)\]]+/i', 'token=***', $message) ?? $message;
        $message = preg_replace('/(private[_-]?key|secret|client[_-]?secret)(\s*=\s*)[^\s&;,)\]]+/i', '$1$2***', $message) ?? $message;
        $message = preg_replace('/AKIA[0-9A-Z]{16}/i', 'AKIA***', $message) ?? $message;

        return preg_replace(
            '/\b(10\.\d{1,3}\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2[0-9]|3[0-1])\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3})\b/',
            '***.*.*.*',
            $message
        ) ?? $message;
    }
}
