<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Компонент «настройки трекинга»: строки общей таблицы `components` с `component_id = 1200`. Вид компонента — постоянная колонка
 * (`FIXED`); `user_profile_id` уникален только среди строк своего вида, поэтому объявлен `PRIMARY`.
 */
final class TrackingComponentEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string USER_PROFILE_ID = 'user_profile_id';

    #[EntityAttribute(type: self::INT, mode: self::READ | self::FIXED, value: 1200)]
    public const string COMPONENT_ID = 'component_id';

    #[EntityAttribute(type: self::STRING)]
    public const string DATA = 'data';
}
