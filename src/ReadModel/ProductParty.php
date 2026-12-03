<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

/** A party in a role of a product (Product's vocabulary); `name` is null when Catalog does not know it or it was erased. */
final readonly class ProductParty
{
    public function __construct(
        public string $role,
        public string $party,
        public ?string $name,
    ) {}
}
