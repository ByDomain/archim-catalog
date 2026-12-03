<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage;

use ArchIM\Catalog\PublishedLanguage\Command\CreateCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\PublishCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\ReviseCatalogEntry;
use ArchIM\Catalog\PublishedLanguage\Command\WithdrawCatalogEntry;
use Ecotone\Dbal\DbalTransaction\DbalTransaction;
use Ecotone\Messaging\Attribute\BusinessMethod;
use Ecotone\Messaging\Attribute\Parameter\Payload;

/**
 * Catalog entries: drafted, published and withdrawn. Read the offer from `ReadModel\CatalogQueriesGateway`. A gateway
 * call does not go through the command bus, so `#[DbalTransaction]` makes the change and its outbox rows one transaction.
 */
#[DbalTransaction]
interface CatalogEntryGateway
{
    final public const string CREATE = 'catalog.entry.create';
    final public const string REVISE = 'catalog.entry.revise';
    final public const string PUBLISH = 'catalog.entry.publish';
    final public const string WITHDRAW = 'catalog.entry.withdraw';

    #[BusinessMethod(self::CREATE)]
    public function create(#[Payload] CreateCatalogEntry $command): void;

    #[BusinessMethod(self::REVISE)]
    public function revise(#[Payload] ReviseCatalogEntry $command): void;

    #[BusinessMethod(self::PUBLISH)]
    public function publish(#[Payload] PublishCatalogEntry $command): void;

    #[BusinessMethod(self::WITHDRAW)]
    public function withdraw(#[Payload] WithdrawCatalogEntry $command): void;
}
