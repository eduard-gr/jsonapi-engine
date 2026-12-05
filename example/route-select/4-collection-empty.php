<?php

/**
 * Маршрут чтения, сценарий 4: коллекция пуста, родитель существует.
 *
 *     GET /certificates/900/domains?fields[domain]=domain_name
 *
 *     path: [CertificateResource::class => 'certificate_id', DomainResource::class => null]
 *     arguments: ['certificate_id' => 900]
 *
 * Коллекция под цепочкой предков. Детей отбирает сам запрос доменов (сертификат — CTE `p1`). Пустой список законен
 * (у сертификата может не быть доменов), поэтому над потоком стоит `EntityThrowIfRouteNotFoundReader`: он пропускает ресурсы
 * насквозь и, только если не прошло ни одного, выполняет запрос цепочки — есть строка сертификата — 200 и пустой
 * список, нет — 404.
 *
 * План, который строит планировщик по дереву запроса и пути (значений в нём нет — только имена аргументов):
 *
 *     EntityThrowIfRouteNotFoundNode CertificateResource {certificate_id}
 *       chain:
 *         EntityScanNode row CertificateResource
 *       input:
 *         EntityScanNode row DomainResource (order by id)
 *
 * Ниже руками написано дерево читателей, которое сборщик строит по этому плану: запросы плана — текстом, запись
 * колонок — как `EntityScanNode::columns`, значение аргумента — в параметрах обоих запросов и у читателя проверки
 * (для текста 404). Тот же запрос через `SelectPlanner` и `ReaderBuilder` — `example/route-select.php`.
 *
 * Ожидается: 200 и `data: []`; запрос цепочки выполнен и нашёл сертификат.
 *
 *     php example/route-select/4-collection-empty.php [--explain]
 */

declare(strict_types=1);

use Ggs\JsonApiEngine\Document\Document;
use Ggs\JsonApiEngine\Document\ResourceRegistry;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Executor\Select\EntityScanReader;
use Ggs\JsonApiEngine\Executor\Select\EntityThrowIfRouteNotFoundReader;
use Ggs\JsonApiEngine\Executor\Select\RegisterReader;
use Ggs\JsonApiEngine\Executor\Select\SerializeReader;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../db/connection.php';

/** Значения адреса: их даёт вызывающий сборщику */
$arguments = ['certificate_id' => 900];

/** Запрос цепочки: строка ближайшего предка. Выполняется, только если коллекция пуста */
const CHAIN_QUERY = <<<'SQL'
    select t0.id as t0_id
    from certificates as t0
    where t0.id = :t0_id_0
    order by t0.id
    SQL;

/** Запрос доменов: сертификат из адреса — предок корневой строки (CTE `p1`) */
const DOMAIN_QUERY = <<<'SQL'
    with p1 as (
        select t0.id as id
        from certificates as t0
        where t0.id = :p1_t0_id_0
    )
    select t0.id as t0_id, t0.domain_name as t0_domain_name
    from domains as t0
    where t0.certificate_id in (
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
    'keys' => [],
];

$pdo = getPDO();
$registry = new ResourceRegistry();

// Сертификат без доменов: коллекция пуста, но цепочка существует. Вставка откатывается в конце файла
$pdo->beginTransaction();
$pdo->exec("insert into certificates (id, provider_id, code, nominal, currency, status, created_at) select 900, provider_id, 'EMPTY-900', nominal, currency, status, created_at from certificates where id = 1");

$tree = new EntityThrowIfRouteNotFoundReader(
    chain: new EntityScanReader(
        pdo: $pdo,
        sql: CHAIN_QUERY,
        parameters: [
            't0_id_0' => $arguments['certificate_id'],
        ],
    ),
    source: new RegisterReader(
        source: new SerializeReader(
            source: new EntityScanReader(
                pdo: $pdo,
                sql: DOMAIN_QUERY,
                parameters: [
                    'p1_t0_id_0' => $arguments['certificate_id'],
                ],
            ),
            resource: new DomainResource(),
            columns: DOMAIN_COLUMNS,
        ),
        registry: $registry,
    ),
    type: 'certificate',
    id: $arguments['certificate_id'],
);

if (in_array('--explain', $argv, true)) {
    echo json_encode($tree->explain(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    $pdo->rollBack();
    exit(0);
}

// ---- Выполнение: запросы идут внутри json_encode(); 404 бросается здесь же
try {
    echo json_encode(
        new Document(
            flow: $tree,
            registry: $registry,
            is_single: false,
        ),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ), "\n";
} catch (JsonApiExceptionInterface $exception) {
    echo "{$exception->getStatus()}: {$exception->getMessage()}\n";
}

$pdo->rollBack();
