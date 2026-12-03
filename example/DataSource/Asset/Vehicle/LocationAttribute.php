<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use RuntimeException;

/**
 * Местоположение: широта и долгота в градусах. Занимает две колонки, поэтому одного `value`
 * у него нет: у каждого свойства своя колонка. Координаты всегда заданы обе.
 */
final readonly class LocationAttribute implements VehicleAttribute
{
    public function __construct(
        #[Column('fmobjveh_lat')]
        public float $latitude,
        #[Column('fmobjveh_lon')]
        public float $longitude,
    ) {
        // сравнения записаны так, чтобы NAN и INF тоже не проходили
        if (!($latitude >= -90.0 && $latitude <= 90.0) || !($longitude >= -180.0 && $longitude <= 180.0)) {
            throw new RuntimeException('Invalid location');
        }
    }
}
