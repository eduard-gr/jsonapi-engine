<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Ошибка описания постоянной колонки: неизвестный бит режима.
 */
final class UnknownModeEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string USER_PROFILE_ID = 'user_profile_id';

    #[EntityAttribute(type: self::INT, mode: 64)]
    public const string COMPONENT_ID = 'component_id';
}
