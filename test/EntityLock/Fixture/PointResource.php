<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Точка калибровки.
 */
#[ResourceAttribute('id', column: PointsEntity::ID)]
#[ResourceAttribute('level', column: PointsEntity::LEVEL)]
final class PointResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'point';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return PointsEntity::class;
    }
}
