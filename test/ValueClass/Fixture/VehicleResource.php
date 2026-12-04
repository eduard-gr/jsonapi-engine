<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ValueClass\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\SerializeInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * Машина со своим кодом записи и составным атрибутом `location`: в `update()` значения приходят готовыми объектами
 * (`$operation->attributes->getObjects()`).
 */
#[ResourceAttribute('id', column: VehiclesEntity::ID)]
#[ResourceAttribute('name', column: VehiclesEntity::NAME)]
#[ResourceAttribute('vin', column: VehiclesEntity::VIN)]
#[ResourceAttribute('distance_unit', column: VehiclesEntity::DISTANCE_UNIT)]
#[ResourceAttribute('license_end', column: VehiclesEntity::LICENSE_END)]
#[ResourceAttribute('location', column: [VehiclesEntity::LATITUDE, VehiclesEntity::LONGITUDE], nullable: true)]
final class VehicleResource extends AbstractResource implements SerializeInterface, UpdateInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'vehicle';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    public static function getModel(): string
    {
        return VehiclesEntity::class;
    }

    #[\Override]
    public function serialize(array $tuple, array $fields): ResourceRecord
    {
        return new ResourceRecord(
            id: (int) $tuple[VehiclesEntity::ID],
            type: self::getType(),
            attributes: [],
            relationships: [],
        );
    }

    /**
     * Ничего не пишет: тесту нужны только объекты операции
     */
    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        return [VehiclesEntity::ID => $operation->identity->id];
    }
}
