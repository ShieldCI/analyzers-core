<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * PhpToken::tokenize() a piece at a time, for callers that read the tokens once and in order.
 *
 * A token costs about 160 bytes, so the tokens of a multi-megabyte file (a Composer
 * autoload_static.php) do not fit in memory_limit=128M together (#292). The source is lexed
 * here one window at a time: the tokens up to the window's last safe cut make a piece, and the
 * next window starts at that cut, behind a `<?php ` of its own. Put back together, the pieces
 * are exactly the tokens of the whole source: ids, text, positions and lines.
 *
 * A cut is made right after a `,` or `;` in code and nowhere else. No token starting there
 * depends on the text before it, and callers may rely on it: **every piece but the last ends
 * in a `,` or `;` token**. Both are needed, since a classmap is one array without a `;`.
 *
 * A window with no safe cut is doubled and lexed again. One string or heredoc full of variables,
 * or one long expression without a `,`, has none inside, and there is none after a token whose
 * kind the lexer may settle further on (see seesPastCode()), so such source is still lexed whole.
 *
 * @internal Not part of the public API; it may change or go away in any release.
 */
final class TokenPieces
{
    /**
     * Bytes lexed at a time. Source up to this long is one piece, lexed in a single call.
     */
    public const WINDOW = 65536;

    /**
     * The tokens seesPastCode() is asked about: `yield`, `yield from`, `&` and `enum`, which is
     * a plain name when the window cuts off what follows it.
     */
    private const LOOKS_AHEAD = [
        T_ENUM => true, T_STRING => true, T_YIELD => true, T_YIELD_FROM => true,
        T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG => true, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG => true,
    ];

    /**
     * Every token lastSafeCut() does not pass over: `,`, `;`, `"`, backtick, `[`, `]`, `{`, `}`
     * and the rest by name. One lookup, as most tokens of a large input are none of these.
     */
    private const SCANNED = self::LOOKS_AHEAD + [
        44 => true, 59 => true, 34 => true, 96 => true, 91 => true, 93 => true, 123 => true, 125 => true,
        T_START_HEREDOC => true, T_END_HEREDOC => true, T_CURLY_OPEN => true, T_DOLLAR_OPEN_CURLY_BRACES => true,
        T_ENCAPSED_AND_WHITESPACE => true, T_HALT_COMPILER => true,
    ];

    /**
     * The tokens of $code in order, as one list per piece; at least one piece.
     *
     * @param  positive-int  $window
     * @return \Generator<int, list<\PhpToken>, void, void>
     */
    public static function of(string $code, int $window = self::WINDOW): \Generator
    {
        $length = strlen($code);
        $start = 0;
        $line = 1;
        $size = $window;

        while ($start + $size < $length) {
            $tokens = self::tokenizeFrom($code, $start, $size, $line);
            $cut = self::lastSafeCut($tokens);

            if ($cut === null) {
                unset($tokens);
                $size *= 2;

                continue;
            }

            array_splice($tokens, $cut + 1);
            $start = $tokens[$cut]->pos + 1;
            $line = $tokens[$cut]->line;
            $size = $window;

            yield $tokens;

            unset($tokens); // not held while the next window is lexed
        }

        yield self::tokenizeFrom($code, $start, $length, $line);
    }

    /**
     * The tokens of at most $size bytes of $code from $start on, a cut or the start of the
     * source, with their positions and lines in $code.
     *
     * @return list<\PhpToken>
     */
    private static function tokenizeFrom(string $code, int $start, int $size, int $line): array
    {
        if ($start === 0) {
            return array_values(@\PhpToken::tokenize(substr($code, 0, $size)));
        }

        $openTag = '<?php ';
        $tokens = array_slice(@\PhpToken::tokenize($openTag.substr($code, $start, $size)), 1);

        foreach ($tokens as $token) {
            $token->pos += $start - strlen($openTag);
            $token->line += $line - 1;
        }

        return array_values($tokens);
    }

    /**
     * The index of the last `,` or `;` in a window's tokens after which the source can be cut,
     * or null when there is none. The window may end inside any token, so only what it shows
     * for certain counts: a string or comment it cuts off runs to its end, and has no token
     * after it.
     *
     * Not after:
     *  - a `,` or `;` inside an open string, backtick command or heredoc, or the braces of
     *    one: the lexer would need to know what it is in. Whatever is left open by broken code
     *    only means no cut;
     *  - `__halt_compiler`, behind which nothing is code;
     *  - a token whose kind the lexer may settle by text past the window, see seesPastCode().
     *
     * @param  list<\PhpToken>  $tokens
     */
    private static function lastSafeCut(array $tokens): ?int
    {
        $cut = null;
        // What is open, innermost last: the id of the token that closes it, or 93 (`]`) for the
        // offset of a simple `"$a[0]"`, in which a quote or a brace is a lone character.
        $open = [];
        $closer = null;

        foreach ($tokens as $i => $token) {
            $id = $token->id;

            if (! isset(self::SCANNED[$id])) {
                continue;
            }

            if ($closer === null && ($id === 44 || $id === 59)) { // `,`, `;`
                $cut = $i;
            } elseif ($id === $closer || ($closer === 93 && $id === T_ENCAPSED_AND_WHITESPACE)) {
                // Text in an offset is an error that ends it.
                array_pop($open);
                $closer = $open === [] ? null : $open[count($open) - 1];
            } elseif ($closer === 93) {
                continue;
            } elseif ($id === 34 || $id === 96 || $id === T_START_HEREDOC) { // `"`, backtick
                $open[] = $closer = $id === T_START_HEREDOC ? T_END_HEREDOC : $id;
            } elseif ($closer !== null && ($id === 123 || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES)) { // `{`
                $open[] = $closer = 125;
            } elseif ($closer !== null && $closer !== 125 && $id === 91) { // `[`
                $open[] = $closer = 93;
            } elseif ($id === T_HALT_COMPILER || (isset(self::LOOKS_AHEAD[$id]) && self::seesPastCode($tokens, $i))) {
                break;
            }
        }

        return $cut;
    }

    /**
     * Whether the lexer may look past code to tell what the token at $i is.
     *
     * It reads `enum`, `yield` and `&` together with the whitespace and comments after them and
     * the start of what comes next (`enum Suit`, `yield from`, `&$a`). Most of the time nothing
     * but trivia is skipped, and the window shows as much as the whole source does. But this
     * look-ahead takes a `//` or `#` comment to run to the end of the line even where a `?>`
     * ends it, and a `#` with nothing after it on its line to include the next line. The text
     * it skips then is code to everyone else and can hold a cut, with what decides beyond it.
     *
     * @param  list<\PhpToken>  $tokens
     */
    private static function seesPastCode(array $tokens, int $i): bool
    {
        $token = $tokens[$i];

        if ($token->id === T_YIELD_FROM) {
            // The longest match wins: there may be a second `from` further on.
            return preg_match('/#[\r\n]/', $token->text) === 1;
        }

        if ($token->id === T_STRING && strcasecmp($token->text, 'enum') !== 0) {
            return false;
        }

        $lineComment = false;

        for ($i++; isset($tokens[$i]) && $tokens[$i]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]); $i++) {
            $text = $tokens[$i]->text;

            if ($text === '#') {
                return true;
            }

            $lineComment = str_starts_with($text, '//') || str_starts_with($text, '#');
        }

        return $lineComment && isset($tokens[$i]) && $tokens[$i]->id === T_CLOSE_TAG;
    }
}
