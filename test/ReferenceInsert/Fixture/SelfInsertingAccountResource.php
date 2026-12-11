<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use PDO;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Тот же аккаунт, но пишет себя сам (`InsertInterface`): запоминает, какую ссылку на сотрудника получил и видит
 * ли сотрудника ребёнком.
 */
#[ResourceAttribute('id', column: HireAccountsEntity::ID)]
#[ResourceAttribute('time_zone', column: HireAccountsEntity::TIME_ZONE)]
final class SelfInsertingAccountResource extends AbstractResource implements InsertInterface
{
    /** Идентификатор сотрудника из ссылки последнего вызова `insert()` */
    public static ?int $employee_id = null;

    /** Видел ли последний вызов `insert()` сотрудника ребёнком */
    public static ?bool $has_children = null;

    public function __construct(
        private PDO $pdo,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'self-inserting-account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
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
        self::$employee_id = $operation->references->has('employee') ? $operation->references->getId('employee') : null;
        self::$has_children = $operation->hasChildren('employee');

        $account = $this->pdo->prepare('insert into hire_accounts (time_zone) values (:time_zone) returning id');
        $account->execute(['time_zone' => $operation->attributes->getString('time_zone')]);
        $id = (int) $account->fetchColumn();
        if (self::$employee_id !== null) {
            $this->pdo
                ->prepare('insert into hire_account_employees (account_id, employee_id) values (:account_id, :employee_id)')
                ->execute(['account_id' => $id, 'employee_id' => self::$employee_id]);
        }

        return [HireAccountsEntity::ID => $id];
    }
}
