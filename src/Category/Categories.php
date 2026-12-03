<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Category;

/** The category trees as read from their read model, for the entries placed in them. */
interface Categories
{
    public function exists(CategoryRef $category): bool;
}
