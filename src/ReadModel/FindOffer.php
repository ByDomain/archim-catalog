<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\Locale;

/** What is offered in `channel`, in `locale`, at the moment `at` (UTC). */
final readonly class FindOffer
{
    public function __construct(
        public Channel $channel,
        public Locale $locale,
        public \DateTimeImmutable $at,
    ) {}
}
