<?php

declare(strict_types=1);

namespace ShieldCI\AnalyzersCore\Support;

/**
 * Random access to a file's lines with an index of bounded size.
 *
 * open() streams the file once, recording the byte offset where every stride-th line starts.
 * The stride begins at FIRST_STRIDE lines; when the index reaches MAX_CHECKPOINTS offsets it
 * drops every other one and the stride doubles, so it only grows for a file of more than
 * MAX_CHECKPOINTS * FIRST_STRIDE lines. Asking for a line then streams only the block of
 * stride lines it falls in, in READ_CHUNK pieces, and keeps two short strings per line - never
 * the line itself:
 *
 * - head(): the first HEAD_BYTES raw bytes, enough to render the line.
 * - probe(): enough of the trimmed line to test it for a signature or a closing brace.
 *
 * So the index costs at most MAX_CHECKPOINTS * CHECKPOINT_BYTES however many lines the file
 * has, a cached block costs at most stride * (HEAD_BYTES + PROBE_BYTES) bytes of text, and a
 * single read costs one READ_CHUNK - however long the lines are. A caller asking for many
 * lines of one file reads it once plus the blocks it touches, never once per line.
 *
 * Lines end where PHP's lexer ends them, at "\r\n", a lone "\r" or "\n", so an AST line number
 * names the same line here (#258). They are split as LineEnds::split() splits the contents: a
 * file ending in a line end has a final empty line, an empty file is one empty line, a CRLF
 * line keeps its "\r" and a lone "\r" belongs to no line. An LF or CRLF file is numbered as
 * `explode("\n", $contents)` numbers it, as CodeSnippet has always numbered it.
 *
 * Both the index and the block reads stream the file in READ_CHUNK pieces, so a "\r" ending a
 * piece may be the first half of a "\r\n" in the next one. It is held back and read with the
 * next piece, so the pair ends one line, not two; a "\r" ending the file, or a block, is a
 * line end of its own.
 *
 * @internal Used by CodeSnippet and AbstractAnalyzer; not part of the public API.
 */
final class LineIndexedFile
{
    /**
     * Raw bytes of each line kept for display. CodeSnippet shows 250 and looks up to three
     * bytes past the cut to avoid splitting a UTF-8 character.
     */
    public const HEAD_BYTES = 256;

    /**
     * Bytes of the whitespace-collapsed, left-trimmed line kept for the signature search. Its
     * patterns are anchored at the start and the longest needs under 30 bytes to match.
     */
    private const PROBE_BYTES = 64;

    /**
     * Lines per index block until the index is full. Small enough that a snippet reads a few
     * short blocks; the index of a million-line file is ~31k offsets.
     */
    private const FIRST_STRIDE = 32;

    /**
     * Most offsets the index holds: 512 KB. Reached only past ~2M lines at FIRST_STRIDE; each
     * time it fills, half are dropped and the stride doubles.
     */
    private const MAX_CHECKPOINTS = 65536;

    /** Bytes per offset in the index, as pack('P'): unsigned 64-bit, little-endian. */
    private const CHECKPOINT_BYTES = 8;

    /**
     * How many decoded blocks to keep. A snippet spans at most a handful of blocks (a 15-line
     * signature search plus the context window), so this covers one snippet and its neighbours.
     */
    private const CACHED_BLOCKS = 4;

    /** Bytes per read, both while indexing and while reading a block. */
    private const READ_CHUNK = 8192;

    /** What trim() strips. */
    private const TRIM_CHARS = " \t\n\r\0\x0B";

    /** What PCRE's \s matches without the u modifier. */
    private const PCRE_SPACE_RUN = '/[\t\n\x0B\f\r ]+/';

    /**
     * @var array<int, list<array{string, string}>> Decoded blocks of [head, probe] by block
     *                                                number, least recently used first.
     */
    private array $blocks = [];

    /**
     * @param resource|null $handle Unbuffered, positioned anywhere; null once unusable
     * @param string $checkpoints pack('P*') of the byte offset of line (n * $stride) + 1
     * @param int $stride Lines per block: FIRST_STRIDE times a power of two
     * @param array{size: int, mtime: int, ino: int} $fingerprint What the file looked like when indexed
     */
    private function __construct(
        private readonly string $path,
        private $handle,
        private readonly int $size,
        private readonly int $lineCount,
        private readonly string $checkpoints,
        private readonly int $stride,
        private readonly array $fingerprint,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * A clone opens the path again, so closing either leaves the other readable. A clone of a
     * closed file, or of a path that no longer opens to a file with the indexed size, mtime and
     * inode (deleted, replaced by rename, rewritten), cannot be read: this index's offsets would
     * show another file's text.
     *
     * Nor can a clone of a path that is no longer a regular file, such as a FIFO whose
     * blocking open would wait for a writer forever (#178). A quiet is_file() check on a
     * fresh stat, as in open(), answers for a missing path or one outside open_basedir; for
     * a plain path the reopen itself never blocks and keeps only a regular file (see
     * openHandle()), so one that becomes a FIFO between that check and the open gives a
     * closed clone too.
     */
    public function __clone()
    {
        $path = $this->path;
        clearstatcache(true, $path);
        $handle = is_resource($this->handle) && QuietProbe::run(static fn (): bool => is_file($path))
            ? self::openHandle($path)
            : null;

        if ($handle !== null && self::describe(@fstat($handle)) !== $this->fingerprint) {
            fclose($handle);
            $handle = null;
        }

        $this->handle = $handle;
    }

    /**
     * Index a file. Returns null if the path is missing, not a regular file, or unreadable.
     *
     * The guard runs quietly (QuietProbe::run()), so a path outside open_basedir is
     * unreadable too, rather than a warning a host handler may throw for (#121).
     *
     * The guard stats the path afresh, not from PHP's stat cache, so a path another process
     * replaced by a FIFO since this one last stat()ed it is refused there. A plain path
     * that becomes a FIFO between the guard and the open is refused by the open itself,
     * which never blocks and keeps only a regular file (see openHandle()), so open() never
     * waits on a FIFO (#178).
     *
     * A path with a NUL byte names no file and is unreadable too, refused before the stat
     * cache is cleared for it: clearstatcache() throws a ValueError for such a path (#259).
     *
     * @param int $maxCheckpoints Index size limit, at least 2; lowered only by tests, to compact
     *                            a small file
     */
    public static function open(string $path, int $maxCheckpoints = self::MAX_CHECKPOINTS): ?self
    {
        if (str_contains($path, "\0")) {
            return null;
        }

        clearstatcache(true, $path);

        if (! QuietProbe::run(static fn (): bool => is_file($path) && is_readable($path))) {
            return null;
        }

        $handle = self::openHandle($path);

        // The path changed after the guard passed: deleted, or swapped for a link out of
        // open_basedir (#121).
        if ($handle === null) {
            return null;
        }

        $maxBytes = max(2, $maxCheckpoints) * self::CHECKPOINT_BYTES;
        $fingerprint = self::fingerprint($path);
        $checkpoints = pack('P', 0);
        $stride = self::FIRST_STRIDE;
        $newlines = 0;
        $offset = 0;
        $heldBack = '';

        do {
            $read = feof($handle) ? false : fread($handle, self::READ_CHUNK);
            $atEnd = $read === false || $read === '';
            $chunk = $heldBack.($atEnd ? '' : $read);

            // A "\r" ending the piece may pair with a "\n" opening the next: decide it there.
            $heldBack = ! $atEnd && str_ends_with($chunk, "\r") ? "\r" : '';
            $chunk = substr($chunk, 0, strlen($chunk) - strlen($heldBack));
            $length = strlen($chunk);

            for ($position = strcspn($chunk, "\r\n"); $position < $length; $position += 1 + strcspn($chunk, "\r\n", $position + 1)) {
                // A "\r\n" ends its line at the "\n".
                if ($chunk[$position] === "\r" && ($chunk[$position + 1] ?? '') === "\n") {
                    $position++;
                }

                $newlines++;

                if ($newlines % $stride === 0) {
                    $checkpoints .= pack('P', $offset + $position + 1);

                    if (strlen($checkpoints) >= $maxBytes) {
                        // Offset n covers line n * stride + 1, so the even ones are exactly the
                        // lines a stride twice as long starts its blocks at.
                        $checkpoints = self::everyOther($checkpoints);
                        $stride *= 2;
                    }
                }
            }

            $offset += $length;
        } while (! $atEnd);

        return new self($path, $handle, $offset, $newlines + 1, $checkpoints, $stride, $fingerprint);
    }

    /**
     * The number of lines, counted as `count(LineEnds::split($contents))`.
     */
    public function lineCount(): int
    {
        return $this->lineCount;
    }

    /**
     * The first HEAD_BYTES raw bytes of 1-indexed line $number, without its "\n" or lone "\r"
     * (a CRLF line keeps its "\r"), or null if there is no such line.
     *
     * @throws \LogicException If the file has been closed
     */
    public function head(int $number): ?string
    {
        return $this->entry($number)[0] ?? null;
    }

    /**
     * A short stand-in for `trim($line)` that start-anchored patterns can be tested against,
     * or null if there is no such line.
     *
     * When the trimmed line is at most two bytes it is exactly `trim($line)`, so comparisons
     * with '}' and '};' are exact. Otherwise it is the left-trimmed line with each run of PCRE
     * whitespace collapsed to one space, cut to PROBE_BYTES: a pattern anchored with ^ and
     * built from literals, \s+ and \w+ matches it exactly when it matches `trim($line)`, and it
     * is never equal to '}' or '};'.
     *
     * @throws \LogicException If the file has been closed
     */
    public function probe(int $number): ?string
    {
        return $this->entry($number)[1] ?? null;
    }

    /**
     * Whether the file on disk still has the size, mtime and inode it had when indexed.
     *
     * A rewrite that keeps all three (same size, within the same second, in place) is not
     * detected; anything else is, and the caller should index the file again.
     */
    public function isCurrent(): bool
    {
        return self::fingerprint($this->path) === $this->fingerprint;
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        $this->blocks = [];
    }

    /**
     * @return array{string, string}|null
     */
    private function entry(int $number): ?array
    {
        if ($number < 1 || $number > $this->lineCount) {
            return null;
        }

        $block = intdiv($number - 1, $this->stride);

        return $this->block($block)[($number - 1) % $this->stride] ?? null;
    }

    /**
     * @return list<array{string, string}>
     */
    private function block(int $block): array
    {
        if (isset($this->blocks[$block])) {
            // Move it to the most recently used end.
            $entries = $this->blocks[$block];
            unset($this->blocks[$block]);

            return $this->blocks[$block] = $entries;
        }

        $entries = $this->readBlock($block);

        if (count($this->blocks) >= self::CACHED_BLOCKS) {
            unset($this->blocks[array_key_first($this->blocks)]);
        }

        return $this->blocks[$block] = $entries;
    }

    /**
     * Stream one block, keeping [head, probe] per line.
     *
     * @return list<array{string, string}>
     */
    private function readBlock(int $block): array
    {
        // entry() asks only for blocks that hold a line, and every such block has an offset.
        $start = $this->checkpoint($block) ?? $this->size;
        $next = $this->checkpoint($block + 1);
        $isLastBlock = $next === null;
        $remaining = ($next ?? $this->size) - $start;

        if (! is_resource($this->handle) || fseek($this->handle, $start) !== 0) {
            throw new \LogicException("Cannot read {$this->path}: it has been closed");
        }

        $entries = [];
        $line = self::newLine();
        $heldBack = '';

        while ($remaining > 0) {
            $chunk = fread($this->handle, min($remaining, self::READ_CHUNK));

            // The file shrank since it was indexed; keep what is there.
            if ($chunk === false || $chunk === '') {
                break;
            }

            $remaining -= strlen($chunk);
            $chunk = $heldBack.$chunk;

            // As in open(): a "\r" ending the piece is split with the next one, unless the
            // block ends there, where open() saw it end a line.
            $heldBack = $remaining > 0 && str_ends_with($chunk, "\r") ? "\r" : '';
            $segments = LineEnds::split(substr($chunk, 0, strlen($chunk) - strlen($heldBack)));
            $lastSegment = array_pop($segments);

            foreach ($segments as $segment) {
                $entries[] = self::finishLine(self::feedLine($line, $segment));
                $line = self::newLine();
            }

            $line = self::feedLine($line, $lastSegment);
        }

        // Every block but the last ends with the line end before the next checkpoint, so what
        // is open now is the start of the next block. The last block's open line is its last line.
        if ($isLastBlock) {
            $entries[] = self::finishLine($line);
        }

        return $entries;
    }

    /**
     * The byte offset where block $block starts, or null past the last block.
     */
    private function checkpoint(int $block): ?int
    {
        if (($block + 1) * self::CHECKPOINT_BYTES > strlen($this->checkpoints)) {
            return null;
        }

        /** @var array{1: int} $offset */
        $offset = unpack('P', $this->checkpoints, $block * self::CHECKPOINT_BYTES);

        return $offset[1];
    }

    /**
     * Open a regular file for reading, or null if the path cannot be opened or what it opens
     * is not a regular file.
     *
     * Quietly (QuietProbe::run()): '@' alone leaves a handler that throws on every warning
     * free to throw for a path that now leads outside open_basedir (#121).
     *
     * The callers' is_file() guards cannot see what the open itself finds: a plain path may
     * be a FIFO by then, and a blocking open of a FIFO waits for a writer forever (#178). So a
     * plain path (RegularFile::isPlainPath()) opens without blocking ('n', O_NONBLOCK: a
     * FIFO opens at once), with no second try, and the handle is kept only if fstat() says
     * it is a regular file - whichever wrapper opened it, PHP's own or a user-space one
     * registered for "file" in its place. O_NONBLOCK changes nothing for reads of a regular
     * file. php_stream_parse_fopen_modes() (main/streams/plain_wrapper.c) honours 'n' only
     * `#if defined(O_NONBLOCK)` and otherwise ignores it, so where there is no O_NONBLOCK
     * (Windows) the mode still opens, as 'rb'.
     *
     * Any other wrapper (user-space, phar://) opens with 'rb' and no file-type check: strict
     * wrappers reject modes they do not know (vfsStream refuses "rbn"), and a wrapper's
     * stream_stat() need not report file-type bits. Such a wrapper opens its own backing
     * file with its own mode.
     *
     * @return resource|null
     */
    private static function openHandle(string $path)
    {
        $plain = RegularFile::isPlainPath($path);
        $handle = QuietProbe::run(static fn () => fopen($path, $plain ? 'rbn' : 'rb'));

        if ($handle === false) {
            return null;
        }

        $stat = $plain ? QuietProbe::run(static fn (): array|false => fstat($handle)) : null;

        if ($stat === false || ($stat !== null && ($stat['mode'] & 0170000) !== 0100000)) {
            fclose($handle);

            return null;
        }

        // Unbuffered, so each fread() asks the file for exactly what is wanted. Streams that
        // refuse (some user-space wrappers) stay buffered, which costs bytes but not correctness.
        QuietProbe::run(static fn (): int => stream_set_read_buffer($handle, 0));

        return $handle;
    }

    /**
     * Keep the 1st, 3rd, 5th, ... offset of a packed index.
     */
    private static function everyOther(string $checkpoints): string
    {
        $kept = '';

        for ($at = 0, $length = strlen($checkpoints); $at < $length; $at += 2 * self::CHECKPOINT_BYTES) {
            $kept .= substr($checkpoints, $at, self::CHECKPOINT_BYTES);
        }

        return $kept;
    }

    /**
     * @return array{head: string, started: bool, prefix: string, length: int, last: int, collapsed: string}
     */
    private static function newLine(): array
    {
        return ['head' => '', 'started' => false, 'prefix' => '', 'length' => 0, 'last' => -1, 'collapsed' => ''];
    }

    /**
     * Add the next piece of a line to its running state.
     *
     * "prefix", "length" and "last" describe the left-trimmed line: its first two bytes, its
     * length so far, and the index of its last byte trim() would keep.
     *
     * @param array{head: string, started: bool, prefix: string, length: int, last: int, collapsed: string} $line
     * @return array{head: string, started: bool, prefix: string, length: int, last: int, collapsed: string}
     */
    private static function feedLine(array $line, string $segment): array
    {
        if (strlen($line['head']) < self::HEAD_BYTES) {
            $line['head'] .= substr($segment, 0, self::HEAD_BYTES - strlen($line['head']));
        }

        if (! $line['started']) {
            $segment = substr($segment, strspn($segment, self::TRIM_CHARS));

            if ($segment === '') {
                return $line;
            }

            $line['started'] = true;
        }

        if (strlen($line['prefix']) < 2) {
            $line['prefix'] .= substr($segment, 0, 2 - strlen($line['prefix']));
        }

        $kept = rtrim($segment, self::TRIM_CHARS);

        if ($kept !== '') {
            $line['last'] = $line['length'] + strlen($kept) - 1;
        }

        $line['length'] += strlen($segment);

        if (strlen($line['collapsed']) < self::PROBE_BYTES) {
            $collapsed = (string) preg_replace(self::PCRE_SPACE_RUN, ' ', $segment);

            if (str_ends_with($line['collapsed'], ' ') && str_starts_with($collapsed, ' ')) {
                $collapsed = substr($collapsed, 1);
            }

            $line['collapsed'] .= substr($collapsed, 0, self::PROBE_BYTES - strlen($line['collapsed']));
        }

        return $line;
    }

    /**
     * @param array{head: string, started: bool, prefix: string, length: int, last: int, collapsed: string} $line
     * @return array{string, string} [head, probe]
     */
    private static function finishLine(array $line): array
    {
        $probe = $line['last'] < 2 ? substr($line['prefix'], 0, $line['last'] + 1) : $line['collapsed'];

        return [$line['head'], $probe];
    }

    /**
     * The path's size, mtime and inode, stat()ed quietly as openHandle() opens: a path that
     * now leads outside open_basedir answers "no file", like one that is gone (#121).
     *
     * @return array{size: int, mtime: int, ino: int}
     */
    private static function fingerprint(string $path): array
    {
        clearstatcache(true, $path);

        return self::describe(QuietProbe::run(static fn (): array|false => stat($path)));
    }

    /**
     * @param array{size: int, mtime: int, ino: int}|false $stat From stat() or fstat()
     * @return array{size: int, mtime: int, ino: int}
     */
    private static function describe(array|false $stat): array
    {
        if ($stat === false) {
            return ['size' => -1, 'mtime' => -1, 'ino' => -1];
        }

        return ['size' => $stat['size'], 'mtime' => $stat['mtime'], 'ino' => $stat['ino']];
    }
}
