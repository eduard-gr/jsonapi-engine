<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Database;

use LogicException;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;

/**
 * Метод `insert()` фикстуры над одной таблицей (`Resource\InsertInterface`): пишет `MainTableWriter`. Классу нужен трейт `WithConnection`.
 */
trait InsertsMainTable
{
    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        return MainTableWriter::insert(pdo: $this->pdo ?? throw new LogicException(static::class . ' is created without a connection'), resource: $this, operation: $operation, link: $link);
    }
}
