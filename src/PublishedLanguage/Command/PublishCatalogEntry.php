<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\Command;

use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use Ecotone\Modelling\Attribute\TargetIdentifier;

final readonly class PublishCatalogEntry
{
    public function __construct(
        #[TargetIdentifier]
        public CatalogEntryId $entryId,
        public \DateTimeImmutable $publishedAt,
    ) {}
}
