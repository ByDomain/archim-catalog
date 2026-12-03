<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Completeness;

use ArchIM\Catalog\Entry\Locale;
use Assert\Assertion;

/**
 * What an entry needs to be complete for a channel, a customer's rule: a text in every one of `locales`, every one of
 * `metadataKeys`, a place in a category of the channel's tree (`inCategory`), and a party in every one of `partyRoles`
 * of the product (manufacturer, brand owner, …) at the moment asked about.
 */
final readonly class ChannelRequirements
{
    /**
     * @param list<Locale> $locales
     * @param list<string> $metadataKeys
     * @param list<string> $partyRoles Product's vocabulary of product–party links
     */
    public function __construct(
        public array $locales = [],
        public array $metadataKeys = [],
        public bool $inCategory = false,
        public array $partyRoles = [],
    ) {
        Assertion::allIsInstanceOf($locales, Locale::class);
        Assertion::allString($metadataKeys);
        Assertion::allString($partyRoles);
    }

    public static function none(): self
    {
        return new self();
    }
}
