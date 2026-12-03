<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\Command;

use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use Ecotone\Modelling\Attribute\TargetIdentifier;

/** The entry is no longer offered from `withdrawnFrom` (a business date, possibly ahead) on. */
final readonly class WithdrawCatalogEntry
{
    public function __construct(
        #[TargetIdentifier]
        public CatalogEntryId $entryId,
        public \DateTimeImmutable $withdrawnFrom,
        public WithdrawalReason $reason,
        public \DateTimeImmutable $withdrawnAt,
    ) {}
}
