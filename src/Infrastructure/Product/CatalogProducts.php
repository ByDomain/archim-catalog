<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Product;

use ArchIM\Catalog\Entry\EntriesOfProducts;
use ArchIM\Catalog\Entry\OfferableProducts;
use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Converter\StoredValues;
use ArchIM\Catalog\Infrastructure\ReadModel\ReadModelConnection;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Messaging\MessageHeaders;
use ArchIM\Validity;
use Doctrine\DBAL\Connection;
use Ecotone\Messaging\Attribute\Asynchronous;
use Ecotone\Messaging\Attribute\Deduplicated;
use Ecotone\Messaging\Attribute\Parameter\Header;
use Ecotone\Messaging\Attribute\Parameter\Reference;
use Ecotone\Modelling\Attribute\Distributed;
use Ecotone\Modelling\Attribute\EventHandler;
use Ecotone\Modelling\CommandBus;
use Interop\Queue\ConnectionFactory;

/**
 * Catalog's own record of Product's definitions, fed by Product's public events: every published version (its number,
 * the moment it is valid from, its name and the definition as published) and the withdrawal of a definition, which also
 * sends the definition's entries to be withdrawn (`EntriesOfWithdrawnProducts`) in the same transaction. Product is
 * another deployment: the events arrive over the Distributed Bus, are deduplicated by their public id and handled on
 * Catalog's `catalog.product_events` DBAL channel. The tables are created by the module's migration: entries are
 * checked against them (`OfferableProducts`) before the first event arrives.
 *
 * Idempotent and independent of the order of delivery, as public-events.md requires: a published version is immutable,
 * so the first record of a version number wins; a withdrawal only sets the moment from which nothing is valid. Version
 * `n` of a definition is valid from its `validFrom` until the next version's or the withdrawal (exclusive), as in
 * Product. Definitions published before Catalog was deployed arrive when Product re-publishes its history (ADR 0010).
 */
final readonly class CatalogProducts implements OfferableProducts
{
    public const string PRODUCTS = 'catalog_products';
    public const string VERSIONS = 'catalog_product_versions';

    public function __construct(private ConnectionFactory $connectionFactory) {}

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.product_type_version_published')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: PublishedProductVersion::PRODUCT_TYPE, endpointId: 'catalog.product.product_type_version_published')]
    public function whenProductTypeVersionPublished(array $payload): void
    {
        $this->recordVersion(PublishedProductVersion::fromPayload(PublishedProductVersion::PRODUCT_TYPE, $payload));
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.package_type_version_published')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: PublishedProductVersion::PACKAGE_TYPE, endpointId: 'catalog.product.package_type_version_published')]
    public function whenPackageTypeVersionPublished(array $payload): void
    {
        $this->recordVersion(PublishedProductVersion::fromPayload(PublishedProductVersion::PACKAGE_TYPE, $payload));
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.product_type_withdrawn')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: WithdrawnProduct::PRODUCT_TYPE, endpointId: 'catalog.product.product_type_withdrawn')]
    public function whenProductTypeWithdrawn(
        array $payload,
        #[Header(MessageHeaders::PUBLIC_EVENT_OCCURRED_AT)]
        mixed $occurredAt,
        #[Reference]
        EntriesOfProducts $entries,
        #[Reference]
        CommandBus $commandBus,
    ): void {
        $this->withdraw(WithdrawnProduct::fromPayload(WithdrawnProduct::PRODUCT_TYPE, $payload), $occurredAt, $entries, $commandBus);
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.package_type_withdrawn')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: WithdrawnProduct::PACKAGE_TYPE, endpointId: 'catalog.product.package_type_withdrawn')]
    public function whenPackageTypeWithdrawn(
        array $payload,
        #[Header(MessageHeaders::PUBLIC_EVENT_OCCURRED_AT)]
        mixed $occurredAt,
        #[Reference]
        EntriesOfProducts $entries,
        #[Reference]
        CommandBus $commandBus,
    ): void {
        $this->withdraw(WithdrawnProduct::fromPayload(WithdrawnProduct::PACKAGE_TYPE, $payload), $occurredAt, $entries, $commandBus);
    }

    public function isPublishedDuring(ProductId $product, Validity $validity): bool
    {
        return (bool) $this->connection()->fetchOne(
            'SELECT 1 FROM ' . self::VERSIONS . ' v JOIN ' . self::PRODUCTS . ' p ON p.product_id = v.product_id
             WHERE v.product_id = :product
             GROUP BY p.withdrawn_from
             HAVING (CAST(:validTo AS timestamptz) IS NULL OR min(v.valid_from) <= CAST(:validTo AS timestamptz))
                AND (p.withdrawn_from IS NULL OR CAST(:validFrom AS timestamptz) IS NULL OR p.withdrawn_from > CAST(:validFrom AS timestamptz))',
            ['product' => (string) $product, ...StoredValues::validity($validity)],
        );
    }

    public function withdrawnFrom(ProductId $product): ?\DateTimeImmutable
    {
        $withdrawnFrom = $this->connection()->fetchOne('SELECT withdrawn_from FROM ' . self::PRODUCTS . ' WHERE product_id = :product', ['product' => (string) $product]);

        return \is_string($withdrawnFrom) ? new \DateTimeImmutable($withdrawnFrom)->setTimezone(new \DateTimeZone('UTC')) : null;
    }

    /**
     * The tables; idempotent. Run by the module's migration.
     *
     * @return list<string>
     */
    public static function schemaSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::PRODUCTS . ' (
                product_id TEXT PRIMARY KEY,
                kind TEXT NOT NULL,
                withdrawn_from TIMESTAMPTZ
            )',
            'CREATE TABLE IF NOT EXISTS ' . self::VERSIONS . ' (
                product_id TEXT NOT NULL,
                version_number INTEGER NOT NULL,
                fact_version INTEGER NOT NULL,
                valid_from TIMESTAMPTZ NOT NULL,
                name TEXT NOT NULL,
                definition JSONB NOT NULL,
                PRIMARY KEY (product_id, version_number)
            )',
        ];
    }

    private function recordVersion(PublishedProductVersion $version): void
    {
        $connection = $this->connection();
        $connection->executeStatement(
            'INSERT INTO ' . self::PRODUCTS . ' (product_id, kind) VALUES (:product, :kind) ON CONFLICT (product_id) DO NOTHING',
            ['product' => (string) $version->product, 'kind' => $version->kind],
        );
        $connection->executeStatement(
            'INSERT INTO ' . self::VERSIONS . ' (product_id, version_number, fact_version, valid_from, name, definition)
             VALUES (:product, :versionNumber, :version, :validFrom, :name, :definition)
             ON CONFLICT (product_id, version_number) DO NOTHING',
            [
                'product' => (string) $version->product,
                'versionNumber' => $version->versionNumber,
                'version' => $version->version,
                'validFrom' => StoredValues::date($version->validFrom),
                'name' => $version->name,
                'definition' => json_encode($version->definition, \JSON_THROW_ON_ERROR),
            ],
        );
    }

    /**
     * The withdrawal is recorded and the entries existing then are sent to be withdrawn in one transaction, so that an
     * entry created afterwards meets the recorded withdrawal (`CatalogEntry` refuses to outlive it).
     */
    private function withdraw(WithdrawnProduct $withdrawal, mixed $occurredAt, EntriesOfProducts $entries, CommandBus $commandBus): void
    {
        $this->recordWithdrawal($withdrawal);
        EntriesOfWithdrawnProducts::withdrawEntriesOf($withdrawal, new \DateTimeImmutable('@' . (int) $occurredAt), $entries, $commandBus);
    }

    private function recordWithdrawal(WithdrawnProduct $withdrawal): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::PRODUCTS . ' (product_id, kind, withdrawn_from) VALUES (:product, :kind, :withdrawnFrom)
             ON CONFLICT (product_id) DO UPDATE SET withdrawn_from = EXCLUDED.withdrawn_from',
            ['product' => (string) $withdrawal->product, 'kind' => $withdrawal->kind, 'withdrawnFrom' => StoredValues::date($withdrawal->withdrawnFrom)],
        );
    }

    private function connection(): Connection
    {
        return ReadModelConnection::of($this->connectionFactory);
    }
}
