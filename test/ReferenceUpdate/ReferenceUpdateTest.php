<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Update\UpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\PortalAccountResource;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\PortalAccountsEntity;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\PortalCredentialsEntity;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\PortalDepartmentResource;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\PortalDepartmentsEntity;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\PortalEmployeeResource;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\PortalEmployeesEntity;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\SelfUpdatingAccountResource;
use Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture\SelfUpdatingEmployeeResource;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Изменение цели связи-ссылки 1:1 через её владельца: `PATCH /accounts/{id}` с сотрудником в `included`, связь
 * `account.employee` = `[portal_credentials.employee_id, portal_employees.id]` (ключ связи — в таблице-посреднике,
 * не в первичном ключе аккаунта). Парсер кладёт сотрудника в `relationships` как изменение; планировщик ставит
 * `EntityThrowIfNotRelatedNode` (проверка связи одним `SELECT` до изменений) над `UpdateReferenceJoinNode` (аккаунт,
 * затем сотрудник, без привязки). Данные: аккаунт 101 → сотрудник 1, аккаунт 102 → сотрудник 2, сотрудник 3 свободен.
 * База — SQLite в памяти.
 */
final class ReferenceUpdateTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table portal_accounts (id integer primary key, week_start integer not null)');
        $this->pdo->exec('create table portal_departments (id integer primary key, name text not null)');
        $this->pdo->exec('create table portal_employees (id integer primary key, first_name text not null, department_id integer not null)');
        $this->pdo->exec(
            'create table portal_credentials (credential_id integer primary key, account_id integer not null unique,'
            . ' employee_id integer not null unique)',
        );
        $this->pdo->exec('insert into portal_accounts (id, week_start) values (101, 1), (102, 1)');
        $this->pdo->exec("insert into portal_departments (id, name) values (7, 'fleet')");
        $this->pdo->exec("insert into portal_employees (id, first_name, department_id) values (1, 'Anna', 7), (2, 'Boris', 7), (3, 'Clara', 7)");
        $this->pdo->exec('insert into portal_credentials (credential_id, account_id, employee_id) values (1, 101, 1), (2, 102, 2)');
    }

    public function testDescriptionIsValid(): void
    {
        foreach ([PortalAccountsEntity::class, PortalCredentialsEntity::class, PortalEmployeesEntity::class, PortalDepartmentsEntity::class] as $entity) {
            $entity::validate();
        }
        foreach ([PortalAccountResource::class, PortalEmployeeResource::class, PortalDepartmentResource::class, SelfUpdatingAccountResource::class, SelfUpdatingEmployeeResource::class] as $resource) {
            $resource::validate();
        }
        // Для описания это связь по внешнему ключу: ключ — не первичный ключ аккаунта
        self::assertNotNull(PortalAccountResource::getForeignRelationship('employee'));
    }

    public function testParserTurnsIncludedTargetIntoUpdate(): void
    {
        $statement = self::getStatement(resource: PortalAccountResource::class, employee: 'portal-employee', employee_id: '1');

        // Сама ссылка не записывается: в references её нет; сотрудник — изменение в связи
        self::assertSame([], $statement->references->toArray());
        $child = $statement->relationships['employee']->children[0];
        self::assertInstanceOf(UpdateOperation::class, $child);
        self::assertFalse($statement->relationships['employee']->replace);
        self::assertSame(PortalEmployeeResource::class, $child->resource);
        self::assertSame(1, $child->identity->id);
        self::assertSame(['first_name' => 'Patched'], $child->attributes->toArray());
    }

    public function testPlannerPutsCheckAboveTwoUpdates(): void
    {
        $statement = self::getStatement(resource: PortalAccountResource::class, employee: 'portal-employee', employee_id: '1');
        $check = new WritePlanner()->plan(resource: PortalAccountResource::class, statements: [$statement])->input;

        self::assertInstanceOf(EntityThrowIfNotRelatedNode::class, $check);
        self::assertSame(PortalAccountResource::class, $check->resource);
        self::assertSame(PortalEmployeeResource::class, $check->target);
        self::assertSame('employee', $check->name);
        self::assertSame([PortalCredentialsEntity::EMPLOYEE_ID, PortalEmployeesEntity::ID], $check->relation);

        $join = $check->input;
        self::assertInstanceOf(WriteOperationNode::class, $join->owner);
        self::assertSame(PortalAccountResource::class, $join->owner->resource);
        self::assertInstanceOf(WriteOperationNode::class, $join->target);
        self::assertSame(PortalEmployeeResource::class, $join->target->resource);
        // Привязки нет: изменение цели не стоит под сторожем ключа связи
        self::assertInstanceOf(UpdateResourceNode::class, $join->target->update);
    }

    public function testDocumentWithoutTheRelationshipHasNoCheck(): void
    {
        $statement = new UpdateDocumentParser()->parse(
            route: self::getRoute(resource: PortalAccountResource::class),
            document: ['data' => ['type' => 'portal-account', 'id' => '101', 'attributes' => ['week_start' => 3]]],
        );

        self::assertInstanceOf(
            WriteOperationNode::class,
            new WritePlanner()->plan(resource: PortalAccountResource::class, statements: [$statement])->input,
        );
    }

    public function testOwnEmployeeIsUpdatedWithItsAccount(): void
    {
        $this->expectErrorLog();
        $keys = $this->execute(
            resource: PortalAccountResource::class,
            statement: self::getStatement(resource: PortalAccountResource::class, employee: 'portal-employee', employee_id: '1'),
            services: [new PortalAccountResource(), new PortalEmployeeResource()],
        );

        self::assertSame(101, $keys[0][PortalAccountsEntity::ID]);
        self::assertSame(
            [
                ['id' => 101, 'week_start' => 3, 'employee_id' => 1, 'first_name' => 'Patched'],
                ['id' => 102, 'week_start' => 1, 'employee_id' => 2, 'first_name' => 'Boris'],
            ],
            $this->getRows(),
        );
    }

    /**
     * Чужой сотрудник: проверка отказывает до первого изменения — строки не тронуты и без отката транзакции
     */
    public function testForeignEmployeeIsRejectedBeforeAnyUpdate(): void
    {
        $before = $this->getRows();
        try {
            $this->execute(
                resource: PortalAccountResource::class,
                statement: self::getStatement(resource: PortalAccountResource::class, employee: 'portal-employee', employee_id: '2'),
                services: [new PortalAccountResource(), new PortalEmployeeResource()],
            );
            self::fail('an employee of another account must be rejected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame('portal-employee 2 is not related to portal-account 101', $exception->getMessage());
            self::assertSame('portal-employee', $exception->type);
            self::assertSame(2, $exception->id);
        }
        self::assertSame($before, $this->getRows());
    }

    /**
     * Ресурсы, которые изменяют себя сами: проверку делает библиотека, `update()` о связи не знает. Порядок вызовов —
     * аккаунт, затем сотрудник, оба без привязки; при чужом сотруднике не вызывается ни один
     */
    public function testSelfUpdatingResourcesAreCalledOnlyAfterTheCheck(): void
    {
        /** @var \ArrayObject<int, string> $calls */
        $calls = new \ArrayObject();
        $services = [
            new SelfUpdatingAccountResource(
                calls: $calls,
            ),
            new SelfUpdatingEmployeeResource(
                calls: $calls,
            ),
        ];
        $statement = self::getStatement(resource: SelfUpdatingAccountResource::class, employee: 'self-employee', employee_id: '1');
        $join = new WritePlanner()->plan(resource: SelfUpdatingAccountResource::class, statements: [$statement])->input;
        self::assertInstanceOf(EntityThrowIfNotRelatedNode::class, $join);
        self::assertInstanceOf(WriteOperationNode::class, $join->input->target);
        self::assertInstanceOf(ManualUpdateResourceNode::class, $join->input->target->update);

        $this->execute(resource: SelfUpdatingAccountResource::class, statement: $statement, services: $services);
        self::assertSame(['self-account:101:[]', 'self-employee:1:[]'], $calls->getArrayCopy());

        $calls->exchangeArray([]);
        try {
            $this->execute(
                resource: SelfUpdatingAccountResource::class,
                statement: self::getStatement(resource: SelfUpdatingAccountResource::class, employee: 'self-employee', employee_id: '2'),
                services: $services,
            );
            self::fail('an employee of another account must be rejected');
        } catch (WriteNotFoundException) {
            self::assertSame([], $calls->getArrayCopy());
        }
    }

    public function testMissingAccountIsRejectedByTheCheck(): void
    {
        $this->expectException(WriteNotFoundException::class);
        $this->expectExceptionMessage('portal-employee 1 is not related to portal-account 999');
        $this->execute(
            resource: PortalAccountResource::class,
            statement: self::getStatement(resource: PortalAccountResource::class, employee: 'portal-employee', employee_id: '1', id: '999'),
            services: [new PortalAccountResource(), new PortalEmployeeResource()],
        );
    }

    /**
     * Без ресурса в included связь остаётся ссылкой, как раньше: аккаунт переназначается на свободного сотрудника
     */
    public function testReferenceWithoutIncludedIsStillAReference(): void
    {
        $statement = new UpdateDocumentParser()->parse(
            route: self::getRoute(resource: PortalAccountResource::class),
            document: [
                'data' => [
                    'type' => 'portal-account',
                    'id' => '101',
                    'relationships' => ['employee' => ['data' => ['type' => 'portal-employee', 'id' => '3']]],
                ],
            ],
        );
        self::assertSame(3, $statement->references->getId('employee'));
        self::assertSame([], $statement->relationships);

        $this->expectErrorLog();
        $this->execute(
            resource: PortalAccountResource::class,
            statement: $statement,
            services: [new PortalAccountResource(), new PortalEmployeeResource()],
        );
        self::assertSame(3, $this->getRows()[0]['employee_id']);
    }

    /**
     * На цель «многие к одному» ссылаются многие: изменить её через одного из ссылающихся нельзя — ресурс из included
     * остаётся неиспользованным, как и раньше
     */
    public function testManyToOneTargetIsNotUpdatedThroughItsReferrer(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('resource portal-department:id:7 is not referenced from data');
        new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: PortalEmployeeResource::class, id: '1')]),
            document: [
                'data' => [
                    'type' => 'portal-employee',
                    'id' => '1',
                    'relationships' => ['department' => ['data' => ['type' => 'portal-department', 'id' => '7']]],
                ],
                'included' => [['type' => 'portal-department', 'id' => '7', 'attributes' => ['name' => 'renamed']]],
            ],
        );
    }

    /**
     * @param class-string<AbstractResource> $resource
     */
    private static function getRoute(string $resource, string $id = '101'): RoutePath
    {
        return RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: $resource, id: $id)]);
    }

    /**
     * `PATCH /accounts/{id}`: `week_start` аккаунта и имя сотрудника из `included`.
     *
     * @param class-string<AbstractResource> $resource
     */
    private static function getStatement(string $resource, string $employee, string $employee_id, string $id = '101'): UpdateOperation
    {
        return new UpdateDocumentParser()->parse(
            route: self::getRoute(resource: $resource, id: $id),
            document: [
                'data' => [
                    'type' => $resource::getType(),
                    'id' => $id,
                    'attributes' => ['week_start' => 3],
                    'relationships' => ['employee' => ['data' => ['type' => $employee, 'id' => $employee_id]]],
                ],
                'included' => [['type' => $employee, 'id' => $employee_id, 'attributes' => ['first_name' => 'Patched']]],
            ],
        );
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @param list<object>                   $services
     * @return list<array<string, mixed>>
     */
    private function execute(string $resource, UpdateOperation $statement, array $services): array
    {
        $builder = new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: new ArrayContainer(
                services: $services,
            ),
        );

        return $builder->getRoot(
            plan: new WritePlanner()->plan(resource: $resource, statements: [$statement]),
            statements: [$statement],
        )->execute();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRows(): array
    {
        return $this->pdo->query(
            'select a.id, a.week_start, c.employee_id, e.first_name from portal_accounts a'
            . ' join portal_credentials c on c.account_id = a.id join portal_employees e on e.id = c.employee_id order by a.id',
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}
