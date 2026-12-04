<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Машина, которую пишет движок: своего кода записи нет, но значения проверяются классами колонок при разборе.
 */
#[ResourceAttribute('id', column: VehiclesEntity::ID)]
#[ResourceAttribute('name', column: VehiclesEntity::NAME)]
#[ResourceAttribute('vin', column: VehiclesEntity::VIN)]
#[ResourceAttribute('distance_unit', column: VehiclesEntity::DISTANCE_UNIT)]
#[ResourceAttribute('license_end', column: VehiclesEntity::LICENSE_END)]
final class EngineVehicleResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'engine-vehicle';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    public static function getModel(): string
    {
        return VehiclesEntity::class;
    }
}
