<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Fixtures;

use ArchIM\Catalog\Entry\OfferableProducts;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Validity;

/** Product's definitions as Catalog knows them, for model tests: published from a date, until a withdrawal (exclusive). */
final class InMemoryOfferableProducts implements OfferableProducts
{
    /** @var array<string, array{from: \DateTimeImmutable, withdrawnFrom: ?\DateTimeImmutable}> */
    private array $products = [];

    public function publish(ProductId $product, \DateTimeImmutable $from): void
    {
        $this->products[(string) $product] = ['from' => $from, 'withdrawnFrom' => null];
    }

    public function withdraw(ProductId $product, \DateTimeImmutable $from): void
    {
        $this->products[(string) $product]['withdrawnFrom'] = $from;
    }

    public function withdrawnFrom(ProductId $product): ?\DateTimeImmutable
    {
        return $this->products[(string) $product]['withdrawnFrom'] ?? null;
    }

    public function isPublishedDuring(ProductId $product, Validity $validity): bool
    {
        $known = $this->products[(string) $product] ?? null;

        return $known !== null
            && $known['from'] <= $validity->validTo
            && ($known['withdrawnFrom'] === null || $known['withdrawnFrom'] > $validity->validFrom);
    }
}
