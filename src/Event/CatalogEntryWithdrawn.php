<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Event;

use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use Ecotone\Modelling\Attribute\NamedEvent;

/** Not offered from `withdrawnFrom` on; `wasPublished` tells whether it had been offered at all. */
#[NamedEvent(self::NAME)]
final readonly class CatalogEntryWithdrawn
{
    public const string NAME = 'catalog.entry_withdrawn';

    public function __construct(
        public CatalogEntryId $entryId,
        public ProductId $product,
        public \DateTimeImmutable $withdrawnFrom,
        public WithdrawalReason $reason,
        public bool $wasPublished,
        public \DateTimeImmutable $withdrawnAt,
    ) {}
}
