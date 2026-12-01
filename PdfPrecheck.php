<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

use Smalot\PdfParser\RawData\FilterHelper;

/**
 * What a PDF would unpack to, read from its bytes before the parser sees it
 * (Knowledge Repo 3.14.0). The parser unpacks every stream at once and keeps
 * them all, and builds every font's ToUnicode table as it goes: a file of a
 * few hundred kilobytes can ask for gigabytes either way, and running out of
 * memory is a fatal no catch can hold. So each stream is unpacked here first,
 * a piece at a time and thrown away as it goes, only to be measured:
 *
 *  - FlateDecode is inflated (whatever the dictionary claims about the
 *    picture inside), ASCIIHex and ASCII85 decoded before it, RunLength
 *    measured without being built; each stream counts as far as the parser
 *    would take it (PdfReader's per-stream limit), and all together must
 *    stay under a budget.
 *  - LZW is counted by its packed size: the parser's decoder slows with the
 *    square of it, so only a little is allowed.
 *  - A ToUnicode map (any stream holding bfchar or bfrange) is read for how
 *    many codes it names: a range wider than a two-byte font has codes, or
 *    more codes in all than any document's fonts hold, is a hostile file.
 *
 * Pure: bytes in, a reason out (or null when the parser may have it).
 */
final class PdfPrecheck
{
    /** All streams together, unpacked. */
    public const MAX_UNPACKED = 192 * 1024 * 1024;

    /** One stream unpacked: PdfReader's limit for the parser, past which it stops. */
    public const MAX_STREAM = 64 * 1024 * 1024;

    /** LZW streams together, packed (the parser's decoder is quadratic). */
    public const MAX_LZW = 64 * 1024;

    /** Codes a ToUnicode range may span (a two-byte font has 65,536). */
    public const MAX_CMAP_RANGE = 65_536;

    /** Codes all ToUnicode maps together may name. */
    public const MAX_CMAP_CODES = 1_000_000;

    /**
     * What all ToUnicode maps together would build, in UTF-16 units: each
     * code counts what it maps to, plus one (a code mapped to a 2,000-letter
     * string costs 2,000 times one mapped to a letter). ~100 MB in the parser.
     */
    public const MAX_CMAP_UNITS = 4_000_000;

    /**
     * Tokens outside streams (numbers, names, references…): the parser makes
     * an object of each (~350 bytes), so an array of a million zeros in 2 MB
     * is gigabytes. The busiest real PDF here (1.4 MB) has about 100,000.
     */
    public const MAX_TOKENS = 600_000;

    /** Streams in one file; more than MAX_PDF_OBJECTS could hold is not a PDF anyone wrote. */
    public const MAX_STREAMS = 200_000;

    /**
     * An inflated stream is held up to this, to read as a map or hand to the
     * next filter; a map larger is not a ToUnicode map anyone wrote.
     */
    private const MAX_HELD = 8 * 1024 * 1024;

    /** Packed bytes fed to the inflater at a time (at most ~1,000 times this comes out). */
    private const CHUNK = 4096;

    private const NOTHING = ['unpacked' => 0, 'lzw' => 0, 'cmap_codes' => 0, 'cmap_units' => 0, 'streams' => 0, 'tokens' => 0];

    /** What the last check found, for tests and logs. @var array<string, int> */
    public static array $last = self::NOTHING;

    /** A token outside a stream, as the parser would make an object of it (a string counts its words: more, never fewer). */
    private const TOKEN = '~[^\s<>\[\]()/{}%]+|/[^\s<>\[\]()/{}%]*~';

    /**
     * Null when the parser may have it; otherwise what is wrong (for the log:
     * the author is told it is too large). Streams are found as the parser
     * finds them: "stream", up to three spaces, an end of line; the data runs
     * to the first "endstream" (and white space) at or after its direct
     * /Length; the dictionary is the one that closes just before, read at its
     * own top level.
     */
    public static function problem(string $bytes): ?string
    {
        self::$last = self::NOTHING;
        $len        = strlen($bytes);
        $at         = 0;
        $outside    = 0;     //where the bytes outside streams start again

        while (($p = strpos($bytes, 'stream', $at)) !== false) {
            $at = $p + 6;
            //"endstream", or a word that only ends in it
            if ($p > 0 && ctype_alpha($bytes[$p - 1])) {
                continue;
            }
            if (preg_match('~\G *\r?\n~', substr($bytes, $at, 4), $eol) !== 1) {
                continue;
            }
            if (++self::$last['streams'] > self::MAX_STREAMS) {
                return 'more than ' . self::MAX_STREAMS . ' streams';
            }
            $start = $at + strlen($eol[0]);
            $dict  = self::dictionary($bytes, $p);
            $from  = $start + max(0, (int) ($dict['Length'] ?? 0));
            $end   = $from <= $len && preg_match('~endstream[\x09\x0a\x0c\x0d\x20]~i', $bytes, $m, PREG_OFFSET_CAPTURE, $from) === 1 ? $m[0][1] : $len;

            //what lies between the last stream and this one is objects
            $problem = self::tokens(substr($bytes, $outside, $p - $outside))
                ?? self::stream($dict, substr($bytes, $start, $end - $start));
            if ($problem !== null) {
                return $problem;
            }
            $at      = $end;
            $outside = $end;
        }

        return self::tokens(substr($bytes, $outside));
    }

    /** Tokens outside streams counted (no list of them is built): null, or what is wrong. */
    private static function tokens(string $region): ?string
    {
        self::$last['tokens'] += (int) preg_match_all(self::TOKEN, $region);

        return self::$last['tokens'] > self::MAX_TOKENS ? 'more than ' . self::MAX_TOKENS . ' tokens outside its streams' : null;
    }

    /**
     * The dictionary that closes just before a stream, at its own top level:
     * ['Filter' => the value as written, 'Length' => a direct number]. Its
     * "<<" is found by counting brackets back from its ">>" (up to 1 MB).
     *
     * @return array{Filter?: string, Length?: int}
     */
    private static function dictionary(string $bytes, int $p): array
    {
        $close = strrpos(substr($bytes, max(0, $p - 64), min(64, $p)), '>>');
        if ($close === false) {
            return [];
        }
        $close += max(0, $p - 64);
        $depth  = 0;
        $floor  = max(0, $close - 1024 * 1024);
        for ($i = $close; $i >= $floor; $i--) {
            $two = substr($bytes, $i, 2);
            if ($two === '>>') {
                $depth++;
                $i--;
            } elseif ($two === '<<') {
                if (--$depth === 0) {
                    return self::top_level(substr($bytes, $i + 2, $close - $i - 2));
                }
                $i--;
            }
        }

        return [];
    }

    /** A dictionary's own /Filter and /Length, nested dictionaries, arrays and strings stepped over. */
    private static function top_level(string $d): array
    {
        $out   = [];
        $len   = strlen($d);
        $depth = 0;
        $key   = null;
        for ($i = 0; $i < $len;) {
            $c = $d[$i];
            if ($c === '(') {
                //a string, its escapes and nested brackets
                $level = 0;
                for (; $i < $len; $i++) {
                    if ($d[$i] === '\\') {
                        $i++;
                    } elseif ($d[$i] === '(') {
                        $level++;
                    } elseif ($d[$i] === ')' && --$level === 0) {
                        $i++;
                        break;
                    }
                }
                $key = null;
                continue;
            }
            if (substr($d, $i, 2) === '<<' || $c === '[') {
                if ($depth === 0 && $key === 'Filter' && $c === '[' && !isset($out['Filter'])) {
                    $endb          = strpos($d, ']', $i);
                    $out['Filter'] = substr($d, $i, ($endb === false ? $len : $endb + 1) - $i);
                }
                if ($depth === 0) {
                    $key = null;
                }
                $depth++;
                $i += $c === '[' ? 1 : 2;
                continue;
            }
            if (substr($d, $i, 2) === '>>' || $c === ']') {
                $depth--;
                $i += $c === ']' ? 1 : 2;
                continue;
            }
            if ($c === '<') {
                $endh = strpos($d, '>', $i);
                $i    = $endh === false ? $len : $endh + 1;
                $key  = null;
                continue;
            }
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            $j    = $i + 1 + strcspn($d, " \t\r\n\f\0/[]()<>", $i + 1);
            $word = substr($d, $i, $j - $i);
            $i    = $j;
            if ($depth !== 0) {
                continue;
            }
            if ($key !== null) {
                if ($key === 'Filter' && !isset($out['Filter'])) {
                    //a name, or a reference ("5 0 R")
                    $out['Filter'] = $word[0] === '/' ? $word : (preg_match('~\G\s*\d+\s+R~', $d, $r, 0, $i) === 1 ? 'ref' : $word);
                } elseif ($key === 'Length' && !isset($out['Length']) && ctype_digit($word)
                    && preg_match('~\G\s*\d+\s+R~', $d, $r, 0, $i) !== 1) {
                    $out['Length'] = (int) $word;
                }
                //the value read (a name value is not the next key)
                $key = null;
                continue;
            }
            if ($word[0] === '/') {
                $key = substr($word, 1);
            }
        }

        return $out;
    }

    /** One stream measured and added to the totals: null, or what is wrong. */
    private static function stream(array $dict, string $data): ?string
    {
        //its filters, in order; one given by reference is not known, and its
        //data is tried as Flate (the parser resolves it)
        $filters = [];
        if (isset($dict['Filter'])) {
            $filters = preg_match_all('~/([A-Za-z0-9]+)~', $dict['Filter'], $names) > 0 ? $names[1] : ['FlateDecode'];
        }

        $size = strlen($data);
        foreach ($filters as $k => $filter) {
            $more = $k < count($filters) - 1;
            switch ($filter) {
                case 'ASCIIHexDecode':
                case 'AHx':
                case 'ASCII85Decode':
                case 'A85':
                    try {
                        $data = (new FilterHelper())->decodeFilter(in_array($filter, ['ASCIIHexDecode', 'AHx'], true) ? 'ASCIIHexDecode' : 'ASCII85Decode', $data);
                    } catch (\Throwable) {
                        $data = '';
                    }
                    $size = strlen($data);
                    break;
                case 'FlateDecode':
                case 'Fl':
                    [$size, $held, $map] = self::inflate($data);
                    if ($held === null) {
                        //too large to hold: another filter after it may unpack it
                        //as far again, and a map in it is no map anyone wrote
                        if ($map) {
                            return 'a ToUnicode map larger than ' . self::MAX_HELD . ' bytes';
                        }
                        $size = $more ? self::MAX_STREAM : $size;
                        $data = '';
                    } else {
                        $data = $held;
                    }
                    break;
                case 'RunLengthDecode':
                case 'RL':
                    $size = self::run_length($data);
                    $data = '';
                    break;
                case 'LZWDecode':
                case 'LZW':
                    self::$last['lzw'] += strlen($data);
                    if (self::$last['lzw'] > self::MAX_LZW) {
                        return 'more than ' . self::MAX_LZW . ' bytes of LZW';
                    }
                    //at most ~2,700 times its size, and the parser stops at its limit
                    $size = strlen($data) * 2730;
                    $data = '';
                    break;
                default:
                    //a picture's own coding (DCT, JPX, CCITT, JBIG2): kept packed
                    break 2;
            }
            $size = min($size, self::MAX_STREAM);
            if ($data === '') {
                break;
            }
        }

        self::$last['unpacked'] += $size;
        if (self::$last['unpacked'] > self::MAX_UNPACKED) {
            return 'it unpacks to more than ' . self::MAX_UNPACKED . ' bytes';
        }

        //a ToUnicode map, as it stands or as it unpacked
        return str_contains($data, 'beginbf') ? self::cmap($data) : null;
    }

    /**
     * Flate data inflated a piece at a time, up to the per-stream limit:
     * [bytes it unpacks to, what came out (null when it was too large to
     * hold), does a ToUnicode map's keyword appear in it]. Data that is not
     * zlib is tried as raw deflate, as the parser does when zlib fails; the
     * larger answer counts.
     *
     * @return array{int, ?string, bool}
     */
    private static function inflate(string $data): array
    {
        $best = [0, '', false];
        foreach ([ZLIB_ENCODING_DEFLATE, ZLIB_ENCODING_RAW] as $encoding) {
            $ctx = @inflate_init($encoding);
            if ($ctx === false) {
                continue;
            }
            $out    = 0;
            $held   = '';
            $tail   = '';
            $map    = false;
            $broken = false;
            $len    = strlen($data);
            for ($i = 0; $i < $len && $out < self::MAX_STREAM; $i += self::CHUNK) {
                $piece = @inflate_add($ctx, substr($data, $i, self::CHUNK), ZLIB_SYNC_FLUSH);
                if ($piece === false) {
                    $broken = true;
                    break;
                }
                $out += strlen($piece);
                //a map's keyword anywhere in it, across two pieces too
                $map  = $map || str_contains($tail . $piece, 'beginbf');
                $tail = substr($piece, -16);
                if ($held !== null) {
                    if (strlen($held) + strlen($piece) <= self::MAX_HELD) {
                        $held .= $piece;
                    } else {
                        $held = null;
                    }
                }
                if (@inflate_get_status($ctx) === ZLIB_STREAM_END) {
                    break;
                }
            }
            if ($out > $best[0] || ($out === $best[0] && !$best[2])) {
                $best = [$out, $held, $map];
            }
            if (!$broken && $out > 0) {
                break;
            }
        }

        return $best;
    }

    /** How long RunLength data runs out to, without building it. */
    private static function run_length(string $data): int
    {
        $out = 0;
        $len = strlen($data);
        for ($i = 0; $i < $len && $out <= self::MAX_STREAM;) {
            $byte = ord($data[$i]);
            if ($byte === 128) {
                break;
            }
            if ($byte < 128) {
                $out += $byte + 1;
                $i   += $byte + 2;
            } else {
                $out += 257 - $byte;
                $i   += 2;
            }
        }

        return $out;
    }

    /**
     * The parser's own patterns for a map's entries (Font::loadTranslateTable),
     * so that what is counted here is what it would build.
     */
    private const CMAP_ENTRIES = [
        'bfrange' => '/<(?P<from>[0-9A-F]+)> *<(?P<to>[0-9A-F]+)> *(?P<dest><[0-9A-F]+>|\[[\r\n<>0-9A-F ]+\])[ \r\n]+/is',
        'bfchar'  => '/<(?P<from>[0-9A-F]+)> *<(?P<to>[0-9A-F]+)>[ \r\n]+/is',
    ];

    /** A ToUnicode map's codes counted: null, or what is wrong. */
    private static function cmap(string $map): ?string
    {
        foreach (self::CMAP_ENTRIES as $kind => $pattern) {
            $at = 0;
            while (($open = strpos($map, 'begin' . $kind, $at)) !== false) {
                $open   += strlen('begin' . $kind);
                $close   = strpos($map, 'end' . $kind, $open);
                $close   = $close === false ? strlen($map) : $close;
                $section = substr($map, $open, $close - $open);
                $at      = $close + 1;

                //one entry at a time: no list of a million matches is held
                for ($from = 0; preg_match($pattern, $section, $pair, PREG_OFFSET_CAPTURE, $from) === 1;) {
                    $from = $pair[0][1] + strlen($pair[0][0]);
                    $span = $kind === 'bfrange' ? hexdec($pair['to'][0]) - hexdec($pair['from'][0]) + 1 : 1;
                    if ($span > self::MAX_CMAP_RANGE) {
                        return 'a ToUnicode range of ' . (int) min($span, PHP_INT_MAX) . ' codes';
                    }
                    $span = max(0, (int) $span);
                    self::$last['cmap_codes'] += $span;
                    if (self::$last['cmap_codes'] > self::MAX_CMAP_CODES) {
                        return 'ToUnicode maps naming more than ' . self::MAX_CMAP_CODES . ' codes';
                    }
                    //what each code maps to: a string (each code the same length), or one string each
                    $dest = $kind === 'bfrange' ? $pair['dest'][0] : '<' . $pair['to'][0] . '>';
                    $units = str_starts_with($dest, '[')
                        ? strlen((string) preg_replace('~[^0-9A-Fa-f<]~', '', $dest)) / 4 + $span
                        : $span * (intdiv(strlen($dest) - 2 + 3, 4) + 1);
                    self::$last['cmap_units'] += (int) $units;
                    if (self::$last['cmap_units'] > self::MAX_CMAP_UNITS) {
                        return 'ToUnicode maps building more than ' . self::MAX_CMAP_UNITS . ' characters';
                    }
                }
            }
        }

        return null;
    }
}
