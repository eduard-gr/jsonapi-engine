<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Показание зонда: атрибута `#[Entity]` нет — детей читают с `FOR UPDATE`.
 */
final class ProbeReadingsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['probe_readings'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, constraint: self::FOREIGN, references: ProbesEntity::class)]
    public const string PROBE_ID = 'probe_id';

    #[EntityAttribute(type: self::INT)]
    public const string VALUE = 'value';
}
