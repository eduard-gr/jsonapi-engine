<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт из `ListedAccountsEntity` (составное условие через `OR`): читается и удаляется.
 */
#[ResourceAttribute('id', column: ListedAccountsEntity::ID)]
#[ResourceAttribute('login', column: ListedAccountsEntity::LOGIN)]
final class ListedAccountResource extends AbstractResource implements DeleteInterface
{
    use WithConnection;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'listed-account';
    }

    public static function getModel(): string
    {
        return ListedAccountsEntity::class;
    }
}
