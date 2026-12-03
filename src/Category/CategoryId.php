<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Category;

use Assert\Assertion;

/** A category within the tree of one channel (`writing`, `ballpoint-pens`): lowercase words joined by hyphens. */
final readonly class CategoryId implements \Stringable
{
    private function __construct(public string $value) {}

    public static function of(string $value): self
    {
        Assertion::maxLength($value, 64, 'A category id has at most 64 characters');
        Assertion::regex($value, '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', \sprintf('"%s" is not a category id: lowercase words joined by hyphens', $value));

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
