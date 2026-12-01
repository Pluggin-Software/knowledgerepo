<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

/** A file the importer will not turn into an article. The message is the author's to read. */
final class ImportRefused extends \RuntimeException
{
}
