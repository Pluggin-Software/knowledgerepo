<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Element\ElementMissing;
use Smalot\PdfParser\Page;

/**
 * A PDF as an article (Knowledge Repo 3.14.0): its text as paragraphs,
 * headings, lists, tables, bold, italic and links, and its pictures where
 * they stand, at the width they are shown.
 *
 * In parts, each its own class:
 *
 *  - PdfText reads each page's content stream itself and says where every
 *    piece of text and every picture is drawn, in page space.
 *  - PdfLayout rebuilds the reading from those positions alone: lines,
 *    paragraphs, lists, tables, headings (its rules are there), with
 *    PdfReadingOrder cutting each page into columns and placing pictures.
 *  - This class ties them together and rebuilds the pictures: PNG-style pixel
 *    data as a PNG (with its soft mask as transparency), a JPEG kept as it
 *    is, or redrawn through GD when it is CMYK, has a soft mask, or is drawn
 *    turned or flipped. A picture drawn on many pages (a logo) is kept once.
 *    A rule drawn as a picture (under 6 px, or 50 times longer than thick)
 *    is left out.
 *    Stencil masks, JPEG 2000, CCITT and JBIG2 pictures are counted, not kept.
 *    Transparency is laid on a pixel at a time, so a document has a budget
 *    for it (16 million pixels); past it pictures are kept without.
 *
 * Pure: bytes in, HTML with picture tokens and the pictures out. The caller
 * stores the pictures and runs SafeHtml::rich() over the HTML.
 */
final class PdfReader
{
    /** More than this many pages is a book, not an article; the rest are not read. */
    public const MAX_PAGES = 300;

    /** A picture larger than this (either side, in pixels) is not rebuilt. */
    private const MAX_PIXELS_SIDE = 4000;

    /** A stream (a page's drawing, a picture's pixels) inflates no further than this. */
    private const MAX_STREAM_BYTES = 64 * 1024 * 1024;

    /** A page drawing longer than this is not handed to the parser's own text reading. */
    private const MAX_FALLBACK_BYTES = 1024 * 1024;

    /** CSS pixels in a PDF point. */
    private const PX_PER_PT = 96 / 72;

    /** @var list<array{bytes: string, mime: string, ext: string, width: ?int}> */
    private array $images = [];

    /** Pictures already kept, by object: drawn again, they are the same picture. @var array<int, ?int> */
    private array $kept = [];

    private int $skipped = 0;

    /**
     * Pixels a document may have transparency laid on (a pixel at a time, in
     * PHP: a 2000 × 2000 picture takes a third of a second): past it, the
     * pictures are kept without it.
     */
    private const MAX_ALPHA_PIXELS = 16_000_000;

    public const ALPHA_BUDGET_NOTE = 'transparency was left off some pictures: there were too many to apply it to';

    private int $alpha_left = self::MAX_ALPHA_PIXELS;

    /** @var list<string> */
    private array $notes = [];

    private string $html = '';

    private int $text_chars = 0;

    private int $page_count = 0;

    public function __construct(string $bytes)
    {
        $config = new Config();
        $config->setRetainImageContent(true);
        //no one stream inflates past this (a small file can unpack to gigabytes)
        $config->setDecodeMemoryLimit(self::MAX_STREAM_BYTES);

        PdfText::reset();
        //every stream unpacked counts against the document (PdfFilters)
        $document         = (new PdfParser([], $config))->parseContent($bytes);
        $all              = $document->getPages();
        $this->page_count = count($all);
        $pages            = array_slice($all, 0, self::MAX_PAGES);
        if (count($all) > self::MAX_PAGES) {
            $this->notes[] = 'only the first ' . self::MAX_PAGES . ' pages were read';
        }

        $read = [];
        foreach ($pages as $page) {
            $read[] = $this->page($page);
        }
        if (PdfText::cut_short()) {
            $this->notes[] = 'only part of the PDF was read: it asks for far more drawing than any article holds';
        }
        PdfText::reset();

        //a placement at the picture's own width says nothing more
        $this->html = (string) preg_replace_callback(
            '~(<img src="' . preg_quote(Importer::IMAGE_TOKEN, '~') . '(\d+)" alt="") width="(\d+)">~',
            fn(array $m): string => (int) $m[3] === ($this->images[(int) $m[2]]['width'] ?? null) ? $m[1] . '>' : $m[0],
            PdfLayout::html($read, $this->text_chars, $cut)
        );
        array_push($this->notes, ...$cut);
    }

    public function html(): string
    {
        return $this->html;
    }

    /** @return list<array{bytes: string, mime: string, ext: string, width: ?int}> */
    public function images(): array
    {
        return $this->images;
    }

    public function skipped_pictures(): int
    {
        return $this->skipped;
    }

    /** @return list<string> lines for the author: what could not be done as asked */
    public function notes(): array
    {
        return array_values(array_unique($this->notes));
    }

    /** Is there text to read, or is it a scan (pictures of pages)? */
    public function has_text(): bool
    {
        return $this->text_chars > 0;
    }

    /**
     * Pages of pieces as HTML: see PdfLayout. Kept here so the rules can be
     * driven with pieces made by hand.
     */
    public static function layout(array $pages, ?int &$text_chars = 0, ?array &$notes = null): string
    {
        return PdfLayout::html($pages, $text_chars, $notes);
    }

    /* ------------------------------------------------------------- a page */

    /** A page's pieces, pictures, size and links, for PdfLayout. */
    private function page(Page $page): array
    {
        $text  = new PdfText($page);
        $items = $text->pieces;

        //Some PDFs draw nothing the interpreter can read as text, while the
        //parser still finds some: then the page is read from that, one line
        //each, evenly spaced, a blank line a wider gap.
        //(Not for a long drawing, or one cut short: the parser's own reading
        //of it costs far more than ours, and finds nothing we did not.)
        if ($items === [] && !PdfText::cut_short() && $text->stream_bytes <= self::MAX_FALLBACK_BYTES) {
            try {
                $plain = (string) $page->getText();
            } catch (\Throwable) {
                $plain = '';
            }
            $y = $text->height - 72;
            foreach (preg_split('~\R~u', $plain) ?: [] as $line) {
                $line = PdfText::visible($line);
                if (trim($line) !== '') {
                    $items[] = ['text' => $line, 'w' => null, 'x' => 72.0, 'y' => $y, 'size' => 10.0, 'bold' => false, 'italic' => false];
                }
                $y -= 12;
            }
        }

        foreach ($text->pictures as $draw) {
            if (self::decoration($draw['box'])) {
                continue;
            }
            $index = $this->picture($draw['object'], $draw['ctm']);
            if ($index !== null) {
                $items[] = ['image' => $index, 'box' => $draw['box'], 'width' => self::shown_width($draw['ctm'])];
            }
        }

        return ['items' => $items, 'width' => $text->width, 'height' => $text->height, 'links' => $text->links];
    }

    /** A drawn picture kept (once), its index; null when it cannot be rebuilt. */
    private function picture(object $object, array $ctm): ?int
    {
        $id = spl_object_id($object);
        if (array_key_exists($id, $this->kept)) {
            return $this->kept[$id];
        }

        $image = self::image_file($object, $this->notes, $this->alpha_left);
        if ($image === null) {
            $this->skipped++;

            return $this->kept[$id] = null;
        }
        $image = self::upright($image, $ctm);

        //shown at the width it is first drawn across the page; another
        //placement at another width says its own (see html())
        $image['width'] = self::shown_width($ctm);
        $this->images[] = $image;

        return $this->kept[$id] = count($this->images) - 1;
    }

    /**
     * A rule or a hairline drawn as a picture: under 6 pixels across either
     * way, or more than 50 times longer than it is thick. Not a picture
     * anyone would want in an article, nor one worth counting as left out.
     */
    private static function decoration(array $box): bool
    {
        $w = ($box[2] - $box[0]) * self::PX_PER_PT;
        $h = ($box[3] - $box[1]) * self::PX_PER_PT;

        return $w < 6 || $h < 6 || max($w, $h) > 50 * min($w, $h);
    }

    /** How wide a picture is drawn across the page, in CSS pixels. */
    private static function shown_width(array $ctm): ?int
    {
        $shown = abs($ctm[0]) + abs($ctm[2]);

        return $shown > 0 && is_finite($shown) ? (int) round(min($shown, 100_000) * self::PX_PER_PT) : null;
    }

    /**
     * A picture drawn turned or flipped (its matrix maps the picture's right
     * and up somewhere other than the page's), redrawn the way it is seen.
     */
    private static function upright(array $image, array $ctm): array
    {
        [$a, $b, $c, $d] = $ctm;
        $turned          = abs($a) < abs($b);
        $ops             = match (true) {
            !$turned && $a > 0 && $d > 0 => [],
            !$turned && $a > 0           => ['flipv'],
            !$turned && $d > 0           => ['fliph'],
            !$turned                     => ['rot180'],
            $b > 0 && $c < 0             => ['ccw'],
            $b < 0 && $c > 0             => ['cw'],
            $b > 0                       => ['ccw', 'fliph'],
            default                      => ['cw', 'fliph'],
        };
        if ($ops === [] || !function_exists('imagecreatefromstring') || !self::gd_may_open($image['bytes'])) {
            return $image;
        }
        $gd = @imagecreatefromstring($image['bytes']);
        if ($gd === false) {
            return $image;
        }
        foreach ($ops as $op) {
            if ($op === 'flipv' || $op === 'fliph') {
                imageflip($gd, $op === 'flipv' ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
            } else {
                $turn = imagerotate($gd, match ($op) { 'ccw' => 90, 'cw' => 270, default => 180 }, 0);
                if ($turn !== false) {
                    $gd = $turn;
                }
            }
        }

        return self::gd_file($gd, $image['mime'] === 'image/jpeg' ? 'jpeg' : 'png') ?? $image;
    }

    /** Small enough to hand to GD: its size read from its header, no larger than a rebuilt picture may be. */
    private static function gd_may_open(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        return is_array($info) && $info[0] > 0 && $info[1] > 0
            && $info[0] <= self::MAX_PIXELS_SIDE && $info[1] <= self::MAX_PIXELS_SIDE
            && $info[0] * $info[1] <= self::MAX_UNFILTER_PIXELS;
    }

    /** A GD picture written out: PNG keeps its alpha. */
    private static function gd_file(\GdImage $gd, string $as): ?array
    {
        ob_start();
        if ($as === 'jpeg') {
            $ok = imagejpeg($gd, null, 90);
        } else {
            imagesavealpha($gd, true);
            $ok = imagepng($gd, null, 6);
        }
        $bytes = (string) ob_get_clean();
        if (!$ok || $bytes === '') {
            return null;
        }

        return $as === 'jpeg'
            ? ['bytes' => $bytes, 'mime' => 'image/jpeg', 'ext' => 'jpg']
            : ['bytes' => $bytes, 'mime' => 'image/png', 'ext' => 'png'];
    }

    /* ----------------------------------------------------------- pictures */

    /**
     * An image object as a PNG or JPEG.
     *
     *  - A JPEG (DCTDecode) is kept byte for byte.
     *  - Without transparency, the pixel rows go into a PNG as they are: PNG
     *    holds gray, RGB and palette pictures at 1, 2, 4 and 8 bits, and a
     *    PDF's FlateDecode rows with a PNG predictor are PNG rows already, so
     *    no pixel is touched. A scan of 1-bit pages stays fast.
     *  - With transparency (a soft mask), or in CMYK, the rows are decoded to
     *    8-bit pixels, the mask added as alpha, and written afresh.
     *
     * JPEG 2000, CCITT and JBIG2 pictures are not rebuilt (null: counted as skipped).
     *
     * @return array{bytes: string, mime: string, ext: string}|null
     */
    private static function image_file(object $object, array &$notes, int &$alpha_left): ?array
    {
        if (!method_exists($object, 'getHeader')) {
            return null;
        }
        $header = $object->getHeader();
        if ((string) $header->get('Subtype') !== 'Image') {
            return null;
        }
        //a stencil mask is a shape to paint through, not a picture
        if (strtolower((string) $header->get('ImageMask')) === 'true') {
            return null;
        }

        $filter = (string) $header->get('Filter');
        $data   = (string) $object->getContent();

        if (str_contains($filter, 'DCTDecode')) {
            return str_starts_with($data, "\xFF\xD8") ? self::jpeg_file($header, $data, $notes, $alpha_left) : null;
        }
        if ($filter !== '' && !str_contains($filter, 'FlateDecode')) {
            return null;
        }

        $width  = (int) (string) $header->get('Width');
        $height = (int) (string) $header->get('Height');
        $bpc    = (int) (string) $header->get('BitsPerComponent');
        $space  = self::color_space($header->get('ColorSpace'), $data, $width, $height, $bpc);
        if ($width < 1 || $height < 1 || $width > self::MAX_PIXELS_SIDE || $height > self::MAX_PIXELS_SIDE
            || !in_array($bpc, [1, 2, 4, 8], true) || $space === null || ($space['channels'] > 1 && $bpc !== 8)) {
            return null;
        }

        $channels = $space['channels'];
        $row      = intdiv($width * $channels * $bpc + 7, 8);
        $length   = strlen($data);
        $filtered = $length === ($row + 1) * $height;
        if (!$filtered && $length !== $row * $height) {
            return null;
        }

        $alpha = null;
        $mask  = $header->get('SMask');
        if (!$mask instanceof ElementMissing && method_exists($mask, 'getHeader') && (int) (string) $mask->getHeader()->get('BitsPerComponent') === 8) {
            if ($width * $height > $alpha_left) {
                $notes[] = self::ALPHA_BUDGET_NOTE;
            } else {
                $alpha = self::plain_rows((string) $mask->getContent(), $width, $height, 1);
                $alpha_left -= $alpha !== null ? $width * $height : 0;
            }
        }

        //Decode [1 0] on a gray picture (common on scans) flips black and white
        $decode   = $header->get('Decode');
        $inverted = $space['kind'] === 'gray' && method_exists($decode, 'getContent')
            && is_array($decode->getContent()) && (string) (($decode->getContent())[0] ?? '') === '1';

        if ($alpha === null && $space['kind'] !== 'cmyk' && !($inverted && $filtered)) {
            $rows = $filtered ? $data : self::with_filter_bytes($data, $row, $height);
            if ($inverted) {
                $rows = self::with_filter_bytes(~$data, $row, $height);
            }
            $type  = ['gray' => 0, 'rgb' => 2, 'indexed' => 3][$space['kind']];
            $extra = $space['kind'] === 'indexed' ? ['PLTE' => $space['palette']] : [];

            return ['bytes' => self::png_file($width, $height, $bpc, $type, $rows, $extra), 'mime' => 'image/png', 'ext' => 'png'];
        }

        //the slow road: plain 8-bit pixels, then alpha
        if ($width * $height > self::MAX_UNFILTER_PIXELS) {
            return null;
        }
        $plain = $filtered ? self::unfilter($data, $row, $height, max(1, intdiv($channels * $bpc, 8))) : $data;
        $out   = '';
        for ($y = 0; $y < $height; $y++) {
            $line = substr($plain, $y * $row, $row);
            $px   = match ($space['kind']) {
                'gray'    => self::expand_bits($line, $width, $bpc, $inverted),
                'indexed' => self::from_palette(self::expand_bits($line, $width, $bpc, false, false), $space['palette']),
                'cmyk'    => self::cmyk_to_rgb($line),
                default   => $line,
            };
            if ($alpha !== null) {
                $px = self::with_alpha($px, substr($alpha, $y * $width, $width), $space['kind'] === 'gray' ? 1 : 3);
            }
            $out .= "\0" . $px;
        }
        $type = $space['kind'] === 'gray' ? ($alpha !== null ? 4 : 0) : ($alpha !== null ? 6 : 2);

        return ['bytes' => self::png_file($width, $height, 8, $type, $out), 'mime' => 'image/png', 'ext' => 'png'];
    }

    /**
     * What a picture's pixels are: gray, RGB, CMYK, or indexed into a palette
     * (given as RGB triplets). ICCBased says its channel count (N); failing
     * that, the data's length does.
     *
     * @return array{kind: string, channels: int, palette: string}|null
     */
    private static function color_space(mixed $space, string $data, int $width, int $height, int $bpc): ?array
    {
        $parts = PdfText::elements($space);
        $name  = is_object($parts[0] ?? null) && !method_exists($parts[0], '__toString') ? '' : (string) ($parts[0] ?? '');

        $simple = static fn(string $n): ?array => match ($n) {
            'DeviceGray', 'CalGray', 'G'  => ['kind' => 'gray', 'channels' => 1, 'palette' => ''],
            'DeviceRGB', 'CalRGB', 'RGB'  => ['kind' => 'rgb', 'channels' => 3, 'palette' => ''],
            'DeviceCMYK', 'CMYK'          => ['kind' => 'cmyk', 'channels' => 4, 'palette' => ''],
            default                       => null,
        };

        if ($name === 'ICCBased') {
            $stream = $parts[1] ?? null;
            $n      = is_object($stream) && method_exists($stream, 'getHeader') ? (int) (string) $stream->getHeader()->get('N') : 0;
            if ($n === 0 && $width > 0 && $height > 0 && $bpc === 8) {
                $n = intdiv(strlen($data), $width * $height) ?: 3;
            }

            return $simple([1 => 'DeviceGray', 3 => 'DeviceRGB', 4 => 'DeviceCMYK'][$n] ?? '');
        }

        if ($name === 'Indexed' || $name === 'I') {
            $base = self::color_space($parts[1] ?? null, '', 0, 0, 8);
            $look = $parts[3] ?? null;
            $raw  = is_object($look) && method_exists($look, 'getContent') && !$look instanceof ElementMissing
                ? $look->getContent() : (string) $look;
            $raw  = is_string($raw) ? $raw : '';
            if ($base === null || $base['kind'] === 'cmyk' || $raw === '') {
                return null;
            }
            //a gray palette is spread to RGB, which is what PNG's palette holds
            $palette = $base['kind'] === 'gray'
                ? implode('', array_map(static fn(string $g): string => $g . $g . $g, str_split($raw)))
                : $raw;
            $palette = substr($palette, 0, intdiv(strlen($palette), 3) * 3);

            return $palette === '' ? null : ['kind' => 'indexed', 'channels' => 1, 'palette' => substr($palette, 0, 768)];
        }

        return $simple($name);
    }

    /** Rows with a 0 (no filter) byte before each, as PNG wants them. */
    private static function with_filter_bytes(string $data, int $row, int $height): string
    {
        $out = '';
        for ($y = 0; $y < $height; $y++) {
            $out .= "\0" . substr($data, $y * $row, $row);
        }

        return $out;
    }

    /** Samples of 1, 2 or 4 bits, one byte each: scaled to 0–255 for gray, left as indexes for a palette. */
    private static function expand_bits(string $line, int $width, int $bpc, bool $invert, bool $scale = true): string
    {
        if ($bpc === 8) {
            return $invert ? ~$line : $line;
        }
        $max = (1 << $bpc) - 1;
        $out = '';
        for ($i = 0; $i < $width; $i++) {
            $bit = $i * $bpc;
            $v   = (ord($line[intdiv($bit, 8)] ?? "\0") >> (8 - $bpc - $bit % 8)) & $max;
            $v   = $invert ? $max - $v : $v;
            $out .= chr($scale ? intdiv($v * 255, $max) : $v);
        }

        return $out;
    }

    private static function from_palette(string $indexes, string $palette): string
    {
        $out = '';
        foreach (str_split($indexes) as $i) {
            $out .= substr($palette, ord($i) * 3, 3) ?: "\0\0\0";
        }

        return $out;
    }

    /** @param array<string, string> $extra chunks between IHDR and IDAT (PLTE) */
    private static function png_file(int $width, int $height, int $depth, int $type, string $rows, array $extra = []): string
    {
        $chunk = static fn(string $name, string $body): string => pack('N', strlen($body)) . $name . $body . pack('N', crc32($name . $body));
        $png   = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, $depth, $type, 0, 0, 0));
        foreach ($extra as $name => $body) {
            $png .= $chunk($name, $body);
        }

        return $png . $chunk('IDAT', (string) gzcompress($rows, 6)) . $chunk('IEND', '');
    }

    /** Pixels this large are not decoded one by one: the work grows with every byte. */
    private const MAX_UNFILTER_PIXELS = 4_000_000;

    /**
     * A JPEG: kept byte for byte, unless it is CMYK (which browsers show
     * wrongly, Adobe's inverted ones worst) or has a soft mask
     * (transparency a JPEG cannot hold). Those are redrawn through GD: CMYK
     * as an RGB JPEG, a masked one as a PNG with the mask as its alpha. A
     * mask too large to apply in reasonable time is left off, and said.
     */
    private static function jpeg_file(object $header, string $data, array &$notes, int &$alpha_left): ?array
    {
        $plain = ['bytes' => $data, 'mime' => 'image/jpeg', 'ext' => 'jpg'];
        $space = $header->get('ColorSpace');
        $kind  = self::color_space($space, '', 0, 0, 8)['kind'] ?? '';
        $cmyk  = $kind === 'cmyk';
        $mask  = $header->get('SMask');
        $alpha = !$mask instanceof ElementMissing && method_exists($mask, 'getHeader');

        if ((!$cmyk && !$alpha) || !function_exists('imagecreatefromstring')) {
            return $plain;
        }
        //GD's memory is not counted by memory_limit: a JPEG claiming 30000 ×
        //30000 would take gigabytes before anything could stop it
        if (!self::gd_may_open($data)) {
            $notes[] = 'a picture too large to rebuild was left out';

            return null;
        }
        //past the document's budget for transparency, an RGB JPEG is kept as it is, undecoded
        $info = @getimagesizefromstring($data);
        if ($alpha && !$cmyk && is_array($info) && $info[0] * $info[1] > $alpha_left) {
            $notes[] = self::ALPHA_BUDGET_NOTE;

            return $plain;
        }
        $gd = @imagecreatefromstring($data);
        if ($gd === false) {
            //GD cannot read it: the JPEG as it is, which most browsers show
            return $plain;
        }
        $width  = imagesx($gd);
        $height = imagesy($gd);

        //a Decode of [1 0 …] says the samples are stored inverted
        $decode = PdfText::numbers($header->get('Decode'));
        if ($cmyk && ($decode[0] ?? 0.0) === 1.0) {
            imagefilter($gd, IMG_FILTER_NEGATE);
        }

        if (!$alpha) {
            return self::gd_file($gd, 'jpeg') ?? $plain;
        }

        $mh = $mask->getHeader();
        $mw = (int) (string) $mh->get('Width');
        $mhh = (int) (string) $mh->get('Height');
        if ($width * $height > self::MAX_UNFILTER_PIXELS || (int) (string) $mh->get('BitsPerComponent') !== 8 || $mw < 1 || $mhh < 1 || $mw * $mhh > self::MAX_UNFILTER_PIXELS) {
            $notes[] = 'transparency was left off a large picture';

            return self::gd_file($gd, 'jpeg') ?? $plain;
        }
        if ($width * $height > $alpha_left) {
            $notes[] = self::ALPHA_BUDGET_NOTE;

            return $cmyk ? self::gd_file($gd, 'jpeg') ?? $plain : $plain;
        }
        $rows = self::plain_rows((string) $mask->getContent(), $mw, $mhh, 1);
        if ($rows === null) {
            return self::gd_file($gd, 'jpeg') ?? $plain;
        }
        $alpha_left -= $width * $height;

        $out = imagecreatetruecolor($width, $height);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        for ($y = 0; $y < $height; $y++) {
            $my = intdiv($y * $mhh, $height) * $mw;
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($gd, $x, $y);
                $a   = ord($rows[$my + intdiv($x * $mw, $width)]);
                imagesetpixel($out, $x, $y, ((127 - ($a >> 1)) << 24) | ($rgb & 0xFFFFFF));
            }
        }

        return self::gd_file($out, 'png') ?? $plain;
    }

    /** Rows of 8-bit samples, $channels a pixel, plain: as they are, or unfiltered when PNG-predicted. */
    private static function plain_rows(string $data, int $width, int $height, int $channels): ?string
    {
        $row = $width * $channels;
        if (strlen($data) === $row * $height) {
            return $data;
        }
        if (strlen($data) !== ($row + 1) * $height || $width * $height > self::MAX_UNFILTER_PIXELS) {
            return null;
        }

        return self::unfilter($data, $row, $height, $channels);
    }

    /** PNG row filters undone: each row starts with its filter type (None, Sub, Up, Average, Paeth). */
    private static function unfilter(string $data, int $row, int $height, int $bpp): string
    {
        $out   = '';
        $prior = str_repeat("\0", $row);
        for ($y = 0; $y < $height; $y++) {
            $type = ord($data[$y * ($row + 1)]);
            $line = substr($data, $y * ($row + 1) + 1, $row);
            $cur  = '';
            for ($i = 0; $i < $row; $i++) {
                $x = ord($line[$i]);
                $a = $i >= $bpp ? ord($cur[$i - $bpp]) : 0;
                $b = ord($prior[$i]);
                $c = $i >= $bpp ? ord($prior[$i - $bpp]) : 0;
                $x = match ($type) {
                    1       => $x + $a,
                    2       => $x + $b,
                    3       => $x + intdiv($a + $b, 2),
                    4       => $x + self::paeth($a, $b, $c),
                    default => $x,
                };
                $cur .= chr($x & 0xFF);
            }
            $out  .= $cur;
            $prior = $cur;
        }

        return $out;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p  = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }

    private static function cmyk_to_rgb(string $line): string
    {
        $out = '';
        foreach (str_split($line, 4) as $px) {
            [$c, $m, $y, $k] = array_map('ord', str_split(str_pad($px, 4, "\0")));
            $out .= chr((int) round((255 - $c) * (255 - $k) / 255))
                . chr((int) round((255 - $m) * (255 - $k) / 255))
                . chr((int) round((255 - $y) * (255 - $k) / 255));
        }

        return $out;
    }

    private static function with_alpha(string $line, string $alpha, int $channels): string
    {
        $out = '';
        foreach (str_split($line, $channels) as $i => $px) {
            $out .= $px . ($alpha[$i] ?? "\xFF");
        }

        return $out;
    }
}
