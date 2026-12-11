<?php

/**
 * Чтение по вложенному маршруту через все стадии: параметры запроса → дерево запроса → план → дерево читателей →
 * документ. Пять запросов — по одному на каждый исход (см. `SelectPlanner`, «Маршрут»).
 *
 * Маршрут — схема адреса (`Schema\Schema`): узлы с id от дальнего предка до запрашиваемого ресурса; связь между
 * соседями названа в схеме. Схему получает планировщик; запрошенный узел — тот узел адреса, чей ресурс запрошен:
 *
 *     // GET /certificates/1/domains/2 — у узла домена есть id: запрошен один ресурс
 *     $schema = new Schema(
 *         resource: CertificateResource::class,
 *         relationships: [
 *             'domains' => new Schema(
 *                 resource: DomainResource::class,
 *                 relationships: ['logs' => new Schema(resource: LogResource::class)],
 *                 id: 2,
 *             ),
 *         ],
 *         id: 1,
 *     );
 *     $checker->check(query_request: $query_request, resource: DomainResource::class, schema: $schema);   // include
 *     $tree = $parser->parse(resource: DomainResource::class, query_request: $query_request);
 *     $plan = $planner->plan(tree: $tree, schema: $schema)['sql'];
 *     $document = $builder->execute(plan: $plan);
 *
 *     // GET /certificates/1/domains — у узла домена id нет: запрошена коллекция
 *
 *     адрес                                  результат пуст            доп. запросов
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
use Ggs\JsonApiEngine\Example\Resource\LogResource;
use Ggs\JsonApiEngine\Parser\QuerySchemaChecker;
use Ggs\JsonApiEngine\Schema\Schema;
use Ggs\JsonApiEngine\Schema\SchemaLink;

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
 * Схема адреса `/certificates/{id}/domains[/{id}]`: сертификат — предок, домен — запрошенный узел; под доменом
 * разрешён `include=logs`. Есть id домена — запрошен один ресурс, нет — коллекция.
 */
function getSchema(int $certificate_id, ?int $domain_id = null): Schema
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
                id: $domain_id,
            ),
        ],
        id: $certificate_id,
    );
}

/**
 * Один запрос через все стадии.
 *
 * @param Schema $schema схема адреса (стадия 0: роутинг — схему и значения из адреса собирает вызывающий)
 */
function request(ReaderBuilder $builder, string $url, Schema $schema): void
{
    // Запрошен домен: под сертификатом из адреса
    $node = $schema->getNode(resource: DomainResource::class);
    echo "\n======== GET {$url}\n";
    echo 'address: ', implode(' / ', [
        ...array_map(
            static fn(SchemaLink $link): string => getShortName(class: $link->resource) . " {$link->id} ({$link->name})",
            array_reverse($schema->getLinks(node: $node)),
        ),
        getShortName(class: $node->resource) . ($node->id === null ? '' : " {$node->id}"),
    ]), "\n";

    // ---- Стадия 1. Параметры запроса: только include, fields, filter, sort. Маршрута здесь нет.
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $query_request = new QueryRequest(
        include: $query['include'] ?? null,
        fields: $query['fields'] ?? [],
        filter: $query['filter'] ?? [],
        sort: $query['sort'] ?? null,
    );

    // ---- Стадия 2. include — только по путям схемы; затем проверка по запрашиваемому ресурсу и дерево запроса.
    new QuerySchemaChecker()->check(query_request: $query_request, resource: $node->resource, schema: $schema);
    $tree = new QueryParser()->parse(resource: $node->resource, query_request: $query_request);

    // ---- Стадия 3. План: схема с её значениями — предки становятся CTE запросов.
    $plan = new SelectPlanner()->plan(tree: $tree, schema: $schema)['sql'];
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
        services: ExampleResources::getAll(pdo: $pdo),
    ),
);
// Сертификат без доменов: для него коллекция пуста, но цепочка существует
$pdo->beginTransaction();
$pdo->exec("insert into certificates (id, provider_id, code, nominal, currency, status, created_at) select 900, provider_id, 'EMPTY-900', nominal, currency, status, created_at from certificates where id = 1");

// 1. Путь к ресурсу: домен 2 под сертификатом 1 — найден; проверяющего узла цепочки нет
request(builder: $builder, url: '/certificates/1/domains/2?include=logs&fields[domain]=domain_name&fields[log]=log_level', schema: getSchema(certificate_id: 1, domain_id: 2));
// 2. Путь к ресурсу: домен 2 не под сертификатом 2 — 404 без дополнительного запроса
request(builder: $builder, url: '/certificates/2/domains/2?fields[domain]=domain_name', schema: getSchema(certificate_id: 2, domain_id: 2));
// 3. Коллекция со строками: запрос цепочки не выполняется
request(builder: $builder, url: '/certificates/1/domains?fields[domain]=domain_name', schema: getSchema(certificate_id: 1));
// 4. Коллекция пуста, сертификат есть: запрос цепочки, 200 и пустой список
request(builder: $builder, url: '/certificates/900/domains?fields[domain]=domain_name', schema: getSchema(certificate_id: 900));
// 5. Коллекция пуста, сертификата нет: запрос цепочки, 404
request(builder: $builder, url: '/certificates/999/domains?fields[domain]=domain_name', schema: getSchema(certificate_id: 999));

$pdo->rollBack();
