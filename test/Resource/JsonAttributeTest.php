<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Model\MetadataInterface;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Resource\Fixture\ComponentResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\ComponentsEntity;
use Ggs\JsonApiEngine\Test\Resource\Fixture\JsonFilteredResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\JsonFixedEntity;
use Ggs\JsonApiEngine\Test\Resource\Fixture\JsonSortedResource;
use Ggs\JsonApiEngine\Test\Resource\Fixture\JsonUniqueEntity;
use JsonException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixture/JsonInvalidDescriptions.php';

/**
 * Колонка типа `json` и атрибут-объект над ней: движок сам разбирает текст колонки при чтении и собирает при записи,
 * без `serialize()`/`deserialize()` ресурса; значение пишется целиком. Таблица `components`: у 70 — объект, у 71 —
 * пустой объект, у 72 — список, у 73 — NULL. База — SQLite в памяти.
 */
final class JsonAttributeTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('create table components (id integer primary key, name text not null, data text)');
        $this->pdo->exec(
            "insert into components (id, name, data) values (70, 'map', '{\"map\": \"osm\", \"refresh\": 30, \"layers\": [\"roads\"]}'),"
            . " (71, 'empty', '{}'), (72, 'list', '[1, 2]'), (73, 'none', null)",
        );
    }

    public function testDescription(): void
    {
        ComponentsEntity::validate();
        ComponentResource::validate();
        // Тип атрибута взят у колонки сущности
        self::assertSame(MetadataInterface::JSON, ComponentResource::getAttributeType('settings'));
    }

    public function testColumnIsDecodedOnRead(): void
    {
        self::assertSame(
            '['
            . '{"id":"70","type":"component","attributes":{"name":"map","settings":{"map":"osm","refresh":30,"layers":["roads"]}}},'
            // пустой объект остаётся объектом, список — списком, NULL — null
            . '{"id":"71","type":"component","attributes":{"name":"empty","settings":{}}},'
            . '{"id":"72","type":"component","attributes":{"name":"list","settings":[1,2]}},'
            . '{"id":"73","type":"component","attributes":{"name":"none","settings":null}}'
            . ']',
            json_encode($this->getDocument()['data']),
        );
    }

    public function testBrokenJsonInColumnFails(): void
    {
        $this->pdo->exec("update components set data = '{broken' where id = 70");

        $this->expectException(JsonException::class);
        $this->getDocument();
    }

    public function testValueIsEncodedOnWrite(): void
    {
        $this->expectErrorLog();
        $update = new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: ComponentResource::class, id: '70')]),
            document: ['data' => ['type' => 'component', 'id' => '70', 'attributes' => [
                'settings' => ['map' => 'google', 'title' => 'Карта/1'],
            ]]],
        );
        // Ресурсу со своим кодом записи значение доступно без объявления составного атрибута
        self::assertSame(['map' => 'google', 'title' => 'Карта/1'], $update->attributes->getArray('settings'));
        $this->execute(statements: [$update]);
        // Колонка заменена целиком: ключей refresh и layers больше нет
        self::assertSame('{"map":"google","title":"Карта/1"}', $this->getData(id: 70));

        // Тем же значением — запрос выполняется и строка находится (значения json не сравниваются)
        $this->execute(statements: [$update]);
        self::assertSame('{"map":"google","title":"Карта/1"}', $this->getData(id: 70));

        // null — NULL колонки, а не JSON null
        $this->execute(statements: [new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: ComponentResource::class, id: '70')]),
            document: ['data' => ['type' => 'component', 'id' => '70', 'attributes' => ['settings' => null]]],
        )]);
        self::assertNull($this->getData(id: 70));

        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: ComponentResource::class)]),
            document: ['data' => ['type' => 'component', 'attributes' => ['name' => 'new', 'settings' => ['a', 'b']]]],
        );
        $this->execute(statements: $statements);
        self::assertSame('["a","b"]', $this->pdo->query("select data from components where name = 'new'")->fetchColumn());
    }

    public function testObjectIsStillRejectedForOtherTypes(): void
    {
        $this->expectException(InvalidDocumentException::class);
        new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: ComponentResource::class, id: '70')]),
            document: ['data' => ['type' => 'component', 'id' => '70', 'attributes' => ['name' => ['first' => 'map']]]],
        );
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function getInvalidDescriptions(): iterable
    {
        yield 'filter' => [JsonFilteredResource::class, 'a JSON attribute can not be filtered or sorted'];
        yield 'sort' => [JsonSortedResource::class, 'a JSON attribute can not be filtered or sorted'];
        yield 'unique column' => [JsonUniqueEntity::class, 'a JSON column can not be PRIMARY, FOREIGN or unique'];
        yield 'fixed column' => [JsonFixedEntity::class, 'a JSON column can not be FIXED'];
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

    public function testDeclaredFilterOfJsonAttributeIsIgnored(): void
    {
        self::assertSame([], JsonFilteredResource::getFilterOperators('settings'));
        self::assertFalse(JsonSortedResource::isSortable('settings'));
    }

    /**
     * @return array{data: list<array<string, mixed>>}
     */
    private function getDocument(): array
    {
        $builder = new ReaderBuilder(
            pdo: $this->pdo,
            container: self::getContainer(),
        );
        $plan = new SelectPlanner()->plan(tree: new QueryParser()->parse(resource: ComponentResource::class, query_request: new QueryRequest()))['sql'];

        // Без assoc: иначе пустой объект и пустой список после разбора не различить
        return ['data' => json_decode((string) json_encode($builder->execute(plan: $plan)), false)->data];
    }

    private function getData(int $id): ?string
    {
        $data = $this->pdo->query("select data from components where id = {$id}")->fetchColumn();

        return $data === null ? null : (string) $data;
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
        $builder->getRoot(plan: new WritePlanner()->plan(resource: ComponentResource::class, statements: $statements), statements: $statements)->execute();
    }

    private static function getContainer(): ArrayContainer
    {
        return new ArrayContainer(
            services: [new ComponentResource()],
        );
    }
}
