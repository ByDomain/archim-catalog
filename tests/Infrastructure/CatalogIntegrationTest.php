<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure;

use ArchIM\Catalog\CatalogEntry;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\Locale;
use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\Event\CatalogEntryCreated;
use ArchIM\Catalog\Event\CatalogEntryPublished;
use ArchIM\Catalog\Fixtures\Entries;
use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Product\PublishedProductVersion;
use ArchIM\Catalog\Infrastructure\Product\WithdrawnProduct;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryGateway;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\Command\CreateCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\PublishCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\WithdrawCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Exception\CatalogEntryNotAllowed;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Catalog\PublishedLanguage\PublicEvent\CatalogEntryWithdrawn;
use ArchIM\Catalog\PublishedLanguage\RepublishablePublicEvents;
use ArchIM\Catalog\ReadModel\CatalogEntryRecord;
use ArchIM\Catalog\ReadModel\CatalogQueriesGateway;
use ArchIM\Catalog\ReadModel\FindEntriesOfProduct;
use ArchIM\Catalog\ReadModel\FindOffer;
use ArchIM\Catalog\ReadModel\OfferRecord;
use ArchIM\Contract\Product\ProductContract;
use ArchIM\Messaging\MessageHeaders;
use ArchIM\Messaging\Outbox\OutboxConfig;
use ArchIM\Messaging\Republication\RepublicationGateway;
use ArchIM\Messaging\Republication\RepublishedPublicEventReceiver;
use ArchIM\Messaging\Republication\RepublishPublicEvents;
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
 * Catalog on real PostgreSQL, fed only by Product's public events (the exit criteria of phase 3 for one channel):
 * Product's definitions received on `catalog.product_events` into Catalog's record of them, entries offered with the
 * version of their definition valid at the moment asked about, and a definition's withdrawal reflected in the catalog
 * through events only.
 *
 * Product's events are published here on the local bus with JSON payloads from Product's schema examples, as they
 * arrive over the Distributed Bus; that the handlers are `#[Distributed]` is checked by `ArchitectureTest`.
 */
#[Group('integration')]
final class CatalogIntegrationTest extends TestCase
{
    private const string PRODUCT_SCHEMAS = ProductContract::PUBLIC_EVENTS;
    private const string AT = '2026-11-20T09:00:00+00:00';

    protected function setUp(): void
    {
        CatalogDatabase::requireDatabase($this);
        CatalogDatabase::clearChannel(OutboxConfig::CHANNEL);
        CatalogDatabase::clearChannel(OutboxConfig::REPUBLICATION);
        CatalogDatabase::clearChannel(CatalogConfig::PRODUCT_EVENTS);
        CatalogDatabase::clearChannel(CatalogConfig::HOUSEKEEPING);
    }

    #[Test]
    public function the_offer_of_a_channel_shows_the_version_of_each_definition_valid_at_the_moment_asked_about(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();
        $this->publishVersion($ecotone, $pen, 1, '2026-12-01T00:00:00+00:00', 'Pen P-100');
        $this->publishVersion($ecotone, $pen, 2, '2027-03-01T00:00:00+00:00', 'Pen P-100 Pro');
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        $offered = $this->entry($ecotone, $pen, publish: true);
        $inShop = $this->entry($ecotone, $pen, channels: ['shop'], publish: true);
        $draft = $this->entry($ecotone, $pen);

        self::assertSame([[(string) $offered, 1, 'Pen P-100', 'Długopis P-100']], $this->offer($ecotone, 'web', 'pl-PL', '2027-01-15T00:00:00+00:00', $pen));
        self::assertSame([[(string) $offered, 2, 'Pen P-100 Pro', 'Długopis P-100']], $this->offer($ecotone, 'web', 'pl-PL', '2027-03-01T00:00:00+00:00', $pen), 'a new version reaches the offer without touching the entry');
        self::assertSame([[(string) $offered, 1, 'Pen P-100', 'Kugelschreiber P-100']], $this->offer($ecotone, 'web', 'de-DE', '2027-01-15T00:00:00+00:00', $pen));
        self::assertSame([], $this->offer($ecotone, 'web', 'en-GB', '2027-01-15T00:00:00+00:00', $pen), 'no text in the locale');
        self::assertSame([], $this->offer($ecotone, 'web', 'pl-PL', '2026-11-30T23:59:59+00:00', $pen), 'before the validity and the first version');
        self::assertCount(2, $this->offer($ecotone, 'shop', 'pl-PL', '2027-01-15T00:00:00+00:00', $pen));
        self::assertEqualsCanonicalizing(
            [[(string) $offered, 'published'], [(string) $inShop, 'published'], [(string) $draft, 'draft']],
            array_map(static fn(CatalogEntryRecord $entry): array => [(string) $entry->entryId, $entry->status], $this->queries($ecotone)->entriesOf(new FindEntriesOfProduct($pen))),
            'every entry a new version of the definition reaches',
        );
    }

    #[Test]
    public function an_entry_is_read_by_its_id_with_its_whole_content_and_its_withdrawal(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();
        $this->publishVersion($ecotone, $pen, 1, '2026-12-01T00:00:00+00:00', 'Pen P-100');
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        $entry = CatalogEntryId::random();
        $content = Entries::pen(Validity::between(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), new \DateTimeImmutable('2027-12-31T23:59:59+00:00')));
        $entries = $ecotone->getGateway(CatalogEntryGateway::class);
        $entries->create(new CreateCatalogEntry($entry, $pen, $content, new \DateTimeImmutable(self::AT)));

        $draft = $this->queries($ecotone)->entry($entry);
        self::assertNotNull($draft);
        self::assertEquals([$entry, $pen, 'draft', $content, null, null], [$draft->entryId, $draft->product, $draft->status, $draft->content, $draft->withdrawnFrom, $draft->withdrawalReason]);
        self::assertSame('UTC', $draft->content->validity->validTo->getTimezone()->getName());

        $entries->publish(new PublishCatalogEntry($entry, new \DateTimeImmutable(self::AT)));
        $entries->withdraw(new WithdrawCatalogEntry($entry, new \DateTimeImmutable('2027-06-01T00:00:00+00:00'), WithdrawalReason::MANUAL, new \DateTimeImmutable(self::AT)));
        $withdrawn = $this->queries($ecotone)->entry($entry);

        self::assertNotNull($withdrawn);
        self::assertSame(['withdrawn', '2027-06-01T00:00:00+00:00', WithdrawalReason::MANUAL], [$withdrawn->status, $withdrawn->withdrawnFrom?->format(\DATE_ATOM), $withdrawn->withdrawalReason]);
        self::assertNull($this->queries($ecotone)->entry(CatalogEntryId::random()));
    }

    #[Test]
    public function a_definition_catalog_has_not_heard_of_is_refused_until_its_event_arrives(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();

        try {
            $this->entry($ecotone, $pen);
            self::fail('Product\'s event has not arrived yet');
        } catch (CatalogEntryNotAllowed) {
        }
        $this->publishVersion($ecotone, $pen, 1, '2026-12-01T00:00:00+00:00', 'Pen P-100');
        self::assertSame(1, CatalogDatabase::waiting(CatalogConfig::PRODUCT_EVENTS), 'waiting on Catalog\'s channel, not handled in the delivery');
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);

        $this->entry($ecotone, $pen);
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function withdrawing_a_definition_withdraws_its_entries_through_events_only(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();
        $other = $this->product();
        $this->publishVersion($ecotone, $pen, 1, '2026-12-01T00:00:00+00:00', 'Pen P-100');
        $this->publishVersion($ecotone, $other, 1, '2026-12-01T00:00:00+00:00', 'Pen P-200');
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        $published = $this->entry($ecotone, $pen, publish: true);
        $draft = $this->entry($ecotone, $pen);
        $untouched = $this->entry($ecotone, $other, publish: true);
        CatalogDatabase::clearChannel(OutboxConfig::CHANNEL);
        $eventId = Uuid::uuid4()->toString();

        $this->withdraw($ecotone, $pen, '2027-06-01T00:00:00+00:00', $eventId);
        $this->withdraw($ecotone, $pen, '2027-06-01T00:00:00+00:00', $eventId);
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        self::assertSame(2, CatalogDatabase::waiting(CatalogConfig::HOUSEKEEPING), 'one message per entry of the definition, once');
        self::assertSame([], $this->offer($ecotone, 'web', 'pl-PL', '2027-06-01T00:00:00+00:00', $pen), 'no version is valid once the definition is withdrawn, before its entries are');
        try {
            $ecotone->getGateway(CatalogEntryGateway::class)->create(new CreateCatalogEntry(CatalogEntryId::random(), $pen, Entries::pen(Validity::from(new \DateTimeImmutable('2027-06-01T00:00:00+00:00'))), new \DateTimeImmutable(self::AT)));
            self::fail('Nothing of the definition is published from its withdrawal on');
        } catch (CatalogEntryNotAllowed) {
        }
        CatalogDatabase::drain($ecotone, CatalogConfig::HOUSEKEEPING);

        self::assertSame(
            [[(string) $published, 'withdrawn', '2027-06-01'], [(string) $draft, 'withdrawn', '2027-06-01']],
            $this->states($ecotone, $pen, [$published, $draft]),
        );
        self::assertSame('published', $this->states($ecotone, $other, [$untouched])[0][1]);
        $withdrawals = CatalogDatabase::waitingIn(OutboxConfig::CHANNEL);
        self::assertSame([CatalogEntryWithdrawn::PUBLIC_NAME], array_column($withdrawals, 'name'), 'only the published entry was offered');
        self::assertSame(['id' => (string) $published, 'version' => 3, 'product' => (string) $pen, 'withdrawnFrom' => '2027-06-01T00:00:00.000000+00:00', 'reason' => 'product-withdrawn'], $withdrawals[0]['payload']);
        self::assertCount(1, $this->offer($ecotone, 'web', 'pl-PL', '2027-05-31T23:59:59+00:00', $pen));
        self::assertSame([], $this->offer($ecotone, 'web', 'pl-PL', '2027-06-01T00:00:00+00:00', $pen));
    }

    #[Test]
    public function an_entry_created_after_a_withdrawal_ahead_ends_before_it(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();
        $this->publishVersion($ecotone, $pen, 1, '2026-12-01T00:00:00+00:00', 'Pen P-100');
        $this->withdraw($ecotone, $pen, '2027-06-01T00:00:00+00:00', Uuid::uuid4()->toString());
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        $entries = $ecotone->getGateway(CatalogEntryGateway::class);

        try {
            $this->entry($ecotone, $pen);
            self::fail('An open entry would outlive the withdrawal Catalog has already handled');
        } catch (CatalogEntryNotAllowed $exception) {
            self::assertStringContainsString('is withdrawn from 2027-06-01T00:00:00+00:00; the entry ends before it', $exception->getMessage());
        }
        $entries->create(new CreateCatalogEntry(CatalogEntryId::random(), $pen, Entries::pen(Validity::between(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), new \DateTimeImmutable('2027-05-31T23:59:59+00:00'))), new \DateTimeImmutable(self::AT)));
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function product_s_history_re_published_to_catalog_withdraws_its_entries_as_live_events_do(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();
        $this->publishVersion($ecotone, $pen, 1, '2026-12-01T00:00:00+00:00', 'Pen P-100', republished: true);
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        $published = $this->entry($ecotone, $pen, publish: true);

        $this->withdraw($ecotone, $pen, '2027-06-01T00:00:00+00:00', Uuid::uuid4()->toString(), republished: true);
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        CatalogDatabase::drain($ecotone, CatalogConfig::HOUSEKEEPING);

        self::assertSame([[(string) $published, 'withdrawn', '2027-06-01']], $this->states($ecotone, $pen, [$published]));
    }

    #[Test]
    public function catalog_s_history_comes_out_as_it_was_published(): void
    {
        $ecotone = CatalogDatabase::bootstrap();
        $pen = $this->product();
        $this->publishVersion($ecotone, $pen, 1, '2026-12-01T00:00:00+00:00', 'Pen P-100');
        CatalogDatabase::drain($ecotone, CatalogConfig::PRODUCT_EVENTS);
        $entry = $this->entry($ecotone, $pen, publish: true);
        $live = array_values(array_filter(CatalogDatabase::waitingIn(OutboxConfig::CHANNEL), static fn(array $message): bool => $message['payload']['id'] === (string) $entry));

        $ecotone->getGateway(RepublicationGateway::class)->republish(new RepublishPublicEvents('syndication', RepublishablePublicEvents::PUBLIC_EVENTS));
        $republished = array_values(array_filter(CatalogDatabase::waitingIn(OutboxConfig::REPUBLICATION), static fn(array $message): bool => $message['payload']['id'] === (string) $entry));

        self::assertCount(1, $live);
        self::assertSame(['syndication'], array_column($republished, 'consumer'));
        unset($republished[0]['consumer'], $live[0]['consumer']);
        self::assertSame($live, $republished);
        self::assertSame([CatalogEntryCreated::NAME, CatalogEntryPublished::NAME], CatalogDatabase::storedEventNames(CatalogEntry::STREAM, (string) $entry), 'stored under their names, never their classes');
    }

    /** A product id of its own per test: the database is shared by the integration tests. */
    private function product(): ProductId
    {
        return ProductId::of('pen-' . bin2hex(random_bytes(6)));
    }

    private function publishVersion(FlowTestSupport $ecotone, ProductId $product, int $versionNumber, string $validFrom, string $name, bool $republished = false): void
    {
        $example = JsonSchemaContract::examples(self::PRODUCT_SCHEMAS . PublishedProductVersion::PRODUCT_TYPE . '.json')[0];
        $payload = ['id' => (string) $product, 'version' => $versionNumber + 1, 'versionNumber' => $versionNumber, 'validFrom' => $validFrom] + $example;
        $payload['definition']['id'] = ['type' => 'TEXT', 'value' => (string) $product];
        $payload['definition']['name'] = $name;
        $this->deliver($ecotone, PublishedProductVersion::PRODUCT_TYPE, $payload, Uuid::uuid4()->toString(), $republished);
    }

    private function withdraw(FlowTestSupport $ecotone, ProductId $product, string $withdrawnFrom, string $eventId, bool $republished = false): void
    {
        $this->deliver($ecotone, WithdrawnProduct::PRODUCT_TYPE, ['id' => (string) $product, 'version' => 9, 'withdrawnFrom' => $withdrawnFrom], $eventId, $republished);
    }

    /**
     * As Product's deployment delivers it: live, as a public event under its name, or re-published (ADR 0010), as a
     * command to `RepublishedPublicEventReceiver` with the public headers.
     *
     * @param array<string, mixed> $payload
     */
    private function deliver(FlowTestSupport $ecotone, string $publicName, array $payload, string $eventId, bool $republished = false): void
    {
        JsonSchemaContract::assertMatches(self::PRODUCT_SCHEMAS . $publicName . '.json', $payload);
        $json = json_encode($payload, \JSON_THROW_ON_ERROR);
        $headers = [MessageHeaders::PUBLIC_EVENT_ID => $eventId, MessageHeaders::PUBLIC_EVENT_OCCURRED_AT => time()];
        if ($republished) {
            $ecotone->sendCommandWithRoutingKey(RepublishedPublicEventReceiver::RECEIVE, $json, MediaType::APPLICATION_JSON, metadata: [MessageHeaders::PUBLIC_EVENT_NAME => $publicName, MessageHeaders::PUBLIC_EVENT_OWNER => 'product'] + $headers);

            return;
        }
        $ecotone->getGateway(EventBus::class)->publishWithRouting($publicName, $json, MediaType::APPLICATION_JSON, $headers);
    }

    /** @param list<string> $channels */
    private function entry(FlowTestSupport $ecotone, ProductId $product, array $channels = ['web', 'shop'], bool $publish = false): CatalogEntryId
    {
        $entry = CatalogEntryId::random();
        $entries = $ecotone->getGateway(CatalogEntryGateway::class);
        $entries->create(new CreateCatalogEntry($entry, $product, Entries::pen(channels: $channels), new \DateTimeImmutable(self::AT)));
        if ($publish) {
            $entries->publish(new PublishCatalogEntry($entry, new \DateTimeImmutable(self::AT)));
        }

        return $entry;
    }

    /** @return list<array{string, int, string, string}> entry, version and name of the definition, name of the entry */
    private function offer(FlowTestSupport $ecotone, string $channel, string $locale, string $at, ProductId $of): array
    {
        $offer = $this->queries($ecotone)->offer(new FindOffer(Channel::of($channel), Locale::of($locale), new \DateTimeImmutable($at)));

        return array_values(array_map(
            static fn(OfferRecord $record): array => [(string) $record->entryId, $record->productVersion, $record->productName, $record->name],
            array_filter($offer, static fn(OfferRecord $record): bool => $record->product->equals($of)),
        ));
    }

    /**
     * @param list<CatalogEntryId> $entries
     *
     * @return list<array{string, string, ?string}>
     */
    private function states(FlowTestSupport $ecotone, ProductId $product, array $entries): array
    {
        $records = [];
        foreach ($this->queries($ecotone)->entriesOf(new FindEntriesOfProduct($product)) as $record) {
            $records[(string) $record->entryId] = [(string) $record->entryId, $record->status, $record->withdrawnFrom?->format('Y-m-d')];
        }

        return array_map(static fn(CatalogEntryId $entry): array => $records[(string) $entry], $entries);
    }

    private function queries(FlowTestSupport $ecotone): CatalogQueriesGateway
    {
        return $ecotone->getGateway(CatalogQueriesGateway::class);
    }
}
