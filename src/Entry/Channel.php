<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Entry;

use Assert\Assertion;

/**
 * A sales channel an entry is offered in (`web`, `shop`, `marketplace-x`, …): Catalog's own vocabulary, configured per
 * customer, lowercase words joined by hyphens.
 */
final readonly class Channel implements \Stringable
{
    public const string PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/';

    private function __construct(public string $name) {}

    public static function of(string $name): self
    {
        Assertion::maxLength($name, 64, 'A channel has at most 64 characters');
        Assertion::regex($name, self::PATTERN, \sprintf('"%s" is not a channel: lowercase words joined by hyphens', $name));

        return new self($name);
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
