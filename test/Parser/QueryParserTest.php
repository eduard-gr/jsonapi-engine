<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\EntityScanNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Test\Parser\Fixture\OptionalColumnEntity;
use Ggs\JsonApiEngine\Test\Parser\Fixture\OptionalNominalResource;
use Ggs\JsonApiEngine\Test\Parser\Fixture\OptionalPrimaryResource;
use Ggs\JsonApiEngine\Test\Plan\Select\Fixture\KeyedCertificateResource;
use LogicException;
use PHPUnit\Framework\TestCase;
use sad_spirit\pg_builder\SqlBuilderWalker;

require_once __DIR__ . '/../../example/db/connection.php';

/**
 * Оператор фильтра `in`: значение в дереве — список, пустой список — ошибка клиента (400); остальные объявленные
 * операторы принимаются как раньше.
 *
 * Набор полей по умолчанию: без `fields` клиент получает публичные атрибуты ресурса, кроме объявленных `OPTIONAL`;
 * такой атрибут отдаётся, только если назван в `fields`, а без запроса не читается и из базы.
 */
final class QueryParserTest extends TestCase
{
    public function testInOperatorGivesListOfValues(): void
    {
        $tree = new QueryParser()->parse(
            resource: KeyedCertificateResource::class,
            query_request: new QueryRequest(
                filter: ['key_algorithm' => ['in' => ['RSA', 'EC']]],
            ),
        );
        self::assertSame(
            [['type' => 'comparison', 'attribute' => 'key_algorithm', 'operator' => 'in', 'value' => ['RSA', 'EC']]],
            $tree['filters'],
        );
    }

    public function testInOperatorWithEmptyListIsRejected(): void
    {
        $this->expectException(InvalidQueryException::class);
        new QueryParser()->parse(
            resource: KeyedCertificateResource::class,
            query_request: new QueryRequest(
                filter: ['key_algorithm' => ['in' => []]],
            ),
        );
    }

    public function testOtherDeclaredOperatorIsAccepted(): void
    {
        $tree = new QueryParser()->parse(
            resource: KeyedCertificateResource::class,
            query_request: new QueryRequest(
                filter: ['key_algorithm' => 'RSA'],
            ),
        );

        self::assertSame([['type' => 'comparison', 'attribute' => 'key_algorithm', 'operator' => 'eq', 'value' => 'RSA']], $tree['filters']);
    }

    public function testOptionalAttributeIsNotInDefaultFields(): void
    {
        self::assertSame(['code', 'status', 'nominal'], OptionalNominalResource::getPublicAttributes());
        self::assertSame(['code', 'status'], OptionalNominalResource::getDefaultAttributes());
        OptionalNominalResource::validate();

        $tree = new QueryParser()->parse(resource: OptionalNominalResource::class, query_request: new QueryRequest());
        self::assertSame(['code', 'status'], $tree['fields']);

        // Колонка атрибута «только по запросу» в запрос не попадает
        $plan = new SelectPlanner()->plan(tree: $tree)['sql'];
        self::assertInstanceOf(EntityScanNode::class, $plan);
        self::assertStringNotContainsString('nominal', $plan->select->dispatch(new SqlBuilderWalker()));

        $document = self::getDocument(query_request: new QueryRequest());
        self::assertSame(['code', 'status'], array_keys($document['data'][0]['attributes']));
    }

    public function testOptionalAttributeIsReturnedWhenRequested(): void
    {
        $tree = new QueryParser()->parse(
            resource: OptionalNominalResource::class,
            query_request: new QueryRequest(
                fields: ['certificate' => 'code,nominal'],
            ),
        );
        self::assertSame(['code', 'nominal'], $tree['fields']);

        $document = self::getDocument(query_request: new QueryRequest(
            fields: ['certificate' => 'code,nominal'],
        ));
        self::assertSame(['code', 'nominal'], array_keys($document['data'][0]['attributes']));
    }

    public function testOptionalIsAnAttributeModeOnly(): void
    {
        try {
            OptionalPrimaryResource::validate();
            self::fail('OPTIONAL primary key must be rejected');
        } catch (LogicException $exception) {
            self::assertStringContainsString('PRIMARY attribute can not be OPTIONAL', $exception->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('mode must be a mask of READ and WRITE');
        OptionalColumnEntity::validate();
    }

    /**
     * @return array{data: list<array{attributes: array<string, mixed>}>}
     */
    private static function getDocument(QueryRequest $query_request): array
    {
        $plan = new SelectPlanner()->plan(
            tree: new QueryParser()->parse(resource: OptionalNominalResource::class, query_request: $query_request),
        )['sql'];
        $builder = new ReaderBuilder(
            pdo: getPDO(),
            container: new ArrayContainer(
                services: [new OptionalNominalResource()],
            ),
        );

        return json_decode((string) json_encode($builder->execute(plan: $plan)), true);
    }
}
