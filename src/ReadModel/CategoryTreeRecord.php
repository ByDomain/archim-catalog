<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Category\Category;

/**
 * A channel's whole category tree, to be edited: every category whatever its validity, with all its names, and the
 * version the revision is to be based on (`ReviseCategoryTree::$basedOn`), read together.
 */
final readonly class CategoryTreeRecord
{
    /** @param list<Category> $categories by id */
    public function __construct(
        public int $version,
        public array $categories,
    ) {}
}
