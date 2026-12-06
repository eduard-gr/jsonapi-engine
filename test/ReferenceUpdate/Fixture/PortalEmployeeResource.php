<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сотрудник; пишет движок. Связь `department` — ссылка «многие к одному» на справочник.
 */
#[ResourceAttribute('id', column: PortalEmployeesEntity::ID)]
#[ResourceAttribute('first_name', column: PortalEmployeesEntity::FIRST_NAME)]
final class PortalEmployeeResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'portal-employee';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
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
