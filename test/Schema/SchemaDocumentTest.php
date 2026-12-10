<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Schema;

use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Example\Resource\LogResource;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\QuerySchemaChecker;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Plan\Select\ResourceNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Schema\Schema;
use Ggs\JsonApiEngine\Test\Parser\Write\Fixture\RequiredPumpResource;
use Ggs\JsonApiEngine\Test\Parser\Write\Fixture\RequiredStationResource;
use LogicException;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

/**
 * Схема адреса в разборе: документ записи может нести только связи, названные в узле схемы; неназванной связи на
 * адресе нет — ни прислать её, ни потребовать; цель связи-ссылки с `id` в схеме назначает адрес. При чтении —
 * `include`, фильтр наличия связи и поле-ссылка только по узлам схемы (`QuerySchemaChecker`), и планировщик глубже
 * схемы не уходит.
 *
 * Ресурс `station` объявляет две связи, обе обязательные при создании: ссылку `provider` и детей `pumps`.
 */
final class SchemaDocumentTest extends TestCase
{
    /**
     * Обе связи названы — документ с ними разобран, как без схемы раньше.
     */
    public function testNamedRelationshipsAreParsed(): void
    {
        $statements = new InsertDocumentParser()->parse(
            document: self::getPost(relationships: ['provider', 'pumps']),
            schema: self::getSchema(names: ['provider', 'pumps']),
        );

        self::assertSame(3, $statements[0]->references->getId('provider'));
        self::assertCount(1, $statements[0]->relationships['pumps']->children);
    }

    /**
     * Связь объявлена ресурсом, но схема адреса её не называет: прислать её нельзя.
     */
    public function testRelationshipOutsideTheSchemaIsRejected(): void
    {
        try {
            new InsertDocumentParser()->parse(
                document: self::getPost(relationships: ['provider', 'pumps']),
                schema: self::getSchema(names: ['provider']),
            );
            self::fail('The document must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('relationship pumps of station is not in the schema of this address', $exception->getMessage());
            self::assertSame('/data/relationships/pumps', $exception->pointer);
            self::assertSame('400', $exception->status);
        }
    }

    /**
     * Связь, которой у ресурса нет вовсе, — прежний отказ, схема тут ни при чём.
     */
    public function testUnknownRelationshipKeepsItsMessage(): void
    {
        $document = self::getPost(relationships: ['provider', 'pumps']);
        $document['data']['relationships']['owner'] = ['data' => null];

        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('unknown relationship owner of station');
        new InsertDocumentParser()->parse(
            document: $document,
            schema: self::getSchema(names: ['provider', 'pumps']),
        );
    }

    /**
     * `required` связи, не названной в схеме, не действует: на этом адресе её нет.
     */
    public function testRequiredOfUnnamedRelationshipDoesNotApply(): void
    {
        $statements = new InsertDocumentParser()->parse(
            document: self::getPost(relationships: []),
            schema: self::getSchema(names: []),
        );

        self::assertTrue($statements[0]->references->isEmpty());
        self::assertSame([], $statements[0]->relationships);
    }

    /**
     * Названная связь остаётся обязательной — `required` берётся из ресурса.
     */
    public function testRequiredOfNamedRelationshipApplies(): void
    {
        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('relationship pumps of station is required');
        new InsertDocumentParser()->parse(
            document: self::getPost(relationships: ['provider']),
            schema: self::getSchema(names: ['provider', 'pumps']),
        );
    }

    /**
     * Узел схемы с `id` у связи-ссылки: цель назначил адрес — в операции она ссылка, хотя клиент её не присылал, и
     * требование `required` этим выполнено.
     */
    public function testIdInTheSchemaSetsTheReference(): void
    {
        $statements = new InsertDocumentParser()->parse(
            document: self::getPost(relationships: []),
            schema: self::getSchema(names: ['provider'], provider_id: 7),
        );

        self::assertSame(7, $statements[0]->references->getId('provider'));
    }

    public function testRelationshipSetByTheAddressCanNotBeSent(): void
    {
        try {
            new InsertDocumentParser()->parse(
                document: self::getPost(relationships: ['provider']),
                schema: self::getSchema(names: ['provider'], provider_id: 7),
            );
            self::fail('The document must be rejected');
        } catch (InvalidDocumentException $exception) {
            self::assertSame('relationship provider of station is set by the address', $exception->getMessage());
            self::assertSame('/data/relationships/provider', $exception->pointer);
        }
    }

    /**
     * `id` у связи по владению под запрошенным ресурсом — ошибка схемы: назначить можно только цель ссылки.
     */
    public function testIdOfAnOwnedRelationshipIsASchemaError(): void
    {
        $schema = new Schema(
            resource: RequiredStationResource::class,
            relationships: [
                'pumps' => new Schema(
                    resource: RequiredPumpResource::class,
                    id: 5,
                ),
            ],
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not a foreign key relationship');
        new InsertDocumentParser()->parse(
            document: self::getPost(relationships: []),
            schema: $schema,
        );
    }

    /**
     * Изменение: связи документа — пути запрошенного узла (последнего узла с `id`).
     */
    public function testUpdateTakesThePathsOfTheRequestedNode(): void
    {
        $document = ['data' => [
            'type' => 'station',
            'id' => '1',
            'attributes' => ['status' => 'ACTIVE'],
            'relationships' => ['provider' => ['data' => ['type' => 'provider', 'id' => '4']]],
        ]];

        $statement = new UpdateDocumentParser()->parse(
            document: $document,
            schema: self::getSchema(names: ['provider'], id: 1),
        );
        self::assertSame(4, $statement->references->getId('provider'));

        $this->expectException(InvalidDocumentException::class);
        $this->expectExceptionMessage('relationship provider of station is not in the schema of this address');
        new UpdateDocumentParser()->parse(
            document: $document,
            schema: self::getSchema(names: [], id: 1),
        );
    }

    /**
     * Чтение: `include` идёт только по путям схемы от запрошенного узла.
     */
    #[DoesNotPerformAssertions]
    public function testIncludeInsideTheSchemaPasses(): void
    {
        new QuerySchemaChecker()->check(
            query_request: new QueryRequest(
                include: 'domains.logs,domains',
            ),
            resource: CertificateResource::class,
            schema: self::getCertificateSchema(),
        );
        // Та же схема как коллекция: запрошены домены сертификата 1, путь начинается от них
        new QuerySchemaChecker()->check(
            query_request: new QueryRequest(
                include: 'logs',
            ),
            resource: DomainResource::class,
            schema: self::getCertificateSchema(),
        );
        // Связи нет у ресурса вовсе — это скажет QueryParser
        new QuerySchemaChecker()->check(
            query_request: new QueryRequest(
                include: 'unknown',
            ),
            resource: CertificateResource::class,
            schema: self::getCertificateSchema(),
        );
    }

    public function testIncludeOutsideTheSchemaIsRejected(): void
    {
        try {
            new QuerySchemaChecker()->check(
                query_request: new QueryRequest(
                    include: 'domains,provider',
                ),
                resource: CertificateResource::class,
                schema: self::getCertificateSchema(),
            );
            self::fail('The query must be rejected');
        } catch (InvalidQueryException $exception) {
            self::assertSame('include provider: relationship provider of certificate is not in the schema of this address', $exception->getMessage());
            self::assertSame('include', $exception->parameter);
        }
    }

    /**
     * `fields`: связь-ссылка запрашивается как поле — и тоже должна быть названа в схеме.
     */
    public function testReferenceFieldOutsideTheSchemaIsRejected(): void
    {
        try {
            new QuerySchemaChecker()->check(
                query_request: new QueryRequest(
                    fields: ['certificate' => 'code,provider'],
                ),
                resource: CertificateResource::class,
                schema: self::getCertificateSchema(),
            );
            self::fail('The query must be rejected');
        } catch (InvalidQueryException $exception) {
            self::assertSame('fields provider: relationship provider of certificate is not in the schema of this address', $exception->getMessage());
            self::assertSame('fields[certificate]', $exception->parameter);
        }
    }

    /**
     * Фильтр по наличию связи идёт по тем же узлам схемы, что и `include`.
     */
    public function testExistsFilterOutsideTheSchemaIsRejected(): void
    {
        try {
            new QuerySchemaChecker()->check(
                query_request: new QueryRequest(
                    filter: ['detail' => ['exists' => 'true']],
                ),
                resource: CertificateResource::class,
                schema: self::getCertificateSchema(),
            );
            self::fail('The query must be rejected');
        } catch (InvalidQueryException $exception) {
            self::assertSame('filter detail: relationship detail of certificate is not in the schema of this address', $exception->getMessage());
            self::assertSame('filter[detail]', $exception->parameter);
        }
    }

    /**
     * Планировщик глубже схемы не уходит и без сверки: подключённая связь, которой в схеме нет, — ошибка программы.
     */
    public function testPlannerDoesNotGoDeeperThanTheSchema(): void
    {
        // Схема называет домены сертификата, но не их журнал
        $schema = new Schema(
            resource: CertificateResource::class,
            relationships: [
                'domains' => new Schema(
                    resource: DomainResource::class,
                ),
            ],
            id: 1,
        );
        $tree = new QueryParser()->parse(
            resource: CertificateResource::class,
            query_request: new QueryRequest(
                include: 'domains.logs',
            ),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(DomainResource::class . '::logs, which is not in the schema of this address');
        new SelectPlanner()->plan(tree: $tree, schema: $schema);
    }

    /**
     * Ссылка по внешнему ключу, которой нет в схеме, из полей ресурса убирается: `QueryParser` кладёт `provider` в
     * поля сертификата по умолчанию, со схемой без него план его не несёт. Названная ссылка остаётся.
     */
    public function testReferenceOutsideTheSchemaIsNotRead(): void
    {
        $tree = new QueryParser()->parse(resource: CertificateResource::class, query_request: new QueryRequest());
        self::assertContains('provider', $tree['fields']);

        $plan = new SelectPlanner()->plan(tree: $tree, schema: self::getCertificateSchema())['nodes'];
        self::assertInstanceOf(ResourceNode::class, $plan);
        self::assertNotContains('provider', $plan->fields);
        self::assertContains('code', $plan->fields);

        $named = new Schema(
            resource: CertificateResource::class,
            relationships: [
                'provider' => new Schema(
                    resource: ProviderResource::class,
                ),
            ],
        );
        $plan = new SelectPlanner()->plan(tree: $tree, schema: $named)['nodes'];
        self::assertInstanceOf(ResourceNode::class, $plan);
        self::assertContains('provider', $plan->fields);
    }

    /**
     * Схема `station` с названными связями.
     *
     * @param list<'provider'|'pumps'> $names
     */
    private static function getSchema(array $names, ?int $id = null, ?int $provider_id = null): Schema
    {
        $relationships = [];
        if (\in_array('provider', $names, true)) {
            $relationships['provider'] = new Schema(
                resource: ProviderResource::class,
                id: $provider_id,
            );
        }
        if (\in_array('pumps', $names, true)) {
            $relationships['pumps'] = new Schema(
                resource: RequiredPumpResource::class,
            );
        }

        return new Schema(
            resource: RequiredStationResource::class,
            relationships: $relationships,
            id: $id,
        );
    }

    /**
     * Сертификат 1 → `domains` → `logs`; `provider` не назван.
     */
    private static function getCertificateSchema(): Schema
    {
        return new Schema(
            resource: CertificateResource::class,
            relationships: [
                'domains' => new Schema(
                    resource: DomainResource::class,
                    relationships: [
                        'logs' => new Schema(
                            resource: LogResource::class,
                        ),
                    ],
                ),
            ],
            id: 1,
        );
    }

    /**
     * Документ `POST /stations` с названными связями.
     *
     * @param list<'provider'|'pumps'> $relationships
     * @return array<string, mixed>
     */
    private static function getPost(array $relationships): array
    {
        $sent = [];
        $included = [];
        if (\in_array('provider', $relationships, true)) {
            $sent['provider'] = ['data' => ['type' => 'provider', 'id' => '3']];
        }
        if (\in_array('pumps', $relationships, true)) {
            $sent['pumps'] = ['data' => [['type' => 'pump', 'lid' => 'p1']]];
            $included[] = ['type' => 'pump', 'lid' => 'p1', 'attributes' => ['name' => 'Pump 1']];
        }

        return [
            'data' => [
                'type' => 'station',
                'attributes' => ['code' => 'ST-1', 'status' => 'ACTIVE', 'currency' => 'EUR'],
                ...($sent === [] ? [] : ['relationships' => $sent]),
            ],
            ...($included === [] ? [] : ['included' => $included]),
        ];
    }
}
