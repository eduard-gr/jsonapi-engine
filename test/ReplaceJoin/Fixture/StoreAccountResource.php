<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт с двумя связями «один ко многим»: настройки (удалять нельзя) и телефоны (удаляет библиотека).
 */
#[ResourceAttribute('id', column: StoreAccountsEntity::ID)]
#[ResourceAttribute('name', column: StoreAccountsEntity::NAME)]
final class StoreAccountResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'store-account';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'components' => new OneToMany(
                resource: StoreComponentResource::class,
                relation: [StoreAccountsEntity::ID, StoreComponentsEntity::ACCOUNT_ID],
            ),
            'phones' => new OneToMany(
                resource: StorePhoneResource::class,
                relation: [StoreAccountsEntity::ID, StorePhonesEntity::ACCOUNT_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return StoreAccountsEntity::class;
    }
}
