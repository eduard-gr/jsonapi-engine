<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use sad_spirit\pg_builder\enums\LogicalOperator;
use sad_spirit\pg_builder\enums\IsPredicate;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\expressions\IsExpression;
use sad_spirit\pg_builder\nodes\expressions\LogicalExpression;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\expressions\StringConstant;
use sad_spirit\pg_builder\nodes\ScalarExpression;

/**
 * Составное условие сущности: строки `accounts`, которые удалены ИЛИ принадлежат `boris` —
 * `deleted_at IS NOT NULL OR login = 'boris'`. В запросах записи условие стоит рядом с другими через `AND`, поэтому
 * обязано остаться в скобках.
 */
final class ListedAccountsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['accounts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING, mode: self::READ)]
    public const string LOGIN = 'login';

    #[EntityAttribute(type: self::DATETIME, nullable: true, mode: self::READ)]
    public const string DELETED_AT = 'deleted_at';

    #[\Override]
    public static function getCondition(): ScalarExpression
    {
        return new LogicalExpression(
            [
                new IsExpression(
                    new ColumnReference(self::DELETED_AT),
                    IsPredicate::NULL,
                    true,
                ),
                new OperatorExpression(
                    '=',
                    new ColumnReference(self::LOGIN),
                    new StringConstant('boris'),
                ),
            ],
            LogicalOperator::OR,
        );
    }
}
