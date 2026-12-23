<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Helper utilities for message formatting and sanitization.
 */
class MessageHelper
{
    /**
     * Returned in place of the message when a redaction pattern fails to run (for
     * example on hitting pcre.backtrack_limit). Failing closed keeps an unredacted
     * message from leaking when the regex engine gives up.
     */
    private const REDACTION_FAILED = '[error message withheld: redaction failed]';

    /**
     * Whether an outcome word may be kept before a JSON escape and prose (OUTCOME_JSON_TAIL);
     * off for the run of sanitizeErrorMessage() that gives the message as before.
     */
    private static bool $keepJsonTails = true;

    /** Whether a run kept an outcome word, or a floor value, before such an escape and prose. */
    private static bool $keptJsonTail = false;

    /**
     * The previous release's seven redaction patterns, each with the number of the
     * group that holds the text it replaced. The pattern text is the previous
     * release's VERBATIM, except that the value part of the four key patterns and of
     * the two token patterns is wrapped in one extra capturing group, and that the
     * password, API key, bearer, token and AWS key patterns start with (*NO_START_OPT).
     * That option changes no match: it only stops PCRE2 without JIT (pcre.jit=0) from
     * searching ahead from every start, to the end of the message, either for the
     * pattern's required code unit (a long run of 'a' or of "bearer ") or, for a caseless
     * pattern with one fixed first letter or one required letter, for each case of that
     * letter apart, which runs to the end whenever one case never occurs again
     * ("token=1.0 " repeated, or "aN" for the Authorization rule's required "n"). Run
     * once per match or start, either search costs quadratic time. The same holds for
     * the caseless rules in redact() that start with (*NO_START_OPT). Do not loosen or "fix" these:
     * they define the compatibility floor (see previousReleaseValues()).
     */
    private const PREVIOUS_RELEASE_PATTERNS = [
        ['#(\w+://)([^/\s]+)@#i', 2],
        ['/(*NO_START_OPT)(password|passwd|pwd|pass)(\s*=\s*)([^\s&;,)\]]+)/i', 3],
        ['/(*NO_START_OPT)(api[_-]?key|auth[_-]?token)(\s*[=:]\s*)([^\s&;,)\]]+)/i', 3],
        ['/(*NO_START_OPT)\bbearer\s+([^\s&;,)\]]+)/i', 1],
        ['/(*NO_START_OPT)\btoken\s*=\s*([^\s&;,)\]]+)/i', 1],
        ['/(private[_-]?key|secret|client[_-]?secret)(\s*=\s*)([^\s&;,)\]]+)/i', 3],
        ['/(*NO_START_OPT)AKIA[0-9A-Z]{16}/i', 0],
    ];

    /**
     * A run of ANSI (ECMA-48) escape sequences, removed from the redacted message
     * before the second pass, so that a colour code glued to a key
     * ("\e[33mpassword\e[0m: x") cannot stop it being read as one (see
     * redactSensitiveInfo() and removeEscapeRun()). Each sequence is one of:
     * - a CSI: ESC [, parameter bytes, intermediate bytes, one final byte (colours,
     *   cursor and erase codes); without parameter bytes, a letter final follows the
     *   rule below for letters, since "\e[password" is a stray ESC before "[password",
     *   except m and K (reset, erase line), which grep --color and git --color-words emit
     *   bare before a word; those two are a stray ESC only as the first sequence of a run
     *   at the start of a line, before a word that closes a bracket ("\e[mysql] connection
     *   refused" is "[mysql] ..."), and a reset everywhere else, whatever comes before it
     *   ("forge\e[mSecret]", "list[\e[31m-\e[mword]", "[\e[mlocal]");
     * - a string: OSC (ESC ]), DCS (ESC P), SOS (ESC X), PM (ESC ^) or APC (ESC _), up
     *   to BEL or ST (ESC \) on the same line (hyperlinks, window titles);
     * - a charset designation, ESC ( ) * or + then B (ASCII), A (UK) or 0 (line
     *   drawing), as tput sgr0 emits;
     * - a two-byte sequence terminals emit on their own: ESC 7 / 8 (save, restore the
     *   cursor), = / > (keypad modes), \ (a stray ST), c (reset), D E H M (index, next
     *   line, tab set, reverse index), N (single shift), Z (identify).
     * A letter final counts only when no word character follows it, so a stray ESC
     * before a word ("\epassword=x", "\eAKIA...") is not read as a sequence that eats
     * the word's first letter. Anything else after ESC, and an incomplete sequence,
     * matches nothing: its ESC is folded like any other control character and the text
     * after it is kept. Every part is possessive and none runs past a control
     * character, ESC included, so a scan from one ESC stops at the next: however long
     * a sequence is, the scan stays linear (also without JIT).
     *
     * One match takes at most ESCAPE_RUN_CHUNK sequences: every sequence a match takes
     * counts towards pcre.backtrack_limit, so one match of a long unbroken run would
     * fail and withhold the message. Use escapeRuns() or escapeRunAt(), which join the
     * matches that meet back into one run; a later match starts with FIRST_ESCAPE,
     * which reads a sequence as the rest of a run does wherever a sequence ends right
     * before it.
     */
    private const ESCAPE_SEQUENCE = '/'.self::FIRST_ESCAPE.'(?:\x1B(?:'.self::ESCAPE_CSI_START.'[mK]'.self::ESCAPE_SEQUENCE_END.')){0,'.(self::ESCAPE_RUN_CHUNK - 1).'}+/';

    /** The most escape sequences one ESCAPE_SEQUENCE match takes. */
    private const ESCAPE_RUN_CHUNK = 50;

    /** The first sequence of an ESCAPE_SEQUENCE run, without the pattern's delimiters. */
    private const FIRST_ESCAPE = '\x1B(?:'.self::ESCAPE_CSI_START.'[mK](?:(?<=[^\r\n]\x1B\[[mK])|(?![A-Za-z0-9_]*+\]))'.self::ESCAPE_SEQUENCE_END.')';

    /**
     * One escape sequence, as the first of an ESCAPE_SEQUENCE run: for a caller that only
     * asks whether a sequence starts somewhere, which a run would answer by reading on
     * through every sequence after it, possibly to the end of the message.
     */
    private const SINGLE_ESCAPE = '/'.self::FIRST_ESCAPE.'/';

    /** ESCAPE_SEQUENCE's alternatives after the ESC, up to a bare m or K final. */
    private const ESCAPE_CSI_START = '\[(?:[\x30-\x3F]++[\x20-\x2F]*+[\x40-\x7E]'
        .'|[\x20-\x2F]*+(?:[\x40\x5B-\x60\x7B-\x7E]|[A-Za-z](?![A-Za-z0-9_])|';

    /** ESCAPE_SEQUENCE's alternatives after a bare m or K final. */
    private const ESCAPE_SEQUENCE_END = '))|[\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\)'
        .'|[()*+](?:0|[AB](?![A-Za-z0-9_]))|[78=>\\\\]|[cDEHMNZ](?![A-Za-z0-9_])';

    /** What a removed escape run may sit before and still leave nothing: punctuation that ends a value. */
    private const ESCAPE_RUN_CLOSER = ':=,;.!?)]}';

    /** What a removed escape run may sit after and still leave nothing: a quote that opens a string. */
    private const ESCAPE_RUN_OPENER = '"\'`';

    /**
     * A Bearer token after its scheme (see redact()). (*NO_START_OPT) changes no match;
     * without JIT it keeps a long run of "bearer " linear (see PREVIOUS_RELEASE_PATTERNS).
     */
    private const BEARER_TOKEN = '/(*NO_START_OPT)\b(bearer)[ \t]++(?!\*\*\*)(?:[^\s&;,)\]\x1B]++|\x1B(?:\[[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E]|[\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\))(?=[^\s&;,)\]])|\x1B(?![\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\)))++/i';

    /**
     * The start of a quoted value right before a Bearer token, under a quoted key
     * ({"msg":", {'msg':', {\\"Authorization\\":\\"), at the end of what precedes the token:
     * the key and the quote, double or single, plain or JSON-escaped, that opens the value.
     * The key and the value have the same kind of quote (see redactBearerToken()).
     */
    private const NON_SECRET_STRING_START = '/(?:\A|[{,\[\s])(?<q>\\\\?+["\'])(?<key>[\w.-]++)\k<q>[ \t]*+:[ \t]*+(?<quote>\k<q>)\z/';

    /**
     * The same start in a pair that is not JSON: a quoted key and '=>' or ':' (['msg'=>',
     * {'msg': "), or an unquoted key and ':', '=>' or '=' ({msg:', msg => ", msg='); or a
     * string with no key, a call argument or a list item (log(', [', , '). The value's
     * quote may be of either kind, whatever the key's.
     */
    private const NON_SECRET_PAIR_START = '/(?:(?:\A|[{,\[(\s])(?<q>\\\\?+["\'])?+(?<key>[\w.-]++)(?(<q>)\k<q>[ \t]*+(?:=>|:)|[ \t]*+(?:=>|==?+|:))|\A|[(\[,])'
        .'[ \t]*+(?<quote>\\\\?+["\'])\z/';

    /** How far before an unquoted key quoteBefore() looks for the quote of a string around it. */
    private const QUOTE_BEFORE_REACH = 128;

    /** Literal values the floor does not scrub (compared case-insensitively). */
    private const FLOOR_KEEP_WORDS = ['null', 'true', 'false', 'none', 'undefined'];

    /**
     * Ordinary words that a value may be ("token=invalid (the session is invalid)"):
     * the stop words of COLON_STOP_WORD with 4 letters or more, and "expired". The
     * floor scrubs such a value, all lower case, only where the previous release hid
     * it, right after its key, and not from the rest of the message (see
     * scrubAfterPreviousReleaseKeys()). Compared case-sensitively.
     */
    private const FLOOR_ORDINARY_WORDS = ['must', 'missing', 'required', 'expected', 'empty', 'invalid', 'unset', 'cannot', 'should',
        'does', 'command', 'unbound', 'readonly', 'incorrect', 'expired'];

    /**
     * What a value may hold of an escape sequence that runs past its end, when it
     * stopped inside one (see valueEnd()): the ESC, then a CSI's '[' and parameter
     * bytes, or a string sequence's introducer and number ("abc\e]8;;url\e\\").
     */
    private const VALUE_ESCAPE_TAIL = '/\A\x1B(?:\[[\x30-\x3F]*+|[\]PX^_]\d*+)?\z/';

    /**
     * A closing tag that ends a value, as Symfony's console tags write one ("</error>"):
     * a named tag followed by the end of the text or whitespace, after any further
     * closing tags and colour codes ("</error></>", "</b>\e[0m"). A tag with anything
     * else after it ("</a>.v7Ux9", "</b>2xyz") and the bare "</>" may be part of the value.
     * (*NO_START_OPT) changes no match; with JIT it stops PCRE2 from scanning to the end
     * of the message for the required '>' from every offset it is tried at.
     */
    private const CLOSING_TAG = '/(*NO_START_OPT)\G'.self::CLOSING_TAG_TEXT.'/';

    private const CLOSING_TAG_TEXT = '<\/[A-Za-z][\w-]*+>(?:<\/[A-Za-z]?[\w-]*+>|\x1B\[[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E])*+(?=\s|\z)';

    /**
     * A closing tag after an outcome word (OUTCOME_VALUE), as Symfony's console writes one: a
     * named tag, the bare "</>" or a style tag ("</fg=red;options=bold>", CONSOLE_CLOSER), then
     * any further closing tags and colour codes, then whitespace or the end, as CLOSING_TAG
     * reads one. Only there: a secret may end in "</>" ("hunter2xyz</>"), so a value is
     * not cut at one. A tag with anything else after it ("expired</>x") is not one.
     */
    private const OUTCOME_CLOSING_TAG = self::CONSOLE_CLOSER.'(?:'.self::CONSOLE_CLOSER.'|\x1B\[[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E])*+(?=\s|\z)';

    /**
     * One closing console tag: "</>", a named one ("</info>"), or a style one in Symfony's own
     * grammar ("</fg=red;options=bold>", CONSOLE_STYLE). Nothing else may stand after the
     * '/': a value may ("</a=hunter2xyz>", "</fg=hunter2xyz>").
     */
    private const CONSOLE_CLOSER = '<\/(?:'.self::CONSOLE_STYLE.'(?:;'.self::CONSOLE_STYLE.')*+|[A-Za-z][\w-]*+)?+>';

    /**
     * One part of a Symfony console style tag: fg= or bg= with a colour Symfony names
     * (bright- variants included) or a #hex colour, or options= with its options, ','-separated.
     * Not href=, whose link may hold anything.
     */
    private const CONSOLE_STYLE = '(?:[fb]g=(?:(?:bright-)?+(?:black|red|green|yellow|blue|magenta|cyan|white|gray|default)|\#(?:[0-9A-Fa-f]{6}|[0-9A-Fa-f]{3}))'
        .'|options=(?:bold|underscore|blink|reverse|conceal)(?:,(?:bold|underscore|blink|reverse|conceal))*+)';

    /** A run of escape sequences that holds a string sequence (OSC, DCS, SOS, PM, APC), whose text a guard must still see. */
    private const STRING_SEQUENCE = '/\x1B[\]PX^_]/';

    /**
     * The most distinct values the floor scrubs, each counted once as read without its
     * escape sequences, so a coloured value counts as the same value uncoloured. A
     * message holding more fails closed: scrubbing is a pass over the message per
     * distinct value length, so an unbounded count would let one message cost
     * quadratic time. For the same reason the values as written, which hold one value
     * in each of its colourings, may number at most four times as many.
     */
    private const FLOOR_VALUE_CAP = 1000;

    /**
     * A complete string sequence (OSC, DCS, SOS, PM, APC): its introducer, its text, and
     * a look-ahead for the BEL or ST that ends it, which the match leaves in place.
     */
    private const COMPLETE_STRING_SEQUENCE = '/(\x1B[\]PX^_])([^\x00-\x1F\x7F]*+)(?=\x07|\x1B\\\\)/';

    /**
     * How the text of a string sequence ends when the value it introduces may follow
     * its BEL or ST: in anything but a word character, or in a "-p" flag of its own,
     * which takes a MySQL password glued to it (see emptyStringSequences()).
     */
    private const OPEN_STRING_SEQUENCE_END = '/(?:[^A-Za-z0-9_]|(?<![^ \t])-p)\z/';

    /** The text of a string sequence: its introducer and what follows up to the first control character. */
    private const STRING_SEQUENCE_TEXT = '/\x1B[\]PX^_][^\x00-\x1F\x7F]*+/';


    /**
     * The length from which a part of a value that escapes set apart is scrubbed
     * elsewhere on its own even when it holds letters only (see credentialParts()):
     * 16, since an English word or identifier that long is rare, where shorter ones
     * ("database", "localhost", "production") are what grep highlights.
     */
    private const CREDENTIAL_PART_LENGTH = 16;

    /** Characters of a "word" value, matched only as a whole word by the scrub. */
    private const WORD_CHARACTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

    /** A camelCase word-part boundary (fooBar, CSRFToken), whatever the case flag. */
    private const CAMEL_BOUNDARY = '(?-i:(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z]))';

    /**
     * Key names that hold a secret in an assignment (key=value, key => value,
     * "key": value), tested against the END of the key. The long words also match
     * glued to any prefix (PGPASSWORD, dbpassword, oauthtoken, userpass), except
     * the English words ending in "pass"; the rest need a word-part boundary.
     * Plurals, *_count, *_ttl and file names never end in a key word.
     */
    private const ASSIGNMENT_KEY = '/(?:passw(?:or)?d|pwd|secret|token|api[_.-]?key|(?<!by|com|tres|sur|over|under)pass'
        .'|(?:\A|[_.-]|'.self::CAMEL_BOUNDARY.')(?:passphrase|credential|auth|(?<=_)session'
        .'|(?:api|app|access|private|encryption|signing|secret)[_.-]?key))\z/i';

    /**
     * Key names that hold a secret in the bare "key: value" form, which is also how
     * prose reads, so: boundary-only matching (apikey and authtoken excepted), and no
     * "pass" or "auth".
     */
    private const COLON_KEY = '/(?:api[_.-]?key|auth[_.-]?token|(?:\A|[_.-]|'.self::CAMEL_BOUNDARY.')(?:passw(?:or)?d|passphrase|pwd'
        .'|secret|token|credential|(?<=_)session|(?:api|app|access|private|encryption|signing|secret)[_.-]?key))\z/i';

    /**
     * Single-word keys. Only these get the bare-form prose guards (a word in front,
     * a short number after), because "Invalid token: 3" reads as prose while a
     * compound key such as api_key or DB_PASSWORD is a key wherever it appears.
     */
    private const BARE_KEY_WORDS = ['password', 'passwd', 'passphrase', 'pwd', 'secret', 'token', 'credential'];

    /**
     * A key=value pair as a blank-separated word, anchored where the word starts: user=bob,
     * --user=bob, (user=bob, $user=bob, user[name]=bob, or a pair within the word after a
     * query character or a quote ({"message":"user=bob, 'user=bob, `user=bob, <user=bob,
     * /login?user=bob, &a=b); see followsKeyedValue(). It starts prose, as it would alone,
     * when its key carries a message (error=invalid, error_msg=bad: MESSAGE_KEY,
     * MESSAGE_KEY_PART) or its value opens a quote (msg="Invalid) or is one capitalised
     * word (msg=Unexpected).
     */
    private const KEYED_PAIR_START = '/\G(?:[(\[{$]?+|\S*?[?&"\'`<])-*+(?!'.self::MESSAGE_KEY.'(?:\[[\w.-]*+\])*+=|[\w.-]*?'.self::MESSAGE_KEY_PART.')'
        .'[\w.-]++(?:\[[\w.-]*+\])*+=(?![\\\\"\'`]|[A-Z][a-z]*+(?!\S))/A';

    /**
     * Keys whose value is a message (logfmt's msg=, error=, reason=), whole and in any case.
     */
    private const MESSAGE_KEY = '(?i:msg|errmsg|message|error|err|reason|details?+|description|desc|cause|status|text|title|summary|hint)';

    /**
     * A message word as one part of a key, split at _ . - or a camel-case boundary
     * (error_msg, errorMessage, error.message, errors, exception, failure_reason, event).
     */
    private const MESSAGE_KEY_PART = '(?:(?<![A-Za-z0-9])|(?<=[a-z0-9])(?=[A-Z]))(?i:msg|message|error|err|exception|failure|reason|event|detail)(?i:s)?+(?![a-z0-9])';

    /**
     * What may follow the closing quote of a value that ends a sentence ("x".), as
     * isBoundedValue() reads it: an ellipsis, a full stop, '!', '?', ';', or ':' before a
     * blank or the end.
     */
    private const SENTENCE_AFTER_QUOTE = '/\G(?:\.{1,3}+|[!?;]|\xE2\x80\xA6|:(?=[ \t]|\z))?+'.self::AFTER_CLOSING_QUOTE.'/';

    /**
     * A key and an assignment separator that end a value (password: "x token=), whose
     * own value could start on the next line; see isBoundedValue().
     */
    private const ASSIGNMENT_AT_END = '/(?<![\w.\\\\-])(?<open>(?<!\x1B)\[["\']?|\\\\?["\']|`)?(?<key>[\w.-]++)(?<close>["\']?\]|\\\\?["\']|`)?[ \t]*+(?:=>|==?+)[ \t]*+\z/';

    /**
     * A key and its separator. The key may sit in quotes (also JSON-escaped ones),
     * backticks or brackets (SQL, print_r, var_dump); it is a possessive run, so a
     * long word is scanned once, and it must end the way a key word ends, so most
     * words never become candidates. Whether the key names a secret, and what its
     * value is, is decided in redactKeyedSecrets(), so a rejected candidate consumes
     * only its own key and separator. After '=' or '=>' the value may start on the
     * next line, as master allowed; after ':' it must be on the same line. The '[' of
     * an escape sequence ("\e[1mtoken: x") does not open a bracketed key, so the value
     * does not stop at the next '['.
     */
    private const KEY_CANDIDATE = '/(?<![\w.\\\\-])'.self::KEY_AND_SEPARATOR.'/';

    private const KEY_AND_SEPARATOR = '(?<open>(?<!\x1B)\[["\']?|\\\\?["\']|`)?(?<key>[\w.-]++)'
        .'(?i:(?<=pass|pwd|word|swd|phrase|secret|token|credential|auth|key|session|confirmation))'
        .'(?<close>["\']?\]|\\\\?["\']|`)?(?<sep>[ \t]*+(?:(?:=>|==?(?![=>]))\s*+|:(?![:\/])[ \t]*+))';

    /**
     * KEY_WORD_AFTER_ESCAPE: a word that ends the way a key does, with no separator
     * needed, after a sequence that a plain value would once have stopped in.
     *
     * KEY_AFTER_ESCAPE: a key and its separator, or an Authorization or Cookie label, right where an escape run
     * ends inside a plain value ("abc\e[0mapi_key: x"): the value stops before the run,
     * so it does not take the key (see valueBeforeKey()).
     */
    private const KEY_WORD_AFTER_ESCAPE = '/\G[\[{"\'`]?(?:proxy-)?[\w.-]++'
        .'(?i:(?<=pass|pwd|word|swd|phrase|secret|token|credential|auth|key|session|confirmation|authorization|cookie))(?![\w.-])/';

    private const KEY_AFTER_ESCAPE = '/\G(?:'.self::KEY_AND_SEPARATOR.'|["\']?(?:proxy-)?authorization["\']?[ \t]*+(?:=>|=|:(?!:))|(?:set-)?cookie[ \t]*+:)/i';

    private const DOUBLE_QUOTED = '"'.self::DOUBLE_QUOTED_TEXT.'"';

    private const SINGLE_QUOTED = '\''.self::SINGLE_QUOTED_TEXT.'\'';

    /**
     * The text of a quoted string, up to its closing quote: a backslash escapes the
     * character after it, except the backslash of the ST (ESC \) that ends a string
     * sequence opened in the text, such as an OSC 8 hyperlink ("\e]8;;url\e\\"), which
     * is read whole, so the quote after it still closes the string. A stray ST is an
     * ESC and an escaping backslash, as before.
     */
    private const DOUBLE_QUOTED_TEXT = '(?:[^"\\\\\r\n\x1B]++|'.self::QUOTED_STRING_SEQUENCE.'|\x1B|\\\\.)*+';

    private const SINGLE_QUOTED_TEXT = '(?:[^\'\\\\\r\n\x1B]++|'.self::QUOTED_STRING_SEQUENCE.'|\x1B|\\\\.)*+';

    /**
     * The text of a JSON-escaped string, after its \" and up to the next \": a quote or
     * a backslash encoded twice (\\\" or \\\\, a JSON string inside a JSON string) is
     * text, read whole before the pair it starts with, so its last \" does not close
     * the string; any other backslash not before a quote escapes the character after it.
     */
    private const ESCAPED_QUOTED_TEXT = '(?:[^"\\\\\r\n]++|\\\\{3}["\\\\]|\\\\(?!")[^\r\n])*+';

    /**
     * A value that holds nothing but complete JSON-escaped strings (ESCAPED_QUOTED_TEXT)
     * and bare JSON scalars (JSON_SCALAR) between brackets, braces, parentheses, ',' ':'
     * and blanks ([\"a\",\"b\"], [\"x\",481516234]): then each string and each scalar
     * is redacted on its own (redactQuotedStrings()). Anything else in it, a word, a
     * plain quote, keeps the previous reading.
     */
    private const ESCAPED_STRINGS_ONLY = '/\A(?:[\s,:\[\]{}()]++|\\\\"'.self::ESCAPED_QUOTED_TEXT.'\\\\"|'.self::JSON_SCALAR.'(?![\w.+-]))*+\z/';

    /**
     * Each JSON-escaped string and each bare JSON scalar of a value ESCAPED_STRINGS_ONLY
     * takes, in order: a string is read whole first, so a number in it is not a scalar.
     */
    private const ESCAPED_STRING_OR_SCALAR = '/\\\\"'.self::ESCAPED_QUOTED_TEXT.'\\\\"|'.self::JSON_SCALAR.'(?![\w.+-])/';

    /** A bare JSON scalar: true, false, null or a number (-12.5e3). Lower-case, as JSON writes them. */
    private const JSON_SCALAR = '(?:true|false|null|-?+\d++(?:\.\d++)?+(?:[eE][+-]?+\d++)?+)';

    /**
     * Call arguments that hold no bare word, long number or operator next to their quoted
     * strings: a comma-separated list, also in nested ( ) or [ ], of complete quoted
     * strings, variables and property reads ($y, $this->id, $a?->b), null, true, false and
     * numbers of up to three digits (a longer one may be a PIN).
     */
    private const PLAIN_ARGUMENTS = '/\A(?:[ \t(\[]*+(?:'.self::DOUBLE_QUOTED.'|'.self::SINGLE_QUOTED.'|\$[a-z_]\w*+(?:\??+->[a-z_]\w*+)*+'
        .'|(?:null|true|false|\d{1,3}+)(?![\w.]))?+[ \t)\]]*+(?:,|\z))*+\z/i';

    /**
     * A complete quoted string, plain or JSON-escaped, with no backslash or ESC in it, at
     * the start of a kept message's value (see keptMessage()).
     */
    private const KEPT_STRING = '/\G(?:(["\'])(?:(?!\1)[^\\\\\r\n\x1B])*+\1|\\\\(["\'])[^\\\\\r\n\x1B]*+\\\\\2)/';

    /** A string sequence (OSC, DCS, SOS, PM, APC) up to its BEL or ST, as ESCAPE_SEQUENCE reads one. */
    private const QUOTED_STRING_SEQUENCE = '\x1B[\]PX^_][^\x00-\x1F\x7F]*+(?:\x07|\x1B\\\\)';

    /**
     * Laravel validation rules and casts. Not "password": Sail's real default DB_PASSWORD is "password".
     * current_password takes a guard name; only a stock one (STOCK_GUARD), lower-case, makes it a rule.
     * different and same take a field name; only one of COMPARED_FIELD makes them a rule.
     */
    private const LARAVEL_RULE = '(?:required|nullable|sometimes|string|confirmed|hashed|encrypted|bail|filled|present'
        .'|(?-i:current_password:'.self::STOCK_GUARD.')|current_password|(?-i:(?:different|same):'.self::COMPARED_FIELD.')'
        .'|alpha_num|alpha_dash|email|(?:min|max|size|between|digits|digits_between):[\d,]++)';

    /**
     * The field a password is compared with by the different and same rules
     * (different:current_password, same:password_confirmation): an optional current_,
     * old_, new_ or previous_, then password, email, username or name, then an optional
     * _confirmation. Lower-case, as the current_password guard is, so another word in its
     * place (different:hunter2xyz, same:Password) is not a rule: a secret may stand there.
     */
    private const COMPARED_FIELD = '(?:current_|old_|new_|previous_)?+(?:password|email|username|name)(?:_confirmation)?+';

    /**
     * The guards a stock Laravel app defines (web, api) and the one Sanctum adds, as the
     * parameter of the current_password rule (current_password:web). A custom guard
     * (current_password:admin) is not kept: a secret may stand in its place.
     */
    private const STOCK_GUARD = '(?:web|api|sanctum)';

    /**
     * A stock guard right after current_password's bare ':', the rule's own shape
     * ("required|current_password:web|string"): the guard, then only more rules
     * (LARAVEL_RULE, each after a '|'), then what ends a rule: whitespace, ',', ')',
     * ']', the end, or a closing quote (also a JSON-escaped one) that ends its string
     * (AFTER_CLOSING_QUOTE), or a full stop that ends a sentence (before whitespace or
     * the end). So current_password:webhook123, current_password:web|x,
     * current_password:web'x and current_password:web.x are values. The guard is
     * case-sensitive, as Laravel reads it; the rules after it are not, as in RULE_VALUE.
     * The match is the run the scan then passes over (redactKeyedValue()), so a chain of
     * guard rules is read once, not again from each current_password: in it.
     */
    private const GUARD_RULE_VALUE = '/\G'.self::STOCK_GUARD.'(?i:\|'.self::LARAVEL_RULE.')*+(?:\\\\?+["\']'.self::AFTER_CLOSING_QUOTE.'|(?=[\s,)\]]|\.(?=\s|\z)|\z))/A';

    /**
     * A Composer package name, vendor/name, in Composer's own grammar: lower-case,
     * one slash, '_', '.' or '-' between the vendor's parts, and '_', '.', '-' or '--'
     * between the name's. Possessive throughout, so a long name is read once.
     */
    private const PACKAGE_NAME = '/\G'.self::PACKAGE_NAME_TEXT.'/A';

    /** PACKAGE_NAME's text, without its anchors. */
    private const PACKAGE_NAME_TEXT = self::PACKAGE_VENDOR_TEXT.'\/'.self::PACKAGE_PART_TEXT;

    /** The vendor half of PACKAGE_NAME_TEXT. */
    private const PACKAGE_VENDOR_TEXT = '[a-z0-9](?:[_.-]?+[a-z0-9]++)*+';

    /** The name half of PACKAGE_NAME_TEXT. */
    private const PACKAGE_PART_TEXT = '[a-z0-9](?:(?:[_.]|-{1,2}+)?+[a-z0-9]++)*+';

    /**
     * A Composer version constraint, in the shapes composer.json and Composer's output
     * use: groups joined by '|' or '||', each one version, or versions joined by
     * spaces, ',' or ' - ' that each carry an operator (^ ~ >= <= > < != =) or a '.' or
     * wildcard part (">=1.0 <2.0", "~1.2, !=1.5"): two bare numbers side by side
     * ("481 516", "1.0 2") are not a constraint. Each group is atomic and each repeat
     * possessive, and every item takes a digit, '*', "dev-", '@' or "self.", so a long
     * constraint is read once.
     */
    private const COMPOSER_CONSTRAINT = '(?>'.self::COMPOSER_JOINED_ITEM.'(?:(?:[ \t]*+,[ \t]*+|[ \t]++-[ \t]++|[ \t]++)'.self::COMPOSER_JOINED_ITEM.')*+'
        .'|'.self::COMPOSER_PLAIN_VERSION.')(?:[ \t]*+\|\|?+[ \t]*+(?>'.self::COMPOSER_JOINED_ITEM.'(?:(?:[ \t]*+,[ \t]*+|[ \t]++-[ \t]++|[ \t]++)'
        .self::COMPOSER_JOINED_ITEM.')*+|'.self::COMPOSER_PLAIN_VERSION.'))*+';

    /**
     * An item of COMPOSER_CONSTRAINT that may stand next to another: a version with an
     * operator, or one with a '.' or wildcard part (COMPOSER_DOTTED_VERSION).
     */
    private const COMPOSER_JOINED_ITEM = '(?>(?:\^|~|[<>]=?+|!=|=)[ \t]?+(?>'.self::COMPOSER_DOTTED_VERSION.'|'.self::COMPOSER_PLAIN_VERSION.')|'
        .self::COMPOSER_DOTTED_VERSION.')';

    /**
     * A version with a '.' or wildcard part: a first number of up to four digits
     * (2024.1.3), then '.' parts of up to three digits, '*' or 'x' ("1.x", "2.*", "*");
     * or one of the common branches (dev-main, dev-master, dev-develop, dev-trunk), a
     * stability flag alone ("@dev") or "self.version". Never an arbitrary branch, a
     * #commit reference or an inline alias. Longer runs of digits ("4815.1623",
     * "1.0.1234") may be a PIN.
     */
    private const COMPOSER_DOTTED_VERSION = '(?>v?+(?>\d{1,4}+(?!\d)(?:\.(?:\d{1,3}+(?!\d)|[*xX]))++|\*(?:\.(?:\d{1,3}+(?!\d)|[*xX]))*+)'
        .self::COMPOSER_VERSION_TAIL.'|dev-(?:main|master|develop|trunk)|@(?i:dev|alpha|beta|rc|stable)|self\.version)';

    /** A version without a '.' part: up to three digits (^2, 10), so "48151623" and "v1234" are none. */
    private const COMPOSER_PLAIN_VERSION = '(?>v?+\d{1,3}+(?!\d)'.self::COMPOSER_VERSION_TAIL.')';

    /**
     * What may follow a version's number: a stability suffix (-dev, -beta2, -RC.1, -p1,
     * -patch1, -a1, -b2) whose number has up to three digits, build metadata and a
     * stability flag (@dev, @beta). Build metadata is '+' and up to 20 bytes of runs of
     * letters and digits joined by '.' or '-', starting and ending with a letter or
     * digit, so a sentence's full stop stays outside it ("1.0.0+123. Next"); digits
     * alone only in runs of up to three ("+123", not "+20240101" or "+4815-1623"),
     * otherwise a letter within its first 20 bytes ("+exp.sha.5114f85").
     */
    private const COMPOSER_VERSION_TAIL = '(?:-(?i:dev|alpha|beta|rc|stable|patch|pl|p|a|b)(?:\.?+\d{1,3}+(?!\d))?+)?+'
        .'(?:\+(?![A-Za-z0-9.-]{21})(?:\d{1,3}+(?!\d)(?:[.-]++\d{1,3}+(?!\d))*+(?![A-Za-z0-9])'
        .'|(?=[0-9.-]{0,19}+[A-Za-z])[A-Za-z0-9]++(?:[.-]++[A-Za-z0-9]++)*+))?+(?:@(?i:dev|alpha|beta|rc|stable))?+';

    /**
     * A version constraint, or an inline alias of one ("dev-main as 1.0", "1.0.x-dev as
     * 1.0.0"): a constraint (COMPOSER_CONSTRAINT), then " as " and one version that is a
     * constraint on its own (COMPOSER_DOTTED_VERSION or COMPOSER_PLAIN_VERSION), as
     * Composer writes it, with a lower-case "as". Possessive, so a long run is read once.
     */
    private const COMPOSER_ALIASED = self::COMPOSER_CONSTRAINT.'(?:[ \t]++as[ \t]++(?>'.self::COMPOSER_DOTTED_VERSION.'|'.self::COMPOSER_PLAIN_VERSION.'))?+';

    /**
     * The value after a package-name key that holds no secret, anchored at the value:
     * a version constraint or an inline alias (COMPOSER_ALIASED), quoted with its closing
     * quote ending the string (AFTER_CLOSING_QUOTE), also JSON-escaped and after var_dump's
     * string(N) prefix, or bare; or the status word "abandoned", quoted or bare
     * (Package "vendor/jwt-auth": abandoned). A quoted one that another string literal
     * is joined to ('^2.0' . 'x') is a value, as the joined string may be
     * (NO_JOINED_LITERAL). A bare one ends where a plain value stops
     * (whitespace, ',', ';', ')', ']' or the end), or at a '.' or '}' right before one
     * of those, so text glued after it ("1.0}x", "abandoned.!x") makes it a value.
     */
    private const COMPOSER_VALUE = '/\G(?:string\(\d++\)[ \t]*+)?+(?:(?<q>\\\\?+["\'])(?:'.self::COMPOSER_ALIASED.'|(?i:abandoned))\k<q>'.self::NO_JOINED_LITERAL.self::AFTER_CLOSING_QUOTE
        .'|(?:'.self::COMPOSER_ALIASED.'|(?i:abandoned))(?=[.}]?+(?:[\s,;)\]]|\z)))/A';

    /**
     * After a kept quoted value: no string literal joined to it with '.' ('^2.0' . 'x',
     * 'required' . 'x'), since the joined literal may be the secret, unless that literal
     * is complete and a key separator (':', '=', '=>') follows it, or follows the last
     * of a run of joined literals ("^2.0" . "password": x, 'required'. 'a' . 'password'
     * => x): then that literal is the next key, which is read as one and judges its own
     * value, as before. A
     * quote after the '.' that closes the string around the value, as NOT_CONCATENATED
     * reads a closer (AFTER_CLOSING_QUOTE, then NOTHING_JOINED: no other quote of its
     * kind on the rest of the line), ends a sentence, not a join: ['msg' => 'Rule
     * "password" => "required".'].
     */
    private const NO_JOINED_LITERAL = '(?![ \t]*+\.[ \t]*+(?!(?:'.self::DOUBLE_QUOTED.'|'.self::SINGLE_QUOTED.')'
        .'(?:[ \t]*+\.[ \t]*+(?:'.self::DOUBLE_QUOTED.'|'.self::SINGLE_QUOTED.'))*+[ \t]*+[=:])'
        .'(?!(?<closerQuote>["\'])'.self::AFTER_CLOSING_QUOTE.self::NOTHING_JOINED.')["\'])';

    /**
     * Where composer audit --format=json names packages as keys: the '{' that opens the
     * value of its "abandoned" or "advisories" key (auditKeys()). Plain double quotes
     * only, so a JSON-escaped copy inside another string is none.
     */
    private const AUDIT_SECTION = '/\G"(?<section>abandoned|advisories)"[ \t\r\n]*+:[ \t\r\n]*+\{/A';

    /**
     * The '{' of an outermost JSON object whose first member is an AUDIT_SECTION, as
     * composer audit writes it: at the start of the message, or after blanks that follow
     * prose ("Audit {"), not after anything that makes it a value (':', '=', '>', ',',
     * '[', '{', '(' or a quote: {"password":{"advisories":...}}, password: {...}). Only
     * the first blank of a run can start a match, so a long run is read once.
     */
    private const AUDIT_OBJECT = '/(?:\A[ \t\r\n]*+|(?<=[^\s:=>,\[{(\'"`\\\\])[ \t\r\n]++)\{[ \t\r\n]*+(?="(?:abandoned|advisories)")/';

    /**
     * A JSON string in composer audit's output: plain double quotes, no line break and
     * no escape byte (an ESC in it is redacted as before, AUDIT_ENTRY).
     */
    private const AUDIT_STRING = '"(?:[^"\\\\\r\n\x1B]++|\\\\[^\r\n\x1B])*+"';

    /**
     * A field of one of an advisory's sources, in the shape Composer writes it: "name",
     * up to 40 letters, digits, blanks and . _ / - ("GitHub",
     * "FriendsOfPHP/security-advisories"), and "remoteId", up to 64 letters, digits and
     * . _ / - ("GHSA-abcd-efgh-ijkl", "vendor/name/CVE-2024-1.yaml"), so never a '=' or ':'.
     */
    private const AUDIT_SOURCE_FIELD = '(?:"name"\s*+:\s*+"[A-Za-z0-9 ._\/-]{1,40}+"|"remoteId"\s*+:\s*+"[A-Za-z0-9._\/-]{1,64}+")';

    /** One of an advisory's sources: a map of AUDIT_SOURCE_FIELD only. */
    private const AUDIT_SOURCE = '\{\s*+(?&auditSourceField)(?:\s*+,\s*+(?&auditSourceField))*+\s*+\}';

    /**
     * A field of an advisory, by Composer's own schema, each in its own fixed shape, so a
     * secret in a field reads as no advisory and the whole section is redacted as before:
     * advisoryId (PKSA and three groups of four, as PKSA-2wrf-1xmk-1pky, PKSA and one
     * group of up to four, as PKSA-1, or GHSA_ID), packageName
     * (PACKAGE_NAME_TEXT), affectedVersions (COMPOSER_CONSTRAINT: ">=1.0,<1.5|>=2.0,<2.3"),
     * cve (CVE-2024-12345, up to seven digits after the year, or null), link (AUDIT_LINK),
     * reportedAt (an ISO 8601 date, with a time and an offset or Z), severity (low,
     * medium, high, critical or null), sources (a list of AUDIT_SOURCE), and title, the
     * only free text (AUDIT_STRING).
     */
    private const AUDIT_FIELD = '(?:"advisoryId"\s*+:\s*+"(?:PKSA(?:-[a-z0-9]{4}+){3}+|PKSA-[a-z0-9]{1,4}+|'.self::GHSA_ID.')"'
        .'|"packageName"\s*+:\s*+"'.self::PACKAGE_NAME_TEXT.'"'
        .'|"affectedVersions"\s*+:\s*+"'.self::COMPOSER_CONSTRAINT.'"'
        .'|"cve"\s*+:\s*+(?:"CVE-\d{4}+-\d{4,7}+"|null)'
        .'|"link"\s*+:\s*+"'.self::AUDIT_LINK.'"'
        .'|"reportedAt"\s*+:\s*+"\d{4}+-\d{2}+-\d{2}+(?:[T ]\d{2}+:\d{2}+(?::\d{2}+(?:\.\d{1,6}+)?+)?+(?:Z|[+-]\d{2}+:?+\d{2}+)?+)?+"'
        .'|"severity"\s*+:\s*+(?:"(?:low|medium|high|critical)"|null)'
        .'|"title"\s*+:\s*+'.self::AUDIT_STRING
        .'|"sources"\s*+:\s*+\[\s*+(?:(?&auditSource)(?:\s*+,\s*+(?&auditSource))*+)?+\s*+\])';

    /**
     * A GitHub advisory id: GHSA and three groups of four from GitHub's id alphabet
     * (GHSA-2wrf-9xmh-3pqv), so a word such as GHSA-sk11-ve12-ab34 is none.
     */
    private const GHSA_ID = 'GHSA(?:-[23456789cfghjmpqrvwx]{4}+){3}+';

    /**
     * An advisory's link, only in the shapes Composer's advisory sources write, https and
     * '/' (or JSON's '\/') only: GitHub's advisory page
     * (github.com/advisories/GHSA_ID), a FriendsOfPHP security-advisories file
     * (github.com/FriendsOfPHP/security-advisories/blob/master/vendor/name/CVE-2024-1234.yaml,
     * or a date as the file name, either with an optional "-N"), or a Symfony blog post
     * (symfony.com/blog/cve-2023-46734-words). Any other link, which may carry a token in
     * its path, makes the advisory none.
     */
    private const AUDIT_LINK = '(?:https:'.self::AUDIT_SLASH.self::AUDIT_SLASH.'(?:github\.com'.self::AUDIT_SLASH
        .'(?:advisories'.self::AUDIT_SLASH.self::GHSA_ID
        .'|FriendsOfPHP'.self::AUDIT_SLASH.'security-advisories'.self::AUDIT_SLASH.'blob'.self::AUDIT_SLASH.'(?:master|main)'.self::AUDIT_SLASH
        .self::PACKAGE_VENDOR_TEXT.self::AUDIT_SLASH.self::PACKAGE_PART_TEXT.self::AUDIT_SLASH
        .'(?:CVE-\d{4}+-\d{4,7}+|\d{4}+-\d{2}+-\d{2}+)(?:-\d{1,3}+)?+\.yaml)'
        .'|symfony\.com'.self::AUDIT_SLASH.'blog'.self::AUDIT_SLASH.'cve-\d{4}+-\d{4,7}+(?:-[a-z]++)*+))';

    /** A '/' in a link, or JSON's '\/'. */
    private const AUDIT_SLASH = '\\\\?+\/';

    /** An advisory: a map of AUDIT_FIELD only. */
    private const AUDIT_ADVISORY = '\{\s*+(?&auditField)(?:\s*+,\s*+(?&auditField))*+\s*+\}';

    /**
     * The advisory grammar as named subpatterns that AUDIT_ENTRY calls, so each piece
     * (COMPOSER_CONSTRAINT above all) is compiled once, not once per place it is used.
     */
    private const AUDIT_DEFINE = '(?(DEFINE)(?<auditAdvisory>'.self::AUDIT_ADVISORY.')(?<auditField>'.self::AUDIT_FIELD.')'
        .'(?<auditSource>'.self::AUDIT_SOURCE.')(?<auditSourceField>'.self::AUDIT_SOURCE_FIELD.'))';

    /**
     * One entry of an "abandoned" or "advisories" map, anchored after the '{' or the ','
     * before it (auditKeys()): a package name (any JSON string) as the key and, under
     * "abandoned", a replacement package name (PACKAGE_NAME_TEXT) or null, or, under
     * "advisories", a list of advisories (AUDIT_ADVISORY), or the map with numbered keys
     * that json_encode() writes for a list with gaps; then the ',' or '}' after it, or
     * the end. Each repeat is possessive and each item starts with its own byte, so an
     * entry is read once.
     */
    private const AUDIT_ENTRY = '/\G\s*+(?<key>'.self::AUDIT_STRING.')\s*+:\s*+(?:(?<abandoned>"'.self::PACKAGE_NAME_TEXT.'"|null)'
        .'|(?<advisories>\[\s*+(?&auditAdvisory)(?:\s*+,\s*+(?&auditAdvisory))*+\s*+\]'
        .'|\{\s*+"\d++"\s*+:\s*+(?&auditAdvisory)(?:\s*+,\s*+"\d++"\s*+:\s*+(?&auditAdvisory))*+\s*+\}))\s*+(?<end>[,}]|\z)'.self::AUDIT_DEFINE.'/A';

    /** The bytes a Composer vendor name may hold (PACKAGE_NAME). */
    private const PACKAGE_VENDOR_BYTES = 'abcdefghijklmnopqrstuvwxyz0123456789_.-';

    /**
     * A quoted value that is exactly a rule or cast, or a pipe-joined list of them
     * ('hashed', 'required|string|min:8', 'required|regex:/[a-z]/', RULE_RUN), or a regex
     * rule alone (REGEX_RULE, 'regex:/a|b/'), with no literal joined to it (NO_JOINED_LITERAL). The string is
     * plain or JSON-escaped ({\"password\":\"required\"}), closed by its own opening
     * quote. A JSON-escaped one is kept only before what may follow a value in JSON (',',
     * '}', ']', or the end, after blanks), so nothing is joined, glued or compared to it
     * (\"required\" . \"x\", \"required\"x\", \"required\" == x). Kept only in the =>
     * and quoted-key forms.
     */
    private const RULE_VALUE = '/\G(?:(["\'])(?:'.self::REGEX_RULE.'|'.self::RULE_RUN.')\1'.self::NO_JOINED_LITERAL
        .'|\\\\"(?:'.self::REGEX_RULE.'|'.self::RULE_RUN.')\\\\"(?=[ \t]*+(?:[,}\]]|\z)))/Ai';

    /**
     * Laravel's regex or not_regex rule as a whole string, where a '|' in its pattern is
     * part of it (in a pipe-joined run only without one, PIPED_REGEX_RULE): a pattern delimited by '/', '#' or '~', the same character opening and closing it,
     * with optional modifiers after it, whose body holds at least one regex
     * metacharacter or a backslash (REGEX_BODY_SLASH and the others). A plain word as the
     * pattern ('regex:/hunter2xyz/', 'regex:hunter2xyz') is not a rule: a secret may
     * stand there. The body holds no quote, so it never runs past the string's own.
     * Case-sensitive.
     */
    private const REGEX_RULE = '(?-i:(?:not_)?+regex:(?:\\/'.self::REGEX_BODY_SLASH.'\\/|\#'.self::REGEX_BODY_HASH.'\#|~'.self::REGEX_BODY_TILDE.'~)[imsxuADUJn]*+)';

    /**
     * A regex rule's body between its '/' delimiters: plain text, then one
     * metacharacter (REGEX_META), then anything but the delimiter, a quote, a line
     * break or an ESC, each backslash escaping the character after it. Each repeat is possessive
     * and the plain text cannot hold the metacharacter, so a body is read once.
     */
    private const REGEX_BODY_SLASH = '[^\\/"\'\\\\\r\n\x1B\[\]^$*+?{}()|]*+'.self::REGEX_META.'(?:[^\\/"\'\\\\\r\n\x1B]++|\\\\[^"\'\r\n\x1B])*+';

    /** A regex rule's body between '#' delimiters, as REGEX_BODY_SLASH. */
    private const REGEX_BODY_HASH = '[^\#"\'\\\\\r\n\x1B\[\]^$*+?{}()|]*+'.self::REGEX_META.'(?:[^\#"\'\\\\\r\n\x1B]++|\\\\[^"\'\r\n\x1B])*+';

    /** A regex rule's body between '~' delimiters, as REGEX_BODY_SLASH. */
    private const REGEX_BODY_TILDE = '[^~"\'\\\\\r\n\x1B\[\]^$*+?{}()|]*+'.self::REGEX_META.'(?:[^~"\'\\\\\r\n\x1B]++|\\\\[^"\'\r\n\x1B])*+';

    /** A regex metacharacter, or a backslash and the character it escapes (not a quote, a line break or an ESC). */
    private const REGEX_META = '(?:[\[\]^$*+?{}()|]|\\\\[^"\'\r\n\x1B])';

    /**
     * A regex or not_regex rule as one segment of a pipe-joined run (RULE_RUN,
     * 'required|regex:/[a-z]/'), as REGEX_RULE reads one alone, except that its pattern
     * holds no '|', also not an escaped one: Laravel splits such a run at every '|', so
     * a pattern with one would be split too, and where the rule ends is not known
     * ('required|regex:/a|hunter2xyz/' is redacted, as before).
     */
    private const PIPED_REGEX_RULE = '(?-i:(?:not_)?+regex:(?:\\/'.self::PIPED_REGEX_BODY_SLASH.'\\/|\#'.self::PIPED_REGEX_BODY_HASH.'\#|~'.self::PIPED_REGEX_BODY_TILDE.'~)[imsxuADUJn]*+)';

    /** A piped regex rule's body between '/' delimiters: REGEX_BODY_SLASH without a '|'. */
    private const PIPED_REGEX_BODY_SLASH = '[^\\/"\'\\\\\r\n\x1B\[\]^$*+?{}()|]*+'.self::PIPED_REGEX_META.'(?:[^\\/"\'\\\\\r\n\x1B|]++|\\\\[^"\'\r\n\x1B|])*+';

    /** A piped regex rule's body between '#' delimiters: REGEX_BODY_HASH without a '|'. */
    private const PIPED_REGEX_BODY_HASH = '[^\#"\'\\\\\r\n\x1B\[\]^$*+?{}()|]*+'.self::PIPED_REGEX_META.'(?:[^\#"\'\\\\\r\n\x1B|]++|\\\\[^"\'\r\n\x1B|])*+';

    /** A piped regex rule's body between '~' delimiters: REGEX_BODY_TILDE without a '|'. */
    private const PIPED_REGEX_BODY_TILDE = '[^~"\'\\\\\r\n\x1B\[\]^$*+?{}()|]*+'.self::PIPED_REGEX_META.'(?:[^~"\'\\\\\r\n\x1B|]++|\\\\[^"\'\r\n\x1B|])*+';

    /** REGEX_META without '|', also an escaped one. */
    private const PIPED_REGEX_META = '(?:[\[\]^$*+?{}()]|\\\\[^"\'\r\n\x1B|])';

    /**
     * A list of nothing but quoted strings with no backslash, ESC or line break in them,
     * all plain (['x', 'regex:/[a-z]/'], ("a", 'b')) or all JSON-escaped ([\"x\",\"y\"]),
     * ','-separated, closed by the bracket that opens it. The list value of KEYED_VALUE
     * ends at the first bracket, also one inside a string, which would leave the rest of
     * the string after the marker ('***[a-z]/'); one of these lists is redacted whole
     * instead (redactValueAt()). Any other entry (a key, a "=>", a bare word, an escape)
     * keeps the previous reading. Every repeat is possessive and each alternative starts
     * with its own byte, so a list is read once.
     */
    private const QUOTED_STRING_LIST = '/\G(?:\[\s*+(?&plainString)(?:\s*+,\s*+(?&plainString))*+(?:\s*+,)?+\s*+\]'
        .'|\(\s*+(?&plainString)(?:\s*+,\s*+(?&plainString))*+(?:\s*+,)?+\s*+\)'
        .'|\[\s*+(?&escapedString)(?:\s*+,\s*+(?&escapedString))*+(?:\s*+,)?+\s*+\])'
        .'(?(DEFINE)(?<plainString>"[^"\\\\\r\n\x1B]*+"|\'[^\'\\\\\r\n\x1B]*+\')(?<escapedString>\\\\"[^"\\\\\r\n\x1B]*+\\\\"))/A';

    /**
     * A list whose every entry is a kept rule (RULE_ENTRY): bracketed (['required', 'string'],
     * ["required","current_password:api"], JSON-escaped [\"required\"]) or written with
     * array( ... ), with an optional trailing ','. No literal is joined after the list
     * (NO_JOINED_LITERAL), nor a JSON-escaped one. Kept in the same forms as RULE_VALUE, except right after an
     * unquoted key's "=>" with nothing between (password=>['required']): there the
     * compatibility floor reads "=" as the separator and takes ">['required'" as the
     * value, so the list is redacted as before (redactValueAt()). The entry grammar is a
     * named subpattern, compiled once; every repeat is possessive and each entry starts
     * with its own byte, so a list is read once. The blanks between its parts are
     * whitespace (ruleGap).
     */
    private const RULE_LIST = '/\G'.self::RULE_LIST_SHAPE.self::NO_JOINED_LITERAL.'(?![ \t]*+\.[ \t]*+\\\\")'
        .'(?(DEFINE)(?<ruleGap>\s*+)'.self::RULE_LIST_DEFINE.')/Ai';

    /**
     * RULE_LIST as read in a guard view (guardView()), where a colour code between two
     * parts of the list is gone or left as a lone ESC ("array(\e'required', 'string')"):
     * the blanks between its parts may hold a lone ESC (not one that opens a CSI or a
     * string sequence, whose bytes would then be read as the list's), and no '.' follows
     * the list, also after blanks and ESC bytes, so a literal joined to it is never read past.
     */
    private const VIEW_RULE_LIST = '/\G'.self::RULE_LIST_SHAPE.self::NO_JOINED_LITERAL.'(?![ \t\x1B]*+\.)'
        .'(?(DEFINE)(?<ruleGap>(?:\s|\x1B(?![\[\]PX^_]))*+)'.self::RULE_LIST_DEFINE.')/Ai';

    /**
     * A comparison ('==', '===', '!=', '!==') right after a rule or rule list, also after
     * blanks and escape sequences. Under an unquoted key (password => [...] == x), and for
     * a list kept only as read without its colour codes (VIEW_RULE_LIST), the rule is then
     * not kept, so the value is read as before and the operand, which may be a secret, is
     * hidden as the previous release hid it (redactValueAt()). Under a quoted key a kept
     * rule leaves the operand as before ('required' == x). Each repeat
     * starts with its own byte and is possessive.
     */
    private const COMPARISON_AFTER = '/\G(?:[ \t]++|\x1B(?:\[[\d;]*+[A-Za-z])?+)*+[=!]==?+/';

    /**
     * A regex or not_regex rule in a pipe-joined run (PIPED_REGEX_RULE), after or before a
     * '|' ('required|regex:/[a-z]/', 'regex:/[a-z]/|required'), as kept since #381; not one
     * alone ('regex:/a|b/'), which the previous release kept too.
     */
    private const PIPED_REGEX_SEGMENT = '/\|(?:not_)?+regex:|'.self::PIPED_REGEX_RULE.'\|/';

    /**
     * A '.' right after a rule or rule list, also after blanks and escape sequences, as
     * COMPARISON_AFTER reads them. (*NO_START_OPT) changes no match; see CLOSING_TAG: without
     * it JIT scans to the end of the message for the '.' from each rule it is tried after.
     */
    private const JOINED_AFTER = '/(*NO_START_OPT)\G(?:[ \t]++|\x1B(?:\[[\d;]*+[A-Za-z])?+)*+\./';

    /** A rule list's brackets or array( ... ) around its entries (RULE_LIST). */
    private const RULE_LIST_SHAPE = '(?:\[(?&ruleGap)(?&ruleEntries)(?&ruleGap)\]|array[ \t]*+\((?&ruleGap)(?&ruleEntries)(?&ruleGap)\))';

    /** A rule list's entries, ','-separated with an optional trailing ',', as named subpatterns (RULE_LIST). */
    private const RULE_LIST_DEFINE = '(?<ruleEntries>(?&ruleEntry)(?:(?&ruleGap),(?&ruleGap)(?&ruleEntry))*+(?:(?&ruleGap),)?+)(?<ruleEntry>'.self::RULE_ENTRY.')';

    /**
     * One entry of a kept rule list (RULE_LIST): a quoted rule or pipe-joined rules, each
     * string closed by its own opening quote, plain or JSON-escaped ('required',
     * "required|string", \"required\", 'regex:/[a-z]/'), or a Password rule object (RULE_OBJECT).
     */
    private const RULE_ENTRY = '(?:"'.self::RULE_STRING.'"|\''.self::RULE_STRING.'\'|\\\\"'.self::RULE_STRING.'\\\\"|'.self::RULE_OBJECT.')';

    /** The text of a rule string in a kept rule list: a regex rule alone (REGEX_RULE), or a RULE_RUN. */
    private const RULE_STRING = '(?:'.self::REGEX_RULE.'|'.self::RULE_RUN.')';

    /**
     * One or more rules joined by '|', each a LARAVEL_RULE or a regex rule whose pattern
     * holds no '|' (PIPED_REGEX_RULE).
     */
    private const RULE_RUN = self::RULE_SEGMENT.'(?:\|'.self::RULE_SEGMENT.')*+';

    /** One rule of a RULE_RUN. */
    private const RULE_SEGMENT = '(?:'.self::LARAVEL_RULE.'|'.self::PIPED_REGEX_RULE.')';

    /**
     * Laravel's Password rule object in a rule list: Password::name(...) or
     * new Password(...), the parentheses optional after new (new Password), optionally fully qualified (\Illuminate\Validation\Rules\Password),
     * then any ->name(...) (Password::min(8)->mixedCase()->uncompromised()), each name a
     * method of the rule's API (PASSWORD_RULE_METHOD). Each call's
     * argument is empty or one number (RULE_OBJECT_ARGUMENTS),
     * so a call holding a string, a word or a variable (Password::min('hunter2xyz'),
     * Rule::in([...])) is not one, and the list is redacted as before. The class name is
     * case-sensitive.
     */
    private const RULE_OBJECT = '(?:new[ \t]++'.self::PASSWORD_RULE_CLASS.'(?:[ \t]*+'.self::RULE_OBJECT_ARGUMENTS.')?+'
        .'|'.self::PASSWORD_RULE_CLASS.'[ \t]*+::[ \t]*+'.self::PASSWORD_RULE_METHOD.'[ \t]*+'.self::RULE_OBJECT_ARGUMENTS.')'
        .'(?:[ \t]*+->[ \t]*+'.self::PASSWORD_RULE_METHOD.'[ \t]*+'.self::RULE_OBJECT_ARGUMENTS.')*+';

    /**
     * A method of Laravel's Password rule (Illuminate\Validation\Rules\Password), static or
     * chained. Case-sensitive, as the class name is, so another name in its place
     * (Password::abc123def456()) is not a rule object.
     */
    private const PASSWORD_RULE_METHOD = '(?-i:defaults|min|max|letters|mixedCase|numbers|symbols|uncompromised|rules|required|sometimes)';

    /** Laravel's Password rule class, optionally fully qualified. Case-sensitive. */
    private const PASSWORD_RULE_CLASS = '(?-i:(?:\\\\?+Illuminate\\\\Validation\\\\Rules\\\\)?+Password)';

    /**
     * A call's arguments in a RULE_OBJECT: none, or one number of up to four digits
     * (max(1000); a longer one may be a PIN), optionally named (uncompromised(threshold: 3))
     * by a lower-camelCase label of letters only; a label needs its number
     * (min(hunter:) is not one). Case-sensitive.
     */
    private const RULE_OBJECT_ARGUMENTS = '\([ \t]*+(?:(?:(?-i:[a-z][a-zA-Z]*+)[ \t]*+:[ \t]*+)?+\d{1,4}+[ \t]*+)?+\)';

    /** A ${NAME} placeholder naming an environment variable (docker compose, shell). */
    private const ENV_PLACEHOLDER = '\$\{(?-i:[A-Z][A-Z0-9_]*+)\}';

    /**
     * The value after a secret key's separator, anchored at it. Named branches:
     * keep (null/true/false/none/undefined/~, a ? or :name binding, var_dump's bool(...),
     * int(0)/int(1), array(N) and a short float(...), a Symfony %env(NAME)% or a ${NAME}
     * placeholder naming an environment variable, each as the whole value; a config
     * lookup by key name; a call on a variable or no arguments; a static call of a
     * capitalised class with one short number, as in Str::random(60)), call
     * (string literals inside a call, except a hash algorithm's name as the first
     * argument of a hash function, HASH_ALGORITHM), dump (var_dump's string(N) "..."),
     * quoted (one quoted string, or a run of concatenated ones), escaped (a JSON-escaped
     * string), list (whose '[' after an ESC opens a colour code, not a nested list:
     * "[\e[31mhunter2\e[0m]"), object, plain. Longer dump values are kept only in a
     * dump's own form (DUMP_VALUE).
     */
    private const KEYED_VALUE = '/\G(?:(?<keep>(?:null|true|false|none|undefined|~|\?|:\w++'
        .'|bool\((?:true|false)\)|int\([01]\)|array\(\d++\)|float\(-?\d{1,3}+(?:\.\d{1,3}+)?\)'
        .'|%env\((?:[a-z]++:)*+(?-i:[A-Z][A-Z0-9_]*+)\)%|'.self::ENV_PLACEHOLDER.')(?=[\s"\',)\]}]|\z)'
        .'|(?:env|getenv|config|config::get)[ \t]*+\(|\$_(?:env|server)\['
        .'|[a-z_\\\\][\w\\\\]*+(?:::\w++)?[ \t]*+\([ \t]*+[$)]'
        .'|(?-i:[A-Z][A-Za-z]*+::[a-z][A-Za-z]*+)[ \t]*+\([ \t]*+\d{1,3}+[ \t]*+\))'
        .'|(?<call>[a-z_\\\\][\w\\\\]*+(?:::\w++)?[ \t]*+\([ \t]*+(?=["\'])[^)\r\n]*+\)?)'
        .'|(?<dump>string\(\d++\)[ \t]*+)(?<dumped>"'.self::DOUBLE_QUOTED_TEXT.'"?)'
        .'|(?<quoted>(?:"'.self::DOUBLE_QUOTED_TEXT.'"?|\''.self::SINGLE_QUOTED_TEXT.'\'?)'
        .'(?:[ \t]*+\.[ \t]*+(?:'.self::DOUBLE_QUOTED.'|'.self::SINGLE_QUOTED.'))*+)'
        .'|(?<escaped>\\\\"'.self::ESCAPED_QUOTED_TEXT.'(?:\\\\")?)'
        .'|(?<list>[\[(](?:[^\[\]()\r\n\x1B]++|\x1B\[?+)*+[\])]?)'
        .'|(?<object>\{[^{}\r\n]*+\}?)'
        .'|(?<plain>[^\s&;,)\]]))/Ai';

    /**
     * A value under a bracketed key and '=>', the form var_dump (["token"]=>) and
     * print_r ([token] =>) print, that is a dump holding no secret: an int(...) of up to
     * three digits (int(1234) may be a PIN and stays redacted), a float(...) of up to
     * three digits, or of four or five with a fraction (float(1234.5); a whole
     * float(1234) may be a PIN too), with up to five digits after the point, an
     * object(Class)#N (M) before its '{', or
     * print_r's Array or "Class Object" before the line break and '(' that open its
     * entries. The class must have a class name's shape (PHP_CLASS_NAME), so a
     * credential-like word ("Zq8Wv7Ux3k Object", "object(hunter2xyz)") is redacted, and
     * after a ':' or '=' key none of these is kept ("token: float(12345.6789)").
     */
    private const DUMP_VALUE = '/\G(?:(?:int\(-?\d{1,3}+\)|float\(-?(?:\d{1,3}+(?:\.\d{1,5}+)?|\d{4,5}+\.\d{1,5}+)\))(?=[\s"\',)\]}]|\z)'
        .'|object\('.self::PHP_CLASS_NAME.'\)\#\d++[ \t]++\(\d++\)(?=[ \t]*+\{)'
        .'|(?:Array|'.self::PHP_CLASS_NAME.'[ \t]++Object)(?=[ \t]*+\r?+\n[ \t]*+\())/A';

    /**
     * A PHP class name that does not look like a credential: stdClass, or StudlyCase
     * parts of letters only (User, OrderItem), optionally namespaced (App\Models\User).
     * A part with a digit or two capitals in a row (Zq8Wv7Ux3k, Hunter2xyz) is not one.
     * Case-sensitive.
     */
    private const PHP_CLASS_NAME = '(?:\\\\?+(?:stdClass|(?:[A-Z][a-z]++)++)(?:\\\\(?:[A-Z][a-z]++)++)*+)';

    /**
     * A PHP variable expression that ends the value: $name or Class::$name, then any
     * ->name, ?->name, ->name() without arguments, ['name'] or [N], or a call of a
     * request or config lookup method with one quoted name (->input('password'),
     * ->validated('password')) and an optional default, optionally followed by "??" and
     * a fallback. A default or fallback is null, true, false, a number of up to five
     * digits or a quoted string; a quoted one that is not empty is redacted where the
     * expression is kept (see redactDefaultLiterals()), so "?? 'hunter2xyz'" does not
     * show the literal. It is kept only when it reads as code (see isCodeVariable()),
     * since a password may start with '$'. Names have no digits.
     * (*NO_START_OPT) changes no match; see CLOSING_TAG.
     */
    private const VARIABLE_VALUE = '/(*NO_START_OPT)\G(?:[a-z_\\\\][\w\\\\]*+::)?\$[a-z_]++'
        .'(?:\??->(?:(?:input|get|post|query|string|str|integer|boolean|float|date|header|cookie|old|json|session|server'
        .'|validated|safe|route)\((?:\'[a-z_.]++\'|"[a-z_.]++")(?:[ \t]*+,[ \t]*+'.self::VARIABLE_DEFAULT.')?+\)|[a-z_]++(?:\(\))?+)'
        .'|\[(?:\'[a-z_]++\'|"[a-z_]++"|\d++)\])*+'
        .'(?:[ \t]*+\?\?[ \t]*+'.self::VARIABLE_DEFAULT.')?+'
        .'(?=[ \t]*+(?:[,;)\]}"\'\r\n]|\z))/Ai';

    /** A default argument or "??" fallback in VARIABLE_VALUE: a literal, a short number or one quoted string. */
    private const VARIABLE_DEFAULT = '(?:(?:null|true|false|-?\d{1,5}+)(?![\w.])|'.self::SINGLE_QUOTED.'|'.self::DOUBLE_QUOTED.')';

    /** A quoted default or fallback in a kept VARIABLE_VALUE, after its ',' or "??". */
    private const VARIABLE_DEFAULT_LITERAL = '/(?:,|\?\?)[ \t]*+\K(?:'.self::SINGLE_QUOTED.'|'.self::DOUBLE_QUOTED.')/';

    /**
     * A call of one of PHP's hash functions, whose first argument is the algorithm, up
     * to that argument when it is a quoted string that is exactly the name of a hash
     * algorithm followed by another argument (hash('sha256', $token)), which holds no
     * secret. Any other literal is still redacted: hash('abc123def456', $x), the key of
     * hash_hmac('sha256', $data, 'key'), an algorithm's name as the only argument
     * (Hash::make('bcrypt')), and the first argument of any other function
     * (password_hash('md5', ...), crypt('sha512', ...)), which may be the password
     * itself. Read at a value's start, and by the floor at a value it captured
     * (isKeptFloorValue()), which ends at the ','.
     * (*NO_START_OPT) changes no match; see CLOSING_TAG.
     */
    private const HASH_ALGORITHM = '/(*NO_START_OPT)\G\\\\?+(?:hash|hash_hmac|hash_file|hash_hmac_file|hash_init|hash_pbkdf2|hash_hkdf)[ \t]*+\([ \t]*+(["\'])(?:md5|sha1|sha(?:224|256|384|512)(?:\/(?:224|256))?+|sha3-(?:224|256|384|512)'
        .'|crc32[bc]?+|xxh(?:32|64|3|128)|ripemd(?:128|160|256|320)|whirlpool|fnv1a?(?:32|64)|bcrypt|argon2id?+)\1(?=[ \t]*+,)/Ai';

    /**
     * The name and '(' of one of HASH_ALGORITHM's hash functions, as a whole word, at the
     * end of the text before an escape run (see removeEscapeRun()); "abchash(" is none.
     */
    private const HASH_CALL_OPEN = '/(?<![\w\\\\])\\\\?+(?:hash|hash_hmac|hash_file|hash_hmac_file|hash_init|hash_pbkdf2|hash_hkdf)[ \t]{0,4}+\(\z/i';

    /**
     * A secret word as a whole name or a whole word part of one ($token, $api_key,
     * $myToken, $config['password']), not inside another word ($monkey, $passport,
     * $mytoken).
     */
    private const SECRET_NAME_WORD = '/(?:(?<![A-Za-z])|(?<=[a-z])(?=[A-Z]))'
        .'(?i:pass(?:word|phrase)?|pwd|secret|token|key|credentials?|auth|session)(?![a-z])/';

    /** The secret word a key name ends in (api_key: key, DB_PASSWORD: password). */
    private const KEY_WORD = '/(?:passw(?:or)?d|passphrase|secret|token|credential|key|pwd|pass|auth|session)\z/i';

    /** A whole quoted value of an "auth" key that names a driver, not a secret ({"auth":"none"}). */
    private const AUTH_DRIVER = '/\G(["\'])(?:none|basic|session|token|api)\1/Ai';

    /** Whole-word values that make a "key: value" pair prose ("password: must be 8 chars"). */
    private const COLON_STOP_WORD = '/\G(?:not|must|missing|required|expected|empty|invalid|null|none|unset|set|cannot'
        .'|should|is|was|too|does|did|command|unbound|readonly|undefined|incorrect|no(?=[ \t]++such\b))(?![\w.-])/Ai';

    /** Bare "key: value" values that read as prose: a sentence. */
    private const BARE_COLON_PROSE = '/\G[A-Z][a-z]*+[ \t]++[a-z]/A';

    /**
     * A "key = value" value, with a space on both sides of '=', that starts a sentence
     * with an article or demonstrative ("password = The thing"). Any other capitalised
     * word is a value ("passphrase = Correct horse").
     */
    private const SPACED_EQUALS_PROSE = '/\G(?:The|An?|This|That|These|Those)[ \t]++[a-z]/A';

    /**
     * A "key: value" value that names a key's environment variable
     * (Secret: AWS_SECRET_ACCESS_KEY): upper-case letters only, in '_'-separated parts,
     * ending in _ACCESS_KEY, _API_KEY or _KEY_ID, as the whole value. Those are names
     * of a key, where a value made of words (CHANGE_ME_SECRET, MY_SECRET_PASSWORD,
     * SUPER_SECRET) may be the secret itself, so it is still redacted.
     * (*NO_START_OPT) changes no match; see CLOSING_TAG.
     */
    private const COLON_SYMBOL_NAME = '/(*NO_START_OPT)\G(?-i:[A-Z]++(?:_[A-Z]++)++)(?<=_ACCESS_KEY|_API_KEY|_KEY_ID)(?=[\s,;)\]}"\']|\z)/A';

    /**
     * A value that reads as a message ({"token":"The token has expired."}): a
     * capitalised word or an acronym of up to five capitals, two or more lower-case
     * words or short numbers, and an optional full stop, either quoted or (print_r's
     * "[token] => The token has expired.") running to the end of the line. It must end
     * the way a message does (SENTENCE_ENDING), hold a verb or a status word
     * (SENTENCE_VERB) and name the secret word of its key ("CSRF token mismatch." under
     * token), so a passphrase such as "Correct horse battery staple.", "My dog has
     * fleas." or "Password is sunshine" is still redacted. A word with a digit in it is
     * not a word here ("The password is hunter2."), and a number has at most three
     * digits. Checked only for a
     * quoted or bracketed key with ':' or '=>', and not when another literal is
     * concatenated to it ('The token has expired.' . 'abc123', NOT_CONCATENATED).
     */
    private const QUOTED_SENTENCE = '/\G(?:(\\\\?["\'])'.self::SENTENCE.'\1'.self::NOT_CONCATENATED.'|'.self::SENTENCE.'(?=[ \t]*+(?:[\r\n]|\z)))/A';

    /**
     * What may follow the closing quote of a kept message: no '.', which may join another
     * literal to it ("Wrong password" . "abc123"), except a sentence's full stop (password:
     * "Wrong password".). That one is right after the quote and before the end, whitespace
     * or closing punctuation, and what comes next, also on a later line, is no quote,
     * backtick, '$', '(', backslash or ESC, which may start another expression. A '}' does
     * not end a plain value, so text right after one may be part of the secret: it may be
     * the last closer only at the end of the message. After a JSON-escaped double quote the
     * full stop may also end the string around the key ({"msg":"password: \"Wrong password\"."}).
     * A '(' may come next when it opens a note (BRACKETED_NOTE: "Wrong password". (HTTP 401)),
     * and an ellipsis ("Wrong password"... Try again) or a whole tag ("Wrong password".</error>)
     * joins nothing. A quote right after the full stop (or ellipsis) may close the string
     * around the key (['msg' => 'password: "Wrong password".']): it is captured as
     * "closer", and the caller keeps the message only when that is the quote that opened
     * that string (closesAround()), since any other may open a second literal
     * ("Wrong password".' abc123'); and even then only when no other quote of its kind
     * follows on the line (NOTHING_JOINED).
     */
    private const NOT_CONCATENATED = '(?:(?![ \t]*+\.)|(?=\.(?:\.\.++)?+(?:(?=[\s)\]},;]|\z)[\s)\]},;]*+(?:(?<!\})|\z)(?!["\'`$\\\\\x1B]|\((?!'.self::BRACKETED_NOTE.'))'
        .'|(?<=\\\\"\.)"'.self::AFTER_CLOSING_QUOTE.'|<(?=\/?+[A-Za-z][\w-]*+[^<>\r\n]{0,64}+>)|\((?='.self::BRACKETED_NOTE.')|(?<closer>\\\\?+(?<closerQuote>["\']))'.self::AFTER_CLOSING_QUOTE.self::NOTHING_JOINED.')))';

    /**
     * After a "closer" quote (NOT_CONCATENATED): no other quote of its kind on the rest of
     * the line, within 256 bytes. Any such quote may close a second literal the closer
     * opened ("Wrong password".' abc123'), or, when the closer did close the string, open
     * one that a '.' joins ("Wrong password".'' . 'abc123'), so the message reads as
     * joined. A longer line reads as joined too (fails closed).
     */
    private const NOTHING_JOINED = '(?=(?:(?!\k<closerQuote>)[^\r\n]){0,256}+(?:[\r\n]|\z))';

    /**
     * What a '(' after a kept message's full stop may open: a short note ("(HTTP 401)",
     * "(see the log)"), with no quote, backtick, '$', bracket, backslash or ESC in it, that
     * is not a cast ("(int) $x") and that no such character follows, so it is no expression
     * that joins another value to the message ("($x)", "(foo($x))", "(X) 'abc123'").
     */
    private const BRACKETED_NOTE = '(?![ \t]*+(?i:int|integer|float|double|real|bool|boolean|string|binary|array|object|unset)[ \t]*+\))'
        .'[^()"\'`$\\\\\x1B\r\n]{1,64}+\)(?![ \t]*+["\'`$(\\\\\x1B])';

    /** The words of a message value; see QUOTED_SENTENCE. */
    private const SENTENCE = '(?:[A-Z][a-z]*+|[A-Z]{2,5}+)(?:[ \t]++(?:[a-z][a-z-]*+(?:\'[a-z]++)?|\d{1,3}+),?){2,}+\.?';

    /**
     * A quoted value of one to four words of letters, each capitalised, lower-case or
     * an acronym of up to five capitals, with an optional '.' or '!' ("Invalid token",
     * "Invalid API key.", "Unauthenticated."), or the same words running to the end of
     * the line (print_r's "[token] => Invalid token") or of the string around the key
     * (ENCLOSING_END). isStatusPhrase() decides whether its words make it an outcome
     * message.
     */
    private const QUOTED_PHRASE = '/\G(?:(\\\\?["\'])('.self::PHRASE_WORDS.')[.!]?\1'.self::NOT_CONCATENATED.'|(?<bare>'.self::PHRASE_WORDS.')[.!]?(?=[ \t]*+(?:[\r\n]|\z)|'.self::ENCLOSING_END.'))/A';

    private const PHRASE_WORDS = '(?:[A-Z]?[a-z]++|[A-Z]{2,5}+)(?:[ \t]++(?:[A-Z]?[a-z]++|[A-Z]{2,5}+)){0,3}+';

    /**
     * var_dump's "string(N) " before a quoted value, which the status-phrase guard reads
     * past. (*NO_START_OPT) changes no match; see CLOSING_TAG.
     */
    private const DUMP_STRING_PREFIX = '/(*NO_START_OPT)\Gstring\(\d++\)[ \t]*+/A';

    /** A whole word that is a STATUS_WORD, in any case. */
    private const STATUS_WORD_WHOLE = '/\A'.self::STATUS_WORD.'\z/i';

    /**
     * The words, other than status words and the key's own word, that an outcome
     * phrase may hold ("Invalid API key.", "Your token expired", "Invalid or expired
     * token"). Any other word ("Invalid hunter token") may be a secret, so the phrase is
     * redacted.
     */
    private const STATUS_PHRASE_WORD = '/\A(?:the|your|is|has|been|not|or|api|access|refresh|client|csrf|jwt|reset)\z/i';

    /** The outcome words that count only in a phrase of two words or more ("Wrong password", "Token not found"). */
    private const PHRASE_OUTCOME = '/\b(?:wrong|not[ \t]++found)\b/i';

    /** The verbs of STATUS_PHRASE_WORD, which make a phrase a sentence ("The password has expired."); see isPhraseValue(). */
    private const PHRASE_VERB = '/\b(?:is|has|been)\b/i';

    /**
     * Where an unquoted message or constant ends when it is the last thing in the quoted
     * string around its key ({"msg":"[token] => Invalid token"}): the closing quote, which
     * the caller compares with the one that opened that string (see endsWith()).
     */
    private const ENCLOSING_END = '(?<enclosing>\\\\?["\'])'.self::AFTER_CLOSING_QUOTE;

    /**
     * A plain value that is one outcome word, lower-case or capitalised, after an unquoted
     * key and ':' ("token: refreshed successfully", "password: changed."). A fixed list of
     * words that say what happened to a secret: none that is a plausible weak password
     * (valid, ok, changeme), and not a capitalised one that starts a sentence ("token: Expired
     * token: please log in", BARE_COLON_PROSE), which stays prose. It must be the whole value, with any sentence punctuation after
     * it: before a blank, a character that ends a plain value, the end, a closing tag
     * (OUTCOME_CLOSING_TAG, "</>" included), or the quote or backtick that closes the string around the key (as
     * ENCLOSING_END reads one, see endsWith()), also after a JSON escape and prose up to a double
     * quote (OUTCOME_JSON_TAIL, captured as "tail"); not before blanks and '(', where the word
     * may name a call whose strings the keyed rule redacts ("token: expired ("x")"). The first letters are checked apart, so
     * EXPIRED is redacted, as a phrase in capitals is (PHRASE_WORDS).
     */
    private const OUTCOME_VALUE = '/\G(?=[A-Za-z][a-z]++(?![A-Za-z]))(?i:refreshed|changed|updated|rotated|expired|revoked|rejected|denied|failed'
        .'|regenerated|generated|created|deleted|removed|renewed|reset|sent|verified|validated|accepted'
        .'|unauthori[sz]ed|unauthenticated|forbidden|mismatch)(?:\.{1,3}+|[!?]{1,3}+|:|\xE2\x80\xA6)?+(?![ \t]*+\()'
        .'(?=[\s&;,)\]]|\z|'.self::OUTCOME_CLOSING_TAG.'|(?<tail>'.self::OUTCOME_JSON_TAIL.')?+(?<enclosing>\\\\?["\']|`)'.self::AFTER_CLOSING_QUOTE.')/A';

    /**
     * What may stand between an outcome word and the double quote that closes the JSON string
     * around its key, as Laravel's HTTP client shows an API's body in its exception
     * ({"message":"token: expired\nPlease log in again"}): a JSON escape of a line break,
     * carriage return or tab right after the word, then only prose: words of letters,
     * spaces, more of those escapes, and . , ! ? ' ; only where a space, an escape or the
     * closing quote follows them ("again.", "Oops, retry!"), never between two letters, so
     * not in a word ("Pa!ss?word", "we're") nor a dotted token ("eyJabc.eyJdef.sig").
     * Nothing else: a secret glued after the escape
     * ("expired\nsk-proj-...", "expired\nhttps:\/\/u:pw@h") holds a digit, '-', '_', '/', '@',
     * '=', ':', '<', '(' or another escape, and the word is then redacted with it, as is one
     * whose string never closes. A capitalised word after the escape ("\nPlease") starts the
     * next line, not the value, so BARE_COLON_PROSE, which reads the word itself, is not asked
     * about it. The caller takes the quote only as the one of the string around the key
     * (endsWith()), never an escaped one (\"), which the tail cannot reach; and only in a
     * message where nothing else is redacted (sanitizeErrorMessage()).
     * Possessive and stopped by its first other byte, so it is read once per key.
     */
    private const OUTCOME_JSON_TAIL = '(?:\\\\[nrt])++(?:[A-Za-z ]++|[.,!?\';]++(?=[ "]|\\\\[nrt])|\\\\[nrt])*+(?=")';

    /**
     * The bytes at which the previous release's patterns stop a value ([^\s&;,)\]]+,
     * PREVIOUS_RELEASE_PATTERNS), so the floor takes no more of a value than up to one.
     */
    private const FLOOR_VALUE_STOPS = " \t\n\r\v\f&;,)]";

    /** A key and ':' before a value, right after a '/' or '\' ("x/api_key: "), as in a file path. */
    private const PATH_KEY = '/[\/\\\\][\w.-]++[ \t]*+:[ \t]*+\z/';

    /**
     * What may follow a quote that closes the string around a value: only quotes, braces
     * and backslashes (the ends of outer structures) up to a character that ends a plain
     * value anyway. So when the quote was part of the secret after all (ab"cdef), the
     * secret's tail is never shown. Bounded, so a run of quotes stays linear.
     */
    private const AFTER_CLOSING_QUOTE = '(?=["\'}\\\\]{0,8}+(?:[\s&;,)\]]|\z))';

    /**
     * Laravel's own password messages that no other guard reads, as the whole value,
     * quoted or (print_r) running to the end of the line, under a password key:
     * auth.failed and auth.throttle, which name the password as "credentials" or
     * "login", and the Password::uncompromised() rule's message
     * (validation.password.uncompromised, "The given :attribute has appeared in a data
     * leak. Please choose a different :attribute.", rendered for a password). Only these
     * exact texts: "login" and "credentials" name a password in no other message ("Admin
     * login is hunter."), and any other value of more than one sentence is redacted, as
     * the previous release did, since a later sentence may give the password ("The
     * password has expired. Use sunshine instead.").
     * (*NO_START_OPT) changes no match; see CLOSING_TAG.
     */
    private const LARAVEL_AUTH_MESSAGE = '/(*NO_START_OPT)\G(?:(\\\\?["\'])'.self::LARAVEL_AUTH_TEXT.'\1'.self::NOT_CONCATENATED
        .'|'.self::LARAVEL_AUTH_TEXT.'(?=[ \t]*+(?:[\r\n]|\z)|'.self::ENCLOSING_END.'))/A';

    private const LARAVEL_AUTH_TEXT = '(?:These credentials do not match our records\.'
        .'|Too many login attempts\. Please try again in \d{1,5}+ seconds\.'
        .'|The given password has appeared in a data leak\. Please choose a different password\.)';

    /** A key word of the password family (KEY_WORD), under which LARAVEL_AUTH_MESSAGE is kept. */
    private const PASSWORD_KEY_WORD = '/\A(?:passw(?:or)?d|passphrase|pwd|pass)\z/i';

    /**
     * How a message sentence ends: on a status word ("CSRF token mismatch.", "Your
     * token has expired"), or with a full stop after four or more words ("The password
     * field is required."). Matched against the sentence without its closing quote.
     */
    private const SENTENCE_ENDING = '/(?:\b'.self::STATUS_WORD.'\.?|\A\S++(?:[ \t]++\S++){3,}+(?<=\.))\z/';

    /** A verb, negation or status word that a message sentence holds. */
    private const SENTENCE_VERB = '/\b(?:'.self::VERB_WORD.'|'.self::STATUS_WORD.')\b/';

    /** A verb or negation; see SENTENCE_VERB. */
    private const VERB_WORD = '(?:is|are|was|were|has|have|had|must|may|can|cannot|could|does|doesn|did|do|not|should|will|be)';

    /** A word that states an authentication or validation outcome. */
    private const STATUS_WORD = '(?:unauthenticated|unauthori[sz]ed|forbidden|denied|expired|invalid|mismatch|revoked|rejected'
        .'|required|incorrect|missing|failed)';

    /**
     * A quoted value that is exactly one of Laravel's own translation keys for a
     * password or token ("validation.required", "auth.failed", "passwords.token"),
     * closed by the same quote and followed by the end of the value.
     * (*NO_START_OPT) changes no match; see CLOSING_TAG.
     */
    private const TRANSLATION_KEY_VALUE = '/(*NO_START_OPT)\G(\\\\?["\'])(?:validation\.(?:required|confirmed|current_password|password|string|min|max'
        .'|size|between|regex|same|different|alpha|alpha_num|alpha_dash|ascii|email|filled|present|accepted|lowercase|uppercase)'
        .'(?:\.(?:string|numeric|array|file|letters|mixed|numbers|symbols|uncompromised))?+'
        .'|auth\.(?:failed|password|throttle)|passwords\.(?:reset|sent|throttled|token|user))\1(?=[ \t]*+(?:[,;)\]}]|\z))/A';

    /**
     * A list made only of Laravel translation keys (["validation.min.string"]), which
     * is what a validation error holds when its language line is missing.
     */
    private const TRANSLATION_KEY_LIST = '/\A\[[ \t]*+('.self::TRANSLATION_KEY.')(?:[ \t]*+,[ \t]*+(?1))*+[ \t]*+\]\z/';

    private const TRANSLATION_KEY = '\\\\?["\'](?:validation|auth|passwords|pagination)(?:\.[a-z_]++)++\\\\?["\']';

    /**
     * An Authorization value that is prose as a whole:
     * - a sentence that starts with a word that starts English sentences, not a scheme,
     *   followed by three or more plain words, short numbers or e-mail addresses ("This
     *   action is unauthorized.", "User 5 cannot update Post 3");
     * - an HTTP status code, optionally after "HTTP", with an optional reason in
     *   capitalised or status words ("403 Forbidden", "HTTP 403 forbidden");
     * - a status word alone or before a bracketed code ("Unauthenticated.",
     *   "Forbidden (403)");
     * - a negation, status word, "bad" or "malformed" followed only by what it is said
     *   of, an authentication term ("Invalid token.", "Not authorized", "Invalid API
     *   key"); "Invalid abc123def456" is a status word before a credential;
     * - a plain word (lower-case, or capitalised once, up to 16 letters) followed
     *   directly by a verb or status word, then plain words ("Token has expired",
     *   "Access denied for user admin@example.com"); a mixed-case token
     *   ("qWeRtYuIoP is invalid") is a credential;
     * - an acronym of two to five capitals, up to two verbs and a status word, and
     *   nothing else ("JWT expired", "JWT has expired"), so "JWT hunterxyz" and
     *   "ABCDE is hunterpassword" are a scheme and a credential.
     * Any other first word is a scheme, so "Custom abcdefghijkl was not accepted" is a
     * credential followed by prose, and so is "Correct horse battery staple".
     */
    private const AUTHORIZATION_PROSE = '/\A(?:(?:the|this|that|these|those|an?|it|you|your|we|failed|error|user|invalid'
        .'|missing|no|not|unable|cannot|could|access|permission|request)[.,;:!?)]*+(?:[ \t]++'.self::AUTHORIZATION_WORD.'){3,}+'
        .'|(?:http(?:\/\d(?:\.\d)?+)?+[ \t]++)?+[1-5]\d\d(?:[ \t]++(?:(?-i:[A-Z][a-z]++)|'.self::STATUS_WORD.'))*+'
        .'|'.self::STATUS_WORD.'[.!]*+(?:[ \t]++\([1-5]\d\d\))?+'
        .'|(?:not|no|bad|malformed|'.self::STATUS_WORD.')[ \t]++'.self::AUTHORIZATION_TERM.'[.!]*+'
        .'|(?-i:[A-Z]{2,5}+)(?:[ \t]++'.self::VERB_WORD.'(?![a-z])){0,2}+[ \t]++'.self::STATUS_WORD.'[.!]*+'
        .'|(?-i:[A-Z]?[a-z]{1,15}+)[ \t]++(?:'.self::VERB_WORD.'|'.self::STATUS_WORD.')[.,;:!?)]*+(?:[ \t]++'.self::AUTHORIZATION_WORD.')*+'
        .')[ \t]*+\z/i';

    /**
     * A status word and a '.', '!' or ':' that open an Authorization value before
     * something else ("Unauthenticated. Bearer abc"): kept, and the rest is redacted as
     * a header value of its own.
     */
    private const AUTHORIZATION_STATUS_PREFIX = '/\A'.self::STATUS_WORD.'[.!:][ \t]++(?=\S)/i';

    /**
     * A phrase of a status word or negation and what it is said of, before a known
     * scheme and its credential ("Invalid token. Bearer abc", "Not authorized: Bearer
     * abc"): kept with the scheme, and everything after the scheme is redacted. Before
     * anything else ("Invalid token. hunterpassword") it is no prefix.
     */
    private const AUTHORIZATION_PHRASE_PREFIX = '/\A(?:not|no|bad|malformed|'.self::STATUS_WORD.')[ \t]++'.self::AUTHORIZATION_TERM.'[.!:][ \t]++'
        .'(?=(?:basic|bearer|token|negotiate|ntlm|dpop|digest)[ \t]++\S)/i';

    /**
     * The whole words an Authorization value may open with as a label before ':': a
     * single-token scheme or Digest, a bare key word, or one of a few fixed compound keys.
     * A word that only ends in a key word (Zq8Wv7Ux3k_token) may hold the credential.
     */
    private const AUTHORIZATION_LABEL = '/\A(?:basic|bearer|token|negotiate|ntlm|dpop|digest|password|passwd|passphrase|pwd|secret|credential'
        .'|api[_-]?key|auth[_-]?token|access[_-]token|refresh[_-]token|client[_-]secret)\z/i';

    /** A run of colour codes (CSI sequences) and the blanks after them, at the start of an Authorization value. */
    private const AUTHORIZATION_COLOUR_PREFIX = '/\A(?:\x1B\[[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E][ \t]*+)++/';

    /** What a status word or a negation is said of in an Authorization value ("Invalid API key"). */
    private const AUTHORIZATION_TERM = '(?:api[ \t]++)?+(?:token|credentials?|key|signature|session|header'
        .'|authori[sz]ed|authenticated|permitted|allowed)';

    private const AUTHORIZATION_WORD = '(?:[\w.+-]++@[\w-]++(?:\.[\w-]++)++|(?-i:[A-Z]?[a-z]++)|\d{1,3}+)[.,;:!?)]*+';

    /**
     * A PHP constant as the value in a PHP array ('password' => PASSWORD_DEFAULT):
     * upper-case parts joined by '_', optionally after a '\' (\PASSWORD_DEFAULT), or a
     * class constant, whose name may be a single upper-case word, after self::,
     * static::, parent:: or a class name of PHP_CLASS_NAME's shape (self::DEFAULT_PASSWORD,
     * static::TOKEN, Foo\Bar::SECRET), before the end of the entry or of the string around
     * the key (ENCLOSING_END). print_r prints a
     * string value bare, so only a quoted key (not [password]) takes this. A lower-case or
     * mixed-case name (self::hunter2xyz) and a credential-like class (Hunter2xyz::A,
     * Zq8Wv7Ux3k::A) are still redacted.
     */
    private const PHP_CONSTANT = '/\G(?-i:(?:self|static|parent|'.self::PHP_CLASS_NAME.')::[A-Z][A-Z0-9_]*+'
        .'|\\\\?[A-Z][A-Z0-9]*+(?:_[A-Z0-9]++)++)(?=[ \t]*+(?:[,;)\]\r\n]|\z)|'.self::ENCLOSING_END.')/A';

    /**
     * What follows print_r's "[token] => " when the value is empty: the separator has
     * run on to the next line, which holds the next entry ("[user] => bob") or the ")"
     * that closes the array.
     */
    private const PRINT_R_NEXT_ENTRY = '/\G(?:\[[^\[\]\r\n]++\][ \t]*+=>|\)[ \t]*+(?:[\r\n]|\z))/A';

    /** A variable or $this property, for the floor: $apiKey, $this->apiKey (see isKeptFloorValue()). */
    private const FLOOR_CODE_VARIABLE = '/\G\$(?:this->)?+(?<name>[a-z][A-Za-z_]*+)(?=[ \t]*+(?:[,;)\]}"\'\r\n]|\z))/A';

    /** A whole value that is a ${NAME} placeholder. */
    private const ENV_PLACEHOLDER_VALUE = '/\A'.self::ENV_PLACEHOLDER.'\z/';

    /**
     * A list item that holds no secret: a literal or a short number, with up to five
     * digits on each side of an optional decimal point (-1.5, 42.0). A longer number
     * (123456.5) may be a secret and is taken as the value.
     */
    private const LIST_LITERAL = '/\G(?:null|true|false|-?\d{1,5}+(?:\.\d{1,5}+)?)(?![\w.])/Ai';

    /** A bare single-word key followed by a number of up to five digits is prose ("Token: 3 of 4"). */
    private const BARE_WORD_NUMBER = '/\G\d{1,5}+(?![\w.-])/A';

    /**
     * Sanitize error message for display in recommendations.
     *
     * Removes ANSI escape sequences, redacts sensitive information (passwords,
     * credentials, API keys), folds control characters so the message stays on one
     * line, and limits message length to prevent overly long recommendations.
     */
    public static function sanitizeErrorMessage(string $error, int $maxLength = 200): string
    {
        // First, redact sensitive information. An outcome word kept before a JSON escape
        // and prose ({"message":"token: expired\nPlease log in again"}) is kept only in a
        // message where nothing else is redacted: the prose after the escape may hold a
        // copy of a secret that a rule hid elsewhere, in whatever form that rule read it.
        // Otherwise, and when the message already holds a marker, it is redacted again
        // without that keep, as before; so at most twice, only when one was kept.
        self::$keepJsonTails = true;
        self::$keptJsonTail = false;
        $sanitized = self::redactSensitiveInfo($error);

        if (self::keptJsonTail() && ($sanitized === null || str_contains($sanitized, '***') || str_contains($error, '***'))) {
            self::$keepJsonTails = false;
            $sanitized = self::redactSensitiveInfo($error);
            self::$keepJsonTails = true;
        }

        $sanitized ??= self::REDACTION_FAILED;

        // Then truncate if needed. A negative length would make substr() count from
        // the end and keep text instead of dropping it, so treat it as zero.
        $maxLength = max(0, $maxLength);

        if (strlen($sanitized) > $maxLength) {
            // $maxLength is a byte budget; cut without splitting a UTF-8 character.
            return Utf8::cut($sanitized, $maxLength).'...';
        }

        return $sanitized;
    }

    /**
     * Redact sensitive information from error messages.
     *
     * Removes passwords, API keys, tokens, and credentials from error messages
     * while preserving enough context for debugging, removes ANSI escape sequences,
     * then folds control characters so the message stays on one line. Returns null
     * when a pattern fails to run, so the caller can fail closed.
     *
     * The message is redacted as given, escape sequences and all. Only when it holds
     * an ESC are the escape sequences then removed from that redacted text, which can
     * only drop bytes, so nothing the first pass hid can come back however the grammar
     * reads a stray ESC; and the result is redacted again, so a key that a colour code
     * split from its value ("\e[33mpassword\e[0m: x") is caught too. A message without
     * an ESC takes the first pass only.
     *
     * The patterns run on bytes (no /u modifier), so invalid UTF-8 cannot make
     * them fail, and every repetition is possessive or bounded so that no input
     * backtracks catastrophically. Values are taken from the same line as their
     * key; line breaks are folded only after redaction.
     */
    private static function redactSensitiveInfo(string $message): ?string
    {
        // Captured on the original, before any rule rewrites it, for both passes.
        $previousReleaseValues = self::previousReleaseValues($message);
        $redacted = $previousReleaseValues === null ? null : self::redact($message, $previousReleaseValues, true);

        if ($redacted !== null && $previousReleaseValues !== null && str_contains($message, "\x1B")) {
            $redacted = self::redactWithoutEscapes($redacted, $message, $previousReleaseValues);
        }

        // Last: fold each run of control characters (CR, LF, tab, other C0, DEL) into
        // one space, so the message stays on one line.
        return $redacted === null ? null : preg_replace('/[\x00-\x1F\x7F]++/', ' ', $redacted);
    }

    /**
     * The second pass: remove the escape sequences from the redacted message and redact
     * it again. Its floor scrubs the values the first captured on the original, also
     * without their escapes, since removing an escape can join a copy of one back
     * together ("abc\e[0m.def"); and the values the previous release's patterns find in
     * the original without its escapes, where an escape no longer parts a key from its
     * value ("password\e[2~ = x"). The first pass did not know those, so their word
     * pieces are scrubbed too, as the first pass does for its own. It does not capture
     * on redacted text: there the previous release's patterns would read markers as
     * values. Returns null when a pattern fails to run.
     *
     * @param list<string> $previousReleaseValues
     */
    private static function redactWithoutEscapes(string $redacted, string $message, array $previousReleaseValues): ?string
    {
        $stripped = self::removeEscapes($redacted);
        $visible = self::removeEscapes($message);
        $visibleValues = $visible === null ? null : self::previousReleaseValues($visible);
        $known = self::secondPassValues($previousReleaseValues);
        $all = $visibleValues === null ? null : self::secondPassValues([...$previousReleaseValues, ...$visibleValues]);

        if ($stripped === null || $known === null || $all === null) {
            return null;
        }

        return self::redact($stripped, $all, false, array_fill_keys(array_diff($all, $known), true));
    }

    /**
     * The floor values the second pass scrubs: each value captured on the original,
     * and the same value with its escape sequences removed as the message's are (a
     * value may hold one: "abc.def\e[0m"), kept when 4 bytes or more and not a literal
     * such as null. A value that starts with "***" is left out: it came from a marker
     * already in the original ("Bearer ***'"), and would eat the character after a
     * marker the first pass made. The list is deduplicated and not capped again: the
     * cap applies to each capture, so it holds a bounded multiple of the cap.
     * Returns null when the escape pattern fails to run.
     *
     * @param list<string> $values
     *
     * @return list<string>|null
     */
    private static function secondPassValues(array $values): ?array
    {
        $kept = [];
        $failed = false;

        foreach ($values as $value) {
            $stripped = self::removeEscapes($value);
            $failed = $failed || $stripped === null;

            foreach ([$value, $stripped ?? ''] as $candidate) {
                if (strlen($candidate) >= 4 && ! str_starts_with($candidate, '***') && ! in_array(strtolower($candidate), self::FLOOR_KEEP_WORDS, true)) {
                    $kept[$candidate] = $candidate;
                }
            }
        }

        return $failed ? null : array_values($kept);
    }

    /**
     * One redaction pass over the message, ending with the compatibility floor's scrub
     * of $previousReleaseValues. The second pass, over text the first already redacted,
     * leaves a userinfo the floor reduced to "***" as it is, and scrubs the word pieces
     * only of $piecesOf. Returns null when a pattern fails to run.
     *
     * @param list<string> $previousReleaseValues
     * @param array<string, true> $piecesOf
     */
    private static function redact(string $message, array $previousReleaseValues, bool $firstPass, array $piecesOf = []): ?string
    {
        // Read before any rule runs, since a rule may take the message's only ESC with a value.
        $escaped = str_contains($message, "\x1B");
        $message = $firstPass ? self::emptyStringSequences($message) : $message;

        $message = $message === null ? null : preg_replace_callback_array([
            // PEM private key bodies, which span lines. An unterminated block is
            // redacted to the end of the message.
            '/(-----BEGIN (?:[A-Z0-9]++ )*?PRIVATE KEY-----)(?:[^-]++|-(?!----END ))*+(-----END [A-Z0-9 ]*+-----)?/'
                => static fn (array $match): string => $match[1].' ***'.(isset($match[2]) ? ' '.$match[2] : ''),

            // Authorization / Proxy-Authorization headers. The value runs to its closing
            // quote, to a quote opened before the key (curl -H "Authorization: ..."), or
            // to the end of the line; redactAuthorizationValue() decides what in it is a
            // credential. (*NO_START_OPT) changes no match; without JIT it keeps a long
            // run of "aN" linear (see PREVIOUS_RELEASE_PATTERNS).
            '/(*NO_START_OPT)(?<![\w.\/\\\\-])(["\']?)((?:proxy-)?authorization(["\']?)[ \t]*+(?:=>|=|:(?!:))[ \t]*+)(["\']?)([^\r\n]*+)/i'
                => static fn (array $match): string => $match[1].$match[2].$match[4]
                    .self::redactAuthorizationValue($match[5], $match[4] !== '' ? $match[4] : ($match[3] === '' ? $match[1] : '')),

            // Cookie / Set-Cookie headers: redact the value of every name=value pair. The
            // first pair's value must not run on into words ("cookie: name=value pairs
            // must not contain spaces" is prose). The look-ahead is bounded, so a run of
            // "cookie:" with no whitespace is not rescanned to its end from each one.
            '/(?<![\w-])((?:set-)?cookie[ \t]*+:[ \t]*+)(?=[^=;\s]{1,256}+=[^;\s]{0,256}+(?![ \t]++[^\s;]))([^\r\n]++)/i'
                => static fn (array $match): string => $match[1].self::redactCookieValues($match[2]),

            // Connection string whose userinfo has a password: scheme://user:pass@host.
            // Passwords may contain '/' and '@', so the userinfo runs to the LAST '@' of
            // the whitespace-delimited word. Done per word in PHP: a regex scan for the
            // last '@' would rescan the word from every "scheme://" in it.
            '/\S++/' => static fn (array $match): string => self::redactUrlPassword($match[0]),

            // Connection string with userinfo but no password-like ':': scheme://token@host.
            // The userinfo ends at the last '@' before the path, query or fragment, so an
            // '@' in a path (https://host/user@x) or a query (?email=a@b.c) is not one.
            '~(?<!\w)(\w++://)(?:[^\s/?#@]*+@)++~'
                => static fn (array $match): string => ! $firstPass && $match[0] === $match[1].'***@' ? $match[0] : $match[1].'***:***@',

            // MySQL client tools: -p<password> attached to the flag. Only within the
            // command's next 20 arguments, so a "-p..." flag of another tool is left alone.
            '/\b((?:mysql(?:dump|admin)?|mariadb)(?![\w.-])(?:[ \t]++(?!-p)[^ \t\r\n]++){0,20}+[ \t]++-p)'
                .'(?:"[^"\r\n]*+"?|\'[^\'\r\n]*+\'?|\S++)/'
                => static fn (array $match): string => $match[1].'***',

            // --password=<value> / --password = <value> / --password <value>, for any command. With a space, a
            // value that starts a lowercase phrase is prose ("--password requires a value").
            // (*NO_START_OPT): as for the Authorization rule, for a long run of "-D".
            '/(*NO_START_OPT)(?<![\w-])(--password(?:[ \t]*+=[ \t]*+|[ \t]++(?!(?-i:[a-z]++[ \t]++[a-z]))))(?!-)(?:"[^"\r\n]*+"?|\'[^\'\r\n]*+\'?|\S++)/i'
                => static fn (array $match): string => $match[1].'***',
        ], $message);

        // Bearer tokens: "Bearer <token>", with master's stop set. A token already
        // redacted by the Authorization rule is left alone, so its quote survives.
        // The token stops before a string sequence that ends it ("abc\e]8;;\e\\"),
        // which is not part of it and would show its rest once cut; a string sequence
        // or a CSI inside it is read whole, so its ';' does not end the token, and a
        // stray ESC is part of it unless a complete string sequence starts there.
        // See redactBearerToken() for a quote that closes the string around the token.
        $message = $message === null ? null : self::redactBearerTokens($message);

        // Basic credentials: "Basic <base64>", when it decodes to "user:password".
        // (*NO_START_OPT) changes no match; without JIT it keeps a long run of "basic "
        // with no "B" linear (see PREVIOUS_RELEASE_PATTERNS).
        $message = $message === null ? null : preg_replace_callback(
            '~(*NO_START_OPT)\b((?i:basic))[ \t]++([A-Za-z0-9+/]{8,}+={0,2}+)(?![\w+/=])~',
            static fn (array $match): string => self::redactBasicCredentials($match[0], $match[1], $match[2]),
            $message
        );

        // key=value, key: value, key => value, "key":"value" for keys that name a secret.
        $message = $message === null ? null : self::redactKeyedSecrets($message, $escaped);

        $message = $message === null ? null : preg_replace_callback_array([
            // Tokens recognisable by their prefix, with no key in front of them.
            '/\b(gh[pousr]_|github_pat_)[A-Za-z0-9_]{20,}+/' => static fn (array $match): string => $match[1].'***',
            '/\b([sr]k_(?:live|test)_|xox[abprs]-)[A-Za-z0-9-]{10,}+/' => static fn (array $match): string => $match[1].'***',
            '/(?<![\w-])(eyJ)[\w-]{10,}+\.eyJ[\w-]++\.[\w-]*+/' => static fn (array $match): string => $match[1].'***',
            // (*NO_START_OPT): as for the AWS key below, for a run of lowercase URLs.
            '~(*NO_START_OPT)(https?://hooks\.slack\.com/services/)[\w/-]++~i' => static fn (array $match): string => $match[1].'***',

            // AWS-style access keys (pattern: AKIA followed by 16 chars). (*NO_START_OPT)
            // changes no match; without JIT it keeps a long run of 'a' linear (see
            // PREVIOUS_RELEASE_PATTERNS).
            '/(*NO_START_OPT)AKIA[0-9A-Z]{16}/i' => static fn (): string => 'AKIA***',

            // What looks like internal IP addresses (10.x.x.x, 172.16-31.x.x, 192.168.x.x)
            '/\b(10\.\d{1,3}\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2[0-9]|3[0-1])\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3})\b/'
                => static fn (): string => '***.*.*.*',
        ], $message);

        // The compatibility floor: values the previous release hid, still present.
        return $message === null ? null : self::scrubPreviousReleaseValues($message, $previousReleaseValues, $firstPass ? null : $piecesOf);
    }

    /**
     * The message with the text of each complete string sequence (a hyperlink's URL, a
     * window title) taken out before the first pass's
     * rules read it. The second pass removes the whole sequence, text and all; but a
     * rule that redacts a credential in the text ("\e]0;Authorization: Bearer abc\x07")
     * reads on past its BEL or ST, which then no longer ends a sequence, and its text
     * would show. Text that ends as OPEN_STRING_SEQUENCE_END says is left for the rules,
     * since the value it introduces may follow the BEL or ST ("\e]0;token: \x07hunter2",
     * "\e]0;mysql -p\x07hunter2"). The previous release's values were captured on the
     * message as given, so a copy of one elsewhere is still scrubbed. Returns null when
     * the pattern fails to run.
     */
    private static function emptyStringSequences(string $message): ?string
    {
        if (! str_contains($message, "\x1B")) {
            return $message;
        }

        return preg_replace_callback(
            self::COMPLETE_STRING_SEQUENCE,
            static fn (array $match): string => $match[2] === '' || preg_match(self::OPEN_STRING_SEQUENCE_END, $match[2]) === 1 ? $match[0] : $match[1],
            $message
        );
    }

    /**
     * Redact every Bearer token (BEARER_TOKEN) in $message, as redactBearerToken() reads
     * it. Returns null when the pattern fails to run.
     */
    private static function redactBearerTokens(string $message): ?string
    {
        if (preg_match_all(self::BEARER_TOKEN, $message, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        if ($matches === []) {
            return $message;
        }

        $output = '';
        $cursor = 0;
        // Where the first key of a secret could start: a Bearer token after it may sit in
        // that key's value, however far from it, so its closing quote is not trusted.
        $firstKey = self::firstSecretKey($message);
        // An escape sequence may part such a key from its separator, which hides it here.
        $firstEscape = strpos($message, "\x1B");
        $firstEscape = $firstEscape === false ? PHP_INT_MAX : $firstEscape;

        foreach ($matches as [[$whole, $offset], [$scheme]]) {
            $output .= substr($message, $cursor, $offset - $cursor).self::redactBearerToken($message, $whole, $offset, $scheme, $offset < $firstKey, $offset < $firstEscape);
            $cursor = $offset + strlen($whole);
        }

        return $output.substr($message, $cursor);
    }

    /**
     * The offset of the first key candidate (KEY_CANDIDATE) whose key may name a secret in
     * either form (ASSIGNMENT_KEY or COLON_KEY), PHP_INT_MAX when there is none, or 0 when
     * a pattern fails to run (fails closed: no closing quote is then trusted). A candidate
     * that names none (primary_key =>) is passed over. Each search resumes after the
     * previous candidate, so a run of many stays linear.
     */
    private static function firstSecretKey(string $message): int
    {
        $offset = 0;

        while (($found = preg_match(self::KEY_CANDIDATE, $message, $key, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $tail = self::keyTail($key['key'][0]);
            $assignment = preg_match(self::ASSIGNMENT_KEY, $tail);
            $colon = preg_match(self::COLON_KEY, $tail);

            if ($assignment !== 0 || $colon !== 0) {
                return $assignment === false || $colon === false ? 0 : $key[0][1];
            }

            $offset = $key[0][1] + strlen($key[0][0]);
        }

        return $found === 0 ? PHP_INT_MAX : 0;
    }

    /**
     * A Bearer token found at $offset of $message ($whole, the scheme and the token)
     * redacted. A quote, or a JSON-escaped one, in the token that closes the string
     * around it (AFTER_CLOSING_QUOTE: {"msg":"Bearer abc"}) is kept with what follows it
     * in the token; the token before it is redacted.
     * Only with evidence that the string is no secret's value: the token opens the value
     * of a key that names no secret, quoted ({"msg":"Bearer abc"}, {'msg':'Bearer abc'},
     * {\"Authorization\":\"Bearer abc\"}, ['msg' => 'Bearer abc']) or not ({msg:'Bearer abc'}),
     * closed by the same kind of quote, and no key of a secret with its separator right
     * after it (KEY_CANDIDATE) comes before it in the message ($beforeKeys), which a value
     * nested under one ({"password":{"v":"Bearer ab"]cd"}}) would need. A colour code
     * between a key and its separator hides that key from this check, so outside the JSON
     * form (NON_SECRET_PAIR_START) no ESC may come before the token either
     * ($beforeEscapes); the JSON form does not check that. Anywhere else the whole token
     * is redacted, as the previous release did, and the rule of a key around it redacts
     * the rest. Only the first quote of the string's kind is looked at, over a bounded
     * stretch, so a long run of them stays linear.
     */
    private static function redactBearerToken(string $message, string $whole, int $offset, string $scheme, bool $beforeKeys, bool $beforeEscapes): string
    {
        $tokenStart = strlen($whole) - strlen(ltrim(substr($whole, strlen($scheme)), " \t"));
        $window = substr($message, max(0, $offset - 128), min(128, $offset));
        $json = preg_match(self::NON_SECRET_STRING_START, $window, $start) === 1;
        // A match over the whole of a cut window may start inside a longer word, not at a key.
        $pair = ! $json && $beforeEscapes && preg_match(self::NON_SECRET_PAIR_START, $window, $start) === 1 && ($offset <= 128 || strlen($start[0]) < 128);
        $key = self::keyTail($start['key'] ?? '');
        $opened = $beforeKeys && ($json || $pair)
            && preg_match(self::ASSIGNMENT_KEY, $key) === 0 && preg_match(self::COLON_KEY, $key) === 0;
        $closing = '/\G'.preg_quote($start['quote'] ?? '"', '/').self::AFTER_CLOSING_QUOTE.'/';

        // Inside such a string the first quote of its kind closes it: one in the text is escaped.
        $at = strpos($whole, $start['quote'] ?? '"', $tokenStart);

        // A single quote, or any quote outside the JSON form, is kept only when nothing but
        // quotes, braces and backslashes follows it in the token, which may hold an escape
        // sequence with a quote in it.
        $tail = $at === false ? '' : substr($whole, $at);
        $closes = ($json && ! str_ends_with($start['quote'] ?? '"', "'")) || strspn($tail, '"\'}\\') === strlen($tail);
        // Outside the JSON form an escaped quote does not close a string that a plain one opened.
        $closes = $closes && ($json || strlen($start['quote'] ?? '') !== 1 || substr($whole, (int) $at - 1, 1) !== '\\');

        if ($opened && $closes && $at > $tokenStart && preg_match($closing, $message, $unused, 0, $offset + $at) === 1) {
            return $scheme.' ***'.$tail;
        }

        return $scheme.' ***';
    }

    /**
     * Remove every run of escape sequences from $text, as removeEscapeRun() decides.
     * Returns null when the pattern fails to run.
     */
    private static function removeEscapes(string $text): ?string
    {
        $runs = self::escapeRuns($text);

        if ($runs === null) {
            return null;
        }

        $removed = '';
        $cursor = 0;

        foreach ($runs as [$run, $offset]) {
            $removed .= substr($text, $cursor, $offset - $cursor).self::removeEscapeRun($text, $run, $offset);
            $cursor = $offset + strlen($run);
        }

        return $removed.substr($text, $cursor);
    }

    /**
     * Every run of escape sequences in $text with its offset, each run whole however
     * many ESCAPE_SEQUENCE matches it took (see ESCAPE_SEQUENCE). Returns null when the
     * pattern fails to run.
     *
     * @return list<array{string, int}>|null
     */
    private static function escapeRuns(string $text): ?array
    {
        if (preg_match_all(self::ESCAPE_SEQUENCE, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $runs = [];
        $start = -1;
        $end = -1;

        foreach ($matches[0] as [$run, $offset]) {
            if ($offset !== $end) {
                if ($start >= 0) {
                    $runs[] = [substr($text, $start, $end - $start), $start];
                }

                $start = $offset;
            }

            $end = $offset + strlen($run);
        }

        if ($start >= 0) {
            $runs[] = [substr($text, $start, $end - $start), $start];
        }

        return $runs;
    }

    /**
     * The run of escape sequences that starts at $at, whole however many
     * ESCAPE_SEQUENCE matches it took; '' when none starts there.
     */
    private static function escapeRunAt(string $text, int $at): string
    {
        $end = $at;

        while (preg_match(self::ESCAPE_SEQUENCE.'A', $text, $run, 0, $end) === 1) {
            $end += strlen($run[0]);
        }

        return substr($text, $at, $end - $at);
    }

    /**
     * The text as the prose guards read it: each run of escape sequences removed as
     * removeEscapeRun() decides, so that a colour code in a sentence
     * ("password: The \e[1mthing") does not make it read as a value. A run that holds
     * a string sequence (OSC, DCS, SOS, PM, APC) is kept, so text inside one, which a
     * later rule could expose by redacting part of the sequence, is never what makes
     * a value read as prose. Returns the view and, for each removed run, its start and
     * end in $text and the start and end of what replaced it in the view (see
     * viewOffset()), or null when the pattern fails to run.
     *
     * @return array{string, list<array{int, int, int, int}>}|null
     */
    private static function guardView(string $text): ?array
    {
        $runs = [];
        $found = self::escapeRuns($text);

        if ($found === null) {
            return null;
        }

        $view = '';
        $cursor = 0;

        foreach ($found as [$run, $offset]) {
            if (preg_match(self::STRING_SEQUENCE, $run) === 1) {
                continue;
            }

            $view .= substr($text, $cursor, $offset - $cursor);
            $replacement = self::removeEscapeRun($text, $run, $offset);
            $runs[] = [$offset, $offset + strlen($run), strlen($view), strlen($view) + strlen($replacement)];
            $view .= $replacement;
            $cursor = $offset + strlen($run);
        }

        return [$view.substr($text, $cursor), $runs];
    }

    /**
     * Where an offset of the text falls in its guard view: shifted by what the removed
     * runs before it took out. The offset is a value's start, right after a key and its
     * separator, which hold no ESC, so it never falls inside a run. Offsets must be asked
     * for in increasing order; $next keeps the place.
     *
     * @param list<array{int, int, int, int}> $runs
     */
    private static function viewOffset(array $runs, int &$next, int $offset): int
    {
        while (isset($runs[$next]) && $runs[$next][1] <= $offset) {
            $next++;
        }

        $previous = $runs[$next - 1] ?? null;

        return $previous === null ? $offset : $offset - $previous[1] + $previous[3];
    }

    /**
     * The reverse of viewOffset() for one offset of a guard view: where it falls in the
     * text, past any run removed right before it.
     *
     * @param list<array{int, int, int, int}> $runs
     */
    private static function textOffset(array $runs, int $viewOffset): int
    {
        // The runs are in order, so those that end in the view by $viewOffset come first:
        // the last of them, found by halving, places the offset.
        [$low, $high] = [0, count($runs)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $runs[$middle][3] <= $viewOffset ? [$middle + 1, $high] : [$low, $middle];
        }

        $last = $runs[$low - 1] ?? null;

        return $last === null ? $viewOffset : $viewOffset - $last[3] + $last[1];
    }

    /**
     * Remove a run of escape sequences found at $offset in $message (already redacted).
     *
     * The run becomes nothing at the start or end of the message, next to whitespace
     * or a control character, after a quote that opens a string ("{\"\e[1mtoken: \"}",
     * so the key is read as inside it, but not "'x'\e[1mkey"), between a hash function's
     * '(' and a quote ("hash(\e[32m'sha256'", HASH_CALL_OPEN), before a quote that closes a string ("token\e[0m\"}"),
     * after a separator, so the value follows it as without the run ("password=\e[1m\"x\"" is read as quoted),
     * or before punctuation that ends a value
     * ("\e[33mpassword\e[0m: x", "\e[31mError\e[0m"). Between any two other characters
     * it becomes a single ESC, which the final fold turns into a space as it did the
     * run's own ESC: the second pass sees a separator that is neither a word character
     * nor whitespace, as the first did, so two words are not joined ("x\e[2~bearer t"),
     * a key after one is not read as prose ("x\e[2~password: t"), and a value is not
     * joined to the text after it ("hunter2\e[0m()").
     */
    private static function removeEscapeRun(string $message, string $run, int $offset): string
    {
        $before = $offset === 0 ? '' : $message[$offset - 1];
        $after = substr($message, $offset + strlen($run), 1);

        return self::isEscapeRunEdge($before) || self::isEscapeRunEdge($after) || ($offset > 0 && self::opensString($message, $offset - 1))
            || str_contains(':=>', $before) || str_contains(self::ESCAPE_RUN_CLOSER, $after)
            || ($before === '(' && str_contains(self::ESCAPE_RUN_OPENER, $after) && preg_match(self::HASH_CALL_OPEN, substr($message, max(0, $offset - 24), min(24, $offset))) === 1) || self::closesString($message, $offset + strlen($run)) ? '' : "\x1B";
    }

    /** Whether the character at $at is a quote that closes a string: one before punctuation that ends a value. */
    private static function closesString(string $message, int $at): bool
    {
        $next = substr($message, $at + 1, 1);

        return str_contains(self::ESCAPE_RUN_OPENER, substr($message, $at, 1)) && $next !== '' && str_contains(',;)]}', $next);
    }

    /**
     * Whether the character at $at is a quote that opens a string: one at the start,
     * after whitespace, or after punctuation that comes before a value; after anything
     * else it may close one ('x'\e[1mkey).
     */
    private static function opensString(string $message, int $at): bool
    {
        return str_contains(self::ESCAPE_RUN_OPENER, $message[$at])
            && ($at === 0 || self::isEscapeRunEdge($message[$at - 1]) || str_contains(':=>,[{(', $message[$at - 1]));
    }

    /**
     * Whether a character next to an escape run already separates it: none (the start
     * or end of the message), whitespace, or a control character.
     */
    private static function isEscapeRunEdge(string $character): bool
    {
        return $character === '' || ord($character) <= 0x20 || ord($character) === 0x7F;
    }

    /**
     * The compatibility floor, part 1: what the previous release would have hidden.
     *
     * Applies the previous release's patterns to the ORIGINAL message and collects
     * the text each would have replaced. After every rule has run, the scrub removes
     * any of it still present, so every value of 4 bytes or more that the previous
     * release hid stays hidden, whatever the newer rules did to the text around it.
     * Values under 4 bytes ("bypass=1") and literals such as null are the documented
     * exception: scrubbing them everywhere in the message would destroy prose. So are
     * the values isKeptFloorValue() reads, where they were captured, as prose or code.
     *
     * Returns null, so the message fails closed, when a pattern fails to run or when
     * the message holds more values than FLOOR_VALUE_CAP allows.
     *
     * @return list<string>|null
     */
    private static function previousReleaseValues(string $message): ?array
    {
        $values = [];
        $distinct = [];
        $escaped = str_contains($message, "\x1B");
        $sequences = self::stringSequences($message);

        foreach (self::PREVIOUS_RELEASE_PATTERNS as [$pattern, $group]) {
            if (preg_match_all($pattern, $message, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                return null;
            }

            foreach ($matches as $match) {
                [$value, $at] = $match[$group];
                $before = substr($message, $match[0][1], $at - $match[0][1]);
                $kept = self::isKeptFloorValue($message, $before, $value, $at, $escaped);

                // A value that starts with colour codes is taken past them, up to where a
                // value stops or the next ESC ("password=\e[0m\e[1;31mx\e[0m": x). A capture
                // that lies inside them ("\e[0m\e[1") holds no text, and scrubbing it would
                // break the sequence and show the rest ("***;31m").
                $skip = self::escapePrefixLength($message, $at);
                $value = strlen($value) <= $skip ? '' : $value;

                // A capture that runs on through an escape into the next key
                // ("abc\e[39m\e[33mtoken=x") ends before it, as a plain value does.
                // A capture that is only a closing tag ("token=</error> x") is no value.
                $read = self::plainValueLength($message, $at, '', $sequences, strlen($value));
                $value = $read < strlen($value) && ($read >= 4 || ($read === 0 && $value[0] === '<')) ? substr($value, 0, $read) : $value;

                // A value that ends inside an escape sequence is taken without it
                // (valueEnd()), and not at all when that leaves 1 to 3 bytes: scrubbing
                // "my\e[01" would break the sequence of a copy elsewhere and show its rest.
                $text = substr($value, 0, self::valueEnd($message, $at, $at + strlen($value)) - $at);
                $value = $text === $value || strlen($text) >= 4 ? $text : '';

                // Past them, the value is read as a plain value is, through the sequences
                // inside it ("\e[01;31m\e[Kforge\e[m\e[K123": forge123, not forge).
                $past = $skip === 0 ? '' : substr($message, $at + $skip, self::plainValueLength($message, $at + $skip, '', $sequences));

                foreach ([$past, $kept ? '' : $value] as $taken) {
                    if (strlen($taken) >= 4 && ! in_array(strtolower($taken), self::FLOOR_KEEP_WORDS, true)) {
                        $values[$taken] = $taken;
                        // The cap counts each value once, as read without its escapes,
                        // so a coloured value counts as the same value uncoloured.
                        $distinct[str_replace("\x1B", '', self::separatedValue($taken, true))] = true;
                    }
                }
            }
        }

        return count($distinct) > self::FLOOR_VALUE_CAP || count($values) > 4 * self::FLOOR_VALUE_CAP ? null : array_values($values);
    }

    /**
     * Whether a value the previous release hid is, read where it was captured, one of
     * the shapes the keyed rules keep and no secret takes:
     * - the first word of a sentence after a spaced '=' ("password = This is wrong",
     *   SPACED_EQUALS_PROSE), an article or demonstrative;
     * - a ${NAME} placeholder ("password = ${DB_PASSWORD}"), upper-case and nothing else;
     * - a hash function's call up to its algorithm ("token=hash('sha256', $token)",
     *   HASH_ALGORITHM), whose literals the keyed rule redacts;
     * - in the colon form only, a variable or $this property whose name starts lower-case
     *   and is the key itself, in camelCase or snake_case ("api_key: $this->apiKey",
     *   "Foo::make(api_key: $apiKey)"), so "password = $uperSecret", "token=$Token" and
     *   "api_key: $uperApiKey" are still scrubbed;
     * - in the colon form only, the first word of a quoted outcome phrase that the keyed
     *   rule keeps (api_key: "Invalid API key", isPhraseValue());
     * - in the colon form only, an outcome word ("api_key: expired", OUTCOME_VALUE), before
     *   any closing quote, as only the word and quotes are then shown; the keyed rule still
     *   redacts one whose quote closes no string around the key. After a JSON escape and
     *   prose (OUTCOME_JSON_TAIL) only where such a keep is allowed (keepsTail()); the
     *   message then gets the keyed rule's "***", and so its redaction as before. Not after a path
     *   ("x/api_key: expired", PATH_KEY), whose key that rule does not read, nor in text that
     *   holds an ESC ($escaped), nor when it starts a sentence, as in keptOutcome().
     * $before is the matched text in front of the value: the key and its separator.
     */
    private static function isKeptFloorValue(string $message, string $before, string $value, int $at, bool $escaped): bool
    {
        if (preg_match('/[ \t]=[ \t]++\z/', $before) === 1 && preg_match(self::SPACED_EQUALS_PROSE, $message, $unused, 0, $at) === 1) {
            return true;
        }

        if (preg_match(self::ENV_PLACEHOLDER_VALUE, $value) === 1) {
            return true;
        }

        // A hash call up to its algorithm ("token=hash('sha256', $token)" captures
        // "hash('sha256'"): the keyed rule redacts any literal after it.
        if (preg_match(self::HASH_ALGORITHM, $message, $call, 0, $at) === 1 && $call[0] === $value) {
            return true;
        }

        if (preg_match('/:[ \t]*+\z/', $before) !== 1) {
            return false;
        }

        $key = rtrim($before, " \t:");

        return self::isPhraseValue($message, $at, $key, '', true)
            || (! $escaped && preg_match(self::OUTCOME_VALUE, $message, $outcome, 0, $at) === 1 && self::keepsTail($outcome)
                && preg_match(self::BARE_COLON_PROSE, $message, $unused, 0, $at) === 0
                && preg_match(self::PATH_KEY, substr($message, max(0, $at - self::QUOTE_BEFORE_REACH), min($at, self::QUOTE_BEFORE_REACH))) === 0)
            || (preg_match(self::FLOOR_CODE_VARIABLE, $message, $variable, 0, $at) === 1 && $variable[0] === $value
                && strcasecmp(str_replace(['_', '-', '.'], '', $variable['name']), str_replace(['_', '-', '.'], '', $key)) === 0);
    }

    /**
     * The compatibility floor, part 2: replace every captured value still present
     * with "***". Values made only of letters, digits and '_' are replaced as whole
     * words, so a value "pass" leaves "password" alone; any other value is replaced
     * wherever it occurs. A JSON escape of a line break, carriage return or tab right
     * before a word also ends the word in front of it, so a copy glued after one
     * ({"message":"Login failed\nhunter2xyz"}) is replaced and the escape kept
     * (scrubbedWord()). strtr() takes the longest match first, and runs before the
     * word pass, so a longer value is never cut short by a shorter one inside it.
     *
     * A newer rule may have redacted only part of a value the previous release hid
     * whole (Bearer ab'secret leaves 'secret after the token). So when a value is no
     * longer present intact, or holds an ESC, every run of 4 or more word characters
     * left from it is scrubbed as a word too. In the second pass only for $piecesOf
     * (null: every value): the first already did that for its own values, and on its
     * output a value scrubbed whole (":password") would leave only pieces that are
     * ordinary words.
     *
     * A value that is one of FLOOR_ORDINARY_WORDS ("token=invalid") is scrubbed only
     * right after its key, so the prose around it keeps the word ("the session is
     * invalid"). Returns null when a pattern fails to run.
     *
     * @param list<string> $values
     * @param array<string, true>|null $piecesOf
     */
    private static function scrubPreviousReleaseValues(string $message, array $values, ?array $piecesOf): ?string
    {
        $words = [];
        $splitValues = [];
        $innerSplitValues = [];
        $others = [];
        $ordinary = [];

        foreach ($values as $value) {
            // The value as a reader sees it: without its escape sequences, and without
            // the ESCs left where they parted two words ("my\e[0m\e[1m\e[31mdatabase\e[0mpass"
            // and "my\x1Bdatabase\x1Bpass" read mydatabasepass).
            $escaped = str_contains($value, "\x1B");
            $ownValue = $piecesOf === null || isset($piecesOf[$value]);
            $separated = $escaped ? self::separatedValue($value, $piecesOf === null || ! $ownValue) : $value;
            $read = str_replace("\x1B", '', $separated);

            // An ordinary word is judged as read, without the punctuation after it
            // ("invalid\e[0m." and "invalid." are invalid). Its value is scrubbed after its
            // key as captured, and as read.
            if (in_array(rtrim($read, ':.,!?'), self::FLOOR_ORDINARY_WORDS, true)) {
                $ordinary[$value] = true;
                $ordinary[rtrim($read, ':.,!?')] = true;

                continue;
            }

            // In the second pass a copy split by ESCs ("Zq\x1B8Wv7Ux", "my\x1Bdatabase") is
            // scrubbed where it reads as one of the value's words (see scrubSplitCopies());
            // for a value the first pass knew, only where an ESC splits a word or the run
            // looks like a credential, not where a highlight of a word ends ("forge\x1B@host").
            $split = $piecesOf !== null ? preg_split('/[^A-Za-z0-9_]++/', $read, -1, PREG_SPLIT_NO_EMPTY) ?: [] : [];
            $splitValues = $ownValue ? [...$splitValues, ...$split] : $splitValues;
            $innerSplitValues = $ownValue ? $innerSplitValues : [...$innerSplitValues, ...$split];

            if (strspn($value, self::WORD_CHARACTERS) === strlen($value)) {
                $words[$value] = true;
            } else {
                $intact = str_contains($message, $value);
                $others += $intact ? [$value => '***'] : [];
                // An escape sequence splits a value into words a reader sees apart, and
                // a copy elsewhere may hold only some of them. Its pieces are those of
                // the value as read, not the parameters of its sequences ("31mdatabase"),
                // and those of each part an escape parts off that looks like a credential
                // (credentialParts()), not a highlighted word alone (database, forge),
                // which other lines may show. The second pass scrubs the pieces of a value
                // with escapes the first pass knew again: there, a copy glued to an escape
                // sequence's final letter ("\e[KQKtvqK5zc") was not a word of its own.
                // The parts are scrubbed only in the second pass, which every value with an
                // escape gets, after its split copies: scrubbed in the first, a part would
                // break a copy split elsewhere ("QNkidJ6T\x1BevhDbL") into what no longer
                // reads as the value.
                $words += ($ownValue && ! $intact) || $escaped ? self::wordPieces($read) + ($piecesOf === null ? [] : self::wordPieces(self::credentialParts($separated))) : [];
            }
        }

        $message = strtr($message, $others);

        // Split copies first, so that a word piece scrubbed inside one ("QcnBdFaCA\x1BL798r")
        // does not leave the rest of the copy no longer reading as the value.
        $message = $splitValues === [] ? $message : self::scrubSplitCopies($message, array_values(array_unique($splitValues)), false);
        $message = $message === null || $innerSplitValues === [] ? $message : self::scrubSplitCopies($message, array_values(array_unique($innerSplitValues)), true);

        $text = $message;
        $message = $message === null || $words === [] ? $message : preg_replace_callback(
            '/[A-Za-z0-9_]++/',
            static fn (array $match): string => self::scrubbedWord($text ?? '', $match[0][0], $match[0][1], $words),
            $message,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );

        return $message === null || $ordinary === [] ? $message : self::scrubAfterPreviousReleaseKeys($message, $ordinary);
    }

    /**
     * A word of the message as the floor's word pass leaves it (scrubPreviousReleaseValues()):
     * "***" when it is one of $words; the letter of a JSON escape and "***" when it starts
     * with the n, r or t of a "\n", "\r" or "\t" in front of the rest, which is one of
     * $words ("\nhunter2xyz" gives "\n***"); itself otherwise. The escape is one only after
     * an odd run of backslashes: "\\nhunter2xyz" is a backslash, then the word nhunter2xyz.
     * A backslash run stands before one word only, so counting it keeps the pass linear.
     *
     * @param array<string, true> $words
     */
    private static function scrubbedWord(string $text, string $word, int $at, array $words): string
    {
        if (isset($words[$word])) {
            return '***';
        }

        if (strlen($word) < 2 || ! str_contains('nrt', $word[0]) || ! isset($words[substr($word, 1)])) {
            return $word;
        }

        $backslashes = 0;

        while ($at - $backslashes > 0 && $text[$at - $backslashes - 1] === '\\') {
            $backslashes++;
        }

        return $backslashes % 2 === 1 ? $word[0].'***' : $word;
    }

    /**
     * Replace each copy of a value that ESCs split ("Zq\x1B8Wv7Ux"): a run of word
     * characters joined by ESCs that, read without them, is one of $values (the word
     * runs of such a value, read whole), or 4 bytes or more of one from its start or to
     * its end. A word highlighted elsewhere
     * ("laravel_\x1Bdatabase\x1B") is not such a run, so it is kept. A run starts only
     * where a word does, so a long word is not scanned again from each of its bytes; the
     * values are looked up by their whole text, and in a sorted list of them and one of
     * them reversed by a binary search, so a run is compared with a few values only,
     * however many share its first or last bytes. Returns null when the pattern fails
     * to run. With $inside, only a run whose ESCs split a word counts, or one that
     * looks like a credential (looksLikeCredential()), not a word that only starts or
     * ends with an ESC ("forge\x1B@host").
     *
     * @param list<string> $values
     */
    private static function scrubSplitCopies(string $message, array $values, bool $inside): ?string
    {
        $whole = array_fill_keys($values, true);
        $starts = $values;
        $ends = array_map('strrev', $values);
        sort($starts, SORT_STRING);
        sort($ends, SORT_STRING);

        return preg_replace_callback(
            '/(?<![A-Za-z0-9_])[A-Za-z0-9_]*+(?:\x1B[A-Za-z0-9_]*+)++/',
            static function (array $match) use ($whole, $starts, $ends, $inside): string {
                $read = str_replace("\x1B", '', $match[0]);
                $split = ! $inside || preg_match('/[A-Za-z0-9_]\x1B++[A-Za-z0-9_]/', $match[0]) === 1 || self::looksLikeCredential($read);

                return $split && (isset($whole[$read]) || (strlen($read) >= 4 && (self::startsAny($starts, $read) || self::startsAny($ends, strrev($read)))))
                    ? '***' : $match[0];
            },
            $message
        );
    }

    /**
     * A value with each run of escape sequences replaced by a single ESC, so that
     * removing the ESCs then gives the value as a reader sees it, and splitting at them
     * gives the parts the escapes set apart. Only a value captured on the message as
     * given ($raw) holds sequences: one the second pass took from the message without
     * its escapes holds only the ESCs left between words, and an ESC there and the
     * character after it ("Zq8Wv\x1B7Ux") are no sequence.
     */
    private static function separatedValue(string $value, bool $raw): string
    {
        $runs = $raw ? self::escapeRuns($value) : null;

        if ($runs === null) {
            return $value;
        }

        $separated = '';
        $cursor = 0;

        foreach ($runs as [$run, $offset]) {
            $separated .= substr($value, $cursor, $offset - $cursor)."\x1B";
            $cursor = $offset + strlen($run);
        }

        return $separated.substr($value, $cursor);
    }

    /**
     * The parts of a separated value (separatedValue()) that look like a credential
     * (looksLikeCredential()), joined by spaces. A highlighted word alone ("forge" of
     * "forge\e[1m123", "database") is not one: grep highlights such words in other
     * lines too, which must stay readable.
     */
    private static function credentialParts(string $separated): string
    {
        return implode(' ', array_filter(explode("\x1B", $separated), self::looksLikeCredential(...)));
    }

    /**
     * Whether a part of a value looks like a credential: it mixes letters and digits
     * ("abcd1234", "abcd-1234"), or it runs to CREDENTIAL_PART_LENGTH characters.
     */
    private static function looksLikeCredential(string $part): bool
    {
        return strlen($part) >= self::CREDENTIAL_PART_LENGTH || (strpbrk($part, '0123456789') !== false && preg_match('/[A-Za-z]/', $part) === 1);
    }

    /**
     * Whether a value in $sorted (sorted as strings) starts with $prefix. Those values
     * sort together, from the first value not below $prefix, so one binary search finds
     * whether there is any.
     *
     * @param list<string> $sorted
     */
    private static function startsAny(array $sorted, string $prefix): bool
    {
        [$low, $high] = [0, count($sorted)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = strcmp($sorted[$middle], $prefix) < 0 ? [$middle + 1, $high] : [$low, $middle];
        }

        return isset($sorted[$low]) && str_starts_with($sorted[$low], $prefix);
    }

    /**
     * Replace each of $values with "***" where one of the previous release's patterns
     * still reads it as the value after its key, as that release did; anywhere else in
     * the message it is left alone. Returns null when a pattern fails to run.
     *
     * @param array<string, true> $values
     */
    private static function scrubAfterPreviousReleaseKeys(string $message, array $values): ?string
    {
        foreach (self::PREVIOUS_RELEASE_PATTERNS as [$pattern, $group]) {
            // These patterns already ran on the original message, under the same limits,
            // in previousReleaseValues(), so a failure here is defensive only.
            if (preg_match_all($pattern, $message, $matches, PREG_OFFSET_CAPTURE) === false) {
                return null; // @codeCoverageIgnore
            }

            $output = '';
            $cursor = 0;

            foreach ($matches[$group] ?? [] as [$value, $at]) {
                if (isset($values[$value])) {
                    $output .= substr($message, $cursor, $at - $cursor).'***';
                    $cursor = $at + strlen($value);
                }
            }

            $message = $output.substr($message, $cursor);
        }

        return $message;
    }

    /**
     * The runs of 4 or more word characters in a value, other than literals such as
     * null, bare key words (token, password: a value that runs on into the next key,
     * "abc\x1Btoken=x", must not scrub the key everywhere), and call names (a run followed by '(' or '::', as in bcrypt('x') or
     * Hash::make('x'), where the rule kept the call and redacted its literal).
     *
     * @return array<string, true>
     */
    private static function wordPieces(string $value): array
    {
        $pieces = [];
        $length = strlen($value);

        for ($at = strcspn($value, self::WORD_CHARACTERS); $at < $length; $at += $run + strcspn($value, self::WORD_CHARACTERS, $at + $run)) {
            $run = strspn($value, self::WORD_CHARACTERS, $at);
            $piece = substr($value, $at, $run);

            $next = substr($value, $at + $run, 2);

            if ($run >= 4 && ! in_array(strtolower($piece), [...self::FLOOR_KEEP_WORDS, ...self::BARE_KEY_WORDS], true) && ! str_starts_with($next, '(') && $next !== '::') {
                $pieces[$piece] = true;
            }
        }

        return $pieces;
    }

    /**
     * Redact the value of every key that names a secret.
     *
     * Candidates (a key and its separator) are found left to right; each is then
     * judged in PHP and, when it names a secret, its value is matched anchored right
     * after the separator. Text is consumed only for a redacted value or a kept message
     * or outcome word, so a value can never hide a later key. $escaped tells whether the
     * pass's input held an ESC, also one that another rule has taken since; an outcome
     * word is then not kept (keptOutcome()). Returns null when a pattern fails to run.
     */
    private static function redactKeyedSecrets(string $message, bool $escaped): ?string
    {
        $output = '';
        $cursor = 0;
        $offset = 0;
        $nextRun = 0;
        // The prose guards read the message without its escape sequences (guardView()).
        $guarded = str_contains($message, "\x1B") ? self::guardView($message) : [$message, []];
        [$view, $runs] = $guarded ?? ['', []];
        $failed = $guarded === null;
        $found = 0;
        $afterValue = false;
        $sequences = self::stringSequences($message);
        $auditKeys = self::auditKeys($message);

        // One candidate at a time: the search resumes after the separator, or after a
        // redacted or kept value, so the text inside one is never searched again.
        while (! $failed && ($found = preg_match(self::KEY_CANDIDATE, $message, $candidate, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $start = $candidate[0][1];
            $valueStart = $start + strlen($candidate[0][0]);
            [$open, $key, $close, $sep] = [$candidate['open'][0], $candidate['key'][0], $candidate['close'][0], $candidate['sep'][0]];
            $names = self::namesSecret($message, $start, $open, $key, $close, $sep, $auditKeys, $cursor, $afterValue);
            $viewStart = self::viewOffset($runs, $nextRun, $valueStart);
            // A key that an escape run parts from the quote opening its string
            // ({"message":"\e[1mtoken=x"}, where the key starts in the run's "1m") is
            // read as inside that string, so its value stops at the closing quote.
            $run = $runs[$nextRun - 1] ?? null;
            $open = $open === '' && $close === '' && $run !== null && $run[0] > 0 && $run[0] < $start && $run[1] >= $start
                && self::opensString($message, $run[0] - 1) ? $message[$run[0] - 1] : $open;
            // A quoted key right after an escape run ("\e[31m'password' => x"), whose last
            // letter kept KEY_CANDIDATE from taking the key's opening quote.
            $quoteStart = $start - strlen($close);
            $quoteMissed = $open === '' && $close !== '' && $run !== null && $run[1] === $quoteStart && substr($message, $quoteStart, strlen($close)) === $close;
            $open = $quoteMissed ? $close : $open;
            $enclosing = $close !== '' ? self::enclosingQuote($message, $quoteMissed ? $quoteStart : $start)
                : ($open === '' ? self::quoteBefore($message, $start) : '');
            $outcome = $names === true && ! $escaped && $close === '' && ! str_contains($sep, '=')
                ? self::keptOutcome($message, $valueStart, $open === '' ? $enclosing : ltrim($open, '[')) : null;
            $redaction = $names === true ? $outcome ?? self::redactKeyedValue($message, $valueStart, $open, $key, $close, $sep, $start, $view, $viewStart, $runs, $sequences, $enclosing) : null;
            $redaction = $names === false && $runs !== [] && $open === '' && $close === ''
                ? self::keptMessageInView($message, $start, $key, $sep, $valueStart, $view, $viewStart, $runs, $run, $sequences) : $redaction;
            // A key read as one only after a keyed value (user=bob password: x) was prose
            // before, so its value is taken only when it hides something and, unless it is
            // bounded (isBoundedValue()), holds no other key, which then stays that key's to
            // judge, as before. A kept message or outcome word is passed over whole, as it
            // is without the pair in front.
            $kept = is_array($redaction) && isset($redaction[2]);
            $inner = $afterValue && ! $kept && is_array($redaction) && ! self::isBoundedValue($message, $valueStart, $redaction[0])
                ? preg_match(self::KEY_CANDIDATE, $message, $next, PREG_OFFSET_CAPTURE, $valueStart) : 0;
            $redaction = is_array($redaction) && $afterValue && ! $kept && ($redaction[1] === substr($message, $valueStart, $redaction[0])
                || ($inner === 1 && $next[0][1] < $valueStart + $redaction[0])) ? null : $redaction;
            $failed = $names === null || $redaction === false || $inner === false;

            if (is_array($redaction)) {
                $output .= substr($message, $cursor, $valueStart - $cursor).$redaction[1];
                $cursor = $valueStart + $redaction[0];
            }

            $offset = max($valueStart, $cursor);
        }

        return $failed || $found === false ? null : $output.substr($message, $cursor);
    }

    /**
     * The quote, or JSON-escaped quote, that opens a string right before a key at $start
     * ({"msg":"[token] => x"}), or '' when there is none. Inside that string the same
     * quote can only close it, since one in its text is escaped.
     */
    private static function enclosingQuote(string $message, int $start): string
    {
        $quote = $start > 0 ? $message[$start - 1] : '';

        if ($quote !== '"' && $quote !== "'") {
            return '';
        }

        $quote = $start > 1 && $message[$start - 2] === '\\' ? '\\'.$quote : $quote;
        $at = $start - strlen($quote);

        return $at === 0 || self::isEscapeRunEdge($message[$at - 1]) || str_contains(':=>,[{(', $message[$at - 1]) ? $quote : '';
    }

    /**
     * The quote, or JSON-escaped quote, that opens a string an unquoted key at $start sits
     * in after other text (['msg' => 'a|token:b'], {"msg":"a|token:b"}), or '' when there
     * is none: the nearest quote within QUOTE_BEFORE_REACH bytes before the key, with no
     * line break between, after an opener (as enclosingQuote() reads one, blanks allowed in
     * between). The quote of a string that closed before the key has text in front of it,
     * not an opener ('v', token: x); one that is not closing is read as before, since
     * enclosedLength() takes a quote only when AFTER_CLOSING_QUOTE follows it. Bounded,
     * so a run of many keys stays linear.
     */
    private static function quoteBefore(string $message, int $start): string
    {
        $from = max(0, $start - self::QUOTE_BEFORE_REACH);
        $gap = strcspn(strrev(substr($message, $from, $start - $from)), "\"'\\\r\n");
        $at = $start - $gap - 1;

        if ($gap === $start - $from || ($message[$at] !== '"' && $message[$at] !== "'")) {
            return '';
        }

        $quote = $at > 0 && $message[$at - 1] === '\\' ? '\\'.$message[$at] : $message[$at];
        $before = $at - strlen($quote) + 1;
        $blanks = strspn(strrev(substr($message, max(0, $before - 16), min(16, $before))), " \t");
        $before -= $blanks;

        return $before === 0 || self::isEscapeRunEdge($message[$before - 1]) || str_contains(':=>,[{(', $message[$before - 1]) ? $quote : '';
    }

    /**
     * Whether a key candidate names a secret, judged by its form: an assignment
     * (=, ==, =>, or a quoted/bracketed key with ':') or the bare "key: value" form.
     * In the bare form a key right after '/' is a file path (token:12), and a
     * single-word key preceded by another word is prose ("Invalid token:"), except
     * "client secret:"; a compound key (api_key, DB_PASSWORD) is always a key. A
     * "_confirmation" suffix is ignored. A quoted Composer package name before a
     * Composer value ("vendor/jwt-auth": "^2.0", isPackageEntry()) is no secret key.
     * The word in front is no prose when it ends a key=value pair or the value last
     * redacted or kept, which ends at $redactedEnd (user=bob password: x, token: expired
     * password: x, followsKeyedValue());
     * $afterValue then tells the caller so (see redactKeyedSecrets()).
     * Returns null when the pattern fails to run.
     *
     * @param array<int, string> $auditKeys auditKeys() of the message
     */
    private static function namesSecret(string $message, int $start, string $open, string $key, string $close, string $sep, array $auditKeys, int $redactedEnd, bool &$afterValue): ?bool
    {
        $afterValue = false;

        if (self::isPackageEntry($message, $start, $key, $close, $sep, $auditKeys)) {
            return false;
        }

        $assignment = $close !== '' || str_contains($sep, '=');
        $matched = preg_match($assignment ? self::ASSIGNMENT_KEY : self::COLON_KEY, self::keyTail($key));

        if ($assignment || $matched !== 1) {
            return $matched === false ? null : $matched === 1;
        }

        $before = substr($message, max(0, $start - 7), min(7, $start)).$open;
        $afterWord = strlen($before) >= 2 && strpbrk(substr($before, -1), " \t") !== false
            && strspn($before[strlen($before) - 2], self::WORD_CHARACTERS) === 1; // ASCII only, whatever the locale

        $prose = $afterWord && self::isBareKeyWord($key) && strcasecmp(substr($before, -7, 6), 'client') !== 0;
        $afterValue = $prose && self::followsKeyedValue($message, $start - 1, $redactedEnd);

        return substr($before, -1) !== '/' && (! $prose || $afterValue);
    }

    /**
     * Whether the $length bytes at $offset hold all that a key inside them could redact:
     * one quoted string whose closing quote ends it, also before sentence punctuation
     * (password: 'p@ss word: x', password: "my key: x".; SENTENCE_AFTER_QUOTE), or a value
     * that runs to the end of its line, unless it ends in a secret key's assignment, whose
     * value could start on the next line (password: "x token=). A pattern that fails to
     * run reads as "not bounded" (the caller's own check then runs).
     */
    private static function isBoundedValue(string $message, int $offset, int $length): bool
    {
        $quote = $message[$offset] ?? '';
        $end = $offset + $length;

        if ($length >= 2 && ($quote === '"' || $quote === "'") && $message[$end - 1] === $quote
            && preg_match(self::SENTENCE_AFTER_QUOTE, $message, $unused, 0, $end) === 1) {
            return true;
        }

        if ($end !== strlen($message) && $message[$end] !== "\r" && $message[$end] !== "\n") {
            return false;
        }

        // Key words are short (keyTail()), so the last bytes decide.
        $found = preg_match(self::ASSIGNMENT_AT_END, substr($message, max($offset, $end - 128), min($length, 128)), $assignment);

        return $found === 0 || ($found === 1 && preg_match(self::ASSIGNMENT_KEY, self::keyTail($assignment['key'])) === 0);
    }

    /**
     * Whether the word that ends right before the blank at $blank is a value rather than
     * prose: the end of the value last redacted or kept ($redactedEnd), or of a key=value
     * pair whose value does not start prose (KEYED_PAIR_START).
     * Only a single-word key after a word gets here, and the word lies between that key
     * and the one before it, so each byte is read back at most once and a long run stays
     * linear. A pattern that fails to run reads as a value (fails closed).
     */
    private static function followsKeyedValue(string $message, int $blank, int $redactedEnd): bool
    {
        if ($blank === $redactedEnd) {
            return true;
        }

        $word = $blank;

        while ($word > 0 && strpbrk($message[$word - 1], " \t\r\n\v\f") === false) {
            $word--;
        }

        return preg_match(self::KEYED_PAIR_START, $message, $unused, 0, $word) !== 0;
    }

    /**
     * Whether a key candidate is the name half of a quoted Composer package name before
     * a Composer value ("vendor/jwt-auth": "^2.0", {"tymon/jwt-auth":"2.1.1"},
     * print_r's [tymon/jwt-auth] => 2.1.1, var_dump's ["tymon/jwt-auth"]=> string(5)
     * "2.1.1", `vendor/jwt-auth`: abandoned). KEY_CANDIDATE starts the key after the
     * '/', so the vendor is read back from there over the bytes a vendor may hold
     * (PACKAGE_VENDOR_BYTES), and must start right after the opener that matches the
     * key's closer: the same quote (plain or JSON-escaped) or backtick, or '[' with the
     * same quote, if any, before ']'. vendor/name must then be exactly PACKAGE_NAME, and
     * the value after the separator a COMPOSER_VALUE, or the key one of composer audit's
     * whose whole entry auditKeys() read (a replacement package or null under
     * "abandoned", advisories under "advisories"). A name that is a bare key word
     * (db/password, secret/token, BARE_KEY_WORDS) is a path, not a package. Any other value ("db/password":
     * "hunter2xyz") goes on to be judged as any key's is. A candidate never starts before
     * the previous one's separator, which no vendor holds, so each byte is read back at
     * most once and a long run stays linear. A pattern that fails to run reads as "not
     * a package" (fails closed).
     *
     * @param array<int, string> $auditKeys auditKeys() of the message
     */
    private static function isPackageEntry(string $message, int $start, string $key, string $close, string $sep, array $auditKeys): bool
    {
        if (! in_array($close, ['"', "'", '\\"', '`', ']', '"]', "']"], true) || $start === 0 || $message[$start - 1] !== '/' || self::isBareKeyWord($key)) {
            return false;
        }

        $vendor = $start - 1;

        while ($vendor > 0 && strspn($message[$vendor - 1], self::PACKAGE_VENDOR_BYTES) === 1) {
            $vendor--;
        }

        $opener = str_ends_with($close, ']') ? '['.substr($close, 0, -1) : $close;
        $openerStart = $vendor - strlen($opener);
        $valueStart = $start + strlen($key) + strlen($close) + strlen($sep);

        return $openerStart >= 0 && substr($message, $openerStart, strlen($opener)) === $opener
            && preg_match(self::PACKAGE_NAME, $message, $name, 0, $vendor) === 1
            && strlen($name[0]) === $start + strlen($key) - $vendor
            && (preg_match(self::COMPOSER_VALUE, $message, $unused, 0, $valueStart) === 1 || ($close === '"' && isset($auditKeys[$openerStart])));
    }

    /**
     * The keys of composer audit's "abandoned" and "advisories" maps whose whole entry
     * holds no secret, by the offset of the key's opening quote, each with its section.
     * A section counts only as a member of an outermost object (AUDIT_OBJECT): its first
     * member, or one right after another section's closed map and a ','
     * ({"advisories":{...},"abandoned":{...}}); a section after any other member, or
     * inside another value, is none. Each entry of its map is read one at a time
     * (AUDIT_ENTRY), up to its closing '}' or the end. Only a map whose every entry fits is taken: one
     * entry that does not ({"abandoned":{"a/x-token":"hunter2xyz"}}, an advisory with a
     * field Composer does not write, an escape byte, text glued after a value) leaves the
     * whole map as before. The search for the next section resumes after the entries
     * read, so each byte is read once and a long run stays linear. A pattern that fails
     * to run ends the search (fails closed).
     *
     * @return array<int, string>
     */
    private static function auditKeys(string $message): array
    {
        $keys = [];

        if (! str_contains($message, '"abandoned"') && ! str_contains($message, '"advisories"')) {
            return $keys;
        }

        $offset = 0;

        while (preg_match(self::AUDIT_OBJECT, $message, $object, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $at = $object[0][1] + strlen($object[0][0]);

            // Each section in turn: the first member, then one after each closed map and ','.
            while (preg_match(self::AUDIT_SECTION, $message, $section, 0, $at) === 1) {
                $at += strlen($section[0]);
                $name = $section['section'];
                $found = [];
                $closed = preg_match('/\G\s*+\}/A', $message, $empty, 0, $at) === 1;
                $at += $closed ? strlen($empty[0]) : 0;

                // One entry at a time up to the '}' that closes the map.
                while (! $closed && preg_match(self::AUDIT_ENTRY, $message, $entry, PREG_OFFSET_CAPTURE, $at) === 1 && $entry[$name][1] >= 0) {
                    $found[$entry['key'][1]] = $name;
                    $at = $entry[0][1] + strlen($entry[0][0]);
                    $closed = $entry['end'][0] !== ',';
                }

                if (! $closed) {
                    break;
                }

                $keys += $found;

                if (preg_match('/\G\s*+,\s*+/A', $message, $comma, 0, $at) !== 1) {
                    break;
                }

                $at += strlen($comma[0]);
            }

            $offset = max($at, $object[0][1] + 1);
        }

        return $keys;
    }

    /**
     * The end of a key, without a "_confirmation" suffix. Key words are short, so
     * only the tail matters, which keeps a long run linear.
     */
    private static function keyTail(string $key): string
    {
        $tail = substr($key, -64);

        return strcasecmp(substr($tail, -12), 'confirmation') === 0 ? rtrim(substr($tail, 0, -12), '_.-') : $tail;
    }

    /**
     * Whether a key is a single key word (token, password) rather than a compound.
     */
    private static function isBareKeyWord(string $key): bool
    {
        return in_array(strtolower($key), self::BARE_KEY_WORDS, true);
    }

    /**
     * Redact the value that starts at $offset, after a secret key's separator.
     *
     * Returns [length consumed, replacement] (for a kept message the same text, and true as
     * a third element, see keptMessage()), null when the value is not a secret (a literal,
     * a rule, a config lookup, prose), or false when a pattern failed.
     * The guards for an empty value and for prose read $view, the message as
     * guardView() gives it, at $viewOffset, so an escape sequence in a sentence does
     * not make it a value; the value itself is matched in the message.
     *
     * @param list<array{int, int, int, int}> $runs the runs guardView() removed to make $view
     * @param array{list<int>, list<int>} $sequences stringSequences() of the message
     *
     * @return array{0: int, 1: string, 2?: true}|false|null
     */
    private static function redactKeyedValue(string $message, int $offset, string $open, string $key, string $close, string $sep, int $start, string $view, int $viewOffset, array $runs, array $sequences, string $enclosing): array|false|null
    {
        // Each check below fails closed: a pattern that fails to run reads as "not
        // prose" or "not a rule", so the value goes on to be redacted.
        if (self::isEmptyInEnclosingString($view, max(0, $viewOffset - ($offset - $start)), $viewOffset, $open, $close, ! str_contains($sep, '='))) {
            return null;
        }

        // print_r's "[token] => " with nothing after it, where the separator ran on to
        // the next entry ("[user] => bob") or to the array's closing ")".
        if (str_contains($sep, '=>') && strpbrk($sep, "\r\n") !== false && preg_match(self::PRINT_R_NEXT_ENTRY, $view, $unused, 0, $viewOffset) === 1) {
            return null;
        }

        // Laravel's current_password rule with a stock guard ("required|current_password:web"),
        // only in the rule's own shape: the key whole and lower-case, no quote closing it, a bare ':'
        // and the guard whole (GUARD_RULE_VALUE). "current_password: web" is a value. The
        // run is kept whole, so the scan does not read it again from each key inside it.
        if ($key === 'current_password' && $sep === ':' && $close === '' && preg_match(self::GUARD_RULE_VALUE, $message, $rule, 0, $offset) === 1) {
            return [strlen($rule[0]), $rule[0]];
        }

        if (str_contains($sep, ':') && ! str_contains($sep, '=')) {
            $prose = preg_match(self::COLON_STOP_WORD, $view, $unused, 0, $viewOffset) === 1
                || preg_match(self::COLON_SYMBOL_NAME, $view, $unused, 0, $viewOffset) === 1
                || ($close === '' && preg_match(self::BARE_COLON_PROSE, $view, $unused, 0, $viewOffset) === 1)
                || ($close === '' && self::isBareKeyWord($key) && preg_match(self::BARE_WORD_NUMBER, $view, $unused, 0, $viewOffset) === 1);

            if ($prose) {
                return null;
            }
        }

        // "key = The thing": with a space on both sides of '=', a value that starts a
        // sentence with an article is prose. "key=The" stays a value.
        if ($close === '' && preg_match('/\A[ \t]++==?[ \t]++\z/', $sep) === 1 && preg_match(self::SPACED_EQUALS_PROSE, $view, $unused, 0, $viewOffset) === 1) {
            return null;
        }

        // A message under a quoted or bracketed key ({"token":"CSRF token mismatch."}).
        if ($close !== '' && ! str_contains(str_replace('=>', '', $sep), '=') && self::isMessageValue($view, $viewOffset, $key, $enclosing)) {
            return self::keptMessage($message, $offset);
        }

        // After an unquoted key and ':' only Laravel's stock texts and a quoted outcome phrase
        // (password: "Wrong password") are one: a sentence there may state the secret
        // (password: "The password is sunshine."). The phrase is read in the message, as the
        // floor reads it (isKeptFloorValue()), so one with an escape sequence is redacted.
        // A full stop and then a quote may end the string the key sits in, whose quote opens
        // the key (['msg' => 'password: "Wrong password".']) or comes before it (enclosingQuote()).
        $around = $close === '' && in_array($open, ['"', "'", '\\"', "\\'"], true) ? $open : $enclosing;

        if ($close === '' && ! str_contains($sep, '=')
            && (self::isStockMessage($view, $viewOffset, $key, '', $around) || self::isPhraseValue($message, $offset, $key, '', true, $around))) {
            return self::keptMessage($message, $offset);
        }

        // Colour codes before the value ("DB_PASSWORD=\e[39m\e[37;41mx", VarDumper's
        // "=>\e[39m \e[32m'x'") are passed over, so the value is read, not their first
        // bytes; they are kept in front of the replacement and removed later.
        $skip = self::escapePrefixLength($message, $offset);
        $viewAt = $viewOffset + ($skip > 0 ? strspn($view, " \t\x1B", $viewOffset) : 0);
        $redaction = self::redactValueAt($message, $offset + $skip, $open, $key, $close, $sep, $start, $sequences, $view, $viewAt, $runs, $enclosing);

        return is_array($redaction) ? [$skip + $redaction[0], substr($message, $offset, $skip).$redaction[1]] : $redaction;
    }

    /**
     * Whether a rule string or list ($rules, read in $text up to $end) that holds a piped
     * regex rule (PIPED_REGEX_SEGMENT) has a '.' after it (JOINED_AFTER): a literal may be
     * joined there, which NO_JOINED_LITERAL lets through before a key separator
     * ('required|regex:/[a-z]/' . 'x':), so the rule is not kept and the value is read as
     * the previous release read it. Rules without one keep their reading. A pattern that
     * fails to run reads as joined (fails closed).
     */
    private static function isJoinedPipedRegex(string $rules, string $text, int $end): bool
    {
        return preg_match(self::JOINED_AFTER, $text, $unused, 0, $end) !== 0 && preg_match(self::PIPED_REGEX_SEGMENT, $rules) !== 0;
    }

    /**
     * The result of redactKeyedValue() for a kept message at $offset: a complete quoted
     * string (KEPT_STRING) is consumed unchanged, so its last word and closing quote are not
     * read as a key (password: "Wrong password": login failed), also where the key is one only
     * after a key=value pair, a redacted value or a kept outcome word (user=bob password: "Wrong
     * password": x), which the third element tells redactKeyedSecrets(). Null, so that the scan goes
     * on inside the value, for any other, also one with an escape sequence: the guards read
     * the message without it, so its closing quote may not be the one found here.
     *
     * @return array{int, string, true}|null
     */
    private static function keptMessage(string $message, int $offset): ?array
    {
        return preg_match(self::KEPT_STRING, $message, $string, 0, $offset) === 1 ? [strlen($string[0]), $string[0], true] : null;
    }

    /**
     * The result of redactKeyedSecrets() for an unquoted key that names no secret as read
     * in the message, only because of an escape run: one that the key starts in
     * ("\e[31mpassword: x", where the key read is "31mpassword"), or one in the word before
     * it, which makes a key=value pair read as prose ("\e[31muser=bob password: x"). Read in
     * the guard view, without the run ($view, from $runs, $run the last run before
     * $valueStart), the key is judged as namesSecret() judges any. Only a kept message
     * (keptMessage(), password: "Wrong password": x) is then taken, passed over whole as
     * without the run, so its last word and closing quote are not read as a key; the second
     * pass, over the text without escapes, judges the rest as it would there. Null for any
     * other value, which is left as it was, or false when a pattern failed.
     *
     * @param list<array{int, int, int, int}> $runs
     * @param array{int, int, int, int}|null $run
     * @param array{list<int>, list<int>} $sequences
     *
     * @return array{0: int, 1: string, 2?: true}|false|null
     */
    private static function keptMessageInView(string $message, int $start, string $key, string $sep, int $valueStart, string $view, int $viewStart, array $runs, ?array $run, array $sequences): array|false|null
    {
        // The key and separator hold no ESC past the run the key starts in, if any, so the
        // key's start in the view lies as far before the value's as in the message.
        // Only a complete quoted string is ever kept here (keptMessage()), so the key is not
        // judged again before any other value: most keys a colour code starts hold one.
        if (preg_match(self::KEPT_STRING, $message, $unused, 0, $valueStart) !== 1) {
            return null;
        }

        $keyStart = $run !== null && $run[0] < $start && $run[1] > $start ? $run[1] : $start;
        $afterValue = false;
        $names = self::namesSecret($view, $viewStart - ($valueStart - $keyStart), '', substr($key, $keyStart - $start), '', $sep, [], -1, $afterValue);
        $redaction = $names === true ? self::redactKeyedValue($message, $valueStart, '', substr($key, $keyStart - $start), '', $sep, $keyStart, $view, $viewStart, $runs, $sequences, self::quoteBefore($message, $keyStart)) : null;

        return $names === null || $redaction === false ? false : (is_array($redaction) && isset($redaction[2]) ? $redaction : null);
    }

    /**
     * The result of redactKeyedSecrets() for an outcome word (OUTCOME_VALUE) at $offset,
     * after an unquoted key and ':', or null when there is none; $around is the quote of the
     * string the key sits in, the only one that may close it. The word is consumed, as the
     * value redacted there would be, so that a key after it is still one (token: expired
     * password: x). The caller asks only in a pass whose input holds no ESC, so never in a
     * first pass that a second follows: a word kept there would take away the marker by which
     * the second pass knows such a key when a colour code parted it from its value
     * ("Invalid \e]8;;\x07token: expired password\e[0m: x"). A second pass
     * whose input holds none may keep the word ("\e[33mapi_key\e[0m: refreshed ok").
     *
     * A word before a JSON escape and prose only where keepsTail() allows it.
     *
     * @return array{int, string, true}|null
     */
    private static function keptOutcome(string $message, int $offset, string $around): ?array
    {
        return preg_match(self::OUTCOME_VALUE, $message, $outcome, 0, $offset) === 1 && self::endsWith($outcome, $around)
            && preg_match(self::BARE_COLON_PROSE, $message, $unused, 0, $offset) === 0 && self::keepsTail($outcome) ? [strlen($outcome[0]), $outcome[0], true] : null;
    }

    /** Whether the run just made kept an outcome word or a floor value before a JSON escape and prose (keepsTail()). */
    private static function keptJsonTail(): bool
    {
        return self::$keptJsonTail;
    }

    /**
     * Whether a match of OUTCOME_VALUE may be kept: always without a JSON escape and prose
     * after the word (OUTCOME_JSON_TAIL), and with one only in the run of
     * sanitizeErrorMessage() that allows it, which then learns that one was kept.
     *
     * @param array<array-key, string> $outcome
     */
    private static function keepsTail(array $outcome): bool
    {
        if (($outcome['tail'] ?? '') === '') {
            return true;
        }

        self::$keptJsonTail = self::$keptJsonTail || self::$keepJsonTails;

        return self::$keepJsonTails;
    }

    /**
     * The length of the complete escape sequences, and the blanks between and after
     * them, that start at $offset; 0 when no sequence starts there.
     */
    private static function escapePrefixLength(string $message, int $offset): int
    {
        $at = $offset;

        while (preg_match(self::ESCAPE_SEQUENCE.'A', $message, $run, 0, $at) === 1) {
            $at += strlen($run[0]);
            $at += strspn($message, " \t", $at);
        }

        return $at - $offset;
    }

    /**
     * Redact the value itself, at $offset, once redactKeyedValue() has found it is not
     * prose: the same return as redactKeyedValue(). The guards for a constant, a dump
     * value, a hash algorithm and a rule list read $view at $viewOffset, so a colour code
     * around one does not make it a value. $enclosing is the quote of the string around the key
     * (enclosingQuote()).
     *
     * @param array{list<int>, list<int>} $sequences stringSequences() of the message
     * @param list<array{int, int, int, int}> $runs the runs guardView() removed to make $view
     *
     * @return array{int, string}|false|null
     */
    private static function redactValueAt(string $message, int $offset, string $open, string $key, string $close, string $sep, int $start, array $sequences, string $view, int $viewOffset, array $runs, string $enclosing): array|false|null
    {
        // A variable expression that reads as code ($this->apiKey, $token), with any
        // quoted default or fallback in it redacted.
        if (preg_match(self::VARIABLE_VALUE, $message, $variable, 0, $offset) === 1 && self::isCodeVariable(self::withoutDefaults($variable[0]))) {
            $kept = self::redactDefaultLiterals($variable[0]);

            return $kept === $variable[0] ? null : [strlen($variable[0]), $kept];
        }

        // An "auth" key naming its driver ({"auth":"none"}) holds no secret.
        if (strcasecmp($key, 'auth') === 0 && preg_match(self::AUTH_DRIVER, $message, $unused, 0, $offset) === 1) {
            return null;
        }

        // A rule, cast or translation key is a non-secret only as a quoted value in the
        // => or quoted-key form ('hashed', {"password":"validation.required"}), also as a
        // list of them (['required', 'string'], RULE_LIST). A rule list is kept whole, so
        // the scan does not read a chain of guard rules in it again from each
        // current_password: inside. A list with colour codes in it
        // ("array(\e[31m'required'\e[0m, 'string')") is read without them, in $view
        // (VIEW_RULE_LIST), and kept up to where its end falls in the message; the codes
        // are removed later. In the second pass, where removing them left a lone ESC
        // between two parts of the list, the view is the message itself, and the ESC is
        // dropped from the kept list, which it would otherwise split with a space.
        if (str_contains($sep, '=>') || ($close !== '' && str_contains($sep, ':'))) {
            // There the floor also takes a rule string only up to a byte that stops its value
            // ("password=>'required|regex:/(x)/'" up to the ')'), so one holding such a byte is
            // redacted as before, not left as the floor's residue (FLOOR_VALUE_STOPS); and so is
            // a regex rule, which the previous release never kept there either, so its
            // quotes stay as they were ("password=>'***'").
            $floorTakesList = $close === '' && str_ends_with($sep, '=>');

            if (((preg_match(self::RULE_VALUE, $message, $rules, 0, $offset) === 1
                    && (! $floorTakesList || (strcspn($rules[0], self::FLOOR_VALUE_STOPS) === strlen($rules[0]) && ! str_contains($rules[0], 'regex:'))))
                || (! $floorTakesList && preg_match(self::RULE_LIST, $message, $rules, 0, $offset) === 1))
                && ($close !== '' || preg_match(self::COMPARISON_AFTER, $message, $unused, 0, $offset + strlen($rules[0])) !== 1)
                && ! self::isJoinedPipedRegex($rules[0], $message, $offset + strlen($rules[0]))) {
                return [strlen($rules[0]), $rules[0]];
            }

            if (! $floorTakesList && preg_match(self::VIEW_RULE_LIST, $view, $rules, 0, $viewOffset) === 1
                && preg_match(self::COMPARISON_AFTER, $view, $unused, 0, $viewOffset + strlen($rules[0])) !== 1
                && ! self::isJoinedPipedRegex($rules[0], $view, $viewOffset + strlen($rules[0]))) {
                $length = self::textOffset($runs, $viewOffset + strlen($rules[0])) - $offset;
                $list = substr($message, $offset, $length);

                return [$length, $runs === [] ? str_replace("\x1B", '', $list) : $list];
            }

            if (preg_match(self::TRANSLATION_KEY_VALUE, $message, $unused, 0, $offset) === 1) {
                return null;
            }
        }

        // A constant in a PHP array ('password' => PASSWORD_DEFAULT), not print_r's [password] => VALUE.
        if (($open === '"' || $open === "'") && $close === $open && str_contains($sep, '=>') && preg_match(self::PHP_CONSTANT, $view, $constant, 0, $viewOffset) === 1 && self::endsWith($constant, $enclosing)) {
            return null;
        }

        // A dump value in a dump's own form (["token"]=> int(42), [token] => Array).
        if (str_starts_with($open, '[') && str_ends_with($close, ']') && str_contains($sep, '=>') && preg_match(self::DUMP_VALUE, $view, $unused, 0, $viewOffset) === 1) {
            return null;
        }

        // A hash call with a colour code in or around its algorithm ("hash(\e[32m'sha256'\e[39m, $token)"):
        // the algorithm, up to the first ',' outside an escape sequence, is kept as below.
        if (preg_match(self::HASH_ALGORITHM, $message, $unused, 0, $offset) !== 1 && preg_match(self::HASH_ALGORITHM, $view, $unused, 0, $viewOffset) === 1
            && preg_match('/\G((?:[^,)\r\n\x1B]++|'.self::FIRST_ESCAPE.'|\x1B)*+)((?:[^)\r\n\x1B]++|'.self::FIRST_ESCAPE.'|\x1B)*+\)?)/', $message, $call, 0, $offset) === 1) {
            return [strlen($call[0]), $call[1].self::redactCallArguments($call[2])];
        }

        // A list of quoted strings only, with a bracket inside one ('regex:/[a-z]/'), is
        // redacted whole (QUOTED_STRING_LIST); the list value below ends at that bracket.
        if (preg_match(self::QUOTED_STRING_LIST, $message, $strings, 0, $offset) === 1 && strpbrk(substr($strings[0], 1, -1), '[]()') !== false) {
            return [strlen($strings[0]), self::redactQuotedStrings($strings[0])];
        }

        $matched = preg_match(self::KEYED_VALUE, $message, $value, PREG_UNMATCHED_AS_NULL, $offset);

        if ($matched !== 1 || $value['keep'] !== null) {
            return $matched === false ? false : null;
        }

        if ($value['call'] !== null) {
            // A hash algorithm's name as the first argument is kept (hash('sha256', $token)).
            $algorithm = preg_match(self::HASH_ALGORITHM, $value['call'], $first) === 1 ? $first[0] : '';

            $kept = $algorithm !== '' ? $algorithm : substr($value['call'], 0, (int) strpos($value['call'], '(') + 1);

            return [strlen($value['call']), $kept.self::redactCallArguments(substr($value['call'], strlen($kept)))];
        }

        // An empty string holds no secret ({"password":""}, string(0) "").
        if (in_array($value['quoted'] ?? $value['dumped'], ['""', "''"], true)) {
            return null;
        }

        if ($value['dump'] !== null && $value['dumped'] !== null) {
            return [strlen($value['dump'].$value['dumped']), $value['dump'].self::redactQuotedStrings($value['dumped'])];
        }

        if ($value['quoted'] !== null) {
            return [strlen($value['quoted']), self::redactQuotedStrings($value['quoted'])];
        }

        if ($value['escaped'] !== null) {
            return [strlen($value['escaped']), '\\"***'.(strlen($value['escaped']) > 3 && str_ends_with($value['escaped'], '\\"') ? '\\"' : '')];
        }

        if (($value['list'] ?? $value['object']) !== null) {
            return self::redactBracketedValue($value['list'] ?? $value['object'], $close !== '');
        }

        // Plain value. Inside a quoted string ("Cookie":"laravel_session=abc"), also a
        // JSON-escaped one (\"token: abc\"), or a brace ({password: x}) it stops at what
        // closes that structure.
        $stop = $open !== '' && $close === '' ? (str_starts_with($open, '\\') ? $open : substr($open, -1)) : (substr($message, max(0, $start - 1), min(1, $start)) === '{' ? '}' : '');
        // Inside a string opened right before the key ({"msg":"[password] => x"}) it stops
        // at that string's closing quote.
        $limit = $enclosing === '' ? PHP_INT_MAX : self::enclosedLength($message, $offset, $enclosing);
        $length = self::plainValueLength($message, $offset, $stop, $sequences, $limit);

        return $length === 0 ? null : [$length, '***'];
    }

    /**
     * The length of a plain value at $offset up to the quote that closes the string it
     * sits in (AFTER_CLOSING_QUOTE), or PHP_INT_MAX when the value ends before one. Read
     * only as far as a plain value runs, so many values stay linear.
     */
    private static function enclosedLength(string $message, int $offset, string $quote): int
    {
        $closing = preg_quote($quote, '/').self::AFTER_CLOSING_QUOTE;
        // A quote in a string that is not JSON-escaped itself is not closing after a backslash.
        $escaped = strlen($quote) === 1 ? '\\\\[^\s&;,)\]\x1B]|' : '';
        $pattern = '/\G(?:[^"\'\\\\\s&;,)\]\x1B]++|'.$escaped.'(?!'.$closing.')["\'\\\\]|'.self::FIRST_ESCAPE.'|\x1B)*+(?='.$closing.')/';

        return preg_match($pattern, $message, $text, 0, $offset) === 1 ? strlen($text[0]) : PHP_INT_MAX;
    }

    /**
     * The length of a plain value at $offset: up to whitespace, a character that stops a
     * plain value (& ; , ) ]) or $stop, read through each complete escape sequence in it
     * even when the sequence holds one of those ("hunter\e[01;31m\e[K2xyz", grep's
     * colours), so its tail is not left after the marker. It stops before a sequence
     * that a key and its separator, or an Authorization label, follow (that key is the
     * next one, "abc\e[0mapi_key: x", also with escapes before its separator; a two-byte sequence does not count, since in the second pass an ESC left as a
     * separator can read as one), and before a sequence that
     * holds such a character and ends the value ("abc\e]8;;\e\\" at the end) or that a key
     * word follows, separator or not ("abc\e[1;31m\"token\"\e[22m: x"), as the value once
     * stopped inside it. It also stops before a BEL or an ST that ends the string
     * sequence a value in a hyperlink's URL sits in, and before a whole closing tag
     * ("</error>", CLOSING_TAG), also after a sequence or a stray ESC. A sequence at the end then stays whole to be removed later. A stray ESC is part of the value. Each byte is read
     * once, so a run of many values stays linear. With $limit, it reads at most that
     * many bytes and answers $limit when the value runs on: a caller that only asks
     * whether the value ends within a capture then never reads past it.
     *
     * @param array{list<int>, list<int>} $sequences stringSequences() of the message
     */
    private static function plainValueLength(string $message, int $offset, string $stop, array $sequences, int $limit = PHP_INT_MAX): int
    {
        // A two-byte $stop (an escaped quote, \") stops the value only whole.
        $stops = " \t\n\r\v\f&;,)]".substr($stop, 0, 1);
        $at = $offset;
        $end = min(strlen($message), $offset + min($limit, strlen($message)));

        while (true) {
            $at += strcspn($message, "\x1B\x07<".$stops, $at, max(0, $end - $at));

            if ($at >= $end) {
                return min($at, $end) - $offset;
            }

            // A BEL ends the string sequence the value sits in ("\e]8;;https://x/?token=abc\x07"),
            // and a closing tag a value that a console tag opened ("<error>pass=x</error>"),
            // also right after the separator, where the value is empty
            // ("<comment>password:</comment> x"); anywhere else either is part of the value.
            if (in_array($message[$at], ["\x07", '<'], true)) {
                if ($message[$at] === '<' ? preg_match(self::CLOSING_TAG, $message, $unused, 0, $at) === 1 : $at > $offset && self::insideStringSequence($sequences, $offset, $at)) {
                    return $at - $offset;
                }

                $at++;

                continue;
            }

            if (strlen($stop) > 1 && substr($message, $at, 1) === $stop[0] && substr($message, $at, strlen($stop)) !== $stop) {
                $at++;

                continue;
            }

            if (substr($message, $at, 1) !== "\x1B") {
                return $at - $offset;
            }

            // An ST ends the string sequence the value sits in ("\e]8;;https://x/?token=abc\e\\").
            // Checked before the run is matched: from an ST the run may chain through every
            // sequence after it ("\ePtoken=ab\e\\\ePtoken=ab\e\\..."), to the end of the message.
            if ($at > $offset && substr($message, $at, 2) === "\x1B\\" && self::insideStringSequence($sequences, $offset, $at)) {
                return $at - $offset;
            }

            $run = self::escapeRunAt($message, $at);
            $length = max(1, strlen($run));
            $after = substr($message, $at + $length, 1);
            $keyWord = preg_match(self::KEY_WORD_AFTER_ESCAPE, $message, $word, 0, $at + $length) === 1;
            $keyFollows = $length > 2 && (preg_match(self::KEY_AFTER_ESCAPE, $message, $unused, 0, $at + $length) === 1
                || ($keyWord && strpbrk(substr($message, $at + $length + strlen($word[0]) + self::escapePrefixLength($message, $at + $length + strlen($word[0])), 1), ':=') !== false));
            $holdsStop = strpbrk($run, $stops) !== false;
            $endsValue = $holdsStop && ($after === '' || ($after !== "\x1B" && self::isEscapeRunEdge($after)) || strpbrk($after, $stops) !== false
                || $keyWord);
            // A whole closing tag after a sequence or a lone ESC ("abc\e[39;49m</error>")
            // ends a value that a console tag opened. Not after a two-byte sequence, which
            // in text without its escapes may be an ESC left between two words and the
            // letter after it ("vzD\x1BE</error>").
            $closes = $length !== 2 && preg_match(self::CLOSING_TAG, $message, $unused, 0, $at + $length) === 1;

            if ($at > $offset && ($closes || ($length > 1 && ($keyFollows || $endsValue)))) {
                return $at - $offset;
            }

            $at += $length;
        }
    }

    /**
     * Where each string sequence (OSC, DCS, SOS, PM, APC) of $message starts, and where
     * its text, which runs from its introducer to the first control character, ends.
     * Found once per message by the caller and handed to insideStringSequence(), so
     * every value read in the message is looked up in the same list. None when the
     * message holds no ESC, or when the pattern fails to run (then no value is cut at
     * a BEL or an ST, and it is redacted the longer for it).
     *
     * @return array{list<int>, list<int>}
     */
    private static function stringSequences(string $message): array
    {
        $sequences = [[], []];

        if (str_contains($message, "\x1B") && preg_match_all(self::STRING_SEQUENCE_TEXT, $message, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$text, $start]) {
                $sequences[0][] = $start;
                $sequences[1][] = $start + strlen($text);
            }
        }

        return $sequences;
    }

    /**
     * Whether $offset lies inside a string sequence opened before it whose text ends at
     * $end, the BEL or ST a value reached, looked up by a binary search in $sequences
     * (stringSequences() of the message), so many values stay linear.
     *
     * @param array{list<int>, list<int>} $sequences
     */
    private static function insideStringSequence(array $sequences, int $offset, int $end): bool
    {
        [$starts, $ends] = $sequences;
        [$low, $high] = [0, count($starts)];

        // The last string sequence whose introducer (ESC and one byte) ends at $offset or before.
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $starts[$middle] + 2 <= $offset ? [$middle + 1, $high] : [$low, $middle];
        }

        return $low > 0 && $ends[$low - 1] === $end;
    }

    /**
     * Where a floor capture that the patterns end at $end really ends, when it stopped
     * inside an escape sequence: its last ESC starts a complete sequence that runs past
     * $end, and the capture holds only that sequence's start (VALUE_ESCAPE_TAIL: the
     * ESC, a CSI's parameters or a string sequence's number, never text), as "abc\e" of
     * "token=abc\e]8;;\e\\" or "my\e[01" of "my\e[01;31m\e[Kdatabase". The capture then
     * ends before the ESC, so that scrubbing it never breaks that sequence, or one like
     * it in a copy elsewhere, and shows the rest of it ("***;31m").
     */
    private static function valueEnd(string $message, int $start, int $end): int
    {
        $at = strrpos(substr($message, $start, $end - $start), "\x1B");

        return $at !== false && preg_match(self::VALUE_ESCAPE_TAIL, substr($message, $start + $at, $end - $start - $at)) === 1
            && preg_match(self::SINGLE_ESCAPE.'A', $message, $unused, 0, $start + $at) === 1 ? $start + $at : $end;
    }

    /**
     * Whether a key that sits inside an enclosing quoted string ("token: " in
     * {"message":"token: "}) has no value: what follows its separator is that string's
     * closing quote (after any escaped line break or tab written out, as in
     * "Password:\n", also double-escaped inside a JSON string after a ':' key,
     * \"Password:\\n\", but not after '=', where the previous release took it), then
     * (after any whitespace, as in pretty-printed JSON) the end, a closing ) ] or }, or
     * a , ; or : that is followed by another quoted string (also a JSON-escaped one), an
     * opening bracket or the end. In a list (the string follows '[' or ','), the next
     * item may also be a literal or a short number, LIST_LITERAL (["token: ", 42],
     * ["token: ", -1.5]). A quote followed by anything else (PGPASSWORD="hunter2",
     * "PGPASSWORD=" hunter2, 'password=';hunter2) may open a value.
     */
    private static function isEmptyInEnclosingString(string $message, int $start, int $offset, string $open, string $close, bool $colon): bool
    {
        $quote = ltrim($open, '[');

        while (true) {
            if (in_array(substr($message, $offset, 2), ['\\n', '\\r', '\\t'], true)) {
                $offset += 2;
            } elseif ($colon && in_array(substr($message, $offset, 3), ["\x5C\x5Cn", "\x5C\x5Cr", "\x5C\x5Ct"], true)) {
                $offset += 3;
            } else {
                break;
            }
        }

        if ($close !== '' || $quote === '' || substr($message, $offset, strlen($quote)) !== $quote) {
            return false;
        }

        $at = $offset + strlen($quote);
        $at += strspn($message, " \t\r\n", $at);
        $next = substr($message, $at, 1);

        if ($next === '' || strpbrk($next, ')]}') !== false) {
            return true;
        }

        if (strpbrk($next, ',;:') === false) {
            return false;
        }

        $item = $at + 1 + strspn($message, " \t\r\n", $at + 1);
        $after = substr($message, $item, 1);
        // What precedes the opening quote, within a short window so a long run stays linear.
        $inList = $next === ',' && in_array(substr(rtrim(substr($message, max(0, $start - 16), min(16, $start))).$open, -2, 1), ['[', ','], true);

        return $after === '' || strpbrk($after, '"\'[{') !== false || in_array(substr($message, $item, 2), ['\\"', "\\'"], true)
            || ($inList && preg_match(self::LIST_LITERAL, $message, $unused, 0, $item) === 1);
    }

    /**
     * Whether a variable expression reads as code rather than a password that starts
     * with '$': it accesses a property ($this->apiKey, $user?->token), or one of its
     * names refers to a secret ($token, self::$secret, $config['password']). A lookup
     * call's quoted name must refer to a secret too ($request->input('password')), so
     * that a literal in the call ($request->input('hunterxyz')) is not kept.
     */
    private static function isCodeVariable(string $expression): bool
    {
        $names = substr($expression, (int) strpos($expression, '$'));

        foreach (preg_match_all('/\([\'"]([^\'"]++)/', $names, $arguments) > 0 ? $arguments[1] : [] as $argument) {
            if (preg_match(self::SECRET_NAME_WORD, $argument) !== 1) {
                return false;
            }
        }

        return str_contains($names, '->') || preg_match(self::SECRET_NAME_WORD, $names) === 1;
    }

    /**
     * Whether the value at $offset of $view is a message rather than a secret: a
     * sentence (QUOTED_SENTENCE) that ends as a message does, holds a verb or status
     * word and names the key; one of Laravel's stock password messages under a password
     * key (LARAVEL_AUTH_MESSAGE); or a short outcome phrase (QUOTED_PHRASE,
     * isStatusPhrase()), also after var_dump's "string(N) ". Any other value of two or
     * more sentences is redacted. An unquoted message may end at $enclosing, the quote of
     * the string around its key.
     */
    private static function isMessageValue(string $view, int $offset, string $key, string $enclosing): bool
    {
        if (preg_match(self::QUOTED_SENTENCE, $view, $sentence, 0, $offset) === 1 && self::closesAround($sentence, $enclosing)
            && self::isMessageSentence(rtrim($sentence[0], '"\'\\'), $key)) {
            return true;
        }

        if (self::isStockMessage($view, $offset, $key, $enclosing)) {
            return true;
        }

        // Only the phrase guard reads past var_dump's "string(N) ": a sentence there stays
        // redacted, as in the previous release ("string(25) \"The password is sunshine.\"").
        $offset += preg_match(self::DUMP_STRING_PREFIX, $view, $prefix, 0, $offset) === 1 ? strlen($prefix[0]) : 0;

        return self::isPhraseValue($view, $offset, $key, $enclosing);
    }

    /**
     * Whether the value at $offset of $text is a short outcome phrase (QUOTED_PHRASE,
     * isStatusPhrase()). After an unquoted key and ':' ($colonForm) only a quoted one of two
     * words or more without a PHRASE_VERB: a single word (token: "Expired") and a phrase
     * with is, has or been (password: "The password has expired.") are redacted there.
     * $around is the quote of the string the key sits in, when that is not $enclosing
     * (the colon form: ['msg' => 'password: "Wrong password".']); see closesAround().
     */
    private static function isPhraseValue(string $text, int $offset, string $key, string $enclosing, bool $colonForm = false, ?string $around = null): bool
    {
        if (preg_match(self::QUOTED_PHRASE, $text, $phrase, 0, $offset) !== 1 || ! self::endsWith($phrase, $enclosing) || ! self::closesAround($phrase, $around ?? $enclosing)
            || ($colonForm && (($phrase[1] ?? '') === '' || preg_match(self::PHRASE_VERB, $phrase[0]) !== 0))) {
            return false;
        }

        return self::isStatusPhrase(($phrase[2] ?? '') !== '' ? $phrase[2] : $phrase['bare'] ?? '', $key, ! $colonForm && ($phrase['enclosing'] ?? '') === '');
    }

    /** Whether the value at $offset of $view is one of Laravel's stock password messages (LARAVEL_AUTH_MESSAGE) under a password key. */
    private static function isStockMessage(string $view, int $offset, string $key, string $enclosing, ?string $around = null): bool
    {
        return preg_match(self::PASSWORD_KEY_WORD, self::keyWord($key)) === 1
            && preg_match(self::LARAVEL_AUTH_MESSAGE, $view, $stock, 0, $offset) === 1 && self::endsWith($stock, $enclosing)
            && self::closesAround($stock, $around ?? $enclosing);
    }

    /**
     * Whether a quote that NOT_CONCATENATED read right after a message's full stop (its
     * "closer") is $around, the quote that opened the string the key sits in: inside that
     * string the same quote can only close it. Any other quote may open a second literal
     * ("Wrong password".' abc123'). True when no such quote was read.
     *
     * @param array<array-key, string> $match
     */
    private static function closesAround(array $match, string $around): bool
    {
        return in_array($match['closer'] ?? '', ['', $around], true);
    }

    /**
     * Whether a match of a pattern with ENCLOSING_END ended at the end of the line or
     * entry, or at $enclosing, not at any other quote.
     *
     * @param array<array-key, string> $match
     */
    private static function endsWith(array $match, string $enclosing): bool
    {
        return in_array($match['enclosing'] ?? '', ['', $enclosing], true);
    }

    /**
     * Whether one sentence reads as a message for its key: it ends as a message does
     * (SENTENCE_ENDING), holds a verb or status word (SENTENCE_VERB) and names the key's
     * secret word.
     */
    private static function isMessageSentence(string $sentence, string $key): bool
    {
        return preg_match(self::SENTENCE_ENDING, $sentence) === 1 && preg_match(self::SENTENCE_VERB, $sentence) === 1
            && self::sentenceNamesKey($sentence, $key);
    }

    /** The secret word a key name ends in (KEY_WORD), or '' when it ends in none. */
    private static function keyWord(string $key): string
    {
        return preg_match(self::KEY_WORD, self::keyTail($key), $word) === 1 ? $word[0] : '';
    }

    /**
     * Whether a phrase of one to four words states an outcome for its key: a single
     * capitalised status word ("Unauthenticated", "Forbidden"), or a status word, the
     * key's secret word and only words of STATUS_PHRASE_WORD ("Token expired", "Invalid
     * token", "Invalid API key"), or PHRASE_OUTCOME in place of the status word ("Wrong
     * password"). A lower-case word alone ("invalid"), "Wrong" alone and a phrase with
     * any other word ("Invalid hunter token", "Sunshine expired") are redacted, and so is
     * a single word without $singleWord ({"msg":"[password] => Expired"}).
     */
    private static function isStatusPhrase(string $phrase, string $key, bool $singleWord): bool
    {
        $words = preg_split('/[ \t]++/', $phrase) ?: [];

        if (count($words) === 1) {
            return $singleWord && ctype_upper($phrase[0]) && preg_match(self::STATUS_WORD_WHOLE, $phrase) === 1;
        }

        $status = preg_match(self::PHRASE_OUTCOME, $phrase) === 1;
        $words = $status ? preg_split('/[ \t]++/', (string) preg_replace(self::PHRASE_OUTCOME, 'invalid', $phrase)) ?: [] : $words;

        foreach ($words as $word) {
            $isStatus = preg_match(self::STATUS_WORD_WHOLE, $word) === 1;
            $status = $status || $isStatus;

            if (! $isStatus && preg_match(self::STATUS_PHRASE_WORD, $word) !== 1 && ! self::sentenceNamesKey($word, $key)) {
                return false;
            }
        }

        return $status && self::sentenceNamesKey($phrase, $key);
    }

    /**
     * Whether a sentence names the secret word its key ends in ("The token has
     * expired." under token, "The password field is required." under password).
     */
    private static function sentenceNamesKey(string $sentence, string $key): bool
    {
        $word = self::keyWord($key);

        return $word !== '' && preg_match('/\b'.$word.'\b/i', $sentence) === 1;
    }

    /**
     * Redact a call's arguments, after its name or its hash algorithm: each quoted
     * string, or, when they hold a key and its separator (['password' => x],
     * secret: x), everything up to the call's closing ')', since a key's value there may
     * be bare. Arguments that are only strings, variables and literals (PLAIN_ARGUMENTS)
     * hold no bare word, so a key in one of their strings ('token: x') does not count. A
     * failed search counts as a key.
     */
    private static function redactCallArguments(string $arguments): string
    {
        if (preg_match(self::KEY_CANDIDATE, $arguments) === 0 || preg_match(self::PLAIN_ARGUMENTS, $arguments) === 1) {
            return self::redactQuotedStrings($arguments);
        }

        $lead = strspn($arguments, ", \t");

        return substr($arguments, 0, $lead).'***'.(strlen($arguments) > $lead && str_ends_with($arguments, ')') ? ')' : '');
    }

    /**
     * Redact a bracketed value: the quoted strings of a list or a flat object (an
     * object's quoted keys are kept), or the whole content when nothing is quoted.
     * Left alone: an empty value, a PHP map (['guard' => 'web']), a list whose first
     * entry reads as a sentence (Laravel validation errors, also JSON-escaped), and,
     * under a quoted key, a list of translation keys only (["validation.min.string"]).
     * Under an unquoted key (token=[...]) the compatibility floor would scrub such a
     * list down to "***]", so it is redacted as the previous release did.
     *
     * @return array{int, string}|null
     */
    private static function redactBracketedValue(string $value, bool $quotedKey): ?array
    {
        $inner = trim($value, "[](){} \t");

        if ($inner === '' || str_contains($value, '=>') || preg_match('/\A[\[(][ \t]*+\\\\?["\'][A-Z][a-z]*+[ \t]++[a-z]/', $value) === 1
            || ($quotedKey && preg_match(self::TRANSLATION_KEY_LIST, $value) === 1)) {
            return null;
        }

        if (strpbrk($inner, '"\'') !== false) {
            return [strlen($value), self::redactQuotedStrings($value)];
        }

        $last = substr($value, -1);

        return [strlen($value), $value[0].'***'.(strpbrk($last, ')]}') !== false ? $last : '')];
    }

    /**
     * Redact every quoted string, keeping its quotes; a quoted string followed by ':'
     * is an object key and is kept whole, and an unterminated one is redacted to the end.
     * A value of JSON-escaped strings and bare scalars only (ESCAPED_STRINGS_ONLY,
     * [\"a\",\"b\"] or [\"x\",481516234] in a JSON string) has each string and scalar
     * redacted on its own, keys too, so the closing bracket after them is kept; any other value with one is read as before, where its first
     * quote opens a string that runs to the end.
     */
    private static function redactQuotedStrings(string $value): string
    {
        if (str_contains($value, '\\"') && preg_match(self::ESCAPED_STRINGS_ONLY, $value) === 1) {
            return preg_replace_callback(
                self::ESCAPED_STRING_OR_SCALAR,
                static fn (array $match): string => $match[0][0] === '\\' ? '\\"***\\"' : '***',
                $value
            ) ?? '***'; // Fail closed: drop the whole value.
        }

        // The key branch skips past a key whole, so the scan does not restart at its
        // closing quote and read '":"' as a string.
        return preg_replace_callback(
            '/(?:'.self::DOUBLE_QUOTED.'|'.self::SINGLE_QUOTED.')[ \t]*+:(*SKIP)(*FAIL)'
                .'|"'.self::DOUBLE_QUOTED_TEXT.'("?)|\''.self::SINGLE_QUOTED_TEXT.'(\'?)/',
            static fn (array $match): string => $match[0][0].'***'.($match[1] ?? '').($match[2] ?? ''),
            $value
        ) ?? '***'; // Fail closed: drop the whole value.
    }

    /**
     * A variable expression without its defaults and fallback, so that their text
     * ("?? 'token'") is not read as a name of the variable (isCodeVariable()).
     */
    private static function withoutDefaults(string $expression): string
    {
        return preg_replace('/[ \t]*+(?:,|\?\?)[ \t]*+'.self::VARIABLE_DEFAULT.'/i', '', $expression) ?? '';
    }

    /**
     * A kept variable expression with each quoted default or fallback that is not
     * empty redacted ($request->input('password', '***'), $data['password'] ?? '***').
     */
    private static function redactDefaultLiterals(string $expression): string
    {
        return preg_replace_callback(
            self::VARIABLE_DEFAULT_LITERAL,
            static fn (array $match): string => strlen($match[0]) === 2 ? $match[0] : $match[0][0].'***'.$match[0][0],
            $expression
        ) ?? '***'; // Fail closed: drop the whole value.
    }

    /**
     * Redact the credential in an Authorization header value.
     *
     * The value is redacted as the previous release did (redactAuthorizationValueAsBefore())
     * unless it takes one of these shapes, each recognised positively, with nothing that
     * could hold a key of its own where the rest is read again:
     * - a status phrase and a known scheme ("Invalid token. Bearer abc", "Not authorized:
     *   Bearer abc", AUTHORIZATION_PHRASE_PREFIX): the phrase and the scheme are kept and
     *   everything after the scheme is redacted;
     * - a status word that colour codes part from what follows ("Unauthenticated.\e[0m
     *   Bearer abc"), read as without them;
     * - colour codes before the value ("\e[0m Bearer abc"), passed over;
     * - a label of AUTHORIZATION_LABEL and ':' (token: x, Bearer: x), also coloured
     *   ("\e[33mtoken\e[0m: x"): the label is kept and the rest is redacted.
     * Where the rest is read again (the second and third), it must start with a label
     * word or be a lone token, after any colour codes, and hold no other escape and no
     * key and separator (KEY_CANDIDATE) other than its own label: anything else is read
     * as before, so the rule of a key there sees it.
     */
    private static function redactAuthorizationValue(string $value, string $terminator, bool $afterStatus = false): string
    {
        $end = $terminator === '' ? strlen($value) : self::quotedLength($value, $terminator);
        $header = substr($value, 0, $end);

        // Prose is judged without escape sequences ("unauthorized.\e[0m"), see guardView().
        [$view, $runs] = str_contains($header, "\x1B") ? self::guardView($header) ?? [$header, []] : [$header, []];

        if (preg_match(self::AUTHORIZATION_PROSE, $view) === 1) {
            return $value;
        }

        // As before: a status word that opens the value, kept once; the rest is read again.
        if (! $afterStatus && preg_match(self::AUTHORIZATION_STATUS_PREFIX, $header, $prefix) === 1) {
            return $prefix[0].self::redactAuthorizationValue(substr($value, strlen($prefix[0])), $terminator, true);
        }

        // A status phrase and a known scheme: everything after the scheme is redacted.
        if (! $afterStatus && preg_match(self::AUTHORIZATION_PHRASE_PREFIX, $view, $phrase) === 1) {
            $length = self::textOffset($runs, strlen($phrase[0]));
            $rest = preg_replace('/\A\S++[ \t]++\K.++/s', '***', substr($header, $length));

            return substr($value, 0, $length).($rest ?? '***').substr($value, $end);
        }

        // A status word that colour codes part from what follows.
        if (! $afterStatus && preg_match(self::AUTHORIZATION_STATUS_PREFIX, $view, $prefix) === 1) {
            $length = self::textOffset($runs, strlen($prefix[0]));
            $colours = preg_match(self::AUTHORIZATION_COLOUR_PREFIX, substr($header, $length), $run) === 1 ? strlen($run[0]) : 0;

            if (self::isKnownAuthorizationRest(substr($header, $length + $colours))) {
                return substr($value, 0, $length).self::redactAuthorizationValue(substr($value, $length), $terminator, true);
            }
        }

        // Colour codes before the value, passed over when that finds a credential to redact.
        $skip = preg_match(self::AUTHORIZATION_COLOUR_PREFIX, $header, $colours) === 1 ? strlen($colours[0]) : 0;

        if ($skip > 0 && $skip < $end && self::isKnownAuthorizationRest(substr($header, $skip))) {
            $rest = self::redactAuthorizationValue(substr($value, $skip), $terminator, $afterStatus);

            if ($rest !== substr($value, $skip)) {
                return substr($value, 0, $skip).$rest;
            }
        }

        // A label and ':', the label also coloured: the rest is redacted.
        if (preg_match('/\A([\w-]++):[ \t]++(?=\S)/', $view, $label) === 1 && preg_match(self::AUTHORIZATION_LABEL, $label[1]) === 1) {
            return substr($value, 0, self::textOffset($runs, strlen($label[0]))).'***'.substr($value, $end);
        }

        return self::redactAuthorizationValueAsBefore($value, $terminator);
    }

    /**
     * Whether the rest of an Authorization value, after its colour codes, may be read
     * again on its own: it starts with a label word (Bearer abc, token: x) or is a lone
     * token (abc123def456, or the second pass's ***), and holds no escape and no key and
     * separator other than its own label (KEY_CANDIDATE: "Basic refresh_token: x").
     */
    private static function isKnownAuthorizationRest(string $rest): bool
    {
        if (str_contains($rest, "\x1B")) {
            return false;
        }

        $labelled = preg_match('/\A([A-Za-z_-]++)(?=[\s:])/', $rest, $word) === 1 && preg_match(self::AUTHORIZATION_LABEL, $word[1]) === 1;
        $after = $labelled ? substr($rest, strlen($word[1]) + 1) : $rest;

        return ($labelled || preg_match('/\A[\w.~+\/=*-]++[ \t]*+\z/', $rest) === 1) && preg_match(self::KEY_CANDIDATE, $after) === 0;
    }

    /**
     * The previous release's reading of an Authorization header value, kept verbatim
     * past its prose check and status prefix, which redactAuthorizationValue() has
     * already made before it falls back to this for any value it does not recognise.
     *
     * The value ends at $terminator (an unescaped quote) when one is given. Within
     * it: a single-token scheme (Basic, Bearer, token, Negotiate, NTLM, DPoP) keeps
     * the scheme and redacts the one token after it; any other scheme word that is
     * capitalised or contains a digit (Digest, AWS4-HMAC-SHA256) keeps the scheme and
     * redacts the rest; a lone token that is not a plain word is redacted whole.
     */
    private static function redactAuthorizationValueAsBefore(string $value, string $terminator): string
    {
        $end = $terminator === '' ? strlen($value) : self::quotedLength($value, $terminator);
        $header = substr($value, 0, $end);

        // A scheme word with a colour code or reset glued to it ("Token\e[0m abc") is read
        // without them, when that finds a credential to redact; otherwise the header as
        // given is redacted, so a lone coloured word ("\e[1mSecret") stays hidden. Only the
        // scheme word is read so: the credential stays as given, so that the floor's word
        // pieces of it, taken with their escapes, still match what is left of it.
        $credential = self::redactAuthorizationCredential($header);
        $scheme = strcspn($header, " \t");
        $schemeView = str_contains(substr($header, 0, $scheme), "\x1B")
            ? (self::guardView(substr($header, 0, $scheme)) ?? [''])[0].substr($header, $scheme) : $header;
        $fromView = $schemeView === $header ? $schemeView : self::redactAuthorizationCredential($schemeView);

        return ($fromView !== $schemeView ? $fromView : $credential).substr($value, $end);
    }

    /**
     * The credential part of an Authorization header value redacted, as
     * redactAuthorizationValueAsBefore() describes.
     */
    private static function redactAuthorizationCredential(string $header): string
    {
        // A credential stops at a backslash (a JSON-escaped quote), except the backslash of
        // an ST right after its ESC ("Qs\e\\enf..."), which is no escape.
        return preg_replace(
            '/\A(?|((?:basic|bearer|token|negotiate|ntlm|dpop)[ \t]++)(?:[^\s"\'\\\\]++|(?<=\x1B)\\\\)++'
                .'|((?:digest|(?-i:[A-Z][\w-]*+)|[\w-]*?\d[\w-]*+)[ \t]++)(?=\S).*+'
                .'|()(?!(?-i:[A-Z]?[a-z]++)(?![^\s"\'\\\\]))(?:[^\s"\'\\\\]++|(?<=\x1B)\\\\)++)/is',
            '$1***',
            $header
        ) ?? '***'; // Fail closed: drop the whole header value.
    }

    /**
     * The length of a quoted string's content, up to its unescaped closing $quote.
     */
    private static function quotedLength(string $value, string $quote): int
    {
        return preg_match('/\A(?:[^'.$quote.'\\\\]++|\\\\.)*+/s', $value, $match) === 1 ? strlen($match[0]) : strlen($value);
    }

    /**
     * Redact the value of every name=value pair in a Cookie or Set-Cookie header.
     */
    private static function redactCookieValues(string $header): string
    {
        return preg_replace('/(?<![^;\s])([^=;\s]++=)[^;\r\n]*+/', '$1***', $header) ?? '***';
    }

    /**
     * A bare "Basic <token>" is a credential only when the token is strict base64
     * of printable text containing ':' (user:password), so that prose such as
     * "Basic Laravel123 setup" is left alone.
     */
    private static function redactBasicCredentials(string $whole, string $scheme, string $token): string
    {
        $decoded = base64_decode($token, true);

        if ($decoded !== false && str_contains($decoded, ':') && ctype_print($decoded)) {
            return $scheme.' ***';
        }

        return $whole;
    }

    /**
     * Redact the userinfo of a connection string in one whitespace-delimited word.
     *
     * Applies when the userinfo has a ':' (user:password) whose text is not a port,
     * i.e. not digits followed by '/' (https://host:8080/a?e=x@y). Digits followed by
     * '?' or '#' still have an '@' later in the word here, so they may be a password
     * (postgres://app:1234#Secret@db) and are redacted: redaction wins the tie. The
     * password then runs to the last '@' in the word, because it may contain '/'
     * and '@'. With other '@'s later in the word, such as one in a query string,
     * this over-redacts the host; it never leaves part of the password behind.
     */
    private static function redactUrlPassword(string $word): string
    {
        $at = strrpos($word, '@');

        if ($at === false) {
            return $word;
        }

        $userinfo = preg_replace(
            '~(?<!\w)(\w++://)[^/:@]*+:(?!\d++/).*+~s',
            '$1***:***@',
            substr($word, 0, $at + 1)
        ) ?? '***'; // Fail closed: drop the whole credential-bearing part.

        return $userinfo.substr($word, $at + 1);
    }
}
