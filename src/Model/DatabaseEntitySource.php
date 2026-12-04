<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Model;

/**
 * Базовый класс сущности — описания одной таблицы БД, из которых `getModel()` собирает модель данных. Сущность —
 * источник (`DataSource`), данные которого лежат в таблице: к описанию колонок она добавляет таблицу и имена колонок в БД.
 *
 * Наследник объявляет только константы: `TABLE` — имя таблицы списком частей (`['certificates']`, со схемой —
 * `['billing', 'certificates']`; каждая часть — отдельный идентификатор SQL, точка внутри части — часть имени) — и
 * по строковой константе на каждую колонку (значение — имя колонки сущности) с её описанием над ней: `#[EntityAttribute(type: self::STRING)]` (см. `EntityAttribute`,
 * `DataSource::getColumns()`). Имя колонки сущности — это колонка модели, которая подключает таблицу; колонка
 * таблицы в БД задаётся параметром `column`, если отличается. Вторая запись — константа `COLUMNS` (карта
 * `имя колонки сущности => описание`) вместо атрибутов.
 *
 * Постоянная колонка: `mode: self::READ | self::FIXED` и `value: <значение>` (только вместе). Сущность с ней — это не
 * вся таблица, а её строки с этим значением: одна таблица на несколько видов записей, вид — константа
 * (`user_components.component_id = 70`). Клиент значение не присылает и не меняет, подставляет его движок:
 *  - чтение — вместо таблицы в `FROM` стоит подзапрос `(select * from <таблица> where <колонка> = <значение>)`
 *    (`ModelTree::getFrom()`), поэтому условие действует и в `JOIN`, и в теле CTE предка;
 *  - вставка — колонка со значением добавляется в `INSERT`;
 *  - изменение, удаление, поиск, полная замена детей, проверка родителя маршрута — условие в `WHERE`.
 * Значение пишется в SQL литералом, а не параметром: оно из кода, а не от клиента, и частичный индекс по нему
 * PostgreSQL использует только при литерале. Колонка, уникальная лишь среди строк своего вида
 * (`user_profile_id`), может быть объявлена `PRIMARY`.
 *
 * Условие вместо значения: `value: self::IS_NULL` или `value: self::IS_NOT_NULL` (`FixedCondition`) — сущность — это
 * строки, у которых колонка пуста или заполнена. Так описывается мягкое удаление (`deleted_at IS NULL`: удалённые
 * строки сущность не видит — ни в списке, ни в `JOIN`, ни при изменении и удалении, где это 404) и «действующая
 * строка» (`valid_to IS NULL`). Условие стоит там же, где условие значения; во вставку такая колонка не попадает —
 * её заполняет база значением по умолчанию.
 *
 * Параметры всей таблицы — необязательный атрибут над классом `#[Entity(lock: RowLock::None)]` (см. `Entity`):
 * сейчас это блокировка строки при проверке её существования (`getLock()`).
 *
 * Сущности верят: она — источник истины о таблице, и с БД её никто не сверяет. `validate()` проверяет только
 * согласованность самих констант. Тихий отказ: если таблица разошлась с сущностью (миграция без правки
 * сущности), ошибки не будет — неверный тип даст неверное приведение значения, неуникальная колонка,
 * объявленная `PRIMARY`/`unique`, — размноженные строки модели.
 */
abstract class DatabaseEntitySource extends DataSource
{
    /**
     * Имя таблицы по частям: `[таблица]`, `[схема, таблица]` или `[база, схема, таблица]`; наследник переопределяет.
     * Движок передаёт части в SQL как есть: `new QualifiedName(...$entity::TABLE)`.
     *
     * @var list<string>
     */
    public const array TABLE = [];

    /** @var list<string> к ключам источника — имя колонки в БД и значение постоянной колонки */
    protected const array COLUMN_KEYS = [...parent::COLUMN_KEYS, 'column', 'value'];

    /** @var array<class-string, Entity> класс → параметры сущности из `#[Entity]` (или значения по умолчанию) */
    private static array $entity_parameters = [];

    /**
     * Блокировка строки, когда движок проверяет её существование перед записью зависящих строк (родитель вложенного
     * маршрута, `Executor\Write\EntityRouteParentWriter`): параметр `lock` атрибута `#[Entity]`, без атрибута —
     * `RowLock::KeyShare`. Блокирует ли движок вообще, решает ещё и `WriterBuilder` (`lock: false` — база без
     * блокировок строк).
     */
    public static function getLock(): RowLock
    {
        return self::getEntityParameters()->lock;
    }

    /**
     * Параметры сущности: атрибут `#[Entity]` её класса, через Reflection один раз на класс за процесс; атрибута
     * нет — значения по умолчанию.
     */
    private static function getEntityParameters(): Entity
    {
        if (!isset(self::$entity_parameters[static::class])) {
            $attributes = new \ReflectionClass(static::class)->getAttributes(Entity::class);
            self::$entity_parameters[static::class] = $attributes === [] ? new Entity() : $attributes[0]->newInstance();
        }

        return self::$entity_parameters[static::class];
    }

    /**
     * Имя таблицы одной строкой, части через точку (`billing.certificates`) — для сообщений и `explain()`; в SQL
     * идёт не оно, а части `TABLE`.
     */
    public static function getTableName(): string
    {
        return implode('.', static::TABLE);
    }

    /**
     * Колонка таблицы в БД.
     */
    public static function getColumn(string $name): string
    {
        return static::getColumns()[$name]['column'] ?? $name;
    }

    /**
     * Постоянные колонки сущности: колонка → значение или условие `FixedCondition` (`mode` с `FIXED`, `value`).
     * Пусто — у сущности их нет. По ним движок ограничивает строки таблицы (см. описание класса).
     *
     * @return array<string, int|float|string|bool|FixedCondition>
     */
    public static function getFixedValues(): array
    {
        $values = [];
        foreach (static::getColumns() as $name => $description) {
            if ((($description['mode'] ?? 0) & self::FIXED) !== 0) {
                $values[$name] = $description['value'];
            }
        }

        return $values;
    }

    /**
     * Постоянные колонки, которые движок сам пишет при вставке: колонка → значение. Колонки с условием
     * (`FixedCondition`) сюда не входят — записать «пусто» или «заполнено» нечем, их заполняет база.
     *
     * @return array<string, int|float|string|bool>
     */
    public static function getFixedInsertValues(): array
    {
        return array_filter(
            static::getFixedValues(),
            static fn(mixed $value): bool => !$value instanceof FixedCondition,
        );
    }

    /**
     * К проверкам источника добавляет свои: `TABLE` — от одной до трёх непустых строк, `column` — строка, постоянная колонка описана полностью
     * (`FIXED` и `value` только вместе, значение соответствует `type` либо это условие `FixedCondition`, колонка не `PRIMARY` и не `WRITE`).
     */
    #[\Override]
    protected static function getValidationErrors(): array
    {
        $errors = [];
        if (!self::isTableName(table: static::TABLE)) {
            $errors[] = 'TABLE must be a list of one to three non-empty strings';
        }
        foreach (static::getColumns() as $name => $description) {
            if (!\is_array($description)) {
                continue;
            }
            if (isset($description['column']) && !\is_string($description['column'])) {
                $errors[] = "column {$name}: column must be a string";
            }
            $mode = $description['mode'] ?? self::READ_WRITE;
            $is_fixed = \is_int($mode) && ($mode & self::FIXED) !== 0;
            if ($is_fixed !== \array_key_exists('value', $description)) {
                $errors[] = "column {$name}: FIXED mode and value are declared only together";
                continue;
            }
            if (!$is_fixed) {
                continue;
            }
            if (($mode & self::WRITE) !== 0) {
                $errors[] = "column {$name}: FIXED column can not be WRITE";
            }
            if (($description['constraint'] ?? null) === self::PRIMARY) {
                $errors[] = "column {$name}: FIXED column can not be PRIMARY";
            }
            if (($description['type'] ?? null) === self::JSON) {
                $errors[] = "column {$name}: a JSON column can not be FIXED";
                continue;
            }
            if (!self::isValueOfType(value: $description['value'], type: $description['type'] ?? null)) {
                $errors[] = "column {$name}: value does not match type " . (string) ($description['type'] ?? '');
            }
        }

        return [...$errors, ...parent::getValidationErrors()];
    }

    /**
     * Годится ли `TABLE` в имя таблицы: список из одной–трёх непустых строк (таблица, схема, база).
     *
     * @param array<array-key, mixed> $table
     */
    private static function isTableName(array $table): bool
    {
        return array_is_list($table)
            && \count($table) >= 1
            && \count($table) <= 3
            && !array_any($table, static fn(mixed $part): bool => !\is_string($part) || $part === '');
    }

    /**
     * Подходит ли значение постоянной колонки её типу. NULL не подходит никогда: условие `колонка = NULL` не находит
     * ни одной строки — «колонка пуста» записывается условием `FixedCondition`, оно подходит колонке любого типа.
     */
    private static function isValueOfType(mixed $value, mixed $type): bool
    {
        if ($value instanceof FixedCondition) {
            return true;
        }
        if ($type === self::INT) {
            return \is_int($value);
        }
        if ($type === self::FLOAT) {
            return \is_int($value) || \is_float($value);
        }
        if ($type === self::BOOL) {
            return \is_bool($value);
        }

        return \is_string($value);
    }
}
