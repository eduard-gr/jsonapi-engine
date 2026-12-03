<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource\Asset\FuelStation;

use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\NumberValue;
use RuntimeException;

/** Число колонок на станции: хотя бы одна и не больше, чем вмещает колонка `smallint`. */
final readonly class PumpCountAttribute implements FuelStationAttribute, NumberValue
{
    /** Колонка `smallint`: верхняя граница типа */
    private const MAX = 32767;

    public function __construct(
        #[Column('pumps')]
        public int $value = 1,
    ) {
        if ($value < 1 || $value > self::MAX) {
            throw new RuntimeException('Invalid pump count');
        }
    }
}
