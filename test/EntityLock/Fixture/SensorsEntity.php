<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\Entity;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\RowLock;

/**
 * Датчик: таблица, на которую у роли приложения нет права `UPDATE`, — строка при проверке не блокируется.
 */
#[Entity(lock: RowLock::None)]
final class SensorsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['sensors'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}
