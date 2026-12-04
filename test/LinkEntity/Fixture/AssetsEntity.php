<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `assets` для LinkEntityTest.
 */
final class AssetsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['assets'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}
