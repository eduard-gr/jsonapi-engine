<?php

/**
 * Маршрут чтения, сценарий 2: один ресурс по строгому пути — по адресу ничего нет.
 *
 *     GET /certificates/2/domains/2?fields[domain]=domain_name
 *
 *     path: [CertificateResource::class => 'certificate_id', DomainResource::class => 'domain_id']
 *     arguments: ['certificate_id' => 2, 'domain_id' => 2]
 *
 * Строгий путь: читается один ресурс. Условие «домен под сертификатом» стоит в самом запросе домена (сертификат —
 * CTE `p1`), поэтому проверяющего узла в дереве нет и дополнительных запросов нет: пустой результат — по этому
 * адресу ничего нет, 404.
 *
 * План, который строит планировщик по дереву запроса и пути (значений в нём нет — только имена аргументов):
 *
 *     ThrowIfNotFoundNode DomainResource {domain_id}
 *       input:
 *         EntityScanNode row DomainResource (order by id)
 *
 * Ниже руками написано дерево читателей, которое сборщик строит по этому плану: запросы плана — текстом, записи
 * колонок — как `EntityScanNode::columns`, значения аргументов — в параметрах запросов и у читателя одного ресурса
 * (для текста 404). Тот же запрос через `SelectPlanner` и `ReaderBuilder` — `example/route-select.php`.
 *
 * Ожидается: 404 `domain 2 not found` — домен 2 принадлежит сертификату 1; запрос один.
 *
 *     php example/route-select/2-single-not-found.php [--explain]
 */

declare(strict_types=1);

use Ggs\JsonApiEngine\Document\Document;
use Ggs\JsonApiEngine\Document\ResourceRegistry;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Executor\Select\EntityScanReader;
use Ggs\JsonApiEngine\Executor\Select\RegisterReader;
use Ggs\JsonApiEngine\Executor\Select\SerializeReader;
use Ggs\JsonApiEngine\Executor\Select\ThrowIfNotFoundReader;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../db/connection.php';

/** Значения адреса: их даёт вызывающий сборщику */
$arguments = ['certificate_id' => 2, 'domain_id' => 2];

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
    'keys' => [],
];

$pdo = getPDO();
$registry = new ResourceRegistry();

$tree = new ThrowIfNotFoundReader(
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
