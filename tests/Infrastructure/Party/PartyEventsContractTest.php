<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Party;

use ArchIM\Contract\Party\PartyContract;
use ArchIM\Testing\JsonSchemaContract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The consumer side of Party's events Catalog follows for the names of parties (`CatalogParties`): every example of
 * Party's schemas matches them and carries, at the place Catalog reads it, what Catalog reads, which the schema
 * requires. Only the JSON files are shared, never Party's classes; a renamed or reshaped field fails here.
 */
final class PartyEventsContractTest extends TestCase
{
    private const string PARTY_SCHEMAS = PartyContract::PUBLIC_EVENTS;

    /** @return iterable<string, array{string, list<string>, list<string>}> event, fields read, fields read in each name */
    public static function followed_provider(): iterable
    {
        yield 'person registered' => [CatalogParties::PERSON_REGISTERED, ['id', 'version', 'firstName', 'lastName'], []];
        yield 'personal data updated' => [CatalogParties::PERSONAL_DATA_UPDATED, ['id', 'version', 'firstName', 'lastName'], []];
        yield 'personal data erased' => [CatalogParties::PERSONAL_DATA_ERASED, ['id', 'version'], []];
        yield 'organization registered' => [CatalogParties::ORGANIZATION_REGISTERED, ['id', 'version', 'names'], ['name', 'use', 'validFrom', 'validTo']];
        yield 'organization name changed' => [CatalogParties::ORGANIZATION_NAME_CHANGED, ['id', 'version', 'name', 'use', 'validFrom', 'validTo'], []];
    }

    /**
     * @param list<string> $fields
     * @param list<string> $nameFields
     */
    #[Test]
    #[DataProvider('followed_provider')]
    public function catalog_reads_every_example_of_an_event_it_follows(string $publicName, array $fields, array $nameFields): void
    {
        $schemaFile = self::PARTY_SCHEMAS . $publicName . '.json';
        self::assertFileExists($schemaFile, 'Catalog subscribes to a name Party publishes');
        $schema = json_decode((string) file_get_contents($schemaFile), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([], array_values(array_diff($fields, $schema['required'])), 'Party requires what Catalog reads');

        foreach (JsonSchemaContract::examples($schemaFile) as $example) {
            JsonSchemaContract::assertMatches($schemaFile, $example);
            foreach ($fields as $field) {
                self::assertArrayHasKey($field, $example);
            }
            foreach ($example['names'] ?? [] as $name) {
                foreach ($nameFields as $field) {
                    self::assertArrayHasKey($field, $name);
                }
            }
        }
    }
}
