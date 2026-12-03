<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Product;

use ArchIM\Catalog\PublishedLanguage\ProductId;

/**
 * Catalog's reading of Product's `*_withdrawn` events, an anti-corruption layer: the definition's id and kind, the fact version and
 * the moment from which no version is valid (exclusive end of the last version), in UTC.
 */
final readonly class WithdrawnProduct
{
    public const string PRODUCT_TYPE = 'public.product.product_type_withdrawn';
    public const string PACKAGE_TYPE = 'public.product.package_type_withdrawn';

    private function __construct(
        public ProductId $product,
        public string $kind,
        public int $version,
        public \DateTimeImmutable $withdrawnFrom,
    ) {}

    /** @param array<string, mixed> $payload as it arrives, decoded JSON */
    public static function fromPayload(string $publicName, array $payload): self
    {
        $kind = match ($publicName) {
            self::PRODUCT_TYPE => 'product-type',
            self::PACKAGE_TYPE => 'package-type',
            default => throw new \InvalidArgumentException('Not a withdrawal of a definition: ' . $publicName),
        };

        return new self(
            ProductId::of($payload['id']),
            $kind,
            (int) $payload['version'],
            new \DateTimeImmutable($payload['withdrawnFrom'])->setTimezone(new \DateTimeZone('UTC')),
        );
    }
}
