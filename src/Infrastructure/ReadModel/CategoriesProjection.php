<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\ReadModel;

use ArchIM\Catalog\CategoryTree;
use ArchIM\Catalog\Event\CategoryTreeRevised;
use ArchIM\Catalog\Infrastructure\Converter\StoredValues;
use Doctrine\DBAL\Connection;
use Ecotone\EventSourcing\Attribute\FromAggregateStream;
use Ecotone\EventSourcing\Attribute\ProjectionDelete;
use Ecotone\EventSourcing\Attribute\ProjectionInitialization;
use Ecotone\EventSourcing\Attribute\ProjectionReset;
use Ecotone\Messaging\Attribute\Parameter\Header;
use Ecotone\Messaging\MessageHeaders;
use Ecotone\Modelling\Attribute\EventHandler;
use Ecotone\Projecting\Attribute\ProjectionV2;
use Interop\Queue\ConnectionFactory;

/**
 * The category trees, from the `catalog_category_tree` stream: one row per category of a channel with its parent, its
 * names by locale and its validity, and the version of each channel's tree, the one a revision is based on. A revision
 * replaces the channel's rows. Synchronous: an entry placed in a category
 * is checked against it in the next command (`DbalCatalogQueries::exists`).
 */
#[ProjectionV2(self::NAME)]
#[FromAggregateStream(CategoryTree::class)]
final readonly class CategoriesProjection
{
    public const string NAME = 'catalog_categories';
    public const string TABLE = 'catalog_categories';
    public const string TREES = 'catalog_category_trees';

    public function __construct(private ConnectionFactory $connectionFactory) {}

    #[ProjectionInitialization]
    public function initialize(): void
    {
        foreach (self::schemaSql() as $statement) {
            $this->connection()->executeStatement($statement);
        }
    }

    #[ProjectionReset]
    public function reset(): void
    {
        $this->connection()->executeStatement('DELETE FROM ' . self::TABLE);
        $this->connection()->executeStatement('DELETE FROM ' . self::TREES);
    }

    #[ProjectionDelete]
    public function delete(): void
    {
        $this->connection()->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->connection()->executeStatement('DROP TABLE IF EXISTS ' . self::TREES);
    }

    #[EventHandler]
    public function whenRevised(CategoryTreeRevised $event, #[Header(MessageHeaders::EVENT_AGGREGATE_VERSION)] int $version): void
    {
        $connection = $this->connection();
        $connection->executeStatement(
            'INSERT INTO ' . self::TREES . ' (channel, version) VALUES (:channel, :version) ON CONFLICT (channel) DO UPDATE SET version = EXCLUDED.version',
            ['channel' => (string) $event->channel, 'version' => $version],
        );
        $connection->delete(self::TABLE, ['channel' => (string) $event->channel]);
        foreach ($event->categories as $category) {
            $validity = StoredValues::validity($category->validity);
            $connection->insert(self::TABLE, [
                'channel' => (string) $event->channel,
                'category_id' => (string) $category->id,
                'parent_id' => $category->parent === null ? null : (string) $category->parent,
                'names' => json_encode((object) $category->names, \JSON_THROW_ON_ERROR),
                'valid_from' => $validity['validFrom'],
                'valid_to' => $validity['validTo'],
            ]);
        }
    }

    /**
     * The table; idempotent. Also run by the module's migration: entries are checked against it.
     *
     * @return list<string>
     */
    public static function schemaSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                channel TEXT NOT NULL,
                category_id TEXT NOT NULL,
                parent_id TEXT,
                names JSONB NOT NULL,
                valid_from TIMESTAMPTZ,
                valid_to TIMESTAMPTZ,
                PRIMARY KEY (channel, category_id)
            )',
            'CREATE TABLE IF NOT EXISTS ' . self::TREES . ' (
                channel TEXT PRIMARY KEY,
                version INTEGER NOT NULL
            )',
        ];
    }

    private function connection(): Connection
    {
        return ReadModelConnection::of($this->connectionFactory);
    }
}
