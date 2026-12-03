<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Converter;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Category\CategoryId;

/**
 * A category as stored and as published: names as a list, so that the shape does not depend on the locales.
 *
 * @internal
 */
final class CategoryShape
{
    /** @return array{id: string, parent: ?string, names: list<array{locale: string, name: string}>, validFrom: ?string, validTo: ?string} */
    public static function of(Category $category): array
    {
        return [
            'id' => (string) $category->id,
            'parent' => $category->parent === null ? null : (string) $category->parent,
            'names' => array_map(static fn(string $locale, string $name): array => ['locale' => $locale, 'name' => $name], array_keys($category->names), array_values($category->names)),
            ...StoredValues::validity($category->validity),
        ];
    }

    /** @param array{id: string, parent: ?string, names: list<array{locale: string, name: string}>, validFrom: ?string, validTo: ?string} $category */
    public static function toCategory(array $category): Category
    {
        return new Category(
            CategoryId::of($category['id']),
            $category['parent'] === null ? null : CategoryId::of($category['parent']),
            array_column($category['names'], 'name', 'locale'),
            StoredValues::toValidity(['validFrom' => $category['validFrom'], 'validTo' => $category['validTo']]),
        );
    }
}
