<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Completeness;

/**
 * What completeness looks at of an entry in a channel at a moment: whether the entry is offered in the channel, the
 * locales of its texts, its metadata keys, its places in the channel's tree (shown then, or no longer there or not
 * shown), and the roles in which parties stand behind its product then.
 */
final readonly class EntryInChannel
{
    /**
     * @param list<string> $locales
     * @param list<string> $metadataKeys
     * @param list<string> $shownCategories
     * @param list<string> $missingCategories placed in, but not in the tree or not shown at the moment
     * @param list<string> $partyRoles
     */
    public function __construct(
        public bool $offeredInChannel,
        public array $locales,
        public array $metadataKeys,
        public array $shownCategories,
        public array $missingCategories,
        public array $partyRoles,
    ) {}
}
