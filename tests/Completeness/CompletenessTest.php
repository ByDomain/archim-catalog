<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Completeness;

use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\Locale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CompletenessTest extends TestCase
{
    /** @return iterable<string, array{ChannelRequirements, EntryInChannel, list<string>}> */
    public static function entry_provider(): iterable
    {
        $strict = new ChannelRequirements([Locale::of('pl-PL'), Locale::of('en-GB')], ['badge', 'campaign'], true, ['manufacturer', 'brand-owner']);
        $all = new EntryInChannel(true, ['en-GB', 'pl-PL'], ['badge', 'campaign', 'priority'], ['ballpoint-pens'], [], ['brand-owner', 'manufacturer']);

        yield 'nothing required, offered in the channel' => [ChannelRequirements::none(), new EntryInChannel(true, [], [], [], [], []), []];
        yield 'not offered in the channel' => [ChannelRequirements::none(), new EntryInChannel(false, ['pl-PL'], [], [], [], []), ['channel']];
        yield 'everything there' => [$strict, $all, []];
        yield 'a text missing' => [$strict, new EntryInChannel(true, ['pl-PL'], $all->metadataKeys, $all->shownCategories, [], $all->partyRoles), ['text:en-GB']];
        yield 'metadata missing' => [$strict, new EntryInChannel(true, $all->locales, ['priority'], $all->shownCategories, [], $all->partyRoles), ['metadata:badge', 'metadata:campaign']];
        yield 'in no category' => [$strict, new EntryInChannel(true, $all->locales, $all->metadataKeys, [], [], $all->partyRoles), ['category']];
        yield 'in a category gone, not required' => [ChannelRequirements::none(), new EntryInChannel(true, [], [], [], ['winter-sale'], []), ['category-gone:winter-sale']];
        yield 'in a category gone and one shown' => [$strict, new EntryInChannel(true, $all->locales, $all->metadataKeys, ['pens'], ['winter-sale'], $all->partyRoles), ['category-gone:winter-sale']];
        yield 'a party missing' => [$strict, new EntryInChannel(true, $all->locales, $all->metadataKeys, $all->shownCategories, [], ['brand-owner']), ['party:manufacturer']];
        yield 'everything missing' => [$strict, new EntryInChannel(false, [], [], [], ['old'], []), ['channel', 'text:pl-PL', 'text:en-GB', 'metadata:badge', 'metadata:campaign', 'category', 'category-gone:old', 'party:manufacturer', 'party:brand-owner']];
    }

    /** @param list<string> $gaps */
    #[Test]
    #[DataProvider('entry_provider')]
    public function the_gaps_of_an_entry_are_what_its_channel_requires_and_it_lacks(ChannelRequirements $requirements, EntryInChannel $entry, array $gaps): void
    {
        self::assertSame($gaps, Completeness::gaps($requirements, $entry));
    }

    #[Test]
    public function a_channel_not_configured_requires_nothing(): void
    {
        $rules = new ConfiguredCompletenessRules(['web' => new ChannelRequirements(inCategory: true)]);

        self::assertTrue($rules->requirementsOf(Channel::of('web'))->inCategory);
        self::assertEquals(new ChannelRequirements([], [], false, []), $rules->requirementsOf(Channel::of('shop')));
    }

    #[Test]
    public function requirements_are_configured_for_channels(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConfiguredCompletenessRules(['Web Shop' => ChannelRequirements::none()]);
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function malformed_requirements_provider(): iterable
    {
        yield 'locales as strings' => [static fn() => new ChannelRequirements(['pl-PL'])];
        yield 'a metadata key not a string' => [static fn() => new ChannelRequirements(metadataKeys: [1])];
        yield 'a party role not a string' => [static fn() => new ChannelRequirements(partyRoles: [true])];
        yield 'requirements of another type' => [static fn() => new ConfiguredCompletenessRules(['web' => ['inCategory' => true]])];
    }

    /** @param \Closure(): mixed $make */
    #[Test]
    #[DataProvider('malformed_requirements_provider')]
    public function requirements_are_configured_with_locales_and_names(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $make();
    }

}
