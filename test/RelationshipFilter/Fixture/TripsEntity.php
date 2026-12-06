<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Рейсы сотрудника (один ко многим).
 */
final class TripsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['trips'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT)]
    public const string EMPLOYEE_ID = 'employee_id';

    #[EntityAttribute(type: self::STRING)]
    public const string ROUTE = 'route';
}
