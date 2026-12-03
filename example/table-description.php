<?php

declare(strict_types=1);

/**
 * НАБРОСОК: как выглядит описание одной таблицы, если базу описывают три слоя — классы атрибутов, сущность и
 * ресурс. Таблица гипотетическая: водитель, 10 колонок. Параметр `class` в `#[EntityAttribute]` движок пока не
 * читает — что он мог бы с ним делать, показывают две функции в конце файла.
 *
 *     create table driver (
 *         driver_id            integer primary key,
 *         first_name           varchar(50)  not null,
 *         last_name            varchar(50)  not null,
 *         phone                varchar(20),
 *         email                varchar(100) unique,
 *         license_number       varchar(20)  not null unique,
 *         license_category     driver_license_category not null,     -- B, C, CE, D
 *         license_valid_until  date,
 *         home_lat             double precision,
 *         home_lon             double precision
 *     );
 *
 * Кто что описывает — каждый факт записан один раз, кроме имени колонки (оно в `#[Column]` и в сущности; их сверяет
 * `checkDescription()`):
 *
 *     класс атрибута   значение одной колонки (или группы колонок): его правило — в конструкторе, имя колонки —
 *     (слой данных)    в `#[Column]`, таблица — маркер `DriverAttribute`. О JSON:API, `null` и ключах не знает
 *
 *     сущность         таблица: имя, колонки, тип хранения, ключи, уникальность, `nullable` — и ссылка `class` на
 *     (src/Model)      класс атрибута, которым проверяется значение колонки. Две колонки с одним классом — одно
 *                      значение (`home_lat` + `home_lon` → `HomeLocationAttribute`)
 *
 *     ресурс           что видит клиент: тип JSON:API, имена атрибутов (строки `#[ResourceAttribute]` над
 *     (JSON:API)       классом), какая колонка за каким атрибутом, что
 *                      можно стереть (`nullable`), что обязательно прислать (`required`), по чему фильтровать.
 *                      Правил значений и своих `insert()`/`update()` у него нет
 *
 * Что движок мог бы делать по параметру `class` (сейчас не делает):
 *  - при записи — перед SQL создавать объект атрибута из присланного значения; отказ конструктора — 400 с именем
 *    атрибута API. Значение сначала приводится по `type` колонки (строка даты → `DateTimeImmutable`), потом
 *    проверяется классом: тип хранения знает сущность, правило — класс;
 *  - составной атрибут (`column` — список колонок) собирать сам: значения в порядке колонок — аргументы конструктора класса;
 *  - в тестах (`validate()`) сверять `#[Column]` класса с колонкой сущности.
 *
 * Вопросы, которые набросок не решает:
 *  - контракт класса атрибута для `src`: здесь отказом клиента считается `RuntimeException` из конструктора, но
 *    это слишком широкий класс (`PDOException` — тоже он);
 *  - сегодня `AbstractResource::validate()` требует для составного атрибута `SerializeInterface` и
 *    `DeserializeInterface` — с классом атрибута они были бы не нужны;
 *  - проверять ли значения при чтении.
 *
 * Запуск: php example/table-description.php
 */

namespace Ggs\JsonApiEngine\Example\TableDescription;

use DateTimeImmutable;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\DataSource\Column;
use Ggs\JsonApiEngine\Example\DataSource\Columns;
use Ggs\JsonApiEngine\Example\DataSource\NumberValue;
use Ggs\JsonApiEngine\Example\DataSource\StringValue;
use Ggs\JsonApiEngine\Model\DatabaseEntitySource;
use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use RuntimeException;

require __DIR__ . '/../vendor/autoload.php';

// ============================================================================================================
// 1. Классы атрибутов таблицы `driver` (слой данных; в приложении — директория DataSource/Driver, класс на файл)
// ============================================================================================================

/**
 * Значение одного поля таблицы `driver`. Маркер таблицы.
 */
interface DriverAttribute {}

/**
 * Идентификатор водителя (`driver_id`): границы колонки `integer`.
 */
final readonly class DriverIdentifier implements NumberValue
{
    public function __construct(
        #[Column('driver_id')]
        public int $value,
    ) {
        if ($value < 1 || $value > 2147483647) {
            throw new RuntimeException('Invalid identifier');
        }
    }
}

/**
 * Имя: не пустое, не длиннее колонки `character varying(50)`.
 */
final readonly class FirstNameAttribute implements DriverAttribute, StringValue
{
    #[Column('first_name')]
    public string $value;

    public function __construct(string $value)
    {
        $this->value = getText(value: $value, max_length: 50, name: 'first name');
    }
}

/**
 * Фамилия: не пустая, не длиннее колонки `character varying(50)`.
 */
final readonly class LastNameAttribute implements DriverAttribute, StringValue
{
    #[Column('last_name')]
    public string $value;

    public function __construct(string $value)
    {
        $this->value = getText(value: $value, max_length: 50, name: 'last name');
    }
}

/**
 * Телефон в международной записи: `+` и от 8 до 15 цифр; пробелы и дефисы отбрасываются.
 */
final readonly class PhoneAttribute implements DriverAttribute, StringValue
{
    #[Column('phone')]
    public string $value;

    public function __construct(string $value)
    {
        $value = (string) preg_replace('/[\s-]+/', '', $value);
        if (preg_match('/^\+\d{8,15}$/', $value) !== 1) {
            throw new RuntimeException('Invalid phone');
        }

        $this->value = $value;
    }
}

/**
 * Адрес почты: хранится в нижнем регистре, не длиннее колонки `character varying(100)`.
 */
final readonly class EmailAttribute implements DriverAttribute, StringValue
{
    #[Column('email')]
    public string $value;

    public function __construct(string $value)
    {
        $value = strtolower(trim($value));
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false || \strlen($value) > 100) {
            throw new RuntimeException('Invalid email');
        }

        $this->value = $value;
    }
}

/**
 * Номер водительского удостоверения: латинские буквы и цифры, от 5 до 20 знаков, в верхнем регистре.
 */
final readonly class LicenseNumberAttribute implements DriverAttribute, StringValue
{
    #[Column('license_number')]
    public string $value;

    public function __construct(string $value)
    {
        $value = strtoupper(trim($value));
        if (preg_match('/^[A-Z0-9]{5,20}$/', $value) !== 1) {
            throw new RuntimeException('Invalid license number');
        }

        $this->value = $value;
    }
}

/**
 * Категория удостоверения: значения типа базы данных `driver_license_category`.
 */
#[Column('license_category')]
enum LicenseCategoryAttribute: string implements DriverAttribute, StringValue
{
    case B = 'B';
    case C = 'C';
    case CE = 'CE';
    case D = 'D';
}

/**
 * Срок действия удостоверения: дата не раньше 1950 года. Истекло ли удостоверение, класс не судит — это правило
 * операции (UseCase), а не значения.
 */
final readonly class LicenseValidUntilAttribute implements DriverAttribute
{
    public function __construct(
        #[Column('license_valid_until')]
        public DateTimeImmutable $value,
    ) {
        if ((int) $value->format('Y') < 1950) {
            throw new RuntimeException('Invalid license expiry date');
        }
    }
}

/**
 * Домашний адрес водителя на карте: широта и долгота в градусах. Две колонки — одно значение: координаты всегда
 * заданы обе и проверяются вместе.
 */
final readonly class HomeLocationAttribute implements DriverAttribute
{
    public function __construct(
        #[Column('home_lat')]
        public float $latitude,
        #[Column('home_lon')]
        public float $longitude,
    ) {
        // сравнения записаны так, чтобы NAN и INF тоже не проходили
        if (!($latitude >= -90.0 && $latitude <= 90.0) || !($longitude >= -180.0 && $longitude <= 180.0)) {
            throw new RuntimeException('Invalid home location');
        }
    }
}

/**
 * Общее правило текстовых полей: пробелы по краям отбрасываются, значение не пустое и помещается в колонку.
 *
 * @throws RuntimeException
 */
function getText(string $value, int $max_length, string $name): string
{
    $value = trim($value);
    if ($value === '' || mb_strlen($value) > $max_length) {
        throw new RuntimeException("Invalid {$name}");
    }

    return $value;
}

// ============================================================================================================
// 2. Сущность: таблица
// ============================================================================================================

/**
 * Таблица `driver`. В описании колонки (`#[EntityAttribute]`) задан параметр `class` — класс атрибута, которым проверяется её
 * значение. `home_lat` и `home_lon` называют один класс: это одно значение из двух колонок.
 */
final class DriverEntity extends DatabaseEntitySource
{
    public const array TABLE = ['driver'];

    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY, class: DriverIdentifier::class)]
    public const string DRIVER_ID = 'driver_id';

    #[EntityAttribute(type: self::STRING, class: FirstNameAttribute::class)]
    public const string FIRST_NAME = 'first_name';

    #[EntityAttribute(type: self::STRING, class: LastNameAttribute::class)]
    public const string LAST_NAME = 'last_name';

    #[EntityAttribute(type: self::STRING, nullable: true, class: PhoneAttribute::class)]
    public const string PHONE = 'phone';

    #[EntityAttribute(type: self::STRING, nullable: true, unique: true, class: EmailAttribute::class)]
    public const string EMAIL = 'email';

    #[EntityAttribute(type: self::STRING, unique: true, class: LicenseNumberAttribute::class)]
    public const string LICENSE_NUMBER = 'license_number';

    #[EntityAttribute(type: self::STRING, class: LicenseCategoryAttribute::class)]
    public const string LICENSE_CATEGORY = 'license_category';

    #[EntityAttribute(type: self::DATE, nullable: true, class: LicenseValidUntilAttribute::class)]
    public const string LICENSE_VALID_UNTIL = 'license_valid_until';

    #[EntityAttribute(type: self::FLOAT, nullable: true, class: HomeLocationAttribute::class)]
    public const string HOME_LAT = 'home_lat';

    #[EntityAttribute(type: self::FLOAT, nullable: true, class: HomeLocationAttribute::class)]
    public const string HOME_LON = 'home_lon';
}

// ============================================================================================================
// 3. Ресурс: что видит клиент
// ============================================================================================================

/**
 * `driver`: водитель. Только описание — своих `insert()`/`update()` нет, значения проверяли бы классы атрибутов
 * по параметру `class` сущности. Имена атрибутов API не обязаны совпадать с колонками (`valid_until`, `home`).
 *
 * Имя атрибута записано один раз — первым аргументом `#[ResourceAttribute]`; констант имён у атрибутов нет, как и
 * во всём проекте.
 */
#[ResourceAttribute('id', column: DriverEntity::DRIVER_ID)]
#[ResourceAttribute('first_name', column: DriverEntity::FIRST_NAME, required: self::INSERT)]
#[ResourceAttribute('last_name', column: DriverEntity::LAST_NAME, required: self::INSERT, filter: [Operator::Eq], sort: true)]
#[ResourceAttribute('phone', column: DriverEntity::PHONE)]
#[ResourceAttribute('email', column: DriverEntity::EMAIL)]
#[ResourceAttribute('license_number', column: DriverEntity::LICENSE_NUMBER, required: self::INSERT, filter: [Operator::Eq])]
#[ResourceAttribute('license_category', column: DriverEntity::LICENSE_CATEGORY, required: self::INSERT, filter: [Operator::Eq, Operator::Ne])]
#[ResourceAttribute('valid_until', column: DriverEntity::LICENSE_VALID_UNTIL, filter: [Operator::Gte, Operator::Lt])]
#[ResourceAttribute('home', column: [DriverEntity::HOME_LAT, DriverEntity::HOME_LON], type: self::FLOAT, nullable: true)]
final class DriverResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'driver';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return DriverEntity::class;
    }
}

// ============================================================================================================
// 4. Что движок мог бы делать по параметру `class` (набросок: две функции вместо кода в src)
// ============================================================================================================

/**
 * Сверка описаний, место — `validate()` сущности в тестах: каждая колонка с ключом `class` названа в `#[Column]`
 * своего класса, и все колонки класса есть в сущности с тем же классом.
 *
 * @param class-string<DatabaseEntitySource> $entity
 * @return list<string> ошибки
 */
function checkDescription(string $entity): array
{
    $errors = [];
    foreach ($entity::getColumns() as $name => $description) {
        $class = $description['class'] ?? null;
        if ($class === null) {
            continue;
        }
        $class_columns = array_values(Columns::of($class));
        if (!\in_array($entity::getColumn($name), $class_columns, true)) {
            $errors[] = "column {$name}: {$class} declares " . implode(', ', $class_columns);
        }
        foreach ($class_columns as $column) {
            if (($entity::getColumns()[$column]['class'] ?? null) !== $class) {
                $errors[] = "column {$column} of {$class} is not declared with this class in {$entity}";
            }
        }
    }

    return $errors;
}

/**
 * Проверка присланных атрибутов, место — запись движка перед SQL: атрибут → его колонки → класс атрибута из
 * сущности → объект. `null` класс не видит: можно ли его прислать, уже решил парсер по `nullable`.
 *
 * @param class-string<AbstractResource>       $resource
 * @param class-string<DatabaseEntitySource>   $entity     сущность колонок (у ресурса из одной таблицы — модель)
 * @param array<string, mixed>                 $attributes присланные атрибуты, имя в API → значение
 * @return array{fields: list<object>, errors: array<string, string>} объекты атрибутов и отказы по именам API
 */
function getFields(string $resource, string $entity, array $attributes): array
{
    $fields = [];
    $errors = [];
    foreach ($attributes as $name => $value) {
        if ($value === null) {
            continue;
        }
        $columns = $resource::getAttributeColumns($name);
        $class = $entity::getColumns()[$columns[0]]['class'];
        try {
            $fields[] = getField(class: $class, type: $entity::getColumns()[$columns[0]]['type'], value: $value);
        } catch (RuntimeException $exception) {
            $errors[$name] = $exception->getMessage();
        }
    }

    return ['fields' => $fields, 'errors' => $errors];
}

/**
 * Объект атрибута из значения документа: значение приводится по типу колонки, потом его проверяет класс.
 * Составное значение — объект документа, его члены идут в конструктор в порядке колонок.
 *
 * @param class-string $class
 * @throws RuntimeException значение не того вида либо не отвечает правилу класса
 */
function getField(string $class, string $type, mixed $value): object
{
    if (enum_exists($class)) {
        return (\is_string($value) ? $class::tryFrom($value) : null) ?? throw new RuntimeException('Unknown value');
    }
    $values = \is_array($value) ? array_values($value) : [$value];
    if (\count($values) !== \count(Columns::of($class))) {
        throw new RuntimeException('Wrong number of values');
    }

    return new $class(...array_map(static fn(mixed $item): mixed => getCastValue(type: $type, value: $item), $values));
}

/**
 * Значение документа в типе колонки сущности.
 *
 * @throws RuntimeException вид значения не подходит колонке
 */
function getCastValue(string $type, mixed $value): mixed
{
    if ($type === DatabaseEntitySource::INT && \is_int($value)) {
        return $value;
    }
    if ($type === DatabaseEntitySource::FLOAT && (\is_int($value) || \is_float($value))) {
        return (float) $value;
    }
    if ($type === DatabaseEntitySource::STRING && \is_string($value)) {
        return $value;
    }
    if ($type === DatabaseEntitySource::DATE && \is_string($value)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date !== false && $date->format('Y-m-d') === $value) {
            return $date;
        }
    }

    throw new RuntimeException("Value must be {$type}");
}

/**
 * Печать результата проверки одного набора атрибутов.
 *
 * @param array<string, mixed> $attributes
 */
function printFields(string $title, array $attributes): void
{
    $result = getFields(resource: DriverResource::class, entity: DriverEntity::class, attributes: $attributes);
    echo "\n{$title}\n", json_encode($attributes, JSON_UNESCAPED_SLASHES), "\n";
    foreach ($result['fields'] as $field) {
        echo '    ', substr($field::class, (int) strrpos($field::class, '\\') + 1), ' ', json_encode($field), "\n";
    }
    foreach ($result['errors'] as $name => $detail) {
        echo "    400 {$name}: {$detail}\n";
    }
}

DriverEntity::validate();
echo 'entity and attribute classes: ', json_encode(checkDescription(entity: DriverEntity::class)), "\n";

printFields(title: 'valid attributes', attributes: [
    'first_name' => '  Jānis ',
    'last_name' => 'Bērziņš',
    'phone' => '+371 2912-3456',
    'email' => 'Janis.Berzins@Example.com',
    'license_number' => 'ab123456',
    'license_category' => 'CE',
    'valid_until' => '2031-05-14',
    'home' => ['lat' => 56.95, 'lon' => 24.1],
]);

printFields(title: 'invalid attributes', attributes: [
    'first_name' => '',
    'phone' => '29123456',
    'email' => 'not an email',
    'license_number' => 'AB-12',
    'license_category' => 'A',
    'valid_until' => '2031-02-30',
    'home' => ['lat' => 120, 'lon' => 24.1],
]);
