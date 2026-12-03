<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Converter;

use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\EntryText;
use ArchIM\Catalog\Entry\Locale;

/**
 * The content of an entry as stored and as published (event-carried state): texts, metadata and categories as lists,
 * so that an empty one is still a JSON array. Changing it needs an upcaster for the events already stored
 * (module-conventions.md) and a new version of the public events; `categories` came in phase 3b and reads as none from
 * an event stored before.
 *
 * @internal
 */
final class ContentShape
{
    /** @return array{texts: list<array{locale: string, name: string, description: string}>, channels: list<string>, validFrom: ?string, validTo: ?string, metadata: list<array{key: string, value: string}>, categories: list<array{channel: string, category: string}>} */
    public static function of(EntryContent $content): array
    {
        return [
            'texts' => self::texts($content),
            'channels' => self::channels($content),
            ...StoredValues::validity($content->validity),
            'metadata' => self::metadata($content),
            'categories' => self::categories($content),
        ];
    }

    /** @param array{texts: list<array{locale: string, name: string, description: string}>, channels: list<string>, validFrom: ?string, validTo: ?string, metadata: list<array{key: string, value: string}>, categories?: list<array{channel: string, category: string}>} $content */
    public static function toContent(array $content): EntryContent
    {
        return new EntryContent(
            array_map(static fn(array $text): EntryText => new EntryText(Locale::of($text['locale']), $text['name'], $text['description']), $content['texts']),
            array_map(Channel::of(...), $content['channels']),
            StoredValues::toValidity(['validFrom' => $content['validFrom'], 'validTo' => $content['validTo']]),
            array_column($content['metadata'], 'value', 'key'),
            array_map(static fn(array $place): CategoryRef => new CategoryRef(Channel::of($place['channel']), CategoryId::of($place['category'])), $content['categories'] ?? []),
        );
    }

    /** @return list<array{channel: string, category: string}> */
    public static function categories(EntryContent $content): array
    {
        return array_map(static fn(CategoryRef $place): array => ['channel' => (string) $place->channel, 'category' => (string) $place->category], $content->categories);
    }

    /** @return list<array{locale: string, name: string, description: string}> */
    public static function texts(EntryContent $content): array
    {
        return array_map(static fn(EntryText $text): array => ['locale' => (string) $text->locale, 'name' => $text->name, 'description' => $text->description], $content->texts);
    }

    /** @return list<string> */
    public static function channels(EntryContent $content): array
    {
        return array_map(strval(...), $content->channels);
    }

    /** @return list<array{key: string, value: string}> */
    public static function metadata(EntryContent $content): array
    {
        return array_map(static fn(string $key, string $value): array => ['key' => $key, 'value' => $value], array_keys($content->metadata), array_values($content->metadata));
    }
}
