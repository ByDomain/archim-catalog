<?php

declare(strict_types=1);

namespace ArchIM\Catalog;

use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\Fixtures\Entries;
use ArchIM\Catalog\Fixtures\InMemoryCategories;
use ArchIM\Catalog\Fixtures\InMemoryOfferableProducts;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\Command\CreateCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\PublishCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\WithdrawCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Exception\CatalogEntryNotAllowed;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Catalog\PublishedLanguage\PublicEvent;
use ArchIM\Validity;
use Ecotone\Lite\Test\FlowTestSupport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CatalogEntryTest extends TestCase
{
    private const string AT = '2026-11-20T09:00:00+00:00';

    private InMemoryOfferableProducts $products;

    private ProductId $pen;

    protected function setUp(): void
    {
        $this->products = new InMemoryOfferableProducts();
        $this->pen = ProductId::of('pen-p100');
        $this->products->publish($this->pen, self::date('2026-12-01T00:00:00+00:00'));
    }

    #[Test]
    public function a_draft_offers_a_definition_published_during_its_validity(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $entry = CatalogEntryId::random();

        CatalogTestSupport::entries($ecotone)->create(new CreateCatalogEntry($entry, $this->pen, Entries::pen(), self::date(self::AT)));

        self::assertEquals([new Event\CatalogEntryCreated($entry, $this->pen, Entries::pen(), self::date(self::AT))], self::ofClass($ecotone, Event\CatalogEntryCreated::class, $public));
        self::assertSame([], $public, 'a draft is not offered');
    }

    #[Test]
    public function a_definition_catalog_does_not_know_as_published_during_the_validity_cannot_be_offered(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $this->products->publish($withdrawn = ProductId::of('pen-p050'), self::date('2026-01-01T00:00:00+00:00'));
        $this->products->withdraw($withdrawn, self::date('2026-06-01T00:00:00+00:00'));

        foreach ([
            'unknown' => [ProductId::of('pen-p999'), Entries::pen()],
            'published only after the validity' => [$this->pen, Entries::pen(Validity::until(self::date('2026-11-30T23:59:59+00:00')))],
            'withdrawn before the validity' => [$withdrawn, Entries::pen(Validity::from(self::date('2026-06-01T00:00:00+00:00')))],
        ] as $case => [$product, $content]) {
            try {
                CatalogTestSupport::entries($ecotone)->create(new CreateCatalogEntry(CatalogEntryId::random(), $product, $content, self::date(self::AT)));
                self::fail('Offered: ' . $case);
            } catch (CatalogEntryNotAllowed $exception) {
                self::assertStringContainsString('is not published during the entry\'s validity', $exception->getMessage(), $case);
            }
        }
        CatalogTestSupport::entries($ecotone)->create(new CreateCatalogEntry(CatalogEntryId::random(), $withdrawn, Entries::pen(Validity::between(self::date('2026-05-01T00:00:00+00:00'), self::date('2026-05-31T23:59:59+00:00'))), self::date(self::AT)));
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function an_entry_ends_before_the_withdrawal_of_its_definition_catalog_knows_of(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $entries = CatalogTestSupport::entries($ecotone);
        $published = $this->draft($ecotone, Validity::between(self::date('2026-12-01T00:00:00+00:00'), self::date('2027-01-31T23:59:59+00:00')));
        $entries->publish(new PublishCatalogEntry($published, self::date(self::AT)));
        $this->products->withdraw($this->pen, self::date('2027-03-01T00:00:00+00:00'));

        foreach ([
            'open' => Validity::from(self::date('2026-12-01T00:00:00+00:00')),
            'ending at the withdrawal, which it would include' => Validity::between(self::date('2026-12-01T00:00:00+00:00'), self::date('2027-03-01T00:00:00+00:00')),
        ] as $case => $validity) {
            $this->assertRefused(fn() => $entries->create(new CreateCatalogEntry(CatalogEntryId::random(), $this->pen, Entries::pen($validity), self::date(self::AT))), 'is withdrawn from 2027-03-01T00:00:00+00:00; the entry ends before it');
        }
        $this->assertRefused(fn() => $entries->revise(new ReviseCatalogEntry($published, Entries::pen(), self::date(self::AT))), 'the entry ends before it');
        $entries->create(new CreateCatalogEntry(CatalogEntryId::random(), $this->pen, Entries::pen(Validity::between(self::date('2026-12-01T00:00:00+00:00'), self::date('2027-02-28T23:59:59.999999+00:00'))), self::date(self::AT)));
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function an_entry_is_placed_only_in_categories_of_its_channels_trees(): void
    {
        $categories = new InMemoryCategories();
        $categories->know($pens = new CategoryRef(Channel::of('web'), CategoryId::of('pens')));
        $ecotone = CatalogTestSupport::bootstrap($this->products, $categories);
        $entries = CatalogTestSupport::entries($ecotone);

        $this->assertRefused(fn() => $entries->create(new CreateCatalogEntry(CatalogEntryId::random(), $this->pen, self::placed(new CategoryRef(Channel::of('web'), CategoryId::of('toys'))), self::date(self::AT))), 'Category web/toys is not in the category tree of its channel');
        $entry = CatalogEntryId::random();
        $entries->create(new CreateCatalogEntry($entry, $this->pen, self::placed($pens), self::date(self::AT)));
        $this->assertRefused(fn() => $entries->revise(new ReviseCatalogEntry($entry, self::placed(new CategoryRef(Channel::of('shop'), CategoryId::of('pens'))), self::date(self::AT))), 'Category shop/pens is not in the category tree of its channel');
        $entries->publish(new PublishCatalogEntry($entry, self::date(self::AT)));

        self::ofClass($ecotone, Event\CatalogEntryPublished::class, $public);
        self::assertSame([['channel' => 'web', 'category' => 'pens']], $public[0]->categories);
        $this->expectExceptionMessage('Category marketplace-x/pens is in a channel the entry is not offered in');
        self::placed(new CategoryRef(Channel::of('marketplace-x'), CategoryId::of('pens')));
    }

    #[Test]
    public function a_published_entry_is_offered_with_its_whole_content(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $entry = $this->draft($ecotone);

        CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($entry, self::date(self::AT)));

        self::ofClass($ecotone, Event\CatalogEntryPublished::class, $public);
        self::assertEquals([new PublicEvent\CatalogEntryPublished(
            (string) $entry,
            2,
            'pen-p100',
            ['shop', 'web'],
            [['locale' => 'de-DE', 'name' => 'Kugelschreiber P-100', 'description' => 'Ein Kugelschreiber'], ['locale' => 'pl-PL', 'name' => 'Długopis P-100', 'description' => 'Długopis kulkowy']],
            self::date('2026-12-01T00:00:00+00:00'),
            null,
            [['key' => 'badge', 'value' => 'new'], ['key' => 'campaign', 'value' => 'winter-2026']],
        )], $public);
    }

    #[Test]
    public function an_entry_is_published_once_and_only_with_a_channel_and_a_text(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $empty = CatalogEntryId::random();
        CatalogTestSupport::entries($ecotone)->create(new CreateCatalogEntry($empty, $this->pen, Entries::empty(), self::date(self::AT)));
        $published = $this->draft($ecotone);
        CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($published, self::date(self::AT)));

        $this->assertRefused(fn() => CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($empty, self::date(self::AT))), 'needs at least one channel and one text');
        $this->assertRefused(fn() => CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($published, self::date(self::AT))), 'is already published');
    }

    #[Test]
    public function publishing_checks_the_definition_again(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $entry = $this->draft($ecotone);
        $this->products->withdraw($this->pen, self::date('2026-12-01T00:00:00+00:00'));

        $this->assertRefused(fn() => CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($entry, self::date(self::AT))), 'is not published during the entry\'s validity');
    }

    #[Test]
    public function only_a_revision_of_a_published_entry_changes_the_offer(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $entry = $this->draft($ecotone);
        CatalogTestSupport::entries($ecotone)->revise(new ReviseCatalogEntry($entry, Entries::pen(name: 'Długopis P-100 Pro'), self::date(self::AT)));
        self::ofClass($ecotone, Event\CatalogEntryRevised::class, $public);
        self::assertSame([], $public, 'a draft revised privately');
        CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($entry, self::date(self::AT)));
        $ecotone->getRecordedEvents();

        CatalogTestSupport::entries($ecotone)->revise(new ReviseCatalogEntry($entry, Entries::pen(name: 'Długopis P-100 Max', channels: ['web']), self::date(self::AT)));

        self::ofClass($ecotone, Event\CatalogEntryRevised::class, $public);
        self::assertCount(1, $public);
        self::assertInstanceOf(PublicEvent\CatalogEntryChanged::class, $public[0]);
        self::assertSame(['web'], $public[0]->channels);
        self::assertSame('Długopis P-100 Max', $public[0]->texts[1]['name']);
    }

    #[Test]
    public function a_published_entry_keeps_a_channel_and_a_text_and_its_definition(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $entry = $this->draft($ecotone);
        CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($entry, self::date(self::AT)));

        $this->assertRefused(fn() => CatalogTestSupport::entries($ecotone)->revise(new ReviseCatalogEntry($entry, Entries::empty(), self::date(self::AT))), 'keeps at least one channel and one text');
        $this->assertRefused(fn() => CatalogTestSupport::entries($ecotone)->revise(new ReviseCatalogEntry($entry, Entries::pen(Validity::until(self::date('2026-11-01T00:00:00+00:00'))), self::date(self::AT))), 'is not published during the entry\'s validity');
    }

    #[Test]
    public function a_withdrawal_is_published_only_for_a_published_entry_and_is_final(): void
    {
        $ecotone = CatalogTestSupport::bootstrap($this->products);
        $draft = $this->draft($ecotone);
        $published = $this->draft($ecotone);
        CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($published, self::date(self::AT)));
        $ecotone->getRecordedEvents();
        $from = self::date('2027-03-01T00:00:00+00:00');

        CatalogTestSupport::entries($ecotone)->withdraw(new WithdrawCatalogEntry($draft, $from, WithdrawalReason::MANUAL, self::date(self::AT)));
        CatalogTestSupport::entries($ecotone)->withdraw(new WithdrawCatalogEntry($published, $from, WithdrawalReason::PRODUCT_WITHDRAWN, self::date(self::AT)));
        CatalogTestSupport::entries($ecotone)->withdraw(new WithdrawCatalogEntry($published, $from, WithdrawalReason::PRODUCT_WITHDRAWN, self::date(self::AT)));

        self::assertCount(2, self::ofClass($ecotone, Event\CatalogEntryWithdrawn::class, $public), 'a repeated withdrawal changes nothing');
        self::assertEquals([new PublicEvent\CatalogEntryWithdrawn((string) $published, 3, 'pen-p100', $from, 'product-withdrawn')], $public);
        $this->assertRefused(fn() => CatalogTestSupport::entries($ecotone)->revise(new ReviseCatalogEntry($published, Entries::pen(), self::date(self::AT))), 'is withdrawn');
        $this->assertRefused(fn() => CatalogTestSupport::entries($ecotone)->publish(new PublishCatalogEntry($draft, self::date(self::AT))), 'is withdrawn');
    }

    private function draft(FlowTestSupport $ecotone, ?Validity $validity = null): CatalogEntryId
    {
        $entry = CatalogEntryId::random();
        CatalogTestSupport::entries($ecotone)->create(new CreateCatalogEntry($entry, $this->pen, Entries::pen($validity), self::date(self::AT)));

        return $entry;
    }

    private function assertRefused(callable $change, string $because): void
    {
        try {
            $change();
            self::fail('Allowed, expected: ' . $because);
        } catch (CatalogEntryNotAllowed $exception) {
            self::assertStringContainsString($because, $exception->getMessage());
        }
    }

    /**
     * The recorded events of `$class` (read once, since reading drains them); the public events go to `$public`.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private static function ofClass(FlowTestSupport $ecotone, string $class, ?array &$public = null): array
    {
        $events = $ecotone->getRecordedEvents();
        $public = array_values(array_filter($events, static fn(object $event): bool => $event instanceof \ArchIM\Messaging\PublicEvent));

        return array_values(array_filter($events, static fn(object $event): bool => $event instanceof $class));
    }

    private static function placed(CategoryRef ...$categories): EntryContent
    {
        $pen = Entries::pen();

        return new EntryContent($pen->texts, $pen->channels, $pen->validity, $pen->metadata, $categories);
    }

    private static function date(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }
}
