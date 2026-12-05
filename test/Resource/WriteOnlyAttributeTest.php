<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Select\SerializeReader;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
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
use Ggs\JsonApiEngine\Test\Resource\Fixture\DeviceResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\DevicesEntity;
use Ggs\JsonApiEngine\Test\Resource\Fixture\NeitherReadNorWriteResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\WriteOnlyFilteredResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\WriteOnlyOptionalResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\WriteOnlyPrimaryResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\WriteOnlySortedResource;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use sad_spirit\pg_builder\SqlBuilderWalker;

require_once __DIR__ . '/Fixture/WriteOnlyInvalidResources.php';

/**
 * Атрибут «только запись» (`mode: self::WRITE` без `READ`): клиент присылает его при создании и изменении, но не
 * получает — его нет в ответе и в SQL чтения, его нельзя назвать в `fields`, по нему нельзя фильтровать и
 * сортировать. База — SQLite в памяти.
 */
final class WriteOnlyAttributeTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table devices (id integer primary key, name text not null, username text, password text)');
        $this->pdo->exec("insert into devices (id, name, username, password) values (17, 'FM-17', 'fm17', 'secret')");
    }

    public function testDescription(): void
    {
        DevicesEntity::validate();
        DeviceResource::validate();

        self::assertFalse(DeviceResource::getAttribute('password')?->isReadable());
        self::assertTrue(DeviceResource::getAttribute('username')?->isReadable());
        self::assertSame(['name', 'username'], DeviceResource::getPublicAttributes());
        self::assertSame(['name', 'username'], DeviceResource::getDefaultAttributes());
    }

    public function testAttributeIsNotReadAndNotSelected(): void
    {
        $plan = new SelectPlanner()->plan(tree: new QueryParser()->parse(resource: DeviceResource::class, query_request: new QueryRequest()))['sql'];
        self::assertInstanceOf(EntityScanNode::class, $plan);
        // Колонки нет и в запросе: значение не покидает базу
        self::assertStringNotContainsString('password', $plan->select->dispatch(new SqlBuilderWalker()));

        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: self::getContainer(),
        );
        $document = json_decode((string) json_encode($builder->execute(plan: $plan)), true);
        self::assertSame(['name' => 'FM-17', 'username' => 'fm17'], $document['data'][0]['attributes']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function getForbiddenQueries(): iterable
    {
        yield 'fields' => [
            new QueryRequest(
                fields: ['device' => 'name,password'],
            ),
        ];
        yield 'filter' => [
            new QueryRequest(
                filter: ['password' => 'secret'],
            ),
        ];
        yield 'sort' => [
            new QueryRequest(
                sort: 'password',
            ),
        ];
    }

    #[DataProvider('getForbiddenQueries')]
    public function testClientCanNotAskForAttribute(QueryRequest $query_request): void
    {
        $this->expectException(InvalidQueryException::class);
        new QueryParser()->parse(resource: DeviceResource::class, query_request: $query_request);
    }

    public function testAttributeIsWritten(): void
    {
        $this->expectErrorLog();
        $update = new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: DeviceResource::class, id: '17')]),
            document: ['data' => ['type' => 'device', 'id' => '17', 'attributes' => ['username' => 'fm17-new', 'password' => 'changed']]],
        );
        // Ресурсу со своим кодом записи значение доступно как любое другое
        self::assertSame('changed', $update->attributes->getString('password'));
        $this->execute(statements: [$update]);
        self::assertSame(
            ['username' => 'fm17-new', 'password' => 'changed'],
            $this->pdo->query('select username, password from devices where id = 17')->fetch(),
        );

        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: DeviceResource::class)]),
            document: ['data' => ['type' => 'device', 'attributes' => ['name' => 'FM-18', 'password' => 'first']]],
        );
        $this->execute(statements: $statements);
        self::assertSame('first', $this->pdo->query("select password from devices where name = 'FM-18'")->fetchColumn());
    }

    public function testRequiredWorksForWriteOnlyAttribute(): void
    {
        $this->expectException(InvalidDocumentException::class);
        new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: DeviceResource::class)]),
            document: ['data' => ['type' => 'device', 'attributes' => ['name' => 'FM-18']]],
        );
    }

    /**
     * Дерево, собранное руками в обход парсера, атрибут тоже не прочитает
     */
    public function testHandBuiltTreeCanNotSelectAttribute(): void
    {
        $tree = new QueryParser()->parse(resource: DeviceResource::class, query_request: new QueryRequest());
        $tree['fields'][] = 'password';
        $plan = new SelectPlanner()->plan(tree: $tree)['sql'];
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: self::getContainer(),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('attribute password is write-only and can not be selected');
        $builder->execute(plan: $plan);
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function getInvalidDescriptions(): iterable
    {
        yield 'filter' => [WriteOnlyFilteredResource::class, 'a write-only attribute can not be filtered or sorted'];
        yield 'sort' => [WriteOnlySortedResource::class, 'a write-only attribute can not be filtered or sorted'];
        yield 'optional' => [WriteOnlyOptionalResource::class, 'a write-only attribute can not be OPTIONAL'];
        yield 'primary' => [WriteOnlyPrimaryResource::class, 'PRIMARY attribute must have READ'];
        yield 'neither' => [NeitherReadNorWriteResource::class, 'mode must have READ or WRITE'];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('getInvalidDescriptions')]
    public function testInvalidDescriptionIsRejected(string $class, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $class::validate();
    }

    public function testDeclaredFilterOfWriteOnlyAttributeIsIgnored(): void
    {
        // Ошибку описания ловит validate(), но и без неё значение не подобрать запросами
        self::assertSame([], WriteOnlyFilteredResource::getFilterOperators('password'));
        self::assertFalse(WriteOnlySortedResource::isSortable('password'));
    }

    /**
     * @param list<WriteOperation> $statements
     */
    private function execute(array $statements): void
    {
        $builder = new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: self::getContainer(),
        );
        $builder->getRoot(plan: new WritePlanner()->plan(resource: DeviceResource::class, statements: $statements), statements: $statements)->execute();
    }

    private static function getContainer(): ArrayContainer
    {
        return new ArrayContainer(
            services: [new DeviceResource()],
        );
    }
}
