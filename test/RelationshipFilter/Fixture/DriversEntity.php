<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Водители: строка есть не у каждого сотрудника (`employee_id` уникален).
 */
final class DriversEntity extends DatabaseEntitySource
{
    public const array TABLE = ['drivers'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string EMPLOYEE_ID = 'employee_id';

    #[EntityAttribute(type: self::STRING)]
    public const string CATEGORY = 'category';
}
