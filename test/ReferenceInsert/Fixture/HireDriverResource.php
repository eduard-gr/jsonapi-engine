<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Водитель сотрудника; пишет движок.
 */
#[ResourceAttribute('id', column: HireDriversEntity::ID)]
#[ResourceAttribute('license', column: HireDriversEntity::LICENSE)]
final class HireDriverResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'hire-driver';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return HireDriversEntity::class;
    }
}
