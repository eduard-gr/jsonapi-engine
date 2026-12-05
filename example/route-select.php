<?php

/**
 * Чтение по вложенному маршруту через все стадии: параметры запроса → дерево запроса → план → дерево читателей →
 * документ. Пять запросов — по одному на каждый исход (см. `SelectPlanner`, «Маршрут»).
 *
 * Маршрут — путь: ресурсы от дальнего предка до ресурса точки входа, каждое звено называет свой аргумент (имя
 * параметра адреса, значение — id ресурса звена). Путь получает планировщик, значения — сборщик:
 *
 *     // GET /certificates/1/domains/2 — строгий путь: один ресурс
 *     $plan = $planner->plan(tree: $tree, path: [CertificateResource::class => 'certificate_id', DomainResource::class => 'domain_id'])['sql'];
 *     $document = $builder->execute(plan: $plan, arguments: ['certificate_id' => 1, 'domain_id' => 2]);
 *
 *     // GET /certificates/1/domains — коллекция: у последнего звена аргумента нет
 *     $plan = $planner->plan(tree: $tree, path: [CertificateResource::class => 'certificate_id', DomainResource::class => null])['sql'];
 *     $document = $builder->execute(plan: $plan, arguments: ['certificate_id' => 1]);
 *
 * План не зависит от значений адреса (в запросах на их месте `{certificate_id}`): один план на маршрут.
 *
 *     путь                                   результат пуст            доп. запросов
 *     один ресурс  (…/domains/2)             404                       0
 *     коллекция, строки есть                 —                         0
 *     коллекция, пусто, цепочка существует   200, data: []             1
 *     коллекция, пусто, цепочки нет          404                       1
 *
 * Те же пять сценариев с деревом читателей, написанным руками, — `example/route-select/`, по сценарию на файл.
 *
 *     php example/route-select.php
 */

declare(strict_types=1);

use Ggs\JsonApiEngine\AbstractResource;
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
 * Один запрос через все стадии.
 *
 * @param array<class-string<AbstractResource>, ?string> $path      путь маршрута (стадия 0: роутинг)
 * @param array<string, int>                             $arguments значения адреса (стадия 0: роутинг)
 */
function request(ReaderBuilder $builder, string $url, array $path, array $arguments): void
{
    echo "\n======== GET {$url}\n";
    echo 'path: [', implode(', ', array_map(
        fn (string $resource, ?string $argument): string => getShortName(class: $resource) . ' => ' . ($argument ?? 'null'),
        array_keys($path),
        $path,
    )), "]\n";
    echo 'arguments: ', json_encode($arguments), "\n";

    // ---- Стадия 1. Параметры запроса: только include, fields, filter, sort. Маршрута здесь нет.
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $query_request = new QueryRequest(
        include: $query['include'] ?? null,
        fields: $query['fields'] ?? [],
        filter: $query['filter'] ?? [],
        sort: $query['sort'] ?? null,
    );

    // ---- Стадия 2. Проверка по ресурсу точки входа (последний в пути) и дерево запроса. Маршрута здесь тоже нет.
    $tree = new QueryParser()->parse(resource: array_key_last($path), query_request: $query_request);

    // ---- Стадия 3. План: путь маршрута, значений нет (в параметрах запросов на их месте имена аргументов).
    $plan = new SelectPlanner()->plan(tree: $tree, path: $path)['sql'];
    echo "\n#### plan\n", SelectPlanPrinter::getTree(node: $plan), "\n", str_replace(
        ['Ggs\\\\JsonApiEngine\\\\Example\\\\Resource\\\\', 'Ggs\\JsonApiEngine\\Example\\Resource\\'],
        '',
        SelectPlanPrinter::getQueries(node: $plan),
    );

    // ---- Стадия 4. Дерево читателей: сюда приходят значения. Печатается дерево отдельного выполнения — читатели
    //      одноразовые, документ ниже строит своё.
    echo "\n#### reader tree\n", getReaderTree(
        node: $builder->build(plan: $plan, registry: new ResourceRegistry(), arguments: $arguments)->explain(),
    );

    // ---- Стадия 5. Документ: запросы идут внутри json_encode(), 404 бросается здесь же.
    echo "\n#### document\n";
    try {
        echo json_encode($builder->execute(plan: $plan, arguments: $arguments), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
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

$single = [CertificateResource::class => 'certificate_id', DomainResource::class => 'domain_id'];
$collection = [CertificateResource::class => 'certificate_id', DomainResource::class => null];

// 1. Строгий путь: домен 2 под сертификатом 1 — найден; проверяющего узла цепочки нет
request(builder: $builder, url: '/certificates/1/domains/2?include=logs&fields[domain]=domain_name&fields[log]=log_level', path: $single, arguments: ['certificate_id' => 1, 'domain_id' => 2]);
// 2. Строгий путь: домен 2 не под сертификатом 2 — 404 без дополнительного запроса
request(builder: $builder, url: '/certificates/2/domains/2?fields[domain]=domain_name', path: $single, arguments: ['certificate_id' => 2, 'domain_id' => 2]);
// 3. Коллекция со строками: запрос цепочки не выполняется
request(builder: $builder, url: '/certificates/1/domains?fields[domain]=domain_name', path: $collection, arguments: ['certificate_id' => 1]);
// 4. Коллекция пуста, сертификат есть: запрос цепочки, 200 и пустой список
request(builder: $builder, url: '/certificates/900/domains?fields[domain]=domain_name', path: $collection, arguments: ['certificate_id' => 900]);
// 5. Коллекция пуста, сертификата нет: запрос цепочки, 404
request(builder: $builder, url: '/certificates/999/domains?fields[domain]=domain_name', path: $collection, arguments: ['certificate_id' => 999]);

$pdo->rollBack();
