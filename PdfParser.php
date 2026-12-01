<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\RawData\RawDataParser;

/**
 * The parser, its stream filters held to a document budget (PdfFilters):
 * Knowledge Repo 3.14.0. Nothing else changes.
 */
final class PdfParser extends Parser
{
    public function __construct(array $cfg = [], ?Config $config = null, int $budget = PdfFilters::MAX_UNPACKED)
    {
        parent::__construct($cfg, $config);
        $this->rawDataParser = new class($cfg, $this->getConfig(), $budget) extends RawDataParser {
            public function __construct(array $cfg, Config $config, int $budget)
            {
                parent::__construct($cfg, $config);
                $this->filterHelper = new PdfFilters($budget);
            }
        };
    }
}
