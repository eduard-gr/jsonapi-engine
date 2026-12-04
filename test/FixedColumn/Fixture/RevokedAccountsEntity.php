<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Удалённые аккаунты: строки той же таблицы `accounts` с заполненным `deleted_at` — условие `IS_NOT_NULL`.
 */
final class RevokedAccountsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['accounts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'login';

    #[EntityAttribute(type: self::DATETIME, mode: self::READ | self::FIXED, value: self::IS_NOT_NULL)]
    public const string DELETED_AT = 'deleted_at';
}
