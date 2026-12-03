<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

/**
 * An offer related to the product asked about, by a relationship of Product read "from TYPE to": `to` when the product
 * asked about is the `from` side (it is `REPLACED_BY` the offer), `from` when it is the `to` side (the offer is a
 * `SPARE_PART_FOR` it). A symmetric relationship is read `to` from either side.
 */
final readonly class RelatedOffer
{
    public function __construct(
        public string $type,
        public string $direction,
        public OfferRecord $offer,
    ) {}
}
