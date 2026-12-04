<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Entry;

use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Validity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EntryContentTest extends TestCase
{
    #[Test]
    public function the_content_is_kept_in_one_order_whatever_order_it_is_given_in(): void
    {
        $content = new EntryContent(
            [new EntryText(Locale::of('pl-PL'), 'Długopis'), new EntryText(Locale::of('en-GB'), 'Pen')],
            [Channel::of('web'), Channel::of('marketplace')],
            Validity::always(),
            ['priority' => '1', 'badge' => 'new'],
            [new CategoryRef(Channel::of('web'), CategoryId::of('pens')), new CategoryRef(Channel::of('marketplace'), CategoryId::of('pens'))],
        );

        self::assertSame(['en-GB', 'pl-PL'], array_map(static fn(EntryText $text): string => (string) $text->locale, $content->texts));
        self::assertSame(['marketplace', 'web'], array_map(strval(...), $content->channels));
        self::assertSame(['badge', 'priority'], array_keys($content->metadata));
        self::assertSame(['marketplace/pens', 'web/pens'], array_map(strval(...), $content->categories));
    }

    #[Test]
    public function an_entry_is_offerable_with_a_text_and_a_channel(): void
    {
        $text = [new EntryText(Locale::of('pl-PL'), 'Długopis')];
        $channel = [Channel::of('web')];

        self::assertTrue(new EntryContent($text, $channel, Validity::always())->isOfferable());
        self::assertFalse(new EntryContent($text, [], Validity::always())->isOfferable());
        self::assertFalse(new EntryContent([], $channel, Validity::always())->isOfferable());
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function malformed_content_provider(): iterable
    {
        yield 'two texts in one locale' => [static fn() => new EntryContent([new EntryText(Locale::of('pl-PL'), 'Długopis'), new EntryText(Locale::of('pl-PL'), 'Pióro')], [Channel::of('web')], Validity::always()), 'An entry has one text per locale'];
        yield 'a channel named twice' => [static fn() => new EntryContent([new EntryText(Locale::of('pl-PL'), 'Długopis')], [Channel::of('web'), Channel::of('web')], Validity::always()), 'A channel is named once'];
        yield 'metadata key not in lower case' => [static fn() => new EntryContent([new EntryText(Locale::of('pl-PL'), 'Długopis')], [Channel::of('web')], Validity::always(), ['Badge' => 'new']), '"Badge" is not a metadata key'];
        yield 'metadata value not a string' => [static fn() => new EntryContent([new EntryText(Locale::of('pl-PL'), 'Długopis')], [Channel::of('web')], Validity::always(), ['priority' => 1]), 'Metadata values are strings'];
        yield 'placed in a category twice' => [static fn() => new EntryContent([new EntryText(Locale::of('pl-PL'), 'Długopis')], [Channel::of('web')], Validity::always(), [], [new CategoryRef(Channel::of('web'), CategoryId::of('pens')), new CategoryRef(Channel::of('web'), CategoryId::of('pens'))]), 'An entry is placed in a category once'];
        yield 'blank name' => [static fn() => new EntryText(Locale::of('pl-PL'), ' '), 'An entry has a name in every locale it has a text in'];
        yield 'name too long' => [static fn() => new EntryText(Locale::of('pl-PL'), str_repeat('a', 256)), 'A name has at most 255 characters'];
        yield 'channel too long' => [static fn() => Channel::of(str_repeat('a', 65)), 'A channel has at most 64 characters'];
        yield 'blank product id' => [static fn() => ProductId::of(''), 'A product id is not blank'];
        yield 'product id too long' => [static fn() => ProductId::of(str_repeat('a', 256)), 'A product id has at most 255 characters'];
    }

    /** @param \Closure(): mixed $make */
    #[Test]
    #[DataProvider('malformed_content_provider')]
    public function the_content_is_refused_when_it_repeats_or_misnames_something(\Closure $make, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        $make();
    }

    #[Test]
    public function names_and_identifiers_take_up_to_their_limit(): void
    {
        self::assertSame(str_repeat('ą', 255), new EntryText(Locale::of('pl-PL'), str_repeat('ą', 255))->name);
        self::assertSame(64, \strlen(Channel::of(str_repeat('a', 64))->name));
        self::assertSame(255, \strlen(ProductId::of(str_repeat('a', 255))->value));
    }
}
