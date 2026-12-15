<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShieldCI\AnalyzersCore\Support\LineEnds;

/**
 * LineEnds splits where PHP's lexer ends a line: at "\r\n", a lone "\r" and "\n" (#258).
 */
class LineEndsTest extends TestCase
{
    /**
     * @param  list<string>  $split
     * @param  list<string>  $keepingEnds
     */
    #[DataProvider('texts')]
    public function testSplitsWhereThePhpLexerEndsALine(string $text, array $split, array $keepingEnds): void
    {
        $this->assertSame($split, LineEnds::split($text));
        $this->assertSame($keepingEnds, LineEnds::splitKeepingEnds($text));
        $this->assertSame(count($split) - 1, LineEnds::count($text));
        $this->assertSame($text, implode('', $keepingEnds));

        // The last line number the tokenizer reaches is the last line split() gives.
        $tokens = \PhpToken::tokenize('<?php '.$text.' ;');
        $last = $tokens[count($tokens) - 1];
        $this->assertSame(count($split), $last->line);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function texts(): array
    {
        return [
            'empty' => ['', [''], []],
            'no line end' => ['a', ['a'], ['a']],
            'LF' => ["a\nb\n", ['a', 'b', ''], ["a\n", "b\n"]],
            'CRLF' => ["a\r\nb", ["a\r", 'b'], ["a\r\n", 'b']],
            'lone CR' => ["a\rb\r", ['a', 'b', ''], ["a\r", "b\r"]],
            'mixed' => ["a\r\r\n\n\rb", ['a', "\r", '', '', 'b'], ["a\r", "\r\n", "\n", "\r", 'b']],
        ];
    }

    /**
     * LF and CRLF text splits exactly as explode("\n") and file() split it.
     */
    public function testLfAndCrlfTextSplitsAsBefore(): void
    {
        foreach (["a\nb\n", "a\r\nb\r\n", "a\r\nb\nc", "\n\n", "a\r\n\r\n"] as $text) {
            $this->assertSame(explode("\n", $text), LineEnds::split($text));
            $this->assertSame(preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY), LineEnds::splitKeepingEnds($text));
        }
    }
}
