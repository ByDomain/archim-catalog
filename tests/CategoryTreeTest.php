<?php

declare(strict_types=1);

namespace ArchIM\Catalog;

use ArchIM\Catalog\Category\Category;
use ArchIM\Catalog\Category\CategoryId;
use ArchIM\Catalog\Entry\Channel;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCategoryTree;
use ArchIM\Catalog\PublishedLanguage\Exception\CategoryTreeChangedMeanwhile;
use ArchIM\Catalog\PublishedLanguage\Exception\CategoryTreeNotAllowed;
use ArchIM\Catalog\PublishedLanguage\PublicEvent\CategoryTreeChanged;
use ArchIM\Validity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CategoryTreeTest extends TestCase
{
    private const string AT = '2026-11-20T09:00:00+00:00';

    #[Test]
    public function a_tree_is_published_whole_after_every_revision(): void
    {
        $ecotone = CatalogTestSupport::bootstrap();
        $trees = CatalogTestSupport::categoryTrees($ecotone);
        $trees->revise(new ReviseCategoryTree(Channel::of('web'), [self::category('pens'), self::category('ballpoint-pens', 'pens')], null, new \DateTimeImmutable(self::AT)));
        $ecotone->getRecordedEvents();

        $trees->revise(new ReviseCategoryTree(Channel::of('web'), [
            self::category('winter-sale', validity: Validity::between(new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), null)),
            self::category('pens'),
        ], 1, new \DateTimeImmutable(self::AT)));

        $published = array_values(array_filter($ecotone->getRecordedEvents(), static fn(object $event): bool => $event instanceof CategoryTreeChanged));
        self::assertEquals([new CategoryTreeChanged('web', 2, [
            ['id' => 'pens', 'parent' => null, 'names' => [['locale' => 'pl-PL', 'name' => 'Kategoria pens']], 'validFrom' => null, 'validTo' => null],
            ['id' => 'winter-sale', 'parent' => null, 'names' => [['locale' => 'pl-PL', 'name' => 'Kategoria winter-sale']], 'validFrom' => new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), 'validTo' => null],
        ])], $published, 'the whole tree, by id; ballpoint pens removed');
    }

    #[Test]
    public function a_tree_has_each_category_once_under_a_parent_in_it_and_no_cycle(): void
    {
        $trees = CatalogTestSupport::categoryTrees(CatalogTestSupport::bootstrap());

        foreach ([
            'twice' => [[self::category('pens'), self::category('pens')], 'is in the tree twice'],
            'unknown parent' => [[self::category('ballpoint-pens', 'pens')], 'The parent pens of category ballpoint-pens is not in the tree'],
            'cycle' => [[self::category('a', 'b'), self::category('b', 'c'), self::category('c', 'a')], 'is its own ancestor'],
        ] as $case => [$categories, $because]) {
            try {
                $trees->revise(new ReviseCategoryTree(Channel::of('web'), $categories, null, new \DateTimeImmutable(self::AT)));
                self::fail('Accepted: ' . $case);
            } catch (CategoryTreeNotAllowed $exception) {
                self::assertStringContainsString($because, $exception->getMessage(), $case);
            }
        }
    }

    #[Test]
    public function a_revision_based_on_a_replaced_version_is_refused(): void
    {
        $trees = CatalogTestSupport::categoryTrees(CatalogTestSupport::bootstrap());
        $trees->revise(new ReviseCategoryTree(Channel::of('web'), [self::category('pens')], null, new \DateTimeImmutable(self::AT)));
        $trees->revise(new ReviseCategoryTree(Channel::of('web'), [self::category('pens'), self::category('toys')], 1, new \DateTimeImmutable(self::AT)));

        foreach ([
            'from the replaced version' => [1, 'is at version 2, not 1'],
            'as if there were no tree' => [null, 'is at version 2, not none'],
        ] as $case => [$basedOn, $because]) {
            try {
                $trees->revise(new ReviseCategoryTree(Channel::of('web'), [self::category('pens'), self::category('books')], $basedOn, new \DateTimeImmutable(self::AT)));
                self::fail('Overwrote the toys: ' . $case);
            } catch (CategoryTreeChangedMeanwhile $exception) {
                self::assertStringContainsString($because, $exception->getMessage(), $case);
            }
        }
        $this->expectException(CategoryTreeChangedMeanwhile::class);
        $trees->revise(new ReviseCategoryTree(Channel::of('shop'), [self::category('pens')], 3, new \DateTimeImmutable(self::AT)));
    }

    #[Test]
    public function a_category_is_named_and_not_its_own_parent(): void
    {
        foreach ([
            'own parent' => static fn() => self::category('pens', 'pens'),
            'no name' => static fn() => new Category(CategoryId::of('pens'), null, [], Validity::always()),
            'not a locale' => static fn() => new Category(CategoryId::of('pens'), null, ['polish' => 'Pióra'], Validity::always()),
        ] as $case => $category) {
            try {
                $category();
                self::fail('Accepted: ' . $case);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private static function category(string $id, ?string $parent = null, ?Validity $validity = null): Category
    {
        return new Category(CategoryId::of($id), $parent === null ? null : CategoryId::of($parent), ['pl-PL' => 'Kategoria ' . $id], $validity ?? Validity::always());
    }

    #[Test]
    public function a_revision_is_checked_as_the_first_tree_is(): void
    {
        $trees = CatalogTestSupport::categoryTrees(CatalogTestSupport::bootstrap());
        $trees->revise(new ReviseCategoryTree(Channel::of('web'), [self::category('pens')], null, new \DateTimeImmutable(self::AT)));

        $this->expectException(CategoryTreeNotAllowed::class);
        $this->expectExceptionMessage('is its own ancestor');

        $trees->revise(new ReviseCategoryTree(Channel::of('web'), [self::category('a', 'b'), self::category('b', 'a')], 1, new \DateTimeImmutable(self::AT)));
    }

    #[Test]
    public function the_names_of_a_category_are_kept_by_locale(): void
    {
        $category = new Category(CategoryId::of('pens'), null, ['pl-PL' => 'Długopisy', 'en-GB' => 'Pens'], Validity::always());

        self::assertSame(['en-GB' => 'Pens', 'pl-PL' => 'Długopisy'], $category->names);
    }

    #[Test]
    public function a_category_name_and_id_may_be_as_long_as_their_limits(): void
    {
        self::assertSame(str_repeat('ą', 255), new Category(CategoryId::of('pens'), null, ['pl-PL' => str_repeat('ą', 255)], Validity::always())->names['pl-PL']);
        self::assertSame(64, \strlen(CategoryId::of(str_repeat('a', 64))->value));
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function malformed_category_provider(): iterable
    {
        yield 'blank name' => [static fn() => new Category(CategoryId::of('pens'), null, ['pl-PL' => ' '], Validity::always()), 'Category pens has a name in every locale it is named in'];
        yield 'name too long' => [static fn() => new Category(CategoryId::of('pens'), null, ['pl-PL' => str_repeat('a', 256)], Validity::always()), 'A category name has at most 255 characters'];
        yield 'id too long' => [static fn() => CategoryId::of(str_repeat('a', 65)), 'A category id has at most 64 characters'];
        yield 'id not in lower case' => [static fn() => CategoryId::of('Pens'), '"Pens" is not a category id: lowercase words joined by hyphens'];
    }

    /** @param \Closure(): mixed $make */
    #[Test]
    #[DataProvider('malformed_category_provider')]
    public function a_category_name_and_id_are_bounded(\Closure $make, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        $make();
    }

}
