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
 * Действующие учётные данные аккаунта: строки `credentials` с пустым `deleted_at`. Среди действующих аккаунт уникален
 * (`unique`), поэтому на сущность можно поставить связь 1-1 — «действующая строка» из нескольких.
 */
final class ActiveCredentialsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['credentials'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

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
