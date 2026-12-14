<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure;

use ArchIM\Catalog\Completeness\CompletenessRules;
use ArchIM\Catalog\Completeness\ConfiguredCompletenessRules;
use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Party\CatalogParties;
use ArchIM\Catalog\Infrastructure\Product\CatalogProducts;
use ArchIM\Catalog\Infrastructure\Product\ProductConnections;
use ArchIM\Catalog\Infrastructure\ProductAttribution\ProductPartyLinks;
use ArchIM\Catalog\Infrastructure\PublicEvent\CatalogHistory;
use ArchIM\Catalog\Infrastructure\ReadModel\CatalogEntriesProjection;
use ArchIM\Catalog\Infrastructure\ReadModel\CategoriesProjection;
use ArchIM\Messaging\Assembly\ModuleAssembly;
use ArchIM\Messaging\Republication\RepublishableHistory;
use Interop\Queue\ConnectionFactory;

/**
 * Catalog in a deployment (ADR 0024): its namespace, its port with its default (the customer's requirements of
 * completeness per channel, none by default), its channels receiving Product's, Product attribution's and Party's
 * public events and its own housekeeping, its migration and its history (ADR 0010).
 */
final class CatalogAssembly implements ModuleAssembly
{
    public const string NAME = 'catalog';

    public function name(): string
    {
        return self::NAME;
    }

    public function namespaces(): array
    {
        return ['ArchIM\Catalog'];
    }

    public function ports(): array
    {
        return [CompletenessRules::class => CompletenessRules::class];
    }

    public function port(string $id, ConnectionFactory $connectionFactory): object
    {
        return match ($id) {
            CompletenessRules::class => new ConfiguredCompletenessRules(),
            default => throw new \InvalidArgumentException(\sprintf('Catalog has no port %s', $id)),
        };
    }

    /** `catalog.product_events`, `catalog.product_attribution_events`, `catalog.party_events` and `catalog.housekeeping`. */
    public function extensionObjects(): array
    {
        return CatalogConfig::extensionObjects();
    }

    /**
     * The tables commands read in their transaction, before any event of another module may have been received, and
     * those the HTTP API reads before their projection ran: Catalog's records of Product's definitions and
     * relationships, of Product attribution's links and of Party's names, the entries and the category trees.
     */
    public function schemaSql(): array
    {
        return [
            ...CatalogProducts::schemaSql(),
            ...ProductConnections::schemaSql(),
            ...ProductPartyLinks::schemaSql(),
            ...CatalogParties::schemaSql(),
            ...CatalogEntriesProjection::schemaSql(),
            ...CategoriesProjection::schemaSql(),
        ];
    }

    public function republishableHistory(): RepublishableHistory
    {
        return CatalogHistory::republishable();
    }
}
