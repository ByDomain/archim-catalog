<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\PublicEvent;

use ArchIM\Messaging\FactOfAggregate;
use ArchIM\Messaging\PublicEvent;

/**
 * The published entry `id` is not offered from `withdrawnFrom` on, for a `reason`: `manual`, or `product-withdrawn` when
 * Product withdrew the definition it offers. Final.
 */
final readonly class CatalogEntryWithdrawn implements PublicEvent
{
    use FactOfAggregate;

    public const string PUBLIC_NAME = 'public.catalog.catalog_entry_withdrawn';

    public function __construct(
        public string $id,
        public int $version,
        public string $product,
        public \DateTimeImmutable $withdrawnFrom,
        public string $reason,
    ) {}

    public static function publicName(): string
    {
        return self::PUBLIC_NAME;
    }
}
