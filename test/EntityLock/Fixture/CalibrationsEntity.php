<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Калибровка датчика: без атрибута `#[Entity]` — блокировка по умолчанию (`FOR KEY SHARE`).
 */
final class CalibrationsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['calibrations'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: SensorsEntity::class)]
    public const string SENSOR_ID = 'sensor_id';

    #[EntityAttribute(type: self::INT)]
    public const string VALUE = 'value';
}
