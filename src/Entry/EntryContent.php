<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Entry;

use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Validity;
use Assert\Assertion;

/**
 * What an entry offers, apart from the product: its texts per locale, the channels it is offered in, its places in the
 * category trees of those channels, its validity (both ends inclusive) and open metadata (campaigns, badges,
 * priorities). A draft may lack channels and texts; a published
 * entry has at least one of each (`isOfferable()`).
 */
final readonly class EntryContent
{
    /** A metadata key: a lower-case letter, then at most 63 lower-case letters, digits, `_`, `.` and `-`. */
    public const string METADATA_KEY_PATTERN = '/^[a-z][a-z0-9_.-]{0,63}$/';

    /** @var list<EntryText> */
    public array $texts;

    /** @var list<Channel> */
    public array $channels;

    /** @var array<string, string> by key */
    public array $metadata;

    /** @var list<CategoryRef> */
    public array $categories;

    /**
     * @param list<EntryText> $texts one per locale
     * @param list<Channel> $channels each once
     * @param array<string, string> $metadata
     * @param list<CategoryRef> $categories each in the tree of one of `$channels`
     */
    public function __construct(
        array $texts,
        array $channels,
        public Validity $validity,
        array $metadata = [],
        array $categories = [],
    ) {
        $locales = array_map(static fn(EntryText $text): string => (string) $text->locale, $texts);
        Assertion::same(\count($locales), \count(array_unique($locales)), 'An entry has one text per locale');
        $names = array_map(strval(...), $channels);
        Assertion::same(\count($names), \count(array_unique($names)), 'A channel is named once');
        foreach ($metadata as $key => $value) {
            Assertion::regex((string) $key, self::METADATA_KEY_PATTERN, \sprintf('"%s" is not a metadata key', $key));
            Assertion::string($value, 'Metadata values are strings');
        }

        $places = array_map(strval(...), $categories);
        Assertion::same(\count($places), \count(array_unique($places)), 'An entry is placed in a category once');
        foreach ($categories as $category) {
            Assertion::inArray((string) $category->channel, $names, \sprintf('Category %s is in a channel the entry is not offered in', $category));
        }

        usort($texts, static fn(EntryText $a, EntryText $b): int => strcmp((string) $a->locale, (string) $b->locale));
        usort($categories, static fn(CategoryRef $a, CategoryRef $b): int => strcmp((string) $a, (string) $b));
        usort($channels, static fn(Channel $a, Channel $b): int => strcmp((string) $a, (string) $b));
        ksort($metadata);
        $this->texts = $texts;
        $this->channels = $channels;
        $this->metadata = $metadata;
        $this->categories = $categories;
    }

    public function isOfferable(): bool
    {
        return $this->texts !== [] && $this->channels !== [];
    }

    public function textIn(Locale $locale): ?EntryText
    {
        return array_find($this->texts, static fn(EntryText $text): bool => $text->locale->equals($locale));
    }

    public function isOfferedIn(Channel $channel): bool
    {
        return array_any($this->channels, static fn(Channel $offered): bool => $offered->equals($channel));
    }
}
