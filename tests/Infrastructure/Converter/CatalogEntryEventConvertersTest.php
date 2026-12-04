<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Converter;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\Event;
use ArchIM\Catalog\Event\CategoryTreeRevised;
use ArchIM\Catalog\Fixtures\Entries;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Validity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CatalogEntryEventConvertersTest extends TestCase
{
    /** @return iterable<string, array{object, string, string}> */
    public static function event_provider(): iterable
    {
        $entry = CatalogEntryId::random();
        $product = ProductId::of('0b9e6a52-3c1d-4e8f-a7b6-5d4c3b2a1f0e');
        $at = new \DateTimeImmutable('2026-11-20T09:00:00.123456+00:00');
        $bounded = Entries::pen(Validity::between(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), new \DateTimeImmutable('2027-12-31T23:59:59.999999+00:00')));

        yield 'created' => [new Event\CatalogEntryCreated($entry, $product, Entries::pen(), $at), 'fromCreated', 'toCreated'];
        yield 'created, empty and open' => [new Event\CatalogEntryCreated($entry, $product, Entries::empty(Validity::always()), $at), 'fromCreated', 'toCreated'];
        yield 'revised' => [new Event\CatalogEntryRevised($entry, $product, $bounded, true, $at), 'fromRevised', 'toRevised'];
        yield 'published' => [new Event\CatalogEntryPublished($entry, $product, $bounded, $at), 'fromPublished', 'toPublished'];
        $placed = new EntryContent($bounded->texts, $bounded->channels, $bounded->validity, $bounded->metadata, [new CategoryRef(Channel::of('web'), CategoryId::of('ballpoint-pens')), new CategoryRef(Channel::of('shop'), CategoryId::of('pens'))]);
        yield 'published, in categories' => [new Event\CatalogEntryPublished($entry, $product, $placed, $at), 'fromPublished', 'toPublished'];
        yield 'withdrawn' => [new Event\CatalogEntryWithdrawn($entry, $product, new \DateTimeImmutable('2027-03-01T00:00:00+00:00'), WithdrawalReason::PRODUCT_WITHDRAWN, false, $at), 'fromWithdrawn', 'toWithdrawn'];
    }

    #[Test]
    #[DataProvider('event_provider')]
    public function a_stored_event_reads_back_whole(object $event, string $from, string $to): void
    {
        $converters = new CatalogEntryEventConverters();
        $stored = json_decode(json_encode($converters->{$from}($event), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        self::assertEquals($event, $converters->{$to}($stored));
    }

    /** As stored in phase 3a, before entries were placed in categories (module-conventions.md, stored events). */
    #[Test]
    public function content_stored_before_categories_reads_as_in_none(): void
    {
        $stored = ['texts' => [['locale' => 'pl-PL', 'name' => 'Długopis P-100', 'description' => '']], 'channels' => ['web'], 'validFrom' => null, 'validTo' => null, 'metadata' => []];

        self::assertSame([], ContentShape::toContent($stored)->categories);
    }

    #[Test]
    public function a_category_tree_reads_back_whole(): void
    {
        $event = new CategoryTreeRevised(Channel::of('web'), [
            new Category(CategoryId::of('ballpoint-pens'), CategoryId::of('pens'), ['pl-PL' => 'Długopisy', 'de-DE' => 'Kugelschreiber'], Validity::always()),
            new Category(CategoryId::of('pens'), null, ['pl' => 'Pióra'], Validity::between(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), new \DateTimeImmutable('2027-02-28T23:59:59.999999+00:00'))),
        ], new \DateTimeImmutable('2026-11-20T09:00:00.123456+00:00'));
        $converters = new CategoryTreeEventConverters();

        self::assertEquals($event, $converters->toRevised(json_decode(json_encode($converters->fromRevised($event), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR)));
    }

    #[Test]
    public function an_empty_list_of_texts_and_metadata_is_stored_as_a_list(): void
    {
        $stored = json_encode(ContentShape::of(Entries::empty()), \JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"texts":[]', $stored);
        self::assertStringContainsString('"metadata":[]', $stored);
    }

    #[Test]
    public function a_stored_date_in_another_shape_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Not a stored date: 2026-11-26 09:00');

        StoredValues::toDate('2026-11-26 09:00');
    }
}
