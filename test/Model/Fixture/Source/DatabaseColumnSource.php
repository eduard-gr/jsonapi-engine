<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Model\Fixture\Source;

use Ggs\JsonApiEngine\Model\DataSource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\ForeignDataSource;

/**
 * Неверный чужой источник: ключ `column` (имя колонки в БД) есть только у сущности.
 */
final class DatabaseColumnSource extends ForeignDataSource
{
    #[EntityAttribute(type: self::INT, column: 'source_id', constraint: self::PRIMARY)]
    public const string ID = 'id';
}
