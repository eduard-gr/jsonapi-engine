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
 * Машина, у атрибута которой свой `type`: дата лежит в строковой колонке. Значение для класса приводится по типу
 * атрибута, а не колонки.
 */
#[ResourceAttribute('id', column: VehiclesEntity::ID)]
#[ResourceAttribute('registered', column: VehiclesEntity::NAME, type: self::DATE, class: LicenseEndAttribute::class)]
final class TypedVehicleResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'typed-vehicle';
    }

    public static function getModel(): string
    {
        return VehiclesEntity::class;
    }
}
