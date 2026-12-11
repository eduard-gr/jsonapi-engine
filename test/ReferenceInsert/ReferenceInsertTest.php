<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Schema\DeclaredSchema;
use Ggs\JsonApiEngine\Executor\Exception\WriteConstraintException;
use Ggs\JsonApiEngine\Executor\Insert\InsertReferenceJoinWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireAccountEmployeesEntity;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireAccountResource;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireAccountsEntity;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireBadgeResource;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireBadgesEntity;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireDepartmentResource;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireDepartmentsEntity;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireDriverResource;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireDriversEntity;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireEmployeeResource;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\HireEmployeesEntity;
use Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture\SelfInsertingAccountResource;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Создание ресурса вместе с новой целью его связи-ссылки 1:1: `POST /accounts` с новым сотрудником (`lid`) в
 * `included`, связь `account.employee` = `[hire_account_employees.employee_id, hire_employees.id]` (ключ связи — в
 * таблице-посреднике на стороне аккаунта). Парсер кладёт сотрудника в `relationships` как вставку; планировщик ставит
 * `InsertReferenceJoinNode` (цель, затем ресурс места); исполнитель пишет сотрудника с его водителем раньше аккаунта
 * и отдаёт аккаунту идентификатор сотрудника обычной ссылкой. Данные: сотрудник 5 и отдел 7 уже есть. База — SQLite
 * в памяти.
 */
final class ReferenceInsertTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('pragma foreign_keys = on');
        $this->pdo->exec('create table hire_departments (id integer primary key, name text not null)');
        $this->pdo->exec('create table hire_badges (id integer primary key, code text not null)');
        $this->pdo->exec(
            'create table hire_employees (id integer primary key, name text not null,'
            . ' department_id integer references hire_departments (id), badge_id integer unique references hire_badges (id))',
        );
        $this->pdo->exec(
            'create table hire_drivers (id integer primary key, employee_id integer not null unique references hire_employees (id),'
            . ' license text not null)',
        );
        $this->pdo->exec('create table hire_accounts (id integer primary key, time_zone text not null)');
        $this->pdo->exec(
            'create table hire_account_employees (link_id integer primary key,'
            . ' account_id integer not null unique references hire_accounts (id),'
            . ' employee_id integer not null unique references hire_employees (id))',
        );
        $this->pdo->exec("insert into hire_departments (id, name) values (7, 'fleet')");
        $this->pdo->exec("insert into hire_employees (id, name) values (5, 'Anna')");
        SelfInsertingAccountResource::$employee_id = null;
        SelfInsertingAccountResource::$has_children = null;
    }

    public function testDescriptionIsValid(): void
    {
        $entities = [
            HireAccountsEntity::class,
            HireAccountEmployeesEntity::class,
            HireEmployeesEntity::class,
            HireDriversEntity::class,
            HireDepartmentsEntity::class,
            HireBadgesEntity::class,
        ];
        foreach ($entities as $entity) {
            $entity::validate();
        }
        $resources = [
            HireAccountResource::class,
            SelfInsertingAccountResource::class,
            HireEmployeeResource::class,
            HireDriverResource::class,
            HireDepartmentResource::class,
            HireBadgeResource::class,
        ];
        foreach ($resources as $resource) {
            $resource::validate();
        }
        // Для описания это связь по внешнему ключу: ключ — не первичный ключ аккаунта
        self::assertNotNull(HireAccountResource::getForeignRelationship('employee'));
    }

    public function testParserTurnsIncludedTargetIntoInsert(): void
    {
        $statement = self::getStatement(resource: HireAccountResource::class);

        // Сотрудник — операция вставки в связях, а не ссылка
        self::assertFalse($statement->references->has('employee'));
        self::assertTrue($statement->hasChildren('employee'));
        $employee = $statement->getRelationship(name: 'employee')?->children[0] ?? null;
        self::assertInstanceOf(InsertOperation::class, $employee);
        self::assertSame(HireEmployeeResource::class, $employee->resource);
        self::assertSame('Ivan', $employee->attributes->getString('name'));
        self::assertFalse($statement->getRelationship(name: 'employee')?->replace);
        // Его ребёнок по владению разобран как обычно
        self::assertTrue($employee->hasChildren('driver'));
    }

    public function testPlannerPutsTargetBeforeOwner(): void
    {
        $statement = self::getStatement(resource: HireAccountResource::class);
        $plan = new WritePlanner()->plan(
            resource: HireAccountResource::class,
            statements: [$statement],
            schema: DeclaredSchema::of(resource: HireAccountResource::class),
        );

        self::assertInstanceOf(InsertReferenceJoinNode::class, $plan->input);
        self::assertSame('employee', $plan->input->name);
        self::assertSame([HireAccountEmployeesEntity::EMPLOYEE_ID, HireEmployeesEntity::ID], $plan->input->relation);
        // Цель — место сотрудника под связью с водителем; ресурс места — аккаунт
        self::assertInstanceOf(WriteJoinNode::class, $plan->input->target);
        self::assertSame('driver', $plan->input->target->name);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input->owner);
        self::assertSame(HireAccountResource::class, $plan->input->owner->resource);
    }

    public function testAccountIsCreatedWithNewEmployeeAndItsDriver(): void
    {
        $keys = $this->execute(
            resource: HireAccountResource::class,
            statement: self::getStatement(resource: HireAccountResource::class),
        );

        self::assertSame([['id' => 6, 'name' => 'Ivan']], $this->getRows('select id, name from hire_employees where id <> 5'));
        self::assertSame([['employee_id' => 6, 'license' => 'AB123456']], $this->getRows('select employee_id, license from hire_drivers'));
        self::assertSame([['id' => 1, 'time_zone' => 'Europe/Riga']], $this->getRows('select id, time_zone from hire_accounts'));
        self::assertSame([['account_id' => 1, 'employee_id' => 6]], $this->getRows('select account_id, employee_id from hire_account_employees'));
        // Наверх идут ключи аккаунта, а не сотрудника
        self::assertSame(1, (int) $keys[0][HireAccountsEntity::ID]);
    }

    public function testExistingEmployeeIsStillAReference(): void
    {
        $statement = self::getStatement(
            resource: HireAccountResource::class,
            employee: ['type' => 'hire-employee', 'id' => '5'],
            included: [],
        );
        self::assertSame(5, $statement->references->getId('employee'));
        self::assertFalse($statement->hasChildren('employee'));

        $plan = new WritePlanner()->plan(
            resource: HireAccountResource::class,
            statements: [$statement],
            schema: DeclaredSchema::of(resource: HireAccountResource::class),
        );
        self::assertInstanceOf(WriteOperationNode::class, $plan->input);

        $this->execute(resource: HireAccountResource::class, statement: $statement);
        self::assertSame([['account_id' => 1, 'employee_id' => 5]], $this->getRows('select account_id, employee_id from hire_account_employees'));
        self::assertSame(1, (int) $this->pdo->query('select count(*) from hire_employees')->fetchColumn());
    }

    public function testSelfInsertingOwnerGetsNewTargetAsAReference(): void
    {
        $this->execute(
            resource: SelfInsertingAccountResource::class,
            statement: self::getStatement(resource: SelfInsertingAccountResource::class),
        );

        // Аккаунт получил идентификатор только что созданного сотрудника ссылкой и ребёнком его не видит
        self::assertSame(6, SelfInsertingAccountResource::$employee_id);
        self::assertFalse(SelfInsertingAccountResource::$has_children);
        self::assertSame([['account_id' => 1, 'employee_id' => 6]], $this->getRows('select account_id, employee_id from hire_account_employees'));
        self::assertSame([['employee_id' => 6]], $this->getRows('select employee_id from hire_drivers'));
    }

    public function testSelfInsertingOwnerHandlesExistingTargetTheSameWay(): void
    {
        $this->execute(
            resource: SelfInsertingAccountResource::class,
            statement: self::getStatement(
                resource: SelfInsertingAccountResource::class,
                employee: ['type' => 'hire-employee', 'id' => '5'],
                included: [],
            ),
        );

        self::assertSame(5, SelfInsertingAccountResource::$employee_id);
        self::assertFalse(SelfInsertingAccountResource::$has_children);
    }

    public function testOwnerRefusalComesAfterTheTargetAndIsRolledBackByTheCaller(): void
    {
        // Аккаунт без обязательного для базы time_zone: сотрудник и водитель к этому моменту уже вставлены
        $statement = self::getStatement(resource: HireAccountResource::class, attributes: []);
        $this->pdo->beginTransaction();
        try {
            $this->execute(resource: HireAccountResource::class, statement: $statement);
            self::fail('The account must be refused by the database');
        } catch (WriteConstraintException) {
            self::assertSame(2, (int) $this->pdo->query('select count(*) from hire_employees')->fetchColumn());
            self::assertSame(1, (int) $this->pdo->query('select count(*) from hire_drivers')->fetchColumn());
        } finally {
            $this->pdo->rollBack();
        }
        self::assertSame(1, (int) $this->pdo->query('select count(*) from hire_employees')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('select count(*) from hire_drivers')->fetchColumn());
    }

    public function testLocalIdentifierMustBeInIncluded(): void
    {
        $this->expectExceptionObject(new InvalidDocumentException(
            detail: 'hire-employee:lid:e1 is not in included',
            pointer: '/data/relationships/employee/data',
            status: '400',
        ));
        self::getStatement(resource: HireAccountResource::class, included: []);
    }

    public function testTargetThatCanNotBeCreatedIsForbidden(): void
    {
        try {
            new InsertDocumentParser()->parse(
                document: [
                    'data' => [
                        'type' => 'hire-employee',
                        'attributes' => ['name' => 'Ivan'],
                        'relationships' => ['badge' => ['data' => ['type' => 'hire-badge', 'lid' => 'b1']]],
                    ],
                    'included' => [
                        ['type' => 'hire-badge', 'lid' => 'b1', 'attributes' => ['code' => 'X']],
                    ],
                ],
                schema: DeclaredSchema::of(resource: HireEmployeeResource::class),
            );
            self::fail('A read-only target must not be created');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('403', $exception->status);
            self::assertSame('/included/0', $exception->pointer);
        }
    }

    public function testManyToOneTargetIsNotCreatedThroughItsReferrer(): void
    {
        try {
            new InsertDocumentParser()->parse(
                document: [
                    'data' => [
                        'type' => 'hire-employee',
                        'attributes' => ['name' => 'Ivan'],
                        'relationships' => ['department' => ['data' => ['type' => 'hire-department', 'lid' => 'd1']]],
                    ],
                    'included' => [
                        ['type' => 'hire-department', 'lid' => 'd1', 'attributes' => ['name' => 'new']],
                    ],
                ],
                schema: DeclaredSchema::of(resource: HireEmployeeResource::class),
            );
            self::fail('A many-to-one target must not be created through one of its referrers');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('department refers to an existing resource: {type, id} or null', $exception->getMessage());
            self::assertSame('/data/relationships/department/data', $exception->pointer);
        }
    }

    public function testNewTargetIsNotAcceptedInAnUpdate(): void
    {
        $this->pdo->exec("insert into hire_accounts (id, time_zone) values (101, 'UTC')");
        try {
            new UpdateDocumentParser()->parse(
                document: [
                    'data' => [
                        'type' => 'hire-account',
                        'id' => '101',
                        'relationships' => ['employee' => ['data' => ['type' => 'hire-employee', 'lid' => 'e1']]],
                    ],
                    'included' => [
                        ['type' => 'hire-employee', 'lid' => 'e1', 'attributes' => ['name' => 'Ivan']],
                    ],
                ],
                schema: DeclaredSchema::ofAddress(resource: HireAccountResource::class, id: '101'),
            );
            self::fail('lid at a reference of an existing resource must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('employee refers to an existing resource: {type, id} or null', $exception->getMessage());
        }
    }

    public function testWriterPassesAnOperationWithoutNewTargetToTheOwner(): void
    {
        // Два корня одного POST: у первого сотрудник новый, у второго — существующий. Место одно, узел связи один
        $new = self::getStatement(resource: HireAccountResource::class);
        $existing = self::getStatement(
            resource: HireAccountResource::class,
            employee: ['type' => 'hire-employee', 'id' => '5'],
            included: [],
        );
        $plan = new WritePlanner()->plan(
            resource: HireAccountResource::class,
            statements: [$new, $existing],
            schema: DeclaredSchema::of(resource: HireAccountResource::class),
        );
        $writer = $this->getBuilder()->getRoot(plan: $plan, statements: [$new, $existing]);
        self::assertSame(InsertReferenceJoinWriter::class, $writer->explain()['root']['node']);
        $writer->execute();

        self::assertSame(
            [['account_id' => 1, 'employee_id' => 6], ['account_id' => 2, 'employee_id' => 5]],
            $this->getRows('select account_id, employee_id from hire_account_employees order by account_id'),
        );
    }

    /**
     * `POST` аккаунта: по умолчанию с новым сотрудником `e1` и его водителем `d1`.
     *
     * @param class-string<AbstractResource>    $resource
     * @param array<string, mixed>              $attributes
     * @param array<string, string>             $employee   идентификатор в связи `employee`
     * @param list<array<string, mixed>>|null   $included   null — сотрудник и водитель
     */
    private static function getStatement(
        string $resource,
        array $attributes = ['time_zone' => 'Europe/Riga'],
        array $employee = ['type' => 'hire-employee', 'lid' => 'e1'],
        ?array $included = null,
    ): InsertOperation {
        $statements = new InsertDocumentParser()->parse(
            document: [
                'data' => [
                    'type' => $resource::getType(),
                    'attributes' => $attributes,
                    'relationships' => ['employee' => ['data' => $employee]],
                ],
                'included' => $included ?? [
                    [
                        'type' => 'hire-employee',
                        'lid' => 'e1',
                        'attributes' => ['name' => 'Ivan'],
                        'relationships' => ['driver' => ['data' => ['type' => 'hire-driver', 'lid' => 'd1']]],
                    ],
                    ['type' => 'hire-driver', 'lid' => 'd1', 'attributes' => ['license' => 'AB123456']],
                ],
            ],
            schema: DeclaredSchema::of(resource: $resource),
        );

        return $statements[0];
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @return list<array<string, mixed>> ключи корней
     */
    private function execute(string $resource, InsertOperation $statement): array
    {
        $plan = new WritePlanner()->plan(
            resource: $resource,
            statements: [$statement],
            schema: DeclaredSchema::of(resource: $resource),
        );

        return $this->getBuilder()->getRoot(plan: $plan, statements: [$statement])->execute();
    }

    private function getBuilder(): WriterBuilder
    {
        return new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: new ArrayContainer(
                services: [
                    new HireAccountResource(pdo: $this->pdo),
                    new SelfInsertingAccountResource(
                        pdo: $this->pdo,
                    ),
                    new HireEmployeeResource(pdo: $this->pdo),
                    new HireDriverResource(pdo: $this->pdo),
                    new HireDepartmentResource(pdo: $this->pdo),
                    new HireBadgeResource(),
                ],
            ),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRows(string $query): array
    {
        return $this->pdo->query($query)->fetchAll();
    }
}
