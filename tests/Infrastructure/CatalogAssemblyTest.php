<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure;

use ArchIM\Catalog\Completeness\CompletenessRules;
use ArchIM\Catalog\Completeness\ConfiguredCompletenessRules;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Party\CatalogParties;
use ArchIM\Catalog\Infrastructure\Product\CatalogProducts;
use ArchIM\Catalog\Infrastructure\Product\ProductConnections;
use ArchIM\Catalog\Infrastructure\ProductAttribution\ProductPartyLinks;
use ArchIM\Catalog\Infrastructure\PublicEvent\CatalogHistory;
use ArchIM\Catalog\Infrastructure\ReadModel\CatalogEntriesProjection;
use ArchIM\Catalog\Infrastructure\ReadModel\CategoriesProjection;
use Ecotone\Dbal\DbalBackedMessageChannelBuilder;
use Enqueue\Dbal\DbalConnectionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CatalogAssemblyTest extends TestCase
{
    /** A customer that has not configured requirements has none: every entry is complete in every channel. */
    #[Test]
    public function the_requirements_of_completeness_are_a_port_with_none_by_default(): void
    {
        $assembly = new CatalogAssembly();

        self::assertSame([CompletenessRules::class => CompletenessRules::class], $assembly->ports());
        $rules = $assembly->port(CompletenessRules::class, self::connectionFactory());
        self::assertInstanceOf(ConfiguredCompletenessRules::class, $rules);
        self::assertEquals(new ConfiguredCompletenessRules(), $rules);
        self::assertSame([], $rules->requirementsOf(Channel::of('web'))->locales);
    }

    #[Test]
    public function a_service_id_that_is_not_a_port_has_no_default(): void
    {
        $this->expectExceptionMessage('Catalog has no port ' . ConfiguredCompletenessRules::class);

        new CatalogAssembly()->port(ConfiguredCompletenessRules::class, self::connectionFactory());
    }

    #[Test]
    public function the_module_is_reached_at_its_name_and_resolved_from_its_namespace(): void
    {
        $assembly = new CatalogAssembly();

        self::assertSame('catalog', $assembly->name());
        self::assertSame(['ArchIM\Catalog'], $assembly->namespaces());
    }

    /** The public events of Product, Product attribution and Party, and Catalog's own housekeeping, on channels of its own. */
    #[Test]
    public function its_channels_receive_other_modules_events_and_its_housekeeping(): void
    {
        $channels = array_map(static fn(object $channel): string => $channel instanceof DbalBackedMessageChannelBuilder ? $channel->getMessageChannelName() : $channel::class, new CatalogAssembly()->extensionObjects());

        self::assertSame([CatalogConfig::PRODUCT_EVENTS, CatalogConfig::PRODUCT_ATTRIBUTION_EVENTS, CatalogConfig::PARTY_EVENTS, CatalogConfig::HOUSEKEEPING], $channels);
    }

    /** Every statement of each table read before its events or projection arrive, its indexes too. */
    #[Test]
    public function its_migration_creates_the_tables_read_before_their_events(): void
    {
        self::assertSame(
            [
                ...CatalogProducts::schemaSql(),
                ...ProductConnections::schemaSql(),
                ...ProductPartyLinks::schemaSql(),
                ...CatalogParties::schemaSql(),
                ...CatalogEntriesProjection::schemaSql(),
                ...CategoriesProjection::schemaSql(),
            ],
            new CatalogAssembly()->schemaSql(),
        );
    }

    #[Test]
    public function it_re_publishes_its_history(): void
    {
        self::assertEquals(CatalogHistory::republishable(), new CatalogAssembly()->republishableHistory());
    }

    private static function connectionFactory(): DbalConnectionFactory
    {
        return new DbalConnectionFactory('pgsql://archim:archim@localhost:1/none');
    }
}
