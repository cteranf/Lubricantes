<?php

namespace App\Support;

/**
 * Deliberately small subset of SUNAT Catalog 03 for service lines.
 * ZZ is the official service unit; NIU is intentionally not accepted here.
 */
final class ServiceUnitCatalog
{
    public const UNITS = [
        'ZZ' => 'Unidad de servicio',
    ];

    public static function valid(?string $unitCode): bool
    {
        return $unitCode !== null && array_key_exists(strtoupper($unitCode), self::UNITS);
    }

    public static function validQuantity(?string $nature, int $quantity): bool
    {
        return $quantity > 0 && in_array($nature, ['quantifiable', 'non_quantifiable'], true)
            && ($nature !== 'non_quantifiable' || $quantity === 1);
    }
}
