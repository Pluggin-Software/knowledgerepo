<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

/**
 * RTF to simple HTML (Knowledge Repo 3.14.0): paragraphs, line breaks, bold,
 * italic, underline and bullet lists, the way TextEdit and Word write them.
 *
 * PhpWord's RTF reader was used first and lost nearly everything: it ran every
 * paragraph together (TextEdit ends a line with "\" + newline), dropped lists,
 * doubled font sizes and printed TextEdit's list marker as text ("disc;;").
 * RTF is a small token language, so this reads it directly: groups {}, control
 * words \word-12, control symbols \' \{ \} \\ \* and text. Header tables,
 * list definitions, pictures and anything marked \* are skipped; sizes, fonts
 * and colours are not carried over (the editor's styles apply).
 *
 * The output is NOT yet safe HTML in the importer's sense — it only ever holds
 * these tags and escaped text, but the caller still runs SafeHtml::rich().
 */
final class RtfReader
{
    /** Destinations whose content is never text. */
    private const SKIP = [
        'fonttbl', 'colortbl', 'stylesheet', 'info', 'listtable', 'listoverridetable',
        'header', 'headerl', 'headerr', 'headerf', 'footer', 'footerl', 'footerr', 'footerf',
        'footnote', 'annotation', 'themedata', 'colorschememapping', 'datastore', 'latentstyles',
        'rsidtbl', 'generator', 'xmlnstbl', 'listtext', 'pntext', 'pntxta', 'pntxtb', 'fldinst',
        'object', 'pict', 'nonshppict', 'bkmkstart', 'bkmkend', 'revtbl', 'mmathPr',
    ];

    /** Control words that stand for one character. */
    private const CHARS = [
        'emdash' => "\u{2014}", 'endash' => "\u{2013}", 'bullet' => "\u{2022}",
        'lquote' => "\u{2018}", 'rquote' => "\u{2019}", 'ldblquote' => "\u{201C}", 'rdblquote' => "\u{201D}",
        'tab' => ' ', 'cell' => ' ', 'emspace' => ' ', 'enspace' => ' ', 'qmspace' => ' ',
    ];

    private string $rtf;
    private int $pos = 0;
    private int $len;

    /** @var array{skip: bool, b: bool, i: bool, u: bool, uc: int, nonshp: bool} the current group's state */
    private array $state = ['skip' => false, 'b' => false, 'i' => false, 'u' => false, 'uc' => 1, 'nonshp' => false];

    /** @var list<array> the enclosing groups' states */
    private array $stack = [];

    /** Characters still to drop after a \u (its fallback). */
    private int $fallback = 0;

    private string $codepage = 'Windows-1252';

    /** Is the paragraph being read a list item? Reset by \pard. */
    private bool $in_list = false;

    /** @var list<array{0: string, 1: bool, 2: bool, 3: bool}> runs of the paragraph being read: text, b, i, u */
    private array $runs = [];

    /** @var list<array{list: bool, html: string}> */
    private array $paragraphs = [];

    private int $pictures = 0;

    public function __construct(string $rtf)
    {
        $this->rtf = $rtf;
        $this->len = strlen($rtf);
        $this->read();
    }

    public static function to_html(string $rtf): string
    {
        return (new self($rtf))->html();
    }

    public function skipped_pictures(): int
    {
        return $this->pictures;
    }

    /** Paragraphs as <p>, runs of list items as one <ul>; empty paragraphs dropped. */
    public function html(): string
    {
        $html = '';
        $open = false;

        foreach ($this->paragraphs as $p) {
            if ($p['list'] && !$open) {
                $html .= '<ul>';
                $open = true;
            } elseif (!$p['list'] && $open) {
                $html .= '</ul>';
                $open = false;
            }
            $html .= $p['list'] ? '<li>' . $p['html'] . '</li>' : '<p>' . $p['html'] . '</p>';
        }

        return $html . ($open ? '</ul>' : '');
    }

    private function read(): void
    {
        while ($this->pos < $this->len) {
            $c = $this->rtf[$this->pos++];

            if ($c === '{') {
                $this->stack[] = $this->state;
            } elseif ($c === '}') {
                $this->state = array_pop($this->stack) ?? $this->state;
            } elseif ($c === '\\') {
                $this->control();
            } elseif ($c !== "\r" && $c !== "\n") {
                $this->text($c === "\t" ? ' ' : $c);
            }
        }

        $this->end_paragraph();
    }

    /** After a backslash: a symbol, or a word with an optional number. */
    private function control(): void
    {
        $c = $this->rtf[$this->pos] ?? '';

        if ($c === '') {
            return;
        }
        if (!ctype_alpha($c)) {
            $this->pos++;
            match ($c) {
                '\\', '{', '}' => $this->text($c),
                "'"            => $this->hex(),
                '*'            => $this->state['skip'] = true,
                "\n", "\r"     => $this->end_paragraph(),
                '~'            => $this->text("\u{A0}"),
                '_'            => $this->text('-'),
                default        => null,
            };

            return;
        }

        preg_match('/\G([a-zA-Z]{1,32})(-?\d{1,10})? ?/', $this->rtf, $m, 0, $this->pos);
        $this->pos += strlen($m[0]);
        $this->word($m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null);
    }

    private function word(string $word, ?int $param): void
    {
        //inside a skipped group nothing but nested pictures matters: a \ls in
        //the list table must not make the paragraph being read a list item
        if ($this->state['skip']) {
            return;
        }

        if (in_array($word, self::SKIP, true)) {
            if ($word === 'pict' && !$this->state['nonshp']) {
                $this->pictures++;
            }
            if ($word === 'nonshppict') {
                $this->state['nonshp'] = true;
            }
            $this->state['skip'] = true;

            return;
        }

        if (isset(self::CHARS[$word])) {
            $this->text(self::CHARS[$word]);

            return;
        }

        switch ($word) {
            case 'par':
            case 'row':
                $this->end_paragraph();
                break;
            case 'line':
                $this->runs[] = ["\n", false, false, false];
                break;
            case 'pard':
                $this->in_list = false;
                break;
            case 'ls':
            case 'pnlvlblt':
                $this->in_list = $word === 'pnlvlblt' || (int) $param > 0;
                break;
            case 'plain':
                $this->state['b'] = $this->state['i'] = $this->state['u'] = false;
                break;
            case 'b':
            case 'i':
                $this->state[$word] = $param !== 0;
                break;
            case 'ul':
                $this->state['u'] = $param !== 0;
                break;
            case 'ulnone':
                $this->state['u'] = false;
                break;
            case 'uc':
                $this->state['uc'] = max(0, (int) $param);
                break;
            case 'u':
                $code = (int) $param;
                $this->text(mb_chr($code < 0 ? $code + 65536 : $code, 'UTF-8') ?: '');
                $this->fallback = $this->state['uc'];
                break;
            case 'ansicpg':
                $this->codepage = in_array('CP' . (int) $param, mb_list_encodings(), true) ? 'CP' . (int) $param : 'Windows-1252';
                break;
        }
    }

    /** \'hh: one byte in the document's code page. */
    private function hex(): void
    {
        $hex = substr($this->rtf, $this->pos, 2);
        $this->pos += 2;

        if (ctype_xdigit($hex)) {
            $this->text((string) mb_convert_encoding(chr((int) hexdec($hex)), 'UTF-8', $this->codepage));
        }
    }

    private function text(string $s): void
    {
        if ($this->state['skip']) {
            return;
        }
        if ($this->fallback > 0) {
            $this->fallback--;

            return;
        }

        //one run per stretch of same-styled text, so a character written as
        //raw multi-byte UTF-8 is never split into separate (invalid) bytes
        $last = count($this->runs) - 1;
        $style = [$this->state['b'], $this->state['i'], $this->state['u']];
        if ($last >= 0 && $this->runs[$last][0] !== "\n" && array_slice($this->runs[$last], 1) === $style) {
            $this->runs[$last][0] .= $s;

            return;
        }

        $this->runs[] = [$s, ...$style];
    }

    /** Raw 8-bit text is the document's code page unless it is already valid UTF-8. */
    private function decoded(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', $this->codepage);
    }

    private function end_paragraph(): void
    {
        $html  = '';
        $style = [false, false, false];
        $open  = static fn(array $s): string => ($s[0] ? '<strong>' : '') . ($s[1] ? '<em>' : '') . ($s[2] ? '<u>' : '');
        $close = static fn(array $s): string => ($s[2] ? '</u>' : '') . ($s[1] ? '</em>' : '') . ($s[0] ? '</strong>' : '');

        foreach ($this->runs as [$text, $b, $i, $u]) {
            if ($text === "\n") {
                $html .= $close($style) . '<br>' . $open($style);
                continue;
            }
            if ([$b, $i, $u] !== $style) {
                $html .= $close($style) . $open([$b, $i, $u]);
                $style = [$b, $i, $u];
            }
            $html .= htmlspecialchars($this->decoded($text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        $html .= $close($style);
        $this->runs = [];

        $html = trim((string) preg_replace('~<(strong|em|u)></\1>~', '', $html));

        if (trim(strip_tags(str_replace('<br>', '', $html))) !== '') {
            $this->paragraphs[] = ['list' => $this->in_list, 'html' => $html];
        }
    }
}
