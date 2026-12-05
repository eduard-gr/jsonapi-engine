<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\EntityThrowIfRouteNotFoundNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanPrinter;
use Ggs\JsonApiEngine\Plan\Select\ThrowIfNotFoundNode;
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
 * Маршрут при чтении: путь ресурсов с именами аргументов получает планировщик (`plan()` с `path`), значения —
 * сборщик (`execute()` с `arguments`). Строгий путь (`GET /assets/{asset_id}`, `…/tags/{tag_id}`) — `data`-объект,
 * пустой результат — 404 без запроса проверки; коллекция под предками (`GET /assets/{asset_id}/tags`) — дети по
 * связи, пустой список — 200, если предок есть, и 404, если его нет. Объекты 1 и 2 с метками (10, 11 у первого, 12 у
 * второго; заметки у меток 10 и 12), объект 3 без меток. База — SQLite в памяти.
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
            path: [AssetResource::class => 'asset_id'],
        )['sql'];
        self::assertInstanceOf(ThrowIfNotFoundNode::class, $plan);
        self::assertStringStartsWith("ThrowIfNotFoundNode AssetResource {asset_id}\n", SelectPlanPrinter::getTree(node: $plan));
        // Значения в плане нет: на его месте имя аргумента, и в запросе детей тоже
        self::assertStringContainsString('"t0_id_0":"{asset_id}"', SelectPlanPrinter::getQueries(node: $plan));
        self::assertStringContainsString('"p1_t0_id_0":"{asset_id}"', SelectPlanPrinter::getQueries(node: $plan));

        $document = $this->getDocument(plan: $plan, arguments: ['asset_id' => 2]);
        // data — объект, а не список
        self::assertSame('2', $document['data']['id']);
        self::assertSame(['name' => 'van'], $document['data']['attributes']);
        // Условие по id стоит и в запросе детей: меток других объектов нет
        self::assertSame(['12'], array_column($document['included'], 'id'));

        // Тот же план — другое значение
        self::assertSame('1', $this->getDocument(plan: $plan, arguments: ['asset_id' => 1])['data']['id']);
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
            path: [AssetResource::class => 'asset_id'],
        )['sql'];

        try {
            $this->getDocument(plan: $plan, arguments: ['asset_id' => 999]);
            self::fail('SelectNotFoundException expected');
        } catch (SelectNotFoundException $exception) {
            self::assertSame('asset', $exception->type);
            self::assertSame(999, $exception->id);
            self::assertSame('404', $exception->toError()['status']);
        }
    }

    public function testChildrenUnderParent(): void
    {
        $plan = $this->getTagsPlan(query_request: new QueryRequest(
            sort: 'tag',
        ));
        self::assertInstanceOf(EntityThrowIfRouteNotFoundNode::class, $plan);
        self::assertStringStartsWith("EntityThrowIfRouteNotFoundNode AssetResource {asset_id}\n  chain:\n", SelectPlanPrinter::getTree(node: $plan));
        $queries = SelectPlanPrinter::getQueries(node: $plan);
        // Запрос цепочки — строка предка по id
        self::assertStringContainsString("route chain row " . AssetResource::class . ":\n  select t0.id as t0_id from assets as t0 where t0.id = :t0_id_0", $queries);
        // Предок — предок корневой строки: его условие повторяет запрос детей
        self::assertStringContainsString('with p1 as ( select t0.id as id from assets as t0 where t0.id = :p1_t0_id_0 )', $queries);
        self::assertStringContainsString('t0.asset_id in ( select id from p1 )', $queries);

        $document = $this->getDocument(plan: $plan, arguments: ['asset_id' => 1]);
        // Список, по сортировке клиента; меток объекта 2 нет
        self::assertSame(['11', '10'], array_column($document['data'], 'id'));
        self::assertSame(['tag' => 'cold'], $document['data'][0]['attributes']);
    }

    public function testParentConditionReachesNestedIncludes(): void
    {
        $document = $this->getDocument(
            plan: $this->getTagsPlan(query_request: new QueryRequest(
                include: 'notes,asset',
            )),
            arguments: ['asset_id' => 1],
        );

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
        // Список пуст, но предок есть: 200
        self::assertSame([], $this->getDocument(plan: $this->getTagsPlan(query_request: new QueryRequest()), arguments: ['asset_id' => 3])['data']);
    }

    public function testEmptyListBecauseOfClientFilterIsNotAnError(): void
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: TagNoteResource::class, query_request: new QueryRequest()),
            path: [AssetResource::class => 'asset_id', AssetTagResource::class => 'tag_id', TagNoteResource::class => null],
        )['sql'];

        // У метки 11 заметок нет, цепочка «объект 1 → метка 11» существует
        self::assertSame([], $this->getDocument(plan: $plan, arguments: ['asset_id' => 1, 'tag_id' => 11])['data']);
    }

    public function testUnknownParentIsNotFound(): void
    {
        try {
            $this->getDocument(plan: $this->getTagsPlan(query_request: new QueryRequest()), arguments: ['asset_id' => 999]);
            self::fail('SelectNotFoundException expected');
        } catch (SelectNotFoundException $exception) {
            self::assertSame('asset', $exception->type);
            self::assertSame(999, $exception->id);
        }
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function getNestedResources(): iterable
    {
        yield 'own child' => [2, 12, true];
        // Метка есть, но у другого объекта: по этому адресу её нет
        yield 'child of another parent' => [1, 12, false];
        yield 'unknown child' => [1, 999, false];
        yield 'unknown parent' => [999, 12, false];
    }

    #[DataProvider('getNestedResources')]
    public function testSingleResourceUnderParent(int $asset_id, int $tag_id, bool $is_found): void
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AssetTagResource::class, query_request: new QueryRequest()),
            path: [AssetResource::class => 'asset_id', AssetTagResource::class => 'tag_id'],
        )['sql'];
        // Строгий путь: проверяющего узла цепочки нет, предок стоит в самом запросе
        self::assertInstanceOf(ThrowIfNotFoundNode::class, $plan);
        self::assertStringNotContainsString('route chain', SelectPlanPrinter::getQueries(node: $plan));

        try {
            $document = $this->getDocument(plan: $plan, arguments: ['asset_id' => $asset_id, 'tag_id' => $tag_id]);
            self::assertTrue($is_found);
            self::assertSame((string) $tag_id, $document['data']['id']);
        } catch (SelectNotFoundException $exception) {
            self::assertFalse($is_found);
            // Какое звено не сошлось, не выясняется: не найден ресурс адреса
            self::assertSame('asset-tag', $exception->type);
            self::assertSame($tag_id, $exception->id);
        }
    }

    /**
     * @return iterable<string, array{int, int, int, bool}>
     */
    public static function getDeepResources(): iterable
    {
        yield 'own chain' => [1, 10, 100, true];
        // Заметка 101 — метки 12 объекта 2: любое несошедшееся звено — 404
        yield 'note of another tag' => [1, 10, 101, false];
        yield 'tag of another asset' => [1, 12, 101, false];
        yield 'another far ancestor' => [2, 10, 100, false];
    }

    #[DataProvider('getDeepResources')]
    public function testThreeLinkPath(int $asset_id, int $tag_id, int $note_id, bool $is_found): void
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: TagNoteResource::class, query_request: new QueryRequest()),
            path: [AssetResource::class => 'asset_id', AssetTagResource::class => 'tag_id', TagNoteResource::class => 'note_id'],
        )['sql'];
        // Оба предка — CTE одного запроса: дальний p2, ближний p1
        $queries = SelectPlanPrinter::getQueries(node: $plan);
        self::assertStringContainsString('with p2 as ( select t0.id as id from assets as t0 where t0.id = :p2_t0_id_0 ), p1 as (', $queries);
        self::assertStringContainsString('"p2_t0_id_0":"{asset_id}","p1_t0_id_1":"{tag_id}","t0_id_2":"{note_id}"', $queries);

        try {
            $document = $this->getDocument(plan: $plan, arguments: ['asset_id' => $asset_id, 'tag_id' => $tag_id, 'note_id' => $note_id]);
            self::assertTrue($is_found);
            self::assertSame((string) $note_id, $document['data']['id']);
        } catch (SelectNotFoundException $exception) {
            self::assertFalse($is_found);
            self::assertSame('tag-note', $exception->type);
        }
    }

    public function testCollectionUnderBrokenChainNamesNearestAncestor(): void
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: TagNoteResource::class, query_request: new QueryRequest()),
            path: [AssetResource::class => 'asset_id', AssetTagResource::class => 'tag_id', TagNoteResource::class => null],
        )['sql'];

        // Метка 12 есть, но у объекта 2: под объектом 1 такой цепочки нет
        try {
            $this->getDocument(plan: $plan, arguments: ['asset_id' => 1, 'tag_id' => 12]);
            self::fail('SelectNotFoundException expected');
        } catch (SelectNotFoundException $exception) {
            self::assertSame('asset-tag', $exception->type);
            self::assertSame(12, $exception->id);
        }
        self::assertSame(['101'], array_column($this->getDocument(plan: $plan, arguments: ['asset_id' => 2, 'tag_id' => 12])['data'], 'id'));
    }

    /**
     * @return iterable<string, array{class-string, array<class-string, ?string>, string}>
     */
    public static function getInvalidPaths(): iterable
    {
        yield 'path does not end with the root' => [AssetTagResource::class, [AssetResource::class => 'asset_id'], 'must end with the resource of the query tree'];
        yield 'ancestor without an argument' => [AssetTagResource::class, [AssetResource::class => null, AssetTagResource::class => null], 'needs an argument name'];
        yield 'repeated argument name' => [AssetTagResource::class, [AssetResource::class => 'id', AssetTagResource::class => 'id'], 'argument names must be unique'];
        yield 'no relationship' => [TagNoteResource::class, [AssetResource::class => 'asset_id', TagNoteResource::class => null], 'no one-to-many relationship'];
        yield 'wrong direction' => [AssetResource::class, [AssetTagResource::class => 'tag_id', AssetResource::class => null], 'no one-to-many relationship'];
    }

    /**
     * @param class-string             $resource
     * @param array<class-string, ?string> $path
     */
    #[DataProvider('getInvalidPaths')]
    public function testInvalidPathIsPlanError(string $resource, array $path, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: $resource, query_request: new QueryRequest()),
            path: $path,
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function getInvalidArguments(): iterable
    {
        yield 'missing' => [[], 'Route argument asset_id is required by the plan and was not given'];
        yield 'not int' => [['asset_id' => '1'], 'Route argument asset_id must be int, got string'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('getInvalidArguments')]
    public function testInvalidArgumentIsBuildError(array $arguments, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $this->getDocument(plan: $this->getTagsPlan(query_request: new QueryRequest()), arguments: $arguments);
    }

    public function testPlanWithoutRouteIsUnchanged(): void
    {
        $tree = new QueryParser()->parse(resource: AssetTagResource::class, query_request: new QueryRequest());
        foreach ([[], [AssetTagResource::class => null]] as $path) {
            $plan = new SelectPlanner()->plan(tree: $tree, path: $path)['sql'];
            self::assertStringNotContainsString('with', SelectPlanPrinter::getQueries(node: $plan));
            self::assertSame(['10', '11', '12'], array_column($this->getDocument(plan: $plan)['data'], 'id'));
        }
    }

    private function getTagsPlan(QueryRequest $query_request): mixed
    {
        return new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: AssetTagResource::class, query_request: $query_request),
            path: [AssetResource::class => 'asset_id', AssetTagResource::class => null],
        )['sql'];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{data: mixed, included: list<array<string, mixed>>}
     */
    private function getDocument(mixed $plan, array $arguments = []): array
    {
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: new ArrayContainer(
                services: [new AssetResource(), new AssetTagResource(), new TagNoteResource()],
            ),
        );

        return json_decode(json_encode($builder->execute(plan: $plan, arguments: $arguments), JSON_THROW_ON_ERROR), true);
    }
}
