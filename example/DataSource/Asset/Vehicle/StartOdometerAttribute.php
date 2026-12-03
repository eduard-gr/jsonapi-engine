<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\NumberValue;
use RuntimeException;

/** Показание одометра на момент подключения: не отрицательно и помещается в колонку `integer`. */
final readonly class StartOdometerAttribute implements VehicleAttribute, NumberValue
{
    /** Колонка `integer`: верхняя граница типа */
    private const MAX = 2147483647;

    public function __construct(
        #[Column('start_odo')]
        public int $value = 0,
    ) {
        if ($value < 0 || $value > self::MAX) {
            throw new RuntimeException('Invalid start odometer');
        }
    }
}
