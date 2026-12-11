<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Database;

use LogicException;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;

/**
 * Метод `delete()` фикстуры над одной таблицей (`Resource\DeleteInterface`): пишет `MainTableWriter`. Классу нужен трейт `WithConnection`.
 */
trait DeletesMainTable
{
    #[\Override]
    public function delete(DeleteOperation $operation, array $link): array
    {
        return MainTableWriter::delete(pdo: $this->pdo ?? throw new LogicException(static::class . ' is created without a connection'), resource: $this, operation: $operation, link: $link);
    }
}
