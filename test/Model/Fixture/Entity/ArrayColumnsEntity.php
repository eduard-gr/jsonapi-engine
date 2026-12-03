<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Entity;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;

/**
 * Сущность, описанная массивом `COLUMNS` (вторая запись): остальные сущности тестов описаны `#[EntityAttribute]`,
 * эта держит под тестом массив.
 */
final class ArrayColumnsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['array_columns'];

    public const string ID = 'id';
    public const string TITLE = 'title';

    public const array COLUMNS = [
        self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
        self::TITLE => ['column' => 'caption', 'type' => self::STRING, 'nullable' => true],
    ];
}
