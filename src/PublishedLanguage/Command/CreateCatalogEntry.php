<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\Command;

use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;

/** A draft entry offering `product`, the version of its definition valid at the moment asked about. */
final readonly class CreateCatalogEntry
{
    public function __construct(
        public CatalogEntryId $entryId,
        public ProductId $product,
        public EntryContent $content,
        public \DateTimeImmutable $createdAt,
    ) {}
}
