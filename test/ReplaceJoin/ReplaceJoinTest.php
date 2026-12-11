<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Database\SqlitePdo;
use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Executor\Exception\WriteForbiddenException;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Plan\Write\EntityManualReplaceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\EntityThrowIfUnlistedJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Example\Schema\DeclaredSchema;
use Ggs\JsonApiEngine\Schema\Schema;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\RecordedStatement;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StoreAccountResource;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StoreAccountsEntity;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StoreCallResource;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StoreCallsEntity;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StoreComponentResource;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StoreComponentsEntity;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StorePhoneResource;
use Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture\StorePhonesEntity;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Связь по владению «один ко многим» у владельца, который уже есть в базе: список связи — её полный состав
 * (`Plan\Write\AbstractEntityManualReplaceJoinNode` и его исполнители). `PATCH /store-accounts/{id}` с двумя связями:
 * `components` — настройки без `DELETE` (`EntityThrowIfUnlistedJoinNode`: неназванная настройка — 403) и `phones` —
 * телефоны, которые удаляет библиотека (`EntityManualReplaceJoinNode`: неназванный телефон удаляется). У телефона своя
 * связь `calls`. Узел для ресурса со своим `delete()` проверяет `test/Plan/Write/ManualWriteTest.php`.
 *
 * Данные: аккаунт 103 — настройки 501, 502, 503 и телефоны 701, 702 (у 701 звонок 901); аккаунт 104 — настройка 504
 * и телефон 703; аккаунт 105 — без детей. База — SQLite в памяти через `SqlitePdo` (вырезает `FOR UPDATE`).
 */
final class ReplaceJoinTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new SqlitePdo('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STATEMENT_CLASS => [RecordedStatement::class],
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('create table store_accounts (id integer primary key, name text not null)');
        $this->pdo->exec('create table store_components (id integer primary key, account_id integer not null, data text not null)');
        $this->pdo->exec('create table store_phones (id integer primary key, account_id integer not null, number text not null)');
        $this->pdo->exec(
            'create table store_calls (id integer primary key,'
            . ' phone_id integer not null references store_phones(id) on delete cascade, note text not null)',
        );
        $this->pdo->exec("insert into store_accounts (id, name) values (103, 'first'), (104, 'second'), (105, 'empty')");
        $this->pdo->exec("insert into store_components (id, account_id, data) values (501, 103, 'a'), (502, 103, 'b'), (503, 103, 'c'), (504, 104, 'd')");
        $this->pdo->exec("insert into store_phones (id, account_id, number) values (701, 103, '111'), (702, 103, '222'), (703, 104, '333')");
        $this->pdo->exec("insert into store_calls (id, phone_id, note) values (901, 701, 'old')");
        RecordedStatement::$queries = [];
    }

    public function testDescriptionIsValid(): void
    {
        foreach ([StoreAccountsEntity::class, StoreComponentsEntity::class, StorePhonesEntity::class, StoreCallsEntity::class] as $entity) {
            $entity::validate();
        }
        foreach ([StoreAccountResource::class, StoreComponentResource::class, StorePhoneResource::class, StoreCallResource::class] as $resource) {
            $resource::validate();
        }
        self::assertFalse(StoreComponentResource::isMethodAllowed(StoreComponentResource::DELETE));
    }

    public function testParserAcceptsListOverChildrenWithoutDelete(): void
    {
        // Раньше парсер отклонял такой список заранее (403): полон ли он, видно только по базе
        $statement = self::getStatement(relationships: ['components' => self::getList('store-component', 501, 502, 503)]);

        self::assertTrue($statement->relationships['components']->replace);
        self::assertCount(3, $statement->relationships['components']->children);
    }

    public function testMarkedListIsRejected(): void
    {
        try {
            self::getStatement(relationships: ['components' => ['data' => [
                ['type' => 'store-component', 'id' => '501', 'meta' => ['op' => 'update']],
            ]]]);
            self::fail('meta.op must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('400', $exception->status);
            self::assertSame('/data/relationships/components/data/0/meta/op', $exception->pointer);
        }
    }

    public function testPlannerChoosesTheNodeByTheChildResource(): void
    {
        $plan = self::getPlan(relationships: [
            'phones' => self::getList('store-phone', 701, 702),
            'components' => self::getList('store-component', 501, 502, 503),
        ], included: [
            ['type' => 'store-component', 'id' => '501', 'attributes' => ['data' => 'changed']],
        ]);

        // Связи — в порядке объявления: components, затем phones (он сверху)
        $phones = $plan->input;
        self::assertInstanceOf(EntityManualReplaceJoinNode::class, $phones);
        self::assertSame(StorePhoneResource::class, $phones->resource);
        self::assertSame([StoreAccountsEntity::ID, StorePhonesEntity::ACCOUNT_ID], $phones->relation);
        // Оба телефона только названы: в месте детей — только ветвь удаления неназванных (её операции создаёт
        // исполнитель связи)
        self::assertInstanceOf(WriteOperationNode::class, $phones->child);
        self::assertNull($phones->child->update);
        self::assertNull($phones->child->keep);
        self::assertNotNull($phones->child->remove);

        $components = $phones->parent;
        self::assertInstanceOf(EntityThrowIfUnlistedJoinNode::class, $components);
        self::assertSame(StoreComponentResource::class, $components->resource);
        // В место детей уходит только изменяемая настройка: ветвей keep и remove нет
        self::assertInstanceOf(WriteOperationNode::class, $components->child);
        self::assertNotNull($components->child->update);
        self::assertNull($components->child->keep);
        self::assertNull($components->child->remove);
        self::assertInstanceOf(WriteOperationNode::class, $components->parent);
    }

    public function testCompleteListOverUndeletableChildrenUpdatesTheChild(): void
    {
        $this->execute(relationships: ['components' => self::getList('store-component', 501, 502, 503)], included: [
            ['type' => 'store-component', 'id' => '501', 'attributes' => ['data' => 'changed']],
        ]);

        self::assertSame(
            [['id' => 501, 'data' => 'changed'], ['id' => 502, 'data' => 'b'], ['id' => 503, 'data' => 'c']],
            $this->getRows('select id, data from store_components where account_id = 103 order by id'),
        );
        // Один запрос детей владельца на всю связь и один — метода изменяемой настройки (он ищет свою строку);
        // оставленные настройки своего запроса не получают, удалений нет
        self::assertSame(2, self::getQueryCount(prefix: 'select', table: 'store_components'));
        self::assertSame(1, self::getQueryCount(prefix: 'update', table: 'store_components'));
        self::assertSame(0, self::getQueryCount(prefix: 'delete', table: 'store_components'));
    }

    public function testIncompleteListOverUndeletableChildrenIsForbidden(): void
    {
        try {
            // Настройка 503 не названа: замена удалила бы её, а удалять нельзя
            $this->execute(relationships: ['components' => self::getList('store-component', 501, 502)], included: [
                ['type' => 'store-component', 'id' => '501', 'attributes' => ['data' => 'changed']],
            ]);
            self::fail('WriteForbiddenException expected');
        } catch (WriteForbiddenException $exception) {
            self::assertSame(403, $exception->getStatus());
            self::assertSame(ErrorReason::Forbidden, $exception->getReason());
            self::assertNull($exception->getPointer());
            self::assertSame(
                [
                    'status' => '403',
                    'title' => 'Forbidden',
                    'detail' => 'the list replaces components and leaves out store-component that can not be deleted',
                    'meta' => ['type' => 'store-component'],
                ],
                $exception->toError(),
            );
        }
        // До места детей не дошло: настройка 501 не изменена, все три на месте
        self::assertSame(
            [['id' => 501, 'data' => 'a'], ['id' => 502, 'data' => 'b'], ['id' => 503, 'data' => 'c']],
            $this->getRows('select id, data from store_components where account_id = 103 order by id'),
        );
    }

    public function testEmptyListOverUndeletableChildrenPassesOnlyWithoutChildren(): void
    {
        // У аккаунта 105 настроек нет: пустой список ничего не удаляет
        $this->execute(relationships: ['components' => ['data' => []]], id: '105');
        self::assertSame(1, self::getQueryCount(prefix: 'select', table: 'store_components'));

        $this->expectException(WriteForbiddenException::class);
        $this->execute(relationships: ['components' => ['data' => []]]);
    }

    public function testForeignListedChildIsNotFoundBeforeTheForbiddenCheck(): void
    {
        try {
            // 504 — настройка аккаунта 104; список к тому же неполон, но сначала отказ за чужую
            $this->execute(relationships: ['components' => self::getList('store-component', 501, 504)]);
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame(['type' => 'store-component', 'id' => '504'], $exception->toError()['meta']);
        }
    }

    public function testNewChildIsAddedToCompleteList(): void
    {
        $this->execute(relationships: ['components' => ['data' => [
            ['type' => 'store-component', 'id' => '501'],
            ['type' => 'store-component', 'id' => '502'],
            ['type' => 'store-component', 'id' => '503'],
            ['type' => 'store-component', 'lid' => 'new'],
        ]]], included: [
            ['type' => 'store-component', 'lid' => 'new', 'attributes' => ['data' => 'e']],
        ]);

        self::assertSame(
            ['a', 'b', 'c', 'e'],
            array_column($this->getRows('select data from store_components where account_id = 103 order by id'), 'data'),
        );
    }

    public function testUnlistedChildrenAreDeletedByTheirMethod(): void
    {
        // Телефон 702 не назван — удаляется; 701 изменён
        $this->execute(relationships: ['phones' => self::getList('store-phone', 701)], included: [
            ['type' => 'store-phone', 'id' => '701', 'attributes' => ['number' => '999']],
        ]);

        self::assertSame(
            [['id' => 701, 'number' => '999']],
            $this->getRows('select id, number from store_phones where account_id = 103 order by id'),
        );
        // Телефон другого аккаунта не тронут
        self::assertSame([['id' => 703]], $this->getRows('select id from store_phones where account_id = 104'));
        // Чтение детей владельца — одно; второй SELECT — метод изменяемого телефона. Удаление — вызов `delete()`
        // на неназванный телефон
        self::assertSame(2, self::getQueryCount(prefix: 'select', table: 'store_phones'));
        self::assertSame(1, self::getQueryCount(prefix: 'delete', table: 'store_phones'));
    }

    public function testCompleteListDeletesNothing(): void
    {
        $this->execute(relationships: ['phones' => self::getList('store-phone', 701, 702)]);

        self::assertSame([['id' => 701], ['id' => 702]], $this->getRows('select id from store_phones where account_id = 103 order by id'));
        // Клиент назвал всех: это видно из прочитанного списка, запроса DELETE нет
        self::assertSame(0, self::getQueryCount(prefix: 'delete', table: 'store_phones'));
    }

    public function testEmptyListDeletesAllChildrenByTheirMethod(): void
    {
        $this->execute(relationships: ['phones' => ['data' => []]]);

        self::assertSame([], $this->getRows('select id from store_phones where account_id = 103'));
        self::assertSame([['id' => 703]], $this->getRows('select id from store_phones where account_id = 104'));
        // Звонок удалённого телефона убрал каскад базы
        self::assertSame([], $this->getRows('select id from store_calls where phone_id = 701'));
        // Названных нет, но детей владельца узел всё равно читает: каждого удаляет его метод `delete()`
        RecordedStatement::$queries = [];
        $this->execute(relationships: ['phones' => ['data' => []]], id: '104');
        self::assertSame(1, self::getQueryCount(prefix: 'select', table: 'store_phones'));
        self::assertSame(1, self::getQueryCount(prefix: 'delete', table: 'store_phones'));
    }

    public function testListOfOnlyNewChildrenReplacesAllExisting(): void
    {
        $this->execute(relationships: ['phones' => ['data' => [['type' => 'store-phone', 'lid' => 'p']]]], included: [
            ['type' => 'store-phone', 'lid' => 'p', 'attributes' => ['number' => '555']],
        ]);

        self::assertSame(
            ['555'],
            array_column($this->getRows('select number from store_phones where account_id = 103'), 'number'),
        );
    }

    public function testForeignListedChildIsNotFoundAndNothingIsDeleted(): void
    {
        try {
            // 703 — телефон аккаунта 104; 702 не назван, но до удаления дело не доходит
            $this->execute(relationships: ['phones' => self::getList('store-phone', 701, 703)]);
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame('404', $exception->toError()['status']);
            self::assertSame(['type' => 'store-phone', 'id' => '703'], $exception->toError()['meta']);
        }
        self::assertSame([['id' => 701], ['id' => 702]], $this->getRows('select id from store_phones where account_id = 103 order by id'));
        self::assertSame(0, self::getQueryCount(prefix: 'delete', table: 'store_phones'));
    }

    public function testRelationshipThatIsNotSentTouchesNoChildren(): void
    {
        $plan = self::getPlan(relationships: []);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input);

        // Связь прислана одна: вторая не планируется и её детей никто не читает
        $this->execute(relationships: ['phones' => self::getList('store-phone', 701, 702)]);
        self::assertSame(0, self::getQueryCount(prefix: 'select', table: 'store_components'));
        self::assertCount(3, $this->getRows('select id from store_components where account_id = 103'));
    }

    /**
     * Через место телефонов проходят и существующий телефон, и новый; у каждого своя связь `calls`. У только что
     * вставленного телефона звонков в базе нет: узел связи их не читает и сразу вставляет новые.
     */
    public function testChildrenOfInsertedOwnerAreNotRead(): void
    {
        $relationships = ['phones' => ['data' => [
            ['type' => 'store-phone', 'id' => '701'],
            ['type' => 'store-phone', 'id' => '702'],
            ['type' => 'store-phone', 'lid' => 'p'],
        ]]];
        $included = [
            // существующий телефон: список звонков — полный состав, звонок 901 не назван и удаляется
            ['type' => 'store-phone', 'id' => '701', 'relationships' => ['calls' => ['data' => [
                ['type' => 'store-call', 'lid' => 'c1'],
            ]]]],
            ['type' => 'store-phone', 'lid' => 'p', 'attributes' => ['number' => '555'], 'relationships' => ['calls' => ['data' => [
                ['type' => 'store-call', 'lid' => 'c2'],
            ]]]],
            ['type' => 'store-call', 'lid' => 'c1', 'attributes' => ['note' => 'for 701']],
            ['type' => 'store-call', 'lid' => 'c2', 'attributes' => ['note' => 'for new']],
        ];

        // Узел связи calls — над местом телефонов: существующий владелец среди них есть
        $phones = self::getPlan(relationships: $relationships, included: $included)->input;
        self::assertInstanceOf(EntityManualReplaceJoinNode::class, $phones);
        self::assertInstanceOf(EntityManualReplaceJoinNode::class, $phones->child);
        self::assertSame('calls', $phones->child->name);

        $this->execute(relationships: $relationships, included: $included);

        $new_phone = (int) $this->pdo->query("select id from store_phones where number = '555'")->fetchColumn();
        self::assertSame(
            [['phone_id' => 701, 'note' => 'for 701'], ['phone_id' => $new_phone, 'note' => 'for new']],
            $this->getRows('select phone_id, note from store_calls order by id'),
        );
        // Звонки читались и удалялись только у существующего телефона 701: у нового ни чтения, ни удаления
        self::assertSame(1, self::getQueryCount(prefix: 'delete', table: 'store_calls'));
        self::assertSame(1, self::getQueryCount(prefix: 'select', table: 'store_calls'));
    }

    /**
     * Все владельцы места новые — узел связи прежний, без запросов: ставится `WriteJoinNode`.
     */
    public function testListUnderOnlyNewOwnersKeepsThePlainJoin(): void
    {
        $phones = self::getPlan(relationships: ['phones' => ['data' => [
            ['type' => 'store-phone', 'id' => '701'],
            ['type' => 'store-phone', 'id' => '702'],
            ['type' => 'store-phone', 'lid' => 'p'],
        ]]], included: [
            ['type' => 'store-phone', 'lid' => 'p', 'attributes' => ['number' => '555'], 'relationships' => ['calls' => ['data' => [
                ['type' => 'store-call', 'lid' => 'c'],
            ]]]],
            ['type' => 'store-call', 'lid' => 'c', 'attributes' => ['note' => 'n']],
        ])->input;

        self::assertInstanceOf(EntityManualReplaceJoinNode::class, $phones);
        self::assertInstanceOf(WriteJoinNode::class, $phones->child);
    }

    /**
     * Список идентификаторов `{type, id}` для связи.
     *
     * @return array{data: list<array{type: string, id: string}>}
     */
    private static function getList(string $type, int ...$ids): array
    {
        return ['data' => array_map(
            static fn(int $id): array => ['type' => $type, 'id' => (string) $id],
            array_values($ids),
        )];
    }

    private static function getRoute(string $id): Schema
    {
        return DeclaredSchema::ofAddress(resource: StoreAccountResource::class, id: $id);
    }

    /**
     * `PATCH /store-accounts/{id}` с именем аккаунта и присланными связями.
     */
    private static function getStatement(array $relationships, array $included = [], string $id = '103'): UpdateOperation
    {
        return new UpdateDocumentParser()->parse(
            schema: self::getRoute(id: $id),
            document: [
                'data' => [
                    'type' => 'store-account',
                    'id' => $id,
                    'attributes' => ['name' => 'renamed'],
                    'relationships' => $relationships,
                ],
                'included' => $included,
            ],
        );
    }

    private static function getPlan(array $relationships, array $included = []): WriteRootNode
    {
        return new WritePlanner()->plan(
            resource: StoreAccountResource::class,
            statements: [self::getStatement(relationships: $relationships, included: $included)],
        );
    }

    /**
     * Весь путь: документ → дерево операций → план → исполнение.
     */
    private function execute(array $relationships, array $included = [], string $id = '103'): void
    {
        $statement = self::getStatement(relationships: $relationships, included: $included, id: $id);
        $builder = new WriterBuilder(
            pdo: $this->pdo,
            lock: false,
            container: new ArrayContainer(
                services: [
                    new StoreAccountResource(pdo: $this->pdo),
                    new StoreComponentResource(pdo: $this->pdo),
                    new StorePhoneResource(pdo: $this->pdo),
                    new StoreCallResource(pdo: $this->pdo),
                ],
            ),
        );
        $builder->getRoot(
            plan: new WritePlanner()->plan(resource: StoreAccountResource::class, statements: [$statement]),
            statements: [$statement],
        )->execute();
    }

    /**
     * Сколько выполнено запросов вида `prefix` к таблице `table`.
     */
    private static function getQueryCount(string $prefix, string $table): int
    {
        return \count(array_filter(
            RecordedStatement::$queries,
            static fn(string $query): bool => str_starts_with(strtolower(ltrim($query)), $prefix)
                && str_contains($query, $table),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRows(string $query): array
    {
        // `PDO::query()` метод `execute()` запроса не вызывает, поэтому запросы самого теста в счёт не идут
        return $this->pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }
}
