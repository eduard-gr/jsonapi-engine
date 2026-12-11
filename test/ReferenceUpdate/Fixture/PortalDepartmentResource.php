<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Отдел — справочник: на него ссылаются многие сотрудники.
 */
#[ResourceAttribute('id', column: PortalDepartmentsEntity::ID)]
#[ResourceAttribute('name', column: PortalDepartmentsEntity::NAME)]
final class PortalDepartmentResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'portal-department';
    }

    public static function getModel(): string
    {
        return PortalDepartmentsEntity::class;
    }
}
