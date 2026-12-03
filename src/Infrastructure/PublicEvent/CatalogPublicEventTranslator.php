<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\PublicEvent;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Entry\EntryContent;
use ArchIM\Catalog\Event;
use ArchIM\Catalog\Infrastructure\Converter\CategoryShape;
use ArchIM\Catalog\Infrastructure\Converter\ContentShape;
use ArchIM\Catalog\Infrastructure\Converter\StoredValues;
use ArchIM\Catalog\PublishedLanguage\PublicEvent;
use ArchIM\Messaging\SourceEvent;
use Ecotone\Messaging\Attribute\Parameter\Reference;
use Ecotone\Modelling\Attribute\EventHandler;
use Ecotone\Modelling\EventBus;

/**
 * Translates Catalog's private events into its public events (public-events.md), synchronously in the command
 * transaction. Only what changes the offer is published: a draft, its revisions and its withdrawal stay private. A
 * category tree is published whole after each revision.
 */
final class CatalogPublicEventTranslator
{
    #[EventHandler(listenTo: Event\CatalogEntryPublished::NAME, endpointId: 'catalog.public_event.entry_published')]
    public function published(Event\CatalogEntryPublished $event, array $metadata, #[Reference] EventBus $eventBus): void
    {
        $source = SourceEvent::fromMetadata($metadata);
        $eventBus->publish(
            new PublicEvent\CatalogEntryPublished($source->aggregateId, $source->version, (string) $event->product, ...self::content($event->content)),
            metadata: $source->publicMetadata(),
        );
    }

    #[EventHandler(listenTo: Event\CatalogEntryRevised::NAME, endpointId: 'catalog.public_event.entry_revised')]
    public function revised(Event\CatalogEntryRevised $event, array $metadata, #[Reference] EventBus $eventBus): void
    {
        if (!$event->published) {
            return;
        }
        $source = SourceEvent::fromMetadata($metadata);
        $eventBus->publish(
            new PublicEvent\CatalogEntryChanged($source->aggregateId, $source->version, (string) $event->product, ...self::content($event->content)),
            metadata: $source->publicMetadata(),
        );
    }

    #[EventHandler(listenTo: Event\CatalogEntryWithdrawn::NAME, endpointId: 'catalog.public_event.entry_withdrawn')]
    public function withdrawn(Event\CatalogEntryWithdrawn $event, array $metadata, #[Reference] EventBus $eventBus): void
    {
        if (!$event->wasPublished) {
            return;
        }
        $source = SourceEvent::fromMetadata($metadata);
        $eventBus->publish(
            new PublicEvent\CatalogEntryWithdrawn($source->aggregateId, $source->version, (string) $event->product, $event->withdrawnFrom, $event->reason->value),
            metadata: $source->publicMetadata(),
        );
    }

    #[EventHandler(listenTo: Event\CategoryTreeRevised::NAME, endpointId: 'catalog.public_event.category_tree_revised')]
    public function categoryTreeRevised(Event\CategoryTreeRevised $event, array $metadata, #[Reference] EventBus $eventBus): void
    {
        $source = SourceEvent::fromMetadata($metadata);
        $eventBus->publish(
            new PublicEvent\CategoryTreeChanged(
                $source->aggregateId,
                $source->version,
                array_map(static fn(Category $category): array => [
                    ...CategoryShape::of($category),
                    'validFrom' => StoredValues::openFrom($category->validity),
                    'validTo' => StoredValues::openTo($category->validity),
                ], $event->categories),
            ),
            metadata: $source->publicMetadata(),
        );
    }

    /** @return array{channels: list<string>, texts: list<array{locale: string, name: string, description: string}>, validFrom: ?\DateTimeImmutable, validTo: ?\DateTimeImmutable, metadata: list<array{key: string, value: string}>, categories: list<array{channel: string, category: string}>} */
    private static function content(EntryContent $content): array
    {
        return [
            'channels' => ContentShape::channels($content),
            'texts' => ContentShape::texts($content),
            'validFrom' => StoredValues::openFrom($content->validity),
            'validTo' => StoredValues::openTo($content->validity),
            'metadata' => ContentShape::metadata($content),
            'categories' => ContentShape::categories($content),
        ];
    }
}
