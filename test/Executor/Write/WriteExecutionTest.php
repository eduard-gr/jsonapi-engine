<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Container\ExampleResources;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\CertificateWithDetailResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Executor\Exception\WriteConstraintException;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Write\EntityRouteParentWriter;
use Ggs\JsonApiEngine\Executor\Write\EntityReplaceJoinWriter;
use Ggs\JsonApiEngine\Executor\Write\WriteLinkedKeyWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../example/db/connection.php';

/**
 * Запись целиком на SQLite базе example/db (каждый тест — в транзакции с откатом): документ → `WriteDocumentParser` →
 * `WritePlanner` → `WriterBuilder` → строки в базе. PATCH (обе таблицы модели, замена to-one, частичное изменение и
 * полная замена to-many, отсутствующая строка необязательной таблицы), POST (дерево, вложенный маршрут), DELETE
 * (каскад базы), 404 при выполнении, нарушение ограничения базы (внешний ключ, уникальность, `NOT NULL`).
 *
 * Сертификат 1 в базе примера: номинал 1000, детали, доставка EMAIL, домены 1–3; домен 4 — другого сертификата.
 */
final class WriteExecutionTest extends TestCase
{
    private PDO $pdo;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = getPDO();
        $this->pdo->beginTransaction();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->pdo->rollBack();
    }

    public function testPatchWritesBothTablesAndRelationships(): void
    {
        $keys = $this->patch(data: [
            'attributes' => ['nominal' => '2500.00', 'buyer_email' => 'new@t.test', 'recipient_name' => null],
            'relationships' => [
                'delivery' => ['data' => ['type' => 'delivery', 'lid' => 'del1']],
                // список — полный состав связи: домен 1 оставлен, 3 изменён, d1 новый; домен 2 не назван — удаляется
                'domains' => ['data' => [
                    ['type' => 'domain', 'id' => '1'],
                    ['type' => 'domain', 'id' => '3'],
                    ['type' => 'domain', 'lid' => 'd1'],
                ]],
            ],
        ], included: [
            ['type' => 'domain', 'id' => '3', 'attributes' => ['is_primary' => true]],
            // имя удалённого домена 2: удаления идут раньше вставок, уникальное значение уже свободно
            ['type' => 'domain', 'lid' => 'd1', 'attributes' => ['domain_name' => 'www.green1.net']],
            ['type' => 'delivery', 'lid' => 'del1', 'attributes' => ['delivery_channel' => 'SMS']],
        ]);

        self::assertSame(
            ['nominal' => '2500.00', 'id' => 1, 'buyer_email' => 'new@t.test', 'recipient_name' => null, 'certificate_id' => 1],
            $keys,
        );
        self::assertSame(
            [['nominal' => 2500, 'buyer_email' => 'new@t.test', 'recipient_name' => null]],
            $this->getRows(
                'select c.nominal, d.buyer_email, d.recipient_name from certificates c
                 join certificate_details d on d.certificate_id = c.id where c.id = 1',
            ),
        );
        self::assertSame(
            [['delivery_channel' => 'SMS', 'external_provider_id' => null]],
            $this->getRows('select delivery_channel, external_provider_id from certificate_delivery_meta where certificate_id = 1'),
        );
        // домен 1 назван без данных — остался как был
        self::assertSame(
            [['domain_name' => 'green1.net', 'is_primary' => 1], ['domain_name' => 'cdn.green1.net', 'is_primary' => 1], ['domain_name' => 'www.green1.net', 'is_primary' => 0]],
            $this->getRows('select domain_name, is_primary from domains where certificate_id = 1 order by id'),
        );
        self::assertSame([], $this->getRows('select id from domains where id = 2'));
    }

    public function testUnchangedValuesAreFoundButNotRewritten(): void
    {
        $keys = $this->patch(data: ['attributes' => ['nominal' => '1000.00', 'buyer_email' => 'buyer1@example.com']]);

        // UPDATE … IS DISTINCT FROM ничего не вернул, строки нашёл SELECT: это не 404
        self::assertSame(1, $keys['id']);
        self::assertSame(1, $keys['certificate_id']);
    }

    public function testMissingOptionalRowIsInsertedOnlyWithValues(): void
    {
        $this->pdo->exec("insert into certificates (provider_id, code, nominal) values (1, 'NO-DETAIL', '1.00')");
        $id = (string) $this->pdo->lastInsertId();
        $details = "select buyer_email, greeting_text from certificate_details where certificate_id = {$id}";

        // все присланные значения NULL — вставлять нечего
        $keys = $this->patch(data: ['attributes' => ['recipient_name' => null]], id: $id);
        self::assertSame(['id' => (int) $id], $keys);
        self::assertSame([], $this->getRows($details));

        $this->patch(data: ['attributes' => ['buyer_email' => 'first@t.test', 'greeting_text' => 'Hello']], id: $id);
        self::assertSame([['buyer_email' => 'first@t.test', 'greeting_text' => 'Hello']], $this->getRows($details));
    }

    public function testFullReplacementDeletesUnlistedChildren(): void
    {
        $this->patch(data: ['relationships' => ['domains' => ['data' => [
            ['type' => 'domain', 'id' => '1'],
            ['type' => 'domain', 'id' => '3'],
        ]]]]);

        self::assertSame([['id' => 1], ['id' => 3]], $this->getRows('select id from domains where certificate_id = 1 order by id'));
    }

    public function testReplacementByEmptyDeletesAllChildren(): void
    {
        $this->patch(data: ['relationships' => ['delivery' => ['data' => null], 'domains' => ['data' => []]]]);

        self::assertSame([], $this->getRows('select id from domains where certificate_id = 1'));
        self::assertSame([], $this->getRows('select certificate_id from certificate_delivery_meta where certificate_id = 1'));
    }

    public function testForeignChildIsNotFound(): void
    {
        try {
            // домен 4 принадлежит другому сертификату: изменить его через сертификат 1 нельзя
            $this->patch(
                data: ['relationships' => ['domains' => ['data' => [
                    ['type' => 'domain', 'id' => '1'],
                    ['type' => 'domain', 'id' => '2'],
                    ['type' => 'domain', 'id' => '3'],
                    ['type' => 'domain', 'id' => '4'],
                ]]]],
                included: [['type' => 'domain', 'id' => '4', 'attributes' => ['is_primary' => true]]],
            );
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame(['type' => 'domain', 'id' => '4'], $exception->toError()['meta']);
            self::assertSame('404', $exception->toError()['status']);
        }
        // домен другого сертификата не тронут
        self::assertSame(
            [['certificate_id' => 2, 'is_primary' => 1]],
            $this->getRows('select certificate_id, is_primary from domains where id = 4'),
        );
    }

    /**
     * Ресурсы, которые только названы (`KeepOperation`), своего запроса не получают: их принадлежность проверяет узел
     * связи одним чтением детей владельца, а места детей в дереве нет вовсе.
     */
    public function testKeptChildrenNeedNoChildPlace(): void
    {
        $statement = new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'certificate', 'id' => '1', 'relationships' => ['domains' => ['data' => [
                ['type' => 'domain', 'id' => '1'],
                ['type' => 'domain', 'id' => '2'],
                ['type' => 'domain', 'id' => '3'],
            ]]]]],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
        );
        $plan = new WritePlanner()->plan(resource: CertificateWithDetailResource::class, statements: [$statement]);
        $builder = new WriterBuilder(pdo: $this->pdo, lock: false, container: new ArrayContainer(services: ExampleResources::getAll()));

        $join = $builder->build(plan: $plan->input)->explain();
        self::assertSame(EntityReplaceJoinWriter::class, $join['node']);
        self::assertSame(DomainResource::class, $join['resource']);
        self::assertNull($join['child']);

        $before = $this->getRows('select * from domains where certificate_id = 1 order by id');
        $builder->getRoot(plan: $plan, statements: [$statement])->execute();
        self::assertSame($before, $this->getRows('select * from domains where certificate_id = 1 order by id'));
    }

    public function testKeptForeignChildIsNotFound(): void
    {
        try {
            // домен 4 принадлежит другому сертификату
            $this->patch(data: ['relationships' => ['domains' => ['data' => [
                ['type' => 'domain', 'id' => '4'],
            ]]]]);
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame(['type' => 'domain', 'id' => '4'], $exception->toError()['meta']);
            self::assertSame('404', $exception->toError()['status']);
        }
        // отказ пришёл до удаления: неназванные домены сертификата 1 на месте
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $this->getRows('select id from domains where certificate_id = 1 order by id'));
    }

    /**
     * У доставки первичный ключ — колонка связи с сертификатом: доставка с чужим id под сертификатом 1 — 404 от
     * сторожа ветви, без запроса; чужая строка не тронута.
     */
    public function testLinkedKeyOfAnotherParentIsNotFound(): void
    {
        $document = [
            'data' => ['type' => 'certificate', 'id' => '1', 'relationships' => [
                'delivery' => ['data' => ['type' => 'delivery', 'id' => '2']],
            ]],
            'included' => [['type' => 'delivery', 'id' => '2', 'attributes' => ['delivery_channel' => 'SMS']]],
        ];
        $statement = new UpdateDocumentParser()->parse(document: $document, route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]));
        $plan = new WritePlanner()->plan(resource: CertificateWithDetailResource::class, statements: [$statement]);
        $builder = new WriterBuilder(pdo: $this->pdo, lock: false, container: new ArrayContainer(services: ExampleResources::getAll()));

        $branch = $builder->build(plan: $plan->input)->explain()['child']['update'];
        self::assertSame(WriteLinkedKeyWriter::class, $branch['node']);
        self::assertSame('certificate_id', $branch['key']);

        $before = $this->getRows('select * from certificate_delivery_meta where certificate_id = 2');
        try {
            $builder->getRoot(plan: $plan, statements: [$statement])->execute();
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame(['type' => 'delivery', 'id' => '2'], $exception->toError()['meta']);
        }
        self::assertSame($before, $this->getRows('select * from certificate_delivery_meta where certificate_id = 2'));
    }

    public function testLinkedKeyOfOwnParentIsUpdated(): void
    {
        $this->patch(
            data: ['relationships' => ['delivery' => ['data' => ['type' => 'delivery', 'id' => '1']]]],
            included: [['type' => 'delivery', 'id' => '1', 'attributes' => ['delivery_channel' => 'SMS']]],
        );

        self::assertSame(
            [['delivery_channel' => 'SMS']],
            $this->getRows('select delivery_channel from certificate_delivery_meta where certificate_id = 1'),
        );
    }

    public function testPostInsertsTree(): void
    {
        $statements = new InsertDocumentParser()->parse(route: RoutePath::ofCollection(segments: [new RouteSegment(resource: CertificateWithDetailResource::class)]), document: [
            'data' => [
                'type' => 'certificate',
                'attributes' => ['code' => 'W-1', 'nominal' => '10.00', 'buyer_email' => 'b@t.test'],
                'relationships' => [
                    'provider' => ['data' => ['type' => 'provider', 'id' => '2']],
                    'delivery' => ['data' => ['type' => 'delivery', 'lid' => 'del1']],
                    'domains' => ['data' => [['type' => 'domain', 'lid' => 'd1'], ['type' => 'domain', 'lid' => 'd2']]],
                ],
            ],
            'included' => [
                ['type' => 'delivery', 'lid' => 'del1', 'attributes' => ['delivery_channel' => 'EMAIL']],
                ['type' => 'domain', 'lid' => 'd1', 'attributes' => ['domain_name' => 'w1.test']],
                ['type' => 'domain', 'lid' => 'd2', 'attributes' => ['domain_name' => 'w2.test']],
            ],
        ]);
        $keys = $this->execute(resource: CertificateWithDetailResource::class, statements: $statements);

        self::assertCount(1, $keys);
        $id = $keys[0]['id'];
        self::assertSame(
            [['provider_id' => 2, 'code' => 'W-1', 'status' => 'ACTIVE']],
            $this->getRows("select provider_id, code, status from certificates where id = {$id}"),
        );
        self::assertSame(
            [['buyer_email' => 'b@t.test']],
            $this->getRows("select buyer_email from certificate_details where certificate_id = {$id}"),
        );
        self::assertSame(
            [['delivery_channel' => 'EMAIL']],
            $this->getRows("select delivery_channel from certificate_delivery_meta where certificate_id = {$id}"),
        );
        self::assertSame(
            [['domain_name' => 'w1.test'], ['domain_name' => 'w2.test']],
            $this->getRows("select domain_name from domains where certificate_id = {$id} order by id"),
        );
    }

    public function testNestedRouteLinksEveryRootAndChecksParentOnce(): void
    {
        // POST /certificates/3/domains: certificate_id — из маршрута, не из документа
        $statements = new InsertDocumentParser()->parse(route: RoutePath::ofCollection(segments: [new RouteSegment(resource: DomainResource::class)]), document: ['data' => [
            ['type' => 'domain', 'lid' => 'd1', 'attributes' => ['domain_name' => 'r1.test']],
            ['type' => 'domain', 'lid' => 'd2', 'attributes' => ['domain_name' => 'r2.test']],
        ]]);
        $builder = new WriterBuilder(pdo: $this->pdo, lock: false, container: new ArrayContainer(services: ExampleResources::getAll()));

        $writer = $builder->getRoot(plan: self::getDomainsPlan(statements: $statements, certificate_id: 3), statements: $statements);
        self::assertSame(EntityRouteParentWriter::class, $writer->explain()['route']['node']);
        self::assertSame([3, 3], array_column($writer->execute(), 'certificate_id'));
        self::assertSame(
            [['certificate_id' => 3], ['certificate_id' => 3]],
            $this->getRows("select certificate_id from domains where domain_name in ('r1.test', 'r2.test') order by id"),
        );

        // родителя нет: 404 до первой вставки
        try {
            $builder->getRoot(plan: self::getDomainsPlan(statements: $statements, certificate_id: 999), statements: $statements)->execute();
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame(['type' => 'certificate', 'id' => '999'], $exception->toError()['meta']);
        }
        self::assertSame([], $this->getRows('select id from domains where certificate_id = 999'));
    }


    public function testDeleteRemovesRowAndDatabaseCascades(): void
    {
        $statement = new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]));
        $keys = $this->execute(resource: CertificateWithDetailResource::class, statements: [$statement]);

        self::assertSame([['id' => 1]], $keys);
        self::assertSame([], $this->getRows('select id from certificates where id = 1'));
        self::assertSame([], $this->getRows('select certificate_id from certificate_details where certificate_id = 1'));
        self::assertSame([], $this->getRows('select id from domains where certificate_id = 1'));
    }

    public function testDeleteOfMissingResourceIsNotFound(): void
    {
        $statement = new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '999')]));

        $this->expectException(WriteNotFoundException::class);
        $this->execute(resource: CertificateWithDetailResource::class, statements: [$statement]);
    }

    public function testUpdateToMissingForeignKeyTargetIsNotFound(): void
    {
        try {
            $this->patch(data: ['relationships' => ['provider' => ['data' => ['type' => 'provider', 'id' => '999999']]]]);
            self::fail('a missing provider must be rejected');
        } catch (WriteConstraintException $exception) {
            self::assertSame(
                [
                    'status' => '404',
                    'title' => 'Related resource not found',
                    'detail' => 'a related resource does not exist',
                    'meta' => ['type' => 'certificate', 'id' => '1'],
                ],
                $exception->toError(),
            );
            self::assertInstanceOf(\PDOException::class, $exception->getPrevious());
        }
    }

    public function testInsertWithMissingForeignKeyTargetIsNotFound(): void
    {
        $statements = new InsertDocumentParser()->parse(route: RoutePath::ofCollection(segments: [new RouteSegment(resource: CertificateWithDetailResource::class)]), document: [
            'data' => [
                'type' => 'certificate',
                'lid' => 'c1',
                'attributes' => ['code' => 'W-2', 'nominal' => '10.00', 'buyer_email' => 'b@t.test'],
                'relationships' => ['provider' => ['data' => ['type' => 'provider', 'id' => '999999']]],
            ],
        ]);

        try {
            $this->execute(resource: CertificateWithDetailResource::class, statements: $statements);
            self::fail('a missing provider must be rejected');
        } catch (WriteConstraintException $exception) {
            self::assertSame(WriteConstraintException::FOREIGN_KEY, $exception->constraint);
            self::assertSame('404', $exception->status);
            self::assertSame(['type' => 'certificate', 'lid' => 'c1'], $exception->toError()['meta']);
        }
    }

    public function testDeleteOfReferencedResourceIsConflict(): void
    {
        // Таблица, которая ссылается на сертификат без каскада (DDL в SQLite откатывается вместе с транзакцией теста)
        $this->pdo->exec('create table certificate_audit (certificate_id integer not null references certificates(id))');
        $this->pdo->exec('insert into certificate_audit (certificate_id) values (1)');
        $statement = new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]));

        try {
            $this->execute(resource: CertificateWithDetailResource::class, statements: [$statement]);
            self::fail('a referenced certificate must not be deleted');
        } catch (WriteConstraintException $exception) {
            self::assertSame(
                [
                    'status' => '409',
                    'title' => 'Conflict',
                    'detail' => 'the resource is still referenced by another resource',
                    'meta' => ['type' => 'certificate', 'id' => '1'],
                ],
                $exception->toError(),
            );
        }
    }

    public function testTakenUniqueValueIsConflict(): void
    {
        try {
            $this->patch(
                data: ['relationships' => ['domains' => ['data' => [
                    ['type' => 'domain', 'id' => '1'],
                    ['type' => 'domain', 'id' => '2'],
                    ['type' => 'domain', 'id' => '3'],
                ]]]],
                // имя домена 1
                included: [['type' => 'domain', 'id' => '2', 'attributes' => ['domain_name' => 'green1.net']]],
            );
            self::fail('a taken domain name must be rejected');
        } catch (WriteConstraintException $exception) {
            self::assertSame(WriteConstraintException::UNIQUE, $exception->constraint);
            self::assertSame(
                [
                    'status' => '409',
                    'title' => 'Conflict',
                    'detail' => 'a resource with the same unique value already exists',
                    'meta' => ['type' => 'domain', 'id' => '2'],
                ],
                $exception->toError(),
            );
        }
    }

    public function testMissingNotNullValueIsBadRequest(): void
    {
        try {
            // у нового домена нет имени: атрибут не объявлен обязательным, а колонка — NOT NULL без значения по умолчанию
            $this->patch(
                data: ['relationships' => ['domains' => ['data' => [
                    ['type' => 'domain', 'id' => '1'],
                    ['type' => 'domain', 'id' => '2'],
                    ['type' => 'domain', 'id' => '3'],
                    ['type' => 'domain', 'lid' => 'd1'],
                ]]]],
                included: [['type' => 'domain', 'lid' => 'd1', 'attributes' => ['is_primary' => false]]],
            );
            self::fail('a domain without a name must be rejected');
        } catch (WriteConstraintException $exception) {
            self::assertSame(WriteConstraintException::NOT_NULL, $exception->constraint);
            self::assertSame(
                [
                    'status' => '400',
                    'title' => 'Missing value',
                    'detail' => 'a value that the resource can not be stored without is missing',
                    'meta' => ['type' => 'domain', 'lid' => 'd1'],
                ],
                $exception->toError(),
            );
        }
    }

    public function testOtherDatabaseErrorsStayAsTheyAre(): void
    {
        // Не нарушение ограничения (таблицы нет): исключение PDO как есть
        try {
            $this->pdo->exec('select * from no_such_table');
            self::fail('the query must fail');
        } catch (\PDOException $exception) {
            self::assertNull(WriteConstraintException::of(exception: $exception, is_delete: false));
        }
    }

    /**
     * `PATCH /certificates/{id}` над `CertificateWithDetailResource`.
     *
     * @return array<string, mixed> ключи корня
     */
    private function patch(array $data, array $included = [], string $id = '1'): array
    {
        $statement = new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'certificate', 'id' => $id, ...$data], 'included' => $included],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: $id)]),
        );

        return $this->execute(resource: CertificateWithDetailResource::class, statements: [$statement])[0];
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @param list<WriteOperation>   $statements
     * @return list<array<string, mixed>> ключи корней
     */
    private function execute(string $resource, array $statements): array
    {
        $plan = new WritePlanner()->plan(resource: $resource, statements: $statements);

        return new WriterBuilder(pdo: $this->pdo, lock: false, container: new ArrayContainer(services: ExampleResources::getAll()))->getRoot(plan: $plan, statements: $statements)->execute();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRows(string $sql): array
    {
        /** @var list<array<string, mixed>> */
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * План `POST /certificates/{certificate_id}/domains`.
     *
     * @param list<WriteOperation> $statements
     */
    private static function getDomainsPlan(array $statements, int $certificate_id): WriteRootNode
    {
        return new WritePlanner()->plan(
            resource: DomainResource::class,
            statements: $statements,
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: CertificateResource::class,
                        id: $certificate_id,
                    ),
                    new RouteSegment(
                        resource: DomainResource::class,
                    ),
                ],
            ),
        );
    }
}
