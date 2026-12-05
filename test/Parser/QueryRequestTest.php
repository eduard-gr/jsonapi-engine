<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser;

use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetTagResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Параметры запроса объектом (`QueryRequest`): конструктор разбирает сырые значения параметров адреса и отвергает
 * значение не той формы с именем параметра; объект как вход `QueryParser`.
 */
final class QueryRequestTest extends TestCase
{
    public function testConstructorParsesRawValues(): void
    {
        $query_request = new QueryRequest(
            include: 'provider, detail,,domains.logs',
            fields: ['domain' => 'domain_name, is_primary', 'log' => ''],
            filter: [
                'status' => 'ACTIVE',
                'created_at' => ['gte' => '2026-01-01', 'lt' => '2027-01-01'],
                'id' => ['in' => '12,15'],
                'code' => ['in' => ['a,b', 'c']],
            ],
            sort: '-created_at, domains.domain_name',
        );

        self::assertSame(['provider', 'detail', 'domains.logs'], $query_request->include);
        self::assertSame(['domain' => ['domain_name', 'is_primary'], 'log' => []], $query_request->fields);
        self::assertSame(
            [
                'status' => ['eq' => 'ACTIVE'],
                'created_at' => ['gte' => '2026-01-01', 'lt' => '2027-01-01'],
                'id' => ['in' => ['12', '15']],
                // список массивом не режется: запятая может быть частью значения
                'code' => ['in' => ['a,b', 'c']],
            ],
            $query_request->filter,
        );
        self::assertSame(['-created_at', 'domains.domain_name'], $query_request->sort);
    }

    public function testNoValuesGiveEmptyRequest(): void
    {
        $query_request = new QueryRequest();

        self::assertSame([], $query_request->include);
        self::assertSame([], $query_request->fields);
        self::assertSame([], $query_request->filter);
        self::assertSame([], $query_request->sort);
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('getInvalidValues')]
    public function testInvalidFormIsRejectedWithParameterName(array $values, string $parameter): void
    {
        try {
            new QueryRequest(...$values);
            self::fail('The values must be rejected');
        } catch (InvalidQueryException $exception) {
            self::assertSame($parameter, $exception->parameter);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function getInvalidValues(): array
    {
        return [
            'include as a list' => [['include' => ['provider']], 'include'],
            'empty path segment' => [['include' => 'domains..logs'], 'include'],
            'fields without a type' => [['fields' => 'code'], 'fields'],
            'fields of a type as a list' => [['fields' => ['domain' => ['code']]], 'fields[domain]'],
            'filter without a name' => [['filter' => 'ACTIVE'], 'filter'],
            'filter as a list of values' => [['filter' => ['status' => ['ACTIVE', 'EXPIRED']]], 'filter[status]'],
            'filter without operators' => [['filter' => ['status' => []]], 'filter[status]'],
            'sort as a list' => [['sort' => ['code']], 'sort'],
        ];
    }

    public function testRequestIsParsed(): void
    {
        $query_request = new QueryRequest(
            include: 'notes',
            fields: ['asset-tag' => 'tag'],
            sort: '-tag',
        );

        $tree = new QueryParser()->parse(resource: AssetTagResource::class, query_request: $query_request);

        self::assertSame(['tag'], $tree['fields']);
        self::assertSame([['attribute' => 'tag', 'descending' => true, 'position' => 0]], $tree['sort']);
        self::assertSame(['notes'], array_keys($tree['includes']));
    }
}
