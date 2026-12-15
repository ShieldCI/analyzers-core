<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Where lines end, as PHP's lexer counts them: at "\r\n", at a lone "\r" and at "\n" (#258).
 *
 * A line number from the AST or the tokenizer counts lines that way, so a helper that looks a
 * line up by number has to split the same way, or it names the wrong line - or none - in a
 * file whose lines end in a lone "\r", or that mixes endings.
 *
 * A "\r\n" is one line end. The line before it keeps the "\r" wherever a line is given
 * without its "\n" (split()), as a CRLF line always has, so LF and CRLF text splits exactly as
 * `explode("\n", ...)` and file() split it.
 *
 * @internal Not part of the public API; it may change or go away in any release.
 */
final class LineEnds
{
    /**
     * Each place a line ends, without the "\r" of a "\r\n": a "\n", or a "\r" not followed by
     * one.
     */
    public const PATTERN = '/\n|\r(?!\n)/';

    /**
     * $text's lines as `explode("\n", $text)` gives them, split at a lone "\r" too, which no
     * line keeps: text ending in a line end has a last empty line, and empty text is one
     * empty line.
     *
     * @return non-empty-list<string>
     */
    public static function split(string $text): array
    {
        if (! self::hasLoneCarriageReturn($text)) {
            return explode("\n", $text);
        }

        return preg_split(self::PATTERN, $text) ?: [$text];
    }

    /**
     * $text's lines as file() gives them, split at a lone "\r" too: each line keeps its line
     * end, "\n", "\r\n" or "\r", a last line without one is kept, nothing follows a final line
     * end, and empty text has no lines.
     *
     * @return list<string>
     */
    public static function splitKeepingEnds(string $text): array
    {
        if (! self::hasLoneCarriageReturn($text)) {
            $lines = explode("\n", $text);
            $last = array_pop($lines);

            foreach ($lines as $i => $line) {
                $lines[$i] = $line."\n";
            }

            if ($last !== '') {
                $lines[] = $last;
            }

            return $lines;
        }

        // Every match is a line with its end, a line without one (the last), or a bare end:
        // never empty, so no match is tried at each byte as a zero-width split would.
        preg_match_all('/[^\r\n]++(?:\r\n?|\n)?|\r\n?|\n/', $text, $matches);

        return $matches[0];
    }

    /**
     * How many line ends $text holds.
     */
    public static function count(string $text): int
    {
        return substr_count($text, "\n") + substr_count($text, "\r") - substr_count($text, "\r\n");
    }

    /**
     * Whether $text has a "\r" that is not part of a "\r\n". Without one, "\n" alone ends
     * every line, and explode() splits as fast as anything can. A text with no "\r" at all is
     * answered without a regex.
     */
    private static function hasLoneCarriageReturn(string $text): bool
    {
        return str_contains($text, "\r") && preg_match('/\r(?!\n)/', $text) === 1;
    }
}
