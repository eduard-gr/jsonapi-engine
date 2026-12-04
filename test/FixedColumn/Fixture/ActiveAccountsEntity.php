<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Действующие аккаунты: строки таблицы `accounts` с пустым `deleted_at` (мягкое удаление). Условие — постоянная колонка
 * с `IS_NULL` вместо значения; удалённых строк сущность не видит.
 */
final class ActiveAccountsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['accounts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'login';

    #[EntityAttribute(type: self::DATETIME, nullable: true, mode: self::READ | self::FIXED, value: self::IS_NULL)]
    public const string DELETED_AT = 'deleted_at';
}
