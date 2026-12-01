<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

/**
 * One converted file (3.14.0). $html refers to each picture as
 * <img src="krepo-import-img:N">, N its index in $images, so the caller can
 * store the bytes and put the stored address in its place.
 */
final class ImportResult
{
    /**
     * @param list<array{bytes: string, mime: string, ext: string}> $images
     * @param list<string> $attachments an email's attachments, by name, that were not imported
     * @param list<string> $notes
     */
    public function __construct(
        public readonly string $title,
        public readonly string $html,
        public readonly array $images = [],
        public readonly array $attachments = [],
        public readonly int $skipped_images = 0,
        /** @var list<string> lines for the author, e.g. pictures that were not in a lone .html */
        public readonly array $notes = [],
        /** Keep the dropped file itself and link it from the article (a PDF's layout is the point of it). */
        public readonly bool $keep_original = false,
    ) {
    }
}
