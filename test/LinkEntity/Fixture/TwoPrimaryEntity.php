<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\LinkEntity\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Ошибка описания: два первичных ключа — составных ключей нет.
 */
final class TwoPrimaryEntity extends DatabaseEntitySource
{
    public const array TABLE = ['asset_drivers'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string DRIVER_ID = 'driver_id';
}
