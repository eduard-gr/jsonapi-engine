<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Отдел: создавать можно, но не попутно через сотрудника.
 */
#[ResourceAttribute('id', column: HireDepartmentsEntity::ID)]
#[ResourceAttribute('name', column: HireDepartmentsEntity::NAME)]
final class HireDepartmentResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'hire-department';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return HireDepartmentsEntity::class;
    }
}
