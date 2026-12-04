<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Config;

use Ecotone\Dbal\DbalBackedMessageChannelBuilder;
use Ecotone\Messaging\Channel\SimpleMessageChannelBuilder;

/**
 * Channels of Catalog, internal to it, so DBAL channels in Catalog's database. The runtime package loads
 * `extensionObjects()` and runs their consumers (`ecotone:run <channel>`); model tests use `inMemory()` instead.
 *
 * - `catalog.product_events` carries Product's public events Catalog follows (`CatalogProducts`, `ProductConnections`),
 *   received over the Distributed Bus, so that a failure is retried without blocking other consumers.
 * - `catalog.product_attribution_events` carries Product attribution's public events Catalog follows for the parties
 *   behind products (`ProductPartyLinks`).
 * - `catalog.party_events` carries Party's public events Catalog follows for the names of parties (`CatalogParties`).
 * - `catalog.housekeeping` carries work Catalog does after a change, outside its transaction (withdrawing the entries
 *   of a withdrawn definition, one message per entry).
 */
final class CatalogConfig
{
    public const string PRODUCT_EVENTS = 'catalog.product_events';
    public const string PRODUCT_ATTRIBUTION_EVENTS = 'catalog.product_attribution_events';
    public const string PARTY_EVENTS = 'catalog.party_events';
    public const string HOUSEKEEPING = 'catalog.housekeeping';

    /** @return list<object> */
    public static function extensionObjects(): array
    {
        return [
            DbalBackedMessageChannelBuilder::create(self::PRODUCT_EVENTS),
            DbalBackedMessageChannelBuilder::create(self::PRODUCT_ATTRIBUTION_EVENTS),
            DbalBackedMessageChannelBuilder::create(self::PARTY_EVENTS),
            DbalBackedMessageChannelBuilder::create(self::HOUSEKEEPING),
        ];
    }

    /** @return list<object> */
    public static function inMemory(): array
    {
        return [
            SimpleMessageChannelBuilder::createQueueChannel(self::PRODUCT_EVENTS),
            SimpleMessageChannelBuilder::createQueueChannel(self::PRODUCT_ATTRIBUTION_EVENTS),
            SimpleMessageChannelBuilder::createQueueChannel(self::PARTY_EVENTS),
            SimpleMessageChannelBuilder::createQueueChannel(self::HOUSEKEEPING),
        ];
    }
}
