<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Аккаунты сотрудников: строка есть не у каждого (`employee_id` уникален).
 */
final class StaffAccountsEntity extends DatabaseEntitySource
{
    public const array TABLE = ['staff_accounts'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string EMPLOYEE_ID = 'employee_id';

    #[EntityAttribute(type: self::STRING)]
    public const string LOGIN = 'login';
}
