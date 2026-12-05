<?php

/**
 * Чтение по вложенному маршруту через все стадии: параметры запроса → дерево запроса → план → дерево читателей →
 * документ. Пять запросов — по одному на каждый исход (см. `SelectPlanner`, «Маршрут»).
 *
 * Маршрут — путь `Route\RoutePath`: звенья от дальнего предка до запрашиваемого ресурса, у звена — ресурс и его id
 * из адреса. Последнее звено — то, что запрашивают. Путь получает планировщик:
 *
 *     // GET /certificates/1/domains/2 — путь к ресурсу
 *     $route = RoutePath::ofResource(
 *         segments: [
 *             new RouteSegment(
 *                 resource: CertificateResource::class,
 *                 id: 1,
 *             ),
 *             new RouteSegment(
 *                 resource: DomainResource::class,
 *                 id: 2,
 *             ),
 *         ],
 *     );
 *     $tree = $parser->parse(resource: $route->getResource(), query_request: $query_request);
 *     $plan = $planner->plan(tree: $tree, route: $route)['sql'];
 *     $document = $builder->execute(plan: $plan);
 *
 *     // GET /certificates/1/domains — путь к коллекции: `RoutePath::ofCollection()`, у последнего звена id нет
 *
 *     путь                                   результат пуст            доп. запросов
 *     к ресурсу    (…/domains/2)             404                       0
 *     к коллекции, строки есть               —                         0
 *     к коллекции, пусто, цепочка есть       200, data: []             1
 *     к коллекции, пусто, цепочки нет        404                       1
 *
 * Те же пять сценариев с деревом читателей, написанным руками, — `example/route-select/`, по сценарию на файл.
 *
 *     php example/route-select.php
 */

declare(strict_types=1);

use Ggs\JsonApiEngine\Document\ResourceRegistry;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Container\ExampleResources;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanPrinter;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/db/connection.php';

/**
 * Имя класса без пространства имён.
 */
function getShortName(string $class): string
{
    $position = strrpos($class, '\\');

    return $position === false ? $class : substr($class, $position + 1);
}

/**
 * Дерево читателей по `explain()`: класс узла, его параметры, дочерние узлы под именами параметров. SQL не печатается.
 *
 * @param array<string, mixed> $node
 */
function getReaderTree(array $node, string $indent = ''): string
{
    $parameters = [];
    $children = '';
    foreach ($node as $key => $value) {
        if (is_array($value) && isset($value['node'])) {
            $children .= "{$indent}  {$key}:\n" . getReaderTree(node: $value, indent: "{$indent}    ");
        } elseif (!is_array($value) && $key !== 'node' && $key !== 'sql') {
            $parameters[] = "{$key}: " . (is_string($value) ? getShortName(class: $value) : json_encode($value));
        }
    }

    return $indent . getShortName(class: (string) $node['node']) . ($parameters === [] ? '' : ' (' . implode(', ', $parameters) . ')') . "\n" . $children;
}

/**
 * Путь `/certificates/{certificate_id}/domains[/{domain_id}]`: с id домена — к ресурсу, без него — к коллекции.
 */
function getRoute(int $certificate_id, ?int $domain_id = null): RoutePath
{
    $segments = [
        new RouteSegment(
            resource: CertificateResource::class,
            id: $certificate_id,
        ),
        new RouteSegment(
            resource: DomainResource::class,
            id: $domain_id,
        ),
    ];

    return $domain_id === null ? RoutePath::ofCollection(segments: $segments) : RoutePath::ofResource(segments: $segments);
}

/**
 * Один запрос через все стадии.
 *
 * @param RoutePath $route путь маршрута (стадия 0: роутинг — путь и значения из адреса собирает вызывающий)
 */
function request(ReaderBuilder $builder, string $url, RoutePath $route): void
{
    echo "\n======== GET {$url}\n";
    echo 'route: ', implode(' / ', array_map(
        static fn(RouteSegment $segment): string => getShortName(class: $segment->resource) . ($segment->id === null ? '' : " {$segment->id}"),
        $route->segments,
    )), "\n";

    // ---- Стадия 1. Параметры запроса: только include, fields, filter, sort. Маршрута здесь нет.
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $query_request = new QueryRequest(
        include: $query['include'] ?? null,
        fields: $query['fields'] ?? [],
        filter: $query['filter'] ?? [],
        sort: $query['sort'] ?? null,
    );

    // ---- Стадия 2. Проверка по запрашиваемому ресурсу (последнее звено пути) и дерево запроса.
    $tree = new QueryParser()->parse(resource: $route->getResource(), query_request: $query_request);

    // ---- Стадия 3. План: путь маршрута с его значениями — предки становятся CTE запросов.
    $plan = new SelectPlanner()->plan(tree: $tree, route: $route)['sql'];
    echo "\n#### plan\n", SelectPlanPrinter::getTree(node: $plan), "\n", str_replace(
        ['Ggs\\\\JsonApiEngine\\\\Example\\\\Resource\\\\', 'Ggs\\JsonApiEngine\\Example\\Resource\\'],
        '',
        SelectPlanPrinter::getQueries(node: $plan),
    );

    // ---- Стадия 4. Дерево читателей. Печатается дерево отдельного выполнения — читатели одноразовые, документ
    //      ниже строит своё.
    echo "\n#### reader tree\n", getReaderTree(
        node: $builder->build(plan: $plan, registry: new ResourceRegistry())->explain(),
    );

    // ---- Стадия 5. Документ: запросы идут внутри json_encode(), 404 бросается здесь же.
    echo "\n#### document\n";
    try {
        echo json_encode($builder->execute(plan: $plan), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    } catch (JsonApiExceptionInterface $exception) {
        echo "{$exception->getStatus()}: {$exception->getMessage()}\n";
    }
}

$pdo = getPDO();
$builder = new ReaderBuilder(
    pdo: $pdo,
    container: new ArrayContainer(
        services: ExampleResources::getAll(),
    ),
);
// Сертификат без доменов: для него коллекция пуста, но цепочка существует
$pdo->beginTransaction();
$pdo->exec("insert into certificates (id, provider_id, code, nominal, currency, status, created_at) select 900, provider_id, 'EMPTY-900', nominal, currency, status, created_at from certificates where id = 1");

// 1. Путь к ресурсу: домен 2 под сертификатом 1 — найден; проверяющего узла цепочки нет
request(builder: $builder, url: '/certificates/1/domains/2?include=logs&fields[domain]=domain_name&fields[log]=log_level', route: getRoute(certificate_id: 1, domain_id: 2));
// 2. Путь к ресурсу: домен 2 не под сертификатом 2 — 404 без дополнительного запроса
request(builder: $builder, url: '/certificates/2/domains/2?fields[domain]=domain_name', route: getRoute(certificate_id: 2, domain_id: 2));
// 3. Коллекция со строками: запрос цепочки не выполняется
request(builder: $builder, url: '/certificates/1/domains?fields[domain]=domain_name', route: getRoute(certificate_id: 1));
// 4. Коллекция пуста, сертификат есть: запрос цепочки, 200 и пустой список
request(builder: $builder, url: '/certificates/900/domains?fields[domain]=domain_name', route: getRoute(certificate_id: 900));
// 5. Коллекция пуста, сертификата нет: запрос цепочки, 404
request(builder: $builder, url: '/certificates/999/domains?fields[domain]=domain_name', route: getRoute(certificate_id: 999));

$pdo->rollBack();
