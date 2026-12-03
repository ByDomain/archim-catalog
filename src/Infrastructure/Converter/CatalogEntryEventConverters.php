<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Converter;

use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\Event\CatalogEntryCreated;
use ArchIM\Catalog\Event\CatalogEntryPublished;
use ArchIM\Catalog\Event\CatalogEntryRevised;
use ArchIM\Catalog\Event\CatalogEntryWithdrawn;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use Ecotone\Messaging\Attribute\Converter;

/** Hand-written converters of the events of the `catalog_entry` stream, in the shape of `ContentShape` and `StoredValues`. */
final class CatalogEntryEventConverters
{
    #[Converter]
    public function fromCreated(CatalogEntryCreated $event): array
    {
        return ['entryId' => (string) $event->entryId, 'product' => (string) $event->product, 'content' => ContentShape::of($event->content), 'createdAt' => StoredValues::date($event->createdAt)];
    }

    #[Converter]
    public function toCreated(array $event): CatalogEntryCreated
    {
        return new CatalogEntryCreated(CatalogEntryId::ofString($event['entryId']), ProductId::of($event['product']), ContentShape::toContent($event['content']), StoredValues::toDate($event['createdAt']));
    }

    #[Converter]
    public function fromRevised(CatalogEntryRevised $event): array
    {
        return ['entryId' => (string) $event->entryId, 'product' => (string) $event->product, 'content' => ContentShape::of($event->content), 'published' => $event->published, 'revisedAt' => StoredValues::date($event->revisedAt)];
    }

    #[Converter]
    public function toRevised(array $event): CatalogEntryRevised
    {
        return new CatalogEntryRevised(CatalogEntryId::ofString($event['entryId']), ProductId::of($event['product']), ContentShape::toContent($event['content']), $event['published'], StoredValues::toDate($event['revisedAt']));
    }

    #[Converter]
    public function fromPublished(CatalogEntryPublished $event): array
    {
        return ['entryId' => (string) $event->entryId, 'product' => (string) $event->product, 'content' => ContentShape::of($event->content), 'publishedAt' => StoredValues::date($event->publishedAt)];
    }

    #[Converter]
    public function toPublished(array $event): CatalogEntryPublished
    {
        return new CatalogEntryPublished(CatalogEntryId::ofString($event['entryId']), ProductId::of($event['product']), ContentShape::toContent($event['content']), StoredValues::toDate($event['publishedAt']));
    }

    #[Converter]
    public function fromWithdrawn(CatalogEntryWithdrawn $event): array
    {
        return [
            'entryId' => (string) $event->entryId,
            'product' => (string) $event->product,
            'withdrawnFrom' => StoredValues::date($event->withdrawnFrom),
            'reason' => $event->reason->value,
            'wasPublished' => $event->wasPublished,
            'withdrawnAt' => StoredValues::date($event->withdrawnAt),
        ];
    }

    #[Converter]
    public function toWithdrawn(array $event): CatalogEntryWithdrawn
    {
        return new CatalogEntryWithdrawn(
            CatalogEntryId::ofString($event['entryId']),
            ProductId::of($event['product']),
            StoredValues::toDate($event['withdrawnFrom']),
            WithdrawalReason::from($event['reason']),
            $event['wasPublished'],
            StoredValues::toDate($event['withdrawnAt']),
        );
    }
}
