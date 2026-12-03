<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;

/** An entry offered at the moment asked about, in the locale asked about, with the version of its definition valid then. */
final readonly class OfferRecord
{
    /** @param array<string, string> $metadata */
    public function __construct(
        public CatalogEntryId $entryId,
        public ProductId $product,
        public string $name,
        public string $description,
        public array $metadata,
        public int $productVersion,
        public string $productName,
    ) {}
}
