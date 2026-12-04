<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Датчик — родитель маршрута `POST /sensors/{id}/calibrations`; его таблица не блокируется.
 */
#[ResourceAttribute('id', column: SensorsEntity::ID)]
#[ResourceAttribute('name', column: SensorsEntity::NAME)]
final class SensorResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'sensor';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'calibrations' => new OneToMany(
                resource: CalibrationResource::class,
                relation: [SensorsEntity::ID, CalibrationsEntity::SENSOR_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return SensorsEntity::class;
    }
}
