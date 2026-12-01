<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

use League\CommonMark\CommonMarkConverter;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Writer\HTML;
use ZBateson\MailMimeParser\Header\HeaderConsts;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * A dropped file into an article (Knowledge Repo 3.14.0): the title, the body
 * as HTML and the pictures, for KnowledgeRepo::import_bytes() to store and
 * save. Pure: no database, no Core. What comes out is NOT yet safe HTML — the
 * caller runs it through SafeHtml::rich(), as every article body is.
 */
final class Importer
{
    public const FORMATS = ['docx', 'odt', 'rtf', 'txt', 'md', 'eml', 'html', 'htm', 'zip', 'pdf'];

    public const REFUSALS = [
        'doc' => 'Old Word format. Open it in Word and save as .docx.',
    ];

    /**
     * The parser opens no encrypted PDF, not even one with only an owner
     * password (no copying, no printing), which a viewer opens without
     * asking: so one message for both, and the way round it.
     */
    public const ENCRYPTED = 'This PDF is encrypted (even if it opens without a password). Print it to a new PDF, then import that.';

    /** Parsing a PDF holds every object in memory: past this many, it is refused unread. */
    public const MAX_PDF_OBJECTS = 200_000;

    /** Pictures unpacking to more than this, all together, are more than parsing can hold. */
    public const MAX_PDF_PIXEL_BYTES = 256 * 1024 * 1024;

    /** Picture dictionaries in one PDF: more is refused before parsing (PdfText draws no more). */
    public const MAX_PDF_PICTURES = 10_000;

    public const PDF_TOO_COMPLEX = 'This PDF is too large to import: it holds more than an article could. Split it, or print the pages you need to a new PDF.';

    /** Said when a file used up the memory or time an import may have (a fatal, answered from shutdown). */
    public const TOO_COMPLEX_TO_IMPORT = 'This file is too large or too complex to import. Split it, or print the pages you need to a new PDF.';

    /** Parsing needs room: a 10MB PDF can take hundreds of megabytes, and running out is a fatal no catch can hold. */
    private const PDF_MEMORY = 512 * 1024 * 1024;

    /** Said in place of a scan's text; the caller adds that the original is linked, once it is. */
    public const SCAN_NOTE = '<p>This PDF has no text that could be read: it may be a scan.</p>';

    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_FILES = 25;

    /** A picture's place in the HTML until it is stored: krepo-import-img:N. */
    public const IMAGE_TOKEN = 'krepo-import-img:';

    public const UNREADABLE = "Couldn't read this file.";

    public const EMPTY = 'Nothing in it to import.';

    /**
     * Titles stop short of the column's 250, so the " (N)" a title already in
     * the folder is given still fits.
     */
    public const MAX_TITLE = 244;

    /** A .docx or .odt that would unpack to more than this is refused unread. */
    public const MAX_UNPACKED = 100 * 1024 * 1024;

    /**
     * @param ?\Closure $fetch fn(string $url): ?string — a picture on the web,
     *                       fetched by the caller (Export::fetch_image() and its
     *                       rules). Without one, web pictures are left out.
     */
    public static function convert(string $bytes, string $file_name, ?\Closure $fetch = null): ImportResult
    {
        $ext = self::extension($file_name);

        $refusal = self::refusal_for($ext);
        if ($refusal !== null) {
            throw new ImportRefused($refusal);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ImportRefused(self::too_big(strlen($bytes)));
        }

        $title  = self::title_from_name($file_name);
        $result = match ($ext) {
            'txt'                => new ImportResult($title, self::text_html(self::utf8($bytes))),
            'md'                 => new ImportResult($title, self::markdown_html(self::utf8($bytes))),
            'docx', 'odt'        => self::word($bytes, $ext, $title),
            'rtf'                => self::rtf($bytes, $title),
            'eml'                => self::email($bytes, $title),
            'html', 'htm'        => self::page(self::utf8($bytes), $title, null, '', $fetch),
            'zip'                => self::zipped_page($bytes, $title, $fetch),
            'pdf'                => self::pdf($bytes, $title),
            default              => throw new ImportRefused(self::UNREADABLE),
        };

        if (!self::has_content($result)) {
            throw new ImportRefused(self::EMPTY);
        }

        return $result;
    }

    public static function extension(string $file_name): string
    {
        $dot = strrpos($file_name, '.');

        return $dot === false ? '' : strtolower(substr($file_name, $dot + 1));
    }

    public static function refusal_for(string $ext): ?string
    {
        if (isset(self::REFUSALS[$ext])) {
            return self::REFUSALS[$ext];
        }

        if (in_array($ext, self::FORMATS, true)) {
            return null;
        }

        return $ext === '' ? "Can't import files without an extension." : "Can't import .{$ext} files.";
    }

    /** "VPN_setup_guide.md" → "VPN setup guide". Nothing else is guessed at. */
    public static function title_from_name(string $file_name): string
    {
        $base  = basename(str_replace('\\', '/', $file_name));
        $dot   = strrpos($base, '.');
        $title = $dot === false ? $base : substr($base, 0, $dot);
        //a name that is not valid UTF-8 fails the /u pattern; that is no
        //reason to refuse a readable document, so it gets the stand-in title
        $title = trim((string) preg_replace('/\s+/u', ' ', str_replace('_', ' ', $title)));

        return $title === '' ? 'Imported file' : mb_substr($title, 0, self::MAX_TITLE);
    }

    /** The largest file this server will take: ours, or PHP's, whichever is lower. */
    public static function max_bytes(): int
    {
        return min(
            self::MAX_BYTES,
            self::ini_bytes((string) ini_get('upload_max_filesize')),
            self::ini_bytes((string) ini_get('post_max_size')) - 64 * 1024
        );
    }

    /** "8M" → 8388608. "0" or "" means no limit. */
    public static function ini_bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '0') {
            return PHP_INT_MAX;
        }

        $n = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g'     => $n * 1024 * 1024 * 1024,
            'm'     => $n * 1024 * 1024,
            'k'     => $n * 1024,
            default => $n,
        };
    }

    /** $bytes <= 0 means unknown (PHP drops an oversized upload before reporting a size). */
    public static function too_big(int $bytes): string
    {
        $mb = static fn(int $b): string => rtrim(rtrim(number_format($b / 1048576, 1), '0'), '.') . ' MB';

        if ($bytes <= 0) {
            return 'Too big (the limit is ' . $mb(self::max_bytes()) . ').';
        }

        return 'Too big (' . $mb($bytes) . '; the limit is ' . $mb(self::max_bytes()) . ').';
    }

    /**
     * A preg_* call answers null (or false) when it gives up — a backtrack or
     * JIT limit on a big file, or bytes that are not UTF-8 under /u. Cast to a
     * string that is '', and a body would be saved empty or refused as having
     * nothing in it. It is a file we could not read, and is said to be one.
     */
    private static function checked(mixed $value, string $what): mixed
    {
        if ($value === null || $value === false) {
            error_log('KnowledgeRepo import: a pattern on ' . $what . ' failed (' . preg_last_error_msg() . ')');
            throw new ImportRefused(self::UNREADABLE);
        }

        return $value;
    }

    /* ---------------------------------------------------------------- text */

    /** UTF-8, without a byte order mark; Windows-1252 when it is not valid UTF-8. */
    private static function utf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    /** Blank lines start a paragraph; a single newline is a line break. Everything is text. */
    private static function text_html(string $text): string
    {
        $text  = str_replace(["\r\n", "\r"], "\n", $text);
        $paras = self::checked(preg_split('/\n\s*\n/', trim($text)), 'the text');
        $html  = '';

        foreach ($paras as $para) {
            $lines = array_map(
                static fn(string $l): string => htmlspecialchars(trim($l), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                explode("\n", trim($para))
            );
            $html .= '<p>' . implode('<br>', $lines) . '</p>';
        }

        return $html === '<p></p>' ? '' : $html;
    }

    private static function markdown_html(string $markdown): string
    {
        $converter = new CommonMarkConverter(['html_input' => 'escape', 'allow_unsafe_links' => false]);

        return trim((string) $converter->convert($markdown));
    }

    private static function has_content(ImportResult $r): bool
    {
        return trim(html_entity_decode(strip_tags($r->html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{A0}") !== ''
            || str_contains($r->html, self::IMAGE_TOKEN);
    }

    /* ------------------------------------------------------------ PhpWord */

    private const READERS = ['docx' => 'Word2007', 'odt' => 'ODText'];

    /** The bytes really are what the extension says, before PhpWord is asked. */
    private static function looks_like(string $bytes, string $ext): bool
    {
        if ($ext === 'rtf') {
            return str_starts_with(ltrim($bytes), '{\rtf');
        }

        $tmp = self::temp($bytes);
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmp) !== true) {
                return false;
            }
            $ok = $ext === 'docx'
                ? $zip->locateName('word/document.xml') !== false
                : trim((string) $zip->getFromName('mimetype')) === 'application/vnd.oasis.opendocument.text';
            if ($ok && self::unpacked_bytes($zip) > self::MAX_UNPACKED) {
                error_log('KnowledgeRepo import: a .' . $ext . ' would unpack to over ' . self::MAX_UNPACKED . ' bytes');
                $ok = false;
            }
            $zip->close();

            return $ok;
        } finally {
            @unlink($tmp);
        }
    }

    /** What every entry says it unpacks to, from the zip's own directory. */
    private static function unpacked_bytes(\ZipArchive $zip): int
    {
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat   = $zip->statIndex($i);
            $total += is_array($stat) ? (int) $stat['size'] : 0;
        }

        return $total;
    }

    private static function temp(string $bytes): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'krepo');
        file_put_contents($tmp, $bytes);

        return $tmp;
    }

    /**
     * RTF through RtfReader, not PhpWord: PhpWord's RTF reader ran TextEdit's
     * paragraphs together, dropped lists and printed its list marker as text.
     * Pictures are not carried over; they are counted as skipped.
     */
    private static function rtf(string $bytes, string $title): ImportResult
    {
        if (!self::looks_like($bytes, 'rtf')) {
            throw new ImportRefused(self::UNREADABLE);
        }

        set_error_handler(static fn(): bool => true);
        try {
            $reader = new RtfReader($bytes);
            $html   = $reader->html();
        } catch (\Throwable $e) {
            error_log('KnowledgeRepo import of an .rtf failed: ' . $e->getMessage());
            throw new ImportRefused(self::UNREADABLE);
        } finally {
            restore_error_handler();
        }

        return new ImportResult($title, $html, [], [], $reader->skipped_pictures());
    }

    private static function word(string $bytes, string $ext, string $title): ImportResult
    {
        if (!self::looks_like($bytes, $ext)) {
            throw new ImportRefused(self::UNREADABLE);
        }

        $tmp     = self::temp($bytes);
        $escaped = Settings::isOutputEscapingEnabled();
        set_error_handler(static fn(): bool => true);

        $widths  = [];

        try {
            Settings::setOutputEscapingEnabled(false);
            $doc    = IOFactory::load($tmp, self::READERS[$ext]);
            $widths = $ext === 'docx' ? self::docx_widths($tmp) : [];
            $writer = new HTML($doc);
            $html   = '';
            $list   = false;

            foreach ($doc->getSections() as $section) {
                foreach ($section->getElements() as $element) {
                    $short = (new \ReflectionClass($element))->getShortName();
                    $class = 'PhpOffice\\PhpWord\\Writer\\HTML\\Element\\' . $short;
                    if (!class_exists($class)) {
                        continue;
                    }

                    $part    = $short === 'ListItemRun'
                        ? self::inline_pieces($writer, $element)
                        : (string) (new $class($writer, $element))->write();
                    $is_item = $short === 'ListItem' || $short === 'ListItemRun';

                    if ($is_item && !$list) {
                        $html .= '<ul>';
                        $list = true;
                    } elseif (!$is_item && $list) {
                        $html .= '</ul>';
                        $list = false;
                    }
                    $html .= $is_item
                        ? '<li>' . self::checked(preg_replace('~^\s*<p[^>]*>(.*)</p>\s*$~s', '$1', $part), 'a list item') . '</li>'
                        : $part;
                }
            }
            if ($list) {
                $html .= '</ul>';
            }
        } catch (\Throwable $e) {
            error_log('KnowledgeRepo import of a .' . $ext . ' failed: ' . $e->getMessage());
            throw new ImportRefused(self::UNREADABLE);
        } finally {
            restore_error_handler();
            Settings::setOutputEscapingEnabled($escaped);
            @unlink($tmp);
        }

        [$html, $images, $skipped] = self::lift_images(self::apply_widths($html, $widths), []);

        return new ImportResult($title, trim($html), $images, [], $skipped);
    }

    /* -------------------------------------------------------------- email */

    /**
     * mail-mime-parser reads lazily: the parts, their content and the headers
     * are decoded when asked for, not by parse(). So the whole conversion runs
     * under the quiet error handler and one catch, not just the parse.
     */
    private static function email(string $bytes, string $fallback_title): ImportResult
    {
        set_error_handler(static fn(): bool => true);
        try {
            return self::read_email($bytes, $fallback_title);
        } catch (ImportRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            error_log('KnowledgeRepo import of an .eml failed: ' . $e->getMessage());
            throw new ImportRefused(self::UNREADABLE);
        } finally {
            restore_error_handler();
        }
    }

    private static function read_email(string $bytes, string $fallback_title): ImportResult
    {
        $message = (new MailMimeParser())->parse($bytes, false);

        if (count($message->getAllHeaders()) === 0) {
            throw new ImportRefused(self::UNREADABLE);
        }

        $subject = trim(self::checked(preg_replace('/^\s*((re|fwd?|fw)\s*:\s*)+/i', '', (string) $message->getSubject()), 'the subject'));
        $title   = $subject !== '' ? mb_substr($subject, 0, self::MAX_TITLE) : $fallback_title;

        $by_cid      = [];
        $attachments = [];
        foreach ($message->getAllAttachmentParts() as $part) {
            $cid = trim((string) $part->getContentId(), '<> ');
            if ($cid !== '' && str_starts_with(strtolower((string) $part->getContentType()), 'image/')) {
                $by_cid[$cid] = (string) $part->getContent();
            } else {
                $attachments[] = (string) ($part->getFilename() ?: 'unnamed attachment');
            }
        }

        $html = (string) $message->getHtmlContent();
        if ($html !== '') {
            //the body only: nothing from <head> (styles, titles) belongs in an
            //article. String search, not a pattern: a body holding a picture
            //as a data: URI is megabytes long
            $html = self::strip_elements(self::body_of($html), ['style', 'script', 'head']);
        } else {
            $html = self::text_html((string) $message->getTextContent());
        }

        $esc  = static fn(?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $date = $message->getHeader(HeaderConsts::DATE)?->getDateTime();
        $head = [];
        foreach (['From' => HeaderConsts::FROM, 'To' => HeaderConsts::TO, 'Cc' => HeaderConsts::CC] as $label => $name) {
            //decoded: a name sent as =?UTF-8?Q?Jos=C3=A9?= reads as José
            $value = trim((string) $message->getHeader($name)?->getDecodedValue());
            if ($value !== '') {
                $head[$label] = '<strong>' . $label . ':</strong> ' . $esc($value);
            }
        }
        if ($date) {
            $head = array_slice($head, 0, 1, true) + ['Date' => '<strong>Date:</strong> ' . $esc($date->format('j M Y, g:ia'))] + $head;
        }

        $top = $head ? '<p>' . implode('<br>', $head) . '</p>' : '';
        if ($attachments) {
            $top .= '<p><strong>Attachments (not imported):</strong> ' . $esc(implode(', ', $attachments)) . '</p>';
        }

        [$body, $images, $skipped] = self::lift_images($html, $by_cid);

        return new ImportResult($title, $top . ($top !== '' ? '<hr>' : '') . trim($body), $images, $attachments, $skipped);
    }

    /** What is inside <body>…</body>, or the whole document when it has none. */
    private static function body_of(string $html): string
    {
        $open = stripos($html, '<body');
        if ($open === false) {
            return $html;
        }
        $start = strpos($html, '>', $open);
        $close = strripos($html, '</body');
        if ($start === false || $close === false || $close < $start) {
            return $html;
        }

        return substr($html, $start + 1, $close - $start - 1);
    }

    /**
     * Each <name …>…</name> removed, contents and all. One left open is left
     * alone, as the pattern this replaces did.
     *
     * @param list<string> $names
     */
    private static function strip_elements(string $html, array $names): string
    {
        foreach ($names as $name) {
            $from = 0;
            while (($open = stripos($html, '<' . $name, $from)) !== false) {
                $next = $html[$open + strlen($name) + 1] ?? '';
                if ($next !== '>' && $next !== '/' && !ctype_space($next)) {
                    $from = $open + 1;
                    continue;
                }
                $close = stripos($html, '</' . $name, $open);
                $end   = $close === false ? false : strpos($html, '>', $close);
                if ($end === false) {
                    break;
                }
                $html = substr($html, 0, $open) . substr($html, $end + 1);
                $from = $open;
            }
        }

        return $html;
    }

    /**
     * A list item's pieces (text in different styles, links, a superscript),
     * written inline. PhpWord's own ListItemRun writer keeps pieces inline only
     * for a TextRun and gives each piece of a list item its own <p>, which
     * broke the line around every bold phrase (and lost some of them).
     */
    private static function inline_pieces(HTML $writer, \PhpOffice\PhpWord\Element\ListItemRun $item): string
    {
        $html = '';
        foreach ($item->getElements() as $piece) {
            $class = 'PhpOffice\\PhpWord\\Writer\\HTML\\Element\\' . (new \ReflectionClass($piece))->getShortName();
            if (class_exists($class)) {
                $html .= (string) (new $class($writer, $piece, true))->write();
            }
        }

        return $html;
    }

    /* --------------------------------------------------------------- PDF */

    /**
     * A PDF through PdfReader: text as paragraphs, headings, lists, bold and
     * italic; pictures where they are drawn, at their width. The original is
     * kept and linked by the caller (keep_original), since a PDF's layout is
     * often the point of it. A PDF with no text (a scan) keeps its pictures,
     * says why there is no text, and still links the original.
     */
    private static function pdf(string $bytes, string $title): ImportResult
    {
        $head = substr($bytes, 0, 1024);
        if (!str_contains($head, '%PDF-')) {
            throw new ImportRefused(self::UNREADABLE);
        }
        if (preg_match('~/Encrypt\s*(\d+\s+\d+\s+R|<<)~', $bytes) === 1) {
            throw new ImportRefused(self::ENCRYPTED);
        }
        if (preg_match_all('~\d\s+\d+\s+obj\b~', $bytes) > self::MAX_PDF_OBJECTS || self::pdf_pixel_bytes($bytes) > self::MAX_PDF_PIXEL_BYTES) {
            throw new ImportRefused(self::PDF_TOO_COMPLEX);
        }
        self::make_room(self::PDF_MEMORY);
        //what every stream unpacks to, and every ToUnicode map names, measured
        //before the parser unpacks and builds them all at once
        $problem = PdfPrecheck::problem($bytes);
        if ($problem !== null) {
            error_log('KnowledgeRepo import of a .pdf refused before parsing: ' . $problem);
            throw new ImportRefused(self::PDF_TOO_COMPLEX);
        }

        set_error_handler(static fn(): bool => true);
        try {
            $reader = new PdfReader($bytes);
        } catch (PdfTooLarge $e) {
            error_log('KnowledgeRepo import of a .pdf stopped while parsing: ' . $e->getMessage());
            throw new ImportRefused(self::PDF_TOO_COMPLEX);
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'secured') !== false || stripos($e->getMessage(), 'encrypt') !== false) {
                throw new ImportRefused(self::ENCRYPTED);
            }
            error_log('KnowledgeRepo import of a .pdf failed: ' . $e->getMessage());
            throw new ImportRefused(self::UNREADABLE);
        } finally {
            restore_error_handler();
        }

        //every picture checked as any other import's is; numbered afresh, so
        //the tokens in the HTML point at the pictures that were kept
        $kept    = [];
        $renum   = [];
        $skipped = $reader->skipped_pictures();
        foreach ($reader->images() as $i => $image) {
            $ok = self::keepable($image['bytes']);
            if ($ok === null) {
                $skipped++;
                continue;
            }
            $ok['width'] = $image['width'];
            $renum[$i]   = count($kept);
            $kept[]      = $ok;
        }
        $html = self::checked(preg_replace_callback(
            '~<p><img src="' . preg_quote(self::IMAGE_TOKEN, '~') . '(\d+)" alt=""( width="\d+")?></p>~',
            static fn(array $m): string => isset($renum[(int) $m[1]])
                ? '<p><img src="' . self::IMAGE_TOKEN . $renum[(int) $m[1]] . '" alt=""' . ($m[2] ?? '') . '></p>'
                : '',
            $reader->html()
        ), 'the pictures');

        if (!$reader->has_text()) {
            $html = self::SCAN_NOTE . $html;
        }

        return new ImportResult($title, $html, $kept, [], $skipped, $reader->notes(), true);
    }

    /**
     * The bytes a PDF's pictures unpack to, as their dictionaries declare
     * them (width × height × channels × bits). The parser unpacks every
     * stream at once, so forty large masked pictures in a 600 KB file would
     * take gigabytes; their dictionaries are never compressed (a stream
     * cannot live in an object stream), so they can be read first. JPEGs are
     * kept packed, and are not counted.
     */
    public static function pdf_pixel_bytes(string $bytes): int
    {
        $total = 0;
        $seen  = 0;
        $at    = 0;
        //each found once, the search going on from it (never back to the start)
        while (preg_match('~/Subtype\s*/Image\b~', $bytes, $m, PREG_OFFSET_CAPTURE, $at) === 1) {
            $at = $m[0][1] + strlen($m[0][0]);
            //more pictures than a document could draw (PdfText's own limit)
            if (++$seen > self::MAX_PDF_PICTURES) {
                return PHP_INT_MAX;
            }
            //the dictionary around it: back to its "<<", on to its "stream",
            //each looked for within 2 KB of it
            $back = max(0, $m[0][1] - 2048);
            $from = strrpos(substr($bytes, $back, $m[0][1] - $back), '<<');
            $from = $from === false ? $m[0][1] : $back + $from;
            $end  = strpos(substr($bytes, $at, 2048), 'stream');
            $dict = substr($bytes, $from, ($end === false ? $at + 2048 : $at + $end) - $from);
            if (preg_match('~/(DCTDecode|JPXDecode)\b~', $dict) === 1) {
                continue;
            }
            $w   = preg_match('~/Width\s+(\d+)~', $dict, $x) === 1 ? (int) $x[1] : 0;
            $h   = preg_match('~/Height\s+(\d+)~', $dict, $x) === 1 ? (int) $x[1] : 0;
            $bpc = preg_match('~/BitsPerComponent\s+(\d+)~', $dict, $x) === 1 ? max(1, min(16, (int) $x[1])) : 8;
            $ch  = preg_match('~/DeviceCMYK~', $dict) === 1 ? 4 : (preg_match('~/DeviceGray|/ImageMask\s+true~', $dict) === 1 ? 1 : 3);
            $total += intdiv(min($w, 100_000) * min($h, 100_000) * $ch * $bpc, 8);
        }

        return $total;
    }

    /** memory_limit raised to $bytes for this request when it is lower (and not unlimited). */
    private static function make_room(int $bytes): void
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return;
        }
        $unit  = strtolower(substr($limit, -1));
        $value = (int) $limit;
        $value = match ($unit) {
            'g'     => $value * 1024 ** 3,
            'm'     => $value * 1024 ** 2,
            'k'     => $value * 1024,
            default => $value,
        };
        if ($value < $bytes) {
            @ini_set('memory_limit', (string) $bytes);
        }
    }

    /* ---------------------------------------------------------- web pages */

    /** Elements whose contents are never part of an article. */
    private const PAGE_STRIP = ['head', 'script', 'style', 'noscript', 'iframe', 'object', 'template', 'svg'];

    /**
     * A web page's body as an article. Pictures inside it are lifted; one
     * beside it is read through $file (a .zip's entries, relative to $base);
     * one on the web through $fetch. A lone page's pictures beside it cannot
     * be had, and the author is told to import the .zip.
     *
     * @param ?\Closure $file fn(string $path): ?string, a zip entry by path
     */
    private static function page(string $html, string $title, ?\Closure $file, string $base, ?\Closure $fetch): ImportResult
    {
        $styles  = self::class_styles($html);
        $body    = self::strip_elements(self::body_of($html), self::PAGE_STRIP);
        $body    = self::inline_classes($body, $styles);
        $missing = 0;

        $source = static function (string $src) use ($file, $base, $fetch, &$missing): ?string {
            if (str_starts_with($src, '//')) {
                $src = 'https:' . $src;
            }
            if (preg_match('~^https?://~i', $src) === 1) {
                return $fetch !== null ? $fetch($src) : null;
            }
            //data:/cid: were tried first; a root path is the other site's
            if ($src === '' || $src[0] === '/' || preg_match('~^[a-z][a-z0-9+.-]*:~i', $src) === 1) {
                return null;
            }
            $path = self::zip_path($base, $src);
            $bytes = $file !== null && $path !== null ? $file($path) : null;
            if ($bytes === null && $file === null) {
                $missing++;
            }

            return $bytes;
        };

        [$body, $images, $skipped] = self::lift_images($body, [], $source);

        $notes = $missing > 0
            ? [($missing === 1 ? "1 picture wasn't" : "{$missing} pictures weren't") . ' in the file: import the .zip instead']
            : [];

        //a picture the .zip would have held has its own note; it is not also "skipped"
        return new ImportResult($title, trim($body), $images, [], $skipped - $missing, $notes);
    }

    /**
     * A .zip holding one web page and its pictures: what Google Docs'
     * "Download → Web page (.html, zipped)" gives. Mac folder litter
     * (__MACOSX/, dot files) is not a page.
     */
    private static function zipped_page(string $bytes, string $title, ?\Closure $fetch): ImportResult
    {
        $tmp    = self::temp($bytes);
        $zip    = new \ZipArchive();
        $opened = false;

        try {
            if ($zip->open($tmp) !== true) {
                throw new ImportRefused(self::UNREADABLE);
            }
            $opened = true;
            if (self::unpacked_bytes($zip) > self::MAX_UNPACKED) {
                error_log('KnowledgeRepo import of a .zip refused: it unpacks to more than ' . self::MAX_UNPACKED . ' bytes');
                throw new ImportRefused(self::UNREADABLE);
            }

            $pages = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $leaf = basename($name);
                if (str_starts_with($name, '__MACOSX/') || str_starts_with($leaf, '.')) {
                    continue;
                }
                if (in_array(self::extension($leaf), ['html', 'htm'], true)) {
                    $pages[] = $name;
                }
            }
            if ($pages === []) {
                throw new ImportRefused('There is no web page (.html) in this .zip.');
            }
            if (count($pages) > 1) {
                throw new ImportRefused('This .zip holds more than one web page. Import them one at a time.');
            }

            $page = (string) $zip->getFromName($pages[0]);
            $base = str_contains($pages[0], '/') ? substr($pages[0], 0, strrpos($pages[0], '/') + 1) : '';
            $file = static function (string $path) use ($zip): ?string {
                $bytes = $zip->getFromName($path);

                return $bytes === false ? null : $bytes;
            };

            return self::page(self::utf8($page), $title, $file, $base, $fetch);
        } finally {
            if ($opened) {
                $zip->close();
            }
            @unlink($tmp);
        }
    }

    /** "images/a%20b.png" against "site/" → "site/images/a b.png"; null when it climbs out. */
    private static function zip_path(string $base, string $src): ?string
    {
        $src   = rawurldecode((string) strtok($src, '?#'));
        $parts = [];

        foreach (explode('/', $base . $src) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return $parts === [] ? null : implode('/', $parts);
    }

    /** Formatting a page keeps: bold, italic, underline, super/subscript. */
    private const KEPT_STYLES = [
        'font-weight'     => '~^(bold|bolder|[6-9]00)$~',
        'font-style'      => '~^italic$~',
        'text-decoration' => '~underline~',
        'vertical-align'  => '~^(super|sub)$~',
    ];

    /**
     * ".c1{font-weight:700}" rules from the page's <style> blocks, as class =>
     * the kept declarations. Google Docs marks bold and italic this way, not
     * with tags, so without this a Google page arrives with none of either.
     *
     * @return array<string, string>
     */
    private static function class_styles(string $html): array
    {
        $css = '';
        $from = 0;
        while (($open = stripos($html, '<style', $from)) !== false) {
            $start = strpos($html, '>', $open);
            $close = $start === false ? false : stripos($html, '</style', $start);
            if ($close === false) {
                break;
            }
            $css .= substr($html, $start + 1, $close - $start - 1);
            $from = $close + 1;
        }

        $styles = [];
        foreach (explode('}', $css) as $rule) {
            [$selector, $declarations] = array_pad(explode('{', $rule, 2), 2, '');
            $selector = trim($selector);
            if (preg_match('~^\.([A-Za-z_][\w-]{0,40})$~', $selector, $m) !== 1) {
                continue;
            }
            $kept = [];
            foreach (explode(';', $declarations) as $declaration) {
                [$property, $value] = array_map('trim', array_pad(explode(':', $declaration, 2), 2, ''));
                $property = strtolower($property);
                if (isset(self::KEPT_STYLES[$property]) && preg_match(self::KEPT_STYLES[$property], strtolower($value)) === 1) {
                    $kept[] = $property . ': ' . strtolower($value);
                }
            }
            if ($kept !== []) {
                $styles[$m[1]] = implode('; ', $kept);
            }
        }

        return $styles;
    }

    /** class="c1 c3" becomes style="font-weight: 700" from the page's own rules. */
    private static function inline_classes(string $html, array $styles): string
    {
        if ($styles === []) {
            return $html;
        }

        return (string) (preg_replace_callback(
            '~\sclass\s*=\s*"([^"]*)"~i',
            static function (array $m) use ($styles): string {
                $kept = [];
                foreach (preg_split('~\s+~', trim($m[1])) ?: [] as $class) {
                    if (isset($styles[$class])) {
                        $kept[] = $styles[$class];
                    }
                }

                return $kept === [] ? '' : ' style="' . htmlspecialchars(implode('; ', $kept), ENT_QUOTES) . '"';
            },
            $html
        ) ?? $html);
    }

    /** EMUs (Word's drawing unit) in a CSS pixel. */
    private const EMU_PER_PX = 9525;

    /**
     * The width each picture in a .docx is SHOWN at, in document order: a
     * drawing's <wp:extent cx> in EMU, or an older VML picture's shape width.
     * PhpWord's HTML writer gives the picture's own pixel size instead (601px
     * for one Word shows at 235), so a document's pictures all came in at full
     * size. Only drawings holding a picture (a:blip) count; charts and text
     * boxes have extents too.
     *
     * @return list<int>
     */
    private static function docx_widths(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        //modern drawings (<w:drawing>, size in EMU) and older VML pictures
        //(<w:pict>, size in the shape's CSS: pt, px or in), in document order
        $widths = [];
        $from   = 0;
        while (preg_match('~<w:(drawing|pict)>~', $xml, $tag, PREG_OFFSET_CAPTURE, $from) === 1) {
            $kind  = $tag[1][0];
            $open  = $tag[0][1];
            $close = strpos($xml, '</w:' . $kind . '>', $open);
            $piece = substr($xml, $open, ($close === false ? strlen($xml) : $close) - $open);
            $from  = $close === false ? strlen($xml) : $close + 1;

            if ($kind === 'drawing') {
                if (str_contains($piece, '<a:blip') && preg_match('~<wp:extent\s+cx="(\d+)"~', $piece, $m) === 1) {
                    $widths[] = (int) round((int) $m[1] / self::EMU_PER_PX);
                }
            } elseif (str_contains($piece, '<v:imagedata')) {
                $widths[] = preg_match('~style="[^"]*?(?<![-\w])width:\s*(\d+(?:\.\d+)?)(pt|px|in)~', $piece, $m) === 1
                    ? (int) round((float) $m[1] * ['pt' => 96 / 72, 'px' => 1, 'in' => 96][$m[2]])
                    : 0;
            }
        }

        return $widths;
    }

    /**
     * Each picture PhpWord wrote, given the width Word shows it at — when the
     * pictures and the drawings pair up one for one. When they do not (a
     * picture PhpWord could not place, say), none is sized rather than some
     * wrongly: PhpWord's own widths are dropped either way.
     *
     * @param list<int> $widths
     */
    private static function apply_widths(string $html, array $widths): string
    {
        $matched = count($widths) > 0 && preg_match_all('~<img\b~i', $html) === count($widths);
        $n       = 0;

        return (string) (preg_replace_callback(
            '~<img\b([^>]*?)\sstyle="[^"]*"~i',
            static function (array $m) use ($widths, $matched, &$n): string {
                $width = $matched ? (($widths[$n] ?? 0) ?: null) : null;
                $n++;

                return '<img' . $m[1] . ($width ? ' style="width: ' . $width . 'px"' : '');
            },
            $html
        ) ?? $html);
    }

    /**
     * The width an <img> asks to be shown at, in pixels: style="width: Npx"
     * or width="N". A percentage or nothing is no size. Clamped to sense.
     */
    private static function shown_width(string $tag): ?int
    {
        $width = null;
        if (preg_match('~\sstyle\s*=\s*"([^"]*)"~i', $tag, $style) === 1
            && preg_match('~(?<![-\w])width\s*:\s*(\d+(?:\.\d+)?)px~i', $style[1], $m) === 1) {
            $width = (int) round((float) $m[1]);
        } elseif (preg_match('~\swidth\s*=\s*["\']?(\d+)(?![\d%])~i', $tag, $m) === 1) {
            $width = (int) $m[1];
        }

        return $width !== null && $width > 0 && $width <= 4000 ? $width : null;
    }

    /* ------------------------------------------------------------ pictures */

    /** What the site stores. A WebP is turned into a PNG first (uploads take no webp). */
    private const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'];

    /**
     * An <img src> by any quoting: "…", '…' or bare. No lazy run up to a
     * closing quote — on a data: URI of a megabyte that gives up at PCRE's
     * backtrack limit — just "everything that is not the closing quote".
     */
    private const IMG_PATTERN = '~<img\b[^>]*?\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))[^>]*>~i';

    /**
     * Every <img> whose source is a data: URI or (for an email) a cid: name in
     * $by_cid becomes <img src="krepo-import-img:N">. Its bytes go to the list,
     * once their real type, read from the bytes, is one we keep. Anything else
     * is removed and counted — and so is any <img> left over that does not
     * point at a lifted picture (one with srcset only, say), so nothing in the
     * article fetches from another server.
     *
     * @param array<string, string> $by_cid content id => bytes
     * @param ?\Closure $other fn(string $src): ?string — any other source (a web page's)
     * @return array{0: string, 1: list<array{bytes: string, mime: string, ext: string, width: ?int}>, 2: int}
     */
    private static function lift_images(string $html, array $by_cid, ?\Closure $other = null): array
    {
        $images  = [];
        $skipped = 0;

        $html = self::checked(preg_replace_callback(
            self::IMG_PATTERN,
            static function (array $m) use (&$images, &$skipped, $by_cid, $other): string {
                $raw   = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
                $src   = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $bytes = self::picture_bytes($src, $by_cid) ?? ($other !== null ? $other($src) : null);
                $image = $bytes !== null ? self::keepable($bytes) : null;

                if ($image === null) {
                    $skipped++;

                    return '';
                }

                $image['width'] = self::shown_width($m[0]);
                $images[]       = $image;

                return '<img src="' . self::IMAGE_TOKEN . (count($images) - 1) . '" alt="">';
            },
            $html
        ), 'the pictures');

        //the backstop: an <img> the pattern did not take is not one of ours
        $html = self::checked(preg_replace_callback(
            '~<img\b[^>]*>~i',
            static function (array $m) use (&$skipped): string {
                if (preg_match('~^<img src="' . preg_quote(self::IMAGE_TOKEN, '~') . '\d+" alt="">$~', $m[0])) {
                    return $m[0];
                }
                $skipped++;

                return '';
            },
            $html
        ), 'the pictures');

        return [$html, $images, $skipped];
    }

    /** @param array<string, string> $by_cid */
    private static function picture_bytes(string $src, array $by_cid): ?string
    {
        if (preg_match('~^data:[^;,]{1,100};base64,~i', $src) === 1) {
            $data  = substr($src, strpos($src, ',') + 1);
            $bytes = base64_decode(str_replace([' ', "\t", "\r", "\n"], '', $data), true);

            return $bytes === false || $bytes === '' ? null : $bytes;
        }
        if (strncasecmp($src, 'cid:', 4) === 0) {
            return $by_cid[trim(substr($src, 4), '<> ')] ?? null;
        }

        return null;
    }

    /**
     * The picture as stored, when its bytes are a type we keep: a WebP GD can
     * read becomes a PNG.
     *
     * @return array{bytes: string, mime: string, ext: string}|null
     */
    private static function keepable(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';

        if ($mime === 'image/webp') {
            $gd = function_exists('imagecreatefromwebp') ? @imagecreatefromstring($bytes) : false;
            if ($gd === false) {
                return null;
            }
            imagesavealpha($gd, true);
            ob_start();
            $ok    = imagepng($gd);
            $bytes = (string) ob_get_clean();
            if (!$ok || $bytes === '') {
                return null;
            }
            $mime = 'image/png';
        }

        return isset(self::IMAGE_TYPES[$mime])
            ? ['bytes' => $bytes, 'mime' => $mime, 'ext' => self::IMAGE_TYPES[$mime]]
            : null;
    }
}
