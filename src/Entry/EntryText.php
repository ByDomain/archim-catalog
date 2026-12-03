<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Entry;

use Assert\Assertion;

/** The commercial name and description of an entry in one locale. */
final readonly class EntryText
{
    public function __construct(
        public Locale $locale,
        public string $name,
        public string $description = '',
    ) {
        Assertion::notBlank(trim($name), 'An entry has a name in every locale it has a text in');
        Assertion::maxLength($name, 255, 'A name has at most 255 characters');
    }
}
