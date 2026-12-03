<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage;

/**
 * The public events of Catalog a consumer deployed later may have re-published to it (ADR 0010), part of Catalog's
 * published language. Every public event of Catalog is a fact that builds state, so all of them may be re-published;
 * `ContractTest` keeps the list in step with the schemas.
 */
final class RepublishablePublicEvents
{
    public const array PUBLIC_EVENTS = [
        PublicEvent\CatalogEntryPublished::PUBLIC_NAME,
        PublicEvent\CatalogEntryChanged::PUBLIC_NAME,
        PublicEvent\CatalogEntryWithdrawn::PUBLIC_NAME,
        PublicEvent\CategoryTreeChanged::PUBLIC_NAME,
    ];
}
