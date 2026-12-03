<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Entry\Channel;

/** The published entries of `channel`, valid and not withdrawn at the moment `at`, that are not complete for it then. */
final readonly class FindIncompleteEntries
{
    public function __construct(
        public Channel $channel,
        public \DateTimeImmutable $at,
    ) {}
}
