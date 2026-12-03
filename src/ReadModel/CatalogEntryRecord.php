<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Validity;

/** A catalog entry as read: `status` is `draft`, `published` or `withdrawn` (withdrawn from `withdrawnFrom` on). */
final readonly class CatalogEntryRecord
{
    /** @param list<string> $channels */
    public function __construct(
        public CatalogEntryId $entryId,
        public ProductId $product,
        public string $status,
        public array $channels,
        public Validity $validity,
        public ?\DateTimeImmutable $withdrawnFrom,
    ) {}
}
