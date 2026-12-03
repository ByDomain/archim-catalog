<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\PublishedLanguage\ProductId;

/** The parties behind `product` at the moment `at`, in their roles, with their names then. */
final readonly class FindProductParties
{
    public function __construct(
        public ProductId $product,
        public \DateTimeImmutable $at,
    ) {}
}
