<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Водитель сотрудника; пишет себя через помощник фикстур `MainTableWriter`.
 */
#[ResourceAttribute('id', column: HireDriversEntity::ID)]
#[ResourceAttribute('license', column: HireDriversEntity::LICENSE)]
final class HireDriverResource extends AbstractResource implements InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'hire-driver';
    }

    public static function getModel(): string
    {
        return HireDriversEntity::class;
    }
}
