<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\PublicEvent;

use ArchIM\Messaging\FactOfAggregate;
use ArchIM\Messaging\PublicEvent;

/**
 * The whole new content of the published entry `id`, in the shape of `catalog_entry_published`.
 */
final readonly class CatalogEntryChanged implements PublicEvent
{
    use FactOfAggregate;

    public const string PUBLIC_NAME = 'public.catalog.catalog_entry_changed';

    /**
     * @param list<string> $channels
     * @param list<array{locale: string, name: string, description: string}> $texts
     * @param list<array{key: string, value: string}> $metadata
     * @param list<array{channel: string, category: string}> $categories
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $product,
        public array $channels,
        public array $texts,
        public ?\DateTimeImmutable $validFrom,
        public ?\DateTimeImmutable $validTo,
        public array $metadata,
        public array $categories = [],
    ) {}

    public static function publicName(): string
    {
        return self::PUBLIC_NAME;
    }
}
