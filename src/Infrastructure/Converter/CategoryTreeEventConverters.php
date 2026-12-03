<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Converter;

use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Event\CategoryTreeRevised;
use Ecotone\Messaging\Attribute\Converter;

/** Hand-written converters of the events of the `catalog_category_tree` stream, in the shape of `CategoryShape`. */
final class CategoryTreeEventConverters
{
    #[Converter]
    public function fromRevised(CategoryTreeRevised $event): array
    {
        return [
            'channel' => (string) $event->channel,
            'categories' => array_map(CategoryShape::of(...), $event->categories),
            'revisedAt' => StoredValues::date($event->revisedAt),
        ];
    }

    #[Converter]
    public function toRevised(array $event): CategoryTreeRevised
    {
        return new CategoryTreeRevised(Channel::of($event['channel']), array_map(CategoryShape::toCategory(...), $event['categories']), StoredValues::toDate($event['revisedAt']));
    }
}
