<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\ReadModel;

use ArchIM\Catalog\Category\Categories;
use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Category\CategoryRef;
use ArchIM\Catalog\Completeness\Completeness;
use ArchIM\Catalog\Completeness\CompletenessRules;
use ArchIM\Catalog\Completeness\ConfiguredCompletenessRules;
use ArchIM\Catalog\Completeness\EntryInChannel;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\Entry\EntriesOfProducts;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\EntryText;
use ArchIM\Catalog\Entry\Locale;
use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\Infrastructure\Converter\StoredValues;
use ArchIM\Catalog\Infrastructure\Party\CatalogParties;
use ArchIM\Catalog\Infrastructure\Product\CatalogProducts;
use ArchIM\Catalog\Infrastructure\Product\ProductConnections;
use ArchIM\Catalog\Infrastructure\ProductAttribution\ProductPartyLinks;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use ArchIM\Catalog\ReadModel\CatalogEntryRecord;
use ArchIM\Catalog\ReadModel\CatalogQueriesGateway;
use ArchIM\Catalog\ReadModel\CategoryRecord;
use ArchIM\Catalog\ReadModel\CategoryTreeRecord;
use ArchIM\Catalog\ReadModel\CompletenessRecord;
use ArchIM\Catalog\ReadModel\FindCategories;
use ArchIM\Catalog\ReadModel\FindCompleteness;
use ArchIM\Catalog\ReadModel\FindEntriesOfProduct;
use ArchIM\Catalog\ReadModel\FindIncompleteEntries;
use ArchIM\Catalog\ReadModel\FindOffer;
use ArchIM\Catalog\ReadModel\FindProductParties;
use ArchIM\Catalog\ReadModel\FindRelatedOffers;
use ArchIM\Catalog\ReadModel\OfferRecord;
use ArchIM\Catalog\ReadModel\ProductParty;
use ArchIM\Catalog\ReadModel\RelatedOffer;
use ArchIM\Catalog\ReadModel\SearchOffer;
use ArchIM\Validity;
use Doctrine\DBAL\Connection;
use Ecotone\Modelling\Attribute\QueryHandler;
use Interop\Queue\ConnectionFactory;

/**
 * Catalog's queries over `catalog_entries` and Catalog's record of Product's definitions. An entry is offered at a
 * moment when it was published, the moment is within its validity (both ends inclusive) and before its withdrawal, and
 * its definition has a version valid then: the latest version valid from it at the latest, before the definition's
 * withdrawal (exclusive), as in Product. The search narrows the offer: full text over the entry's name and description
 * in the locale and the definition's name (PostgreSQL `simple` configuration, the same for every language), a category
 * and the categories below it shown at the moment, features of the definition version valid then, entry metadata.
 * Related offers read Catalog's record of Product's relationships (`ProductConnections`); the parties of a product and
 * completeness read its record of Product attribution's links (`ProductPartyLinks`) and of the names of parties
 * (`CatalogParties`); completeness applies the customer's
 * requirements per channel (`CompletenessRules`) to what an entry has at the moment.
 */
final readonly class DbalCatalogQueries implements EntriesOfProducts, Categories
{
    private const string ENTRY_COLUMNS = 'entry_id, product_id, published, withdrawn, withdrawn_from, withdrawal_reason, channels, texts, valid_from, valid_to, metadata, categories';

    /**
     * The categories of `:channel` shown at `:at`: each valid then, reached from a root through categories valid then;
     * `path` orders them roots first, then depth first.
     */
    private const string SHOWN_CATEGORIES = 'shown AS (
        SELECT c.category_id, c.parent_id, c.names, ARRAY[c.category_id] AS path FROM ' . CategoriesProjection::TABLE . ' c
        WHERE c.channel = :channel AND c.parent_id IS NULL
          AND (c.valid_from IS NULL OR c.valid_from <= CAST(:at AS timestamptz)) AND (c.valid_to IS NULL OR CAST(:at AS timestamptz) <= c.valid_to)
        UNION ALL
        SELECT c.category_id, c.parent_id, c.names, shown.path || c.category_id FROM ' . CategoriesProjection::TABLE . ' c
        JOIN shown ON c.parent_id = shown.category_id
        WHERE c.channel = :channel
          AND (c.valid_from IS NULL OR c.valid_from <= CAST(:at AS timestamptz)) AND (c.valid_to IS NULL OR CAST(:at AS timestamptz) <= c.valid_to)
    )';

    public function __construct(
        private ConnectionFactory $connectionFactory,
        private CompletenessRules $rules = new ConfiguredCompletenessRules(),
    ) {}

    /** @return list<OfferRecord> */
    #[QueryHandler(CatalogQueriesGateway::OFFER)]
    public function offer(FindOffer $query): array
    {
        return $this->search(SearchOffer::all($query));
    }

    /** @return list<OfferRecord> */
    #[QueryHandler(CatalogQueriesGateway::SEARCH)]
    public function search(SearchOffer $query): array
    {
        $parameters = ['channel' => (string) $query->channel, 'locale' => (string) $query->locale, 'at' => StoredValues::date($query->at)];
        $with = '';
        $criteria = [];
        if ($query->category !== null) {
            $with = 'WITH RECURSIVE ' . self::SHOWN_CATEGORIES . ', below AS (
                SELECT category_id FROM shown WHERE category_id = :category
                UNION ALL
                SELECT shown.category_id FROM shown JOIN below ON shown.parent_id = below.category_id
            ) ';
            $criteria[] = "EXISTS (SELECT 1 FROM jsonb_array_elements(e.categories) place
                WHERE place->>'channel' = :channel AND place->>'category' IN (SELECT category_id FROM below))";
            $parameters['category'] = (string) $query->category;
        }
        if ($query->text !== null && trim($query->text) !== '') {
            $criteria[] = "to_tsvector('simple', (e.texts -> CAST(:locale AS text) ->> 'name') || ' ' || (e.texts -> CAST(:locale AS text) ->> 'description') || ' ' || v.name)
                @@ websearch_to_tsquery('simple', :text)";
            $parameters['text'] = $query->text;
        }
        foreach ($query->features as $index => $feature) {
            $criteria[] = \sprintf("EXISTS (SELECT 1 FROM jsonb_array_elements(v.definition -> 'features') feature
                WHERE feature ->> 'name' = :feature%1\$d AND (CAST(:value%1\$d AS text) IS NULL
                    OR (feature -> 'constraint' ->> 'type' = 'ALLOWED_VALUES' AND feature -> 'constraint' -> 'allowedValues' @> jsonb_build_array(CAST(:value%1\$d AS text)))
                    OR (feature -> 'constraint' ->> 'type' IN ('NUMERIC_RANGE', 'DECIMAL_RANGE') AND CAST(:number%1\$d AS numeric) IS NOT NULL
                        AND CAST(feature -> 'constraint' ->> 'min' AS numeric) <= CAST(:number%1\$d AS numeric)
                        AND CAST(:number%1\$d AS numeric) <= CAST(feature -> 'constraint' ->> 'max' AS numeric))))", $index);
            $parameters['feature' . $index] = $feature->name;
            $parameters['value' . $index] = $feature->value;
            $parameters['number' . $index] = $feature->number();
        }
        if ($query->metadata !== []) {
            $criteria[] = 'e.metadata @> CAST(:metadata AS jsonb)';
            $parameters['metadata'] = json_encode((object) $query->metadata, \JSON_THROW_ON_ERROR);
        }

        return $this->offered($with, $criteria, $parameters);
    }

    /**
     * The offer of `:channel` in `:locale` at `:at`, narrowed by the criteria (SQL over `e`, the entry, and `v`, the
     * definition version valid then).
     *
     * @param list<string> $criteria
     * @param array<string, mixed> $parameters
     *
     * @return list<OfferRecord>
     */
    private function offered(string $with, array $criteria, array $parameters): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            $with . 'SELECT e.entry_id, e.product_id, e.texts -> CAST(:locale AS text) AS text, e.metadata, v.version_number, v.name AS product_name
             FROM ' . CatalogEntriesProjection::TABLE . ' e
             JOIN ' . CatalogProducts::PRODUCTS . ' p ON p.product_id = e.product_id
             JOIN LATERAL (
                 SELECT version_number, name, definition FROM ' . CatalogProducts::VERSIONS . ' v
                 WHERE v.product_id = e.product_id AND v.valid_from <= CAST(:at AS timestamptz)
                 ORDER BY v.valid_from DESC LIMIT 1
             ) v ON true
             WHERE e.published
               AND e.channels @> jsonb_build_array(CAST(:channel AS text))
               AND e.texts -> CAST(:locale AS text) IS NOT NULL
               AND (e.valid_from IS NULL OR e.valid_from <= CAST(:at AS timestamptz))
               AND (e.valid_to IS NULL OR CAST(:at AS timestamptz) <= e.valid_to)
               AND (e.withdrawn_from IS NULL OR CAST(:at AS timestamptz) < e.withdrawn_from)
               AND (p.withdrawn_from IS NULL OR CAST(:at AS timestamptz) < p.withdrawn_from)'
            . implode('', array_map(static fn(string $criterion): string => ' AND ' . $criterion, $criteria)) . '
             ORDER BY e.texts -> CAST(:locale AS text) ->> \'name\', e.entry_id',
            $parameters,
        );

        return array_map(static function (array $row): OfferRecord {
            $text = json_decode($row['text'], true, flags: \JSON_THROW_ON_ERROR);

            return new OfferRecord(
                CatalogEntryId::ofString($row['entry_id']),
                ProductId::of($row['product_id']),
                $text['name'],
                $text['description'],
                json_decode($row['metadata'], true, flags: \JSON_THROW_ON_ERROR),
                (int) $row['version_number'],
                $row['product_name'],
            );
        }, $rows);
    }

    /** @return list<CategoryRecord> */
    #[QueryHandler(CatalogQueriesGateway::CATEGORIES)]
    public function categories(FindCategories $query): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'WITH RECURSIVE ' . self::SHOWN_CATEGORIES . '
             SELECT category_id, parent_id, names ->> CAST(:locale AS text) AS name FROM shown ORDER BY path',
            ['channel' => (string) $query->channel, 'locale' => (string) $query->locale, 'at' => StoredValues::date($query->at)],
        );

        return array_map(static fn(array $row): CategoryRecord => new CategoryRecord(
            CategoryId::of($row['category_id']),
            $row['parent_id'] === null ? null : CategoryId::of($row['parent_id']),
            $row['name'],
        ), $rows);
    }

    /** One statement, so that the categories and the version are of the same revision. */
    #[QueryHandler(CatalogQueriesGateway::CATEGORY_TREE)]
    public function categoryTree(Channel $channel): ?CategoryTreeRecord
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT t.version, c.category_id, c.parent_id, c.names, c.valid_from, c.valid_to
             FROM ' . CategoriesProjection::TREES . ' t
             LEFT JOIN ' . CategoriesProjection::TABLE . ' c ON c.channel = t.channel
             WHERE t.channel = :channel
             ORDER BY c.category_id',
            ['channel' => (string) $channel],
        );
        if ($rows === []) {
            return null;
        }

        return new CategoryTreeRecord(
            (int) $rows[0]['version'],
            array_values(array_map(
                static fn(array $row): Category => new Category(
                    CategoryId::of($row['category_id']),
                    $row['parent_id'] === null ? null : CategoryId::of($row['parent_id']),
                    json_decode($row['names'], true, flags: \JSON_THROW_ON_ERROR),
                    Validity::between(
                        $row['valid_from'] === null ? null : new \DateTimeImmutable($row['valid_from'])->setTimezone(new \DateTimeZone('UTC')),
                        $row['valid_to'] === null ? null : new \DateTimeImmutable($row['valid_to'])->setTimezone(new \DateTimeZone('UTC')),
                    ),
                ),
                array_filter($rows, static fn(array $row): bool => $row['category_id'] !== null),
            )),
        );
    }

    /** @return list<RelatedOffer> */
    #[QueryHandler(CatalogQueriesGateway::RELATED_OFFERS)]
    public function relatedOffers(FindRelatedOffers $query): array
    {
        $at = StoredValues::date($query->at);
        $relations = $this->connection()->fetchAllAssociative(
            "SELECT type, CASE WHEN from_product = :product OR is_symmetric THEN 'to' ELSE 'from' END AS direction,
                    CASE WHEN from_product = :product THEN to_product ELSE from_product END AS product
             FROM " . ProductConnections::RELATIONSHIPS . '
             WHERE (from_product = :product OR to_product = :product) AND added
               AND (valid_from IS NULL OR valid_from <= CAST(:at AS timestamptz)) AND (valid_to IS NULL OR CAST(:at AS timestamptz) <= valid_to)',
            ['product' => (string) $query->product, 'at' => $at],
        );
        if ($relations === []) {
            return [];
        }
        $parameters = ['channel' => (string) $query->channel, 'locale' => (string) $query->locale, 'at' => $at];
        $names = [];
        foreach (array_values(array_unique(array_column($relations, 'product'))) as $index => $product) {
            $parameters['related' . $index] = $product;
            $names[] = ':related' . $index;
        }
        $offersByProduct = [];
        foreach ($this->offered('', ['e.product_id IN (' . implode(', ', $names) . ')'], $parameters) as $offer) {
            $offersByProduct[(string) $offer->product][] = $offer;
        }

        $related = [];
        foreach ($relations as $relation) {
            foreach ($offersByProduct[$relation['product']] ?? [] as $offer) {
                $related[] = new RelatedOffer($relation['type'], $relation['direction'], $offer);
            }
        }
        usort($related, static fn(RelatedOffer $a, RelatedOffer $b): int => [$a->type, $a->direction, $a->offer->name, (string) $a->offer->entryId] <=> [$b->type, $b->direction, $b->offer->name, (string) $b->offer->entryId]);

        return $related;
    }

    /** @return list<ProductParty> */
    #[QueryHandler(CatalogQueriesGateway::PRODUCT_PARTIES)]
    public function productParties(FindProductParties $query): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT l.role, l.party_id, ' . \sprintf(CatalogParties::NAME_AT, 'l.party_id', 'CAST(:at AS timestamptz)') . ' AS name
             FROM ' . ProductPartyLinks::TABLE . ' l
             WHERE l.product = :product AND l.added
               AND (l.valid_from IS NULL OR l.valid_from <= CAST(:at AS timestamptz)) AND (l.valid_to IS NULL OR CAST(:at AS timestamptz) <= l.valid_to)
             ORDER BY l.role, name NULLS LAST, l.party_id',
            ['product' => (string) $query->product, 'at' => StoredValues::date($query->at)],
        );

        return array_map(static fn(array $row): ProductParty => new ProductParty($row['role'], $row['party_id'], $row['name']), $rows);
    }

    #[QueryHandler(CatalogQueriesGateway::COMPLETENESS)]
    public function completeness(FindCompleteness $query): ?CompletenessRecord
    {
        $entry = $this->connection()->fetchAssociative(
            'SELECT product_id, channels, texts, metadata, categories FROM ' . CatalogEntriesProjection::TABLE . ' WHERE entry_id = :entry',
            ['entry' => (string) $query->entryId],
        );
        if ($entry === false) {
            return null;
        }
        $at = StoredValues::date($query->at);
        $shown = $this->connection()->fetchFirstColumn('WITH RECURSIVE ' . self::SHOWN_CATEGORIES . ' SELECT category_id FROM shown', ['channel' => (string) $query->channel, 'at' => $at]);
        $placed = array_column(array_filter(
            json_decode($entry['categories'], true, flags: \JSON_THROW_ON_ERROR),
            static fn(array $place): bool => $place['channel'] === (string) $query->channel,
        ), 'category');
        $roles = $this->connection()->fetchFirstColumn(
            'SELECT DISTINCT role FROM ' . ProductPartyLinks::TABLE . '
             WHERE product = :product AND added AND (valid_from IS NULL OR valid_from <= CAST(:at AS timestamptz)) AND (valid_to IS NULL OR CAST(:at AS timestamptz) <= valid_to)',
            ['product' => $entry['product_id'], 'at' => $at],
        );

        return new CompletenessRecord($query->entryId, Completeness::gaps(
            $this->rules->requirementsOf($query->channel),
            new EntryInChannel(
                \in_array((string) $query->channel, json_decode($entry['channels'], true, flags: \JSON_THROW_ON_ERROR), true),
                array_map(strval(...), array_keys(json_decode($entry['texts'], true, flags: \JSON_THROW_ON_ERROR))),
                array_map(strval(...), array_keys(json_decode($entry['metadata'], true, flags: \JSON_THROW_ON_ERROR))),
                array_values(array_intersect($placed, $shown)),
                array_values(array_diff($placed, $shown)),
                $roles,
            ),
        ));
    }

    /** @return list<CompletenessRecord> */
    #[QueryHandler(CatalogQueriesGateway::INCOMPLETE_ENTRIES)]
    public function incompleteEntries(FindIncompleteEntries $query): array
    {
        $entries = $this->connection()->fetchFirstColumn(
            'SELECT entry_id FROM ' . CatalogEntriesProjection::TABLE . ' e
             WHERE e.published AND e.channels @> jsonb_build_array(CAST(:channel AS text))
               AND (e.valid_from IS NULL OR e.valid_from <= CAST(:at AS timestamptz))
               AND (e.valid_to IS NULL OR CAST(:at AS timestamptz) <= e.valid_to)
               AND (e.withdrawn_from IS NULL OR CAST(:at AS timestamptz) < e.withdrawn_from)
             ORDER BY entry_id',
            ['channel' => (string) $query->channel, 'at' => StoredValues::date($query->at)],
        );
        $incomplete = [];
        foreach ($entries as $entry) {
            $record = $this->completeness(new FindCompleteness(CatalogEntryId::ofString($entry), $query->channel, $query->at));
            if ($record !== null && !$record->isComplete()) {
                $incomplete[] = $record;
            }
        }

        return $incomplete;
    }

    public function exists(CategoryRef $category): bool
    {
        return (bool) $this->connection()->fetchOne(
            'SELECT 1 FROM ' . CategoriesProjection::TABLE . ' WHERE channel = :channel AND category_id = :category',
            ['channel' => (string) $category->channel, 'category' => (string) $category->category],
        );
    }

    #[QueryHandler(CatalogQueriesGateway::ENTRY)]
    public function entry(CatalogEntryId $entryId): ?CatalogEntryRecord
    {
        $row = $this->connection()->fetchAssociative('SELECT ' . self::ENTRY_COLUMNS . ' FROM ' . CatalogEntriesProjection::TABLE . ' WHERE entry_id = :entry', ['entry' => (string) $entryId]);

        return $row === false ? null : self::entryOf($row);
    }

    /** @return list<CatalogEntryRecord> */
    #[QueryHandler(CatalogQueriesGateway::ENTRIES_OF_PRODUCT)]
    public function entriesOf(FindEntriesOfProduct $query): array
    {
        return array_map(self::entryOf(...), $this->connection()->fetchAllAssociative(
            'SELECT ' . self::ENTRY_COLUMNS . ' FROM ' . CatalogEntriesProjection::TABLE . ' WHERE product_id = :product ORDER BY entry_id',
            ['product' => (string) $query->product],
        ));
    }

    public function notWithdrawn(ProductId $product): array
    {
        return array_map(
            CatalogEntryId::ofString(...),
            $this->connection()->fetchFirstColumn('SELECT entry_id FROM ' . CatalogEntriesProjection::TABLE . ' WHERE product_id = :product AND NOT withdrawn ORDER BY entry_id', ['product' => (string) $product]),
        );
    }

    private function connection(): Connection
    {
        return ReadModelConnection::of($this->connectionFactory);
    }

    /** @param array<string, mixed> $row the columns of `ENTRY_COLUMNS` */
    private static function entryOf(array $row): CatalogEntryRecord
    {
        $texts = json_decode($row['texts'], true, flags: \JSON_THROW_ON_ERROR);

        return new CatalogEntryRecord(
            CatalogEntryId::ofString($row['entry_id']),
            ProductId::of($row['product_id']),
            $row['withdrawn'] ? 'withdrawn' : ($row['published'] ? 'published' : 'draft'),
            new EntryContent(
                array_map(static fn(string $locale, array $text): EntryText => new EntryText(Locale::of($locale), $text['name'], $text['description']), array_keys($texts), $texts),
                array_map(Channel::of(...), json_decode($row['channels'], true, flags: \JSON_THROW_ON_ERROR)),
                Validity::between(self::utc($row['valid_from']), self::utc($row['valid_to'])),
                json_decode($row['metadata'], true, flags: \JSON_THROW_ON_ERROR),
                array_map(static fn(array $place): CategoryRef => new CategoryRef(Channel::of($place['channel']), CategoryId::of($place['category'])), json_decode($row['categories'], true, flags: \JSON_THROW_ON_ERROR)),
            ),
            self::utc($row['withdrawn_from']),
            $row['withdrawal_reason'] === null ? null : WithdrawalReason::from($row['withdrawal_reason']),
        );
    }

    private static function utc(?string $moment): ?\DateTimeImmutable
    {
        return ReadModelConnection::toDate($moment)?->setTimezone(new \DateTimeZone('UTC'));
    }
}
