<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Database;

use LogicException;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;

/**
 * Метод `update()` фикстуры над одной таблицей (`Resource\UpdateInterface`): пишет `MainTableWriter`. Классу нужен трейт `WithConnection`.
 */
trait UpdatesMainTable
{
    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        return MainTableWriter::update(pdo: $this->pdo ?? throw new LogicException(static::class . ' is created without a connection'), resource: $this, operation: $operation, link: $link);
    }
}
