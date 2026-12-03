<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\EntryText;
use ArchIM\Catalog\Entry\Locale;
use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Product\PublishedProductVersion;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryGateway;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\CategoryTreeGateway;
use ArchIM\Catalog\PublishedLanguage\Command\CreateCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\PublishCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCategoryTree;
use ArchIM\Catalog\PublishedLanguage\Exception\CatalogEntryNotAllowed;
use ArchIM\Catalog\PublishedLanguage\Exception\CategoryTreeChangedMeanwhile;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Catalog\ReadModel\CatalogQueriesGateway;
use ArchIM\Catalog\ReadModel\CategoryRecord;
use ArchIM\Catalog\ReadModel\FeatureFilter;
use ArchIM\Catalog\ReadModel\FindCategories;
use ArchIM\Catalog\ReadModel\OfferRecord;
use ArchIM\Catalog\ReadModel\SearchOffer;
use ArchIM\Contract\Product\ProductContract;
use ArchIM\Messaging\MessageHeaders;
use ArchIM\Testing\JsonSchemaContract;
use ArchIM\Validity;
use Ecotone\Lite\Test\FlowTestSupport;
use Ecotone\Messaging\Conversion\MediaType;
use Ecotone\Modelling\EventBus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/**
 * Categories and search on real PostgreSQL (phase 3b): a channel's category tree shown at a moment, and the offer of the
 * channel narrowed by words, a category and the ones below it, features of the definition version valid then and
 * entry metadata. Each test has a channel of its own: the database is shared by the integration tests.
 */
#[Group('integration')]
final class CatalogSearchIntegrationTest extends TestCase
{
    private const string PRODUCT_SCHEMAS = ProductContract::PUBLIC_EVENTS;
    private const string AT = '2026-11-20T09:00:00+00:00';
    private const string ASKED_AT = '2027-01-15T00:00:00+00:00';

    private Channel $channel;

    protected function setUp(): void
    {
        CatalogDatabase::requireDatabase($this);
        $this->channel = Channel::of('web-' . bin2hex(random_bytes(5)));
    }

    #[Test]
    public function a_category_is_shown_while_it_and_every_category_above_it_are_valid(): void
    {
        $ecotone = $this->catalogWithTree();

        self::assertSame(
            [['pens', null, 'Pióra i długopisy'], ['ballpoint-pens', 'pens', 'Długopisy'], ['winter-sale', null, 'Zimowa wyprzedaż']],
            $this->categories($ecotone, self::ASKED_AT),
            'the archive and the category below it are no longer shown',
        );
        self::assertSame([['pens', null, 'Pióra i długopisy'], ['ballpoint-pens', 'pens', 'Długopisy']], $this->categories($ecotone, '2027-03-01T00:00:00+00:00'));
        self::assertSame([['archive', null, 'Archiwum'], ['old-pens', 'archive', null]], array_slice($this->categories($ecotone, '2025-06-01T00:00:00+00:00'), 0, 2), 'named only in another locale');
    }

    #[Test]
    public function the_offer_is_narrowed_by_words_categories_features_and_metadata(): void
    {
        $ecotone = $this->catalogWithTree();
        $pen = $this->product('Pen P-100', [['name' => 'colour', 'mandatory' => true, 'constraint' => ['type' => 'ALLOWED_VALUES', 'allowedValues' => ['blue', 'black']]], ['name' => 'length', 'mandatory' => false, 'constraint' => ['type' => 'NUMERIC_RANGE', 'min' => 100, 'max' => 160]]]);
        $fountain = $this->product('Fountain F-1', [['name' => 'colour', 'mandatory' => true, 'constraint' => ['type' => 'ALLOWED_VALUES', 'allowedValues' => ['red']]]]);
        $this->deliver($ecotone, $pen, $fountain);
        $ballpoint = $this->entry($ecotone, $pen, 'Długopis P-100', 'Długopis kulkowy', ['ballpoint-pens'], ['campaign' => 'winter-2026', 'badge' => 'new']);
        $onSale = $this->entry($ecotone, $pen, 'Długopis P-100 w promocji', 'Taniej', ['winter-sale'], ['campaign' => 'winter-2026']);
        $inkPen = $this->entry($ecotone, $fountain, 'Pióro wieczne F-1', 'Stalówka ze złota', ['pens'], ['badge' => 'new']);

        self::assertSame([$ballpoint, $onSale, $inkPen], $this->search($ecotone));
        self::assertSame([$ballpoint, $inkPen], $this->search($ecotone, category: 'pens'), 'a category and the ones below it');
        self::assertSame([$ballpoint], $this->search($ecotone, category: 'ballpoint-pens'));
        self::assertSame([$onSale], $this->search($ecotone, category: 'winter-sale'));
        self::assertSame([], $this->search($ecotone, category: 'winter-sale', at: '2027-03-01T00:00:00+00:00'), 'the sale is over');
        self::assertSame([$ballpoint, $onSale], $this->search($ecotone, text: 'długopis'), 'words of the name, any case');
        self::assertSame([$inkPen], $this->search($ecotone, text: 'stalówka'), 'words of the description');
        self::assertSame([$inkPen], $this->search($ecotone, text: 'fountain'), 'words of the definition\'s name');
        self::assertSame([$ballpoint], $this->search($ecotone, text: 'długopis -promocji'), 'web search syntax');
        self::assertSame([$ballpoint, $onSale], $this->search($ecotone, features: [new FeatureFilter('colour', 'blue')]), 'an allowed value');
        self::assertSame([$inkPen], $this->search($ecotone, features: [new FeatureFilter('colour', 'red')]));
        self::assertSame([$ballpoint, $onSale], $this->search($ecotone, features: [new FeatureFilter('length', '120')]), 'within a numeric range');
        self::assertSame([], $this->search($ecotone, features: [new FeatureFilter('length', '200')]));
        self::assertSame([], $this->search($ecotone, features: [new FeatureFilter('length', 'long')]), 'not a number');
        self::assertSame([$ballpoint, $onSale], $this->search($ecotone, features: [new FeatureFilter('length')]), 'the feature exists');
        self::assertSame([$ballpoint, $onSale], $this->search($ecotone, metadata: ['campaign' => 'winter-2026']));
        self::assertSame([$ballpoint], $this->search($ecotone, metadata: ['campaign' => 'winter-2026', 'badge' => 'new']), 'every key with its value');
        self::assertSame([$ballpoint], $this->search($ecotone, text: 'długopis', category: 'pens', features: [new FeatureFilter('colour', 'black')], metadata: ['badge' => 'new']), 'every criterion');
    }

    #[Test]
    public function the_whole_tree_is_read_with_its_version_and_sent_back_unchanged_keeps_everything(): void
    {
        $ecotone = $this->catalogWithTree();
        $queries = $ecotone->getGateway(CatalogQueriesGateway::class);
        $trees = $ecotone->getGateway(CategoryTreeGateway::class);
        $tree = $queries->categoryTree($this->channel);
        self::assertNotNull($tree);
        self::assertNull($queries->categoryTree(Channel::of('web-' . bin2hex(random_bytes(5)))), 'a channel with no tree');

        self::assertSame(1, $tree->version);
        self::assertSame(['archive', 'ballpoint-pens', 'old-pens', 'pens', 'winter-sale'], array_map(static fn(Category $category): string => (string) $category->id, $tree->categories), 'expired and future ones too');
        self::assertSame(['de-DE' => 'Kugelschreiber', 'pl-PL' => 'Długopisy'], $tree->categories[1]->names, 'every name');
        self::assertEquals(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), $tree->categories[4]->validity->validFrom);

        $trees->revise(new ReviseCategoryTree($this->channel, $tree->categories, $tree->version, new \DateTimeImmutable(self::AT)));
        $after = $queries->categoryTree($this->channel);

        self::assertSame(2, $after?->version);
        self::assertEquals($tree->categories, $after->categories, 'sent back unchanged, nothing is lost');
        $this->expectException(CategoryTreeChangedMeanwhile::class);
        $trees->revise(new ReviseCategoryTree($this->channel, [], $tree->version, new \DateTimeImmutable(self::AT)));
    }

    #[Test]
    public function an_entry_is_placed_only_in_a_category_of_its_channel_s_tree(): void
    {
        $ecotone = $this->catalogWithTree();
        $pen = $this->product('Pen P-100', []);
        $this->deliver($ecotone, $pen);

        $this->expectException(CatalogEntryNotAllowed::class);
        $this->expectExceptionMessage('is not in the category tree of its channel');
        $this->entry($ecotone, $pen, 'Długopis', '', ['toys'], []);
    }

    private function catalogWithTree(): FlowTestSupport
    {
        $ecotone = CatalogDatabase::bootstrap();
        $ecotone->getGateway(CategoryTreeGateway::class)->revise(new ReviseCategoryTree($this->channel, [
            new Category(CategoryId::of('pens'), null, ['pl-PL' => 'Pióra i długopisy'], Validity::always()),
            new Category(CategoryId::of('ballpoint-pens'), CategoryId::of('pens'), ['pl-PL' => 'Długopisy', 'de-DE' => 'Kugelschreiber'], Validity::always()),
            new Category(CategoryId::of('winter-sale'), null, ['pl-PL' => 'Zimowa wyprzedaż'], Validity::between(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), new \DateTimeImmutable('2027-02-28T23:59:59+00:00'))),
            new Category(CategoryId::of('archive'), null, ['pl-PL' => 'Archiwum'], Validity::until(new \DateTimeImmutable('2025-12-31T23:59:59+00:00'))),
            new Category(CategoryId::of('old-pens'), CategoryId::of('archive'), ['de-DE' => 'Alte Stifte'], Validity::always()),
        ], null, new \DateTimeImmutable(self::AT)));

        return $ecotone;
    }

    /**
     * A definition of Product, published from 2026-12-01, with the features given.
     *
     * @param list<array<string, mixed>> $features
     *
     * @return array{ProductId, array<string, mixed>}
     */
    private function product(string $name, array $features): array
    {
        $product = ProductId::of('pen-' . bin2hex(random_bytes(6)));
        $payload = ['id' => (string) $product, 'version' => 2, 'versionNumber' => 1, 'validFrom' => '2026-12-01T00:00:00+00:00'] + JsonSchemaContract::examples(self::PRODUCT_SCHEMAS . PublishedProductVersion::PRODUCT_TYPE . '.json')[0];
        $payload['definition']['id'] = ['type' => 'TEXT', 'value' => (string) $product];
        $payload['definition']['name'] = $name;
        $payload['definition']['features'] = $features;
        JsonSchemaContract::assertMatches(self::PRODUCT_SCHEMAS . PublishedProductVersion::PRODUCT_TYPE . '.json', $payload);

        return [$product, $payload];
    }

    /** @param array{ProductId, array<string, mixed>} ...$products */
    private function deliver(FlowTestSupport $ecotone, array ...$products): void
    {
        foreach ($products as [, $payload]) {
            $ecotone->getGateway(EventBus::class)->publishWithRouting(PublishedProductVersion::PRODUCT_TYPE, json_encode($payload, \JSON_THROW_ON_ERROR), MediaType::APPLICATION_JSON, [
                MessageHeaders::PUBLIC_EVENT_ID => Uuid::uuid4()->toString(),
                MessageHeaders::PUBLIC_EVENT_OCCURRED_AT => time(),
            ]);
        }
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
    }

    /**
     * A published entry of the channel, in Polish.
     *
     * @param array{ProductId, array<string, mixed>} $product
     * @param list<string> $categories
     * @param array<string, string> $metadata
     */
    private function entry(FlowTestSupport $ecotone, array $product, string $name, string $description, array $categories, array $metadata): string
    {
        $entry = CatalogEntryId::random();
        $entries = $ecotone->getGateway(CatalogEntryGateway::class);
        $entries->create(new CreateCatalogEntry($entry, $product[0], new EntryContent(
            [new EntryText(Locale::of('pl-PL'), $name, $description)],
            [$this->channel],
            Validity::from(new \DateTimeImmutable('2026-12-01T00:00:00+00:00')),
            $metadata,
            array_map(fn(string $category): CategoryRef => new CategoryRef($this->channel, CategoryId::of($category)), $categories),
        ), new \DateTimeImmutable(self::AT)));
        $entries->publish(new PublishCatalogEntry($entry, new \DateTimeImmutable(self::AT)));

        return (string) $entry;
    }

    /**
     * @param list<FeatureFilter> $features
     * @param array<string, string> $metadata
     *
     * @return list<string> entries found, by name
     */
    private function search(FlowTestSupport $ecotone, ?string $text = null, ?string $category = null, array $features = [], array $metadata = [], string $at = self::ASKED_AT): array
    {
        $found = $ecotone->getGateway(CatalogQueriesGateway::class)->search(new SearchOffer(
            $this->channel,
            Locale::of('pl-PL'),
            new \DateTimeImmutable($at),
            $text,
            $category === null ? null : CategoryId::of($category),
            $features,
            $metadata,
        ));

        return array_map(static fn(OfferRecord $record): string => (string) $record->entryId, $found);
    }

    /** @return list<array{string, ?string, ?string}> */
    private function categories(FlowTestSupport $ecotone, string $at): array
    {
        return array_map(
            static fn(CategoryRecord $category): array => [(string) $category->id, $category->parent === null ? null : (string) $category->parent, $category->name],
            $ecotone->getGateway(CatalogQueriesGateway::class)->categories(new FindCategories($this->channel, Locale::of('pl-PL'), new \DateTimeImmutable($at))),
        );
    }
}
