<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Event;

use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use Ecotone\Modelling\Attribute\NamedEvent;

/** The whole content replaced; `published` tells whether the entry was offered, i.e. whether the offer changed. */
#[NamedEvent(self::NAME)]
final readonly class CatalogEntryRevised
{
    public const string NAME = 'catalog.entry_revised';

    public function __construct(
        public CatalogEntryId $entryId,
        public ProductId $product,
        public EntryContent $content,
        public bool $published,
        public \DateTimeImmutable $revisedAt,
    ) {}
}
