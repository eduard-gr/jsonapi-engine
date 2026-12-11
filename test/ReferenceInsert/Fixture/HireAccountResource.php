<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\Example\Database\MainTableWriter;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use LogicException;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт над `hire_accounts LEFT JOIN hire_account_employees`; пишет себя сам: строку аккаунта и, если есть
 * ссылка на сотрудника, строку посредника. Связь `employee` — 1:1 по ссылке: её
 * ключ лежит в колонке таблицы-посредника, а не в первичном ключе аккаунта.
 */
#[ResourceAttribute('id', column: HireAccountsEntity::ID)]
#[ResourceAttribute('time_zone', column: HireAccountsEntity::TIME_ZONE)]
final class HireAccountResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'hire-account';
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

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $pdo = $this->pdo ?? throw new LogicException(self::class . ' is created without a connection');
        $row = MainTableWriter::getRow(resource: $this, attributes: $operation->attributes, references: $operation->references);
        $employee_id = $row[HireAccountEmployeesEntity::EMPLOYEE_ID] ?? null;
        unset($row[HireAccountEmployeesEntity::EMPLOYEE_ID]);
        $id = MainTableWriter::insertRow(pdo: $pdo, entity: HireAccountsEntity::class, row: [...$row, ...$link]);
        // Сотрудник — существующий или только что созданный — приходит одинаково: идентификатором в ссылке
        if ($employee_id !== null) {
            MainTableWriter::insertRow(pdo: $pdo, entity: HireAccountEmployeesEntity::class, row: [
                HireAccountEmployeesEntity::ACCOUNT_ID => $id,
                HireAccountEmployeesEntity::EMPLOYEE_ID => $employee_id,
            ]);
        }

        return [HireAccountsEntity::ID => $id];
    }
}
