<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт из `ListedAccountsEntity` (составное условие через `OR`): читается и удаляется.
 */
#[ResourceAttribute('id', column: ListedAccountsEntity::ID)]
#[ResourceAttribute('login', column: ListedAccountsEntity::LOGIN)]
final class ListedAccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'listed-account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::DELETE;
    }

    public static function getModel(): string
    {
        return ListedAccountsEntity::class;
    }
}
