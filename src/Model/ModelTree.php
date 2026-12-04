<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Model;

use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\enums\IsPredicate;
use sad_spirit\pg_builder\nodes\expressions\Constant;
use sad_spirit\pg_builder\nodes\expressions\IsExpression;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\Identifier;
use sad_spirit\pg_builder\nodes\QualifiedName;
use sad_spirit\pg_builder\nodes\range\FromElement;
use sad_spirit\pg_builder\nodes\range\JoinExpression;
use sad_spirit\pg_builder\nodes\lists\TargetList;
use sad_spirit\pg_builder\nodes\range\RelationReference;
use sad_spirit\pg_builder\nodes\range\Subselect;
use sad_spirit\pg_builder\nodes\Star;
use sad_spirit\pg_builder\Select;

/**
 * Разобранная модель данных: таблицы, колонки модели и соединения с найденными таблицами `relation`.
 *
 * Лист модели — источник (`DataSource`) одного из двух видов: сущность (`DatabaseEntitySource`, источник в базе) или
 * чужой источник (`ForeignDataSource`). Модель из одного листа может быть источником любого вида; в соединении (`Join`)
 * лист обязан быть сущностью: соединение собирается в SQL, а чужой источник читает данные своим кодом.
 * У чужого источника SQL нет: `getFrom()` бросает `LogicException`, `getRootEntity()` возвращает null.
 *
 * Основной источник обязан иметь первичный ключ; присоединённая сущность может быть связкой без ключа (таблица
 * связей): ей хватает колонки `relation`, уникальной в её строках (`unique`).
 *
 * Таблицы (листья дерева) нумеруются слева направо: крайняя левая — основная таблица, она получает алиас места
 * в запросе (`t0`), остальные — `<алиас>_<номер>` (`t0_1`, `t0_2`). Колонки модели — колонки всех сущностей, кроме правой
 * колонки `relation` каждого соединения: она равна левой. Колонка `relation` ищется по имени в своём поддереве.
 *
 * Разбор зависит только от класса, поэтому `of()` кеширует его на класс; ошибки собирает конструктор
 * (их показывает `validate()` класса с моделью).
 *
 * SQL модели отдаётся узлами pg_builder (`getFrom()`, `getExpression()`), а не текстом. Узел pg_builder принадлежит одному
 * дереву запроса, поэтому каждый вызов строит новые узлы: их можно сразу вставлять в запрос, не клонируя. Имена таблиц
 * и колонок берутся только из констант сущностей; кавычки, если нужны, ставит pg_builder при выводе SQL.
 */
final class ModelTree
{
    /** @var array<class-string, ModelTree> */
    private static array $cache = [];

    /** @var list<class-string<DataSource>> источники (таблицы) по номеру; в модели из одного листа — любой источник */
    private array $entities = [];

    /** @var array<string, array{int, string}> колонка модели → [номер таблицы, колонка таблицы] */
    private array $columns = [];

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, mixed>|null */
    private ?array $root;

    public function __construct(mixed $model)
    {
        [$this->root, $visible] = $this->analyze($model, 'root');
        // Основной источник даёт модели первичный ключ; источник без ключа (связка) может быть только присоединён
        $main = $this->entities[0] ?? null;
        if ($main !== null && !$main::isPrimaryKeyDeclared()) {
            $this->errors[] = "model root: main source {$main} has no PRIMARY column";
        }
        foreach ($visible as $column => $leaf) {
            $this->columns[$column] = [$leaf, self::getTableColumn($this->entities[$leaf], $column)];
        }
    }

    /**
     * Разобранная модель класса со статическим `getModel(): Join|string` (в этом проекте — ресурса).
     *
     * @param class-string $class
     *
     * @throws \LogicException если модель с ошибками
     */
    public static function of(string $class): self
    {
        if (!isset(self::$cache[$class])) {
            $tree = self::build($class);
            if ($tree->errors !== []) {
                throw new \LogicException("{$class}: invalid model:\n- " . implode("\n- ", $tree->errors));
            }
            self::$cache[$class] = $tree;
        }

        return self::$cache[$class];
    }

    /**
     * Колонки модели.
     *
     * @return list<string>
     */
    public function getColumns(): array
    {
        return array_keys($this->columns);
    }

    public function hasColumn(string $column): bool
    {
        return isset($this->columns[$column]);
    }

    /**
     * Номер таблицы колонки модели (0 — основная) или null, если колонки нет.
     */
    public function getColumnTable(string $column): ?int
    {
        return $this->columns[$column][0] ?? null;
    }

    /**
     * `type` колонки модели из её сущности или null, если колонки нет.
     */
    public function getColumnType(string $column): ?string
    {
        if (!isset($this->columns[$column])) {
            return null;
        }

        $entity = $this->entities[$this->columns[$column][0]] ?? null;

        return $entity === null ? null : ($entity::getColumns()[$column]['type'] ?? null);
    }

    /**
     * Описание колонки модели из её сущности (элемент `getColumns()` источника) или null, если колонки нет.
     *
     * @return array<string, mixed>|null
     */
    public function getColumnDescription(string $column): ?array
    {
        if (!isset($this->columns[$column])) {
            return null;
        }

        $entity = $this->entities[$this->columns[$column][0]] ?? null;

        return $entity === null ? null : ($entity::getColumns()[$column] ?? null);
    }

    /**
     * Уникальна ли колонка модели в строках модели: `PRIMARY` или `unique` основной таблицы. Соединения модели —
     * «к одному», поэтому строка модели — строка основной таблицы.
     */
    public function isUnique(string $column): bool
    {
        return $this->getColumnTable($column) === 0 && $this->entities[0]::isUnique($column);
    }

    /**
     * Источники модели слева направо: первый — основной; в модели с ошибками — те, что удалось разобрать.
     *
     * @return list<class-string<DataSource>>
     */
    public function getDataSources(): array
    {
        return $this->entities;
    }

    /**
     * Ошибки модели; пусто, если модель корректна.
     *
     * @return list<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Разбирает модель класса без кеша и без исключения: ошибки — в `getErrors()`.
     *
     * @param class-string $class
     */
    public static function build(string $class): self
    {
        /** @var callable(): mixed $model */
        $model = [$class, 'getModel'];

        return new self($model());
    }

    /**
     * Элемент `FROM` с таблицами, которые нужны для колонок `$needed`: `RelationReference`, если подключена одна
     * таблица, иначе `JoinExpression`. Каждый вызов — новые узлы.
     *
     * `LEFT JOIN` без нужных колонок справа не подключается; `INNER JOIN` подключается всегда. Правое поддерево
     * из нескольких таблиц — вложенный `JoinExpression` справа; скобки вокруг него ставит pg_builder при выводе SQL.
     *
     * @param string               $alias  алиас места в запросе: алиас основной таблицы, остальные — `<alias>_<номер>`
     * @param array<string, mixed> $needed нужные колонки модели (ключи)
     *
     * @throws \LogicException если модель с ошибками
     */
    public function getFrom(string $alias, array $needed): FromElement
    {
        if ($this->root === null) {
            throw new \LogicException('invalid model: ' . implode('; ', $this->errors));
        }

        return $this->render($this->root, $alias, $needed);
    }

    /**
     * Выражение колонки модели — `ColumnReference` `<алиас таблицы>.<колонка таблицы>`. Каждый вызов — новый узел.
     *
     * @param string $column колонка модели
     * @param string $alias  алиас места в запросе, тот же, что в `getFrom()`
     *
     * @throws \LogicException если такой колонки в модели нет
     */
    public function getExpression(string $column, string $alias): ColumnReference
    {
        if (!isset($this->columns[$column])) {
            throw new \LogicException("column {$column} is not a model column");
        }
        [$leaf, $table_column] = $this->columns[$column];

        return new ColumnReference(self::getAlias($alias, $leaf), $table_column);
    }

    /**
     * Сущность основной таблицы; null, если модель с ошибками или её лист — чужой источник.
     *
     * @return class-string<DatabaseEntitySource>|null
     */
    public function getRootEntity(): ?string
    {
        $source = $this->entities[0] ?? null;

        return $source !== null && is_subclass_of($source, DatabaseEntitySource::class) ? $source : null;
    }

    /**
     * Условия постоянных колонок сущности: `<колонка таблицы> = <значение литералом>` на каждую колонку с
     * `mode` с `FIXED` (`DatabaseEntitySource::getFixedValues()`), а у колонки с условием `FixedCondition` —
     * `<колонка таблицы> IS NULL` / `IS NOT NULL`; пусто — постоянных колонок нет. Каждый вызов —
     * новые узлы. Их добавляют в `WHERE` подзапрос чтения (`getFrom()`) и исполнители записи.
     *
     * @param class-string<DatabaseEntitySource> $entity
     * @return list<OperatorExpression|IsExpression>
     */
    public static function getFixedValueExpressions(string $entity): array
    {
        $expressions = [];
        foreach ($entity::getFixedValues() as $column => $value) {
            if ($value instanceof FixedCondition) {
                $expressions[] = new IsExpression(
                    new ColumnReference($entity::getColumn($column)),
                    IsPredicate::NULL,
                    $value === FixedCondition::IsNotNull,
                );
                continue;
            }
            $expressions[] = new OperatorExpression(
                '=',
                new ColumnReference($entity::getColumn($column)),
                Constant::createFromPHPValue($value),
            );
        }

        return $expressions;
    }

    /**
     * Постоянная ли это колонка модели (`mode` с `FIXED` у её сущности): клиент её не пишет, связь на неё не опирается.
     */
    public function isFixedColumn(string $column): bool
    {
        if (!isset($this->columns[$column])) {
            return false;
        }
        $entity = $this->entities[$this->columns[$column][0]];

        return is_subclass_of($entity, DatabaseEntitySource::class) && isset($entity::getFixedValues()[$column]);
    }

    /**
     * Читается ли модель из чужого источника (`ForeignDataSource`): тогда SQL у неё нет, данные отдаёт код источника.
     * У модели с ошибками — false.
     */
    public function isForeignData(): bool
    {
        $source = $this->entities[0] ?? null;

        return $source !== null && is_subclass_of($source, ForeignDataSource::class);
    }

    /**
     * Основной источник модели — сущность основной таблицы или чужой источник; null, если модель с ошибками.
     *
     * @return class-string<DataSource>|null
     */
    public function getRootDataSource(): ?string
    {
        return $this->entities[0] ?? null;
    }

    /**
     * Колонка таблицы в БД; у чужого источника — само имя колонки.
     *
     * @param class-string<DataSource> $source
     */
    private static function getTableColumn(string $source, string $column): string
    {
        return is_subclass_of($source, DatabaseEntitySource::class) ? $source::getColumn($column) : $column;
    }

    private static function getAlias(string $alias, int $leaf): string
    {
        return $leaf === 0 ? $alias : "{$alias}_{$leaf}";
    }

    /**
     * Поддерево модели в узлы pg_builder: лист — `RelationReference` с алиасом (у сущности с постоянными колонками —
     * подзапрос `(select * from <таблица> where <колонка> = <значение>)` с тем же алиасом; условие `FixedCondition` — `<колонка> is [not] null`), соединение — `JoinExpression`
     * с `ON <правая колонка relation> = <левая колонка relation>`.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $needed
     */
    private function render(array $node, string $alias, array $needed): FromElement
    {
        if (isset($node['leaf'])) {
            $entity = $this->entities[$node['leaf']];
            if (!is_subclass_of($entity, DatabaseEntitySource::class)) {
                throw new \LogicException("{$entity} is a foreign data source: it has no SQL");
            }
            // TABLE — части имени таблицы (`['schema', 'table']`): каждая — отдельный идентификатор
            $table = new RelationReference(new QualifiedName(...$entity::TABLE));
            $conditions = self::getFixedValueExpressions(entity: $entity);
            if ($conditions === []) {
                $table->setAlias(new Identifier(self::getAlias($alias, $node['leaf'])));

                return $table;
            }

            // Сущность с постоянными колонками — не вся таблица, а её строки с этими значениями: подзапрос на месте
            // таблицы. Так условие действует везде, где стоит таблица: в JOIN (а не в WHERE запроса) и в теле CTE
            $select = new Select(new TargetList([new Star()]));
            $select->from[] = $table;
            foreach ($conditions as $condition) {
                $select->where->and($condition);
            }
            $subselect = new Subselect($select);
            $subselect->setAlias(new Identifier(self::getAlias($alias, $node['leaf'])));

            return $subselect;
        }

        /** @var Join $join */
        $join = $node['join'];
        if ($join instanceof LeftJoin && array_intersect_key($node['columns'], $needed) === []) {
            return $this->render($node['left'], $alias, $needed);
        }
        // соединению нужна левая колонка relation: её таблица в левом поддереве должна остаться
        $left = $this->render($node['left'], $alias, $needed + [$node['relation'] => true]);
        $right = $this->render($node['right'], $alias, $needed);
        [$left_leaf, $left_column, $right_leaf, $right_column] = $node['on'];

        $expression = new JoinExpression($left, $right, $join->getType());
        $expression->on = new OperatorExpression(
            '=',
            new ColumnReference(self::getAlias($alias, $right_leaf), $right_column),
            new ColumnReference(self::getAlias($alias, $left_leaf), $left_column),
        );

        return $expression;
    }

    /**
     * Разбирает поддерево: нумерует таблицы, находит таблицы `relation`, собирает ошибки.
     *
     * @return array{array<string, mixed>|null, array<string, int>, int|null} узел, видимые колонки поддерева
     *                                                                        (колонка → номер таблицы) и номер
     *                                                                        его основной таблицы
     */
    private function analyze(mixed $model, string $location): array
    {
        if (\is_string($model)) {
            // источник — одного из двух видов: в базе (SQL строит движок) или чужой (читает своим кодом)
            if (!is_subclass_of($model, DatabaseEntitySource::class) && !is_subclass_of($model, ForeignDataSource::class)) {
                $this->errors[] = "model {$location}: {$model} is not a subclass of "
                    . DatabaseEntitySource::class . ' or ' . ForeignDataSource::class;

                return [null, [], null];
            }
            // соединение собирается в SQL: его лист — только таблица
            if ($location !== 'root' && !is_subclass_of($model, DatabaseEntitySource::class)) {
                $this->errors[] = "model {$location}: {$model} is a foreign data source and cannot be joined";

                return [null, [], null];
            }
            $leaf = \count($this->entities);
            $this->entities[] = $model;

            return [['leaf' => $leaf], array_fill_keys(array_keys($model::getColumns()), $leaf), $leaf];
        }
        if (!$model instanceof Join) {
            $this->errors[] = "model {$location}: expected a source class or a Join, got " . get_debug_type($model);

            return [null, [], null];
        }

        [$left, $left_visible, $left_main] = $this->analyze($model->left, "{$location}.left");
        [$right, $right_visible, $right_main] = $this->analyze($model->right, "{$location}.right");

        $relation = $model->relation;
        if (\count($relation) !== 2) {
            $this->errors[] = "model {$location}: relation must be [left column, right column]";

            return [null, $left_visible + $right_visible, $left_main];
        }

        [$left_column, $right_column] = $relation;
        $valid = $left !== null && $right !== null;
        if (!isset($left_visible[$left_column]) && $left !== null) {
            $this->errors[] = "model {$location}: column {$left_column} is missing in the left subtree";
            $valid = false;
        }
        if (!isset($right_visible[$right_column]) && $right !== null) {
            $this->errors[] = "model {$location}: column {$right_column} is missing in the right subtree";
            $valid = false;
        } elseif ($right !== null && $right_visible[$right_column] !== $right_main) {
            $this->errors[] = "model {$location}: column {$right_column} must belong to the main table of the right subtree";
            $valid = false;
        }

        if ($valid) {
            $left_entity = $this->entities[$left_visible[$left_column]];
            $right_entity = $this->entities[$right_visible[$right_column]];
            if (!$right_entity::isUnique($right_column)) {
                $this->errors[] = "model {$location}: column {$right_column} must be PRIMARY or unique in {$right_entity}"
                    . ' (relation must be to-one)';
            }
            if (($left_entity::getColumns()[$left_column]['type'] ?? null)
                !== ($right_entity::getColumns()[$right_column]['type'] ?? null)) {
                $this->errors[] = "model {$location}: columns {$left_column} and {$right_column} must have the same type";
            }
        }

        $right_leaf = $right_visible[$right_column] ?? $right_main;
        // правая колонка relation равна левой: колонкой модели она не считается
        unset($right_visible[$right_column]);
        foreach (array_intersect_key($right_visible, $left_visible) as $column => $leaf) {
            $this->errors[] = "model {$location}: column {$column} is defined in both "
                . $this->entities[$left_visible[$column]] . ' and ' . $this->entities[$leaf];
        }

        if (!$valid) {
            return [null, $left_visible + $right_visible, $left_main];
        }

        return [
            [
                'join' => $model,
                'left' => $left,
                'right' => $right,
                'on' => [
                    $left_visible[$left_column],
                    self::getTableColumn($this->entities[$left_visible[$left_column]], $left_column),
                    $right_leaf,
                    self::getTableColumn($this->entities[$right_leaf], $right_column),
                ],
                'relation' => $left_column,
                'columns' => $right_visible,
            ],
            $left_visible + $right_visible,
            $left_main,
        ];
    }
}
