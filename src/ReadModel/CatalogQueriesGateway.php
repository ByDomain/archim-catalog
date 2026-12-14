<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use Ecotone\Dbal\DbalTransaction\DbalTransaction;
use Ecotone\Messaging\Attribute\BusinessMethod;
use Ecotone\Messaging\Attribute\Parameter\Payload;

/**
 * The read side of Catalog, answered by `Infrastructure\ReadModel\DbalCatalogQueries` from the entries' read model and
 * Catalog's record of Product's definitions. Used by Catalog's own HTTP API; other modules keep their own projections
 * of Catalog's public events.
 */
#[DbalTransaction]
interface CatalogQueriesGateway
{
    public const string OFFER = 'catalog.read.offer';
    public const string ENTRY = 'catalog.read.entry';
    public const string ENTRIES_OF_PRODUCT = 'catalog.read.entries-of-product';
    public const string SEARCH = 'catalog.read.search';
    public const string CATEGORIES = 'catalog.read.categories';
    public const string CATEGORY_TREE = 'catalog.read.category-tree';
    public const string RELATED_OFFERS = 'catalog.read.related-offers';
    public const string PRODUCT_PARTIES = 'catalog.read.product-parties';
    public const string COMPLETENESS = 'catalog.read.completeness';
    public const string INCOMPLETE_ENTRIES = 'catalog.read.incomplete-entries';

    /**
     * Published entries offered in the channel, with a text in the locale, valid at the moment, not withdrawn from it,
     * whose definition has a version valid then.
     *
     * @return list<OfferRecord> by name
     */
    #[BusinessMethod(self::OFFER)]
    public function offer(#[Payload] FindOffer $query): array;

    /** @return list<OfferRecord> the offer narrowed by the criteria, by name */
    #[BusinessMethod(self::SEARCH)]
    public function search(#[Payload] SearchOffer $query): array;

    /** @return list<CategoryRecord> roots first, then depth first, by id */
    #[BusinessMethod(self::CATEGORIES)]
    public function categories(#[Payload] FindCategories $query): array;

    /**
     * The channel's whole category tree with its version, to be edited and sent back in `ReviseCategoryTree`; null when
     * the channel has none. Not `categories()`, which shows the tree at a moment and in one locale.
     */
    #[BusinessMethod(self::CATEGORY_TREE)]
    public function categoryTree(#[Payload] Channel $channel): ?CategoryTreeRecord;

    /** @return list<RelatedOffer> by type, direction and name */
    #[BusinessMethod(self::RELATED_OFFERS)]
    public function relatedOffers(#[Payload] FindRelatedOffers $query): array;

    /** @return list<ProductParty> by role, then name */
    #[BusinessMethod(self::PRODUCT_PARTIES)]
    public function productParties(#[Payload] FindProductParties $query): array;

    /** Null when the entry is unknown. */
    #[BusinessMethod(self::COMPLETENESS)]
    public function completeness(#[Payload] FindCompleteness $query): ?CompletenessRecord;

    /** @return list<CompletenessRecord> */
    #[BusinessMethod(self::INCOMPLETE_ENTRIES)]
    public function incompleteEntries(#[Payload] FindIncompleteEntries $query): array;

    /** An entry with its whole content, whatever its state; null when there is none under the id. */
    #[BusinessMethod(self::ENTRY)]
    public function entry(#[Payload] CatalogEntryId $entryId): ?CatalogEntryRecord;

    /** @return list<CatalogEntryRecord> by id */
    #[BusinessMethod(self::ENTRIES_OF_PRODUCT)]
    public function entriesOf(#[Payload] FindEntriesOfProduct $query): array;
}
