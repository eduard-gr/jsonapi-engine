<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Звонок с телефона.
 */
final class StoreCallsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['store_calls'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT)]
    public const string PHONE_ID = 'phone_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NOTE = 'note';
}
