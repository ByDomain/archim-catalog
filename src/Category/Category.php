<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Category;

use ArchIM\Catalog\Entry\Locale;
use ArchIM\Validity;
use Assert\Assertion;

/**
 * A category of a channel's tree: under `parent` (null for a root), with a name per locale, shown within its validity
 * (both ends inclusive) and only while its parent is.
 */
final readonly class Category
{
    /** @var array<string, string> name by locale */
    public array $names;

    /** @param array<string, string> $names name by locale, at least one */
    public function __construct(
        public CategoryId $id,
        public ?CategoryId $parent,
        array $names,
        public Validity $validity,
    ) {
        Assertion::notEmpty($names, \sprintf('Category %s has a name in at least one locale', $id));
        foreach ($names as $locale => $name) {
            Locale::of((string) $locale);
            Assertion::notBlank(trim($name), \sprintf('Category %s has a name in every locale it is named in', $id));
            Assertion::maxLength($name, 255, 'A category name has at most 255 characters');
        }
        Assertion::false($parent?->equals($id) ?? false, \sprintf('Category %s is not its own parent', $id));
        ksort($names);
        $this->names = $names;
    }
}
