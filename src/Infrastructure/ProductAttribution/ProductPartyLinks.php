<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\ProductAttribution;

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
 * Catalog's own record of the parties behind products, fed by Product attribution's public events on
 * `catalog.product_attribution_events` (Distributed Bus, deduplicated by public id), an anti-corruption layer of its own:
 * a `{type, value}` product identifier becomes Catalog's `ProductId` by its value. Read by the parties of a product and
 * completeness (`DbalCatalogQueries`). Product attribution is optional (ADR 0020): where it does not run, no link
 * arrives and a product has no parties in Catalog.
 *
 * Idempotent and independent of the order of delivery: each row keeps the version of the last fact applied, and a fact
 * older than it changes nothing. An invalidation arriving before the addition records the end of the validity in a row
 * not yet `added`, which the queries skip; the addition then fills in what it carries and keeps the later end. Links
 * added before Catalog was deployed arrive when Product attribution re-publishes its history (ADR 0010).
 */
final readonly class ProductPartyLinks
{
    public const string TABLE = 'catalog_product_party_links';
    public const string LINK_ADDED = 'public.product_attribution.product_party_link_added';
    public const string LINK_INVALIDATED = 'public.product_attribution.product_party_link_invalidated';

    public function __construct(private ConnectionFactory $connectionFactory) {}

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product_attribution.link_added')]
    #[Asynchronous(CatalogConfig::PRODUCT_ATTRIBUTION_EVENTS)]
    #[EventHandler(listenTo: self::LINK_ADDED, endpointId: 'catalog.product_attribution.link_added')]
    public function whenLinkAdded(array $payload): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::TABLE . ' AS l (link_id, product, role, party_id, valid_from, valid_to, version, added)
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
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.product_attribution.link_invalidated')]
    #[Asynchronous(CatalogConfig::PRODUCT_ATTRIBUTION_EVENTS)]
    #[EventHandler(listenTo: self::LINK_INVALIDATED, endpointId: 'catalog.product_attribution.link_invalidated')]
    public function whenLinkInvalidated(array $payload): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::TABLE . ' AS l (link_id, product, role, party_id, valid_from, valid_to, version, added)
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
     * Catalog's id of a product from the `{type, value}` identifier Product attribution publishes: its value, the `id` of
     * Product's definition events.
     *
     * @param array{type: string, value: string} $identifier
     */
    public static function product(array $identifier): ProductId
    {
        return ProductId::of($identifier['value']);
    }

    /**
     * The table; idempotent. Run by the module's migration.
     *
     * @return list<string>
     */
    public static function schemaSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                link_id UUID PRIMARY KEY,
                product TEXT NOT NULL,
                role TEXT NOT NULL,
                party_id UUID NOT NULL,
                valid_from TIMESTAMPTZ,
                valid_to TIMESTAMPTZ,
                version INTEGER NOT NULL,
                added BOOLEAN NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS ' . self::TABLE . '_product ON ' . self::TABLE . ' (product)',
        ];
    }

    /** A moment of Product attribution's events in UTC, or null when it is an open end. */
    private static function moment(?string $moment): ?string
    {
        return $moment === null ? null : StoredValues::date(new \DateTimeImmutable($moment)->setTimezone(new \DateTimeZone('UTC')));
    }

    private function connection(): Connection
    {
        return ReadModelConnection::of($this->connectionFactory);
    }
}
