<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\Command;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Entry\Channel;

/**
 * The whole category tree of a channel, replacing the one it had: read the tree with its version from
 * `CatalogQueriesGateway::categoryTree` (every category whatever its validity, with all its names), change it, send it
 * back with that version as `basedOn` (null when the channel has no tree yet). A revision based on a replaced version
 * is refused, so that two editors never overwrite each other's categories.
 */
final readonly class ReviseCategoryTree
{
    /** @param list<Category> $categories */
    public function __construct(
        public Channel $channel,
        public array $categories,
        public ?int $basedOn,
        public \DateTimeImmutable $revisedAt,
    ) {}
}
