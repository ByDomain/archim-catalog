<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Converter;

use ArchIM\Validity;

/**
 * The stored shape of values inside Catalog's private events, shared by the event converters and the read models.
 * Dates are ISO 8601 with microseconds, in UTC as every moment inside a module; an open end of a validity is null, as in
 * public events.
 *
 * @internal
 */
final class StoredValues
{
    public const string DATE_FORMAT = 'Y-m-d\TH:i:s.uP';

    public static function date(\DateTimeImmutable $date): string
    {
        return $date->format(self::DATE_FORMAT);
    }

    public static function toDate(string $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $date) ?: throw new \InvalidArgumentException('Not a stored date: ' . $date);
    }

    /** @return array{validFrom: ?string, validTo: ?string} */
    public static function validity(Validity $validity): array
    {
        return [
            'validFrom' => self::openFrom($validity) === null ? null : self::date($validity->validFrom),
            'validTo' => self::openTo($validity) === null ? null : self::date($validity->validTo),
        ];
    }

    /** @param array{validFrom: ?string, validTo: ?string} $validity */
    public static function toValidity(array $validity): Validity
    {
        return Validity::between(
            $validity['validFrom'] === null ? null : self::toDate($validity['validFrom']),
            $validity['validTo'] === null ? null : self::toDate($validity['validTo']),
        );
    }

    /** The start of a validity, null when it is open. */
    public static function openFrom(Validity $validity): ?\DateTimeImmutable
    {
        return $validity->validFrom == Validity::always()->validFrom ? null : $validity->validFrom;
    }

    /** The end of a validity, null when it is open. */
    public static function openTo(Validity $validity): ?\DateTimeImmutable
    {
        return $validity->validTo == Validity::always()->validTo ? null : $validity->validTo;
    }
}
