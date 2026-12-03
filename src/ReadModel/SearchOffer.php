<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\Locale;

/**
 * Offers in `channel`, in `locale`, at the moment `at` (UTC) that match every criterion given: words of their name and
 * description in the locale or of the definition's name (`text`, web search syntax: words, "phrases", -excluded, or),
 * a category of the channel or one below it valid then, features of the definition version valid then, and entry
 * metadata (every key with its value).
 */
final readonly class SearchOffer
{
    /**
     * @param list<FeatureFilter> $features
     * @param array<string, string> $metadata
     */
    public function __construct(
        public Channel $channel,
        public Locale $locale,
        public \DateTimeImmutable $at,
        public ?string $text = null,
        public ?CategoryId $category = null,
        public array $features = [],
        public array $metadata = [],
    ) {}

    public static function all(FindOffer $query): self
    {
        return new self($query->channel, $query->locale, $query->at);
    }
}
