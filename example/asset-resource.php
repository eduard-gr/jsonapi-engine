<?php

declare(strict_types=1);

/**
 * ПРОТОТИП: объект наблюдения — три обычных ресурса и их связи, без полиморфного ресурса. Всё в одном файле, своя
 * схема в SQLite в памяти.
 *
 * Объект лежит в трёх таблицах: общая строка в `asset` и строка вида в `vehicle` или `fuel_station` с тем же
 * `asset_id`. Ресурсы повторяют таблицы:
 *
 *     asset          (asset_id, class, caption)            — ресурс `asset`
 *       ├ vehicle       (asset_id, start_odo, type, …)     — ресурс `vehicle`, связь 1:1 `asset.vehicle`
 *       └ fuel_station  (asset_id, address, pumps)         — ресурс `fuel-station`, связь 1:1 `asset.fuel_station`
 *
 * У объекта есть часть только своего вида: вторая связь — `null`. Отдельного механизма «видов» нет ни в движке,
 * ни в ресурсах.
 *
 *     запрос                          ресурс          кто исполняет
 *     GET   /assets                   `asset`         движок: один SQL-запрос, части — в `included`
 *     PATCH /assets/{id}              `asset`         движок: изменение корня, по связи — изменение части
 *     POST  /assets/vehicles          `vehicle`       ресурс: `insert()` вызывает UseCase «создать машину»
 *     POST  /assets/fuel-stations     `fuel-station`  ресурс: `insert()` вызывает UseCase «создать топливную станцию»
 *
 * `/assets` — только чтение и изменение: у `asset` нет `INSERT`, пустой объект без части создать нельзя. Вид объекта
 * (`class`) клиент только читает; сменить его нельзя — у частей нет `DELETE`, поэтому парсер не даст ни удалить
 * часть (`null`), ни заменить её (`lid`).
 *
 * Создание — через ресурс своего вида: он объявляет `InsertInterface`, и вместо записи движка вызывается его
 * `insert()`, а тот — UseCase приложения. UseCase и должен записать обе строки: `asset` с нужным `class` и строку
 * вида. Подпись объекта при создании клиент шлёт атрибутом `label` части: модель части — её таблица с `asset`,
 * `label` — колонка `asset.caption` (у корня тот же текст — `caption`).
 *
 * Это каркас: показано, где вызывается свой код, а сам код — заглушки.
 *  - UseCase ничего не пишет и возвращает id 123; атрибуты операции `insert()` в него не передаёт;
 *  - `VehicleResource::serialize()` собирает по-настоящему только `location`, остальным атрибутам ставит `'value'`;
 *  - `VehicleResource::deserialize()` возвращает пустую строку: движок понимает это как «менять нечего» и только
 *    проверяет, что машина есть.
 *
 * Что стоит знать о схеме:
 *  - изменение пишет движок по описанию, без правил приложения к значениям; своё правило при изменении — только
 *    через `deserialize()` (так должен разбираться составной `location`);
 *  - `label` части можно и менять — тогда подпись объекта меняется двумя путями: `asset.caption` и `vehicle.label`;
 *  - удаления нет.
 *
 * Пример: `POST /assets/vehicles`, затем `PATCH /assets/1`; до, между и после —
 * `GET /assets?include=vehicle,fuel_station`. Обе записи идут через весь конвейер: парсер → `WritePlanner` →
 * `WriterBuilder`. Из-за заглушек `POST` в базе ничего не создаёт (ключ в ответе — 123), а `PATCH` меняет только
 * `caption` корня.
 *
 * Запуск: php example/asset-resource.php   # SQL движка — в stderr
 */

namespace Ggs\JsonApiEngine\Example\AssetResource;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\DataSource\Asset\AssetIdentifier;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\InnerJoin;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\QueryRequest;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\SerializeInterface;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use PDO;

require __DIR__ . '/../vendor/autoload.php';

// ============================================================================================================
// Код приложения: UseCase. О движке, ресурсах и JSON:API ничего не знают
// ============================================================================================================

/**
 * UseCase «создать машину». Его дело — записать обе строки: объект в `asset` (вид `VEHICLE`) и машину в `vehicle` с
 * тем же `asset_id` — и вернуть id объекта.
 *
 * Заглушка: в базу не пишет, возвращает id 123.
 */
final readonly class CreateVehicleUseCase
{
    public function create(
        // только обязательные атрибуты
    ): AssetIdentifier
    {
        // просто тестовый метод
        return new AssetIdentifier(123);
    }
}

/**
 * UseCase «создать топливную станцию». Его дело — записать обе строки: объект в `asset` (вид `FUEL_STATION`) и
 * станцию в `fuel_station` с тем же `asset_id` — и вернуть id объекта.
 *
 * Заглушка: в базу не пишет, возвращает id 123.
 */
final readonly class CreateFuelStationUseCase
{
    public function create(
        // только обязательные атрибуты
    ): AssetIdentifier
    {
        // просто тестовый метод
        return new AssetIdentifier(123);
    }
}

// ============================================================================================================
// Сущности
// ============================================================================================================

/**
 * Таблица `asset`: базовая строка объекта наблюдения; вид объекта — в колонке `class`.
 */
final class AssetEntity extends DatabaseEntitySource
{
    public const array TABLE = ['asset'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::STRING)]
    public const string ASSET_CLASS = 'class';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string CAPTION = 'caption';
}

/**
 * Таблица `vehicle`: данные машины, продолжает `asset` с тем же `asset_id`.
 */
final class VehicleEntity extends DatabaseEntitySource
{
    public const array TABLE = ['vehicle'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::INT)]
    public const string START_ODO = 'start_odo';

    #[EntityAttribute(type: self::STRING)]
    public const string TYPE = 'type';

    #[EntityAttribute(type: self::STRING)]
    public const string LINE_COLOR = 'line_color';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string VIN = 'vin';

    #[EntityAttribute(type: self::FLOAT, nullable: true)]
    public const string LATITUDE = 'fmobjveh_lat';

    #[EntityAttribute(type: self::FLOAT, nullable: true)]
    public const string LONGITUDE = 'fmobjveh_lon';
}

/**
 * Таблица `fuel_station`: данные топливной станции, продолжает `asset` с тем же `asset_id`.
 */
final class FuelStationEntity extends DatabaseEntitySource
{
    public const array TABLE = ['fuel_station'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::STRING)]
    public const string ADDRESS = 'address';

    #[EntityAttribute(type: self::INT)]
    public const string PUMPS = 'pumps';
}

// ============================================================================================================
// Ресурсы: `asset` — только описание; `vehicle` и `fuel-station` — описание и своя вставка
// ============================================================================================================

/**
 * `asset`, объект наблюдения: общая строка объекта любого вида. Только описание — читает и изменяет его движок.
 * Создать нельзя (`INSERT` нет): объект создаётся ресурсом своего вида. `class` клиент только читает.
 *
 * Данные вида — отдельные ресурсы по связям 1:1 `vehicle` и `fuel_station`; у объекта есть одна из них, вторая —
 * `null`. Изменение части в `PATCH /assets/{id}` движок передаёт её ресурсу по связи; часть чужого вида или
 * другого объекта он не найдёт — 404.
 */
#[ResourceAttribute('id', column: AssetEntity::ASSET_ID)]
#[ResourceAttribute('class', column: AssetEntity::ASSET_CLASS, mode: self::READ)]
#[ResourceAttribute('caption', column: AssetEntity::CAPTION)]
final class AssetResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'asset';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            // часть «машина»: vehicle.asset_id = asset.asset_id, строки нет — null
            'vehicle' => new OneToOne(
                resource: VehicleResource::class,
                relation: [AssetEntity::ASSET_ID, VehicleEntity::ASSET_ID],
            ),
            // часть «топливная станция»: fuel_station.asset_id = asset.asset_id, строки нет — null
            'fuel_station' => new OneToOne(
                resource: FuelStationResource::class,
                relation: [AssetEntity::ASSET_ID, FuelStationEntity::ASSET_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return AssetEntity::class;
    }
}

/**
 * `vehicle`, машина — часть объекта наблюдения (`asset.vehicle`) и ресурс, которым машину создают:
 * `POST /assets/vehicles`.
 *
 * Модель — строка машины со строкой её объекта: `label` — это `asset.caption`.
 *
 * Вставка своя (`InsertInterface`): движок строку не пишет, а вызывает `insert()`, тот — UseCase «создать машину».
 * `vehicle_type` обязателен — это проверит парсер до вызова. Значения атрибутов парсер у ресурса со своей вставкой
 * не проверяет: это дело `insert()`.
 *
 * `location` — составной атрибут: в документе объект `{"lat": …, "lon": …}`, в базе две колонки. Составной атрибут
 * движок по описанию не соберёт и не разберёт, поэтому ресурс объявляет `SerializeInterface` (чтение) и
 * `DeserializeInterface` (изменение, которое пишет движок). Общая сборка и раскладка по описанию для такого ресурса
 * выключены целиком: оба метода отвечают за все атрибуты, не только за `location`. При вставке `deserialize()` не
 * вызывается: её целиком делает `insert()`.
 *
 * `DELETE` нет: часть нельзя ни удалить, ни заменить — вид объекта не меняется.
 */
#[ResourceAttribute('id', column: VehicleEntity::ASSET_ID)]
#[ResourceAttribute('label', column: AssetEntity::CAPTION)]
#[ResourceAttribute('vehicle_type', column: VehicleEntity::TYPE, required: self::INSERT)]
#[ResourceAttribute('start_odometer', column: VehicleEntity::START_ODO)]
#[ResourceAttribute('line_color', column: VehicleEntity::LINE_COLOR)]
#[ResourceAttribute('vin', column: VehicleEntity::VIN)]
#[ResourceAttribute('location', column: [VehicleEntity::LATITUDE, VehicleEntity::LONGITUDE])]
final class VehicleResource extends AbstractResource implements InsertInterface, SerializeInterface, DeserializeInterface
{
    public function __construct(
        private readonly CreateVehicleUseCase $create_vehicle,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'vehicle';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    public static function getModel(): InnerJoin
    {
        return new InnerJoin(
            left: VehicleEntity::class,
            right: AssetEntity::class,
            relation: [VehicleEntity::ASSET_ID, AssetEntity::ASSET_ID],
        );
    }

    /**
     * Вставка машины: объект и машина — одним UseCase. Движку нужны только ключи созданной строки.
     *
     * Каркас: атрибуты операции (`$operation->attributes`) в UseCase не передаются.
     */
    #[\Override]
    public function insert(
        InsertOperation $operation,
        array $link
    ): array
    {
        $asset_id = $this->create_vehicle->create();
        return [VehicleEntity::ASSET_ID => $asset_id->value];
    }

    /**
     * Чтение: строка модели (`$tuple`: колонка → значение) → ресурс с запрошенными атрибутами (`$fields`, в его
     * порядке). `location` — две колонки в один объект; координат нет — `null`.
     *
     * Каркас: остальные атрибуты получают `'value'` вместо значения своей колонки.
     */
    #[\Override]
    public function serialize(
        array $tuple,
        array $fields
    ): ResourceRecord
    {
        $attributes = [];
        foreach ($fields as $name) {
            if ($name === 'location') {
                $latitude = $tuple[VehicleEntity::LATITUDE];
                $longitude = $tuple[VehicleEntity::LONGITUDE];
                $attributes[$name] = $latitude === null || $longitude === null
                    ? null
                    : ['lat' => (float) $latitude, 'lon' => (float) $longitude];
                continue;
            }

            // при своей сериализации по колонкам источника надо пройти самостоятельно
            $attributes[$name] = 'value';
        }

        return new ResourceRecord(
            id: (int) $tuple[VehicleEntity::ASSET_ID],
            type: self::getType(),
            attributes: $attributes,
            relationships: [],
        );
    }

    /**
     * Изменение, которое пишет движок: присланные атрибуты (имя в API → значение) → строка «колонка модели →
     * значение»; в строку кладётся только присланное. `location` должен разойтись в две колонки.
     *
     * Каркас: строка всегда пуста — движок ничего не меняет и только проверяет, что машина есть.
     */
    #[\Override]
    public function deserialize(
        AttributeValues $attributes,
        ReferenceValues $references,
        array $link,
        ?int $id
    ): array
    {
        $row = [];
        // преобразование атрибутов ресурса в строку модели

        return $row;
    }
}

/**
 * `fuel-station`, топливная станция — часть объекта наблюдения (`asset.fuel_station`) и ресурс, которым станцию
 * создают: `POST /assets/fuel-stations`. Устроен как `vehicle`: модель — строка станции со строкой её объекта,
 * вставка своя — UseCase «создать топливную станцию». `address` обязателен. Составных атрибутов нет, поэтому читает
 * и изменяет ресурс движок по описанию.
 */
#[ResourceAttribute('id', column: FuelStationEntity::ASSET_ID)]
#[ResourceAttribute('label', column: AssetEntity::CAPTION)]
#[ResourceAttribute('address', column: FuelStationEntity::ADDRESS, required: self::INSERT)]
#[ResourceAttribute('pump_count', column: FuelStationEntity::PUMPS)]
final class FuelStationResource extends AbstractResource implements InsertInterface
{
    public function __construct(
        private readonly CreateFuelStationUseCase $create_fuel_station,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'fuel-station';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    public static function getModel(): InnerJoin
    {
        return new InnerJoin(
            left: FuelStationEntity::class,
            right: AssetEntity::class,
            relation: [FuelStationEntity::ASSET_ID, AssetEntity::ASSET_ID],
        );
    }

    /**
     * Вставка станции: объект и станция — одним UseCase.
     *
     * Каркас: атрибуты операции в UseCase не передаются.
     */
    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $asset_id = $this->create_fuel_station->create();
        return [FuelStationEntity::ASSET_ID => $asset_id->value];
    }
}

// ============================================================================================================
// Пример
// ============================================================================================================

const SCHEMA = <<<'SQL'
    create table asset (
        asset_id integer primary key,
        class text not null,
        caption text
    );
    create table vehicle (
        asset_id integer primary key references asset (asset_id) on delete cascade,
        start_odo integer not null default 0,
        type text not null,
        line_color text not null default '#FF0000',
        vin text,
        fmobjveh_lat real,
        fmobjveh_lon real
    );
    create table fuel_station (
        asset_id integer primary key references asset (asset_id) on delete cascade,
        address text not null,
        pumps integer not null default 1
    );
    insert into asset (asset_id, class, caption) values (1, 'VEHICLE', 'Volvo FH16'), (2, 'FUEL_STATION', 'Depot station');
    insert into vehicle (asset_id, start_odo, type, line_color, vin, fmobjveh_lat, fmobjveh_lon)
        values (1, 120000, 'TRUCK', '#0000FF', 'YV2RT40A8LB123456', 56.95, 24.1);
    insert into fuel_station (asset_id, address, pumps) values (2, 'Riga, Krasta iela 1', 4);
    SQL;

/**
 * Документ `GET /assets?include=vehicle,fuel_station`: чтение движком — один SQL-запрос, в `data` только `asset`,
 * части — в `included`.
 */
function printAssets(PDO $pdo, ArrayContainer $container): void
{
    $tree = new QueryParser()->parse(resource: AssetResource::class, query_request: new QueryRequest(
        include: 'vehicle,fuel_station',
    ));
    $plan = new SelectPlanner()->plan(tree: $tree)['sql'];
    $document = new ReaderBuilder(pdo: $pdo, container: $container)->execute(plan: $plan);
    $result = json_decode((string) json_encode($document), true);
    echo "  data:\n";
    foreach ($result['data'] as $resource) {
        echo '    ', json_encode($resource, JSON_UNESCAPED_SLASHES), "\n";
    }
    echo "  included:\n";
    foreach ($result['included'] ?? [] as $resource) {
        echo '    ', json_encode($resource, JSON_UNESCAPED_SLASHES), "\n";
    }
}

AssetResource::validate();
VehicleResource::validate();
FuelStationResource::validate();

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('pragma foreign_keys = on');
$pdo->exec(SCHEMA);

// Контейнер зависимостей приложения: `vehicle` и `fuel-station` — со своим UseCase создания, `asset` — без
// зависимостей
$container = new ArrayContainer(
    services: [
        new AssetResource(),
        new VehicleResource(
            create_vehicle: new CreateVehicleUseCase(),
        ),
        new FuelStationResource(
            create_fuel_station: new CreateFuelStationUseCase(),
        ),
    ],
);

echo "GET /assets?include=vehicle,fuel_station\n";
printAssets(pdo: $pdo, container: $container);

// ---- POST /assets/vehicles: корень документа — ресурс `vehicle`. Вид объекта документ не называет: его знает
// UseCase; подпись объекта — атрибут `label`. UseCase — заглушка: в базе ничего не появится, ключ — 123
$document = [
    'data' => [
        'type' => 'vehicle',
        'attributes' => [
            'label' => 'Scania R500',
            'vehicle_type' => 'TRUCK',
            'vin' => 'XLER4X20005212345',
            'location' => [
                'lat' => 56.95,
                'lon' => 24.1
            ],
        ],
    ],
];
echo "\nPOST /assets/vehicles\n", json_encode($document, JSON_UNESCAPED_SLASHES), "\n";

// Документ → дерево операций → план → дерево исполнения. У `vehicle` своя вставка — в ветви места
// ManualInsertResourceNode, таблиц под ней нет
$statements = new InsertDocumentParser()->parse(document: $document, route: RoutePath::ofCollection(segments: [new RouteSegment(resource: VehicleResource::class)]));
$plan = new WritePlanner()->plan(resource: VehicleResource::class, statements: $statements);
$writer = new WriterBuilder(pdo: $pdo, lock: false, container: $container)->getRoot(plan: $plan, statements: $statements);

$pdo->beginTransaction();
$keys = $writer->execute();
$pdo->commit();
echo 'keys: ', json_encode($keys), "\n";

echo "\nGET /assets?include=vehicle,fuel_station\n";
printAssets(pdo: $pdo, container: $container);

// ---- PATCH /assets/1: корень документа — ресурс `asset`, часть названа по `id` и лежит в `included`. Корень
// изменяет движок, изменение части он передаёт её ресурсу по связи. `deserialize()` машины — заглушка: поля части
// не изменятся
$document = [
    'data' => [
        'type' => 'asset',
        'id' => '1',
        'attributes' => [
            'caption' => 'Scania R500, north depot',
        ],
        'relationships' => [
            'vehicle' => ['data' => ['type' => 'vehicle', 'id' => '1']],
        ],
    ],
    'included' => [
        [
            'type' => 'vehicle',
            'id' => '1',
            'attributes' => [
                'start_odometer' => 1500,
                'vin' => null,
                'location' => ['lat' => 57.31, 'lon' => 25.27],
            ],
        ],
    ],
];
echo "\nPATCH /assets/1\n", json_encode($document, JSON_UNESCAPED_SLASHES), "\n";

$statements = [new UpdateDocumentParser()->parse(document: $document, route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: AssetResource::class, id: '1')]))];
$plan = new WritePlanner()->plan(resource: AssetResource::class, statements: $statements);
$writer = new WriterBuilder(pdo: $pdo, lock: false, container: $container)->getRoot(plan: $plan, statements: $statements);

$pdo->beginTransaction();
$keys = $writer->execute();
$pdo->commit();
echo 'keys: ', json_encode($keys), "\n";

echo "\nGET /assets?include=vehicle,fuel_station\n";
printAssets(pdo: $pdo, container: $container);
