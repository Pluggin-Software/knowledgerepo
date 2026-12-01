<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

/**
 * A PDF asked the parser to unpack more than a document may (Knowledge Repo
 * 3.14.0). An Error, not an Exception, on purpose: the parser catches every
 * Exception a filter throws and carries on, and this must stop the parse.
 */
final class PdfTooLarge extends \Error
{
}
