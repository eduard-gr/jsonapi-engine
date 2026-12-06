<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сотрудник: необязательные связи 1-1 `driver` и `account`, рейсы `trips` (один ко многим).
 */
#[ResourceAttribute('id', column: EmployeesEntity::ID)]
#[ResourceAttribute('name', column: EmployeesEntity::NAME)]
final class EmployeeResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'employee';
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
            'driver' => new OneToOne(
                resource: DriverResource::class,
                relation: [EmployeesEntity::ID, DriversEntity::EMPLOYEE_ID],
            ),
            'account' => new OneToOne(
                resource: StaffAccountResource::class,
                relation: [EmployeesEntity::ID, StaffAccountsEntity::EMPLOYEE_ID],
            ),
            'trips' => new OneToMany(
                resource: TripResource::class,
                relation: [EmployeesEntity::ID, TripsEntity::EMPLOYEE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return EmployeesEntity::class;
    }
}
