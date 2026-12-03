<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/** The identifier of a catalog entry, Catalog's own: never a product's identifier. */
final readonly class CatalogEntryId implements \Stringable
{
    public function __construct(public UuidInterface $value) {}

    public function __toString(): string
    {
        return $this->value->toString();
    }

    public static function ofString(string $value): self
    {
        return new self(Uuid::fromString($value));
    }

    public static function random(): self
    {
        return new self(Uuid::uuid4());
    }

    public function equals(self $other): bool
    {
        return $this->value->equals($other->value);
    }
}
