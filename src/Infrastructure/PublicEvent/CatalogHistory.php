<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\PublicEvent;

use ArchIM\Catalog\CatalogEntry;
use ArchIM\Catalog\CategoryTree;
use ArchIM\Catalog\PublishedLanguage\RepublishablePublicEvents;
use ArchIM\Messaging\Republication\RepublishableHistory;

/**
 * Catalog's history for a consumer deployed after Catalog published (ADR 0010), Syndication first of all. The runtime
 * registers `republishable()` among the `RepublishableHistories` of its kernel.
 */
final class CatalogHistory
{
    public static function republishable(): RepublishableHistory
    {
        return new RepublishableHistory([CategoryTree::STREAM, CatalogEntry::STREAM], new CatalogPublicEventTranslator(), RepublishablePublicEvents::PUBLIC_EVENTS);
    }
}
