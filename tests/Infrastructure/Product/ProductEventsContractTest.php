<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Product;

use ArchIM\Contract\Product\ProductContract;
use ArchIM\Testing\JsonSchemaContract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The consumer side of Product's definition events: Catalog reads every example of Product's schemas, as the payload
 * arrives from Product's deployment. Only the JSON files are shared, never Product's classes; a renamed or reshaped event
 * fails here.
 */
final class ProductEventsContractTest extends TestCase
{
    private const string PRODUCT_SCHEMAS = ProductContract::PUBLIC_EVENTS;

    /** @return iterable<string, array{string, string}> */
    public static function published_provider(): iterable
    {
        yield 'product type' => [PublishedProductVersion::PRODUCT_TYPE, 'product-type'];
        yield 'package type' => [PublishedProductVersion::PACKAGE_TYPE, 'package-type'];
    }

    #[Test]
    #[DataProvider('published_provider')]
    public function catalog_reads_every_example_of_a_published_version(string $publicName, string $kind): void
    {
        $schema = self::PRODUCT_SCHEMAS . $publicName . '.json';
        self::assertFileExists($schema, 'Catalog subscribes to a name Product publishes');

        foreach (JsonSchemaContract::examples($schema) as $example) {
            JsonSchemaContract::assertMatches($schema, $example);
            $version = PublishedProductVersion::fromPayload($publicName, $example);

            self::assertSame($example['id'], (string) $version->product);
            self::assertSame($kind, $version->kind);
            self::assertSame($example['version'], $version->version);
            self::assertSame($example['versionNumber'], $version->versionNumber);
            self::assertEquals(new \DateTimeImmutable($example['validFrom']), $version->validFrom);
            self::assertSame($example['definition']['name'], $version->name);
            self::assertSame($example['definition']['id']['value'], (string) $version->product, 'ProductId is the value of Product\'s {type, value} identifier');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function withdrawn_provider(): iterable
    {
        yield 'product type' => [WithdrawnProduct::PRODUCT_TYPE, 'product-type'];
        yield 'package type' => [WithdrawnProduct::PACKAGE_TYPE, 'package-type'];
    }

    #[Test]
    #[DataProvider('withdrawn_provider')]
    public function catalog_reads_every_example_of_a_withdrawal(string $publicName, string $kind): void
    {
        $schema = self::PRODUCT_SCHEMAS . $publicName . '.json';
        self::assertFileExists($schema, 'Catalog subscribes to a name Product publishes');

        foreach (JsonSchemaContract::examples($schema) as $example) {
            JsonSchemaContract::assertMatches($schema, $example);
            $withdrawal = WithdrawnProduct::fromPayload($publicName, $example);

            self::assertSame($example['id'], (string) $withdrawal->product);
            self::assertSame($kind, $withdrawal->kind);
            self::assertSame($example['version'], $withdrawal->version);
            self::assertEquals(new \DateTimeImmutable($example['withdrawnFrom']), $withdrawal->withdrawnFrom);
        }
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> event, fields read, product identifiers read */
    public static function connection_provider(): iterable
    {
        yield 'relationship added' => [ProductConnections::RELATIONSHIP_ADDED, ['id', 'version', 'type', 'symmetric', 'validFrom', 'validTo'], ['from', 'to']];
        yield 'relationship invalidated' => [ProductConnections::RELATIONSHIP_INVALIDATED, ['id', 'version', 'type', 'validTo'], ['from', 'to']];
    }

    /**
     * @param list<string> $fields
     * @param list<string> $products
     */
    #[Test]
    #[DataProvider('connection_provider')]
    public function catalog_reads_every_example_of_a_relationship(string $publicName, array $fields, array $products): void
    {
        $schemaFile = self::PRODUCT_SCHEMAS . $publicName . '.json';
        self::assertFileExists($schemaFile, 'Catalog subscribes to a name Product publishes');
        $schema = json_decode((string) file_get_contents($schemaFile), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([], array_values(array_diff([...$fields, ...$products], $schema['required'])), 'Product requires what Catalog reads');

        foreach (JsonSchemaContract::examples($schemaFile) as $example) {
            JsonSchemaContract::assertMatches($schemaFile, $example);
            foreach ($fields as $field) {
                self::assertArrayHasKey($field, $example);
            }
            foreach ($products as $field) {
                self::assertSame($example[$field]['value'], (string) ProductConnections::product($example[$field]), 'ProductId is the value of Product\'s identifier');
            }
        }
    }

    #[Test]
    public function moments_are_kept_in_utc(): void
    {
        $published = JsonSchemaContract::examples(self::PRODUCT_SCHEMAS . PublishedProductVersion::PRODUCT_TYPE . '.json')[0];
        $withdrawn = JsonSchemaContract::examples(self::PRODUCT_SCHEMAS . WithdrawnProduct::PRODUCT_TYPE . '.json')[0];

        self::assertSame('2026-11-30T22:00:00.000000+00:00', PublishedProductVersion::fromPayload(PublishedProductVersion::PRODUCT_TYPE, ['validFrom' => '2026-12-01T00:00:00.000000+02:00'] + $published)->validFrom->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('2027-08-31T22:00:00.000000+00:00', WithdrawnProduct::fromPayload(WithdrawnProduct::PRODUCT_TYPE, ['withdrawnFrom' => '2027-09-01T00:00:00.000000+02:00'] + $withdrawn)->withdrawnFrom->format('Y-m-d\TH:i:s.uP'));
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function other_kind_provider(): iterable
    {
        yield 'relationship read as a withdrawal' => [static fn() => WithdrawnProduct::fromPayload('public.product.product_relationship_added', ['id' => 'pen-p100', 'version' => 2, 'withdrawnFrom' => '2027-09-01T00:00:00+00:00']), 'Not a withdrawal of a definition: public.product.product_relationship_added'];
        yield 'withdrawal read as a version' => [static fn() => PublishedProductVersion::fromPayload('public.product.product_type_withdrawn', []), 'Not a published version of a definition: public.product.product_type_withdrawn'];
    }

    /** @param \Closure(): mixed $make */
    #[Test]
    #[DataProvider('other_kind_provider')]
    public function an_event_of_another_kind_is_refused(\Closure $make, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        $make();
    }

}
