<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Компонент с атрибутом-объектом `settings` над одной колонкой типа `json`: без `SerializeInterface` и
 * своей сборки значения, читает библиотека по описанию, пишет себя через помощник фикстур `MainTableWriter` (значение — текстом JSON).
 */
#[ResourceAttribute('id', column: ComponentsEntity::ID)]
#[ResourceAttribute('name', column: ComponentsEntity::NAME)]
#[ResourceAttribute('settings', column: ComponentsEntity::DATA)]
final class ComponentResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'component';
    }

    public static function getModel(): string
    {
        return ComponentsEntity::class;
    }
}
