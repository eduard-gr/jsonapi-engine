<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт над `hire_accounts LEFT JOIN hire_account_employees`; пишет движок. Связь `employee` — 1:1 по ссылке: её
 * ключ лежит в колонке таблицы-посредника, а не в первичном ключе аккаунта.
 */
#[ResourceAttribute('id', column: HireAccountsEntity::ID)]
#[ResourceAttribute('time_zone', column: HireAccountsEntity::TIME_ZONE)]
final class HireAccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'hire-account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'employee' => new OneToOne(
                resource: HireEmployeeResource::class,
                relation: [HireAccountEmployeesEntity::EMPLOYEE_ID, HireEmployeesEntity::ID],
            ),
        ];
    }

    public static function getModel(): Join
    {
        return new LeftJoin(
            left: HireAccountsEntity::class,
            right: HireAccountEmployeesEntity::class,
            relation: [HireAccountsEntity::ID, HireAccountEmployeesEntity::ACCOUNT_ID],
        );
    }
}
