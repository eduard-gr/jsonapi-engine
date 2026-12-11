<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Точка калибровки.
 */
#[ResourceAttribute('id', column: PointsEntity::ID)]
#[ResourceAttribute('level', column: PointsEntity::LEVEL)]
final class PointResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'point';
    }

    public static function getModel(): string
    {
        return PointsEntity::class;
    }
}
