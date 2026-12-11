<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Model;

use sad_spirit\pg_builder\nodes\ScalarExpression;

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
 * Условие сущности — метод `getCondition()`: обязательное условие на строки таблицы. Сущность с ним — это не вся
 * таблица, а её строки, которые условию отвечают: одна таблица на несколько видов записей
 * (`user_components.component_id = 70`), мягкое удаление (`deleted_at IS NULL`), «действующая строка»
 * (`valid_to IS NULL`), любое сочетание через `AND`/`OR`. Наследник переопределяет метод и возвращает выражение
 * pg_builder (`ScalarExpression`); без условия — `null` (по умолчанию). Клиент на условие не влияет, ставит его
 * движок — во всех своих запросах:
 *  - чтение — вместо таблицы в `FROM` стоит подзапрос `(select * from <таблица> where <условие>)`
 *    (`ModelTree::getFrom()`), поэтому условие действует и в `JOIN`, и в теле CTE предка;
 *  - чтения движка при записи — поиск оставленного ребёнка, дети владельца при записи списка связи, текущий ребёнок
 *    при замене связи «к одному», проверка родителя маршрута — условие в `WHERE`: строку вне сущности движок не
 *    найдёт (наверху это 404), а значит, и не передаст методу ресурса на удаление;
 *  - вставку, изменение и удаление выполняет метод ресурса (`Resource\InsertInterface`, `UpdateInterface`,
 *    `DeleteInterface`) своими запросами — к ним движок условие НЕ добавляет: держать строку в сущности (условие в
 *    `WHERE`, значение колонки условия у новой строки) — дело метода.
 * Колонка, уникальная лишь среди строк сущности (`user_profile_id`), может быть объявлена `PRIMARY`.
 *
 * Правила выражения (движок их не проверяет — выражению верят, как и всей сущности): колонки — именами колонок
 * таблицы в БД, без алиаса таблицы (`new ColumnReference('component_id')`): выражение стоит и в подзапросе чтения, и
 * в `WHERE` запросов движка при записи, где алиаса нет; значения — константами (`NumericConstant`, `StringConstant`), не
 * параметрами: значения параметров движку взять неоткуда, а частичный индекс PostgreSQL использует только при
 * литерале; каждый вызов возвращает НОВОЕ выражение — узел pg_builder принадлежит одному запросу. Тихий отказ:
 * колонку условия ничто не закрывает от записи — атрибут ресурса над ней объявляется `mode: self::READ` самим
 * описанием, иначе клиент изменит значение, и строка выйдет из сущности.
 *
 * Параметры всей таблицы — необязательный атрибут над классом `#[Entity(lock: RowLock::None)]` (см. `Entity`):
 * сейчас это блокировка строк таблицы при чтении перед записью (`getLock()`).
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

    /** @var list<string> к ключам источника — имя колонки в БД */
    protected const array COLUMN_KEYS = [...parent::COLUMN_KEYS, 'column'];

    /** @var array<class-string, Entity> класс → параметры сущности из `#[Entity]` (или значения по умолчанию) */
    private static array $entity_parameters = [];

    /**
     * Блокирует ли движок строки таблицы, когда читает их перед записью: параметр `lock` атрибута `#[Entity]`, без
     * атрибута — `RowLock::ForUpdate`. Спрашивают два запроса: проверка родителя вложенного маршрута
     * (`Executor\Write\EntityRouteParentWriter`, `FOR KEY SHARE`; там блокировку выключает ещё и `WriterBuilder`,
     * `lock: false` — база без блокировок строк) и чтение детей владельца при записи списка связи «один ко многим»
     * (`Executor\Write\AbstractEntityReplaceJoinWriter`, `FOR UPDATE`).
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
     * Обязательное условие на строки таблицы: сущность — только строки, которые ему отвечают (см. описание класса).
     * `null` — условия нет, сущность — вся таблица. Наследник переопределяет; колонки — именами колонок таблицы без
     * алиаса, значения — константами, каждый вызов — новое выражение:
     *
     *     return new OperatorExpression('=', new ColumnReference('component_id'), new NumericConstant('70'));
     */
    public static function getCondition(): ?ScalarExpression
    {
        return null;
    }

    /**
     * К проверкам источника добавляет свои: `TABLE` — от одной до трёх непустых строк, `column` — строка.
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
}
