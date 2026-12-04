<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Связка «объект — водитель»: таблица связей без первичного ключа. Участвует только присоединённым звеном модели
 * объекта; объект в ней встречается один раз (`unique`), поэтому присоединение не размножает строки.
 */
final class AssetDriverRelationEntity extends DatabaseEntitySource
{
    public const array TABLE = ['asset_drivers'];

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: DriversEntity::class)]
    public const string DRIVER_ID = 'driver_id';
}
