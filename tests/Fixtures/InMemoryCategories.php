<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Fixtures;

use ArchIM\Catalog\Category\Categories;
use ArchIM\Catalog\Category\CategoryRef;

/** The category trees as entries see them, for model tests. */
final class InMemoryCategories implements Categories
{
    /** @var array<string, true> */
    private array $known = [];

    public function know(CategoryRef ...$categories): void
    {
        foreach ($categories as $category) {
            $this->known[(string) $category] = true;
        }
    }

    public function exists(CategoryRef $category): bool
    {
        return isset($this->known[(string) $category]);
    }
}
