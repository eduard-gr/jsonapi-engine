<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\InvalidDescribed;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Ошибки описания колонок PHP-атрибутами: подключается через `require_once`, классы — только для
 * `EntityAttributeTest`.
 */

/** Колонки записаны и массивом `COLUMNS`, и PHP-атрибутом. */
final class DescribedTwiceEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    public const array COLUMNS = [
        self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
    ];
}

/** Строковая константа без `#[EntityAttribute]` — колонкой она не стала. */
final class DescribedLooseConstantEntity extends DatabaseEntitySource
{
    public const array TABLE = ['components'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    public const string CODE = 'code';
}
