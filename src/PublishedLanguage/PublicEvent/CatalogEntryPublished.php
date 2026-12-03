<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\PublicEvent;

use ArchIM\Messaging\FactOfAggregate;
use ArchIM\Messaging\PublicEvent;

/**
 * The entry `id` offers `product` (the `id` of Product's public events; the version of its definition valid at the
 * moment asked about) in `channels`, with a text per locale, from `validFrom` to `validTo` (both inclusive; null is
 * open), with open metadata, placed in categories of its channels' trees (`category_tree_changed`).
 */
final readonly class CatalogEntryPublished implements PublicEvent
{
    use FactOfAggregate;

    public const string PUBLIC_NAME = 'public.catalog.catalog_entry_published';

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
