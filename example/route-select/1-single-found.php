<?php

/**
 * Маршрут чтения, сценарий 1: один ресурс по строгому пути — найден.
 *
 *     GET /certificates/1/domains/2?include=logs&fields[domain]=domain_name&fields[log]=log_level
 *
 *     path: [CertificateResource::class => 'certificate_id', DomainResource::class => 'domain_id']
 *     arguments: ['certificate_id' => 1, 'domain_id' => 2]
 *
 * Строгий путь: читается один ресурс. Условие «домен под сертификатом» стоит в самом запросе домена (сертификат —
 * CTE `p1`), поэтому проверяющего узла в дереве нет и дополнительных запросов нет: пустой результат — по этому
 * адресу ничего нет, 404.
 *
 * План, который строит планировщик по дереву запроса и пути (значений в нём нет — только имена аргументов):
 *
 *     ThrowIfNotFoundNode DomainResource {domain_id}
 *       input:
 *         MergeNestJoinNode logs
 *           outer:
 *             EntityScanNode row DomainResource (order by id)
 *           inner:
 *             EntityScanNode row LogResource (order by domain_id)
 *
 * Ниже руками написано дерево читателей, которое сборщик строит по этому плану: запросы плана — текстом, записи
 * колонок — как `EntityScanNode::columns`, значения аргументов — в параметрах запросов и у читателя одного ресурса
 * (для текста 404). Тот же запрос через `SelectPlanner` и `ReaderBuilder` — `example/route-select.php`.
 *
 * Ожидается: 200, `data` — объект домена 2 с его логами.
 *
 *     php example/route-select/1-single-found.php [--explain]
 */

declare(strict_types=1);

use Ggs\JsonApiEngine\Document\Document;
use Ggs\JsonApiEngine\Document\ResourceRegistry;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Example\Resource\LogResource;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Executor\Select\AscendingKeyReader;
use Ggs\JsonApiEngine\Executor\Select\EntityScanReader;
use Ggs\JsonApiEngine\Executor\Select\MergeNestJoinReader;
use Ggs\JsonApiEngine\Executor\Select\RegisterReader;
use Ggs\JsonApiEngine\Executor\Select\SerializeReader;
use Ggs\JsonApiEngine\Executor\Select\ThrowIfNotFoundReader;
use Ggs\JsonApiEngine\Executor\Select\UniqueAscendingKeyReader;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../db/connection.php';

/** Значения адреса: их даёт вызывающий сборщику */
$arguments = ['certificate_id' => 1, 'domain_id' => 2];

/** Запрос домена: сертификат из адреса — предок корневой строки (CTE `p1`) */
const DOMAIN_QUERY = <<<'SQL'
    with p1 as (
        select t0.id as id
        from certificates as t0
        where t0.id = :p1_t0_id_0
    )
    select t0.id as t0_id, t0.domain_name as t0_domain_name
    from domains as t0
    where t0.id = :t0_id_1
        and t0.certificate_id in (
            select id
            from p1
        )
    order by t0.id
    SQL;

/** Домен в строке запроса */
const DOMAIN_COLUMNS = [
    'resource' => DomainResource::class,
    'alias' => 't0',
    'columns' => [
        'id' => 't0_id',
        'domain_name' => 't0_domain_name',
    ],
    'fields' => ['domain_name'],
    'keys' => ['id'],
];

/** Запрос логов: сертификат и домен — предки, оба CTE; условие корня повторено в теле `p1` */
const LOG_QUERY = <<<'SQL'
    with p2 as (
        select t0.id as id
        from certificates as t0
        where t0.id = :p2_t0_id_0
    ), p1 as (
        select t0.id as id
        from domains as t0
        where t0.id = :p1_t0_id_1
            and t0.certificate_id in (
                select id
                from p2
            )
    )
    select t0.id as t0_id, t0.log_level as t0_log_level, t0.domain_id as t0_domain_id
    from domain_logs as t0
    where t0.domain_id in (
            select id
            from p1
        )
    order by t0.domain_id, t0.id
    SQL;

/** Лог в строке запроса: ключ `domain_id` — для соединения с доменом */
const LOG_COLUMNS = [
    'resource' => LogResource::class,
    'alias' => 't0',
    'columns' => [
        'id' => 't0_id',
        'log_level' => 't0_log_level',
        'domain_id' => 't0_domain_id',
    ],
    'fields' => ['log_level'],
    'keys' => ['domain_id'],
];

$pdo = getPDO();
$registry = new ResourceRegistry();

$tree = new ThrowIfNotFoundReader(
    source: new MergeNestJoinReader(
        outer: new UniqueAscendingKeyReader(
            source: new RegisterReader(
                source: new SerializeReader(
                    source: new EntityScanReader(
                        pdo: $pdo,
                        sql: DOMAIN_QUERY,
                        parameters: [
                            'p1_t0_id_0' => $arguments['certificate_id'],
                            't0_id_1' => $arguments['domain_id'],
                        ],
                    ),
                    resource: new DomainResource(),
                    columns: DOMAIN_COLUMNS,
                ),
                registry: $registry,
            ),
            key: 'id',
        ),
        inner: new AscendingKeyReader(
            source: new RegisterReader(
                source: new SerializeReader(
                    source: new EntityScanReader(
                        pdo: $pdo,
                        sql: LOG_QUERY,
                        parameters: [
                            'p2_t0_id_0' => $arguments['certificate_id'],
                            'p1_t0_id_1' => $arguments['domain_id'],
                        ],
                    ),
                    resource: new LogResource(),
                    columns: LOG_COLUMNS,
                ),
                registry: $registry,
            ),
            key: 'domain_id',
        ),
        outer_key: 'id',
        inner_key: 'domain_id',
        name: 'logs',
    ),
    type: 'domain',
    id: $arguments['domain_id'],
);

if (in_array('--explain', $argv, true)) {
    echo json_encode($tree->explain(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

// ---- Выполнение: запросы идут внутри json_encode(); 404 бросается здесь же
try {
    echo json_encode(
        new Document(
            flow: $tree,
            registry: $registry,
            is_single: true,
        ),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ), "\n";
} catch (JsonApiExceptionInterface $exception) {
    echo "{$exception->getStatus()}: {$exception->getMessage()}\n";
}
