<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Отдел: создавать можно, но не попутно через сотрудника.
 */
#[ResourceAttribute('id', column: HireDepartmentsEntity::ID)]
#[ResourceAttribute('name', column: HireDepartmentsEntity::NAME)]
final class HireDepartmentResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'hire-department';
    }

    public static function getModel(): string
    {
        return HireDepartmentsEntity::class;
    }
}
