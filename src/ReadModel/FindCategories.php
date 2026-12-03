<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\Locale;

/** The categories of `channel` shown at the moment `at` (each valid then, under parents valid then), named in `locale`. */
final readonly class FindCategories
{
    public function __construct(
        public Channel $channel,
        public Locale $locale,
        public \DateTimeImmutable $at,
    ) {}
}
