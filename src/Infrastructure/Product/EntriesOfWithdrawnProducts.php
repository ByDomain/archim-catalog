<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Product;

use ArchIM\Catalog\Entry\EntriesOfProducts;
use ArchIM\Catalog\Entry\WithdrawalReason;
use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\PublishedLanguage\CatalogEntryGateway;
use ArchIM\Catalog\PublishedLanguage\Command\WithdrawCatalogEntry;
use Ecotone\Messaging\Attribute\Asynchronous;
use Ecotone\Messaging\Attribute\Parameter\Reference;
use Ecotone\Modelling\Attribute\CommandHandler;
use Ecotone\Modelling\CommandBus;

/**
 * A definition Product withdraws takes its catalog entries with it: every entry of it that is not withdrawn yet is
 * withdrawn from the moment the definition is (`product-withdrawn`), and a published one publishes
 * `catalog_entry_withdrawn`. The offer stops at that moment anyway, since no version of the definition is valid then;
 * the withdrawal of the entries makes it a fact of Catalog.
 *
 * In two steps, as Product ends the relationships of a withdrawn definition: `CatalogProducts`, handling Product's
 * event on `catalog.product_events`, records the withdrawal and sends one `WithdrawCatalogEntry` per entry to
 * `catalog.housekeeping` in one transaction; each is handled in a transaction of its own. An entry created afterwards
 * meets the recorded withdrawal and cannot outlive it (`CatalogEntry`). Two transactions running at the same time at READ
 * COMMITTED leave a narrow window: an entry created while the withdrawal is being recorded is neither listed nor refused.
 * Repeating any step is harmless: a withdrawn entry is not withdrawn again.
 *
 * `withdrawnAt` is the moment of Product's fact (`public.occurredAt`), not Catalog's clock, so a repeated delivery and a
 * re-publication give the same withdrawal.
 */
final class EntriesOfWithdrawnProducts
{
    public const string WITHDRAW_ENTRY = 'catalog.housekeeping.withdraw-entry';

    public static function withdrawEntriesOf(WithdrawnProduct $withdrawal, \DateTimeImmutable $withdrawnAt, EntriesOfProducts $entries, CommandBus $commandBus): void
    {
        foreach ($entries->notWithdrawn($withdrawal->product) as $entryId) {
            $commandBus->sendWithRouting(self::WITHDRAW_ENTRY, new WithdrawCatalogEntry($entryId, $withdrawal->withdrawnFrom, WithdrawalReason::PRODUCT_WITHDRAWN, $withdrawnAt));
        }
    }

    #[Asynchronous(CatalogConfig::HOUSEKEEPING)]
    #[CommandHandler(self::WITHDRAW_ENTRY, endpointId: 'catalog.housekeeping.withdraw_entry')]
    public function withdrawEntry(WithdrawCatalogEntry $command, #[Reference] CommandBus $commandBus): void
    {
        $commandBus->sendWithRouting(CatalogEntryGateway::WITHDRAW, $command);
    }
}
