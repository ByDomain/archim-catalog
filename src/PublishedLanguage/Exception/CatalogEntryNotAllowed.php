<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\Exception;

/** A change of a catalog entry that its rules refuse; the message says why. */
final class CatalogEntryNotAllowed extends \DomainException {}
