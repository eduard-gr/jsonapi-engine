<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Select\EntityScanNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\AccountLogResource;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\AccountResource;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\ActiveAccountsEntity;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\ActiveCredentialsEntity;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\AllAccountsEntity;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\CredentialResource;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\ListedAccountResource;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\ListedAccountsEntity;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\RevokedAccountResource;
use Ggs\JsonApiEngine\Test\EntityCondition\Fixture\RevokedAccountsEntity;
use PDO;
use PHPUnit\Framework\TestCase;
use sad_spirit\pg_builder\SqlBuilderWalker;

/**
 * Условие «колонка пуста» двумя способами. Условие сущности (`getCondition()`: `deleted_at IS NULL` /
 * `IS NOT NULL`, и составное через `OR`): сущность — действующие (или удалённые) строки таблицы, удалённую строку нельзя ни прочитать, ни
 * изменить, ни удалить, колонку условия при вставке заполняет база. Оператор фильтра `null` (`Operator::IsNull`): выбирает
 * клиент. Таблица `accounts`: 1 и 2 действуют, 3 удалён; у аккаунта 1 двое учётных данных, действуют одни, у
 * аккаунта 2 — только удалённые. База — SQLite в памяти.
 */
final class NullConditionTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table accounts (id integer primary key, login text not null, deleted_at text)');
        $this->pdo->exec(
            'create table credentials (id integer primary key, account_id integer not null, name text not null, deleted_at text)',
        );
        $this->pdo->exec(
            "insert into accounts (id, login, deleted_at) values (1, 'anna', null), (2, 'boris', null),"
            . " (3, 'clara', '2026-12-01 10:00:00')",
        );
        $this->pdo->exec(
            "insert into credentials (id, account_id, name, deleted_at) values (10, 1, 'old', '2026-11-01 10:00:00'),"
            . " (11, 1, 'current', null), (12, 2, 'revoked', '2026-11-02 10:00:00')",
        );
    }

    public function testDescription(): void
    {
        $walker = new SqlBuilderWalker();
        self::assertSame('deleted_at is null', ActiveAccountsEntity::getCondition()->dispatch($walker));
        self::assertSame('deleted_at is not null', RevokedAccountsEntity::getCondition()->dispatch($walker));
        self::assertNull(AllAccountsEntity::getCondition());

        foreach ([ActiveAccountsEntity::class, RevokedAccountsEntity::class, AllAccountsEntity::class, ActiveCredentialsEntity::class, ListedAccountsEntity::class] as $entity) {
            $entity::validate();
        }
        foreach ([AccountResource::class, RevokedAccountResource::class, AccountLogResource::class, CredentialResource::class, ListedAccountResource::class] as $resource) {
            $resource::validate();
        }
    }

    public function testListHidesDeletedRows(): void
    {
        $plan = self::getPlan(resource: AccountResource::class, query_request: new QueryRequest());
        self::assertInstanceOf(EntityScanNode::class, $plan);
        self::assertStringContainsString(
            'from ( select * from accounts where deleted_at is null ) as t0',
            self::getSql(plan: $plan),
        );

        $document = $this->getDocument(resource: AccountResource::class, query_request: new QueryRequest());
        self::assertSame(['1', '2'], array_column($document['data'], 'id'));
    }

    public function testNotNullConditionShowsOnlyDeletedRows(): void
    {
        $plan = self::getPlan(resource: RevokedAccountResource::class, query_request: new QueryRequest());
        self::assertInstanceOf(EntityScanNode::class, $plan);
        self::assertStringContainsString('where deleted_at is not null', self::getSql(plan: $plan));

        $document = $this->getDocument(resource: RevokedAccountResource::class, query_request: new QueryRequest());
        self::assertSame(['3'], array_column($document['data'], 'id'));
    }

    /**
     * «Действующая строка» связью 1-1: условие стоит в JOIN, поэтому удалённые учётные данные не размножают аккаунт,
     * а аккаунт, у которого действующих нет, остаётся с пустой связью
     */
    public function testConditionWorksInsideJoin(): void
    {
        $document = $this->getDocument(resource: AccountResource::class, query_request: new QueryRequest(
            include: 'credential',
        ));

        self::assertSame(['1', '2'], array_column($document['data'], 'id'));
        $relationships = array_column($document['data'], 'relationships', 'id');
        self::assertSame(['id' => '11', 'type' => 'credential'], $relationships['1']['credential']['data']);
        self::assertNull($relationships['2']['credential']['data']);
        self::assertSame(['11'], array_column($document['included'], 'id'));
    }

    public function testDeletedRowCanNotBeUpdatedOrDeleted(): void
    {
        $this->expectErrorLog();
        $update = new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountResource::class, id: '3')]),
            document: ['data' => ['type' => 'account', 'id' => '3', 'attributes' => ['login' => 'changed']]],
        );
        try {
            $this->execute(resource: AccountResource::class, statements: [$update]);
            self::fail('a deleted row must not be found');
        } catch (WriteNotFoundException) {
        }
        try {
            $this->execute(
                resource: AccountResource::class,
                statements: [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountResource::class, id: '3')]))],
            );
            self::fail('a deleted row must not be found');
        } catch (WriteNotFoundException) {
        }
        self::assertSame(
            [['login' => 'clara', 'deleted_at' => '2026-12-01 10:00:00']],
            $this->getRows('select login, deleted_at from accounts where id = 3'),
        );

        // Действующая строка пишется как обычно
        $this->execute(resource: AccountResource::class, statements: [new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AccountResource::class, id: '1')]),
            document: ['data' => ['type' => 'account', 'id' => '1', 'attributes' => ['login' => 'anna-2']]],
        )]);
        self::assertSame([['login' => 'anna-2']], $this->getRows('select login from accounts where id = 1'));
    }

    public function testInsertLeavesConditionColumnToDatabase(): void
    {
        $this->expectErrorLog();
        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: AccountResource::class)]),
            document: ['data' => ['type' => 'account', 'attributes' => ['login' => 'dmitry']]],
        );
        $this->execute(resource: AccountResource::class, statements: $statements);

        // Колонка получила значение по умолчанию базы (NULL): новая строка действует и видна сущности
        self::assertSame(
            [['login' => 'dmitry', 'deleted_at' => null]],
            $this->getRows("select login, deleted_at from accounts where login = 'dmitry'"),
        );
        self::assertCount(3, $this->getDocument(resource: AccountResource::class, query_request: new QueryRequest())['data']);
    }

    /**
     * Составное условие `deleted_at IS NOT NULL OR login = 'boris'`: в чтении — как есть, в запросе записи — в
     * скобках рядом с условием по ключу. Без скобок `id = 1 AND … OR login = 'boris'` удалил бы аккаунт boris
     */
    public function testOrConditionStaysGroupedInWrite(): void
    {
        $plan = self::getPlan(resource: ListedAccountResource::class, query_request: new QueryRequest());
        self::assertInstanceOf(EntityScanNode::class, $plan);
        self::assertStringContainsString(
            "from ( select * from accounts where ( deleted_at is not null or login = 'boris' ) ) as t0",
            self::getSql(plan: $plan),
        );
        self::assertSame(
            ['2', '3'],
            array_column($this->getDocument(resource: ListedAccountResource::class, query_request: new QueryRequest())['data'], 'id'),
        );

        // Аккаунт 1 условию не отвечает: для сущности его нет
        $this->expectErrorLog();
        try {
            $this->execute(
                resource: ListedAccountResource::class,
                statements: [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: ListedAccountResource::class, id: '1')]))],
            );
            self::fail('a row outside the entity must not be found');
        } catch (WriteNotFoundException) {
        }
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $this->getRows('select id from accounts order by id'));

        $this->execute(
            resource: ListedAccountResource::class,
            statements: [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: ListedAccountResource::class, id: '2')]))],
        );
        self::assertSame([['id' => 1], ['id' => 3]], $this->getRows('select id from accounts order by id'));
    }

    public function testNullFilter(): void
    {
        $plan = self::getPlan(resource: AccountLogResource::class, query_request: new QueryRequest(
            filter: ['deleted_at' => ['null' => 'true']],
        ));
        self::assertInstanceOf(EntityScanNode::class, $plan);
        self::assertStringContainsString('where t0.deleted_at is null', self::getSql(plan: $plan));
        // Условие без параметра, при любом типе атрибута
        self::assertSame([], $plan->parameters);

        self::assertSame(['1', '2', '3'], $this->getIds(query_request: new QueryRequest()));
        self::assertSame(['1', '2'], $this->getIds(query_request: new QueryRequest(
            filter: ['deleted_at' => ['null' => 'true']],
        )));
        self::assertSame(['3'], $this->getIds(query_request: new QueryRequest(
            filter: ['deleted_at' => ['null' => 'false']],
        )));
    }

    public function testNullFilterExpectsBoolean(): void
    {
        // Значение оператора — да/нет, а не дата, хотя атрибут — datetime
        $this->expectException(InvalidQueryException::class);
        new QueryParser()->parse(
            resource: AccountLogResource::class,
            query_request: new QueryRequest(
                filter: ['deleted_at' => ['null' => '2026-12-01']],
            ),
        );
    }

    public function testNullFilterMustBeDeclared(): void
    {
        $this->expectException(InvalidQueryException::class);
        new QueryParser()->parse(
            resource: AccountLogResource::class,
            query_request: new QueryRequest(
                filter: ['login' => ['null' => 'true']],
            ),
        );
    }

    /**
     * @return list<string>
     */
    private function getIds(QueryRequest $query_request): array
    {
        return array_column($this->getDocument(resource: AccountLogResource::class, query_request: $query_request)['data'], 'id');
    }

    private static function getSql(EntityScanNode $plan): string
    {
        return (string) preg_replace('/\s+/', ' ', $plan->select->dispatch(new SqlBuilderWalker()));
    }

    /**
     * @param class-string<AbstractResource> $resource
     */
    private static function getPlan(string $resource, QueryRequest $query_request): mixed
    {
        return new SelectPlanner()->plan(tree: new QueryParser()->parse(resource: $resource, query_request: $query_request))['sql'];
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @return array{data: list<array<string, mixed>>, included: list<array<string, mixed>>}
     */
    private function getDocument(string $resource, QueryRequest $query_request): array
    {
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: self::getContainer(),
        );

        return json_decode((string) json_encode($builder->execute(plan: self::getPlan(resource: $resource, query_request: $query_request))), true);
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @param list<WriteOperation>           $statements
     */
    private function execute(string $resource, array $statements): void
    {
        $builder = new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: self::getContainer(),
        );
        $builder->getRoot(plan: new WritePlanner()->plan(resource: $resource, statements: $statements), statements: $statements)->execute();
    }

    private static function getContainer(): ArrayContainer
    {
        return new ArrayContainer(
            services: [
                new AccountResource(),
                new CredentialResource(),
                new RevokedAccountResource(),
                new AccountLogResource(),
                new ListedAccountResource(),
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRows(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
}
