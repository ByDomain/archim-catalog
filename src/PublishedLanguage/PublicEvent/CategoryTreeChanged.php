<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\PublicEvent;

use ArchIM\Messaging\FactOfAggregate;
use ArchIM\Messaging\PublicEvent;

/**
 * The whole category tree of the channel `id` after a revision: each category with its parent (null for a root), a
 * name per locale and a validity (both ends inclusive; null is open). A category not in the list is no longer in the
 * tree.
 */
final readonly class CategoryTreeChanged implements PublicEvent
{
    use FactOfAggregate;

    public const string PUBLIC_NAME = 'public.catalog.category_tree_changed';

    /** @param list<array{id: string, parent: ?string, names: list<array{locale: string, name: string}>, validFrom: ?\DateTimeImmutable, validTo: ?\DateTimeImmutable}> $categories */
    public function __construct(
        public string $id,
        public int $version,
        public array $categories,
    ) {}

    public static function publicName(): string
    {
        return self::PUBLIC_NAME;
    }
}
