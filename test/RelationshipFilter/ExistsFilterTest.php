<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\RelationshipFilter;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanPrinter;
use Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture\DriverResource;
use Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture\DriversEntity;
use Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture\EmployeeResource;
use Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture\EmployeesEntity;
use Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture\LicenseResource;
use Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture\StaffAccountResource;
use Ggs\JsonApiEngine\Test\RelationshipFilter\Fixture\TripResource;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Фильтр по наличию связи 1-1: `filter[driver][exists]=true` — в список попадают только ресурсы, у которых связь
 * есть. В дереве запроса это запись вида `exists` у владельца связи, в плане — `EntitySharedInnerJoinNode`, в SQL —
 * `JOIN` вместо `LEFT JOIN`. Данные: сотрудники 1–4; водители — 1 (категория B, с правами), 2 (категория C, без
 * прав); аккаунты — у 1 и 3; рейсы — у 1, 2 и 3. База — SQLite в памяти.
 */
final class ExistsFilterTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table employees (id integer primary key, name text not null)');
        $this->pdo->exec('create table drivers (id integer primary key, employee_id integer not null unique, category text not null)');
        $this->pdo->exec('create table licenses (id integer primary key, driver_id integer not null unique, number text not null)');
        $this->pdo->exec('create table staff_accounts (id integer primary key, employee_id integer not null unique, login text not null)');
        $this->pdo->exec('create table trips (id integer primary key, employee_id integer not null, route text not null)');
        $this->pdo->exec("insert into employees (id, name) values (1, 'anna'), (2, 'boris'), (3, 'clara'), (4, 'dmitry')");
        $this->pdo->exec("insert into drivers (id, employee_id, category) values (10, 1, 'B'), (20, 2, 'C')");
        $this->pdo->exec("insert into licenses (id, driver_id, number) values (100, 10, 'AA-1')");
        $this->pdo->exec("insert into staff_accounts (id, employee_id, login) values (7, 1, 'anna'), (8, 3, 'clara')");
        $this->pdo->exec("insert into trips (id, employee_id, route) values (1, 1, 'north'), (2, 2, 'south'), (3, 3, 'west')");
    }

    public function testDescriptionIsValid(): void
    {
        foreach ([EmployeeResource::class, DriverResource::class, LicenseResource::class, StaffAccountResource::class, TripResource::class] as $resource) {
            $resource::validate();
        }
        self::assertSame('id', EmployeesEntity::getPrimaryKeyColumnName());
        self::assertTrue(DriversEntity::isUnique(DriversEntity::EMPLOYEE_ID));
    }

    public function testTreeEntryCarriesItsType(): void
    {
        $tree = new QueryParser()->parse(resource: EmployeeResource::class, query_request: new QueryRequest(
            include: 'driver',
            filter: ['driver' => ['exists' => 'true'], 'driver.category' => 'B'],
        ));

        // Наличие связи — запись у владельца связи; сравнение — у ресурса, чей это атрибут
        self::assertSame([['type' => 'exists', 'relationship' => 'driver', 'value' => true]], $tree['filters']);
        self::assertSame(
            [['type' => 'comparison', 'attribute' => 'category', 'operator' => 'eq', 'value' => 'B']],
            $tree['includes']['driver']['resource']['filters'],
        );
    }

    public function testRequiredRelationshipIsInnerJoin(): void
    {
        $query_request = new QueryRequest(
            include: 'driver',
            filter: ['driver' => ['exists' => 'true']],
        );
        $plan = self::getPlan(query_request: $query_request);

        self::assertStringContainsString('EntitySharedInnerJoinNode driver', SelectPlanPrinter::getTree(node: $plan));
        $sql = self::getSql(plan: $plan);
        self::assertStringContainsString('from employees as t0 inner join drivers as t1 on t0.id = t1.employee_id', $sql);
        self::assertStringNotContainsString('left join', $sql);

        $document = $this->getDocument(query_request: $query_request);
        self::assertSame(['1', '2'], array_column($document['data'], 'id'));
        self::assertSame(['10', '20'], array_column($document['included'], 'id'));
    }

    public function testWithoutFilterRelationshipStaysLeftJoin(): void
    {
        $query_request = new QueryRequest(
            include: 'driver',
        );

        self::assertStringContainsString('left join drivers as t1', self::getSql(plan: self::getPlan(query_request: $query_request)));
        self::assertSame(['1', '2', '3', '4'], array_column($this->getDocument(query_request: $query_request)['data'], 'id'));
    }

    /**
     * Обязательна только названная связь: вторая остаётся LEFT JOIN. Обе названы — «водители с аккаунтом»
     */
    public function testEachRelationshipIsRequiredByItsOwnFilter(): void
    {
        $query_request = new QueryRequest(
            include: 'driver,account',
            filter: ['driver' => ['exists' => 'true']],
        );
        $sql = self::getSql(plan: self::getPlan(query_request: $query_request));
        self::assertStringContainsString('inner join drivers as t1', $sql);
        self::assertStringContainsString('left join staff_accounts as t2', $sql);
        $document = $this->getDocument(query_request: $query_request);
        self::assertSame(['1', '2'], array_column($document['data'], 'id'));
        self::assertNull($document['data'][1]['relationships']['account']['data']);

        $document = $this->getDocument(query_request: new QueryRequest(
            include: 'driver,account',
            filter: ['driver' => ['exists' => 'true'], 'account' => ['exists' => 'true']],
        ));
        self::assertSame(['1'], array_column($document['data'], 'id'));
    }

    /**
     * С фильтром наличия фильтр по атрибуту связи отбирает родителей; без него родители без связи остаются
     */
    public function testAttributeFilterOfRequiredRelationship(): void
    {
        $document = $this->getDocument(query_request: new QueryRequest(
            include: 'driver',
            filter: ['driver' => ['exists' => 'true'], 'driver.category' => 'C'],
        ));
        self::assertSame(['2'], array_column($document['data'], 'id'));

        $document = $this->getDocument(query_request: new QueryRequest(
            include: 'driver',
            filter: ['driver.category' => 'C'],
        ));
        self::assertSame(['2', '3', '4'], array_column($document['data'], 'id'));
    }

    /**
     * `filter[driver.license][exists]=true` — «сотрудники, у чьего водителя есть права»: JOIN становится весь путь,
     * сотрудники без водителя в список не попадают
     */
    public function testNestedPathRequiresTheWholePath(): void
    {
        $query_request = new QueryRequest(
            include: 'driver.license',
            filter: ['driver.license' => ['exists' => 'true']],
        );
        $plan = self::getPlan(query_request: $query_request);
        $tree = SelectPlanPrinter::getTree(node: $plan);
        self::assertStringContainsString('EntitySharedInnerJoinNode driver', $tree);
        self::assertStringContainsString('EntitySharedInnerJoinNode license', $tree);
        self::assertStringNotContainsString('left join', self::getSql(plan: $plan));

        $document = $this->getDocument(query_request: $query_request);
        self::assertSame(['1'], array_column($document['data'], 'id'));

        // Обязателен только водитель: права остаются LEFT JOIN, водитель без прав на месте
        $document = $this->getDocument(query_request: new QueryRequest(
            include: 'driver.license',
            filter: ['driver' => ['exists' => 'true']],
        ));
        self::assertSame(['1', '2'], array_column($document['data'], 'id'));
    }

    /**
     * Соединение — часть FROM строки, поэтому повторяется в CTE запроса детей: рейсы читаются только для водителей
     */
    public function testChildrenAreReadOnlyForSelectedParents(): void
    {
        $query_request = new QueryRequest(
            include: 'driver,trips',
            filter: ['driver' => ['exists' => 'true']],
        );
        self::assertStringContainsString(
            'with p1 as ( select t0.id as id from employees as t0 inner join drivers as t1 on t0.id = t1.employee_id )',
            (string) preg_replace('/\s+/', ' ', SelectPlanPrinter::getQueries(node: self::getPlan(query_request: $query_request))),
        );

        $document = $this->getDocument(query_request: $query_request);
        $trips = array_values(array_filter($document['included'], static fn(array $resource): bool => $resource['type'] === 'trip'));
        self::assertSame(['1', '2'], array_column($trips, 'id'));
    }

    /**
     * @return iterable<string, array{QueryRequest, string}>
     */
    public static function getRejectedRequests(): iterable
    {
        yield 'relationship is not included' => [
            new QueryRequest(filter: ['driver' => ['exists' => 'true']]),
            'Relationship driver is not included',
        ];
        yield 'negation' => [
            new QueryRequest(include: 'driver', filter: ['driver' => ['exists' => 'false']]),
            'expects true',
        ];
        yield 'short form is a comparison' => [
            new QueryRequest(include: 'driver', filter: ['driver' => 'true']),
            'Operator eq is not allowed for relationship driver',
        ];
        yield 'another operator' => [
            new QueryRequest(include: 'driver', filter: ['driver' => ['null' => 'false']]),
            'Operator null is not allowed for relationship driver',
        ];
        yield 'one-to-many relationship' => [
            new QueryRequest(include: 'trips', filter: ['trips' => ['exists' => 'true']]),
            'Relationship trips is not one-to-one',
        ];
        yield 'unknown name' => [
            new QueryRequest(include: 'driver', filter: ['vehicle' => ['exists' => 'true']]),
            'Unknown filter vehicle',
        ];
    }

    #[DataProvider('getRejectedRequests')]
    public function testUnsupportedRequestIsRejected(QueryRequest $query_request, string $message): void
    {
        $this->expectException(InvalidQueryException::class);
        $this->expectExceptionMessage($message);
        new QueryParser()->parse(resource: EmployeeResource::class, query_request: $query_request);
    }

    /**
     * Написанное руками дерево: запись фильтра без `type` и фильтр наличия неподключённой связи — ошибки плана
     */
    public function testPlannerRejectsMalformedFilterEntry(): void
    {
        $tree = new QueryParser()->parse(resource: EmployeeResource::class, query_request: new QueryRequest());

        try {
            new SelectPlanner()->plan(tree: [...$tree, 'filters' => [['attribute' => 'name', 'operator' => 'eq', 'value' => 'anna']]]);
            self::fail('a filter entry without type must be rejected');
        } catch (LogicException $exception) {
            self::assertStringContainsString('is missing keys: type', $exception->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs an included one-to-one relationship');
        new SelectPlanner()->plan(tree: [...$tree, 'filters' => [['type' => 'exists', 'relationship' => 'driver', 'value' => true]]]);
    }

    private static function getPlan(QueryRequest $query_request): mixed
    {
        return new SelectPlanner()->plan(tree: new QueryParser()->parse(resource: EmployeeResource::class, query_request: $query_request))['sql'];
    }

    private static function getSql(mixed $plan): string
    {
        return (string) preg_replace('/\s+/', ' ', SelectPlanPrinter::getQueries(node: $plan));
    }

    /**
     * @return array{data: list<array<string, mixed>>, included: list<array<string, mixed>>}
     */
    private function getDocument(QueryRequest $query_request): array
    {
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: new ArrayContainer(
                services: [
                    new EmployeeResource(),
                    new DriverResource(),
                    new LicenseResource(),
                    new StaffAccountResource(),
                    new TripResource(),
                ],
            ),
        );

        return json_decode((string) json_encode($builder->execute(plan: self::getPlan(query_request: $query_request))), true);
    }
}
