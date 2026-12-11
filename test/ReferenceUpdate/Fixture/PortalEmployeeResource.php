<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сотрудник; пишет себя через помощник фикстур `MainTableWriter`. Связь `department` — ссылка «многие к одному» на справочник.
 */
#[ResourceAttribute('id', column: PortalEmployeesEntity::ID)]
#[ResourceAttribute('first_name', column: PortalEmployeesEntity::FIRST_NAME)]
final class PortalEmployeeResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'portal-employee';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'department' => new ManyToOne(
                resource: PortalDepartmentResource::class,
                relation: [PortalEmployeesEntity::DEPARTMENT_ID, PortalDepartmentsEntity::ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return PortalEmployeesEntity::class;
    }
}
