<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;

/** The gaps of an entry for a channel (`Completeness\Completeness`); complete when there are none. */
final readonly class CompletenessRecord
{
    /** @param list<string> $gaps */
    public function __construct(
        public CatalogEntryId $entryId,
        public array $gaps,
    ) {}

    public function isComplete(): bool
    {
        return $this->gaps === [];
    }
}
