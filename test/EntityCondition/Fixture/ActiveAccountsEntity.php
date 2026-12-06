<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use sad_spirit\pg_builder\enums\IsPredicate;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\expressions\IsExpression;
use sad_spirit\pg_builder\nodes\ScalarExpression;

/**
 * Действующие аккаунты: строки таблицы `accounts` с пустым `deleted_at` (мягкое удаление). Условие сущности
 * (`getCondition()`) — `deleted_at IS NULL`; удалённых строк сущность не видит.
 */
final class ActiveAccountsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['accounts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'login';

    #[EntityAttribute(type: self::DATETIME, nullable: true, mode: self::READ)]
    public const string DELETED_AT = 'deleted_at';

    #[\Override]
    public static function getCondition(): ScalarExpression
    {
        return new IsExpression(
            new ColumnReference(self::DELETED_AT),
            IsPredicate::NULL,
        );
    }
}
