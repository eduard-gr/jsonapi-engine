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
 * Компонент «настройки трекинга»: строки общей таблицы `components` с `component_id = 1200`. Вид компонента — условие сущности
 * (`getCondition()`); `user_profile_id` уникален только среди строк своего вида, поэтому объявлен `PRIMARY`.
 */
final class TrackingComponentEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string USER_PROFILE_ID = 'user_profile_id';

    #[EntityAttribute(type: self::INT, mode: self::READ)]
    public const string COMPONENT_ID = 'component_id';

    #[EntityAttribute(type: self::STRING)]
    public const string DATA = 'data';

    #[\Override]
    public static function getCondition(): ScalarExpression
    {
        return new OperatorExpression(
            '=',
            new ColumnReference(self::COMPONENT_ID),
            new NumericConstant('1200'),
        );
    }
}
