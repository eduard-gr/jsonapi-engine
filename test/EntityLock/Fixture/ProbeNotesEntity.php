<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\Entity;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\RowLock;

/**
 * Заметка зонда: у роли нет права `UPDATE` на таблицу — детей читают без `FOR UPDATE`.
 */
#[Entity(lock: RowLock::None)]
final class ProbeNotesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['probe_notes'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: ProbesEntity::class)]
    public const string PROBE_ID = 'probe_id';

    #[EntityAttribute(type: self::STRING)]
    public const string TEXT = 'text';
}
