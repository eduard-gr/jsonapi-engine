<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт сотрудника.
 */
#[ResourceAttribute('id', column: StaffAccountsEntity::ID)]
#[ResourceAttribute('login', column: StaffAccountsEntity::LOGIN)]
final class StaffAccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'staff-account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return StaffAccountsEntity::class;
    }
}
