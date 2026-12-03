<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Ошибка описания постоянной колонки: `FIXED` вместе с `WRITE`.
 */
final class FixedWritableEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string USER_PROFILE_ID = 'user_profile_id';

    #[EntityAttribute(type: self::INT, mode: self::WRITE | self::FIXED, value: 70)]
    public const string COMPONENT_ID = 'component_id';
}
