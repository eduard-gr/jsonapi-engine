<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Model;

/**
 * Базовый класс источника данных — описания табличной структуры, которую отдаёт источник: колонки, их типы,
 * первичный и уникальные ключи. Любой источник данных отдаёт табличное представление; где данные лежат, этот класс
 * не говорит. Видов два: `DatabaseEntitySource` — сущность, источник в таблице БД (добавляет `TABLE`, SQL строит
 * движок), и `ForeignDataSource` — чужой источник, который читает и пишет своим кодом. Классы и методы, которые
 * зависят от вида источника, называются по нему: `Entity…` (`EntityScanNode`, `InsertEntityWriter`) и `ForeignData…`
 * (`ForeignDataScanReader`, `InsertForeignDataWriter`); без приставки — те, кому вид источника безразличен.
 *
 * Наследник объявляет только константы: по строковой константе на каждую колонку (значение — имя колонки), а над
 * ней — её описание PHP-атрибутом `#[EntityAttribute(type: …)]` с параметрами `type`, `constraint`, `references`,
 * `unique`, `nullable`, `mode`, `class` (см. `EntityAttribute`; `class` — класс атрибута приложения для значения
 * колонки, движок его только хранит). Вторая запись — константа `COLUMNS`: карта
 * `имя колонки => описание` с теми же ключами; в одном классе записи не смешиваются. Движок читает колонки через
 * `getColumns()` — в обоих случаях это карта `имя => массив описания`. Имя колонки — это колонка модели данных (`AbstractResource::getModel()`). `mode` — битовая маска режимов
 * (`MetadataInterface::READ`, `WRITE`, `FIXED`; без ключа — `READ | WRITE`); `FIXED` допустим только у
 * `DatabaseEntitySource`.
 *
 * Описанию верят: с настоящими данными его никто не сверяет. `validate()` проверяет только согласованность самих
 * констант. Тихий отказ: если данные разошлись с описанием, ошибки не будет — неверный тип даст неверное приведение
 * значения, неуникальная колонка, объявленная `PRIMARY`/`unique`, — размноженные строки модели.
 */
abstract class DataSource implements MetadataInterface
{
    use NamedConstants;

    /** @var array<string, array<string, mixed>> колонки источника; наследник переопределяет */
    public const array COLUMNS = [];

    /** @var list<string> допустимые ключи описания колонки; `DatabaseEntitySource` добавляет свои */
    protected const array COLUMN_KEYS = ['type', 'constraint', 'references', 'unique', 'nullable', 'mode', 'class'];

    /** @var array<class-string, array<string, array<string, mixed>>> класс → колонки, прочитанные из PHP-атрибутов */
    private static array $attribute_columns = [];

    /**
     * Колонки источника: имя → описание (массив с ключами `COLUMN_KEYS`). Движок читает колонки только через этот
     * метод. Источник описан PHP-атрибутами: колонки — константы класса с `#[EntityAttribute]`, в порядке объявления, имя колонки — значение константы; они
     * читаются через Reflection один раз на класс за процесс. Источник с непустой `COLUMNS` (вторая запись) отдаёт
     * её; если у источника есть и то и другое, атрибуты не читаются — это ошибка `validate()`.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getColumns(): array
    {
        if (static::COLUMNS !== []) {
            return static::COLUMNS;
        }

        return self::$attribute_columns[static::class] ??= self::getAttributeColumns();
    }

    /**
     * Колонки из PHP-атрибутов `#[EntityAttribute]` на константах класса, без кеша.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function getAttributeColumns(): array
    {
        $columns = [];
        foreach (new \ReflectionClass(static::class)->getReflectionConstants() as $constant) {
            foreach ($constant->getAttributes(EntityAttribute::class) as $attribute) {
                $columns[(string) $constant->getValue()] = $attribute->newInstance()->getDescription();
            }
        }

        return $columns;
    }

    /**
     * Имя колонки первичного ключа.
     *
     * @throws \LogicException если колонки PRIMARY нет
     */
    public static function getPrimaryKeyColumnName(): string
    {
        foreach (static::getColumns() as $name => $description) {
            if (($description['constraint'] ?? null) === self::PRIMARY) {
                return $name;
            }
        }

        throw new \LogicException(static::class . ': PRIMARY column is not declared');
    }

    /**
     * Объявлен ли у источника первичный ключ. Без него источник — связка: таблица связей, которая участвует только
     * присоединённым звеном модели (см. `validate()`).
     */
    public static function isPrimaryKeyDeclared(): bool
    {
        return array_any(
            static::getColumns(),
            static fn(mixed $description): bool => \is_array($description)
                && ($description['constraint'] ?? null) === self::PRIMARY,
        );
    }

    /**
     * Уникальна ли колонка в строках источника: первичный ключ или `unique`.
     */
    public static function isUnique(string $name): bool
    {
        $description = static::getColumns()[$name] ?? [];

        return ($description['constraint'] ?? null) === self::PRIMARY || ($description['unique'] ?? false) === true;
    }

    /**
     * Проверяет константы источника. Вызывается в тестах для каждого источника, а не в запросах.
     *
     * @throws \LogicException со списком всех найденных ошибок
     */
    public static function validate(): void
    {
        $errors = static::getValidationErrors();
        if ($errors !== []) {
            throw new \LogicException(static::class . ":\n- " . implode("\n- ", $errors));
        }
    }

    /**
     * Ошибки описания: колонки описаны одним способом (`COLUMNS` или `#[EntityAttribute]`), ключи и значения описаний, не больше одного `PRIMARY`, `references` у `FOREIGN`, константы
     * совпадают с именами колонок. Наследник (`DatabaseEntitySource`) добавляет проверки своих констант.
     *
     * Первичный ключ необязателен: источник без него — связка (таблица связей «объект — водитель»), описание
     * которой верно само по себе. Где ключ нужен, решает тот, кто источник использует: основной источник модели
     * обязан его иметь (`ModelTree`), цель `references` — тоже, а ресурс, в модель которого входит связка, движок
     * не пишет (`AbstractResource::validate()`).
     *
     * @return list<string>
     */
    protected static function getValidationErrors(): array
    {
        $errors = [];
        if (static::COLUMNS !== [] && self::getAttributeColumns() !== []) {
            $errors[] = 'COLUMNS and #[EntityAttribute] are exclusive: describe the columns one way';
        }
        // Параметры таблицы (#[Entity]) есть только у сущности: чужой источник читает и пишет своим кодом
        if (!is_subclass_of(static::class, DatabaseEntitySource::class)
                && new \ReflectionClass(static::class)->getAttributes(Entity::class) !== []) {
            $errors[] = '#[Entity] is supported only by ' . DatabaseEntitySource::class;
        }
        $primary = [];
        foreach (static::getColumns() as $name => $description) {
            $location = "column {$name}";
            if (!\is_array($description)) {
                $errors[] = "{$location}: description must be an array";
                continue;
            }
            foreach (array_diff(array_keys($description), static::COLUMN_KEYS) as $key) {
                $errors[] = "{$location}: unknown key {$key}";
            }
            if (isset($description['class']) && !(\is_string($description['class']) && class_exists($description['class']))) {
                $errors[] = "{$location}: class must be an existing class";
            }
            if (!isset($description['type'])) {
                $errors[] = "{$location}: type is required";
            } elseif (!\in_array($description['type'], self::TYPES, true)) {
                $errors[] = "{$location}: unknown type {$description['type']}";
            }
            if (\array_key_exists('mode', $description)) {
                $mode = $description['mode'];
                if (!\is_int($mode) || $mode <= 0 || ($mode & ~self::MODES) !== 0) {
                    $errors[] = "{$location}: mode must be a mask of READ, WRITE and FIXED";
                } elseif (($mode & self::FIXED) !== 0 && !is_subclass_of(static::class, DatabaseEntitySource::class)) {
                    $errors[] = "{$location}: FIXED is supported only by " . DatabaseEntitySource::class;
                }
            }
            foreach (['nullable', 'unique'] as $flag) {
                if (isset($description[$flag]) && !\is_bool($description[$flag])) {
                    $errors[] = "{$location}: {$flag} must be bool";
                }
            }

            $constraint = $description['constraint'] ?? null;
            if ($constraint !== null && !\in_array($constraint, [self::PRIMARY, self::FOREIGN], true)) {
                $errors[] = "{$location}: unknown constraint {$constraint}";
            }
            if ($constraint === self::PRIMARY) {
                $primary[] = $name;
            }
            // Значение JSON не сравнить и не упорядочить: ключом такая колонка быть не может
            if (($description['type'] ?? null) === self::JSON
                    && ($constraint !== null || ($description['unique'] ?? false) === true)) {
                $errors[] = "{$location}: a JSON column can not be PRIMARY, FOREIGN or unique";
            }
            if ($constraint === self::FOREIGN) {
                $references = $description['references'] ?? null;
                if (!\is_string($references) || !is_subclass_of($references, self::class)) {
                    $errors[] = "{$location}: FOREIGN requires references, a subclass of " . self::class;
                } else {
                    try {
                        $target = $references::getColumns()[$references::getPrimaryKeyColumnName()];
                        if (($description['type'] ?? null) !== ($target['type'] ?? null)) {
                            $errors[] = "{$location}: type must match the primary key type of {$references}";
                        }
                    } catch (\LogicException) {
                        $errors[] = "{$location}: {$references} has no PRIMARY column";
                    }
                }
            } elseif (isset($description['references'])) {
                $errors[] = "{$location}: references is allowed only with FOREIGN";
            }
        }

        // Составных ключей нет; без ключа источник — связка (см. описание метода)
        if (\count($primary) > 1) {
            $errors[] = 'at most one PRIMARY column is allowed, found ' . \count($primary);
        }

        // строковые константы самого класса — имена колонок
        array_push($errors, ...self::getNamedConstantErrors(
            array_fill_keys(array_keys(static::getColumns()), 'column'),
            [],
            'COLUMNS',
        ));

        return $errors;
    }
}
