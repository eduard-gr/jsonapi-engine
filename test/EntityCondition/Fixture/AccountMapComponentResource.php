<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Настройки карты аккаунта: `id` ресурса — id аккаунта, `settings` — колонка `json` целиком. Своего кода у ресурса нет.
 */
#[ResourceAttribute('id', column: AccountMapComponentEntity::ACCOUNT_ID)]
#[ResourceAttribute('settings', column: AccountMapComponentEntity::DATA)]
final class AccountMapComponentResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'map-component';
    }

    public static function getModel(): string
    {
        return AccountMapComponentEntity::class;
    }
}
