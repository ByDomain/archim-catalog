<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage;

use Assert\Assertion;

/**
 * A product definition as Catalog refers to it: the `id` of Product's public events (the string of the definition's
 * identifier, textual or a UUID). Catalog's own type; Product's classes are never used (module-conventions.md).
 */
final readonly class ProductId implements \Stringable
{
    private function __construct(public string $value) {}

    public static function of(string $value): self
    {
        Assertion::notBlank($value, 'A product id is not blank');
        Assertion::maxLength($value, 255, 'A product id has at most 255 characters');

        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
