<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\ForeignDataSource;

/**
 * Ошибка описания: `FIXED` у чужого источника — движок SQL для него не строит, подставлять значение некому.
 */
final class FixedForeignSource extends ForeignDataSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, mode: self::READ | self::FIXED)]
    public const string KIND = 'kind';
}
