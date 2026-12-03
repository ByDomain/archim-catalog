<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\ReadModel;

use ArchIM\Catalog\CatalogEntry;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Event\CatalogEntryCreated;
use ArchIM\Catalog\Event\CatalogEntryPublished;
use ArchIM\Catalog\Event\CatalogEntryRevised;
use ArchIM\Catalog\Event\CatalogEntryWithdrawn;
use ArchIM\Catalog\Infrastructure\Converter\ContentShape;
use ArchIM\Catalog\Infrastructure\Converter\StoredValues;
use Doctrine\DBAL\Connection;
use Ecotone\EventSourcing\Attribute\FromAggregateStream;
use Ecotone\EventSourcing\Attribute\ProjectionDelete;
use Ecotone\EventSourcing\Attribute\ProjectionInitialization;
use Ecotone\EventSourcing\Attribute\ProjectionReset;
use Ecotone\Modelling\Attribute\EventHandler;
use Ecotone\Projecting\Attribute\ProjectionV2;
use Interop\Queue\ConnectionFactory;

/**
 * Catalog entries, from the `catalog_entry` stream: one row per entry with its current content (texts by locale,
 * channels, validity, metadata, places in categories), whether it was ever published and its withdrawal. Synchronous: kept in the command's
 * transaction. The offer (`DbalCatalogQueries`) joins it with Catalog's record of Product's definitions.
 */
#[ProjectionV2(self::NAME)]
#[FromAggregateStream(CatalogEntry::class)]
final readonly class CatalogEntriesProjection
{
    public const string NAME = 'catalog_entries';
    public const string TABLE = 'catalog_entries';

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
    }

    #[ProjectionDelete]
    public function delete(): void
    {
        $this->connection()->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
    }

    #[EventHandler]
    public function whenCreated(CatalogEntryCreated $event): void
    {
        $this->connection()->insert(self::TABLE, ['entry_id' => (string) $event->entryId, 'product_id' => (string) $event->product, 'published' => 'false', 'withdrawn' => 'false', ...self::content($event->content)]);
    }

    #[EventHandler]
    public function whenRevised(CatalogEntryRevised $event): void
    {
        $this->connection()->update(self::TABLE, self::content($event->content), ['entry_id' => (string) $event->entryId]);
    }

    #[EventHandler]
    public function whenPublished(CatalogEntryPublished $event): void
    {
        $this->connection()->update(self::TABLE, ['published' => 'true', ...self::content($event->content)], ['entry_id' => (string) $event->entryId]);
    }

    #[EventHandler]
    public function whenWithdrawn(CatalogEntryWithdrawn $event): void
    {
        $this->connection()->update(
            self::TABLE,
            ['withdrawn' => 'true', 'withdrawn_from' => StoredValues::date($event->withdrawnFrom), 'withdrawal_reason' => $event->reason->value],
            ['entry_id' => (string) $event->entryId],
        );
    }

    /**
     * The table and its index; idempotent. Also run by the module's migration.
     *
     * @return list<string>
     */
    public static function schemaSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                entry_id UUID PRIMARY KEY,
                product_id TEXT NOT NULL,
                published BOOLEAN NOT NULL,
                withdrawn BOOLEAN NOT NULL,
                withdrawn_from TIMESTAMPTZ,
                withdrawal_reason TEXT,
                channels JSONB NOT NULL,
                texts JSONB NOT NULL,
                valid_from TIMESTAMPTZ,
                valid_to TIMESTAMPTZ,
                metadata JSONB NOT NULL,
                categories JSONB NOT NULL DEFAULT \'[]\'
            )',
            // since phase 3b; a table created before has no such column
            'ALTER TABLE ' . self::TABLE . ' ADD COLUMN IF NOT EXISTS categories JSONB NOT NULL DEFAULT \'[]\'',
            'CREATE INDEX IF NOT EXISTS ' . self::TABLE . '_product ON ' . self::TABLE . ' (product_id)',
        ];
    }

    /** @return array<string, ?string> texts keyed by locale, so that the offer reads the text of a locale directly */
    private static function content(EntryContent $content): array
    {
        $texts = [];
        foreach ($content->texts as $text) {
            $texts[(string) $text->locale] = ['name' => $text->name, 'description' => $text->description];
        }
        $validity = StoredValues::validity($content->validity);

        return [
            'channels' => json_encode(ContentShape::channels($content), \JSON_THROW_ON_ERROR),
            'texts' => json_encode((object) $texts, \JSON_THROW_ON_ERROR),
            'valid_from' => $validity['validFrom'],
            'valid_to' => $validity['validTo'],
            'metadata' => json_encode((object) $content->metadata, \JSON_THROW_ON_ERROR),
            'categories' => json_encode(ContentShape::categories($content), \JSON_THROW_ON_ERROR),
        ];
    }

    private function connection(): Connection
    {
        return ReadModelConnection::of($this->connectionFactory);
    }
}
