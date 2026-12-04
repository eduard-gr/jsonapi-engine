<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use RuntimeException;

/**
 * Класс значения над двумя колонками: широта и долгота заданы обе и проверяются вместе.
 */
final readonly class LocationAttribute
{
    public function __construct(
        public float $latitude,
        public float $longitude,
    ) {
        // сравнения записаны так, чтобы NAN и INF тоже не проходили
        if (!($latitude >= -90.0 && $latitude <= 90.0) || !($longitude >= -180.0 && $longitude <= 180.0)) {
            throw new RuntimeException('Invalid location');
        }
    }
}
