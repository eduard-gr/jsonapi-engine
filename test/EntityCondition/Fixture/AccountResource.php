<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Действующий аккаунт (`ActiveAccountsEntity`): удалённые не читаются и не пишутся. Связь 1-1 `credential` — действующие
 * учётные данные, из той же строки запроса.
 */
#[ResourceAttribute('id', column: ActiveAccountsEntity::ID)]
#[ResourceAttribute('login', column: ActiveAccountsEntity::LOGIN)]
final class AccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'credential' => new OneToOne(
                resource: CredentialResource::class,
                relation: [ActiveAccountsEntity::ID, ActiveCredentialsEntity::ACCOUNT_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return ActiveAccountsEntity::class;
    }
}
