<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests\Support;

/**
 * A PDF written by hand, byte by byte, for tests of a reader: pages whose
 * content streams say exactly what a test needs (a page-wide cm, a form
 * holding text, a picture drawn after the text), which no PDF library
 * would write on purpose. The cross-reference table is worked out on build.
 *
 * Object 3 is Helvetica (no /Widths: a reader falls back on its metrics),
 * named /F1 on every page.
 */
final class RawPdf
{
    /** @var array<int, string> object number => body */
    private array $objects = [];

    /** @var list<int> page objects */
    private array $pages = [];

    public function __construct()
    {
        $this->objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $this->objects[2] = '';
        $this->objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    }

    /** An object; its number. */
    public function add(string $body): int
    {
        $this->objects[] = $body;

        return array_key_last($this->objects);
    }

    /** A stream object; its number. */
    public function stream(string $dict, string $data): int
    {
        return $this->add('<< ' . $dict . ' /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream");
    }

    /**
     * A page drawing $content. $xobjects names objects to draw by name;
     * $fonts adds fonts beside /F1; $extra goes into the page dictionary;
     * $deflate compresses the content (a small file that holds a lot).
     *
     * @param array<string, int> $xobjects
     * @param array<string, int> $fonts
     */
    public function page(string $content, array $xobjects = [], array $fonts = [], string $extra = '', bool $deflate = false): self
    {
        $stream = $deflate
            ? $this->stream('/Filter /FlateDecode', (string) gzcompress($content, 9))
            : $this->stream('', $content);
        $fdict  = '/F1 3 0 R';
        foreach ($fonts as $name => $num) {
            $fdict .= " /{$name} {$num} 0 R";
        }
        $xdict = '';
        foreach ($xobjects as $name => $num) {
            $xdict .= " /{$name} {$num} 0 R";
        }
        $resources = "<< /Font << {$fdict} >>" . ($xdict !== '' ? " /XObject <<{$xdict} >>" : '') . ' >>';
        $box           = str_contains($extra, '/MediaBox') ? '' : '/MediaBox [0 0 612 792] ';
        $this->pages[] = $this->add("<< /Type /Page /Parent 2 0 R {$box}/Resources {$resources} /Contents {$stream} 0 R {$extra} >>");

        return $this;
    }

    /** An image XObject: raw samples, Flate-compressed. */
    public function image(int $width, int $height, string $space, int $bpc, string $samples, string $extra = ''): int
    {
        return $this->stream(
            "/Type /XObject /Subtype /Image /Width {$width} /Height {$height} /ColorSpace {$space} /BitsPerComponent {$bpc} /Filter /FlateDecode {$extra}",
            (string) gzcompress($samples)
        );
    }

    public function build(): string
    {
        $kids             = implode(' ', array_map(static fn(int $n): string => "{$n} 0 R", $this->pages));
        $this->objects[2] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . count($this->pages) . ' >>';

        $out     = "%PDF-1.4\n";
        $offsets = [];
        ksort($this->objects);
        foreach ($this->objects as $n => $body) {
            $offsets[$n] = strlen($out);
            $out        .= "{$n} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref' . "\n0 " . (count($this->objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out . 'trailer << /Size ' . (count($this->objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
