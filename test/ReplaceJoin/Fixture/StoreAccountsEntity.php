<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Аккаунт.
 */
final class StoreAccountsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['store_accounts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}
