<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\ProductAttribution;

use ArchIM\Contract\ProductAttribution\ProductAttributionContract;
use ArchIM\Testing\JsonSchemaContract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The consumer side of Product attribution's public events: Catalog reads every example of its schemas, as the payload
 * arrives from its deployment. Only the JSON files are shared, never Product attribution's classes; a renamed or
 * reshaped event fails here.
 */
final class ProductAttributionEventsContractTest extends TestCase
{
    private const string SCHEMAS = ProductAttributionContract::PUBLIC_EVENTS;

    /** @return iterable<string, array{string, list<string>}> event, fields read */
    public static function link_provider(): iterable
    {
        yield 'link added' => [ProductPartyLinks::LINK_ADDED, ['id', 'version', 'product', 'role', 'party', 'validFrom', 'validTo']];
        yield 'link invalidated' => [ProductPartyLinks::LINK_INVALIDATED, ['id', 'version', 'product', 'role', 'party', 'validTo']];
    }

    /** @param list<string> $fields */
    #[Test]
    #[DataProvider('link_provider')]
    public function catalog_reads_every_example_of_a_link(string $publicName, array $fields): void
    {
        $schemaFile = self::SCHEMAS . $publicName . '.json';
        self::assertFileExists($schemaFile, 'Catalog subscribes to a name Product attribution publishes');
        $schema = json_decode((string) file_get_contents($schemaFile), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([], array_values(array_diff($fields, $schema['required'])), 'Product attribution requires what Catalog reads');

        foreach (JsonSchemaContract::examples($schemaFile) as $example) {
            JsonSchemaContract::assertMatches($schemaFile, $example);
            self::assertSame($example['product']['value'], (string) ProductPartyLinks::product($example['product']), 'ProductId is the value of the identifier');
        }
    }
}
