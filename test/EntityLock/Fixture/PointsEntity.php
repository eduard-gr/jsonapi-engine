<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Точка калибровки: ребёнок калибровки, родитель которой блокируется по умолчанию.
 */
final class PointsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['points'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: CalibrationsEntity::class)]
    public const string CALIBRATION_ID = 'calibration_id';

    #[EntityAttribute(type: self::INT)]
    public const string LEVEL = 'level';
}
