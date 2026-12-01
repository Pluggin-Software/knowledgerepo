<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

/**
 * Pages of placed text and pictures as an article's HTML (Knowledge Repo
 * 3.14.0). A PDF holds no paragraphs, only text drawn at positions, so the
 * reading is rebuilt from geometry alone (never from drawing order, which
 * Pages, Keynote and InDesign do not keep in reading order):
 *
 *  1. Lines. Pieces at one height make a row; a row splits into segments
 *     where the gap is wider than 1.5 em (two columns, a table's cells), but
 *     never just after a bullet or an item's number. Inside a segment a
 *     space goes in where the gap is wider than a space.
 *  2. Furniture. A page number alone (or "Page n of m") in the top or bottom
 *     8% of a page goes, as does a line there that repeats, numbers aside,
 *     on at least half the pages; a picture repeated there is kept once.
 *  3. Tables. (A table carried over a page, its heading repeated, is one.)
 *     Two or more rows whose cells line up in the same columns, set
 *     in one size (a heading row may differ), standing further apart than
 *     the page's lines of text, are a table. Two columns of long running
 *     text are not.
 *  4. Reading order: an XY-cut, in PdfReadingOrder (its rules are there):
 *     bands, columns sharing a gutter read one after the other, pictures
 *     beside text read after it when to its right.
 *  5. Paragraphs, in each column (a leaf of the cut), measured against that
 *     column's own right edge: lines join until the gap is wider than the
 *     page's usual line spacing, the size changes (by ratio: a link set a
 *     touch larger does not split one), the left edge moves, an item starts,
 *     or a line ends a sentence well short of the edge or stops short of
 *     the column — unless the next line starts in lower case, or hangs in
 *     an item's indent, which always continues.
 *  6. Across pages and columns, a paragraph that ends mid-sentence carries on
 *     into one that starts in lower case.
 *  7. Lists: bullets (• and its kin, Word's private-use bullets, a "-" that
 *     starts a block) make <ul>; "1." items make <ol>, with start= when the
 *     first is not 1. "A." and "I." stay text, and may be headings.
 *  8. Headings: the body is the size most characters are set in; a short line
 *     clearly larger, or larger and bold, is a heading, the largest h2; so
 *     is a short line in capitals standing alone, larger than the body or
 *     bold (two words or more) at its size.
 *  9. Links: text inside a /Link annotation's rectangle is linked to it; a
 *     bare URL or email address in the text is linked too.
 *
 * Pure and static, so the rules can be tested on pieces made by hand.
 */
final class PdfLayout
{
    /** Characters a bullet line may start with. */
    private const BULLETS = '•·▪◦‣●○■□–\-*';

    /** A row splits into segments at a gap wider than this many ems. */
    private const SEGMENT_GAP = 1.5;

    /** The share of a page, top and bottom, where its furniture lives. */
    private const FURNITURE_BAND = 0.08;

    /**
     * Pieces of text one page may hold, and so lines (a line is one piece at
     * least): far more than any page of an article, and few enough that the
     * layout stays in bounded memory. Past it, the rest of the page goes.
     */
    public const MAX_PAGE_PIECES = 20_000;

    public const PAGE_CUT_NOTE = 'a page held more text than an article could: the rest of it was left out';

    /**
     * @param list<list<array>|array{items: list<array>, width?: float, height?: float, links?: list<array>}> $pages
     *        each page a list of pieces (text: text, x, y, size, bold, italic, w?, href?; or a picture:
     *        image, box [x0 y0 x1 y1] or y), or that list as 'items' with the page's size and links
     * @param ?list<string> $notes what could not be done, for the author (a page cut short)
     */
    public static function html(array $pages, ?int &$text_chars = 0, ?array &$notes = null): string
    {
        $text_chars = 0;
        $notes      = [];

        //lines and pictures of every page first: furniture is judged across pages
        $prepared = [];
        foreach ($pages as $page) {
            $page       = isset($page['items']) ? $page : ['items' => $page];
            $width      = (float) ($page['width'] ?? 612.0);
            $height     = (float) ($page['height'] ?? 792.0);
            $items      = self::cut_page($page['items'], $notes);
            $items      = self::linked($items, $page['links'] ?? []);
            $prepared[] = ['width' => $width, 'height' => $height, 'elements' => self::elements($items, $width)];
        }
        $prepared = self::without_furniture($prepared);

        $blocks = [];
        foreach ($prepared as $i => $page) {
            $page_blocks = self::page_blocks($page);
            foreach ($page_blocks as $j => $block) {
                $block['starts_part'] = $j === 0 || ($block['leaf'] ?? 0) !== ($page_blocks[$j - 1]['leaf'] ?? 0);
                $block['page']        = $i;
                $blocks[]             = $block;
            }
        }
        $blocks = self::tables_carried_on(self::joined_across($blocks));

        //the body is the size most characters are set in; clearly larger
        //short lines are headings, ranked largest first
        $by_size = [];
        foreach ($blocks as $block) {
            if ($block['kind'] === 'text') {
                $chars         = mb_strlen($block['plain']);
                $text_chars   += $chars;
                $key           = (string) (round($block['size'] * 2) / 2);
                $by_size[$key] = ($by_size[$key] ?? 0) + $chars;
            } elseif ($block['kind'] === 'table') {
                $text_chars += $block['chars'];
            }
        }
        arsort($by_size);
        $body     = (float) (array_key_first($by_size) ?? 12);
        $headings = [];
        foreach ($blocks as $block) {
            if (self::is_heading($block, $body)) {
                $headings[(string) (round($block['size'] * 2) / 2)] = true;
            }
        }
        $levels = array_keys($headings);
        rsort($levels, SORT_NUMERIC);
        $level_of = [];
        foreach ($levels as $i => $size) {
            $level_of[(string) $size] = min(4, 2 + $i);
        }

        //A list's item stays open until the next item, so a picture between
        //two items of one list (a step's screenshot) goes inside the item
        //it follows, and the steps stay one list. A marker set further in
        //than the open item's starts a list inside it.
        $html  = '';
        $stack = [];     //open lists, outermost first: kind, x0 of their markers, next number, open item
        $count = count($blocks);
        $close = static function () use (&$stack): string {
            $level = array_pop($stack);

            return "</li></{$level['kind']}>";
        };
        foreach ($blocks as $n => $block) {
            $heading = self::is_heading($block, $body);
            $kind    = !$heading && $block['kind'] === 'text' ? $block['list'] : null;
            $top     = $stack === [] ? null : $stack[count($stack) - 1];

            if ($kind === null && $top !== null) {
                //a picture after an item, on its page with no text between, is
                //the item's (a step's screenshot), whether or not the list goes
                //on; so is a paragraph set in the item's indent ("Proceed to step 7")
                $item = $top['item'];
                if (($block['page'] ?? 0) === ($item['page'] ?? 0)) {
                    if ($block['kind'] === 'image' && !self::icon_beside($block, $blocks[$n + 1] ?? null)) {
                        $html .= self::picture_html($block);
                        continue;
                    }
                    if (!$heading && $block['kind'] === 'text' && !$block['item'] && self::in_indent($block, $item)) {
                        $html .= '<p>' . $block['html'] . '</p>';
                        continue;
                    }
                }
                if ($block['kind'] === 'image' && self::list_goes_on($blocks, $n + 1, $count, $top['kind'], $top['next'], $body)) {
                    $html .= self::picture_html($block);
                    continue;
                }
                while ($stack !== []) {
                    $html .= $close();
                }
            }

            if ($kind !== null) {
                $x0   = (float) ($block['x0'] ?? 0.0);
                $step = 0.5 * $block['size'];
                while ($stack !== [] && $x0 < $stack[count($stack) - 1]['x0'] - $step) {
                    $html .= $close();
                }
                $top    = $stack === [] ? null : $stack[count($stack) - 1];
                $nested = $top !== null && $x0 > $top['x0'] + $step;
                $same   = $top !== null && !$nested && $top['kind'] === $kind && ($kind !== 'ol' || $block['number'] === $top['next']);
                if ($top !== null && !$nested && !$same) {
                    $html .= $close();
                }
                if ($same) {
                    $html .= '</li>';
                } else {
                    $html   .= $kind === 'ol' && $block['number'] !== 1 ? '<ol start="' . $block['number'] . '">' : "<{$kind}>";
                    $stack[] = ['kind' => $kind, 'x0' => $x0, 'next' => 0, 'item' => null];
                }
                $last                  = count($stack) - 1;
                $stack[$last]['next']  = $kind === 'ol' ? $block['number'] + 1 : 0;
                $stack[$last]['item']  = $block;
                $html                 .= '<li>' . $block['html'];
                continue;
            }

            if ($block['kind'] === 'image') {
                $html .= self::picture_html($block);
            } elseif ($block['kind'] === 'table') {
                $html .= $block['html'];
            } elseif ($heading) {
                $h     = $level_of[(string) (round($block['size'] * 2) / 2)] ?? 3;
                $html .= "<h{$h}>" . $block['html_plain'] . "</h{$h}>";
            } else {
                $html .= '<p>' . $block['html'] . '</p>';
            }
        }
        while ($stack !== []) {
            $html .= $close();
        }

        return $html;
    }

    /** A page's pieces, the text ones no more than MAX_PAGE_PIECES (in the order drawn). */
    private static function cut_page(array $items, array &$notes): array
    {
        if (count($items) <= self::MAX_PAGE_PIECES) {
            return $items;
        }
        $out  = [];
        $text = 0;
        foreach ($items as $item) {
            if (!isset($item['image']) && ++$text > self::MAX_PAGE_PIECES) {
                continue;
            }
            $out[] = $item;
        }
        if ($text > self::MAX_PAGE_PIECES && !in_array(self::PAGE_CUT_NOTE, $notes, true)) {
            $notes[] = self::PAGE_CUT_NOTE;
        }

        return $out;
    }

    /** An icon: a picture under 36 points (48 px) both ways. */
    private const ICON_PT = 36.0;

    /**
     * A small picture with the next block set beside it, to its right and
     * level with it (a callout's icon and its text): it belongs to that text,
     * not to the list item before it.
     */
    private static function icon_beside(array $picture, ?array $next): bool
    {
        if ($next === null || $next['kind'] !== 'text' || ($next['page'] ?? 0) !== ($picture['page'] ?? 0) || !isset($next['top'], $picture['box'])) {
            return false;
        }
        [$x0, $y0, $x1, $y1] = $picture['box'];

        return $x1 - $x0 < self::ICON_PT && $y1 - $y0 < self::ICON_PT
            && $next['x0'] >= $x1 - 1 && $next['x0'] - $x1 < self::ICON_PT
            && $next['top'] > $y0 && $next['top'] - $next['size'] < $y1;
    }

    /** A paragraph set in an item's indent: right of its marker, where its text (or its wrapped lines) start. */
    private static function in_indent(array $block, array $item): bool
    {
        $size = $item['size'];
        $text = $item['indent'] ?? null;
        if ($text !== null && abs($block['x0'] - $text) <= 0.6 * $size) {
            return true;
        }

        return $block['x0'] > $item['x0'] + 0.5 * $size && $block['x0'] < $item['x0'] + 3 * $size;
    }

    /** A picture's token, with the width this placement is drawn at (CSS pixels) when it says. */
    private static function picture_html(array $block): string
    {
        $width = (int) ($block['width'] ?? 0);

        return '<p><img src="' . Importer::IMAGE_TOKEN . $block['image'] . '" alt=""' . ($width > 0 ? ' width="' . $width . '"' : '') . '></p>';
    }

    /** After pictures, does the list carry on with its next item? */
    private static function list_goes_on(array $blocks, int $from, int $count, string $list, int $next, float $body): bool
    {
        for ($k = $from; $k < $count; $k++) {
            $b = $blocks[$k];
            if ($b['kind'] === 'image') {
                continue;
            }

            return $b['kind'] === 'text' && !self::is_heading($b, $body) && $b['list'] === $list
                && ($list !== 'ol' || $b['number'] === $next);
        }

        return false;
    }

    /**
     * Short, not a bullet item, and either clearly larger than the body or
     * larger and bold. A slightly larger plain line (an address block on a
     * receipt) is not a heading; nor is any table cell.
     */
    private static function is_heading(array $block, float $body): bool
    {
        if ($block['kind'] !== 'text' || $block['list'] === 'ul' || self::is_amount($block['plain']) || str_word_count($block['plain']) > 20) {
            return false;
        }
        //a short line in capitals, standing alone, larger than the body or
        //bold at its size: a section head ("BACKGROUND", "CRITERIA FOR SELECTION")
        $caps = preg_match('~\p{Lu}~u', $block['plain']) === 1 && preg_match('~\p{Ll}~u', $block['plain']) !== 1
            && ($block['lines_count'] ?? 1) === 1 && str_word_count($block['plain']) <= 8;

        return $block['size'] >= $body * 1.4
            || ($block['size'] >= $body * 1.15 && ($block['bold'] || $caps))
            || ($caps && $block['bold'] && $block['size'] >= $body * 0.95 && str_word_count($block['plain']) >= 2);
    }

    /* -------------------------------------------------------- links */

    /** Pieces inside a link's rectangle carry its address. */
    private static function linked(array $items, array $links): array
    {
        if ($links === []) {
            return $items;
        }
        foreach ($items as &$item) {
            if (isset($item['image']) || isset($item['href'])) {
                continue;
            }
            $w  = $item['w'] ?? $item['size'] * self::em_width($item['text']);
            $cx = $item['x'] + $w / 2;
            $cy = $item['y'] + $item['size'] * 0.3;
            foreach ($links as $link) {
                [$x0, $y0, $x1, $y1] = $link['rect'];
                if ($cx >= $x0 - 1 && $cx <= $x1 + 1 && $cy >= $y0 - 2 && $cy <= $y1 + 2) {
                    $item['href'] = $link['href'];
                    break;
                }
            }
        }
        unset($item);

        return $items;
    }

    /* ---------------------------------------------- lines, segments */

    /**
     * A page's pieces as elements: text segments (each a line, with its box)
     * and pictures (with theirs).
     *
     * @return list<array>
     */
    private static function elements(array $items, float $page_width): array
    {
        $pieces   = [];
        $elements = [];
        foreach ($items as $item) {
            if (isset($item['image'])) {
                $box        = $item['box'] ?? [0.0, (float) $item['y'] - 1, 1.0, (float) $item['y']];
                $elements[] = ['kind' => 'image', 'image' => $item['image'], 'width' => $item['width'] ?? null, 'box' => $box, 'x0' => $box[0], 'x1' => $box[2], 'top' => $box[3], 'bottom' => $box[1], 'y' => $box[3]];
            } elseif (($item['text'] ?? '') !== '') {
                $pieces[] = $item;
            }
        }

        foreach (self::rows($pieces) as $row) {
            foreach (self::segments($row) as $segment) {
                $line = self::close_line($segment);
                if (preg_replace('~[\s\x{00A0}]+~u', '', $line['plain']) !== '') {
                    $elements[] = $line;
                }
            }
        }

        return $elements;
    }

    /**
     * Pieces at one height, left to right. A piece drawn twice in one place
     * (fake bold, a shadow) counts once.
     *
     * @return list<list<array>>
     */
    private static function rows(array $pieces): array
    {
        //stable: pieces at one height keep the order they were drawn in
        $order = array_keys($pieces);
        usort($order, static fn(int $a, int $b): int => [-round($pieces[$a]['y'], 1), $a] <=> [-round($pieces[$b]['y'], 1), $b]);

        $rows = [];
        $row  = null;
        foreach ($order as $k) {
            $piece = $pieces[$k];
            if ($row !== null && abs($piece['y'] - $row['y']) <= 0.4 * max($piece['size'], $row['size'])) {
                $row['pieces'][] = $piece;
                continue;
            }
            if ($row !== null) {
                $rows[] = $row['pieces'];
            }
            $row = ['y' => $piece['y'], 'size' => $piece['size'], 'pieces' => [$piece]];
        }
        if ($row !== null) {
            $rows[] = $row['pieces'];
        }

        foreach ($rows as &$r) {
            //left to right; pieces with no x of their own (all 0) keep their order
            $keys = array_keys($r);
            usort($keys, static fn(int $a, int $b): int => [$r[$a]['x'], $a] <=> [$r[$b]['x'], $b]);
            $sorted = [];
            foreach ($keys as $k) {
                $p    = $r[$k];
                $last = $sorted[count($sorted) - 1] ?? null;
                if ($last !== null && $last['text'] === $p['text'] && abs($last['x'] - $p['x']) < 1 && abs($last['y'] - $p['y']) < 1) {
                    continue;
                }
                $sorted[] = $p;
            }
            $r = $sorted;
        }
        unset($r);

        return $rows;
    }

    /** Where a piece ends: its exact width, or an estimate from its letters. */
    private static function piece_end(array $p): float
    {
        return $p['x'] + ($p['w'] ?? $p['size'] * self::em_width($p['text']) * 0.95);
    }

    /**
     * A row cut where the gap is wider than 1.5 em: columns side by side, a
     * table's cells. Never just after a bullet or an item's number, whose
     * text may stand well off it.
     *
     * @return list<list<array>>
     */
    private static function segments(array $row): array
    {
        $out     = [];
        $current = [];
        $end     = null;
        foreach ($row as $piece) {
            $blank = trim($piece['text'], " \u{00A0}") === '';
            if ($current !== [] && $end !== null && !$blank
                && $piece['x'] - $end > self::SEGMENT_GAP * $piece['size']
                && !self::is_marker(trim(implode('', array_column($current, 'text'))))) {
                $out[]   = $current;
                $current = [];
            }
            $current[] = $piece;
            if (!$blank) {
                $end = max($end ?? -INF, self::piece_end($piece));
            }
        }
        if ($current !== []) {
            $out[] = $current;
        }

        return $out;
    }

    /** A bullet or an item's number on its own ("•", "1.", "a)"). */
    private static function is_marker(string $text): bool
    {
        return preg_match('~^([' . self::BULLETS . ']|[\x{F000}-\x{F0FF}]|\d{1,3}[.)]|[a-zA-Z][.)])$~u', $text) === 1;
    }

    /**
     * Relative widths of characters in an em, close to the common text faces:
     * enough to tell a word's end from a gap between words when the font
     * gives no widths of its own.
     */
    private static function em_width(string $text): float
    {
        $w = 0.0;
        foreach (mb_str_split($text) as $c) {
            $w += match (true) {
                str_contains("iljtfrI.,;:'!|()[] ", $c) => 0.3,
                str_contains('mwMW', $c)                => 0.85,
                ctype_upper($c)                         => 0.68,
                ctype_digit($c)                         => 0.55,
                default                                 => 0.5,
            };
        }

        return $w;
    }

    /** A segment's pieces as one line: its runs, plain text, box and what kind of line it is. */
    private static function close_line(array $pieces): array
    {
        //Where a piece ends: its exact width when the font gave one, else its
        //em width times this line's own scale, measured from its pieces —
        //most neighbours on a line are parts of one word, so the median of
        //(distance to the next piece / em width) is the line's real scale
        $size0  = $pieces[0]['size'];
        $scales = [];
        for ($i = 1, $n = count($pieces); $i < $n; $i++) {
            $em = self::em_width($pieces[$i - 1]['text']);
            $dx = $pieces[$i]['x'] - $pieces[$i - 1]['x'];
            if ($em > 0 && $dx > 0 && ($pieces[$i - 1]['w'] ?? null) === null) {
                $scales[] = $dx / $em;
            }
        }
        sort($scales);
        $scale = count($scales) >= 3 ? $scales[intdiv(count($scales), 2)] : $size0;
        $scale = min(max($scale, 0.8 * $size0), 1.3 * $size0);
        $width = static fn(array $p): float => $p['w'] ?? $scale * self::em_width($p['text']);

        //Letter-spaced text drawn a letter at a time ("P R O P O S A L"): its
        //letters stand apart by more than a space's worth, so the line's own
        //usual gap between letters sets the bar for a space instead
        $tracking = 0.0;
        $singles  = count(array_filter($pieces, static fn(array $p): bool => mb_strlen($p['text']) === 1));
        if (count($pieces) >= 4 && $singles >= 0.7 * count($pieces)) {
            $gaps = [];
            for ($i = 1, $n = count($pieces); $i < $n; $i++) {
                $a = $pieces[$i - 1];
                $b = $pieces[$i];
                if (($a['w'] ?? null) !== null && trim($a['text']) !== '' && trim($b['text']) !== '') {
                    $gaps[] = $b['x'] - ($a['x'] + $a['w']);
                }
            }
            sort($gaps);
            if (count($gaps) >= 3) {
                $tracking = max(0.0, $gaps[intdiv(count($gaps), 2)]);
            }
        }

        $runs        = [];
        $size_weight = 0.0;
        $chars_total = 0;
        $x0          = null;
        $x1          = null;
        foreach ($pieces as $i => $piece) {
            $text = $piece['text'];
            if ($i > 0) {
                $prev   = $pieces[$i - 1];
                $gap    = $piece['x'] - ($prev['x'] + $width($prev));
                $spaced = preg_match('~\s$~u', $prev['text']) === 1 || preg_match('~^\s~u', $text) === 1;
                //a space is about a quarter of an em; exact widths can take a finer test
                $limit = max((($prev['w'] ?? null) !== null ? 0.12 : 0.2) * $piece['size'], 2 * $tracking + 0.05 * $piece['size']);
                if (!$spaced && $gap > $limit) {
                    $text = ' ' . $text;
                }
            }
            $runs[] = [$text, (bool) $piece['bold'], (bool) $piece['italic'], $piece['href'] ?? null];
            $chars  = mb_strlen(trim($piece['text']));
            if ($chars > 0) {
                $x0 ??= $piece['x'];
                $x1   = max($x1 ?? -INF, $piece['x'] + $width($piece));
            }
            $size_weight += $piece['size'] * $chars;
            $chars_total += $chars;
        }

        //Word's private-use bullets (Symbol and Wingdings) read as bullets
        if ($runs !== []) {
            $runs[0][0] = (string) preg_replace('~^(\s*)[\x{F000}-\x{F0FF}]~u', '$1•', ltrim($runs[0][0]));
        }

        $plain = trim(implode('', array_column($runs, 0)));
        $size  = $chars_total > 0 ? $size_weight / $chars_total : $size0;
        $y     = $pieces[0]['y'];
        $first = $pieces[0];

        $bullet   = preg_match('~^[' . self::BULLETS . ']\s*\S~u', $plain) === 1 && preg_match('~^[-*–][^\s]~u', $plain) !== 1;
        $dash     = $bullet && preg_match('~^[-*–]~u', $plain) === 1;
        $number   = preg_match('~^(\d{1,3})[.)]\s+\S~u', $plain, $m) === 1 ? (int) $m[1] : null;
        $lettered = preg_match('~^([a-zA-Z]|[ivxIVX]{1,4})[.)]\s+\S~u', $plain) === 1;

        return [
            'kind'     => 'text',
            'runs'     => $runs,
            'plain'    => $plain,
            'x0'       => $x0 ?? $first['x'],
            'x1'       => $x1 ?? $first['x'],
            'y'        => $y,
            'top'      => $y + 0.75 * $size,
            'bottom'   => $y - 0.2 * $size,
            'size'     => $size,
            'bold'     => $chars_total > 0 && self::bold_share($runs) >= 0.8,
            'bullet'   => $bullet,
            'dash'     => $dash,
            'number'   => $number,
            'item'     => $bullet || $number !== null || $lettered,
        ];
    }

    private static function bold_share(array $runs): float
    {
        $chars = 0;
        $bold  = 0;
        foreach ($runs as [$text, $b]) {
            $n      = mb_strlen((string) preg_replace('~\s+~u', '', $text));
            $chars += $n;
            $bold  += $b ? $n : 0;
        }

        return $chars > 0 ? $bold / $chars : 0.0;
    }

    /* ----------------------------------------------------- furniture */

    /**
     * Page numbers and running heads and feet, taken out: a lone number (or
     * "Page n of m") in a page's top or bottom 8%, and any line there that
     * repeats, digits aside, on at least half the pages (two at least). A
     * picture repeated there (a logo) is kept on its first page only.
     */
    private static function without_furniture(array $pages): array
    {
        $in_band = static function (array $e, array $page): bool {
            $band = self::FURNITURE_BAND * $page['height'];

            return $e['bottom'] >= $page['height'] - $band || $e['top'] <= $band;
        };
        $key = static fn(array $e): string => $e['kind'] === 'image'
            ? 'img:' . $e['image']
            : 'txt:' . mb_strtolower((string) preg_replace('~\d+~u', '#', preg_replace('~\s+~u', ' ', $e['plain'])));

        $seen = [];
        foreach ($pages as $page) {
            $here = [];
            foreach ($page['elements'] as $e) {
                if ($in_band($e, $page)) {
                    $here[$key($e)] = true;
                }
            }
            foreach (array_keys($here) as $k) {
                $seen[$k] = ($seen[$k] ?? 0) + 1;
            }
        }
        $repeats = count($pages) >= 2 ? max(2, (int) ceil(count($pages) / 2)) : PHP_INT_MAX;

        $shown = [];
        foreach ($pages as &$page) {
            $page['elements'] = array_values(array_filter($page['elements'], static function (array $e) use ($page, $in_band, $key, $seen, $repeats, &$shown): bool {
                if (!$in_band($e, $page)) {
                    return true;
                }
                if ($e['kind'] === 'image') {
                    if (($seen[$key($e)] ?? 0) >= $repeats) {
                        if (isset($shown[$e['image']])) {
                            return false;
                        }
                        $shown[$e['image']] = true;
                    }

                    return true;
                }
                if (preg_match('~^(page\s+)?\d{1,4}(\s*(of|/)\s*\d{1,4})?$|^[-–]\s*\d{1,4}\s*[-–]$~iu', trim($e['plain'])) === 1) {
                    return false;
                }

                return ($seen[$key($e)] ?? 0) < $repeats;
            }));
        }
        unset($page);

        return $pages;
    }

    /* --------------------------------------------------------- tables */

    /**
     * Rows of cells lined up in columns become one table element. A row is a
     * band of text (lines whose heights overlap, so a label centered beside
     * two lines is in their row) cut by clear gutters into two cells or more.
     * Consecutive rows (no more than 3 sizes apart) whose cells start, or
     * end, at the same columns, all set in one size, make a table; a single
     * cell right under a row, in one of its columns, is that cell's wrapped
     * line. Two columns of long running text side by side are not a table.
     *
     * @return list<array> the elements, with tables in place of their cells
     */
    private static function with_tables(array $elements): array
    {
        $texts = array_values(array_filter($elements, static fn(array $e): bool => $e['kind'] === 'text'));
        $other = array_values(array_filter($elements, static fn(array $e): bool => $e['kind'] !== 'text'));
        if (count($texts) < 3) {
            return $elements;
        }

        //rows: bands of text, each cut into cells at its gutters
        $rows = [];
        foreach (PdfReadingOrder::bands($texts) as $band) {
            $cells = [];
            $cuts  = PdfReadingOrder::gutters($band);
            foreach ($band as $e) {
                $k = 0;
                foreach ($cuts as [$g0]) {
                    if ($e['x0'] >= $g0) {
                        $k++;
                    }
                }
                $cells[$k][] = $e;
            }
            ksort($cells);
            $boxes = [];
            foreach ($cells as $lines) {
                usort($lines, static fn(array $a, array $b): int => [-$a['y'], $a['x0']] <=> [-$b['y'], $b['x0']]);
                $boxes[] = [
                    'lines' => $lines,
                    'x0'    => min(array_column($lines, 'x0')),
                    'x1'    => max(array_column($lines, 'x1')),
                    'size'  => $lines[0]['size'],
                ];
            }
            //a cell of running text at the row's edge, set in another size than
            //the rest of it and wider than the rest together (a note in small
            //print beside a column of totals), is not one of its cells
            $loose = [];
            if (count($boxes) >= 3) {
                $sizes = array_column($boxes, 'size');
                sort($sizes);
                $mid   = $sizes[intdiv(count($sizes), 2)];
                $kept  = [];
                $edge  = [0 => true, count($boxes) - 1 => true];
                $width = array_sum(array_map(static fn(array $b): float => $b['x1'] - $b['x0'], $boxes));
                foreach ($boxes as $k => $box) {
                    $own = $box['x1'] - $box['x0'];
                    if (isset($edge[$k]) && abs($box['size'] / $mid - 1) > 0.1 && $own > 1.5 * ($width - $own)
                        && mb_strlen(self::cell_text($box)) >= 20 && !self::is_amount(self::cell_text($box))) {
                        array_push($loose, ...$box['lines']);
                    } else {
                        $kept[] = $box;
                    }
                }
                $boxes = $kept;
            }
            $rows[] = ['cells' => $boxes, 'band' => $band, 'loose' => $loose, 'top' => max(array_column($band, 'top')), 'bottom' => min(array_column($band, 'bottom'))];
        }

        //the page's usual line pitch: a table's rows stand further apart than
        //lines of text (padding, rules), which is what tells two address
        //blocks side by side from a table
        $drops = [];
        $single = [];
        foreach ($rows as $row) {
            if (count($row['cells']) === 1) {
                array_push($single, ...$row['band']);
            }
        }
        $sorted = $single;
        usort($sorted, static fn(array $a, array $b): int => $b['y'] <=> $a['y']);
        for ($i = 1, $n = count($sorted); $i < $n; $i++) {
            $d = $sorted[$i - 1]['y'] - $sorted[$i]['y'];
            if ($d > 0.3 * $sorted[$i]['size'] && abs($sorted[$i]['x0'] - $sorted[$i - 1]['x0']) < 2 && abs($sorted[$i]['size'] / $sorted[$i - 1]['size'] - 1) < 0.15) {
                $drops[] = $d / $sorted[$i]['size'];
            }
        }
        sort($drops);
        $usual = $drops !== [] ? $drops[intdiv(count($drops), 4)] : 1.2;

        $used   = [];
        $tables = [];
        $n      = count($rows);
        for ($i = 0; $i < $n; $i++) {
            if (count($rows[$i]['cells']) < 2) {
                continue;
            }
            $anchors = array_map(static fn(array $c): array => [[$c['x0'], $c['x1']]], $rows[$i]['cells']);
            $size    = $rows[$i]['cells'][0]['size'];
            if (!self::same_size($rows[$i]['cells'], $size)) {
                continue;
            }
            $grid    = [];
            foreach ($rows[$i]['cells'] as $k => $c) {
                $grid[0][$k] = $c['lines'];
            }
            $members = [$i];
            $bottom  = $rows[$i]['bottom'];
            $full    = 1;
            $pitches = [];
            $last_y  = max(array_map(static fn(array $c): float => $c['lines'][0]['y'], $rows[$i]['cells']));

            for ($j = $i + 1; $j < $n; $j++) {
                $cells = $rows[$j]['cells'];
                $gap   = $bottom - $rows[$j]['top'];
                //a heading row may be set smaller or larger than the rows under it
                $tolerance = $full === 1 ? 0.6 : 0.15;
                $row_size  = $full === 1 ? $cells[0]['size'] : $size;
                if ($gap > 4 * max($size, $row_size) || !self::same_size($cells, $row_size, $tolerance) || !self::same_size([$cells[0]], $size, $tolerance)) {
                    break;
                }
                if ($full === 1 && count($cells) > 1) {
                    $size = $cells[0]['size'];
                }
                $placed = self::place_cells($cells, $anchors, $size);
                if ($placed === null) {
                    break;
                }
                if (count($cells) < count($anchors) && $gap <= 0.75 * $size) {
                    //wrapped lines of the cells above, close under them
                    $last = count($grid) - 1;
                    foreach ($placed as $k => $cell) {
                        $grid[$last][$k] = array_merge($grid[$last][$k] ?? [], $cell['lines']);
                    }
                } elseif (count($cells) === 1) {
                    break;
                } else {
                    $line = [];
                    foreach ($placed as $k => $cell) {
                        $line[$k]      = $cell['lines'];
                        $anchors[$k][] = [$cell['x0'], $cell['x1']];
                    }
                    $grid[]    = $line;
                    $full++;
                    $top_y     = max(array_map(static fn(array $c): float => $c['lines'][0]['y'], $cells));
                    $pitches[] = ($last_y - $top_y) / $size;
                    $last_y    = $top_y;
                }
                $members[] = $j;
                $bottom    = $rows[$j]['bottom'];
            }

            sort($pitches);
            $pitch = $pitches !== [] ? $pitches[intdiv(count($pitches), 2)] : 0.0;
            if ($full < 2 || self::running_text($grid, count($anchors)) || ($pitch < 1.12 * $usual && !self::figures_column($grid, count($anchors)))) {
                //its rows are no table's: none of them starts one either (linear, not quadratic)
                $i = max($members);
                continue;
            }

            //a heading row above, its cells centered over the columns
            $above = $i - 1;
            $cols  = count($rows[$above]['cells'] ?? []);
            $map   = $above >= 0 && !isset($used[$above]) && $cols >= 2 && $cols >= count($anchors) - 1 && $cols <= count($anchors)
                && $rows[$above]['bottom'] - $rows[$i]['top'] <= 2.5 * $size && self::same_size($rows[$above]['cells'], $size, 0.6)
                ? self::under_columns($rows[$above]['cells'], $grid, count($anchors)) : null;
            if ($map !== null) {
                $head = [];
                foreach ($rows[$above]['cells'] as $k => $c) {
                    $head[$map[$k]] = $c['lines'];
                }
                array_unshift($grid, $head);
                $members[] = $above;
            }

            foreach ($members as $m) {
                $used[$m] = true;
            }
            $tables[] = self::table_element($grid, count($anchors));
            $i        = max($members);
        }

        $out = $other;
        foreach ($rows as $i => $row) {
            if (!isset($used[$i])) {
                array_push($out, ...$row['band']);
            } else {
                array_push($out, ...$row['loose']);
            }
        }

        return array_merge($out, $tables);
    }

    /** Each cell's middle within its column, between the columns either side. */
    /**
     * Each cell's column, by where its middle falls between the columns' own
     * spans; null when two fall in one column or one falls in none. A
     * heading row may leave a column out (the row labels' own has none).
     *
     * @return ?array<int, int> cell index => column
     */
    private static function under_columns(array $cells, array $grid, int $columns): ?array
    {
        $spans = array_fill(0, $columns, [INF, -INF]);
        foreach ($grid as $row) {
            foreach ($row as $k => $lines) {
                foreach ($lines as $l) {
                    $spans[$k] = [min($spans[$k][0], $l['x0']), max($spans[$k][1], $l['x1'])];
                }
            }
        }
        $map  = [];
        $used = [];
        foreach ($cells as $i => $c) {
            $mid = ($c['x0'] + $c['x1']) / 2;
            $col = null;
            for ($k = 0; $k < $columns; $k++) {
                $from = $k === 0 ? -INF : $spans[$k - 1][1];
                $to   = $k === $columns - 1 ? INF : $spans[$k + 1][0];
                if ($mid > $from && $mid < $to && $spans[$k][0] !== INF) {
                    $col = $k;
                    break;
                }
            }
            if ($col === null || isset($used[$col])) {
                return null;
            }
            $used[$col] = true;
            $map[$i]    = $col;
        }

        return $map;
    }

    private static function same_size(array $cells, float $size, float $tolerance = 0.15): bool
    {
        foreach ($cells as $c) {
            //an amount may be set larger than its label ("BALANCE DUE  $0.00")
            if (abs($c['size'] / $size - 1) > $tolerance && !self::is_amount(self::cell_text($c))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Each cell's column: one whose cells so far it starts with, ends with
     * (a column set flush right) or is centered on (a heading over it),
     * each column used once. Null when a cell fits none.
     *
     * @return ?array<int, array>
     */
    private static function place_cells(array $cells, array $anchors, float $size): ?array
    {
        $out = [];
        foreach ($cells as $cell) {
            $found = null;
            foreach ($anchors as $k => $seen) {
                if (isset($out[$k])) {
                    continue;
                }
                foreach ($seen as [$a0, $a1]) {
                    if (abs($cell['x0'] - $a0) <= 0.8 * $size || abs($cell['x1'] - $a1) <= 0.8 * $size
                        || abs(($cell['x0'] + $cell['x1']) / 2 - ($a0 + $a1) / 2) <= 0.8 * $size) {
                        $found = $k;
                        break 2;
                    }
                }
            }
            if ($found === null) {
                return null;
            }
            $out[$found] = $cell;
        }
        ksort($out);

        return $out;
    }

    /** A number, an amount of money, a percentage or a date: what a figures column holds. */
    public static function is_amount(string $text): bool
    {
        $text = trim($text);

        return $text !== '' && preg_match('~^[-+(]?[$€£¥]?\s*[-+]?\d[\d.,]*\s*[%A-Z)]?$|^\d{1,4}[/.-]\d{1,2}[/.-]\d{1,4}$~u', $text) === 1;
    }

    private static function cell_text(array $cell): string
    {
        return implode(' ', array_map(static fn(array $l): string => $l['plain'], $cell['lines']));
    }

    /**
     * Labels beside their values (SUBTOTAL 1.00, TAX 0.00; Payment method
     * Online card payment): a table however tight its rows, when there are
     * three rows or more of one line a cell, and either the last column holds
     * only figures, or there are two columns and the first holds only short
     * labels (three words at most, no sentence).
     */
    private static function figures_column(array $grid, int $columns): bool
    {
        $rows    = 0;
        $figures = true;
        $labels  = $columns === 2;
        foreach ($grid as $row) {
            $last = $row[$columns - 1] ?? [];
            if (count($last) !== 1) {
                return false;
            }
            foreach ($row as $lines) {
                if (count($lines) > 1) {
                    return false;
                }
            }
            $figures = $figures && self::is_amount($last[0]['plain']);
            $label   = $row[0][0]['plain'] ?? '';
            $labels  = $labels && $label !== '' && mb_strlen($label) <= 24 && str_word_count($label) <= 3 && preg_match('~[.!?]$~u', $label) !== 1;
            $rows++;
        }

        return $rows >= 3 && ($figures || $labels);
    }

    /** Two columns of long lines, side by side, are columns of text, not a table. */
    private static function running_text(array $grid, int $columns): bool
    {
        if ($columns !== 2) {
            return false;
        }
        $lengths = [0 => [], 1 => []];
        foreach ($grid as $row) {
            foreach ($row as $k => $lines) {
                foreach ($lines as $line) {
                    $lengths[$k][] = mb_strlen($line['plain']);
                }
            }
        }
        $avg = static fn(array $l): float => $l === [] ? 0.0 : array_sum($l) / count($l);

        return $avg($lengths[0]) > 25 && $avg($lengths[1]) > 25;
    }

    private static function table_element(array $grid, int $columns): array
    {
        $x0 = $y0 = INF;
        $x1 = $y1 = -INF;
        $chars = 0;
        $html  = '<table>';
        $rows_html = [];
        $head_text = null;
        foreach ($grid as $r => $row) {
            $head  = $r === 0 && count($grid) > 1 && array_reduce($row, static fn(bool $all, array $lines): bool => $all && array_reduce($lines, static fn(bool $a, array $l): bool => $a && $l['bold'], true), true);
            if ($head) {
                $head_text = [];
                for ($k = 0; $k < $columns; $k++) {
                    $head_text[] = implode(' ', array_column($row[$k] ?? [], 'plain'));
                }
            }
            $tr    = '<tr>';
            for ($k = 0; $k < $columns; $k++) {
                $lines = $row[$k] ?? [];
                $cell  = [];
                foreach ($lines as $line) {
                    $x0     = min($x0, $line['x0']);
                    $x1     = max($x1, $line['x1']);
                    $y0     = min($y0, $line['bottom']);
                    $y1     = max($y1, $line['top']);
                    $chars += mb_strlen($line['plain']);
                    $cell[] = $line;
                }
                $inner = $cell === [] ? '' : self::finish(['lines' => $cell, 'list' => null, 'size' => $cell[0]['size'], 'cell' => true])['html'];
                $tag   = $head ? 'th' : 'td';
                $inner = $head ? (string) preg_replace('~</?strong>~', '', $inner) : $inner;
                $tr   .= "<{$tag}>{$inner}</{$tag}>";
            }
            $rows_html[] = $tr . '</tr>';
        }

        return [
            'kind' => 'table', 'html' => '<table>' . implode('', $rows_html) . '</table>', 'chars' => $chars,
            'columns' => $columns, 'head' => $head_text, 'rows' => $rows_html,
            'x0' => $x0, 'x1' => $x1, 'top' => $y1, 'bottom' => $y0, 'y' => $y1,
        ];
    }

    /* ----------------------------------------------------- paragraphs */

    /**
     * One page's elements as blocks: paragraphs (or items, or heading
     * candidates) of lines, pictures and tables, in reading order.
     *
     * @return list<array>
     */
    private static function page_blocks(array $page): array
    {
        $elements = self::with_tables($page['elements']);
        $leaves   = PdfReadingOrder::leaves($elements);

        //the page's usual line spacing: the lower quartile of the drops
        //between lines (on a short page the gaps between paragraphs are as
        //many as the gaps inside them, and would pass for usual)
        $drops = [];
        $sizes = [];
        foreach ($leaves as $leaf) {
            $prev = null;
            foreach ($leaf as $e) {
                if ($e['kind'] !== 'text') {
                    $prev = null;
                    continue;
                }
                $key         = (string) (round($e['size'] * 2) / 2);
                $sizes[$key] = ($sizes[$key] ?? 0) + mb_strlen($e['plain']);
                if ($prev !== null && ($drop = $prev['y'] - $e['y']) > 0.01 && abs($e['size'] / $prev['size'] - 1) < 0.15) {
                    $drops[] = $drop;
                }
                $prev = $e;
            }
        }
        sort($drops);
        $usual = $drops !== [] ? $drops[intdiv(count($drops), 4)] : 0.0;
        arsort($sizes);
        $body = (float) (array_key_first($sizes) ?? 12);

        //the page's measure: how wide its body text runs (most lines, not the widest)
        $widths = [];
        foreach ($leaves as $leaf) {
            foreach ($leaf as $e) {
                if ($e['kind'] === 'text' && abs($e['size'] / $body - 1) <= 0.15) {
                    $widths[] = $e['x1'] - $e['x0'];
                }
            }
        }
        sort($widths);
        $measure = max($widths !== [] ? $widths[(int) floor(0.9 * (count($widths) - 1))] : 0.0, 0.6 * ($page['width'] - 144));

        $blocks = [];
        foreach ($leaves as $n => $leaf) {
            foreach (self::leaf_blocks($leaf, $usual, $body, $measure) as $block) {
                $block['leaf'] = $n;
                $blocks[]      = $block;
            }
        }

        return array_values(array_filter(
            $blocks,
            static fn(array $b): bool => $b['kind'] !== 'text' || preg_replace('~[\s\x{00A0}]+~u', '', $b['plain']) !== ''
        ));
    }

    /** One column's elements as blocks. */
    private static function leaf_blocks(array $leaf, float $usual, float $body, float $measure = 0.0): array
    {
        //the column's right edge: where its body-size lines end
        $right = 0.0;
        $any   = 0.0;
        foreach ($leaf as $e) {
            if ($e['kind'] === 'text') {
                $any = max($any, $e['x1']);
                if (abs($e['size'] / $body - 1) <= 0.15) {
                    $right = max($right, $e['x1']);
                }
            }
        }
        $right = $right ?: $any;

        $blocks   = [];
        $block    = null;
        $last_was = null;   //the previous line: was it a "- " item
        foreach ($leaf as $line) {
            if ($line['kind'] !== 'text') {
                if ($block !== null) {
                    $blocks[] = $block;
                    $block    = null;
                }
                $blocks[] = $line;
                continue;
            }

            //a "- " line is a bullet only where a list could start
            if ($line['dash']) {
                $prev_line = $block !== null ? $block['lines'][count($block['lines']) - 1] : null;
                $listy     = $prev_line === null
                    || $block['list'] === 'ul'
                    || preg_match('~:\s*$~u', $prev_line['plain']) === 1
                    || $last_was === 'dash_item';
                if (!$listy) {
                    $line['bullet'] = false;
                    $line['item']   = false;
                    $line['dash']   = false;
                }
            }

            $verdict = $block !== null ? self::continues($block, $line, $usual, $right, $body) : false;
            if ($verdict === true) {
                $block['lines'][] = $line;
                $block['last_y']  = $line['y'];
                continue;
            }

            if ($block !== null) {
                $blocks[] = $block;
            }
            $last_was = $line['dash'] ? 'dash_item' : null;
            $block    = [
                'kind'   => 'text',
                'lines'  => [$line],
                'last_y' => $line['y'],
                'size'   => $line['size'],
                'list'   => $line['bullet'] ? 'ul' : ($line['number'] !== null ? 'ol' : null),
                'number' => $line['number'],
                'item'   => $line['item'],
                //only a line rule parted it from the block before (no gap, same edge)
                'soft'   => $verdict === 'soft',
            ];
        }
        if ($block !== null) {
            $blocks[] = $block;
        }

        //lines parted only by the line rules, that together read as lines
        //(an address, a column of labels), are one block that keeps its breaks
        //(each block's lines are looked at once: a long run of them stays linear)
        $merged = [];
        $shape  = [];   //per merged block: [every line after the first reads as a line, widest, lines]
        foreach ($blocks as $b) {
            $n    = count($merged);
            $prev = $merged[$n - 1] ?? null;
            $own  = $b['kind'] === 'text' ? self::line_shape($b['lines']) : null;
            if ($prev !== null && $own !== null && $prev['kind'] === 'text' && $b['soft'] && !$b['item'] && !$prev['item']) {
                [$p_ok, $p_wide, $p_n] = $shape[$n - 1];
                $first_ok = self::reads_as_line($b['lines'][0]['plain']);
                $ok       = $p_ok && $own[0] && $first_ok;
                $wide     = max($p_wide, $own[1]);
                $count    = $p_n + $own[2];
                if ($ok && $measure > 0 && ($wide < 0.5 * $measure || ($count >= 3 && $wide < 0.75 * $measure))) {
                    array_push($merged[$n - 1]['lines'], ...$b['lines']);
                    $merged[$n - 1]['last_y'] = $b['last_y'];
                    $shape[$n - 1]            = [$ok, $wide, $count];
                    continue;
                }
            }
            $merged[] = $b;
            $shape[]  = $own ?? [false, 0.0, 0];
        }

        return array_map(
            static fn(array $b): array => $b['kind'] === 'text' ? self::finish(self::with_breaks($b, $measure)) : $b,
            $merged
        );
    }

    /**
     * Lines that are lines, not a paragraph wrapped: an address, a column of
     * labels, of figures. Every line after the first starts with a capital
     * or a figure (wrapped prose soon starts one in lower case), and the
     * lines are short against the page's measure: all under half of it, or
     * three lines or more all under three quarters. They keep their breaks.
     */
    private static function with_breaks(array $block, float $measure): array
    {
        $lines = $block['lines'];
        if (count($lines) < 2 || $block['item'] || $measure <= 0) {
            return $block;
        }
        [$ok, $widest] = self::line_shape($lines);
        if ($ok && ($widest < 0.5 * $measure || (count($lines) >= 3 && $widest < 0.75 * $measure))) {
            $block['breaks'] = true;
        }

        return $block;
    }

    /** @return array{bool, float, int} every line after the first reads as a line of its own; the widest; how many */
    private static function line_shape(array $lines): array
    {
        $ok     = true;
        $widest = 0.0;
        foreach ($lines as $k => $line) {
            $ok     = $ok && ($k === 0 || self::reads_as_line($line['plain']));
            $widest = max($widest, $line['x1'] - $line['x0']);
        }

        return [$ok, $widest, count($lines)];
    }

    /** Starts as a line of an address or a list of labels does: a capital, a figure, an address. */
    private static function reads_as_line(string $plain): bool
    {
        return preg_match('~^[\p{Lu}\d+(@#$]|^\S+@\S+$|^https?://\S+$|^www\.\S+$~u', $plain) === 1;
    }

    /**
     * Does this line carry on the paragraph (or item) before it? True, false,
     * or 'soft': it would, but a line rule (a sentence ended short, a short
     * line) parts them.
     */
    private static function continues(array $block, array $line, float $usual, float $right, float $body): bool|string
    {
        $prev    = $block['lines'][count($block['lines']) - 1];
        $first   = $block['lines'][0];
        $heading = $line['size'] >= $body * 1.15;
        $drop    = $block['last_y'] - $line['y'];

        if ($line['item'] || abs($line['size'] / $block['size'] - 1) > 0.12 || $drop <= 0.01) {
            return false;
        }
        if ($heading ? $drop > 2.0 * $line['size'] : ($usual > 0 && $drop > $usual * 1.3)) {
            return false;
        }

        $lower   = preg_match('~^[\p{Ll}]~u', $line['plain']) === 1;
        //an item's wrapped line hangs right of its marker, under its text
        $hanging = $block['item'] && $line['x0'] > $first['x0'] + 0.3 * $line['size']
            && (count($block['lines']) === 1 || abs($line['x0'] - $prev['x0']) <= 0.6 * $line['size']);

        //the same left edge; a first line indented further than the rest;
        //or an item's hanging line (a heading is often centered: its lines
        //need not share an edge)
        $edge = $heading
            || abs($line['x0'] - $prev['x0']) <= 0.6 * $line['size']
            || (count($block['lines']) === 1 && $prev['x0'] > $line['x0'] && $prev['x0'] - $line['x0'] < 4 * $line['size'])
            || $hanging;
        if (!$edge) {
            return false;
        }
        if ($lower || $hanging) {
            return true;
        }

        //a sentence that ended well short of the column ended its paragraph
        if ($prev['x1'] < $right - 4 * $line['size'] && preg_match('~[.!?:]["\'\x{201D}\x{2019})]*$~u', rtrim($prev['plain'])) === 1) {
            return 'soft';
        }

        //and a line that stops before 60% of the column is a line on its own
        //(list items whose bullets are drawn, not typed; an address line)
        //(not a heading's: a heading's lines are short by nature)
        return $heading || !($right > $prev['x0'] && $prev['x1'] < $prev['x0'] + 0.6 * ($right - $prev['x0'])) ? true : 'soft';
    }

    /**
     * A paragraph's lines joined. A line ending in a word part and a hyphen
     * joins the next without the hyphen; a path or compound ("product-
     * variation-" + "types", "/config/" + "x") joins with no space and keeps
     * it; a soft hyphen at the end is a hyphen.
     */
    private static function finish(array $block): array
    {
        $runs = [];
        foreach ($block['lines'] as $i => $line) {
            $line_runs = $line['runs'];
            if ($i > 0 && $runs !== []) {
                $last = &$runs[count($runs) - 1];
                $last[0] = rtrim($last[0], " \u{00A0}");
                $next    = ltrim($line_runs[0][0] ?? '');
                //the word the line ends with (a word never spans a line break: only the line before matters)
                $word    = preg_match('~(\S+)$~u', rtrim($block['lines'][$i - 1]['plain']), $m) === 1 ? $m[1] : '';
                if (str_ends_with($last[0], "\u{00AD}")) {
                    $last[0] = substr($last[0], 0, -strlen("\u{00AD}"));
                } elseif (preg_match('~\p{L}-$~u', $last[0]) === 1 && preg_match('~^\p{Ll}~u', $next) === 1) {
                    //a compound or a path keeps its hyphen; a word broken in two loses it
                    if (!str_contains($word, '/') && substr_count($word, '-') < 2) {
                        $last[0] = substr($last[0], 0, -1);
                    }
                } elseif (!empty($block['cell']) && preg_match('~^\p{Ll}+\p{Lu}[\p{L}\d]*$~u', $word) === 1 && preg_match('~^\p{Ll}+\b~u', $next) === 1) {
                    //an identifier broken by a narrow cell ("currentAmountD" + "ue")
                } elseif (!str_ends_with($last[0], '/')) {
                    $last[0] .= ' ';
                }
                unset($last);
                if ($line_runs !== []) {
                    $line_runs[0][0] = ltrim($line_runs[0][0]);
                }
            }
            foreach ($line_runs as $run) {
                $runs[] = $run;
            }
        }
        foreach ($runs as &$run) {
            $run[0] = str_replace("\u{00AD}", '', $run[0]);
        }
        unset($run);

        if ($block['list'] === 'ul' && $runs !== []) {
            $runs = self::strip_marker($runs, '~^\s*[' . self::BULLETS . ']\s*~u');
        } elseif ($block['list'] === 'ol' && $runs !== []) {
            $runs = self::strip_marker($runs, '~^\s*\d{1,3}[.)]\s*~u');
        }

        $plain = trim(implode('', array_column($runs, 0)));
        $html  = self::runs_html($runs);
        if (!empty($block['breaks'])) {
            $html  = implode('<br>', array_map(static fn(array $l): string => self::runs_html($l['runs']), $block['lines']));
            $plain = implode(' ', array_map(static fn(array $l): string => $l['plain'], $block['lines']));
        }

        return [
            'kind'       => 'text',
            'html'       => $html,
            'html_plain' => self::linkify(htmlspecialchars($plain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false),
            'plain'      => $plain,
            'size'       => $block['size'],
            'list'       => $block['list'],
            'number'     => $block['number'] ?? null,
            'item'       => $block['item'] ?? false,
            'bold'       => self::bold_share($runs) >= 0.8,
            'ends'       => preg_match('~[.!?:;]["\'\x{201D}\x{2019})\]]*$~u', $plain) === 1,
            'lower'      => preg_match('~^\p{Ll}~u', $plain) === 1,
            'x0'         => $block['lines'][0]['x0'],
            'top'        => max(array_column($block['lines'], 'top')),
            'bottom'     => min(array_column($block['lines'], 'bottom')),
            'lines_count' => count($block['lines']),
            'indent'     => count($block['lines']) > 1 ? $block['lines'][1]['x0'] : null,
        ];
    }

    /**
     * A list item's marker taken off the front, whitespace and all, however
     * many runs it is spread over (a PDF drawn a letter at a time puts the
     * "1" and the "." in runs of their own).
     */
    private static function strip_marker(array $runs, string $pattern): array
    {
        $all = implode('', array_column($runs, 0));
        if (preg_match($pattern, $all, $m) !== 1) {
            return $runs;
        }
        $left = strlen($m[0]);
        while ($runs !== [] && $left > 0) {
            $len = strlen($runs[0][0]);
            if ($len <= $left) {
                $left -= $len;
                array_shift($runs);
            } else {
                $runs[0][0] = substr($runs[0][0], $left);
                $left       = 0;
            }
        }

        return $runs === [] ? [['', false, false, null]] : $runs;
    }

    /**
     * A table carried on (across a page break, or after a "[continued next
     * page]" line) is one table: the same columns, and the same heading row,
     * repeated or not. The repeated heading and the "continued" line go
     * (only a line that is nothing but that: is_continuation()).
     */
    private static function tables_carried_on(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $n = count($out);
            if ($block['kind'] === 'table' && $n > 0) {
                $prev = $out[$n - 1];
                $skip = 0;
                if ($prev['kind'] === 'text' && $n > 1 && self::is_continuation($prev['plain'])) {
                    $prev = $out[$n - 2];
                    $skip = 1;
                }
                if ($prev['kind'] === 'table' && $prev['columns'] === $block['columns'] && $prev['head'] !== null
                    && ($block['head'] === null || $block['head'] === $prev['head'])) {
                    $rows = $block['head'] !== null ? array_slice($block['rows'], 1) : $block['rows'];
                    $prev['rows'] = array_merge($prev['rows'], $rows);
                    $prev['html'] = '<table>' . implode('', $prev['rows']) . '</table>';
                    $prev['chars'] += $block['chars'];
                    array_splice($out, $n - 1 - $skip, 1 + $skip, [$prev]);
                    continue;
                }
            }
            $out[] = $block;
        }

        return $out;
    }

    /**
     * A line saying a table goes on, and nothing more, bracketed or not:
     * "(continued)", "[continued next page]", "Table continued", "continued
     * on/from the next/previous page", "continued overleaf". A paragraph or
     * a note that merely uses the word ("Continued funding depends on…",
     * "(Continued funding cut 10%)") is text.
     */
    private static function is_continuation(string $plain): bool
    {
        $plain = trim($plain);
        if ($plain === '' || str_word_count($plain) > 6) {
            return false;
        }
        //in brackets or not, the line says only that the table goes on
        if (preg_match('~^\[(.*)\]$|^\((.*)\)$~su', $plain, $m) === 1) {
            $plain = trim($m[1] !== '' ? $m[1] : ($m[2] ?? ''));
        }

        return preg_match('~^(?:table\s+)?continued(?:\s+(?:on|from)\s+(?:the\s+)?(?:next|previous|following|preceding|last)\s+page|\s+(?:on\s+)?next\s+page|\s+overleaf)?[.:]?$~iu', $plain) === 1;
    }

    /**
     * Paragraphs that run on across a page break or a column: one that stops
     * mid-sentence, followed by one that starts in lower case, in the same
     * size, is one paragraph.
     */
    private static function joined_across(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $n    = count($out);
            $prev = $out[$n - 1] ?? null;
            if ($prev !== null && ($block['starts_part'] ?? false)
                && $prev['kind'] === 'text' && $block['kind'] === 'text'
                && !$prev['ends'] && $block['lower'] && $block['list'] === null && !$block['item']
                && abs($block['size'] / $prev['size'] - 1) <= 0.12) {
                $joiner              = str_ends_with($prev['plain'], '-') ? '' : ' ';
                $out[$n - 1]['html']  = rtrim($prev['html']) . $joiner . ltrim($block['html']);
                $out[$n - 1]['plain'] = $prev['plain'] . $joiner . $block['plain'];
                $out[$n - 1]['html_plain'] = $prev['html_plain'] . $joiner . $block['html_plain'];
                $out[$n - 1]['ends']  = $block['ends'];
                continue;
            }
            $out[] = $block;
        }

        return $out;
    }

    /* ----------------------------------------------------------- HTML */

    /** @param list<array{0: string, 1: bool, 2: bool, 3: ?string}> $runs text, bold, italic, link */
    private static function runs_html(array $runs): string
    {
        $merged = [];
        foreach ($runs as $run) {
            [$text, $b, $i] = $run;
            $href           = $run[3] ?? null;
            $n              = count($merged);
            if ($n > 0 && $merged[$n - 1][1] === $b && $merged[$n - 1][2] === $i && $merged[$n - 1][3] === $href) {
                $merged[$n - 1][0] .= $text;
            } else {
                $merged[] = [$text, $b, $i, $href];
            }
        }

        //a link's runs are wrapped together, whatever their styles
        $html = '';
        $open = null;
        foreach ($merged as [$text, $b, $i, $href]) {
            $esc = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            //keep a run's outer spaces outside its tags, so "word <b>bold</b>" reads right
            //(cut by hand: a pattern can give up on a long run, and lose it)
            $core  = trim($esc, self::SPACES);
            $lead  = $core === '' ? $esc : substr($esc, 0, strlen($esc) - strlen(ltrim($esc, self::SPACES)));
            $m     = [1 => $lead, 2 => $core, 3 => $core === '' ? '' : substr($esc, strlen($lead) + strlen($core))];
            $inner = $href === null ? self::linkify($m[2], false) : $m[2];
            if ($inner !== '' && $i) {
                $inner = '<em>' . $inner . '</em>';
            }
            if ($inner !== '' && $b) {
                $inner = '<strong>' . $inner . '</strong>';
            }
            if ($href !== $open) {
                if ($open !== null) {
                    $html .= '</a>';
                }
                if ($href !== null) {
                    $html .= $m[1] . '<a href="' . htmlspecialchars(self::href($href), ENT_QUOTES) . '">';
                    $m[1]  = '';
                }
                $open = $href;
            }
            $html .= $m[1] . $inner . $m[3];
        }
        if ($open !== null) {
            $html = rtrim($html);
            $html .= '</a>';
        }

        return trim((string) preg_replace('~(\s+)</a>~u', '</a>$1', $html));
    }

    /** What \s is to a pattern without /u's UCP: the spaces trimmed round a run. */
    private const SPACES = " \t\n\r\v\f";

    /** "mailto://x@y" (as some writers put it) is "mailto:x@y". */
    private static function href(string $href): string
    {
        return (string) preg_replace('~^mailto://~i', 'mailto:', $href);
    }

    /**
     * Bare web addresses and email addresses in escaped text, linked. A
     * trailing full stop or bracket is the sentence's, not the address's.
     */
    private static function linkify(string $escaped, bool $inside_link): string
    {
        if ($inside_link || (!str_contains($escaped, '://') && !str_contains($escaped, '@') && !str_contains($escaped, 'www.'))) {
            return $escaped;
        }

        //a pattern that gives up (a run too long for it) leaves the text unlinked, not lost
        return preg_replace_callback(
            '~\b(?:(https?://|www\.)[^\s<>"]+|[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})~u',
            static function (array $m): string {
                $text = $m[0];
                $tail = '';
                while ($text !== '' && preg_match('~[.,;:!?)\]\'"]$|&quot;$|&#039;$~', $text, $t) === 1) {
                    $tail = $t[0] . $tail;
                    $text = substr($text, 0, -strlen($t[0]));
                }
                $href = str_contains($text, '://') ? $text : (str_starts_with($text, 'www.') ? 'https://' . $text : 'mailto:' . $text);

                return '<a href="' . $href . '">' . $text . '</a>' . $tail;
            },
            $escaped
        ) ?? $escaped;
    }
}
