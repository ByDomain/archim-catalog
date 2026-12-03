<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Entry;

use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;

/** The entries of a definition, read from the entries' read model. */
interface EntriesOfProducts
{
    /** @return list<CatalogEntryId> entries offering `$product` (drafts included) that are not withdrawn */
    public function notWithdrawn(ProductId $product): array;
}
