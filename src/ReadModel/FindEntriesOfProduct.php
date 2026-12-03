<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\PublishedLanguage\ProductId;

/** Every entry of a definition, whatever its state: the offers a new version of the definition reaches. */
final readonly class FindEntriesOfProduct
{
    public function __construct(public ProductId $product) {}
}
