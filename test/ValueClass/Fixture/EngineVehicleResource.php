<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Машина, которая пишет себя через помощник фикстур `MainTableWriter`: значения проверяются классами атрибутов при
 * разборе, а в колонку идёт присланное значение.
 */
#[ResourceAttribute('id', column: VehiclesEntity::ID)]
#[ResourceAttribute('name', column: VehiclesEntity::NAME)]
#[ResourceAttribute('vin', column: VehiclesEntity::VIN, class: VinAttribute::class)]
#[ResourceAttribute('distance_unit', column: VehiclesEntity::DISTANCE_UNIT, class: DistanceUnit::class)]
#[ResourceAttribute('license_end', column: VehiclesEntity::LICENSE_END, class: LicenseEndAttribute::class)]
final class EngineVehicleResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'engine-vehicle';
    }

    public static function getModel(): string
    {
        return VehiclesEntity::class;
    }
}
