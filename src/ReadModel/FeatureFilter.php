<?php

declare(strict_types=1);

namespace ArchIM\Catalog\ReadModel;

use Assert\Assertion;

/**
 * A criterion on the features of the definition version valid at the moment asked about: the feature `name` exists
 * and, with a `value`, allows it: one of its allowed values, or a number within its numeric or decimal range. It tells
 * what the definition allows (available with the feature), not what value a particular item has. A value is checked
 * only against allowed values and ranges: a feature with another constraint (a pattern, a date range, none) never
 * matches a filter with a value, only one without.
 */
final readonly class FeatureFilter
{
    public function __construct(
        public string $name,
        public ?string $value = null,
    ) {
        Assertion::notBlank($name, 'A feature is named');
    }

    /** The value as a number, for a range; null when it is none. */
    public function number(): ?string
    {
        return $this->value !== null && preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $this->value) === 1 ? $this->value : null;
    }
}
