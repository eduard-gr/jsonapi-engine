<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Калибровка: ребёнок датчика и родитель маршрута `POST /calibrations/{id}/points`; её таблица блокируется.
 */
#[ResourceAttribute('id', column: CalibrationsEntity::ID)]
#[ResourceAttribute('value', column: CalibrationsEntity::VALUE)]
final class CalibrationResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'calibration';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'points' => new OneToMany(
                resource: PointResource::class,
                relation: [CalibrationsEntity::ID, PointsEntity::CALIBRATION_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CalibrationsEntity::class;
    }
}
