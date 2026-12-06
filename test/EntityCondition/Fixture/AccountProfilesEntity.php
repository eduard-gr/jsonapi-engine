<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица аккаунтов `pb_user_profile` для CompositeKeyTest.
 */
final class AccountProfilesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['pb_user_profile'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'pbup_id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'pbup_login';
}
