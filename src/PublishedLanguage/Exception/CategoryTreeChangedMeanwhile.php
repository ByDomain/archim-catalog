<?php

declare(strict_types=1);

namespace ArchIM\Catalog\PublishedLanguage\Exception;

/** A revision of a category tree based on a version another revision has replaced: read the tree again and repeat it. */
final class CategoryTreeChangedMeanwhile extends \RuntimeException {}
