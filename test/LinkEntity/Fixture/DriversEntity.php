<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `drivers` для LinkEntityTest.
 */
final class DriversEntity extends DatabaseEntitySource
{
    public const array TABLE = ['drivers'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string FULL_NAME = 'full_name';
}
