<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\SchemaTable\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица `gadget_parts` в схеме `main`: детали устройства, много на одно устройство.
 */
final class GadgetPartsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['main', 'gadget_parts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: GadgetsEntity::class)]
    public const string GADGET_ID = 'gadget_id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}
