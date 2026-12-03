<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Event;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Entry\Channel;
use Ecotone\Modelling\Attribute\NamedEvent;

/** The whole category tree of `channel` after the revision (event-carried state). */
#[NamedEvent(self::NAME)]
final readonly class CategoryTreeRevised
{
    public const string NAME = 'catalog.category_tree_revised';

    /** @param list<Category> $categories */
    public function __construct(
        public Channel $channel,
        public array $categories,
        public \DateTimeImmutable $revisedAt,
    ) {}
}
