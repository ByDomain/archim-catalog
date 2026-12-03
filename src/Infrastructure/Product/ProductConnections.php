<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Product;

use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Converter\StoredValues;
use ArchIM\Catalog\Infrastructure\ReadModel\ReadModelConnection;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Messaging\MessageHeaders;
use Doctrine\DBAL\Connection;
use Ecotone\Messaging\Attribute\Asynchronous;
use Ecotone\Messaging\Attribute\Deduplicated;
use Ecotone\Modelling\Attribute\Distributed;
use Ecotone\Modelling\Attribute\EventHandler;
use Interop\Queue\ConnectionFactory;

/**
 * Catalog's own record of Product's relationships between definitions and of its product–party links, fed by Product's
 * public events on `catalog.product_events` (Distributed Bus, deduplicated by public id), an anti-corruption layer of
 * its own: a `{type, value}` product identifier becomes Catalog's `ProductId` by its value. Read by the related offers,
 * the parties of a product and completeness (`DbalCatalogQueries`).
 *
 * Idempotent and independent of the order of delivery: each row keeps the version of the last fact applied, and a fact
 * older than it changes nothing. An invalidation arriving before the addition records the end of the validity in a row
 * not yet `added`, which the queries skip; the addition then fills in what it carries and keeps the later end.
 * Relationships and links of definitions published before Catalog was deployed arrive when Product re-publishes its
 * history (ADR 0010).
 */
final readonly class ProductConnections
{
    public const string RELATIONSHIPS = 'catalog_product_relationships';
    public const string LINKS = 'catalog_product_party_links';
    public const string RELATIONSHIP_ADDED = 'public.product.product_relationship_added';
    public const string RELATIONSHIP_INVALIDATED = 'public.product.product_relationship_invalidated';
    public const string LINK_ADDED = 'public.product.product_party_link_added';
    public const string LINK_INVALIDATED = 'public.product.product_party_link_invalidated';

    public function __construct(private ConnectionFactory $connectionFactory) {}

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.relationship_added')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: self::RELATIONSHIP_ADDED, endpointId: 'catalog.product.relationship_added')]
    public function whenRelationshipAdded(array $payload): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::RELATIONSHIPS . ' AS r (relationship_id, from_product, type, to_product, is_symmetric, valid_from, valid_to, version, added)
             VALUES (:id, :from, :type, :to, :symmetric, :validFrom, :validTo, :version, true)
             ON CONFLICT (relationship_id) DO UPDATE SET is_symmetric = EXCLUDED.is_symmetric, valid_from = EXCLUDED.valid_from, added = true,
                valid_to = CASE WHEN r.version > EXCLUDED.version THEN r.valid_to ELSE EXCLUDED.valid_to END,
                version = GREATEST(r.version, EXCLUDED.version)',
            [
                'id' => $payload['id'],
                'from' => (string) self::product($payload['from']),
                'type' => $payload['type'],
                'to' => (string) self::product($payload['to']),
                'symmetric' => $payload['symmetric'] ? 'true' : 'false',
                'validFrom' => self::moment($payload['validFrom']),
                'validTo' => self::moment($payload['validTo']),
                'version' => (int) $payload['version'],
            ],
        );
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.relationship_invalidated')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: self::RELATIONSHIP_INVALIDATED, endpointId: 'catalog.product.relationship_invalidated')]
    public function whenRelationshipInvalidated(array $payload): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::RELATIONSHIPS . ' AS r (relationship_id, from_product, type, to_product, is_symmetric, valid_from, valid_to, version, added)
             VALUES (:id, :from, :type, :to, false, NULL, :validTo, :version, false)
             ON CONFLICT (relationship_id) DO UPDATE SET valid_to = EXCLUDED.valid_to, version = EXCLUDED.version WHERE r.version < EXCLUDED.version',
            [
                'id' => $payload['id'],
                'from' => (string) self::product($payload['from']),
                'type' => $payload['type'],
                'to' => (string) self::product($payload['to']),
                'validTo' => self::moment($payload['validTo']),
                'version' => (int) $payload['version'],
            ],
        );
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.party_link_added')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: self::LINK_ADDED, endpointId: 'catalog.product.party_link_added')]
    public function whenPartyLinkAdded(array $payload): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::LINKS . ' AS l (link_id, product, role, party_id, valid_from, valid_to, version, added)
             VALUES (:id, :product, :role, :party, :validFrom, :validTo, :version, true)
             ON CONFLICT (link_id) DO UPDATE SET valid_from = EXCLUDED.valid_from, added = true,
                valid_to = CASE WHEN l.version > EXCLUDED.version THEN l.valid_to ELSE EXCLUDED.valid_to END,
                version = GREATEST(l.version, EXCLUDED.version)',
            [
                'id' => $payload['id'],
                'product' => (string) self::product($payload['product']),
                'role' => $payload['role'],
                'party' => $payload['party'],
                'validFrom' => self::moment($payload['validFrom']),
                'validTo' => self::moment($payload['validTo']),
                'version' => (int) $payload['version'],
            ],
        );
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product.party_link_invalidated')]
    #[Asynchronous(CatalogConfig::PRODUCT_EVENTS)]
    #[EventHandler(listenTo: self::LINK_INVALIDATED, endpointId: 'catalog.product.party_link_invalidated')]
    public function whenPartyLinkInvalidated(array $payload): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::LINKS . ' AS l (link_id, product, role, party_id, valid_from, valid_to, version, added)
             VALUES (:id, :product, :role, :party, NULL, :validTo, :version, false)
             ON CONFLICT (link_id) DO UPDATE SET valid_to = EXCLUDED.valid_to, version = EXCLUDED.version WHERE l.version < EXCLUDED.version',
            [
                'id' => $payload['id'],
                'product' => (string) self::product($payload['product']),
                'role' => $payload['role'],
                'party' => $payload['party'],
                'validTo' => self::moment($payload['validTo']),
                'version' => (int) $payload['version'],
            ],
        );
    }

    /**
     * Catalog's id of a product from Product's `{type, value}` identifier: its value, the `id` of Product's definition events.
     *
     * @param array{type: string, value: string} $identifier
     */
    public static function product(array $identifier): ProductId
    {
        return ProductId::of($identifier['value']);
    }

    /**
     * The tables; idempotent. Run by the module's migration.
     *
     * @return list<string>
     */
    public static function schemaSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::RELATIONSHIPS . ' (
                relationship_id UUID PRIMARY KEY,
                from_product TEXT NOT NULL,
                type TEXT NOT NULL,
                to_product TEXT NOT NULL,
                is_symmetric BOOLEAN NOT NULL,
                valid_from TIMESTAMPTZ,
                valid_to TIMESTAMPTZ,
                version INTEGER NOT NULL,
                added BOOLEAN NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS ' . self::RELATIONSHIPS . '_from ON ' . self::RELATIONSHIPS . ' (from_product)',
            'CREATE INDEX IF NOT EXISTS ' . self::RELATIONSHIPS . '_to ON ' . self::RELATIONSHIPS . ' (to_product)',
            'CREATE TABLE IF NOT EXISTS ' . self::LINKS . ' (
                link_id UUID PRIMARY KEY,
                product TEXT NOT NULL,
                role TEXT NOT NULL,
                party_id UUID NOT NULL,
                valid_from TIMESTAMPTZ,
                valid_to TIMESTAMPTZ,
                version INTEGER NOT NULL,
                added BOOLEAN NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS ' . self::LINKS . '_product ON ' . self::LINKS . ' (product)',
        ];
    }

    /** A moment of Product's events in UTC, or null when it is an open end. */
    private static function moment(?string $moment): ?string
    {
        return $moment === null ? null : StoredValues::date(new \DateTimeImmutable($moment)->setTimezone(new \DateTimeZone('UTC')));
    }

    private function connection(): Connection
    {
        return ReadModelConnection::of($this->connectionFactory);
    }
}
