<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

/**
 * The reading order of a PDF page (Knowledge Repo 3.14.0), for PdfLayout:
 * an XY-cut over its lines, pictures and tables, all placed in page space.
 *
 *  - The page is cut into horizontal bands: elements whose heights overlap
 *    share a band (a sliver of overlap, a descender, does not join two).
 *  - Bands that share a clear vertical gutter make a run, read column by
 *    column, each column cut again the same way. A gap wider than four or five lines
 *    across the page ends a run (a horizontal cut beats a vertical one),
 *    and a gutter narrower than 1.5 em parts only sides of several lines. One row of text alone is a
 *    line with gaps in it (a label and its value), not columns. A run ends
 *    before a heading that comes after both of its columns.
 *  - A band that no gutter cuts, holding a picture: text that starts above
 *    the picture, or that the picture covers in part (starting under it and
 *    running on past its right edge), comes first; pictures wholly above or below the text
 *    beside them come before or after it; text beside a picture is read
 *    before it when the picture is to its right, after it when to its left;
 *    text lying inside a picture (a label on a screenshot) follows it.
 *    Pictures lying over one another go larger first.
 *
 * Elements are arrays with kind ('text', 'image', 'table'), x0, x1, top,
 * bottom and y; text has size, plain and runs.
 */
final class PdfReadingOrder
{

    /**
     * Elements in reading order, as leaves: each leaf a column (or a run of
     * full-width bands) read top to bottom.
     *
     * @return list<list<array>>
     */
    public static function leaves(array $elements, int $depth = 0): array
    {
        if (count($elements) <= 1 || $depth > 12) {
            return $elements === [] ? [] : [self::top_down($elements)];
        }

        $bands  = self::bands($elements);
        $leaves = [];
        $flat   = [];
        $nb     = count($bands);

        for ($b = 0; $b < $nb;) {
            $gutter = self::band_gutter($bands, $b);
            if ($gutter === null) {
                foreach (self::mixed_band($bands[$b], $depth) as $piece) {
                    if ($piece['leaf']) {
                        if ($flat !== []) {
                            $leaves[] = $flat;
                            $flat     = [];
                        }
                        $leaves[] = $piece['elements'];
                    } else {
                        array_push($flat, ...$piece['elements']);
                    }
                }
                $b++;
                continue;
            }

            //a run of bands sharing the gutter: read the left of it, then the right
            [$g0, $g1, $end] = $gutter;
            $left = $right = [];
            for ($k = $b; $k < $end; $k++) {
                foreach ($bands[$k] as $e) {
                    if ($e['x1'] <= $g0 + 0.5) {
                        $left[] = $e;
                    } else {
                        $right[] = $e;
                    }
                }
            }
            if ($flat !== []) {
                $leaves[] = $flat;
                $flat     = [];
            }
            foreach ([$left, $right] as $side) {
                foreach (self::leaves($side, $depth + 1) as $leaf) {
                    $leaves[] = $leaf;
                }
            }
            $b = $end;
        }
        if ($flat !== []) {
            $leaves[] = $flat;
        }

        return $leaves;
    }

    /**
     * A band whose elements cannot be cut apart by a gutter. Text beside a
     * picture is read before the picture when the picture is to its right,
     * after it when to its left; text over a picture (a label on a
     * screenshot) follows the picture. Otherwise, top to bottom.
     *
     * @return list<array{leaf: bool, elements: list<array>}>
     */
    private static function mixed_band(array $band, int $depth): array
    {
        $pictures = array_values(array_filter($band, static fn(array $e): bool => $e['kind'] === 'image'));
        if ($pictures === []) {
            return [['leaf' => false, 'elements' => self::top_down(self::merged_row($band))]];
        }
        if (count($band) === count($pictures)) {
            return [['leaf' => false, 'elements' => self::pictures_in_order($pictures)]];
        }

        $beside = [];
        $over   = [];
        foreach ($band as $e) {
            if ($e['kind'] === 'image') {
                continue;
            }
            $inside = 0.0;
            foreach ($pictures as $p) {
                $overlap = min($e['x1'], $p['x1']) - max($e['x0'], $p['x0']);
                $within  = $e['top'] <= $p['top'] + 0.5 && $e['y'] >= $p['bottom'];
                if ($within) {
                    $inside = max($inside, $overlap / max(1.0, $e['x1'] - $e['x0']));
                }
            }
            if ($inside >= 0.9) {
                $over[] = $e;
            } else {
                $beside[] = $e;
            }
        }

        //text that starts above every picture in the band (a line the
        //picture's top edge cuts into) comes first
        //and so does a line a picture covers in part: starting under it and
        //running on past its right edge (the picture was laid over the text)
        $pic_top = max(array_column($pictures, 'top'));
        $covered = static function (array $e) use ($pictures): bool {
            foreach ($pictures as $p) {
                if ($e['x0'] >= $p['x0'] - 1 && $e['x0'] < $p['x1'] && $e['x1'] > $p['x1'] + 1 && $e['y'] <= $p['top'] && $e['y'] >= $p['bottom']) {
                    return true;
                }
            }

            return false;
        };
        $leads   = static fn(array $e): bool => $e['top'] > $pic_top + 0.5 || $covered($e);
        $lead    = array_values(array_filter($beside, $leads));
        $beside  = array_values(array_filter($beside, static fn(array $e): bool => !$leads($e)));
        //read on from the text above the band, in its flow (a sentence the
        //picture covers the end of is still one sentence)
        $leading = $lead === [] ? [] : [['leaf' => false, 'elements' => self::top_down($lead)]];

        $center = static fn(array $list): float => array_sum(array_map(static fn(array $e): float => ($e['x0'] + $e['x1']) / 2, $list)) / max(1, count($list));
        $text   = [];
        foreach (self::leaves($beside, $depth + 1) as $leaf) {
            $text[] = ['leaf' => true, 'elements' => $leaf];
        }
        if ($beside === []) {
            return array_merge($leading, [['leaf' => false, 'elements' => array_merge(self::pictures_in_order($pictures), self::top_down($over))]]);
        }

        //pictures wholly above the text beside come before it, wholly below after it
        $text_top    = max(array_column($beside, 'top'));
        $text_bottom = min(array_column($beside, 'bottom'));
        $above = $below = $side = [];
        foreach ($pictures as $p) {
            if ($p['bottom'] >= $text_top - 2) {
                $above[] = $p;
            } elseif ($p['top'] <= $text_bottom + 2) {
                $below[] = $p;
            } else {
                $side[] = $p;
            }
        }
        $first = $above === [] ? [] : [['leaf' => false, 'elements' => self::pictures_in_order($above)]];
        $last  = $below === [] ? [] : [['leaf' => false, 'elements' => self::pictures_in_order($below)]];
        $pics  = [['leaf' => false, 'elements' => array_merge(self::pictures_in_order($side), self::top_down($over))]];
        $mid   = $side === [] ? array_merge($text, $over === [] ? [] : [['leaf' => false, 'elements' => self::top_down($over)]])
            : ($center($side) >= $center($beside) ? array_merge($text, $pics) : array_merge($pics, $text));

        return array_merge($leading, $first, $mid, $last);
    }

    /**
     * Pictures top to bottom; where one lies over another (a dialog shown
     * over a screenshot), the larger first.
     */
    private static function pictures_in_order(array $pictures): array
    {
        $area = static fn(array $p): float => ($p['x1'] - $p['x0']) * ($p['top'] - $p['bottom']);
        usort($pictures, static function (array $a, array $b) use ($area): int {
            $overlap = min($a['x1'], $b['x1']) > max($a['x0'], $b['x0']) && min($a['top'], $b['top']) > max($a['bottom'], $b['bottom']);

            return $overlap ? $area($b) <=> $area($a) : $b['top'] <=> $a['top'];
        });

        return $pictures;
    }

    /**
     * A band that is one row of text cut into segments (a label and its
     * value, a row of a form) with no column below it to belong to: its
     * segments are one line again.
     */
    private static function merged_row(array $band): array
    {
        $texts = array_values(array_filter($band, static fn(array $e): bool => $e['kind'] === 'text'));
        if (count($texts) < 2 || count($texts) !== count($band)) {
            return $band;
        }
        $y = $texts[0]['y'];
        foreach ($texts as $t) {
            if (abs($t['y'] - $y) > 0.4 * $t['size']) {
                return $band;
            }
        }
        usort($texts, static fn(array $a, array $b): int => $a['x0'] <=> $b['x0']);
        $line = $texts[0];
        for ($i = 1, $n = count($texts); $i < $n; $i++) {
            $next = $texts[$i];
            $runs = $next['runs'];
            if ($runs !== [] && !preg_match('~^\s~u', $runs[0][0])) {
                $runs[0][0] = ' ' . $runs[0][0];
            }
            array_push($line['runs'], ...$runs);
            $line['plain'] = $line['plain'] . ' ' . $next['plain'];
            $line['x1']    = max($line['x1'], $next['x1']);
            $line['top']   = max($line['top'], $next['top']);
            $line['bottom'] = min($line['bottom'], $next['bottom']);
        }

        return [$line];
    }

    /** Top to bottom, then left to right. */
    private static function top_down(array $elements): array
    {
        usort($elements, static fn(array $a, array $b): int => [-round($a['top'], 0), $a['x0']] <=> [-round($b['top'], 0), $b['x0']]);

        return $elements;
    }

    /**
     * Elements cut into horizontal bands: elements whose heights overlap
     * share a band. Top band first.
     *
     * @return list<list<array>>
     */
    public static function bands(array $elements): array
    {
        usort($elements, static fn(array $a, array $b): int => $b['top'] <=> $a['top']);
        $bands = [];
        $low   = INF;
        foreach ($elements as $e) {
            $n = count($bands);
            //a sliver of overlap (a tall line's descender) does not join two bands
            if ($n > 0 && $e['top'] > $low + 0.5) {
                $bands[$n - 1][] = $e;
                $low             = min($low, $e['bottom']);
            } else {
                $bands[] = [$e];
                $low     = $e['bottom'];
            }
        }

        return $bands;
    }

    /**
     * The gutter a run of bands starting at $b shares: [x0, x1, end band].
     * The run must hold elements on both sides of it in some band, and be
     * more than one row of text (one row alone is a line with gaps in it).
     */
    private static function band_gutter(array $bands, int $b): ?array
    {
        $candidates = self::gutters($bands[$b]);
        $best       = null;
        foreach ($candidates as [$g0, $g1]) {
            $end = $b + 1;
            $n   = count($bands);
            $low = min(array_column($bands[$b], 'bottom'));
            while ($end < $n) {
                //a wide gap across the page ends the columns: a horizontal cut
                //beats a vertical one (a callout box, then text below it)
                $top = max(array_column($bands[$end], 'top'));
                if ($low - $top > 4.5 * self::band_size($bands[$end])) {
                    break;
                }
                $narrow = self::narrowed($bands[$end], $g0, $g1);
                if ($narrow === null) {
                    break;
                }
                $low = min($low, min(array_column($bands[$end], 'bottom')));
                [$g0, $g1] = $narrow;
                $end++;
            }
            $span = $end - $b;
            if ($best === null || $span > $best[3]) {
                $best = [$g0, $g1, $end, $span];
            }
        }
        if ($best === null) {
            return null;
        }
        [$g0, $g1, $end] = $best;
        $end             = self::without_trailing_heading($bands, $b, $end, $g0, $g1);

        //one row of text alone is not columns
        $members = array_merge(...array_slice($bands, $b, $end - $b));
        $rows    = [];
        $picture = false;
        foreach ($members as $e) {
            if ($e['kind'] !== 'text') {
                $picture = true;
                continue;
            }
            $rows[(string) round($e['y'])] = true;
        }
        $left  = array_filter($members, static fn(array $e): bool => $e['x1'] <= $g0 + 0.5);
        $right = array_filter($members, static fn(array $e): bool => $e['x0'] >= $g1 - 0.5);
        if ($left === [] || $right === [] || (!$picture && count($rows) < 2)) {
            return null;
        }
        //a narrow gutter is a column break only between sides that each hold
        //several lines, or beside an icon: one picture alone on its side, the
        //other side holding the lines set beside it (a callout's text runs on
        //past the icon, and stays one column). Two icons down one side are two
        //callouts, each read with its own text.
        $em     = self::band_size($members);
        $text_l = count(array_filter($left, static fn(array $e): bool => $e['kind'] === 'text'));
        $text_r = count(array_filter($right, static fn(array $e): bool => $e['kind'] === 'text'));
        $icon   = ($text_l === 0 && count($left) === 1 && $text_r >= 2) || ($text_r === 0 && count($right) === 1 && $text_l >= 2);
        if ($g1 - $g0 < 1.5 * $em && !$icon && ($text_l < 2 || $text_r < 2)) {
            return null;
        }

        return [$g0, $g1, $end];
    }

    /**
     * A run of columns ends before a heading that comes after both columns
     * (below everything on the other side of the gutter, larger than the
     * run's text): a heading flush left would otherwise be read as the end
     * of the left column.
     */
    private static function without_trailing_heading(array $bands, int $b, int $end, float $g0, float $g1): int
    {
        $sizes = [];
        for ($k = $b; $k < $end; $k++) {
            foreach ($bands[$k] as $e) {
                if ($e['kind'] === 'text') {
                    $sizes[] = $e['size'];
                }
            }
        }
        if ($sizes === []) {
            return $end;
        }
        sort($sizes);
        $usual = $sizes[intdiv(count($sizes), 2)];

        //the lowest point reached so far on each side, kept as the bands go by
        $low_left = $low_right = INF;
        foreach ($bands[$b] as $e) {
            if ($e['x1'] <= $g0 + 0.5) {
                $low_left = min($low_left, $e['bottom']);
            } elseif ($e['x0'] >= $g1 - 0.5) {
                $low_right = min($low_right, $e['bottom']);
            }
        }
        for ($k = $b + 1; $k < $end; $k++) {
            $left  = array_filter($bands[$k], static fn(array $e): bool => $e['x1'] <= $g0 + 0.5);
            $right = array_filter($bands[$k], static fn(array $e): bool => $e['x0'] >= $g1 - 0.5);
            $other_low = $left !== [] ? $low_right : $low_left;
            foreach ($left as $e) {
                $low_left = min($low_left, $e['bottom']);
            }
            foreach ($right as $e) {
                $low_right = min($low_right, $e['bottom']);
            }
            if ($left !== [] && $right !== []) {
                continue;
            }
            //everything on the other side ends above this band?
            $top   = max(array_column($bands[$k], 'top'));
            $large = array_filter($bands[$k], static fn(array $e): bool => $e['kind'] === 'text' && $e['size'] >= 1.15 * $usual);
            if ($other_low !== INF && $top < $other_low && $large !== []) {
                return $k;
            }
        }

        return $end;
    }

    /** The text size most of these elements are set in (10 when there is no text). */
    private static function band_size(array $elements): float
    {
        $sizes = [];
        foreach ($elements as $e) {
            if ($e['kind'] === 'text') {
                $sizes[] = $e['size'];
            }
        }
        sort($sizes);

        return $sizes === [] ? 10.0 : $sizes[intdiv(count($sizes), 2)];
    }

    /** Clear vertical strips across a band, at least a gutter wide. @return list<array{float, float}> */
    public static function gutters(array $band): array
    {
        $spans = array_map(static fn(array $e): array => [$e['x0'], $e['x1']], $band);
        usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $sizes = array_map(static fn(array $e): float => $e['size'] ?? 10.0, array_filter($band, static fn(array $e): bool => $e['kind'] === 'text'));
        $min   = max(6.0, $sizes === [] ? 8.0 : 0.9 * min($sizes));

        $out   = [];
        $reach = $spans[0][1];
        for ($i = 1, $n = count($spans); $i < $n; $i++) {
            if ($spans[$i][0] - $reach >= $min) {
                $out[] = [$reach, $spans[$i][0]];
            }
            $reach = max($reach, $spans[$i][1]);
        }

        return $out;
    }

    /** The gutter narrowed to what this band leaves clear, or null when the band crosses it. */
    private static function narrowed(array $band, float $g0, float $g1): ?array
    {
        foreach ($band as $e) {
            if ($e['x1'] <= $g0 + 0.5) {
                continue;
            }
            if ($e['x0'] >= $g1 - 0.5) {
                continue;
            }
            //it reaches into the gutter: from the left, or from the right
            if ($e['x0'] < $g0 && $e['x1'] < $g1) {
                $g0 = $e['x1'];
            } elseif ($e['x1'] > $g1 && $e['x0'] > $g0) {
                $g1 = $e['x0'];
            } else {
                return null;
            }
            if ($g1 - $g0 < 6.0) {
                return null;
            }
        }

        return [$g0, $g1];
    }
}
