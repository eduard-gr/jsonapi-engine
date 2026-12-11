<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;

/**
 * Таблица-посредник аккаунта и сотрудника: `account_id` — колонка соединения с аккаунтом, `employee_id` — колонка
 * ссылки на сотрудника.
 */
final class HireAccountEmployeesEntity extends DatabaseEntitySource
{
    public const array TABLE = ['hire_account_employees'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string LINK_ID = 'link_id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string ACCOUNT_ID = 'account_id';

    #[EntityAttribute(type: self::INT, unique: true)]
    public const string EMPLOYEE_ID = 'employee_id';
}
