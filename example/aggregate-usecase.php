<?php

declare(strict_types=1);

/**
 * ПРОТОТИП: один UseCase на весь агрегат. `POST /stations` создаёт топливную станцию целиком — станцию, адрес,
 * резервуары, колонки и пистолеты — одним вызовом кода приложения. Всё в одном файле, `src` не тронут; своя схема в
 * SQLite в памяти.
 *
 * Зачем. Когда каждый ресурс агрегата создаётся своим UseCase (`Resource\InsertInterface`, пример —
 * example/resource-methods.php), правила, которые связывают части между собой, проверить негде: резервуар уже
 * записан, когда приходит очередь пистолета, который на него ссылается. Отказ последнего UseCase оставляет
 * выполненными все предыдущие, включая их внешние действия. У агрегата должен быть один хозяин.
 *
 * Как. Корневой ресурс объявляет интерфейс `InsertAggregateInterface` (признак, кандидат в `src/Resource`): его
 * `insert()` получает операцию корня со всем поддеревом (`InsertOperation::$relationships` — дети, у детей — их
 * дети) и создаёт агрегат сам. Движок за детьми не идёт:
 *
 *     обычный ресурс с InsertInterface                 агрегат (InsertAggregateInterface)
 *     WriteJoinWriter pumps                            WriteOperationWriter station
 *       ├ parent: WriteJoinWriter tanks                  └ add: ManualInsertResourceWriter
 *       │   ├ parent: … station (insert())                      (лист: $station->insert(операция с поддеревом))
 *       │   └ child:  … tank    (insert())
 *       └ child: WriteJoinWriter nozzles …             узлов связей нет: детей движок не вставляет
 *
 * Что остаётся движку:
 *  - разбор документа (`WriteDocumentParser`): форма, типы ресурсов, известные атрибуты и связи, `lid` и `included`
 *    (каждый ресурс использован ровно один раз), разрешения (`METHODS`) и полнота (`required`) — у каждого ресурса
 *    агрегата, до первого запроса и до вызова UseCase. Ресурсы частей агрегата нужны как описания: своей записи у
 *    них нет;
 *  - превращение отказа UseCase в ошибку JSON:API (400) и ключи корня для ответа.
 * Что берёт на себя UseCase: правила между частями, порядок записи, все таблицы, внешние действия.
 *
 * Ссылка внутри агрегата. Связь по внешнему ключу принимает только `{type, id}` существующего ресурса, поэтому
 * пистолет не может сослаться на резервуар из того же документа по `lid`. В примере он называет резервуар деловым
 * ключом — атрибутом `tank_number`; какой это резервуар, решает UseCase.
 *
 * Дерево исполнения собрано руками. В `src` это решал бы `WritePlanner`: для ресурса с `InsertAggregateInterface`
 * в ветви `add` — тот же `ManualInsertResourceNode`, а связи места не разворачиваются в `WriteJoinNode`. Сегодня
 * планировщик построил бы для того же документа узлы связей и вставил детей второй раз — своим SQL.
 *
 * Не сделано: изменение и удаление агрегата целиком, ответ, чтение (`GET /stations`).
 *
 * Запуск: php example/aggregate-usecase.php   # вызовы UseCase — в stderr
 */

namespace Ggs\JsonApiEngine\Example\AggregateUseCase;

use DomainException;
use Ggs\JsonApiEngine\Executor\Insert\ManualInsertResourceWriter;
use Ggs\JsonApiEngine\Executor\Write\WriteInvalidAttributeException;
use Ggs\JsonApiEngine\Executor\Write\WriteOperationWriter;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Parser\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use PDO;

require __DIR__ . '/../vendor/autoload.php';

const SCHEMA = <<<'SQL'
create table stations (id integer primary key autoincrement, name text not null, code text not null unique);
create table station_addresses (station_id int primary key references stations(id), city text not null);
create table tanks (id integer primary key autoincrement, station_id int not null references stations(id), number int not null, fuel_type text not null, capacity int not null);
create table pumps (id integer primary key autoincrement, station_id int not null references stations(id), number int not null);
create table nozzles (id integer primary key autoincrement, pump_id int not null references pumps(id), tank_id int not null references tanks(id), fuel_type text not null);
SQL;

// ============================================================================================================
// Интерфейс ресурса: кандидат в `src/Resource`
// ============================================================================================================

/**
 * Ресурс — корень агрегата: его `insert()` создаёт сам ресурс вместе со всеми потомками по владению. Признак для
 * планировщика: под таким ресурсом узлы связей не строятся, детей движок не вставляет — они уже в операции
 * (`InsertOperation::$relationships`), и распорядиться ими должен метод.
 *
 * Своего метода нет: контракт — `InsertInterface::insert()`, меняется только то, что в нём считается «своей
 * моделью». Ключи в ответе — первичный ключ корня; ключи для привязки детей не нужны.
 */
interface InsertAggregateInterface extends InsertInterface
{
}

// ============================================================================================================
// Клиентский код примера: агрегат и его UseCase
// ============================================================================================================

/** Резервуар станции в терминах приложения. */
final readonly class TankDraft
{
    public function __construct(
        public int $number,
        public string $fuel_type,
        public int $capacity,
    ) {}
}

/** Пистолет колонки: резервуар назван его номером на станции. */
final readonly class NozzleDraft
{
    public function __construct(
        public int $tank_number,
        public string $fuel_type,
    ) {}
}

/** Колонка с пистолетами. */
final readonly class PumpDraft
{
    /**
     * @param list<NozzleDraft> $nozzles
     */
    public function __construct(
        public int $number,
        public array $nozzles,
    ) {}
}

/** Станция целиком — то, что UseCase получает на вход. О JSON:API и движке ничего не знает. */
final readonly class StationDraft
{
    /**
     * @param list<TankDraft> $tanks
     * @param list<PumpDraft> $pumps
     */
    public function __construct(
        public string $name,
        public string $code,
        public string $city,
        public array $tanks,
        public array $pumps,
    ) {}
}

/**
 * Отказ UseCase: какая часть станции не годится и почему. Часть названа в терминах приложения (`tanks`, `pumps`).
 */
final class StationRejectedException extends DomainException
{
    public function __construct(
        public readonly string $part,
        string $reason,
    ) {
        parent::__construct($reason);
    }
}

/**
 * Сторонний код приложения — UseCase «зарегистрировать станцию». Единственный хозяин агрегата: сначала проверяет
 * станцию целиком, потом пишет все таблицы, в конце выполняет внешнее действие. Отказ возможен только на первом
 * шаге — до первой записи и до внешнего действия. Работает в транзакции вызывающего.
 */
final class RegisterStationUseCase
{
    /** @var list<string> внешние действия, которые база не откатит (в примере — просто список) */
    public array $external = [];

    public function __construct(
        private readonly PDO $pdo,
    ) {}

    /**
     * @return int id созданной станции
     * @throws StationRejectedException станция не согласована; ничего не записано
     */
    public function execute(StationDraft $station): int
    {
        error_log("RegisterStationUseCase::execute(code: {$station->code})");
        $this->check(station: $station);

        $this->pdo->prepare('insert into stations (name, code) values (?, ?)')->execute([$station->name, $station->code]);
        $station_id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('insert into station_addresses (station_id, city) values (?, ?)')->execute([$station_id, $station->city]);

        $tank_ids = [];
        foreach ($station->tanks as $tank) {
            $this->pdo
                ->prepare('insert into tanks (station_id, number, fuel_type, capacity) values (?, ?, ?, ?)')
                ->execute([$station_id, $tank->number, $tank->fuel_type, $tank->capacity]);
            $tank_ids[$tank->number] = (int) $this->pdo->lastInsertId();
        }
        foreach ($station->pumps as $pump) {
            $this->pdo->prepare('insert into pumps (station_id, number) values (?, ?)')->execute([$station_id, $pump->number]);
            $pump_id = (int) $this->pdo->lastInsertId();
            foreach ($pump->nozzles as $nozzle) {
                $this->pdo
                    ->prepare('insert into nozzles (pump_id, tank_id, fuel_type) values (?, ?, ?)')
                    ->execute([$pump_id, $tank_ids[$nozzle->tank_number], $nozzle->fuel_type]);
            }
        }
        error_log('    station, address, ' . \count($station->tanks) . ' tanks, ' . \count($station->pumps) . ' pumps written');

        // Внешнее действие — последним: к этому моменту станция проверена и записана целиком
        $this->external[] = "fiscal service: station {$station->code} registered";

        return $station_id;
    }

    /**
     * Правила, которые связывают части станции между собой: их не проверить, создавая части по одной.
     *
     * @throws StationRejectedException
     */
    private function check(StationDraft $station): void
    {
        $fuel_types = [];
        foreach ($station->tanks as $tank) {
            if (isset($fuel_types[$tank->number])) {
                throw new StationRejectedException(part: 'tanks', reason: "tank number {$tank->number} is used twice");
            }
            if ($tank->capacity <= 0) {
                throw new StationRejectedException(part: 'tanks', reason: "tank {$tank->number}: capacity must be positive");
            }
            $fuel_types[$tank->number] = $tank->fuel_type;
        }
        $pump_numbers = [];
        foreach ($station->pumps as $pump) {
            if (isset($pump_numbers[$pump->number])) {
                throw new StationRejectedException(part: 'pumps', reason: "pump number {$pump->number} is used twice");
            }
            $pump_numbers[$pump->number] = true;
            foreach ($pump->nozzles as $nozzle) {
                $tank_fuel_type = $fuel_types[$nozzle->tank_number]
                    ?? throw new StationRejectedException(
                        part: 'pumps',
                        reason: "pump {$pump->number}: no tank number {$nozzle->tank_number} on the station",
                    );
                if ($tank_fuel_type !== $nozzle->fuel_type) {
                    throw new StationRejectedException(
                        part: 'pumps',
                        reason: "pump {$pump->number}: nozzle sells {$nozzle->fuel_type}, tank {$nozzle->tank_number} holds {$tank_fuel_type}",
                    );
                }
            }
        }
        $used = $this->pdo->prepare('select 1 from stations where code = ?');
        $used->execute([$station->code]);
        if ($used->fetchColumn() !== false) {
            throw new StationRejectedException(part: 'code', reason: "station code {$station->code} is taken");
        }
    }
}

// ============================================================================================================
// Сущности и ресурсы
// ============================================================================================================

final class StationsEntity extends DatabaseEntitySource
{
    public const string TABLE = 'stations';

    public const string ID = 'id';
    public const string NAME = 'name';
    public const string CODE = 'code';

    public const array COLUMNS = [
        self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
        self::NAME => ['type' => self::STRING],
        self::CODE => ['type' => self::STRING, 'unique' => true],
    ];
}

final class StationAddressesEntity extends DatabaseEntitySource
{
    public const string TABLE = 'station_addresses';

    public const string STATION_ID = 'station_id';
    public const string CITY = 'city';

    public const array COLUMNS = [
        self::STATION_ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
        self::CITY => ['type' => self::STRING],
    ];
}

final class TanksEntity extends DatabaseEntitySource
{
    public const string TABLE = 'tanks';

    public const string ID = 'id';
    public const string STATION_ID = 'station_id';
    public const string NUMBER = 'number';
    public const string FUEL_TYPE = 'fuel_type';
    public const string CAPACITY = 'capacity';

    public const array COLUMNS = [
        self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
        self::STATION_ID => ['type' => self::INT, 'constraint' => self::FOREIGN, 'references' => StationsEntity::class],
        self::NUMBER => ['type' => self::INT],
        self::FUEL_TYPE => ['type' => self::STRING],
        self::CAPACITY => ['type' => self::INT],
    ];
}

final class PumpsEntity extends DatabaseEntitySource
{
    public const string TABLE = 'pumps';

    public const string ID = 'id';
    public const string STATION_ID = 'station_id';
    public const string NUMBER = 'number';

    public const array COLUMNS = [
        self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
        self::STATION_ID => ['type' => self::INT, 'constraint' => self::FOREIGN, 'references' => StationsEntity::class],
        self::NUMBER => ['type' => self::INT],
    ];
}

final class NozzlesEntity extends DatabaseEntitySource
{
    public const string TABLE = 'nozzles';

    public const string ID = 'id';
    public const string PUMP_ID = 'pump_id';
    public const string TANK_ID = 'tank_id';
    public const string FUEL_TYPE = 'fuel_type';

    public const array COLUMNS = [
        self::ID => ['type' => self::INT, 'constraint' => self::PRIMARY],
        self::PUMP_ID => ['type' => self::INT, 'constraint' => self::FOREIGN, 'references' => PumpsEntity::class],
        self::TANK_ID => ['type' => self::INT, 'constraint' => self::FOREIGN, 'references' => TanksEntity::class],
        self::FUEL_TYPE => ['type' => self::STRING],
    ];
}

/**
 * `station` — корень агрегата (`InsertAggregateInterface`): `insert()` переводит операцию со всем поддеревом в
 * `StationDraft` и вызывает один UseCase. Полноту документа (обязательные атрибуты и связи) объявляет описание —
 * её до вызова метода проверяет парсер.
 */
final class StationResource extends Resource implements InsertAggregateInterface
{
    public const string TYPE = 'station';

    public const int METHODS = self::INSERT;

    public const string ID = 'id';
    public const string NAME = 'name';
    public const string CODE = 'code';
    public const string ADDRESS = 'address';
    public const string TANKS = 'tanks';
    public const string PUMPS = 'pumps';

    public const array ATTRIBUTES = [
        self::ID => ['column' => StationsEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::NAME => ['column' => StationsEntity::NAME, 'type' => self::STRING, 'required' => self::INSERT],
        self::CODE => ['column' => StationsEntity::CODE, 'type' => self::STRING, 'required' => self::INSERT],
    ];

    public function __construct(
        private readonly RegisterStationUseCase $register_station,
    ) {}

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            self::ADDRESS => new OneToOne(
                resource: AddressResource::class,
                relation: [StationsEntity::ID, StationAddressesEntity::STATION_ID],
                required: self::INSERT,
            ),
            self::TANKS => new OneToMany(
                resource: TankResource::class,
                relation: [StationsEntity::ID, TanksEntity::STATION_ID],
                required: self::INSERT,
            ),
            self::PUMPS => new OneToMany(
                resource: PumpResource::class,
                relation: [StationsEntity::ID, PumpsEntity::STATION_ID],
                required: self::INSERT,
            ),
        ];
    }

    public static function getModel(): string
    {
        return StationsEntity::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        // Обязательные атрибуты и связи уже проверил парсер: здесь они есть и не пусты
        $address = self::getChildren(operation: $operation, relationship: self::ADDRESS)[0];
        $station = new StationDraft(
            name: (string) $operation->attributes[self::NAME],
            code: (string) $operation->attributes[self::CODE],
            city: (string) $address->attributes[AddressResource::CITY],
            tanks: array_map(
                static fn(InsertOperation $tank): TankDraft => new TankDraft(
                    number: (int) $tank->attributes[TankResource::NUMBER],
                    fuel_type: (string) $tank->attributes[TankResource::FUEL_TYPE],
                    capacity: (int) $tank->attributes[TankResource::CAPACITY],
                ),
                self::getChildren(operation: $operation, relationship: self::TANKS),
            ),
            pumps: array_map(
                static fn(InsertOperation $pump): PumpDraft => new PumpDraft(
                    number: (int) $pump->attributes[PumpResource::NUMBER],
                    nozzles: array_map(
                        static fn(InsertOperation $nozzle): NozzleDraft => new NozzleDraft(
                            tank_number: (int) $nozzle->attributes[NozzleResource::TANK_NUMBER],
                            fuel_type: (string) $nozzle->attributes[NozzleResource::FUEL_TYPE],
                        ),
                        self::getChildren(operation: $pump, relationship: PumpResource::NOZZLES),
                    ),
                ),
                self::getChildren(operation: $operation, relationship: self::PUMPS),
            ),
        );

        try {
            return [StationsEntity::ID => $this->register_station->execute(station: $station)];
        } catch (StationRejectedException $exception) {
            // Отказ UseCase → ошибка для клиента (400): часть станции — имя связи или атрибута ресурса
            throw new InvalidAttributeException(
                attribute: $exception->part,
                detail: $exception->getMessage(),
            );
        }
    }

    /**
     * Новые дети связи из операции: у вставляемого ресурса другие и не бывают.
     *
     * @return list<InsertOperation>
     */
    private static function getChildren(InsertOperation $operation, string $relationship): array
    {
        return array_values(array_filter(
            $operation->getRelationship(name: $relationship)?->children ?? [],
            static fn(WriteOperation $child): bool => $child instanceof InsertOperation,
        ));
    }
}

/** `address` — часть агрегата: только описание, своей записи нет. */
final class AddressResource extends Resource
{
    public const string TYPE = 'address';

    public const int METHODS = self::INSERT;

    public const string ID = 'id';
    public const string CITY = 'city';

    public const array ATTRIBUTES = [
        self::ID => ['column' => StationAddressesEntity::STATION_ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::CITY => ['column' => StationAddressesEntity::CITY, 'type' => self::STRING, 'required' => self::INSERT],
    ];

    public static function getModel(): string
    {
        return StationAddressesEntity::class;
    }
}

/** `tank` — часть агрегата: только описание. */
final class TankResource extends Resource
{
    public const string TYPE = 'tank';

    public const int METHODS = self::INSERT;

    public const string ID = 'id';
    public const string NUMBER = 'number';
    public const string FUEL_TYPE = 'fuel_type';
    public const string CAPACITY = 'capacity';

    public const array ATTRIBUTES = [
        self::ID => ['column' => TanksEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::NUMBER => ['column' => TanksEntity::NUMBER, 'type' => self::INT, 'required' => self::INSERT],
        self::FUEL_TYPE => ['column' => TanksEntity::FUEL_TYPE, 'type' => self::STRING, 'required' => self::INSERT],
        self::CAPACITY => ['column' => TanksEntity::CAPACITY, 'type' => self::INT, 'required' => self::INSERT],
    ];

    public static function getModel(): string
    {
        return TanksEntity::class;
    }
}

/** `pump` — часть агрегата: только описание; у колонки должен быть хотя бы один пистолет. */
final class PumpResource extends Resource
{
    public const string TYPE = 'pump';

    public const int METHODS = self::INSERT;

    public const string ID = 'id';
    public const string NUMBER = 'number';
    public const string NOZZLES = 'nozzles';

    public const array ATTRIBUTES = [
        self::ID => ['column' => PumpsEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::NUMBER => ['column' => PumpsEntity::NUMBER, 'type' => self::INT, 'required' => self::INSERT],
    ];

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            self::NOZZLES => new OneToMany(
                resource: NozzleResource::class,
                relation: [PumpsEntity::ID, NozzlesEntity::PUMP_ID],
                required: self::INSERT,
            ),
        ];
    }

    public static function getModel(): string
    {
        return PumpsEntity::class;
    }
}

/**
 * `nozzle` — часть агрегата: только описание. Резервуар назван атрибутом `tank_number` (номер резервуара на
 * станции), а не связью: связь по внешнему ключу не принимает `lid` ресурса из того же документа. Колонка атрибута —
 * `tank_id`: в неё UseCase запишет id найденного резервуара.
 */
final class NozzleResource extends Resource
{
    public const string TYPE = 'nozzle';

    public const int METHODS = self::INSERT;

    public const string ID = 'id';
    public const string FUEL_TYPE = 'fuel_type';
    public const string TANK_NUMBER = 'tank_number';

    public const array ATTRIBUTES = [
        self::ID => ['column' => NozzlesEntity::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::FUEL_TYPE => ['column' => NozzlesEntity::FUEL_TYPE, 'type' => self::STRING, 'required' => self::INSERT],
        self::TANK_NUMBER => ['column' => NozzlesEntity::TANK_ID, 'type' => self::INT, 'required' => self::INSERT],
    ];

    public static function getModel(): string
    {
        return NozzlesEntity::class;
    }
}

// ============================================================================================================
// Пример: POST /stations
// ============================================================================================================

/**
 * Документ станции: адрес, два резервуара (А95 и ДТ), две колонки по два пистолета.
 *
 * @return array<string, mixed>
 */
function getDocument(): array
{
    return [
        'data' => [
            'type' => 'station',
            'attributes' => ['name' => 'Station One', 'code' => 'ST-1'],
            'relationships' => [
                'address' => ['data' => ['type' => 'address', 'lid' => 'a1']],
                'tanks' => ['data' => [['type' => 'tank', 'lid' => 't1'], ['type' => 'tank', 'lid' => 't2']]],
                'pumps' => ['data' => [['type' => 'pump', 'lid' => 'p1'], ['type' => 'pump', 'lid' => 'p2']]],
            ],
        ],
        'included' => [
            ['type' => 'address', 'lid' => 'a1', 'attributes' => ['city' => 'Riga']],
            ['type' => 'tank', 'lid' => 't1', 'attributes' => ['number' => 1, 'fuel_type' => 'A95', 'capacity' => 20000]],
            ['type' => 'tank', 'lid' => 't2', 'attributes' => ['number' => 2, 'fuel_type' => 'DT', 'capacity' => 30000]],
            [
                'type' => 'pump',
                'lid' => 'p1',
                'attributes' => ['number' => 1],
                'relationships' => ['nozzles' => ['data' => [['type' => 'nozzle', 'lid' => 'n1'], ['type' => 'nozzle', 'lid' => 'n2']]]],
            ],
            [
                'type' => 'pump',
                'lid' => 'p2',
                'attributes' => ['number' => 2],
                'relationships' => ['nozzles' => ['data' => [['type' => 'nozzle', 'lid' => 'n3'], ['type' => 'nozzle', 'lid' => 'n4']]]],
            ],
            ['type' => 'nozzle', 'lid' => 'n1', 'attributes' => ['fuel_type' => 'A95', 'tank_number' => 1]],
            ['type' => 'nozzle', 'lid' => 'n2', 'attributes' => ['fuel_type' => 'DT', 'tank_number' => 2]],
            ['type' => 'nozzle', 'lid' => 'n3', 'attributes' => ['fuel_type' => 'A95', 'tank_number' => 1]],
            ['type' => 'nozzle', 'lid' => 'n4', 'attributes' => ['fuel_type' => 'DT', 'tank_number' => 2]],
        ],
    ];
}

/**
 * Один запрос `POST /stations` на чистой базе: разбор → дерево исполнения → выполнение в транзакции. Печатает исход,
 * число строк в таблицах и внешние действия.
 *
 * @param array<string, mixed> $document
 */
function run(string $title, array $document, bool $explain = false): void
{
    echo "\n######## {$title}\n";
    error_log("######## {$title}");

    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec(SCHEMA);
    $register_station = new RegisterStationUseCase(
        pdo: $pdo,
    );
    // Объект ресурса с зависимостью: в приложении его создаёт контейнер зависимостей
    $station = new StationResource(
        register_station: $register_station,
    );

    $pdo->beginTransaction();
    try {
        // Движок: весь документ проверен до первого запроса — форма, типы, lid, METHODS, required
        $roots = new WriteDocumentParser()->insert(document: $document, resource: StationResource::class);
        // Дерево агрегата: лист с методом корня, узлов связей нет — детей движок не вставляет
        $writer = new WriteRootWriter(
            root: new WriteOperationWriter(
                resource: StationResource::class,
                add: new ManualInsertResourceWriter(
                    resource: $station,
                ),
                update: null,
                keep: null,
                remove: null,
            ),
            data: $roots,
            route: null,
        );
        if ($explain) {
            echo json_encode($writer->explain(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
        }
        $keys = $writer->execute();
        $pdo->commit();
        echo 'keys: ', json_encode($keys), "\n";
    } catch (InvalidDocumentException | WriteInvalidAttributeException $exception) {
        $pdo->rollBack();
        echo 'rejected: ', json_encode($exception->toError(), JSON_UNESCAPED_SLASHES), "\n";
    }

    $rows = [];
    foreach (['stations', 'station_addresses', 'tanks', 'pumps', 'nozzles'] as $table) {
        $rows[] = "{$table}=" . $pdo->query("select count(*) from {$table}")->fetchColumn();
    }
    echo 'database: ', implode(' ', $rows), "\n";
    echo 'external: ', $register_station->external === [] ? '-' : implode('; ', $register_station->external), "\n";
}

foreach ([StationResource::class, AddressResource::class, TankResource::class, PumpResource::class, NozzleResource::class] as $resource) {
    $resource::validate();
}

// 1. Полная согласованная станция: один вызов UseCase, девять ресурсов документа
run(title: '1. full station: one use case call writes the whole aggregate', document: getDocument(), explain: true);

// 2. Неполный документ отклоняет парсер (required): UseCase не вызывается
$document = getDocument();
unset($document['data']['relationships']['tanks']);
$document['included'] = array_values(array_filter(
    $document['included'],
    static fn(array $resource): bool => $resource['type'] !== 'tank',
));
run(title: '2. no tanks: rejected by the parser (required), the use case is not called', document: $document);

// 3. Колонка без пистолетов — тоже парсер: правило объявлено у ресурса колонки
$document = getDocument();
unset($document['included'][4]['relationships']);
$document['included'] = array_values(array_filter(
    $document['included'],
    static fn(array $resource): bool => !\in_array($resource['lid'], ['n3', 'n4'], true),
));
run(title: '3. pump p2 without nozzles: rejected by the parser (required)', document: $document);

// 4. Правило между частями: пистолет продаёт ДТ из резервуара с А95 — отказывает UseCase, до первой записи
$document = getDocument();
$document['included'][8]['attributes']['tank_number'] = 1;
run(title: '4. nozzle n4 sells DT from the A95 tank: rejected by the use case, nothing is written', document: $document);

// 5. Пистолет называет резервуар, которого на станции нет
$document = getDocument();
$document['included'][5]['attributes']['tank_number'] = 7;
run(title: '5. nozzle n1 names tank 7 that is not on the station: rejected by the use case', document: $document);

// 6. Два резервуара с одним номером
$document = getDocument();
$document['included'][2]['attributes']['number'] = 1;
run(title: '6. two tanks with number 1: rejected by the use case', document: $document);
