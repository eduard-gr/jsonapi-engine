<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Журнал аккаунтов над всей таблицей (`AllAccountsEntity`): удалённые и действующие вместе, выбирает клиент —
 * `filter[deleted_at][null]=true|false` (`Operator::IsNull`).
 */
#[ResourceAttribute('id', column: AllAccountsEntity::ID)]
#[ResourceAttribute('login', column: AllAccountsEntity::LOGIN)]
#[ResourceAttribute('deleted_at', column: AllAccountsEntity::DELETED_AT, mode: self::READ, filter: [Operator::IsNull])]
final class AccountLogResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'account-log';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return AllAccountsEntity::class;
    }
}
