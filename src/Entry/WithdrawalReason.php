<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Entry;

enum WithdrawalReason: string
{
    /** Withdrawn by a person running the catalog. */
    case MANUAL = 'manual';
    /** Product withdrew the definition the entry offers (`EntriesOfWithdrawnProducts`). */
    case PRODUCT_WITHDRAWN = 'product-withdrawn';
}
