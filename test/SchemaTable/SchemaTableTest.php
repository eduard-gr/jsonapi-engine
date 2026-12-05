<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\SchemaTable;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\SchemaTable\Fixture\GadgetPartResource;
use Ggs\JsonApiEngine\Test\SchemaTable\Fixture\GadgetPartsEntity;
use Ggs\JsonApiEngine\Test\SchemaTable\Fixture\GadgetResource;
use Ggs\JsonApiEngine\Test\SchemaTable\Fixture\GadgetsEntity;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Имя таблицы сущности — список частей (`TABLE = ['main', 'gadgets']`): и чтение, и каждый запрос записи обращаются
 * к таблице по схеме. Часть имени с точкой была бы одним идентификатором (`"main.gadgets"`), такой таблицы нет —
 * запрос упал бы. База — SQLite в памяти, её схема называется `main`.
 */
final class SchemaTableTest extends TestCase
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
        $this->pdo->exec('create table gadgets (id integer primary key, title text not null)');
        $this->pdo->exec(
            'create table gadget_parts (id integer primary key, name text not null,'
            . ' gadget_id integer not null references gadgets (id) on delete cascade)',
        );
        $this->pdo->exec("insert into gadgets (id, title) values (1, 'radio'), (2, 'lamp')");
        $this->pdo->exec("insert into gadget_parts (id, gadget_id, name) values (1, 1, 'dial'), (2, 1, 'antenna'), (3, 2, 'bulb')");
    }

    public function testDescriptionIsValid(): void
    {
        GadgetsEntity::validate();
        GadgetPartsEntity::validate();
        GadgetResource::validate();
        GadgetPartResource::validate();

        self::assertSame(['main', 'gadgets'], GadgetsEntity::TABLE);
        self::assertSame('main.gadgets', GadgetsEntity::getTableName());
    }

    public function testReadAddressesTableBySchema(): void
    {
        $document = $this->getDocument(query_request: new QueryRequest(
            include: 'parts',
        ));

        self::assertSame(['radio', 'lamp'], array_column(array_column($document['data'], 'attributes'), 'title'));
        self::assertSame(['dial', 'antenna', 'bulb'], array_column(array_column($document['included'], 'attributes'), 'name'));
    }

    public function testInsertAddressesTableBySchema(): void
    {
        $this->expectErrorLog();
        $this->execute(resource: GadgetResource::class, statements: new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: GadgetResource::class)]),
            document: [
                'data' => [
                    'type' => 'gadget',
                    'attributes' => ['title' => 'clock'],
                    'relationships' => ['parts' => ['data' => [['type' => 'gadget-part', 'lid' => 'p1']]]],
                ],
                'included' => [['type' => 'gadget-part', 'lid' => 'p1', 'attributes' => ['name' => 'spring']]],
            ],
        ));

        self::assertSame([['id' => 3, 'title' => 'clock']], $this->getRows('select * from gadgets where id = 3'));
        self::assertSame([['name' => 'spring']], $this->getRows('select name from gadget_parts where gadget_id = 3'));
    }

    public function testUpdateKeepAndReplaceAddressTableBySchema(): void
    {
        // Полная замена списка: деталь 1 изменяется, деталь 2 не названа — удаляется, новая вставляется
        $this->expectErrorLog();
        $this->execute(resource: GadgetResource::class, statements: [new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: GadgetResource::class, id: '1')]),
            document: [
                'data' => [
                    'type' => 'gadget',
                    'id' => '1',
                    'attributes' => ['title' => 'receiver'],
                    'relationships' => ['parts' => ['data' => [
                        ['type' => 'gadget-part', 'id' => '1'],
                        ['type' => 'gadget-part', 'lid' => 'p1'],
                    ]]],
                ],
                'included' => [
                    ['type' => 'gadget-part', 'id' => '1', 'attributes' => ['name' => 'knob']],
                    ['type' => 'gadget-part', 'lid' => 'p1', 'attributes' => ['name' => 'speaker']],
                ],
            ],
        )]);

        self::assertSame([['title' => 'receiver']], $this->getRows('select title from gadgets where id = 1'));
        self::assertSame(
            [['id' => 1, 'name' => 'knob'], ['id' => 4, 'name' => 'speaker']],
            $this->getRows('select id, name from gadget_parts where gadget_id = 1 order by id'),
        );

        // Деталь только названа (`KeepOperation`): её ищут, список остаётся прежним
        $this->execute(resource: GadgetResource::class, statements: [new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: GadgetResource::class, id: '1')]),
            document: [
                'data' => [
                    'type' => 'gadget',
                    'id' => '1',
                    'relationships' => ['parts' => ['data' => [
                        ['type' => 'gadget-part', 'id' => '1'],
                        ['type' => 'gadget-part', 'id' => '4'],
                    ]]],
                ],
            ],
        )]);
        self::assertCount(2, $this->getRows('select id from gadget_parts where gadget_id = 1'));
    }

    public function testRouteParentAddressesTableBySchema(): void
    {
        // POST /gadgets/2/parts: родитель маршрута проверяется запросом к его таблице
        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: GadgetPartResource::class)]),
            document: ['data' => ['type' => 'gadget-part', 'attributes' => ['name' => 'shade']]],
        );
        $plan = new WritePlanner()->plan(
            resource: GadgetPartResource::class,
            statements: $statements,
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: GadgetResource::class,
                        id: 2,
                    ),
                    new RouteSegment(
                        resource: GadgetPartResource::class,
                    ),
                ],
            ),
        );
        $this->expectErrorLog();
        $this->getBuilder()->getRoot(plan: $plan, statements: $statements)->execute();

        self::assertSame(
            [['name' => 'bulb'], ['name' => 'shade']],
            $this->getRows('select name from gadget_parts where gadget_id = 2 order by id'),
        );
    }

    public function testDeleteAddressesTableBySchema(): void
    {
        $this->expectErrorLog();
        $this->execute(
            resource: GadgetResource::class,
            statements: [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: GadgetResource::class, id: '2')]))],
        );

        self::assertSame([['id' => 1]], $this->getRows('select id from gadgets'));
    }

    /**
     * @return array{data: list<array<string, mixed>>, included: list<array<string, mixed>>}
     */
    private function getDocument(QueryRequest $query_request): array
    {
        $plan = new SelectPlanner()->plan(tree: new QueryParser()->parse(resource: GadgetResource::class, query_request: $query_request))['sql'];
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: self::getContainer(),
        );

        return json_decode((string) json_encode($builder->execute(plan: $plan)), true);
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @param list<WriteOperation>           $statements
     */
    private function execute(string $resource, array $statements): void
    {
        $this->getBuilder()->getRoot(plan: new WritePlanner()->plan(resource: $resource, statements: $statements), statements: $statements)->execute();
    }

    private function getBuilder(): WriterBuilder
    {
        return new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: self::getContainer(),
        );
    }

    private static function getContainer(): ArrayContainer
    {
        return new ArrayContainer(
            services: [
                new GadgetResource(),
                new GadgetPartResource(),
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
