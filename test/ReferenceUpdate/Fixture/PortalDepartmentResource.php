<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Отдел — справочник: на него ссылаются многие сотрудники.
 */
#[ResourceAttribute('id', column: PortalDepartmentsEntity::ID)]
#[ResourceAttribute('name', column: PortalDepartmentsEntity::NAME)]
final class PortalDepartmentResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'portal-department';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    public static function getModel(): string
    {
        return PortalDepartmentsEntity::class;
    }
}
