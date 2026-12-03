<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Entry;

use Assert\Assertion;

/**
 * The language and, optionally, the market of a text: `pl`, `pl-PL`, `de-AT` (an ISO 639 language, an ISO 3166 region).
 * The market of an offer is its locale's region; the channel is a dimension of its own.
 */
final readonly class Locale implements \Stringable
{
    public const string PATTERN = '/^[a-z]{2,3}(?:-[A-Z]{2})?$/';

    private function __construct(public string $tag) {}

    public static function of(string $tag): self
    {
        Assertion::regex($tag, self::PATTERN, \sprintf('"%s" is not a locale such as pl or pl-PL', $tag));

        return new self($tag);
    }

    public function equals(self $other): bool
    {
        return $this->tag === $other->tag;
    }

    public function __toString(): string
    {
        return $this->tag;
    }
}
