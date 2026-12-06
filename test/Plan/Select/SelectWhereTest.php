<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select;

use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DeliveryResource;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\Executor\Select\EntityScanReader;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\JoinNode;
use Ggs\JsonApiEngine\Plan\Select\ResourceNode;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Select\EntitySharedJoinNode;
use Ggs\JsonApiEngine\Plan\Select\EntityScanNodeDraft;
use Ggs\JsonApiEngine\Plan\Select\EntityScanNode;
use Ggs\JsonApiEngine\Test\Plan\Select\Fixture\KeyedCertificateResource;
use PHPUnit\Framework\TestCase;
use sad_spirit\pg_builder\SqlBuilderWalker;

require_once __DIR__ . '/../../../example/db/connection.php';

/**
 * WHERE запросов плана (шаг sql): фильтры владельца строки — через AND, фильтры 1-1 ресурса — группой
 * (pk IS NULL OR …), значения — именованные параметры; колонки фильтров и сортировки держат свои таблицы модели
 * в FROM, но не выводятся; «не равно» — IS DISTINCT FROM (строки с NULL остаются). Запросы выполняются на SQLite примера.
 */
final class SelectWhereTest extends TestCase
{
    public function testOwnerAndOneToOneFilters(): void
    {
        $owner = self::getOwner(query_request: new QueryRequest(
            include: 'delivery',
            fields: ['certificate' => 'code', 'delivery' => 'is_sent'],
            filter: ['status' => 'ACTIVE', 'created_at' => ['gte' => '2026-03-01'], 'delivery.is_sent' => 'false'],
        ));

        self::assertSame(
            'select t0.id as t0_id, t0.code as t0_code, t1.certificate_id as t1_certificate_id, t1.is_sent as t1_is_sent'
            . ' from certificates as t0 left join certificate_delivery_meta as t1 on t0.id = t1.certificate_id'
            . ' where t0.status = :t0_status_0 and t0.created_at >= :t0_created_at_1'
            . ' and ( t1.certificate_id is null or t1.is_sent = :t1_is_sent_2 )'
            . ' order by t0.id',
            self::getSql(owner: $owner),
        );
        self::assertSame(
            ['t0_status_0' => 'ACTIVE', 't0_created_at_1' => '2026-03-01 00:00:00.000000' . date('P', strtotime('2026-03-01')), 't1_is_sent_2' => false],
            $owner->parameters,
        );

        // Те же условия руками: строк столько же
        $expected = (int) getPDO()->query(
            "select count(*) from certificates c left join certificate_delivery_meta d on c.id = d.certificate_id"
            . " where c.status = 'ACTIVE' and c.created_at >= '2026-03-01' and (d.certificate_id is null or d.is_sent = 0)",
        )->fetchColumn();
        self::assertGreaterThan(0, $expected);
        self::assertCount($expected, self::getRows(owner: $owner));
    }

    public function testFilterOfOneToOneWithoutOwnerFilters(): void
    {
        $owner = self::getOwner(query_request: new QueryRequest(
            include: 'delivery',
            filter: ['delivery.is_sent' => 'true'],
        ));

        self::assertStringContainsString(' where ( t1.certificate_id is null or t1.is_sent = :t1_is_sent_0 ) order by', self::getSql(owner: $owner));
        self::assertSame(['t1_is_sent_0' => true], $owner->parameters);
        self::assertNotSame([], self::getRows(owner: $owner));
    }

    public function testTwoConditionsOnOneColumnHaveDistinctParameters(): void
    {
        $owner = self::getOwner(query_request: new QueryRequest(
            filter: ['created_at' => ['gte' => '2026-01-01', 'lt' => '2026-04-01']],
        ));

        self::assertStringContainsString(
            ' where t0.created_at >= :t0_created_at_0 and t0.created_at < :t0_created_at_1 order by',
            self::getSql(owner: $owner),
        );
        self::assertSame(['t0_created_at_0', 't0_created_at_1'], array_keys($owner->parameters));
    }

    public function testWithoutFiltersNoWhere(): void
    {
        $owner = self::getOwner(query_request: new QueryRequest());

        self::assertStringNotContainsString(' where ', self::getSql(owner: $owner));
        self::assertSame([], $owner->parameters);
    }

    /**
     * Колонки фильтра и сортировки из внутренних LEFT-таблиц модели держат свои таблицы в FROM (иначе ModelTree
     * отбросил бы их), но в список колонок не попадают.
     */
    public function testFilterAndSortColumnsKeepModelTables(): void
    {
        $owner = (new EntityScanNodeDraft(input: new ResourceNode(
            resource: KeyedCertificateResource::class,
            fields: ['status'],
            filters: [['type' => 'comparison', 'attribute' => 'key_algorithm', 'operator' => 'eq', 'value' => 'RSA']],
            sort: [['type' => 'comparison', 'attribute' => 'key_size', 'descending' => true, 'position' => 0]],
        )))->withSelect();
        $sql = self::getSql(owner: $owner);

        self::assertStringStartsWith('select t0.id as t0_id, t0.status as t0_status from ', $sql);
        self::assertStringContainsString('certificate_keys as t0_2', $sql);
        self::assertStringContainsString('key_algorithms as t0_3', $sql);
        self::assertStringNotContainsString('certificates_csr', $sql);
        // колонки модели key_algorithm и key_size — в таблицах "name" и size
        self::assertStringEndsWith(' where t0_3."name" = :t0_key_algorithm_0 order by t0_2.size desc, t0.id', $sql);
        self::assertSame(['t0_key_algorithm_0' => 'RSA'], $owner->parameters);
    }

    public function testNotEqualKeepsRowsWithNull(): void
    {
        $owner = new EntityScanNodeDraft(input: new ResourceNode(
            resource: ProviderResource::class,
            fields: ['website'],
            filters: [['type' => 'comparison', 'attribute' => 'website', 'operator' => 'ne', 'value' => 'https://giftcard-pro.example.com']],
        ))->withSelect();

        self::assertStringEndsWith(' where t0.website is distinct from :t0_website_0 order by t0.id', self::getSql(owner: $owner));

        // Все провайдеры, кроме названного, — и тот, у кого сайта нет (NULL): с <> он бы пропал
        $pdo = getPDO();
        $total = (int) $pdo->query('select count(*) from providers')->fetchColumn();
        $without_website = (int) $pdo->query('select count(*) from providers where website is null')->fetchColumn();
        self::assertGreaterThan(0, $without_website);
        $websites = array_column(self::getRows(owner: $owner), 't0_website');
        self::assertCount($total - 1, $websites);
        self::assertContains(null, $websites);
        self::assertNotContains('https://giftcard-pro.example.com', $websites);
    }

    public function testInOperatorTakesOneParameterPerValue(): void
    {
        $owner = new EntityScanNodeDraft(input: new ResourceNode(
            resource: KeyedCertificateResource::class,
            filters: [
                ['type' => 'comparison', 'attribute' => 'key_algorithm', 'operator' => 'in', 'value' => ['RSA', 'EC']],
                ['type' => 'comparison', 'attribute' => 'key_algorithm', 'operator' => 'eq', 'value' => 'RSA'],
            ],
        ))->withSelect();

        // По параметру на значение, номера подряд — следующий фильтр продолжает нумерацию
        self::assertStringContainsString(
            'where t0_3."name" in (:t0_key_algorithm_0, :t0_key_algorithm_1) and t0_3."name" = :t0_key_algorithm_2',
            self::getSql(owner: $owner),
        );
        self::assertSame(
            ['t0_key_algorithm_0' => 'RSA', 't0_key_algorithm_1' => 'EC', 't0_key_algorithm_2' => 'RSA'],
            $owner->parameters,
        );
    }

    public function testInOperatorSelectsListedRows(): void
    {
        // Фильтр по id у ресурса примера не объявлен: узел собран руками, планировщик объявление не проверяет
        $owner = new EntityScanNodeDraft(input: new ResourceNode(
            resource: CertificateResource::class,
            filters: [['type' => 'comparison', 'attribute' => 'id', 'operator' => 'in', 'value' => [3, 1, 2]]],
        ))->withSelect();

        // Порядок ответа — по первичному ключу, а не по списку
        self::assertSame([1, 2, 3], array_map(intval(...), array_column(self::getRows(owner: $owner), 't0_id')));
    }

    public function testInOperatorWithEmptyListIsPlanError(): void
    {
        $node = new EntityScanNodeDraft(input: new ResourceNode(
            resource: KeyedCertificateResource::class,
            filters: [['type' => 'comparison', 'attribute' => 'key_algorithm', 'operator' => 'in', 'value' => []]],
        ));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('filter operator in needs a non-empty list of values');
        $node->withSelect();
    }

    /**
     * Владелец запроса сертификатов после шага sql.
     *
     */
    private static function getOwner(QueryRequest $query_request): EntityScanNode
    {
        $tree = (new QueryParser())->parse(resource: CertificateResource::class, query_request: $query_request);
        $node = (new SelectPlanner())->plan(tree: $tree)['sql'];
        while ($node instanceof JoinNode && !$node instanceof EntitySharedJoinNode) {
            $node = $node->outer;
        }
        self::assertInstanceOf(EntityScanNode::class, $node);
        self::assertSame(CertificateResource::class, $node->getRootResourceNode()->resource);

        return $node;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function getRows(EntityScanNode $owner): array
    {
        $scan = new EntityScanReader(pdo: getPDO(), sql: $owner->select->dispatch(new SqlBuilderWalker()), parameters: $owner->parameters);

        return iterator_to_array($scan, false);
    }

    private static function getSql(EntityScanNode $owner): string
    {

        return (string) preg_replace('/\s+/', ' ', $owner->select->dispatch(new SqlBuilderWalker()));
    }
}
