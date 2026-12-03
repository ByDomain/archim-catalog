<?php

declare(strict_types=1);

namespace ArchIM\Catalog;

use ArchIM\Catalog\Category\Categories;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Entry\OfferableProducts;
use ArchIM\Catalog\Event\CatalogEntryCreated;
use ArchIM\Catalog\Event\CatalogEntryPublished;
use ArchIM\Catalog\Event\CatalogEntryRevised;
use ArchIM\Catalog\Event\CatalogEntryWithdrawn;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryGateway;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryId;
use ArchIM\Catalog\PublishedLanguage\Command\CreateCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\PublishCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\WithdrawCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Exception\CatalogEntryNotAllowed;
use ArchIM\Catalog\PublishedLanguage\ProductId;
use Ecotone\EventSourcing\Attribute\AggregateType;
use Ecotone\EventSourcing\Attribute\Stream;
use Ecotone\Messaging\Attribute\Parameter\Payload;
use Ecotone\Messaging\Attribute\Parameter\Reference;
use Ecotone\Modelling\Attribute\CommandHandler;
use Ecotone\Modelling\Attribute\EventSourcingAggregate;
use Ecotone\Modelling\Attribute\EventSourcingHandler;
use Ecotone\Modelling\Attribute\Identifier;
use Ecotone\Modelling\WithAggregateVersioning;

/**
 * An offer: a product definition presented under a commercial name and description per locale, in channels, for a
 * validity, with open metadata. It refers to the definition, not to a version: the version shown is the one valid at
 * the moment asked about, so a new version reaches the offer without touching the entry. The consistency unit only of
 * its own publication state: draft, published, withdrawn.
 *
 * Only a definition Catalog knows as published during the entry's validity can be offered (`OfferableProducts`), and
 * once Catalog knows of its withdrawal the entry ends before it (its validity includes its end, the withdrawal does
 * not): a definition's withdrawal withdraws the entries that exist then (`CatalogProducts`), and no later entry may
 * outlive it. An entry is placed only in categories of its channels' trees (`Categories`); a category removed later
 * leaves the entry where it is, simply not found under it. A withdrawal takes effect from a business date and is final; withdrawing again changes nothing, so a repeated
 * withdrawal (Product's withdrawal of the definition delivered twice) is harmless.
 */
#[EventSourcingAggregate]
#[Stream(self::STREAM)]
#[AggregateType(self::AGGREGATE_TYPE)]
final class CatalogEntry
{
    use WithAggregateVersioning;

    public const string STREAM = 'catalog_entry';
    public const string AGGREGATE_TYPE = 'catalog_entry';

    #[Identifier]
    private CatalogEntryId $entryId;

    private ProductId $product;

    private EntryContent $content;

    private bool $published = false;

    private bool $withdrawn = false;

    /** @return list<object> */
    #[CommandHandler(CatalogEntryGateway::CREATE)]
    public static function create(
        #[Payload]
        CreateCatalogEntry $command,
        #[Reference]
        OfferableProducts $products,
        #[Reference]
        Categories $categories,
    ): array {
        self::assertOfferable($products, $command->product, $command->content);
        self::assertPlaced($categories, $command->content);

        return [new CatalogEntryCreated($command->entryId, $command->product, $command->content, $command->createdAt)];
    }

    /** @return list<object> */
    #[CommandHandler(CatalogEntryGateway::REVISE)]
    public function revise(
        #[Payload]
        ReviseCatalogEntry $command,
        #[Reference]
        OfferableProducts $products,
        #[Reference]
        Categories $categories,
    ): array {
        $this->assertNotWithdrawn();
        self::assertOfferable($products, $this->product, $command->content);
        self::assertPlaced($categories, $command->content);
        if ($this->published && !$command->content->isOfferable()) {
            throw new CatalogEntryNotAllowed(\sprintf('Published entry %s keeps at least one channel and one text', $this->entryId));
        }

        return [new CatalogEntryRevised($this->entryId, $this->product, $command->content, $this->published, $command->revisedAt)];
    }

    /** @return list<object> */
    #[CommandHandler(CatalogEntryGateway::PUBLISH)]
    public function publish(
        #[Payload]
        PublishCatalogEntry $command,
        #[Reference]
        OfferableProducts $products,
    ): array {
        $this->assertNotWithdrawn();
        if ($this->published) {
            throw new CatalogEntryNotAllowed(\sprintf('Entry %s is already published', $this->entryId));
        }
        if (!$this->content->isOfferable()) {
            throw new CatalogEntryNotAllowed(\sprintf('Entry %s needs at least one channel and one text to be published', $this->entryId));
        }
        self::assertOfferable($products, $this->product, $this->content);

        return [new CatalogEntryPublished($this->entryId, $this->product, $this->content, $command->publishedAt)];
    }

    /** @return list<object> */
    #[CommandHandler(CatalogEntryGateway::WITHDRAW)]
    public function withdraw(#[Payload] WithdrawCatalogEntry $command): array
    {
        if ($this->withdrawn) {
            return [];
        }

        return [new CatalogEntryWithdrawn($this->entryId, $this->product, $command->withdrawnFrom, $command->reason, $this->published, $command->withdrawnAt)];
    }

    #[EventSourcingHandler]
    public function applyCreated(CatalogEntryCreated $event): void
    {
        $this->entryId = $event->entryId;
        $this->product = $event->product;
        $this->content = $event->content;
    }

    #[EventSourcingHandler]
    public function applyRevised(CatalogEntryRevised $event): void
    {
        $this->content = $event->content;
    }

    #[EventSourcingHandler]
    public function applyPublished(CatalogEntryPublished $event): void
    {
        $this->published = true;
    }

    #[EventSourcingHandler]
    public function applyWithdrawn(CatalogEntryWithdrawn $event): void
    {
        $this->withdrawn = true;
    }

    private function assertNotWithdrawn(): void
    {
        if ($this->withdrawn) {
            throw new CatalogEntryNotAllowed(\sprintf('Entry %s is withdrawn', $this->entryId));
        }
    }

    private static function assertPlaced(Categories $categories, EntryContent $content): void
    {
        foreach ($content->categories as $category) {
            if (!$categories->exists($category)) {
                throw new CatalogEntryNotAllowed(\sprintf('Category %s is not in the category tree of its channel', $category));
            }
        }
    }

    private static function assertOfferable(OfferableProducts $products, ProductId $product, EntryContent $content): void
    {
        if (!$products->isPublishedDuring($product, $content->validity)) {
            throw new CatalogEntryNotAllowed(\sprintf('Product %s is not published during the entry\'s validity', $product));
        }
        $withdrawnFrom = $products->withdrawnFrom($product);
        if ($withdrawnFrom !== null && $content->validity->validTo >= $withdrawnFrom) {
            throw new CatalogEntryNotAllowed(\sprintf('Product %s is withdrawn from %s; the entry ends before it', $product, $withdrawnFrom->format(\DATE_ATOM)));
        }
    }
}
