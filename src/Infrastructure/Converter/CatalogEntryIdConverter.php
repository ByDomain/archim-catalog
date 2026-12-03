<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Converter;

use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use Ecotone\Messaging\Attribute\Converter;

/** The catalog entry's aggregate identifier in the event store metadata (`_aggregate_id`). */
final class CatalogEntryIdConverter
{
    #[Converter]
    public function convertTo(string|\Stringable $value): CatalogEntryId
    {
        return CatalogEntryId::ofString((string) $value);
    }

    #[Converter]
    public function convertFrom(CatalogEntryId $id): string
    {
        return (string) $id;
    }
}
