<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

use Smalot\PdfParser\RawData\FilterHelper;

/**
 * The parser's stream filters with a budget for the whole document
 * (Knowledge Repo 3.14.0). The parser unpacks every stream as it reads it and
 * keeps them all; its own limit is per stream. Here every stream's output is
 * counted, no stream may unpack past what is left, and past the budget the
 * parse stops (PdfTooLarge). PdfPrecheck refuses most such files before the
 * parser starts; this holds whatever the precheck reads differently.
 */
final class PdfFilters extends FilterHelper
{
    /** All streams together, unpacked (as PdfPrecheck::MAX_UNPACKED). */
    public const MAX_UNPACKED = PdfPrecheck::MAX_UNPACKED;

    private int $left;

    public function __construct(int $budget = self::MAX_UNPACKED)
    {
        $this->left = $budget;
    }

    public function decodeFilter(string $filter, string $data, int $decodeMemoryLimit = 0): string
    {
        if ($this->left <= 0) {
            throw new PdfTooLarge('the PDF unpacks to more than its budget');
        }
        //no stream unpacks past what is left: the parser's limit, or less
        $limit = $decodeMemoryLimit > 0 ? min($decodeMemoryLimit, $this->left) : $this->left;
        $out   = parent::decodeFilter($filter, $data, $limit);

        $this->left -= strlen($out);
        if ($this->left <= 0) {
            throw new PdfTooLarge('the PDF unpacks to more than its budget');
        }

        return $out;
    }
}
