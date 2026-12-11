<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Настройка аккаунта: `DELETE` нет — список связи обязан назвать все настройки владельца.
 */
#[ResourceAttribute('id', column: StoreComponentsEntity::ID)]
#[ResourceAttribute('data', column: StoreComponentsEntity::DATA)]
final class StoreComponentResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'store-component';
    }

    public static function getModel(): string
    {
        return StoreComponentsEntity::class;
    }
}
