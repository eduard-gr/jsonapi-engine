<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Отделы — справочник.
 */
final class PortalDepartmentsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['portal_departments'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';
}
