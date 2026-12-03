<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage;

use ArchIM\Catalog\PublishedLanguage\Command\ReviseCategoryTree;
use Ecotone\Dbal\DbalTransaction\DbalTransaction;
use Ecotone\Messaging\Attribute\BusinessMethod;
use Ecotone\Messaging\Attribute\Parameter\Payload;

/**
 * The category tree of each channel, revised as a whole. Read it from `ReadModel\CatalogQueriesGateway`. A gateway
 * call does not go through the command bus, so `#[DbalTransaction]` makes the change and its outbox rows one transaction.
 */
#[DbalTransaction]
interface CategoryTreeGateway
{
    final public const string REVISE = 'catalog.category_tree.revise';

    #[BusinessMethod(self::REVISE)]
    public function revise(#[Payload] ReviseCategoryTree $command): void;
}
