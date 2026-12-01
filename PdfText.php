<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Element\ElementMissing;
use Smalot\PdfParser\Font;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\PDFObject;

/**
 * Where a PDF page draws its text and pictures (Knowledge Repo 3.14.0): a
 * content-stream interpreter of its own, because the parser's positions
 * (Page::getDataTm()) cannot be trusted — a string never moves x along, a
 * page-wide "cm" is ignored (Google Docs, Chrome and Pages write one), the
 * "'" operator has no font and text in form objects is never read.
 *
 * It follows the PDF's own model (ISO 32000-1, 9.4):
 *
 *  - The graphics state (q/Q) carries the matrix (cm) and the text state
 *    (Tf, Tc, Tw, Tz, TL, Ts); BT starts a text object, Tm/Td/TD/T* move
 *    the line, and Tj/TJ/'/" show strings.
 *  - Every shown string is one piece: its text in Unicode (through the font's
 *    ToUnicode map or encoding, a code at a time), where it starts on the
 *    baseline, how far it advances (the font's own glyph widths, plus Tc and
 *    Tw, scaled by Tz) and its size, all in page space with y up. A TJ
 *    adjustment wider than a tenth of an em starts a new piece, so a gap
 *    the writer made with one is seen as a gap.
 *  - Forms (Do on a Form XObject) are read where they are drawn, through
 *    their own matrix and resources, text and pictures alike.
 *  - Text set at an angle (rotated) is skipped: a line of letters each on a
 *    line of its own is worse than nothing. The page's /Rotate is applied
 *    first, so a page turned on its side reads upright.
 *  - Bold and italic come from the font's name, or failing that from its
 *    descriptor (FontWeight, the ForceBold and Italic flags, ItalicAngle).
 *  - Links are the page's /Link annotations with a URI (http, https, mailto).
 *  - A document has a budget (operators, form drawings, pieces, pictures,
 *    and everything read to find them: bytes of drawing, tokens, text,
 *    glyph widths): a few hundred hostile bytes can ask for billions of
 *    operations. Past it, reading stops and cut_short() says so. A form
 *    never draws itself, and numbers are held to ±1e7.
 */
final class PdfText
{
    /** Forms inside forms inside forms… stop here. */
    private const MAX_DEPTH = 6;

    /**
     * What one document may make the interpreter do, all pages together. A
     * PDF of a few hundred bytes can ask for billions of operations (a form
     * drawing itself, or twenty copies of the next level down), and running
     * out of memory is a fatal no catch can hold. Past any of these the
     * reading stops where it is, and the author is told.
     */
    private const MAX_OPERATORS = 2_000_000;

    private const MAX_FORMS = 10_000;

    private const MAX_PIECES = 200_000;

    private const MAX_PICTURES = 10_000;

    /**
     * Operands held waiting for an operator, at every depth of arrays and
     * dictionaries together: no real stream comes near.
     */
    public const MAX_OPERANDS = 10_000;

    /**
     * Bytes of drawing read, all streams together (a form's each time it is
     * drawn), tokens read in them (kept or dropped), and bytes of text shown:
     * a form drawn ten thousand times reads its drawing ten thousand times.
     */
    private const MAX_CONTENT_BYTES = 64 * 1024 * 1024;

    private const MAX_TOKENS = 8_000_000;

    private const MAX_TEXT_BYTES = 4 * 1024 * 1024;

    /**
     * Glyph widths worked out, all fonts together: past this a font is set in
     * its default width (/DW), which places its text a little less well.
     */
    private const MAX_WIDTHS = 500_000;

    /** Arrays and dictionaries inside one another. */
    private const MAX_NESTING = 32;

    /** A number past this is nonsense in page space, and a float overflow waiting to happen. */
    private const MAX_NUMBER = 1e7;

    /** A TJ adjustment (thousandths of an em) past this, to the right, splits the piece. */
    private const SPLIT_ADJUST = 100;

    /**
     * Approximate glyph widths (thousandths of an em) of the standard fonts,
     * for a font that gives none: Helvetica for sans, Times for serif, from
     * the Adobe metrics, for character codes 32–126.
     */
    private const HELVETICA = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015,
        667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611,
        278, 278, 278, 469, 556, 333,
        556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500,
        334, 260, 334, 584];

    private const TIMES = [250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278,
        500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444, 921,
        722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722, 556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611,
        333, 278, 333, 469, 500, 333,
        444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500, 500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444,
        480, 200, 480, 541];

    /** @var list<array{text: string, x: float, y: float, w: float, size: float, bold: bool, italic: bool}> */
    public array $pieces = [];

    /** @var list<array{object: object, box: array{float, float, float, float}, ctm: array}> */
    public array $pictures = [];

    /** @var list<array{rect: array{float, float, float, float}, href: string}> */
    public array $links = [];

    /** The page's width and height, upright. */
    public float $width = 612.0;

    public float $height = 792.0;

    /** How long the page's own drawing is, in bytes. */
    public int $stream_bytes = 0;

    /** Fonts already worked out, by object. @var array<int, array> */
    private static array $fonts = [];

    /** @var array<string, int> spent so far, this document */
    private static array $spent = self::NOTHING_SPENT;

    private const NOTHING_SPENT = ['operators' => 0, 'forms' => 0, 'pieces' => 0, 'pictures' => 0, 'bytes' => 0, 'tokens' => 0, 'text' => 0, 'widths' => 0];

    /** Has the document asked for more than its budget? */
    private static bool $cut_short = false;

    /** Forms being read, by object: a form may not draw itself, however indirectly. @var array<int, true> */
    private array $open_forms = [];

    private Page $page;

    public function __construct(Page $page)
    {
        $this->page = $page;
        $base       = $this->page_matrix();

        foreach (self::content_streams($page) as $stream) {
            $this->stream_bytes += strlen($stream);
            $this->run($stream, null, $base, 0);
        }
        $this->read_links($base);
    }

    /** Forget fonts between documents (they are keyed by object). */
    public static function reset(): void
    {
        self::$fonts     = [];
        self::$spent     = self::NOTHING_SPENT;
        self::$cut_short = false;
    }

    /** What this document has spent of its budget so far, by kind. @return array<string, int> */
    public static function spent(): array
    {
        return self::$spent;
    }

    /** Did this document ask for more than its budget, so that not all of it was read? */
    public static function cut_short(): bool
    {
        return self::$cut_short;
    }

    /** One more of $what spent: false (and the document cut short) when its budget is gone. */
    private static function spend(string $what, int $limit): bool
    {
        if (self::$cut_short || ++self::$spent[$what] > $limit) {
            self::$cut_short = true;

            return false;
        }

        return true;
    }

    /* ------------------------------------------------------- the page */

    /** The page's box and /Rotate, as the matrix that puts (0,0) at its lower left, upright. */
    private function page_matrix(): array
    {
        $box = self::numbers($this->page->get('MediaBox'));
        if (count($box) < 4) {
            //inherited from the page tree
            $node = $this->page;
            for ($i = 0; $i < 8 && count($box) < 4; $i++) {
                $parent = $node->get('Parent');
                if ($parent instanceof ElementMissing || !is_object($parent) || !method_exists($parent, 'get')) {
                    break;
                }
                $box  = self::numbers($parent->get('MediaBox'));
                $node = $parent;
            }
        }
        [$x0, $y0, $x1, $y1] = count($box) >= 4
            ? [min($box[0], $box[2]), min($box[1], $box[3]), max($box[0], $box[2]), max($box[1], $box[3])]
            : [0.0, 0.0, 612.0, 792.0];

        $rotate = ((int) (string) $this->page->get('Rotate')) % 360;
        $rotate = $rotate < 0 ? $rotate + 360 : $rotate;

        [$this->width, $this->height] = $rotate === 90 || $rotate === 270 ? [$y1 - $y0, $x1 - $x0] : [$x1 - $x0, $y1 - $y0];

        return match ($rotate) {
            90      => [0.0, -1.0, 1.0, 0.0, -$y0, $x1],
            180     => [-1.0, 0.0, 0.0, -1.0, $x1, $y1],
            270     => [0.0, 1.0, -1.0, 0.0, $y1, -$x0],
            default => [1.0, 0.0, 0.0, 1.0, -$x0, -$y0],
        };
    }

    /** @return list<string> */
    private static function content_streams(Page $page): array
    {
        //one stream in parts: an operator may straddle two, so they are read as one
        $out = '';
        foreach (self::elements($page->get('Contents')) as $part) {
            $out .= (is_object($part) && method_exists($part, 'getContent') ? (string) $part->getContent() : '') . "\n";
        }

        return [$out];
    }

    /**
     * An array's elements, however the parser holds it: an array, or an
     * array kept as an object of its own (which the parser reads as an
     * object whose dictionary is numbered 0, 1, …). Anything else is itself.
     *
     * @return list<mixed>
     */
    public static function elements(mixed $element): array
    {
        if ($element instanceof ElementArray) {
            return array_values($element->getContent());
        }
        if ($element instanceof ElementMissing || $element === null) {
            return [];
        }
        if ($element instanceof PDFObject && (string) $element->getContent() === '') {
            $inner = $element->getHeader()->getElements();
            if ($inner !== [] && array_is_list($inner)) {
                return $inner;
            }
        }

        return [$element];
    }

    /** /Link annotations with a URI, their rectangles upright. */
    private function read_links(array $base): void
    {
        foreach (self::elements($this->page->get('Annots')) as $annot) {
            if (!is_object($annot) || !method_exists($annot, 'get') || (string) $annot->get('Subtype') !== 'Link') {
                continue;
            }
            $action = $annot->get('A');
            if (!is_object($action) || !method_exists($action, 'get') || (string) $action->get('S') !== 'URI') {
                continue;
            }
            $uri  = trim((string) $action->get('URI'));
            $rect = self::numbers($annot->get('Rect'));
            if (count($rect) < 4 || preg_match('~^(https?://|mailto:)\S+$~i', $uri) !== 1) {
                continue;
            }
            $a = self::apply($base, $rect[0], $rect[1]);
            $b = self::apply($base, $rect[2], $rect[3]);
            $this->links[] = [
                'rect' => [min($a[0], $b[0]), min($a[1], $b[1]), max($a[0], $b[0]), max($a[1], $b[1])],
                'href' => $uri,
            ];
        }
    }

    /* ---------------------------------------------------- interpreter */

    /**
     * One content stream, the page's or a form's.
     *
     * @param ?object $resources a form's own resources, or null for the page's
     */
    private function run(string $stream, ?object $resources, array $ctm, int $depth): void
    {
        $gs = [
            'ctm'  => $ctm,
            'font' => null, 'fs' => 0.0,
            'tc'   => 0.0, 'tw' => 0.0, 'th' => 1.0, 'tl' => 0.0, 'ts' => 0.0,
        ];
        $stack = [];
        $tm    = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $tlm   = $tm;

        //what is left of the document's bytes of drawing
        $room = self::MAX_CONTENT_BYTES - self::$spent['bytes'];
        if ($room <= 0 || self::$cut_short) {
            self::$cut_short = true;

            return;
        }
        if (strlen($stream) > $room) {
            $stream          = substr($stream, 0, $room);
            self::$cut_short = true;
        }
        self::$spent['bytes'] += strlen($stream);

        foreach (self::operations($stream) as [$op, $args]) {
            if (!self::spend('operators', self::MAX_OPERATORS)) {
                return;
            }
            switch ($op) {
                case 'q':
                    $stack[] = $gs;
                    break;
                case 'Q':
                    $gs = array_pop($stack) ?? $gs;
                    break;
                case 'cm':
                    if (($m = self::six($args)) !== null) {
                        $gs['ctm'] = self::multiply($m, $gs['ctm']);
                    }
                    break;
                case 'BT':
                    $tm = $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                    break;
                case 'Tf':
                    $name     = $args[0] ?? null;
                    $gs['fs'] = self::num($args[1] ?? null);
                    if (is_array($name) && $name[0] === 'name') {
                        $font       = $this->resource($resources, 'Font', $name[1]);
                        $gs['font'] = $font instanceof Font ? self::font_info($font) : null;
                    }
                    break;
                case 'Tc':
                    $gs['tc'] = self::num($args[0] ?? null);
                    break;
                case 'Tw':
                    $gs['tw'] = self::num($args[0] ?? null);
                    break;
                case 'Tz':
                    $gs['th'] = self::num($args[0] ?? null) / 100;
                    break;
                case 'TL':
                    $gs['tl'] = self::num($args[0] ?? null);
                    break;
                case 'Ts':
                    $gs['ts'] = self::num($args[0] ?? null);
                    break;
                case 'Td':
                case 'TD':
                    $tx = self::num($args[0] ?? null);
                    $ty = self::num($args[1] ?? null);
                    if ($op === 'TD') {
                        $gs['tl'] = -$ty;
                    }
                    $tm = $tlm = self::multiply([1.0, 0.0, 0.0, 1.0, $tx, $ty], $tlm);
                    break;
                case 'Tm':
                    if (($m = self::six($args)) !== null) {
                        $tm = $tlm = $m;
                    }
                    break;
                case 'T*':
                    $tm = $tlm = self::multiply([1.0, 0.0, 0.0, 1.0, 0.0, -$gs['tl']], $tlm);
                    break;
                case 'Tj':
                    $this->show([$args[0] ?? null], $gs, $tm);
                    break;
                case "'":
                    $tm = $tlm = self::multiply([1.0, 0.0, 0.0, 1.0, 0.0, -$gs['tl']], $tlm);
                    $this->show([$args[0] ?? null], $gs, $tm);
                    break;
                case '"':
                    $gs['tw'] = self::num($args[0] ?? null);
                    $gs['tc'] = self::num($args[1] ?? null);
                    $tm       = $tlm = self::multiply([1.0, 0.0, 0.0, 1.0, 0.0, -$gs['tl']], $tlm);
                    $this->show([$args[2] ?? null], $gs, $tm);
                    break;
                case 'TJ':
                    $arr = $args[0] ?? null;
                    $this->show(is_array($arr) && $arr[0] === 'arr' ? $arr[1] : [], $gs, $tm);
                    break;
                case 'Do':
                    $name = end($args);
                    if (is_array($name) && $name[0] === 'name') {
                        $this->draw($resources, $name[1], $gs['ctm'], $depth);
                    }
                    break;
            }
        }
    }

    /** An XObject drawn: a picture is noted where it lands; a form is read in place. */
    private function draw(?object $resources, string $name, array $ctm, int $depth): void
    {
        $object = $this->resource($resources, 'XObject', $name);
        if ($object === null || !method_exists($object, 'getHeader')) {
            return;
        }
        $header = $object->getHeader();
        $kind   = (string) $header->get('Subtype');

        if ($kind === 'Image') {
            if (!self::spend('pictures', self::MAX_PICTURES)) {
                return;
            }
            $xs = $ys = [];
            foreach ([[0, 0], [1, 0], [0, 1], [1, 1]] as [$u, $v]) {
                [$xs[], $ys[]] = self::apply($ctm, $u, $v);
            }
            $box = [min($xs), min($ys), max($xs), max($ys)];
            if (array_filter($box, static fn(float $v): bool => !is_finite($v)) === []) {
                $this->pictures[] = ['object' => $object, 'box' => $box, 'ctm' => $ctm];
            }
        } elseif ($kind === 'Form' && $depth < self::MAX_DEPTH) {
            $id = spl_object_id($object);
            if (isset($this->open_forms[$id]) || !self::spend('forms', self::MAX_FORMS)) {
                return;
            }
            $m     = array_map(static fn(float $v): float => self::finite($v), self::numbers($header->get('Matrix')));
            $inner = $header->get('Resources');
            $this->open_forms[$id] = true;
            try {
                $this->run(
                    (string) $object->getContent(),
                    $inner instanceof ElementMissing ? $resources : $inner,
                    count($m) === 6 ? self::multiply($m, $ctm) : $ctm,
                    $depth + 1
                );
            } finally {
                unset($this->open_forms[$id]);
            }
        }
    }

    /**
     * Strings shown (Tj's one, or TJ's with their adjustments): pieces
     * placed, and the text matrix moved along by their advance.
     *
     * @param list<mixed> $parts strings and numbers, as TJ holds them
     */
    private function show(array $parts, array $gs, array &$tm): void
    {
        $font = $gs['font'];
        $fs   = $gs['fs'];
        $th   = $gs['th'] ?: 1.0;

        $text  = '';
        $start = null;
        $flush = function () use (&$text, &$start, &$tm, $gs, $font): void {
            if ($start !== null && $text !== '') {
                $this->emit($text, $start, $tm, $gs, $font);
            }
            $text  = '';
            $start = null;
        };

        foreach ($parts as $part) {
            if (is_array($part) && $part[0] === 'num') {
                $adjust = self::num($part);
                if (-$adjust > self::SPLIT_ADJUST) {
                    $flush();
                }
                $tm = self::multiply([1.0, 0.0, 0.0, 1.0, -$adjust / 1000 * $fs * $th, 0.0], $tm);
                continue;
            }
            if (!is_array($part) || $part[0] !== 'str' || $font === null) {
                continue;
            }

            //what is left of the document's text
            $bytes = $part[1];
            $room  = self::MAX_TEXT_BYTES - self::$spent['text'];
            if (strlen($bytes) > $room) {
                $bytes           = substr($bytes, 0, max(0, $room));
                self::$cut_short = true;
            }
            self::$spent['text'] += strlen($bytes);
            if ($bytes === '') {
                break;
            }

            $start ??= $tm;
            foreach (self::codes($bytes, $font['bytes']) as $code) {
                $text .= self::char($font, $code);
                $w0    = ($font['widths'][self::code_number($code)] ?? $font['default']) / 1000;
                $tx    = ($w0 * $fs + $gs['tc'] + ($code === ' ' && $font['bytes'] === 1 ? $gs['tw'] : 0.0)) * $th;
                $tm    = self::multiply([1.0, 0.0, 0.0, 1.0, $tx, 0.0], $tm);
            }
        }
        $flush();
    }

    /** One piece, from where its string started to where the text matrix stands now. */
    private function emit(string $text, array $start, array $end, array $gs, array $font): void
    {
        $m = self::multiply($start, $gs['ctm']);
        $n = self::multiply($end, $gs['ctm']);

        //upright only: a rotated line (or one set backwards) is skipped
        $sx = hypot($m[0], $m[1]);
        $sy = hypot($m[2], $m[3]);
        if ($sx <= 0 || $sy <= 0 || abs($m[1]) > 0.05 * $sx || abs($m[2]) > 0.05 * $sy || $m[0] < 0 || $m[3] < 0) {
            return;
        }
        $size = abs($gs['fs']) * $sy * $font['scale'];
        if ($size < 0.5) {
            return;
        }

        $text = self::visible($text);
        $w    = $n[4] - $m[4];
        if ($text === '' || !is_finite($m[4]) || !is_finite($m[5]) || !is_finite($w) || !is_finite($size) || $size > self::MAX_NUMBER) {
            return;
        }
        //a page holds no more than the layout will read (one more, so it can say so)
        if (count($this->pieces) > PdfLayout::MAX_PAGE_PIECES) {
            return;
        }
        if (!self::spend('pieces', self::MAX_PIECES)) {
            return;
        }

        $this->pieces[] = [
            'text'   => $text,
            'x'      => $m[4],
            'y'      => $m[5],
            'w'      => max(0.0, $w),
            'size'   => $size,
            'bold'   => $font['bold'],
            'italic' => $font['italic'],
        ];
    }

    /**
     * Characters that take no room are dropped (zero-width spaces, joiners,
     * a byte order mark, controls); ligatures are spelled out (Apple's
     * private-use fi and fl too); a soft hyphen
     * stays (the layout reads it as a hyphen at a line's end).
     */
    public static function visible(string $text): string
    {
        $text = (string) preg_replace('~[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{202A}-\x{202E}\x{2066}-\x{2069}]~u', '', $text);
        $text = str_replace("\t", ' ', $text);

        return strtr($text, [
            "\u{FB00}" => 'ff', "\u{FB01}" => 'fi', "\u{FB02}" => 'fl', "\u{FB03}" => 'ffi',
            "\u{FB04}" => 'ffl', "\u{FB05}" => 'st', "\u{FB06}" => 'st',
            //Apple's own fi and fl, from before Unicode had them
            "\u{F001}" => 'fi', "\u{F002}" => 'fl',
        ]);
    }

    /* ---------------------------------------------------------- fonts */

    /**
     * What the interpreter needs of a font: bytes a code, glyph widths
     * (thousandths of an em, by code), the default width, bold, italic, and a
     * cache of decoded codes.
     */
    private static function font_info(Font $font): array
    {
        $id = spl_object_id($font);
        if (isset(self::$fonts[$id])) {
            return self::$fonts[$id];
        }

        $type     = (string) $font->get('Subtype');
        $name     = $font->getName();
        $widths   = [];
        $default  = 0.0;
        $scale    = 1.0;
        $bytes    = 1;
        $describe = $font->get('FontDescriptor');

        if ($type === 'Type0') {
            $bytes       = 2;
            $descendants = $font->get('DescendantFonts');
            $cid         = self::elements($descendants)[0] ?? null;
            $default     = 1000.0;
            if (is_object($cid) && method_exists($cid, 'get')) {
                $dw      = $cid->get('DW');
                $default = $dw instanceof ElementMissing ? 1000.0 : (float) (string) $dw;
                $widths  = self::cid_widths($cid->get('W'));
                $describe = $cid->get('FontDescriptor');
                if ($name === '[Unknown]' && !$cid->get('BaseFont') instanceof ElementMissing) {
                    $name = (string) $cid->get('BaseFont');
                }
            }
        } else {
            //a simple font's codes are single bytes: 256 widths at most
            $first = (int) (string) $font->get('FirstChar');
            $list  = array_slice(self::numbers($font->get('Widths')), 0, 256);
            if (self::$spent['widths'] + count($list) <= self::MAX_WIDTHS) {
                self::$spent['widths'] += count($list);
                foreach ($list as $i => $w) {
                    $widths[$first + $i] = $w;
                }
            }
            if ($type === 'Type3') {
                //glyph space to text space through the font's matrix; its
                //size is the em the matrix makes (most often 1)
                $matrix = self::numbers($font->get('FontMatrix'));
                $a      = abs($matrix[0] ?? 0.001) ?: 0.001;
                $d      = abs($matrix[3] ?? 0.001) ?: 0.001;
                $widths = array_map(static fn(float $w): float => $w * $a * 1000, $widths);
                $scale  = $d / $a;
            }
            $missing = is_object($describe) && method_exists($describe, 'get') ? $describe->get('MissingWidth') : null;
            $default = $missing !== null && !$missing instanceof ElementMissing ? (float) (string) $missing : 0.0;

            if ($widths === []) {
                $widths  = self::standard_widths($name);
                $default = $default ?: 500.0;
            }
        }

        $bold   = preg_match('~(bold|black|heavy|semibold|demi)~i', $name) === 1;
        $italic = preg_match('~(italic|oblique)~i', $name) === 1;
        if (is_object($describe) && method_exists($describe, 'get')) {
            $flags  = (int) (string) $describe->get('Flags');
            $weight = (float) (string) $describe->get('FontWeight');
            $angle  = (float) (string) $describe->get('ItalicAngle');
            $bold   = $bold || $weight >= 600 || ($flags & (1 << 18)) !== 0;
            $italic = $italic || ($flags & (1 << 6)) !== 0 || abs($angle) > 0.5;
            //a "Regular" or "Book" face is not made bold by a descriptor alone
            if ($weight >= 600 && preg_match('~(regular|book|roman|light)~i', $name) === 1 && preg_match('~(bold|black|heavy|semibold|demi)~i', $name) !== 1) {
                $bold = ($flags & (1 << 18)) !== 0;
            }
        }

        return self::$fonts[$id] = [
            'font'    => $font,
            'bytes'   => $bytes,
            'widths'  => $widths,
            'default' => $default,
            'scale'   => $scale,
            'bold'    => $bold,
            'italic'  => $italic,
            'chars'   => [],
        ];
    }

    /** A CID font's /W: [c [w1 w2 …]] or [c_first c_last w], any number of each. */
    private static function cid_widths(mixed $w): array
    {
        //one table of the 65,536 codes a two-byte font can have, and no more
        //work than a few times that, however many ranges /W claims; and no
        //more than is left of the document's widths (past it, /DW)
        $items = self::elements($w);
        $out   = [];
        $limit = min(4 * 65536, self::MAX_WIDTHS - self::$spent['widths']);
        if ($limit <= 0) {
            return [];
        }
        $work = 0;
        $n    = count($items);
        for ($i = 0; $i < $n && $work < $limit;) {
            $first = (int) (string) $items[$i];
            $next  = $items[$i + 1] ?? null;
            if ($next instanceof ElementArray || $next instanceof PDFObject) {
                foreach (self::elements($next) as $k => $v) {
                    $code = $first + $k;
                    if ($code < 0 || $code > 0xFFFF || ++$work >= $limit) {
                        break;
                    }
                    $out[$code] = self::finite((float) (string) $v);
                }
                $i += 2;
            } elseif ($next !== null && isset($items[$i + 2])) {
                $from  = max(0, $first);
                $last  = min(0xFFFF, (int) (string) $next);
                $width = self::finite((float) (string) $items[$i + 2]);
                for ($c = $from; $c <= $last && ++$work < $limit; $c++) {
                    $out[$c] = $width;
                }
                $i += 3;
            } else {
                break;
            }
        }
        self::$spent['widths'] += $work;

        return $out;
    }

    /** Widths of a standard font that lists none: Courier's are all 600. */
    private static function standard_widths(string $name): array
    {
        if (stripos($name, 'courier') !== false || stripos($name, 'mono') !== false) {
            return array_fill(32, 95, 600.0);
        }
        $table = preg_match('~(times|serif|georgia|roman)~i', $name) === 1 && stripos($name, 'sans') === false ? self::TIMES : self::HELVETICA;
        $out   = [];
        foreach ($table as $i => $w) {
            $out[32 + $i] = (float) $w;
        }

        return $out;
    }

    /** A code as Unicode, through the font (cached a code at a time). */
    private static function char(array $font, string $code): string
    {
        if (!isset(self::$fonts[spl_object_id($font['font'])]['chars'][$code])) {
            //the ToUnicode map first, read directly: the parser's "missing"
            //mark is a question mark, which a real "?" would be taken for
            $table = $font['font']->has('ToUnicode') ? $font['font']->loadTranslateTable() : [];
            $n     = self::code_number($code);
            if (isset($table[$n])) {
                $text = (string) $table[$n];
            } else {
                try {
                    $text = $font['font']->decodeContent($code);
                } catch (\Throwable) {
                    $text = '';
                }
                if (($text === Font::MISSING && ltrim($code, "\0") !== '?') || ($font['bytes'] === 2 && $table !== [])) {
                    $text = '';
                }
            }
            if (!mb_check_encoding($text, 'UTF-8')) {
                $text = '';
            }
            self::$fonts[spl_object_id($font['font'])]['chars'][$code] = $text;
        }

        return self::$fonts[spl_object_id($font['font'])]['chars'][$code];
    }

    /** @return list<string> a string's codes: single bytes, or pairs for a composite font */
    private static function codes(string $bytes, int $size): array
    {
        if ($size === 1) {
            return str_split($bytes);
        }
        if (strlen($bytes) % 2 === 1) {
            $bytes .= "\0";
        }

        return str_split($bytes, 2);
    }

    private static function code_number(string $code): int
    {
        return strlen($code) === 1 ? ord($code) : (ord($code[0]) << 8) | ord($code[1]);
    }

    /* ------------------------------------------------------ resources */

    /**
     * A named resource (Font or XObject): from the form's own resources
     * when inside a form, else the page's, or an ancestor's.
     */
    private function resource(?object $resources, string $kind, string $name): ?object
    {
        $holders = [];
        if ($resources !== null) {
            $holders[] = $resources;
        }
        $node = $this->page;
        for ($depth = 0; $depth < 8 && $node !== null; $depth++) {
            $found = $node->get('Resources');
            if (!$found instanceof ElementMissing) {
                $holders[] = $found;
                break;
            }
            $parent = $node->get('Parent');
            $node   = $parent instanceof ElementMissing || !is_object($parent) || !method_exists($parent, 'get') ? null : $parent;
        }

        foreach ($holders as $holder) {
            if (!is_object($holder) || !method_exists($holder, 'get')) {
                continue;
            }
            $dict = $holder->get($kind);
            if ($dict instanceof ElementMissing || !is_object($dict) || !method_exists($dict, 'get')) {
                continue;
            }
            $object = $dict->get($name);
            if (is_object($object) && !$object instanceof ElementMissing) {
                return $object;
            }
        }

        if ($kind === 'Font' && $resources === null) {
            return $this->page->getFont($name);
        }

        return null;
    }

    /* ------------------------------------------------------- matrices */

    /** m × n, both as [a b c d e f]: m applied first. */
    public static function multiply(array $m, array $n): array
    {
        return [
            $m[0] * $n[0] + $m[1] * $n[2],
            $m[0] * $n[1] + $m[1] * $n[3],
            $m[2] * $n[0] + $m[3] * $n[2],
            $m[2] * $n[1] + $m[3] * $n[3],
            $m[4] * $n[0] + $m[5] * $n[2] + $n[4],
            $m[4] * $n[1] + $m[5] * $n[3] + $n[5],
        ];
    }

    /** @return array{float, float} */
    private static function apply(array $m, float $x, float $y): array
    {
        return [$x * $m[0] + $y * $m[2] + $m[4], $x * $m[1] + $y * $m[3] + $m[5]];
    }

    private static function six(array $args): ?array
    {
        if (count($args) < 6) {
            return null;
        }
        $m = array_map(static fn($a): float => self::num($a), array_slice($args, -6));

        return $m;
    }

    private static function num(mixed $token): float
    {
        return is_array($token) && $token[0] === 'num' ? self::finite((float) $token[1]) : 0.0;
    }

    /** A number held to page sense: not infinite, not NaN, within ±1e7. */
    private static function finite(float $v): float
    {
        return is_finite($v) ? max(-self::MAX_NUMBER, min(self::MAX_NUMBER, $v)) : 0.0;
    }

    /** @return list<float> an array element's numbers (a Rect, a Matrix, Widths) */
    public static function numbers(mixed $element): array
    {
        if (!$element instanceof ElementArray && !$element instanceof PDFObject) {
            return [];
        }
        $out = [];
        foreach (self::elements($element) as $e) {
            if (is_object($e) && method_exists($e, '__toString') && is_numeric((string) $e)) {
                $out[] = (float) (string) $e;
            } elseif (is_numeric($e)) {
                $out[] = (float) $e;
            }
        }

        return $out;
    }

    /* ------------------------------------------------------- tokenizer */

    /**
     * A content stream as [operator, operands]. Operands are tagged:
     * ['num', '1.5'], ['name', 'F1'], ['str', bytes], ['arr', [...]],
     * ['dict', [...]]. Literal strings have their escapes undone (\n, \(,
     * \ddd octal, a backslash at a line's end), hex strings are decoded,
     * names have their #xx escapes undone. An inline image (BI … ID … EI)
     * is stepped over: its data ends at whitespace, "EI", whitespace.
     * Operands past MAX_OPERANDS held (at every depth together), and arrays
     * or dictionaries nested past MAX_NESTING, are read past and dropped;
     * past the document's MAX_TOKENS, reading stops (cut_short()).
     *
     * @return \Generator<array{0: string, 1: list<array>}>
     */
    public static function operations(string $s): \Generator
    {
        $len   = strlen($s);
        $i     = 0;
        $stack = [[]];   //operand lists: the open arrays and dicts, innermost last
        $deep  = 0;      //arrays and dicts opened past MAX_NESTING, not kept
        $held  = 0;      //operands held, at every depth together
        //an operand past MAX_OPERANDS held is dropped: no real stream comes near
        $push  = static function (array &$stack, array $token) use (&$deep, &$held): void {
            if ($deep === 0 && $held < self::MAX_OPERANDS) {
                $stack[count($stack) - 1][] = $token;
                $held++;
            }
        };
        //every token read counts against the document as it is read, kept or
        //not (a form read inside another spends from the same budget)
        try {
            while ($i < $len) {
                if (++self::$spent['tokens'] > self::MAX_TOKENS) {
                    self::$cut_short = true;

                    return;
                }
                $i += strspn($s, " \t\r\n\f\0", $i);
                if ($i >= $len) {
                    break;
                }
                $c = $s[$i];

                if ($c === '%') {
                    $i += strcspn($s, "\r\n", $i);
                    continue;
                }

                if ($c === '(') {
                    [$value, $i] = self::literal($s, $i + 1, $len);
                    $push($stack, ['str', $value]);
                    continue;
                }

                if (($c === '<' && ($s[$i + 1] ?? '') === '<') || $c === '[') {
                    if ($deep > 0 || count($stack) > self::MAX_NESTING) {
                        $deep++;
                    } else {
                        $stack[] = [];
                    }
                    $i += $c === '[' ? 1 : 2;
                    continue;
                }
                if (($c === '>' && ($s[$i + 1] ?? '') === '>') || $c === ']') {
                    if ($deep > 0) {
                        $deep--;
                    } else {
                        $inner = count($stack) > 1 ? array_pop($stack) : [];
                        $push($stack, [$c === ']' ? 'arr' : 'dict', $inner]);
                    }
                    $i += $c === ']' ? 1 : 2;
                    continue;
                }
                if ($c === '<') {
                    $end = strpos($s, '>', $i);
                    $end = $end === false ? $len : $end;
                    $hex = (string) preg_replace('~[^0-9A-Fa-f]~', '', substr($s, $i + 1, $end - $i - 1));
                    if (strlen($hex) % 2 === 1) {
                        $hex .= '0';
                    }
                    $push($stack, ['str', (string) hex2bin($hex)]);
                    $i = $end + 1;
                    continue;
                }
                if ($c === '{' || $c === '}' || $c === ')' || $c === '>') {
                    $i++;
                    continue;
                }

                $j    = $i + 1 + strcspn($s, " \t\r\n\f\0/[]()<>{}%", $i + 1);
                $word = substr($s, $i, $j - $i);
                $i    = $j;

                if ($c === '/') {
                    $name = substr($word, 1);
                    if (str_contains($name, '#')) {
                        $name = (string) preg_replace_callback('~#([0-9A-Fa-f]{2})~', static fn(array $m): string => chr((int) hexdec($m[1])), $name);
                    }
                    $push($stack, ['name', $name]);
                    continue;
                }
                if (is_numeric($word) || preg_match('~^[+-]?\.?\d~', $word) === 1) {
                    $push($stack, ['num', is_numeric($word) ? $word : (string) (float) $word]);
                    continue;
                }
                if ($word === 'true' || $word === 'false' || $word === 'null') {
                    $push($stack, ['name', $word]);
                    continue;
                }

                if (count($stack) > 1 || $deep > 0) {
                    //an operator inside an array or dict is malformed: drop the open ones
                    $stack = [[]];
                    $deep  = 0;
                    $held  = 0;
                }

                if ($word === 'BI') {
                    //an inline image: its dictionary, then ID, one space, binary, EI
                    $id = strpos($s, 'ID', $i);
                    if ($id === false) {
                        break;
                    }
                    $at = $id + 3;
                    if (preg_match('~[\s\0]EI(?=[\s\0]|$)~', $s, $m, PREG_OFFSET_CAPTURE, $at) === 1) {
                        $i = $m[0][1] + 3;
                    } else {
                        $i = $len;
                    }
                    $stack = [[]];
                    $held  = 0;
                    continue;
                }

                $args  = $stack[0];
                $stack = [[]];
                $held  = 0;
                yield [$word, $args];
            }
        } finally {
            self::$spent['tokens'] = min(self::$spent['tokens'], self::MAX_TOKENS);
        }
    }

    /** A literal string from just past its "(": the bytes, and where reading goes on. */
    private static function literal(string $s, int $i, int $len): array
    {
        $out   = '';
        $depth = 1;
        while ($i < $len) {
            $run  = strcspn($s, '\\()', $i);
            $out .= substr($s, $i, $run);
            $i   += $run;
            if ($i >= $len) {
                break;
            }
            $c = $s[$i];
            if ($c === '(') {
                $depth++;
                $out .= '(';
                $i++;
            } elseif ($c === ')') {
                $i++;
                if (--$depth === 0) {
                    break;
                }
                $out .= ')';
            } else {
                $n = $s[$i + 1] ?? '';
                $i += 2;
                if ($n >= '0' && $n <= '7') {
                    $oct = $n;
                    while (strlen($oct) < 3 && $i < $len && $s[$i] >= '0' && $s[$i] <= '7') {
                        $oct .= $s[$i++];
                    }
                    $out .= chr(octdec($oct) & 0xFF);
                } elseif ($n === "\r") {
                    if (($s[$i] ?? '') === "\n") {
                        $i++;
                    }
                } elseif ($n !== "\n") {
                    $out .= match ($n) {
                        'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0C",
                        default => $n,
                    };
                }
            }
        }

        return [$out, $i];
    }
}
