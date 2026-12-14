<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;

/**
 * A catalog entry as read, with its whole content, the one a revision replaces: `status` is `draft`, `published` or
 * `withdrawn` (withdrawn from `withdrawnFrom` on, for `withdrawalReason`).
 */
final readonly class CatalogEntryRecord
{
    public function __construct(
        public CatalogEntryId $entryId,
        public ProductId $product,
        public string $status,
        public EntryContent $content,
        public ?\DateTimeImmutable $withdrawnFrom,
        public ?WithdrawalReason $withdrawalReason,
    ) {}
}
