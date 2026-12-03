<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Fixtures;

use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\EntryText;
use ArchIM\Catalog\Entry\Locale;
use ArchIM\Validity;

/** Contents of entries for tests: the pen offered on the web and in the shop, in Polish and German. */
final class Entries
{
    public static function pen(?Validity $validity = null, string $name = 'Długopis P-100', array $channels = ['web', 'shop']): EntryContent
    {
        return new EntryContent(
            [new EntryText(Locale::of('pl-PL'), $name, 'Długopis kulkowy'), new EntryText(Locale::of('de-DE'), 'Kugelschreiber P-100', 'Ein Kugelschreiber')],
            array_map(Channel::of(...), $channels),
            $validity ?? Validity::from(new \DateTimeImmutable('2026-12-01T00:00:00+00:00')),
            ['campaign' => 'winter-2026', 'badge' => 'new'],
        );
    }

    public static function empty(?Validity $validity = null): EntryContent
    {
        return new EntryContent([], [], $validity ?? Validity::from(new \DateTimeImmutable('2026-12-01T00:00:00+00:00')));
    }
}
