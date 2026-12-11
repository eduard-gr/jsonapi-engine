<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт со связью 1-1 `map-component`: настройки карты читаются тем же запросом, по `pbup_id`.
 */
#[ResourceAttribute('id', column: AccountProfilesEntity::ID)]
#[ResourceAttribute('login', column: AccountProfilesEntity::LOGIN)]
final class AccountProfileResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'account';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'map-component' => new OneToOne(
                resource: AccountMapComponentResource::class,
                relation: [AccountProfilesEntity::ID, AccountMapComponentEntity::ACCOUNT_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return AccountProfilesEntity::class;
    }
}
