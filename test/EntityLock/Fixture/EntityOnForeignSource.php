<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Model\Entity;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\ForeignDataSource;
use Ggs\JsonApiEngine\Model\RowLock;

/**
 * Ошибка описания: параметры таблицы (`#[Entity]`) у чужого источника — таблицы у него нет.
 */
#[Entity(lock: RowLock::None)]
final class EntityOnForeignSource extends ForeignDataSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';
}
