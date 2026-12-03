<?php

declare(strict_types=1);

namespace ArchIM\Catalog;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Event\CategoryTreeRevised;
use ArchIM\Catalog\PublishedLanguage\CategoryTreeGateway;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCategoryTree;
use ArchIM\Catalog\PublishedLanguage\Exception\CategoryTreeChangedMeanwhile;
use ArchIM\Catalog\PublishedLanguage\Exception\CategoryTreeNotAllowed;
use Ecotone\EventSourcing\Attribute\AggregateType;
use Ecotone\EventSourcing\Attribute\Stream;
use Ecotone\Messaging\Attribute\Parameter\Payload;
use Ecotone\Modelling\Attribute\CommandHandler;
use Ecotone\Modelling\Attribute\EventSourcingAggregate;
use Ecotone\Modelling\Attribute\EventSourcingHandler;
use Ecotone\Modelling\Attribute\Identifier;
use Ecotone\Modelling\WithAggregateVersioning;

/**
 * The categories of one channel: a tree, revised as a whole, so that it is the consistency unit of "every category is
 * named once, under a parent that is in the tree, with no cycle". Categories are Catalog's own vocabulary per channel;
 * an entry is placed in them (`CategoryRef`). Removing a category an entry is placed in is allowed: such an entry is
 * simply not found under it. A revision names the version it was made from and is refused when another revision came
 * first (`CategoryTreeChangedMeanwhile`), made from the whole tree read with its version (`categoryTree`); two revisions from the same version at once are stopped by the event store's
 * check of the aggregate version.
 */
#[EventSourcingAggregate]
#[Stream(self::STREAM)]
#[AggregateType(self::AGGREGATE_TYPE)]
final class CategoryTree
{
    use WithAggregateVersioning;

    public const string STREAM = 'catalog_category_tree';
    public const string AGGREGATE_TYPE = 'catalog_category_tree';

    /** The channel's name. */
    #[Identifier]
    private string $channel;

    /** @return list<object> */
    #[CommandHandler(CategoryTreeGateway::REVISE)]
    public static function define(#[Payload] ReviseCategoryTree $command): array
    {
        if ($command->basedOn !== null) {
            throw new CategoryTreeChangedMeanwhile(\sprintf('Channel %s has no category tree to revise from version %d', $command->channel, $command->basedOn));
        }
        self::assertTree($command->categories);

        return [new CategoryTreeRevised($command->channel, self::ordered($command->categories), $command->revisedAt)];
    }

    /** @return list<object> */
    #[CommandHandler(CategoryTreeGateway::REVISE)]
    public function revise(#[Payload] ReviseCategoryTree $command): array
    {
        if ($command->basedOn !== $this->version) {
            throw new CategoryTreeChangedMeanwhile(\sprintf('The category tree of %s is at version %d, not %s: read it again', $command->channel, $this->version, $command->basedOn ?? 'none'));
        }
        self::assertTree($command->categories);

        return [new CategoryTreeRevised($command->channel, self::ordered($command->categories), $command->revisedAt)];
    }

    public function channel(): string
    {
        return $this->channel;
    }

    #[EventSourcingHandler]
    public function applyRevised(CategoryTreeRevised $event): void
    {
        $this->channel = (string) $event->channel;
    }

    /** @param list<Category> $categories */
    private static function assertTree(array $categories): void
    {
        $byId = [];
        foreach ($categories as $category) {
            if (isset($byId[(string) $category->id])) {
                throw new CategoryTreeNotAllowed(\sprintf('Category %s is in the tree twice', $category->id));
            }
            $byId[(string) $category->id] = $category;
        }
        foreach ($categories as $category) {
            $seen = [(string) $category->id => true];
            for ($parent = $category->parent; $parent !== null; $parent = $byId[(string) $parent]->parent) {
                if (!isset($byId[(string) $parent])) {
                    throw new CategoryTreeNotAllowed(\sprintf('The parent %s of category %s is not in the tree', $parent, $category->id));
                }
                if (isset($seen[(string) $parent])) {
                    throw new CategoryTreeNotAllowed(\sprintf('Category %s is its own ancestor', $category->id));
                }
                $seen[(string) $parent] = true;
            }
        }
    }

    /**
     * @param list<Category> $categories
     *
     * @return list<Category> by id, so that the same tree is always recorded the same way
     */
    private static function ordered(array $categories): array
    {
        usort($categories, static fn(Category $a, Category $b): int => strcmp((string) $a->id, (string) $b->id));

        return $categories;
    }
}
