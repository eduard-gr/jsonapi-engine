<?php

/**
 * Изменение через планировщик: JSON запроса `PATCH /certificates/1` проходит три фазы и на этом останавливается —
 * запросы к базе не выполняются.
 *
 *     php example/update-plan.php
 *
 *  1. parse — `UpdateDocumentParser::parse()`: документ + маршрут → statement (`UpdateOperation`) —
 *     проверенный запрос клиента в форме движка. Ресурс и id берутся из последнего сегмента маршрута, документ
 *     проверяется целиком (ошибка клиента — `InvalidDocumentException`);
 *  2. plan — `WritePlanner::plan()`: форма дерева операций → неизменяемый план (`WriteRootNode`), без значений;
 *  3. build — `WriterBuilder::getRoot()`: план + statement → дерево исполнителей (`…Writer`), готовое к `execute()`.
 *
 * Атрибуты документа лежат в двух таблицах модели `CertificateWithDetailResource` (`status` — `certificates`,
 * `recipient_name` — `certificate_details`), поэтому уровень таблиц в плане и в дереве исполнителей — соединение двух
 * таблиц: UPDATE `certificates` и необязательная `certificate_details` (UPDATE, а если строки ещё нет — INSERT).
 * Тот же конвейер с выполнением и остальными сценариями — example/patch-document.php.
 */

declare(strict_types=1);

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Container\ExampleResources;
use Ggs\JsonApiEngine\Example\Resource\CertificateWithDetailResource;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Example\Schema\DeclaredSchema;
use Ggs\JsonApiEngine\Schema\Schema;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/db/connection.php';

// Тело запроса PATCH /certificates/1, как его прислал клиент
const JSON = <<<'JSON'
    {
        "data": {
            "type": "certificate",
            "id": "1",
            "attributes": {
                "status": "ACTIVE",
                "recipient_name": "Anna"
            }
        }
    }
    JSON;

// Адрес запроса: id приходит строкой из URL, не каноничный — 404 (ResourceNotFoundException)
$route = DeclaredSchema::ofPath(steps: [[CertificateWithDetailResource::class, Schema::getCanonicalId(resource: CertificateWithDetailResource::class, id: '1')]]);

// 1. parse: документ → statement (разобранный запрос клиента, дерево операций)
$statement = new UpdateDocumentParser()->parse(
    document: json_decode(JSON, true, flags: JSON_THROW_ON_ERROR),
    schema: $route,
);

echo "######## parse: ", $statement::class, "\n";
echo json_encode(
    [
        'resource' => $statement->resource,
        'attributes' => $statement->attributes->toArray(),
    ],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
), "\n\n";

// 2. plan: форма statement → план
$plan = new WritePlanner()->plan(
    resource: CertificateWithDetailResource::class,
    statements: [$statement],
);

echo "######## plan: ", $plan::class, "\n";
print_r($plan);
echo "\n";

// 3. build: план + statement → дерево исполнителей
// lock — FOR KEY SHARE в проверках существования: в PostgreSQL true; SQLite примера такой конструкции не знает
$builder = new WriterBuilder(
    pdo: getPDO(),
    lock: false,
    container: new ArrayContainer(
        services: ExampleResources::getAll(),
    ),
);
$writer = $builder->getRoot(
    plan: $plan,
    statements: [$statement],
);

echo "######## build: ", $writer::class, "\n";
echo json_encode($writer->explain(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
