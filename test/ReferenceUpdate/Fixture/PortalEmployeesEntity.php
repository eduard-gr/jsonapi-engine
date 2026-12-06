<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Сотрудники; `department_id` — ссылка на отдел (многие к одному).
 */
final class PortalEmployeesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['portal_employees'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string FIRST_NAME = 'first_name';

    #[EntityAttribute(type: self::INT)]
    public const string DEPARTMENT_ID = 'department_id';
}
