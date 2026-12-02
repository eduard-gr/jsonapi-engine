<?php

declare(strict_types=1);

/**
 * ПРОТОТИП: один полиморфный ресурс `AssetResource` пишет себя сам (`insert()`, `update()`), а значения проверяют
 * классы полей слоя данных `example/DataSource` (копия прототипа `../php-tests/src/DataSource`). Всё в одном файле,
 * своя схема в SQLite в памяти. Как устроен ресурс — в его описании ниже.
 *
 * Атрибуты ресурсов описаны PHP-атрибутами над классом: `#[ResourceAttribute]` — по строке на атрибут; своего
 * `getAttributes()` у них нет, строки читает `AbstractResource`, а `type`, `nullable` и `PRIMARY` атрибута берёт из
 * колонки сущности. Связи — в классе, методом `getRelationships()`. Сущности описаны так же: описание колонки —
 * `#[EntityAttribute]` над её константой.
 *
 * Пример один: `POST /assets` создаёт машину через весь конвейер записи, до и после — `GET /assets?include=trips`.
 *
 * Запуск: php example/asset-resource.php   # SQL репозиториев — в stderr
 */

namespace Ggs\JsonApiEngine\Example\AssetResource;

use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\DataSource\Asset\AssetAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\AssetClassAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\AssetIdentifier;
use Ggs\JsonApiEngine\Example\DataSource\Asset\AssetRepository;
use Ggs\JsonApiEngine\Example\DataSource\Asset\CaptionAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\FuelStation\AddressAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\FuelStation\FuelStationAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\FuelStation\FuelStationRepository;
use Ggs\JsonApiEngine\Example\DataSource\Asset\FuelStation\PumpCountAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle\LineColorAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle\LocationAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle\StartOdometerAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle\VehicleAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle\VehicleRepository;
use Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle\VehicleTypeAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Asset\Vehicle\VinAttribute;
use Ggs\JsonApiEngine\Example\DataSource\Nullify;
use Ggs\JsonApiEngine\Executor\Select\ReaderBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Parser\QueryParser;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Plan\Select\SelectPlanner;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\SerializeInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use LogicException;
use PDO;
use RuntimeException;
use sad_spirit\pg_builder\StatementFactory;

require __DIR__ . '/../vendor/autoload.php';

// ============================================================================================================
// Код приложения: UseCase. О движке, ресурсах и JSON:API ничего не знают
// ============================================================================================================

/**
 * UseCase «зарегистрировать машину»: строка объекта в `asset` (вид `VEHICLE`), затем строка машины в `vehicle` с
 * тем же `asset_id`. Получает готовые значения полей: каждое уже отвечает своему правилу. Работает в транзакции
 * вызывающего.
 */
final readonly class RegisterVehicleUseCase
{
    public function __construct(
        private AssetRepository $asset_repository,
        private VehicleRepository $vehicle_repository,
    ) {}

    /**
     * @param list<AssetAttribute>   $asset_attributes   поля строки объекта
     * @param list<VehicleAttribute> $vehicle_attributes поля строки машины
     */
    public function execute(array $asset_attributes, array $vehicle_attributes): AssetIdentifier
    {
        $asset_id = $this->asset_repository->insert(AssetClassAttribute::Vehicle, ...$asset_attributes);
        $this->vehicle_repository->insert($asset_id, ...$vehicle_attributes);

        return $asset_id;
    }
}

/**
 * UseCase «изменить данные машины»: пишет только переданные поля, каждое — в свою таблицу; `Nullify` стирает поле.
 * Пустые списки — не отказ: писать нечего.
 */
final readonly class UpdateVehicleUseCase
{
    public function __construct(
        private AssetRepository $asset_repository,
        private VehicleRepository $vehicle_repository,
    ) {}

    /**
     * @param list<AssetAttribute|Nullify>   $asset_attributes   присланные поля строки объекта
     * @param list<VehicleAttribute|Nullify> $vehicle_attributes присланные поля строки машины
     */
    public function execute(AssetIdentifier $asset_id, array $asset_attributes, array $vehicle_attributes): void
    {
        $this->asset_repository->update($asset_id, ...$asset_attributes);
        $this->vehicle_repository->update($asset_id, ...$vehicle_attributes);
    }
}

/**
 * UseCase «зарегистрировать топливную станцию»: строка объекта в `asset` (вид `FUEL_STATION`), затем строка
 * станции в `fuel_station` с тем же `asset_id`.
 */
final readonly class RegisterFuelStationUseCase
{
    public function __construct(
        private AssetRepository $asset_repository,
        private FuelStationRepository $fuel_station_repository,
    ) {}

    /**
     * @param list<AssetAttribute>       $asset_attributes        поля строки объекта
     * @param list<FuelStationAttribute> $fuel_station_attributes поля строки станции
     */
    public function execute(array $asset_attributes, array $fuel_station_attributes): AssetIdentifier
    {
        $asset_id = $this->asset_repository->insert(AssetClassAttribute::FuelStation, ...$asset_attributes);
        $this->fuel_station_repository->insert($asset_id, ...$fuel_station_attributes);

        return $asset_id;
    }
}

/**
 * UseCase «изменить данные топливной станции»: пишет только переданные поля, каждое — в свою таблицу.
 */
final readonly class UpdateFuelStationUseCase
{
    public function __construct(
        private AssetRepository $asset_repository,
        private FuelStationRepository $fuel_station_repository,
    ) {}

    /**
     * @param list<AssetAttribute|Nullify>       $asset_attributes        присланные поля строки объекта
     * @param list<FuelStationAttribute|Nullify> $fuel_station_attributes присланные поля строки станции
     */
    public function execute(AssetIdentifier $asset_id, array $asset_attributes, array $fuel_station_attributes): void
    {
        $this->asset_repository->update($asset_id, ...$asset_attributes);
        $this->fuel_station_repository->update($asset_id, ...$fuel_station_attributes);
    }
}

// ============================================================================================================
// Сущности и ресурсы
// ============================================================================================================

/**
 * Таблица `asset`: базовая строка объекта наблюдения, полиморфная — вид объекта в колонке `class`.
 */
final class AssetEntity extends DatabaseEntitySource
{
    public const string TABLE = 'asset';

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::STRING)]
    public const string ASSET_CLASS = 'class';

    #[EntityAttribute(type: self::STRING, nullable: true)]
    public const string CAPTION = 'caption';
}

/**
 * Таблица `vehicle`: данные машины, продолжает `asset` с тем же `asset_id`.
 *
 * Описание колонки — `#[EntityAttribute]` над её константой, как у всех сущностей.
 */
final class VehicleEntity extends DatabaseEntitySource
{
    public const string TABLE = 'vehicle';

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
    public const string TABLE = 'fuel_station';

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::STRING)]
    public const string ADDRESS = 'address';

    #[EntityAttribute(type: self::INT)]
    public const string PUMPS = 'pumps';
}

/**
 * Таблица `trip`: поездки объекта наблюдения, много на один `asset`. Описана PHP-атрибутами, как `VehicleEntity`.
 */
final class TripEntity extends DatabaseEntitySource
{
    public const string TABLE = 'trip';

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string TRIP_ID = 'trip_id';

    #[EntityAttribute(type: self::INT)]
    public const string ASSET_ID = 'asset_id';

    #[EntityAttribute(type: self::INT)]
    public const string DISTANCE = 'distance';
}

/**
 * `trip`, поездка объекта наблюдения: только чтение, второй ресурс примера — ради связи `asset.trips`.
 * Описан целиком строками над классом; `type` и `PRIMARY` атрибутов — из `TripEntity`.
 */
#[ResourceAttribute('id', column: TripEntity::TRIP_ID)]
#[ResourceAttribute('distance', column: TripEntity::DISTANCE)]
final class TripResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'trip';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return TripEntity::class;
    }
}

/**
 * `asset`, объект наблюдения — один полиморфный ресурс, который пишет себя сам (`insert()`, `update()`), а значения
 * проверяют классы полей слоя данных.
 *
 * Полиморфизм. `asset` — полиморфная таблица: в ней идентификатор, общие поля и вид объекта (`class`), а строку
 * продолжает дочерняя таблица своего вида с тем же `asset_id`. Модель ресурса — их LEFT JOIN, один запрос:
 *
 *     asset (asset_id, class, caption)                                      — есть у каждого объекта
 *         left join vehicle      (asset_id, start_odo, type, line_color, vin, fmobjveh_lat, fmobjveh_lon)
 *         left join fuel_station (asset_id, address, pumps)
 *
 *     class            тип JSON:API при чтении   свои атрибуты (общие: class, caption)
 *     'VEHICLE'        `vehicle`                 vehicle_type, start_odometer, line_color, vin, location
 *     'FUEL_STATION'   `fuel-station`            address, pump_count
 *
 * Описание атрибутов (строки `#[ResourceAttribute]`) — объединение атрибутов всех видов: так парсер знает каждый из них. Какие атрибуты есть у вида и
 * каким типом JSON:API он читается, говорит `KINDS`.
 *
 * Чтение (`SerializeInterface`): `serialize()` по колонке `class` выбирает тип и атрибуты (как `ValidationResource`
 * в example/polymorphic-document.php); `class` заказывает `getRequiredColumns()`. Значения из базы через классы
 * полей не проходят.
 *
 * Запись (`InsertInterface`, `UpdateInterface`): план и дерево исполнения у всех видов одни
 * (`ManualInsertResourceNode`/`ManualUpdateResourceNode`), вид объекта выбирает ветку внутри методов. При создании
 * вид называет клиент атрибутом `class` (`required`), при изменении его читает ресурс из строки `asset`; сменить
 * вид нельзя. У каждого вида свои поля, свой UseCase (`UseCase\…`) и свой репозиторий дочерней таблицы:
 *
 *     InsertOperation / UpdateOperation ($attributes: только присланное, имена API)
 *       │ вид объекта → набор атрибутов вида; атрибут чужого вида и нехватка обязательного — отказ;
 *       │ getFields(): атрибут → объект поля; отказ правила поля (`RuntimeException`) →
 *       │ `InvalidAttributeException(атрибут)` → 400 с `meta.attribute`
 *       ▼
 *     list<AssetAttribute|Nullify> + list<VehicleAttribute|Nullify> либо list<FuelStationAttribute|Nullify>
 *       │ Register…UseCase / Update…UseCase своего вида               ← код приложения, о JSON:API не знает
 *       ▼
 *     AssetRepository + VehicleRepository либо FuelStationRepository: колонки — из `#[Column]`, в UPDATE попадают
 *     только присланные поля
 *
 * Классы полей — `example/DataSource`, копия прототипа `../php-tests/src/DataSource`: класс на поле таблицы,
 * правило поля — в конструкторе (`new VinAttribute('…')` либо создаёт верное значение, либо бросает
 * `RuntimeException`), колонка — в `#[Column]`, просьба стереть поле — `Nullify`. Ресурс занимает место класса
 * запроса прототипа (`Http\UpdateVehicleRequest`). Три состояния поля при изменении: не прислано — атрибута нет в
 * `$attributes`; прислано `null` — `Nullify` (парсер пропускает `null` только у атрибута с `nullable`, это и есть
 * «поле можно стереть»); прислано значение — объект поля.
 *
 * Что проверяет кто:
 *  - парсер — документ: неизвестный ресурсу атрибут, `null` у обязательного, нет `class` при создании;
 *  - ресурс — то, что зависит от вида: атрибут принадлежит виду объекта, обязательный атрибут вида прислан при
 *    создании (`KINDS`, ключ `required`; ключ `required` описания один на все виды); и вид значения (строка, целое,
 *    объект `{lat, lon}`): парсер пропускает ресурсу со своей записью любые значения, а конструкторы полей под
 *    `strict_types` на чужой тип ответили бы `TypeError` (500);
 *  - класс поля — правило значения: длина VIN, границы одометра, широта и долгота вместе;
 *  - UseCase — то, что одному полю не видно; здесь правил нет.
 *
 * `location` — составной атрибут: в документе объект `{"lat": …, "lon": …}`, в базе две колонки, в слое данных одно
 * поле `LocationAttribute`.
 *
 * Ограничения:
 *  - при записи документ называет общий `getType()` (`asset`), хотя чтение отдаёт `vehicle`/`fuel-station`: парсер
 *    сверяет `type` с `getType()` ресурса и типов видов не знает (как и `fields` — только по `asset`);
 *  - удаления нет;
 *  - `AbstractResource::validate()` сообщает об ошибке — составной атрибут с записью требует `DeserializeInterface`, хотя
 *    при `InsertInterface` + `UpdateInterface` метод `deserialize()` никто не вызовет.
 *
 * Описание — PHP-атрибуты над классом: `#[ResourceAttribute]`, по одному на атрибут ресурса, первым идёт имя в
 * API; `type`, `nullable` и `PRIMARY` берутся из колонки сущности. Своего `getAttributes()` у ресурса нет: строки
 * читает `AbstractResource`. Связь `trips` (поездки, 1:N) описана в классе, методом `getRelationships()`.
 */
#[ResourceAttribute('id', column: AssetEntity::ASSET_ID)]
#[ResourceAttribute('class', column: AssetEntity::ASSET_CLASS, required: self::INSERT)]
#[ResourceAttribute('caption', column: AssetEntity::CAPTION)]
// машина
#[ResourceAttribute('vehicle_type', column: VehicleEntity::TYPE)]
#[ResourceAttribute('start_odometer', column: VehicleEntity::START_ODO)]
#[ResourceAttribute('line_color', column: VehicleEntity::LINE_COLOR)]
#[ResourceAttribute('vin', column: VehicleEntity::VIN)]
#[ResourceAttribute('location', column: [VehicleEntity::LATITUDE, VehicleEntity::LONGITUDE], nullable: true)]
// топливная станция
#[ResourceAttribute('address', column: FuelStationEntity::ADDRESS)]
#[ResourceAttribute('pump_count', column: FuelStationEntity::PUMPS)]
final class AssetResource extends AbstractResource implements InsertInterface, UpdateInterface, SerializeInterface
{
    /** Атрибуты, которые есть у объекта любого вида */
    private const array COMMON = ['class', 'caption'];

    /**
     * Значение колонки `class` → тип ресурса JSON:API при чтении, атрибуты вида (кроме общих) и те из них, без
     * которых объект этого вида не создать.
     *
     * @var array<string, array{type: string, attributes: list<string>, required: list<string>}>
     */
    private const array KINDS = [
        AssetClassAttribute::Vehicle->value => [
            'type' => 'vehicle',
            'attributes' => ['vehicle_type', 'start_odometer', 'line_color', 'vin', 'location'],
            'required' => ['vehicle_type'],
        ],
        AssetClassAttribute::FuelStation->value => [
            'type' => 'fuel-station',
            'attributes' => ['address', 'pump_count'],
            'required' => ['address'],
        ],
    ];

    #[\Override]
    public static function getType(): string
    {
        return 'asset';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    public function __construct(
        private readonly AssetRepository $asset_repository,
        private readonly RegisterVehicleUseCase $register_vehicle,
        private readonly UpdateVehicleUseCase $update_vehicle,
        private readonly RegisterFuelStationUseCase $register_fuel_station,
        private readonly UpdateFuelStationUseCase $update_fuel_station,
    ) {}

    /**
     * Базовая таблица и дочерние таблицы видов, каждая 1:1 по `asset_id`. LEFT: у объекта есть строка только в
     * таблице своего вида.
     */
    #[\Override]
    public static function getRelationships(): array
    {
        return [
            // поездки объекта, 1:N: trip.asset_id → asset.asset_id
            'trips' => new OneToMany(
                resource: TripResource::class,
                relation: [AssetEntity::ASSET_ID, TripEntity::ASSET_ID],
            ),
        ];
    }

    public static function getModel(): LeftJoin
    {
        return new LeftJoin(
            left: new LeftJoin(
                left: AssetEntity::class,
                right: VehicleEntity::class,
                relation: [AssetEntity::ASSET_ID, VehicleEntity::ASSET_ID],
            ),
            right: FuelStationEntity::class,
            relation: [AssetEntity::ASSET_ID, FuelStationEntity::ASSET_ID],
        );
    }

    /**
     * Без `class` ресурс не собрать: по ней `serialize()` выбирает тип и атрибуты. Клиент мог не назвать её в
     * `fields`, поэтому ресурс заказывает колонку сам.
     */
    #[\Override]
    public static function getRequiredColumns(array $fields): array
    {
        return [AssetEntity::ASSET_CLASS];
    }

    /**
     * Своя вставка: вид объекта называет атрибут `class` (без него парсер документ не пропустит); по нему — набор
     * атрибутов и UseCase. Стирать при создании нечего: атрибут с `null` (`Nullify`) значит то же, что не
     * присланный, и в UseCase не попадает.
     */
    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $attributes = $operation->attributes;
        $class = self::getAssetClass(value: $attributes['class']);
        self::checkKind(class: $class, attributes: $attributes);
        foreach (self::KINDS[$class->value]['required'] as $name) {
            if (($attributes[$name] ?? null) === null) {
                throw new InvalidAttributeException(
                    attribute: $name,
                    detail: "attribute {$name} of " . self::KINDS[$class->value]['type'] . ' is required',
                );
            }
        }

        $asset_attributes = self::getValues(fields: self::getFields(attributes: $attributes, names: ['caption']));
        $own_attributes = self::getValues(
            fields: self::getFields(attributes: $attributes, names: self::KINDS[$class->value]['attributes']),
        );
        $asset_id = match ($class) {
            AssetClassAttribute::Vehicle => $this->register_vehicle->execute(
                asset_attributes: $asset_attributes,
                vehicle_attributes: $own_attributes,
            ),
            AssetClassAttribute::FuelStation => $this->register_fuel_station->execute(
                asset_attributes: $asset_attributes,
                fuel_station_attributes: $own_attributes,
            ),
        };

        // Движку нужны только ключи созданной строки
        return [AssetEntity::ASSET_ID => $asset_id->value];
    }

    /**
     * Своё изменение: вид объекта ресурс читает из его строки (нет строки — «не найдено»); в UseCase вида уходят
     * только присланные поля, `null` в документе — просьба стереть (`Nullify`). Вид сменить нельзя: `class` в
     * документе допустим, только если совпадает с видом объекта.
     */
    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $asset_id = new AssetIdentifier($operation->identity->id);
        $class = $this->asset_repository->findClass($asset_id);
        if ($class === null) {
            // Пустые ключи — «не найдено»: движок ответит 404
            return [];
        }

        $attributes = $operation->attributes;
        if (isset($attributes['class']) && self::getAssetClass(value: $attributes['class']) !== $class) {
            throw new InvalidAttributeException(attribute: 'class', detail: 'Asset class can not be changed');
        }
        self::checkKind(class: $class, attributes: $attributes);

        $asset_attributes = self::getFields(attributes: $attributes, names: ['caption']);
        $own_attributes = self::getFields(attributes: $attributes, names: self::KINDS[$class->value]['attributes']);
        match ($class) {
            AssetClassAttribute::Vehicle => $this->update_vehicle->execute(
                asset_id: $asset_id,
                asset_attributes: $asset_attributes,
                vehicle_attributes: $own_attributes,
            ),
            AssetClassAttribute::FuelStation => $this->update_fuel_station->execute(
                asset_id: $asset_id,
                asset_attributes: $asset_attributes,
                fuel_station_attributes: $own_attributes,
            ),
        };

        return [AssetEntity::ASSET_ID => $asset_id->value];
    }

    /**
     * Чтение: `class` выбирает тип ресурса и то, какие атрибуты у него есть — общие и атрибуты своего вида;
     * колонки чужого вида не читаются. Из них выводятся только запрошенные — названные в `$fields`, в его порядке.
     * `location` — две колонки в один объект; координат нет — `null`.
     *
     * @throws LogicException значение `class` неизвестно: молча выдать ресурс без типа нельзя
     */
    #[\Override]
    public function serialize(array $tuple, array $fields): ResourceRecord
    {
        $id = (int) $tuple[AssetEntity::ASSET_ID];
        $kind = self::KINDS[$tuple[AssetEntity::ASSET_CLASS]]
            ?? throw new LogicException("Unknown class '{$tuple[AssetEntity::ASSET_CLASS]}' of asset {$id}");

        $own = [...self::COMMON, ...$kind['attributes']];
        $attributes = [];
        foreach ($fields as $name) {
            if (!\in_array($name, $own, true)) {
                continue;
            }
            if ($name === 'location') {
                $latitude = $tuple[VehicleEntity::LATITUDE];
                $longitude = $tuple[VehicleEntity::LONGITUDE];
                $attributes[$name] = $latitude === null || $longitude === null
                    ? null
                    : ['lat' => (float) $latitude, 'lon' => (float) $longitude];
                continue;
            }
            $value = $tuple[self::getAttributeColumns($name)[0]];
            $attributes[$name] = self::getAttributeType($name) === self::INT ? (int) $value : $value;
        }

        return new ResourceRecord(
            id: $id,
            type: $kind['type'],
            attributes: $attributes,
            relationships: [],
        );
    }

    /**
     * Вид объекта из атрибута `class`.
     *
     * @throws InvalidAttributeException значение не строка или такого вида нет
     */
    private static function getAssetClass(mixed $value): AssetClassAttribute
    {
        return (\is_string($value) ? AssetClassAttribute::tryFrom($value) : null)
            ?? throw new InvalidAttributeException(attribute: 'class', detail: 'Invalid asset class');
    }

    /**
     * Все присланные атрибуты принадлежат виду объекта: общие или его собственные. Парсер этого не проверит — для
     * него у ресурса есть атрибуты всех видов.
     *
     * @param array<string, mixed> $attributes атрибуты операции, имя в API → значение
     * @throws InvalidAttributeException прислан атрибут другого вида
     */
    private static function checkKind(AssetClassAttribute $class, array $attributes): void
    {
        $kind = self::KINDS[$class->value];
        foreach (array_keys($attributes) as $name) {
            if (!\in_array($name, [...self::COMMON, ...$kind['attributes']], true)) {
                throw new InvalidAttributeException(attribute: $name, detail: "{$kind['type']} has no attribute {$name}");
            }
        }
    }

    /**
     * Поля слоя данных из атрибутов операции: только присланные из названных в `$names`, в порядке документа.
     *
     * Ловится только отказ конструктора поля и разбора значения: исключения базы сюда не попадают (`PDOException`
     * тоже `RuntimeException`), UseCase вызывается снаружи этого метода.
     *
     * @param array<string, mixed> $attributes атрибуты операции, имя в API → значение
     * @param list<string>         $names      атрибуты одной таблицы
     * @return list<object> объекты полей этой таблицы и `Nullify`
     * @throws InvalidAttributeException значение не отвечает правилу поля
     */
    private static function getFields(array $attributes, array $names): array
    {
        $fields = [];
        foreach ($attributes as $name => $value) {
            if (!\in_array($name, $names, true)) {
                continue;
            }
            try {
                $fields[] = self::getField(name: $name, value: $value);
            } catch (RuntimeException $exception) {
                throw new InvalidAttributeException(attribute: $name, detail: $exception->getMessage());
            }
        }

        return $fields;
    }

    /**
     * Атрибут → поле слоя данных. Здесь видно, какое поле можно стереть: стираемое читается через
     * `Nullify::whenEmpty()` (или само отвечает `Nullify`), обязательное — строго.
     *
     * @throws RuntimeException вид значения не тот либо значение не отвечает правилу поля
     */
    private static function getField(string $name, mixed $value): object
    {
        return match ($name) {
            'caption' => Nullify::whenEmpty(class: CaptionAttribute::class, value: self::getOptionalString(value: $value)),
            'vehicle_type' => VehicleTypeAttribute::tryFrom(self::getString(value: $value))
                ?? throw new RuntimeException('Invalid vehicle type'),
            'start_odometer' => new StartOdometerAttribute(self::getInt(value: $value)),
            'line_color' => new LineColorAttribute(self::getString(value: $value)),
            'vin' => Nullify::whenEmpty(class: VinAttribute::class, value: self::getOptionalString(value: $value)),
            'location' => self::getLocation(value: $value),
            'address' => new AddressAttribute(self::getString(value: $value)),
            'pump_count' => new PumpCountAttribute(self::getInt(value: $value)),
        };
    }

    /**
     * Атрибут `location`: объект `{"lat": 56.95, "lon": 24.1}` либо `null`, чтобы стереть обе колонки.
     *
     * @throws RuntimeException значение не объект с числами `lat` и `lon` либо координаты вне границ
     */
    private static function getLocation(mixed $value): LocationAttribute|Nullify
    {
        if ($value === null) {
            return new Nullify(LocationAttribute::class);
        }
        if (!\is_array($value) || array_keys($value) !== ['lat', 'lon']) {
            throw new RuntimeException('Location must be an object with lat and lon');
        }

        return new LocationAttribute(self::getFloat(value: $value['lat']), self::getFloat(value: $value['lon']));
    }

    /**
     * Значения полей без просьб стереть: при создании стирать нечего.
     *
     * @param list<object> $fields объекты полей и `Nullify`
     * @return list<object>
     */
    private static function getValues(array $fields): array
    {
        return array_values(array_filter($fields, static fn(object $field): bool => !$field instanceof Nullify));
    }

    /**
     * Вид значения атрибута: текст. Парсер значения ресурса со своей записью не проверяет — это делает ресурс.
     *
     * @throws RuntimeException значение не строка
     */
    private static function getString(mixed $value): string
    {
        return \is_string($value) ? $value : throw new RuntimeException('Value must be a string');
    }

    /**
     * @throws RuntimeException значение не строка и не null
     */
    private static function getOptionalString(mixed $value): ?string
    {
        return $value === null ? null : self::getString(value: $value);
    }

    /**
     * @throws RuntimeException значение не целое число (строка с цифрами — тоже отказ)
     */
    private static function getInt(mixed $value): int
    {
        return \is_int($value) ? $value : throw new RuntimeException('Value must be an integer');
    }

    /**
     * Дробное число; целое тоже подходит: JSON `56` декодируется как int.
     *
     * @throws RuntimeException значение не число
     */
    private static function getFloat(mixed $value): float
    {
        return \is_int($value) || \is_float($value) ? (float) $value : throw new RuntimeException('Value must be a number');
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
    create table trip (
        trip_id integer primary key,
        asset_id integer not null references asset (asset_id) on delete cascade,
        distance integer not null
    );
    insert into asset (asset_id, class, caption) values (1, 'VEHICLE', 'Volvo FH16'), (2, 'FUEL_STATION', 'Depot station');
    insert into vehicle (asset_id, start_odo, type, line_color, vin, fmobjveh_lat, fmobjveh_lon)
        values (1, 120000, 'TRUCK', '#0000FF', 'YV2RT40A8LB123456', 56.95, 24.1);
    insert into fuel_station (asset_id, address, pumps) values (2, 'Riga, Krasta iela 1', 4);
    insert into trip (trip_id, asset_id, distance) values (1, 1, 340), (2, 1, 125);
    SQL;

/**
 * Документ `GET /assets?include=trips`: чтение движком — один запрос на все виды, тип каждого ресурса — по
 * `class`; второй запрос — поездки, связь `trips` пишет соединение.
 */
function printAssets(PDO $pdo, ArrayContainer $container): void
{
    $tree = new QueryParser()->parse(resource: AssetResource::class, query: ['include' => 'trips']);
    $plan = new SelectPlanner()->plan(tree: $tree)['sql'];
    $document = new ReaderBuilder(pdo: $pdo, container: $container)->getDocument(plan: $plan);
    $result = json_decode((string) json_encode($document), true);
    foreach ([...$result['data'], ...($result['included'] ?? [])] as $resource) {
        echo '    ', json_encode($resource, JSON_UNESCAPED_SLASHES), "\n";
    }
}

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('pragma foreign_keys = on');
$pdo->exec(SCHEMA);

// Контейнер зависимостей приложения: ресурс — со своими зависимостями (UseCase видов → репозитории)
$factory = new StatementFactory(PDOCompatible: true);
$asset_repository = new AssetRepository($pdo, $factory);
$vehicle_repository = new VehicleRepository($pdo, $factory);
$fuel_station_repository = new FuelStationRepository($pdo, $factory);
$container = new ArrayContainer(
    services: [
        new AssetResource(
            asset_repository: $asset_repository,
            register_vehicle: new RegisterVehicleUseCase(
                asset_repository: $asset_repository,
                vehicle_repository: $vehicle_repository,
            ),
            update_vehicle: new UpdateVehicleUseCase(
                asset_repository: $asset_repository,
                vehicle_repository: $vehicle_repository,
            ),
            register_fuel_station: new RegisterFuelStationUseCase(
                asset_repository: $asset_repository,
                fuel_station_repository: $fuel_station_repository,
            ),
            update_fuel_station: new UpdateFuelStationUseCase(
                asset_repository: $asset_repository,
                fuel_station_repository: $fuel_station_repository,
            ),
        ),
        new TripResource(),
    ],
);

echo "GET /assets?include=trips:\n";
printAssets(pdo: $pdo, container: $container);

// Тип в документе — общий `asset`: типов видов парсер не знает; вид объекта называет атрибут `class`
$document = [
    'data' => [
        'type' => 'asset',
        'attributes' => [
            'class' => 'VEHICLE',
            'caption' => '  Scania R500 ',
            'vehicle_type' => 'TRUCK',
            'vin' => 'XLER4X20005212345',
            'location' => ['lat' => 56.95, 'lon' => 24.1],
        ],
    ],
];
echo "\nPOST /assets\n", json_encode($document, JSON_UNESCAPED_SLASHES), "\n";

// Документ → дерево операций → план → дерево исполнения. У ресурса своя вставка — в ветви места
// ManualInsertResourceNode, таблиц под ней нет; вид объекта на план не влияет
$roots = new WriteDocumentParser()->insert(document: $document, resource: AssetResource::class);
$plan = new WritePlanner()->plan(resource: AssetResource::class, roots: $roots);
$writer = new WriterBuilder(pdo: $pdo, lock: false, container: $container)->getRoot(plan: $plan, data: $roots);

$pdo->beginTransaction();
$keys = $writer->execute();
$pdo->commit();
echo 'keys: ', json_encode($keys), "\n";

echo "\nGET /assets?include=trips:\n";
printAssets(pdo: $pdo, container: $container);
