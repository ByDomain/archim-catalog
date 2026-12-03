<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Product;

use ArchIM\Catalog\PublishedLanguage\ProductId;

/**
 * Catalog's reading of Product's `*_version_published` events, an anti-corruption layer: the definition's id, kind,
 * fact version, version number, the moment it is valid from (in UTC), its name, and the published definition kept as it
 * came for the search of phase 3b. Product's classes are never used; only its schemas are shared.
 */
final readonly class PublishedProductVersion
{
    public const string PRODUCT_TYPE = 'public.product.product_type_version_published';
    public const string PACKAGE_TYPE = 'public.product.package_type_version_published';

    /** @param array<string, mixed> $definition */
    private function __construct(
        public ProductId $product,
        public string $kind,
        public int $version,
        public int $versionNumber,
        public \DateTimeImmutable $validFrom,
        public string $name,
        public array $definition,
    ) {}

    /** @param array<string, mixed> $payload as it arrives, decoded JSON */
    public static function fromPayload(string $publicName, array $payload): self
    {
        $kind = match ($publicName) {
            self::PRODUCT_TYPE => 'product-type',
            self::PACKAGE_TYPE => 'package-type',
            default => throw new \InvalidArgumentException('Not a published version of a definition: ' . $publicName),
        };

        return new self(
            ProductId::of($payload['id']),
            $kind,
            (int) $payload['version'],
            (int) $payload['versionNumber'],
            new \DateTimeImmutable($payload['validFrom'])->setTimezone(new \DateTimeZone('UTC')),
            $payload['definition']['name'],
            $payload['definition'],
        );
    }
}
