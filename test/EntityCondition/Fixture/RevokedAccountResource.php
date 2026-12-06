<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Удалённый аккаунт (`RevokedAccountsEntity`, условие `deleted_at IS NOT NULL`), только чтение.
 */
#[ResourceAttribute('id', column: RevokedAccountsEntity::ID)]
#[ResourceAttribute('login', column: RevokedAccountsEntity::LOGIN)]
final class RevokedAccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'revoked-account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return RevokedAccountsEntity::class;
    }
}
