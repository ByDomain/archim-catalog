<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;

/** Whether the entry is complete for `channel` at the moment `at`. */
final readonly class FindCompleteness
{
    public function __construct(
        public CatalogEntryId $entryId,
        public Channel $channel,
        public \DateTimeImmutable $at,
    ) {}
}
