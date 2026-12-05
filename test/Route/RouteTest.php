<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\EntityRouteParentCheckNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanPrinter;
use Ggs\JsonApiEngine\Plan\Select\SingleResourceNode;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetsEntity;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetTagResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetTagsEntity;
use Ggs\JsonApiEngine\Test\Route\Fixture\TagNoteResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\TagNotesEntity;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Параметры маршрута при чтении: один ресурс по адресу (`GET /assets/{id}` — `data`-объект, 404) и чтение под
 * родителем (`GET /assets/{id}/tags` — дети по связи, 404 на неизвестного родителя), которые планировщик получает
 * аргументами `plan()`. Объекты 1 и 2 с метками (10, 11 у первого, 12 у второго; заметки у меток 10 и 12), объект 3
 * без меток. База — SQLite в памяти.
 */
final class RouteTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table assets (id integer primary key, name text not null)');
        $this->pdo->exec('create table asset_tags (id integer primary key, asset_id integer not null, tag text not null)');
        $this->pdo->exec('create table tag_notes (id integer primary key, asset_tag_id integer not null, text text not null)');
        $this->pdo->exec("insert into assets (id, name) values (1, 'truck'), (2, 'van'), (3, 'station')");
        $this->pdo->exec("insert into asset_tags (id, asset_id, tag) values (10, 1, 'north'), (11, 1, 'cold'), (12, 2, 'south')");
        $this->pdo->exec("insert into tag_notes (id, asset_tag_id, text) values (100, 10, 'note of 10'), (101, 12, 'note of 12')");
    }

    public function testDescription(): void
    {
        foreach ([AssetsEntity::class, AssetTagsEntity::class, TagNotesEntity::class] as $entity) {
            $entity::validate();
        }
        foreach ([AssetResource::class, AssetTagResource::class, TagNoteResource::class] as $resource) {
            $resource::validate();
        }
        // Ни фильтра по id у родителя, ни атрибута родителя у ребёнка маршруту не нужно
        self::assertSame([], AssetResource::getFilterOperators('id'));
        self::assertNull(AssetTagResource::getAttribute('asset_id'));
    }

    public function testSingleResource(): void
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AssetResource::class, query_request: new QueryRequest(
                include: 'tags',
            )),
            id: 2,
        )['sql'];
        self::assertInstanceOf(SingleResourceNode::class, $plan);
        self::assertStringStartsWith("SingleResourceNode AssetResource 2\n", SelectPlanPrinter::getTree(node: $plan));

        $document = $this->getDocument(plan: $plan);
        // data — объект, а не список
        self::assertSame('2', $document['data']['id']);
        self::assertSame(['name' => 'van'], $document['data']['attributes']);
        // Условие по id стоит и в запросе детей: меток других объектов нет
        self::assertSame(['12'], array_column($document['included'], 'id'));
    }

    public function testSingleResourceNeedsNoDeclaredFilter(): void
    {
        // Клиент фильтровать по id не может: фильтр у ресурса не объявлен
        $this->expectException(InvalidQueryException::class);
        new QueryParser()->parse(resource: AssetResource::class, query_request: new QueryRequest(
            filter: ['id' => '2'],
        ));
    }

    public function testSingleResourceNotFound(): void
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AssetResource::class, query_request: new QueryRequest()),
            id: 999,
        )['sql'];

        try {
            $this->getDocument(plan: $plan);
            self::fail('SelectNotFoundException expected');
        } catch (SelectNotFoundException $exception) {
            self::assertSame('asset', $exception->type);
            self::assertSame(999, $exception->id);
            self::assertSame('404', $exception->toError()['status']);
        }
    }

    public function testChildrenUnderParent(): void
    {
        $plan = $this->getTagsPlan(parent_id: 1, query_request: new QueryRequest(
            sort: 'tag',
        ));
        self::assertInstanceOf(EntityRouteParentCheckNode::class, $plan);
        $queries = SelectPlanPrinter::getQueries(node: $plan);
        // Родитель — предок корневой строки: его условие повторяет запрос детей
        self::assertStringContainsString('with p1 as ( select t0.id as id from assets as t0 where t0.id = :p1_t0_id_0 )', $queries);
        self::assertStringContainsString('t0.asset_id in ( select id from p1 )', $queries);

        $document = $this->getDocument(plan: $plan);
        // Список, по сортировке клиента; меток объекта 2 нет
        self::assertSame(['11', '10'], array_column($document['data'], 'id'));
        self::assertSame(['tag' => 'cold'], $document['data'][0]['attributes']);
    }

    public function testParentConditionReachesNestedIncludes(): void
    {
        $document = $this->getDocument(plan: $this->getTagsPlan(parent_id: 1, query_request: new QueryRequest(
            include: 'notes,asset',
        )));

        self::assertSame(['10', '11'], array_column($document['data'], 'id'));
        // Заметки — только меток этого объекта (заметки 101 метки 12 нет); справочник asset читается как обычно
        $included = [];
        foreach ($document['included'] as $resource) {
            $included[$resource['type']][] = $resource['id'];
        }
        self::assertSame(['100'], $included['tag-note']);
        self::assertContains('1', $included['asset']);
    }

    public function testParentWithoutChildrenIsEmptyList(): void
    {
        self::assertSame([], $this->getDocument(plan: $this->getTagsPlan(parent_id: 3, query_request: new QueryRequest()))['data']);
    }

    public function testUnknownParentIsNotFound(): void
    {
        try {
            $this->getDocument(plan: $this->getTagsPlan(parent_id: 999, query_request: new QueryRequest()));
            self::fail('SelectNotFoundException expected');
        } catch (SelectNotFoundException $exception) {
            self::assertSame('asset', $exception->type);
            self::assertSame(999, $exception->id);
        }
    }

    /**
     * @return iterable<string, array{int, int, ?string}>
     */
    public static function getNestedResources(): iterable
    {
        yield 'own child' => [2, 12, null];
        // Метка есть, но у другого объекта: для этого адреса её нет
        yield 'child of another parent' => [1, 12, 'asset-tag'];
        yield 'unknown child' => [1, 999, 'asset-tag'];
        // Родитель проверяется первым
        yield 'unknown parent' => [999, 12, 'asset'];
    }

    #[DataProvider('getNestedResources')]
    public function testSingleResourceUnderParent(int $parent_id, int $id, ?string $missing): void
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AssetTagResource::class, query_request: new QueryRequest()),
            id: $id,
            parent: AssetResource::class,
            relationship: 'tags',
            parent_id: $parent_id,
        )['sql'];

        try {
            $document = $this->getDocument(plan: $plan);
            self::assertNull($missing);
            self::assertSame((string) $id, $document['data']['id']);
        } catch (SelectNotFoundException $exception) {
            self::assertSame($missing, $exception->type);
        }
    }

    /**
     * @return iterable<string, array{class-string, class-string, ?string, ?int, string}>
     */
    public static function getInvalidRoutes(): iterable
    {
        yield 'unknown relationship' => [AssetTagResource::class, AssetResource::class, 'labels', 1, 'unknown relationship labels'];
        yield 'relationship to another resource' => [TagNoteResource::class, AssetResource::class, 'tags', 1, 'is not a one-to-many relationship'];
        yield 'not one-to-many' => [AssetResource::class, AssetTagResource::class, 'asset', 1, 'is not a one-to-many relationship'];
        yield 'no relationship' => [AssetTagResource::class, AssetResource::class, null, 1, 'relationship and parent_id are required'];
        yield 'no parent id' => [AssetTagResource::class, AssetResource::class, 'tags', null, 'relationship and parent_id are required'];
    }

    /**
     * @param class-string $resource
     * @param class-string $parent
     */
    #[DataProvider('getInvalidRoutes')]
    public function testInvalidRouteIsPlanError(string $resource, string $parent, ?string $relationship, ?int $parent_id, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: $resource, query_request: new QueryRequest()),
            parent: $parent,
            relationship: $relationship,
            parent_id: $parent_id,
        );
    }

    public function testPlanWithoutRouteIsUnchanged(): void
    {
        $plan = new SelectPlanner()->plan(tree: new QueryParser()->parse(resource: AssetTagResource::class, query_request: new QueryRequest()))['sql'];
        self::assertStringNotContainsString('with', SelectPlanPrinter::getQueries(node: $plan));
        self::assertSame(['10', '11', '12'], array_column($this->getDocument(plan: $plan)['data'], 'id'));
    }

    private function getTagsPlan(int $parent_id, QueryRequest $query_request): mixed
    {
        return new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AssetTagResource::class, query_request: $query_request),
            parent: AssetResource::class,
            relationship: 'tags',
            parent_id: $parent_id,
        )['sql'];
    }

    /**
     * @return array{data: mixed, included: list<array<string, mixed>>}
     */
    private function getDocument(mixed $plan): array
    {
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: new ArrayContainer(
                services: [new AssetResource(), new AssetTagResource(), new TagNoteResource()],
            ),
        );

        return json_decode(json_encode($builder->getDocument(plan: $plan), JSON_THROW_ON_ERROR), true);
    }
}
