<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\SchemaTable\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `gadgets` в схеме `main`: имя таблицы — две части.
 */
final class GadgetsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['main', 'gadgets'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string TITLE = 'title';
}
