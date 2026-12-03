<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage;

use ArchIM\Catalog\CatalogTestSupport;
use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\Fixtures\Entries;
use ArchIM\Catalog\Fixtures\InMemoryCategories;
use ArchIM\Catalog\Fixtures\InMemoryOfferableProducts;
use ArchIM\Catalog\Fixtures\SyndicationStandIn;
use ArchIM\Catalog\PublishedLanguage\Command\CreateCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\PublishCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCategoryTree;
use ArchIM\Catalog\PublishedLanguage\Command\WithdrawCatalogEntry;
use ArchIM\Contract\Catalog\CatalogContract;
use ArchIM\Messaging\PublicEvent as PublicEventContract;
use ArchIM\Messaging\PublicEventPayload;
use ArchIM\Testing\JsonSchemaContract;
use ArchIM\Validity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JSON contracts of Catalog's public events, from both sides: what Catalog publishes matches its schemas, every
 * example is accepted, and a consumer in another deployment follows the offer from the examples and from what Catalog
 * publishes.
 */
final class ContractTest extends TestCase
{
    public const string PUBLIC_EVENTS = CatalogContract::PUBLIC_EVENTS;

    /** @return iterable<string, array{string}> */
    public static function schema_provider(): iterable
    {
        foreach (glob(self::PUBLIC_EVENTS . 'public.*.json') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    #[Test]
    #[DataProvider('schema_provider')]
    public function every_example_of_a_schema_matches_it(string $schemaFile): void
    {
        foreach (JsonSchemaContract::examples($schemaFile) as $example) {
            JsonSchemaContract::assertMatches($schemaFile, $example);
        }
    }

    #[Test]
    public function every_public_event_has_a_schema_named_after_it_and_no_schema_is_left_over(): void
    {
        $names = [];
        foreach (glob(__DIR__ . '/../../src/PublishedLanguage/PublicEvent/*.php') ?: [] as $file) {
            /** @var class-string<PublicEventContract> $class */
            $class = __NAMESPACE__ . '\\PublicEvent\\' . basename($file, '.php');
            $names[] = $class::publicName() . '.json';
        }

        self::assertEqualsCanonicalizing(array_map(basename(...), glob(self::PUBLIC_EVENTS . 'public.*.json') ?: []), $names);
        self::assertFileExists(self::PUBLIC_EVENTS . 'catalog.definitions.json');
    }

    /** A new public event is re-publishable to a consumer deployed later (ADR 0010) unless it starts work elsewhere. */
    #[Test]
    public function every_public_event_with_a_schema_can_be_re_published(): void
    {
        $schemas = array_map(static fn(string $file): string => basename($file, '.json'), glob(self::PUBLIC_EVENTS . 'public.*.json') ?: []);

        self::assertEqualsCanonicalizing($schemas, RepublishablePublicEvents::PUBLIC_EVENTS);
    }

    #[Test]
    public function the_public_events_catalog_publishes_match_their_schemas_and_a_consumer_follows_them(): void
    {
        $products = new InMemoryOfferableProducts();
        $products->publish($pen = ProductId::of('pen-p100'), new \DateTimeImmutable('2026-12-01T00:00:00+00:00'));
        $products->publish($bundle = ProductId::of('0b9e6a52-3c1d-4e8f-a7b6-5d4c3b2a1f0e'), new \DateTimeImmutable('2026-12-01T00:00:00+00:00'));
        $categories = new InMemoryCategories();
        $categories->know($ballpoint = new CategoryRef(Channel::of('web'), CategoryId::of('ballpoint-pens')));
        $ecotone = CatalogTestSupport::bootstrap($products, $categories);
        $entries = CatalogTestSupport::entries($ecotone);
        $at = new \DateTimeImmutable('2026-11-20T09:00:00+00:00');
        CatalogTestSupport::categoryTrees($ecotone)->revise(new ReviseCategoryTree(Channel::of('web'), [
            new Category(CategoryId::of('pens'), null, ['pl-PL' => 'Pióra i długopisy'], Validity::always()),
            new Category(CategoryId::of('ballpoint-pens'), CategoryId::of('pens'), ['pl-PL' => 'Długopisy', 'de-DE' => 'Kugelschreiber'], Validity::from(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'))),
        ], null, $at));
        $penEntry = CatalogEntryId::random();
        $bundleEntry = CatalogEntryId::random();
        $entries->create(new CreateCatalogEntry($penEntry, $pen, Entries::pen(), $at));
        $entries->create(new CreateCatalogEntry($bundleEntry, $bundle, Entries::pen(name: 'Zestaw laptopowy', channels: ['marketplace-x']), $at));
        $entries->publish(new PublishCatalogEntry($penEntry, $at));
        $entries->publish(new PublishCatalogEntry($bundleEntry, $at));
        $pro = Entries::pen(name: 'Długopis P-100 Pro', channels: ['web']);
        $entries->revise(new ReviseCatalogEntry($penEntry, new EntryContent($pro->texts, $pro->channels, $pro->validity, $pro->metadata, [$ballpoint]), $at));
        $entries->withdraw(new WithdrawCatalogEntry($bundleEntry, new \DateTimeImmutable('2027-01-01T00:00:00+00:00'), WithdrawalReason::PRODUCT_WITHDRAWN, $at));
        $syndication = new SyndicationStandIn();

        $published = array_filter($ecotone->getRecordedEvents(), static fn(object $event): bool => $event instanceof PublicEventContract);
        foreach (array_reverse($published) as $event) {
            $payload = json_decode(PublicEventPayload::toJson($event), true, flags: \JSON_THROW_ON_ERROR);
            JsonSchemaContract::assertMatches(self::PUBLIC_EVENTS . $event::publicName() . '.json', $payload);
            $syndication->receive($event::publicName(), $payload);
        }

        self::assertCount(5, $published);
        self::assertSame([(string) $penEntry => 'Długopis P-100 Pro'], $syndication->offeredIn('web', 'pl-PL'), 'delivered in reverse, followed by version');
        self::assertSame([(string) $penEntry => 'Długopis P-100 Pro'], $syndication->offeredIn('web', 'pl-PL', 'pens'), 'under a category above its own');
        self::assertSame([], $syndication->offeredIn('shop', 'pl-PL'), 'no longer in the shop');
        self::assertSame([], $syndication->offeredIn('marketplace-x', 'pl-PL'), 'withdrawn');
    }

    #[Test]
    #[DataProvider('schema_provider')]
    public function a_consumer_in_another_deployment_reads_every_example(string $schemaFile): void
    {
        $syndication = new SyndicationStandIn();

        foreach (JsonSchemaContract::examples($schemaFile) as $example) {
            $syndication->receive(basename($schemaFile, '.json'), $example);
        }

        self::assertNotSame([], [...$syndication->entries, ...$syndication->trees]);
    }

    #[Test]
    public function schemas_reject_what_a_consumer_could_not_read(): void
    {
        $published = self::PUBLIC_EVENTS . 'public.catalog.catalog_entry_published.json';
        $example = JsonSchemaContract::examples($published)[0];

        JsonSchemaContract::assertRejects($published, ['channels' => []] + $example);
        JsonSchemaContract::assertRejects($published, ['channels' => ['Web']] + $example);
        JsonSchemaContract::assertRejects($published, ['texts' => [['locale' => 'polish', 'name' => 'Długopis', 'description' => '']]] + $example);
        JsonSchemaContract::assertRejects($published, ['texts' => [['locale' => 'pl-PL', 'name' => '', 'description' => '']]] + $example);
        $withdrawn = self::PUBLIC_EVENTS . 'public.catalog.catalog_entry_withdrawn.json';
        JsonSchemaContract::assertRejects($withdrawn, ['reason' => 'expired'] + JsonSchemaContract::examples($withdrawn)[0]);
        JsonSchemaContract::assertRejects($published, ['categories' => [['channel' => 'web']]] + $example);
        $tree = self::PUBLIC_EVENTS . 'public.catalog.category_tree_changed.json';
        $category = JsonSchemaContract::examples($tree)[0];
        JsonSchemaContract::assertRejects($tree, ['categories' => [['id' => 'Pens', 'parent' => null, 'names' => [['locale' => 'pl', 'name' => 'Pióra']], 'validFrom' => null, 'validTo' => null]]] + $category);
        JsonSchemaContract::assertRejects($tree, ['categories' => [['id' => 'pens', 'parent' => null, 'names' => [], 'validFrom' => null, 'validTo' => null]]] + $category);
    }
}
