<?php

/**
 * Вставка по вложенному маршруту: `POST /certificates/1/domains` — новые домены существующего сертификата 1.
 * Документ → `InsertDocumentParser::parse()` → `WritePlanner` (план с родителем маршрута) → `WriterBuilder::getRoot()` с
 * id из маршрута → строки в SQLite базе example/db.
 *
 *     php example/insert-route.php            # дерево исполнителей (explain) и ключи корней; SQL каждого INSERT — в stderr
 *     php example/insert-route.php 2>sql.log  # SQL отдельно
 *
 * Сертификат — не в документе, а в маршруте: `WritePlanner::plan()` получает родителя и его связь
 * (`domains` ресурса `certificate`, `relation` `[id, certificate_id]`) и кладёт в план `EntityRouteParentNode`. Сам id —
 * значение, а не форма плана, поэтому в плане его нет: его получает `WriterBuilder::getRoot()`. `EntityRouteParentWriter` один
 * раз, до первой вставки, проверяет, что сертификат есть (иначе `WriteNotFoundException`, 404), и даёт каждому корню
 * колонку связи `certificate_id = 1`. Своей связи `certificate` у `DomainResource` нет и не нужно.
 *
 * Разбор маршрута — забота вызывающего (роутера); здесь id просто задан. Вставка идёт в транзакции, которая в конце
 * откатывается: база не меняется.
 */

declare(strict_types=1);

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Container\ExampleResources;
use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/db/connection.php';

/** id родителя из маршрута `POST /certificates/{id}/domains` */
const CERTIFICATE_ID = 1;

const DOCUMENT = [
    'data' => [
        ['type' => 'domain', 'lid' => 'd1', 'attributes' => ['domain_name' => 'api.example.org', 'is_primary' => true]],
        ['type' => 'domain', 'lid' => 'd2', 'attributes' => ['domain_name' => 'cdn.example.org', 'is_primary' => false]],
    ],
];

$pdo = getPDO();

// Один путь на парсер и планировщик: парсер берёт из него ресурс коллекции, планировщик — родителя
$route = RoutePath::ofCollection(
    segments: [
        new RouteSegment(
            resource: CertificateResource::class,
            id: CERTIFICATE_ID,
        ),
        new RouteSegment(
            resource: DomainResource::class,
        ),
    ],
);
$statements = new InsertDocumentParser()->parse(
    document: DOCUMENT,
    route: $route,
);
$plan = new WritePlanner()->plan(
    resource: DomainResource::class,
    statements: $statements,
    route: $route,
);
// lock — FOR KEY SHARE в проверке родителя: в PostgreSQL true; SQLite примера такой конструкции не знает
$insert = new WriterBuilder(pdo: $pdo, lock: false, container: new ArrayContainer(services: ExampleResources::getAll()))->getRoot(
    plan: $plan,
    statements: $statements,
);

echo json_encode($insert->explain(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n\n";

$pdo->beginTransaction();
try {
    foreach ($insert->execute() as $keys) {
        echo json_encode($keys), "\n";
    }
} finally {
    $pdo->rollBack();
}
