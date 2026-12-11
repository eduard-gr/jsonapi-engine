<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сотрудник: цель ссылки аккаунта; пишет себя через помощник фикстур `MainTableWriter`. Его водитель — ребёнок по владению, отдел — ссылка «многие к
 * одному», пропуск — ссылка 1:1 на ресурс, который клиент создать не может.
 */
#[ResourceAttribute('id', column: HireEmployeesEntity::ID)]
#[ResourceAttribute('name', column: HireEmployeesEntity::NAME)]
final class HireEmployeeResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'hire-employee';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'driver' => new OneToOne(
                resource: HireDriverResource::class,
                relation: [HireEmployeesEntity::ID, HireDriversEntity::EMPLOYEE_ID],
            ),
            'department' => new ManyToOne(
                resource: HireDepartmentResource::class,
                relation: [HireEmployeesEntity::DEPARTMENT_ID, HireDepartmentsEntity::ID],
            ),
            'badge' => new OneToOne(
                resource: HireBadgeResource::class,
                relation: [HireEmployeesEntity::BADGE_ID, HireBadgesEntity::ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return HireEmployeesEntity::class;
    }
}
