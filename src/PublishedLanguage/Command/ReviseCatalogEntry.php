<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\Command;

use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use Ecotone\Modelling\Attribute\TargetIdentifier;

/** Replaces the whole content of a draft or a published entry. */
final readonly class ReviseCatalogEntry
{
    public function __construct(
        #[TargetIdentifier]
        public CatalogEntryId $entryId,
        public EntryContent $content,
        public \DateTimeImmutable $revisedAt,
    ) {}
}
