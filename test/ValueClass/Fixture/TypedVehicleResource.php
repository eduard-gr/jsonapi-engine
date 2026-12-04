<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Машина, у атрибута которой свой `type`: дата лежит в строковой колонке. Значение для класса приводится по типу
 * атрибута, а не колонки.
 */
#[ResourceAttribute('id', column: VehiclesEntity::ID)]
#[ResourceAttribute('registered', column: VehiclesEntity::NAME, type: self::DATE, class: LicenseEndAttribute::class)]
final class TypedVehicleResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'typed-vehicle';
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
