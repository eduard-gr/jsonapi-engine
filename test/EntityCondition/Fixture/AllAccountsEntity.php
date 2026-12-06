<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Вся таблица `accounts` без условия сущности: `deleted_at` — обычная колонка, выбирает клиент фильтром `null`.
 */
final class AllAccountsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['accounts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'login';

    #[EntityAttribute(type: self::DATETIME, nullable: true, mode: self::READ)]
    public const string DELETED_AT = 'deleted_at';
}
