<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\expressions\NumericConstant;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\ScalarExpression;

/**
 * Настройки карты аккаунта: строки `pb_user_component` с `pbcom_id = 70`. Ключ таблицы составной — (аккаунт,
 * компонент); компонент закрыт условием сущности (`getCondition()`), и среди таких строк аккаунт уникален — он объявлен `PRIMARY` и
 * становится `id` ресурса. Суррогатный ключ таблице не нужен.
 */
final class AccountMapComponentEntity extends DatabaseEntitySource
{
    public const array TABLE = ['pb_user_component'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ACCOUNT_ID = 'pbup_id';

    #[EntityAttribute(type: self::INT, mode: self::READ)]
    public const string COMPONENT_ID = 'pbcom_id';

    #[EntityAttribute(type: self::JSON, nullable: true)]
    public const string DATA = 'pbucom_data';

    #[\Override]
    public static function getCondition(): ScalarExpression
    {
        return new OperatorExpression(
            '=',
            new ColumnReference(self::COMPONENT_ID),
            new NumericConstant('70'),
        );
    }
}
