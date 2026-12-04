<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\Completeness\ChannelRequirements;
use ArchIM\Catalog\Completeness\ConfiguredCompletenessRules;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\EntryText;
use ArchIM\Catalog\Entry\Locale;
use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Party\CatalogParties;
use ArchIM\Catalog\Infrastructure\Product\ProductConnections;
use ArchIM\Catalog\Infrastructure\Product\PublishedProductVersion;
use ArchIM\Catalog\Infrastructure\ProductAttribution\ProductPartyLinks;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryGateway;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\CategoryTreeGateway;
use ArchIM\Catalog\PublishedLanguage\Command\CreateCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\PublishCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCategoryTree;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Catalog\ReadModel\CatalogQueriesGateway;
use ArchIM\Catalog\ReadModel\CompletenessRecord;
use ArchIM\Catalog\ReadModel\FindCompleteness;
use ArchIM\Catalog\ReadModel\FindIncompleteEntries;
use ArchIM\Catalog\ReadModel\FindProductParties;
use ArchIM\Catalog\ReadModel\FindRelatedOffers;
use ArchIM\Catalog\ReadModel\ProductParty;
use ArchIM\Catalog\ReadModel\RelatedOffer;
use ArchIM\Contract\Party\PartyContract;
use ArchIM\Contract\Product\ProductContract;
use ArchIM\Contract\ProductAttribution\ProductAttributionContract;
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
 * Phase 3c on real PostgreSQL, fed only by public events: offers related through Product's relationships, the parties
 * behind a product from Product attribution with their names from Party (a person's name erased with the person), and
 * the completeness of an entry for a channel. Each test has a channel and products of its own: the database is shared
 * by the integration tests.
 */
#[Group('integration')]
final class CatalogConnectionsIntegrationTest extends TestCase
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
    public function an_offer_is_related_to_the_offers_of_the_definitions_product_relates_to_its_own(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        [$pen, $successor, $refill, $case, $notOffered] = [$this->product(), $this->product(), $this->product(), $this->product(), $this->product()];
        $this->publish($ecotone, $pen, $successor, $refill, $case, $notOffered);
        $penOffer = $this->entry($ecotone, $pen, 'Długopis P-100');
        $successorOffer = $this->entry($ecotone, $successor, 'Długopis P-200');
        $refillOffer = $this->entry($ecotone, $refill, 'Wkład R-7');
        $caseOffer = $this->entry($ecotone, $case, 'Etui');
        $this->relate($ecotone, $pen, 'REPLACED_BY', $successor);
        $this->relate($ecotone, $refill, 'SPARE_PART_FOR', $pen);
        $this->relate($ecotone, $pen, 'COMPATIBLE_WITH', $case, symmetric: true);
        $this->relate($ecotone, $pen, 'COMPLEMENTED_BY', $notOffered);
        $ended = Uuid::uuid4()->toString();
        $this->deliver($ecotone, ProductConnections::RELATIONSHIP_INVALIDATED, ['id' => $ended, 'version' => 2, 'from' => self::identifier($pen), 'type' => 'UPGRADABLE_TO', 'to' => self::identifier($successor), 'validTo' => '2026-12-31T23:59:59.000000+00:00']);
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        self::assertNotContains('UPGRADABLE_TO', array_column($this->related($ecotone, $pen, '2026-12-15T00:00:00+00:00'), 0), 'known only by its end until it is added');
        $this->deliver($ecotone, ProductConnections::RELATIONSHIP_ADDED, ['id' => $ended, 'version' => 1, 'from' => self::identifier($pen), 'type' => 'UPGRADABLE_TO', 'to' => self::identifier($successor), 'symmetric' => false, 'quantity' => null, 'validFrom' => '2026-12-01T00:00:00+00:00', 'validTo' => null]);
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);

        self::assertSame(
            [['COMPATIBLE_WITH', 'to', $caseOffer], ['REPLACED_BY', 'to', $successorOffer], ['SPARE_PART_FOR', 'from', $refillOffer]],
            $this->related($ecotone, $pen),
            'an offered definition only; the upgrade ended before the moment, although delivered before it was added',
        );
        self::assertSame([['COMPATIBLE_WITH', 'to', $penOffer]], $this->related($ecotone, $case), 'symmetric: read from either side');
        self::assertSame([['UPGRADABLE_TO', 'to', $successorOffer]], array_slice($this->related($ecotone, $pen, '2026-12-15T00:00:00+00:00'), -1), 'after its start, before its end');
        self::assertSame([], $this->related($ecotone, $pen, '2026-11-30T00:00:00+00:00'), 'before the start the addition brought');
    }

    #[Test]
    public function the_parties_behind_a_product_are_named_as_party_names_them_and_a_person_s_name_is_erased(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();
        [$maker, $owner, $unknown] = [Uuid::uuid4()->toString(), Uuid::uuid4()->toString(), Uuid::uuid4()->toString()];
        $this->deliver($ecotone, CatalogParties::ORGANIZATION_NAME_CHANGED, ['id' => $maker, 'version' => 3, 'use' => 'general', 'name' => 'Ink Works Group', 'validFrom' => null, 'validTo' => null, 'changedAt' => '2026-11-25T00:00:00+00:00']);
        $this->deliver($ecotone, CatalogParties::ORGANIZATION_NAME_CHANGED, ['id' => $maker, 'version' => 2, 'use' => 'general', 'name' => 'Ink Works Holding', 'validFrom' => null, 'validTo' => null, 'changedAt' => '2026-11-24T00:00:00+00:00']);
        $this->deliver($ecotone, CatalogParties::ORGANIZATION_REGISTERED, ['id' => $maker, 'version' => 1, 'names' => [['name' => 'Ink Works', 'use' => 'general', 'validFrom' => null, 'validTo' => null], ['name' => 'Ink Works sp. z o.o.', 'use' => 'legalForm', 'validFrom' => null, 'validTo' => null]], 'roles' => [], 'registeredIdentifiers' => [], 'registeredAt' => '2026-01-01T00:00:00+00:00']);
        $this->deliver($ecotone, CatalogParties::PERSON_REGISTERED, ['id' => $owner, 'version' => 1, 'firstName' => 'Jan', 'lastName' => 'Nowak', 'roles' => [], 'registeredIdentifiers' => [], 'registeredAt' => '2026-01-01T00:00:00+00:00']);
        CatalogDatabase::drain($ecotone, CatalogConfig::PARTY_EVENTS);
        $this->link($ecotone, $pen, 'manufacturer', $maker);
        $this->link($ecotone, $pen, 'brand-owner', $owner);
        $this->link($ecotone, $pen, 'importer', $unknown);
        $this->deliver($ecotone, ProductPartyLinks::LINK_INVALIDATED, ['id' => Uuid::uuid4()->toString(), 'version' => 2, 'product' => self::identifier($pen), 'role' => 'distributor', 'party' => $maker, 'validTo' => '2027-12-31T23:59:59.000000+00:00']);
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_ATTRIBUTION_EVENTS);

        self::assertSame([['brand-owner', 'Jan Nowak'], ['importer', null], ['manufacturer', 'Ink Works Group']], $this->parties($ecotone, $pen), 'one name per use, the latest fact; a link known only by its end is not shown');

        $this->deliver($ecotone, CatalogParties::ORGANIZATION_NAME_CHANGED, ['id' => $maker, 'version' => 4, 'use' => 'general', 'name' => 'Ink Works Group', 'validFrom' => null, 'validTo' => '2027-06-30T23:59:59.000000+00:00', 'changedAt' => '2026-11-26T00:00:00+00:00']);
        CatalogDatabase::drain($ecotone, CatalogConfig::PARTY_EVENTS);
        self::assertSame('Ink Works Group', $this->parties($ecotone, $pen, '2027-06-30T00:00:00+00:00')[2][1]);
        self::assertNull($this->parties($ecotone, $pen, '2027-07-01T00:00:00+00:00')[2][1], 'no general name valid then');

        $this->deliver($ecotone, CatalogParties::PERSONAL_DATA_ERASED, ['id' => $owner, 'version' => 7, 'erasedAt' => '2026-11-26T00:00:00+00:00']);
        $this->deliver($ecotone, CatalogParties::PERSONAL_DATA_UPDATED, ['id' => $owner, 'version' => 3, 'firstName' => 'Jan', 'lastName' => 'Nowak', 'updatedAt' => '2026-11-25T00:00:00+00:00']);
        CatalogDatabase::drain($ecotone, CatalogConfig::PARTY_EVENTS);
        self::assertSame(['brand-owner', null], $this->parties($ecotone, $pen)[0], 'erased; an earlier fact delivered later does not bring it back');

        $this->deliver($ecotone, CatalogParties::PERSONAL_DATA_UPDATED, ['id' => $owner, 'version' => 8, 'firstName' => 'Jan', 'lastName' => 'Kowalski', 'updatedAt' => '2026-11-27T00:00:00+00:00']);
        CatalogDatabase::drain($ecotone, CatalogConfig::PARTY_EVENTS);
        self::assertSame(['brand-owner', 'Jan Kowalski'], $this->parties($ecotone, $pen)[0], 'given again after the erasure');
    }

    #[Test]
    public function an_entry_is_complete_for_a_channel_when_it_has_everything_the_channel_requires(): void
    {
        $rules = new ConfiguredCompletenessRules([(string) $this->channel => new ChannelRequirements([Locale::of('pl-PL'), Locale::of('en-GB')], ['badge'], true, ['manufacturer'])]);
        $ecotone = CatalogDatabase::bootstrap(rules: $rules);
        $trees = $ecotone->getGateway(CategoryTreeGateway::class);
        $trees->revise(new ReviseCategoryTree($this->channel, [new Category(CategoryId::of('pens'), null, ['pl-PL' => 'Pióra'], Validity::always()), new Category(CategoryId::of('winter-sale'), null, ['pl-PL' => 'Wyprzedaż'], Validity::always())], null, new \DateTimeImmutable(self::AT)));
        $pen = $this->product();
        $this->publish($ecotone, $pen);
        $entry = $this->entry($ecotone, $pen, 'Długopis P-100', categories: ['winter-sale']);
        $trees->revise(new ReviseCategoryTree($this->channel, [new Category(CategoryId::of('pens'), null, ['pl-PL' => 'Pióra'], Validity::always())], 1, new \DateTimeImmutable(self::AT)));
        $queries = $ecotone->getGateway(CatalogQueriesGateway::class);

        self::assertSame(['text:en-GB', 'metadata:badge', 'category', 'category-gone:winter-sale', 'party:manufacturer'], $this->completeness($ecotone, $entry)->gaps);
        self::assertSame([$entry], array_map(static fn(CompletenessRecord $record): string => (string) $record->entryId, $queries->incompleteEntries(new FindIncompleteEntries($this->channel, new \DateTimeImmutable(self::ASKED_AT)))));

        $ecotone->getGateway(CatalogEntryGateway::class)->revise(new ReviseCatalogEntry(CatalogEntryId::ofString($entry), $this->content('Długopis P-100', ['pens'], ['badge' => 'new'], english: true), new \DateTimeImmutable(self::AT)));
        $this->link($ecotone, $pen, 'manufacturer', Uuid::uuid4()->toString());
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_ATTRIBUTION_EVENTS);

        self::assertTrue($this->completeness($ecotone, $entry)->isComplete());
        self::assertSame([], $queries->incompleteEntries(new FindIncompleteEntries($this->channel, new \DateTimeImmutable(self::ASKED_AT))));
        self::assertSame(['channel'], $queries->completeness(new FindCompleteness(CatalogEntryId::ofString($entry), Channel::of('marketplace-x'), new \DateTimeImmutable(self::ASKED_AT)))?->gaps, 'another channel, requiring nothing, still needs the entry to be offered in it');
        self::assertNull($queries->completeness(new FindCompleteness(CatalogEntryId::random(), $this->channel, new \DateTimeImmutable(self::ASKED_AT))));
    }

    private function product(): ProductId
    {
        return ProductId::of('pen-' . bin2hex(random_bytes(6)));
    }

    /** @return array{type: string, value: string} */
    private static function identifier(ProductId $product): array
    {
        return ['type' => 'TEXT', 'value' => (string) $product];
    }

    private function publish(FlowTestSupport $ecotone, ProductId ...$products): void
    {
        foreach ($products as $product) {
            $payload = ['id' => (string) $product, 'version' => 2, 'versionNumber' => 1, 'validFrom' => '2026-12-01T00:00:00+00:00'] + JsonSchemaContract::examples(self::PRODUCT_SCHEMAS . PublishedProductVersion::PRODUCT_TYPE . '.json')[0];
            $payload['definition']['id'] = self::identifier($product);
            $this->deliver($ecotone, PublishedProductVersion::PRODUCT_TYPE, $payload);
        }
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
    }

    private function relate(FlowTestSupport $ecotone, ProductId $from, string $type, ProductId $to, bool $symmetric = false): void
    {
        $this->deliver($ecotone, ProductConnections::RELATIONSHIP_ADDED, ['id' => Uuid::uuid4()->toString(), 'version' => 1, 'from' => self::identifier($from), 'type' => $type, 'to' => self::identifier($to), 'symmetric' => $symmetric, 'quantity' => null, 'validFrom' => '2026-12-01T00:00:00+00:00', 'validTo' => null]);
    }

    private function link(FlowTestSupport $ecotone, ProductId $product, string $role, string $party): void
    {
        $this->deliver($ecotone, ProductPartyLinks::LINK_ADDED, ['id' => Uuid::uuid4()->toString(), 'version' => 1, 'product' => self::identifier($product), 'role' => $role, 'party' => $party, 'validFrom' => null, 'validTo' => null]);
    }

    /** @param array<string, mixed> $payload as Product's or Party's deployment sends it, checked against its schema */
    private function deliver(FlowTestSupport $ecotone, string $publicName, array $payload): void
    {
        $schemas = match (explode('.', $publicName)[1]) {
            'product' => ProductContract::PUBLIC_EVENTS,
            'product_attribution' => ProductAttributionContract::PUBLIC_EVENTS,
            'party' => PartyContract::PUBLIC_EVENTS,
        };
        JsonSchemaContract::assertMatches($schemas . $publicName . '.json', $payload);
        $ecotone->getGateway(EventBus::class)->publishWithRouting($publicName, json_encode($payload, \JSON_THROW_ON_ERROR), MediaType::APPLICATION_JSON, [
            MessageHeaders::PUBLIC_EVENT_ID => Uuid::uuid4()->toString(),
            MessageHeaders::PUBLIC_EVENT_OCCURRED_AT => time(),
        ]);
    }

    /**
     * @param list<string> $categories
     * @param array<string, string> $metadata
     */
    private function content(string $name, array $categories = [], array $metadata = [], bool $english = false): EntryContent
    {
        return new EntryContent(
            [new EntryText(Locale::of('pl-PL'), $name), ...($english ? [new EntryText(Locale::of('en-GB'), 'Pen P-100')] : [])],
            [$this->channel],
            Validity::from(new \DateTimeImmutable('2026-12-01T00:00:00+00:00')),
            $metadata,
            array_map(fn(string $category): CategoryRef => new CategoryRef($this->channel, CategoryId::of($category)), $categories),
        );
    }

    /** @param list<string> $categories */
    private function entry(FlowTestSupport $ecotone, ProductId $product, string $name, array $categories = []): string
    {
        $entry = CatalogEntryId::random();
        $entries = $ecotone->getGateway(CatalogEntryGateway::class);
        $entries->create(new CreateCatalogEntry($entry, $product, $this->content($name, $categories), new \DateTimeImmutable(self::AT)));
        $entries->publish(new PublishCatalogEntry($entry, new \DateTimeImmutable(self::AT)));

        return (string) $entry;
    }

    /** @return list<array{string, string, string}> type, direction, entry */
    private function related(FlowTestSupport $ecotone, ProductId $product, string $at = self::ASKED_AT): array
    {
        return array_map(
            static fn(RelatedOffer $related): array => [$related->type, $related->direction, (string) $related->offer->entryId],
            $ecotone->getGateway(CatalogQueriesGateway::class)->relatedOffers(new FindRelatedOffers($product, $this->channel, Locale::of('pl-PL'), new \DateTimeImmutable($at))),
        );
    }

    /** @return list<array{string, ?string}> role, name */
    private function parties(FlowTestSupport $ecotone, ProductId $product, string $at = self::ASKED_AT): array
    {
        return array_map(
            static fn(ProductParty $party): array => [$party->role, $party->name],
            $ecotone->getGateway(CatalogQueriesGateway::class)->productParties(new FindProductParties($product, new \DateTimeImmutable($at))),
        );
    }

    private function completeness(FlowTestSupport $ecotone, string $entry): CompletenessRecord
    {
        $record = $ecotone->getGateway(CatalogQueriesGateway::class)->completeness(new FindCompleteness(CatalogEntryId::ofString($entry), $this->channel, new \DateTimeImmutable(self::ASKED_AT)));
        self::assertNotNull($record);

        return $record;
    }
}
