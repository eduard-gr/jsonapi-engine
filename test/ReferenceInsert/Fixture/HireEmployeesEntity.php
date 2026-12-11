<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Сотрудник: ссылается на отдел (многие к одному) и на пропуск (один к одному).
 */
final class HireEmployeesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['hire_employees'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::STRING)]
    public const string NAME = 'name';

    #[EntityAttribute(type: self::INT, nullable: true)]
    public const string DEPARTMENT_ID = 'department_id';

    #[EntityAttribute(type: self::INT, unique: true, nullable: true)]
    public const string BADGE_ID = 'badge_id';
}
