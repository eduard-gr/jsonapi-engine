<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Ошибка описания: `OPTIONAL` у колонки сущности. Набор полей по умолчанию — свойство ресурса, сущность о клиенте
 * не знает.
 */
final class OptionalColumnEntity extends DatabaseEntitySource
{
    public const array TABLE = ['certificates'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING, mode: self::READ | self::OPTIONAL)]
    public const string NOMINAL = 'nominal';
}
