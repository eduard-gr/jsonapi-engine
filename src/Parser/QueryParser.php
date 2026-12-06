<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser;

use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\Relationship;
use Ggs\JsonApiEngine\AbstractResource;

/**
 * Этап 1: проверяет параметры запроса JSON:API (`QueryRequest`) по корневому ресурсу endpoint'а и строит дерево
 * запроса.
 *
 * Поток: `QueryRequest` → дерево запроса. Запись параметров в адресе (списки через запятую, форма значений)
 * парсер не разбирает — это делает конструктор `QueryRequest`; здесь проверяется только смысл: есть ли у ресурса
 * такая связь, атрибут, фильтр, сортировка и подходит ли значение типу атрибута.
 *
 * Что можно, описывает только сам ресурс: всё, что в нём объявлено, клиенту доступно.
 *  - `include` — любая связь из `getRelationships()` ресурса-родителя, на любую глубину;
 *  - `fields` — публичные атрибуты ресурса (`getPublicAttributes()`); без `fields` клиент получает набор по
 *    умолчанию (`getDefaultAttributes()`): те же атрибуты, кроме объявленных `OPTIONAL` — они только по запросу;
 *  - `filter` — атрибуты, у которых ресурс объявил `filter`, и только эти операторы; значение оператора `in` —
 *    непустой список через запятую (`filter[id][in]=12,15,48`), каждое значение приводится по типу атрибута;
 *    значение оператора `null` (`Operator::IsNull`) — `true`/`false` при любом типе атрибута, в дереве оно bool;
 *  - `filter[<связь>][exists]=true` — фильтр по наличию связи: в список попадают только ресурсы, у которых связь
 *    не пуста (`GET /employees?include=driver&filter[driver][exists]=true` — сотрудники-водители). Объявлять его
 *    в ресурсе не нужно — наличие связи клиент и так видит через `include`. Ограничения (всё остальное — 400):
 *    связь — «один к одному» двух сущностей (не чужой источник) и названа в `include`; значение — только `true`
 *    (отрицания нет); весь путь до связи — тоже связи «один к одному»: `filter[vehicle.registration][exists]=true`
 *    значит «объекты, у чьей машины есть регистрация», и объекты без машины в список не попадают;
 *  - `sort` — атрибуты, у которых ресурс объявил `sort`.
 * Схемы endpoint'а, которая сужала бы это, пока нет (решение пользователя: сначала всё на ресурсах, ограничения —
 * потом).
 *
 * Дерево — ресурсы и связи между ними, без объектов связей. Узел ресурса: класс ресурса, выбранные
 * атрибуты, фильтры, сортировка и подключённые ресурсы. Подключение: имя связи (ключ в `includes`), вид связи
 * (`getRelationshipType()`), её колонки (`relation`) и узел подключённого ресурса. Тип и путь в дереве
 * не хранятся: тип есть у ресурса, путь вычисляется от корня.
 *
 * Парсер работает только с ресурсами: условия и сортировка — по атрибутам ресурса, колонок в дереве нет. Атрибут
 * в колонки модели (сущностей) переводит планировщик.
 *
 * Запись фильтра в дереве несёт свой вид в ключе `type` (решение пользователя, 2026-12-06: разные виды потом станут
 * разными классами и разбираются по-разному):
 *  - `FILTER_COMPARISON` — сравнение атрибута со значением: `attribute`, `operator` (значение `Operator`), `value`;
 *  - `FILTER_EXISTS` — наличие связи: `relationship` (имя связи ресурса узла), `value` — всегда `true` (ключ
 *    оставлен на будущее отрицание). Запись лежит в узле ресурса-владельца связи, а не подключённого ресурса.
 *
 * @psalm-type TreeComparisonFilter = array{type: 'comparison', attribute: string, operator: string, value: mixed}
 * @psalm-type TreeExistsFilter = array{type: 'exists', relationship: string, value: true}
 * @psalm-type TreeFilter = TreeComparisonFilter|TreeExistsFilter
 * @psalm-type TreeSort = array{attribute: string, descending: bool, position: int}
 * @psalm-type TreeResource = array{
 *     resource: class-string<AbstractResource>,
 *     fields: list<string>,
 *     filters: list<TreeFilter>,
 *     sort: list<TreeSort>,
 *     includes: array<string, array{type: string, relation: array{string, string}, resource: array}>
 * }
 * @psalm-type TreeInclude = array{type: 'one-to-one'|'many-to-one'|'one-to-many', relation: array{string, string}, resource: TreeResource}

 */
final class QueryParser
{
    public const string ONE_TO_ONE = 'one-to-one';
    public const string MANY_TO_ONE = 'many-to-one';
    public const string ONE_TO_MANY = 'one-to-many';

    /** вид записи фильтра в дереве (`type`): сравнение атрибута со значением */
    public const string FILTER_COMPARISON = 'comparison';

    /** вид записи фильтра в дереве (`type`): наличие связи; он же — слово в запросе (`filter[driver][exists]`) */
    public const string FILTER_EXISTS = 'exists';

    /**
     * @param class-string<AbstractResource> $resource корневой ресурс endpoint'а
     * @param QueryRequest           $query_request параметры запроса, разобранные его конструктором
     *
     * @return TreeResource корень дерева
     *
     * @throws InvalidQueryException
     */
    public function parse(string $resource, QueryRequest $query_request): array
    {
        $tree = self::resource($resource);
        /** @var array<string, class-string<AbstractResource>> $resources путь узла → его ресурс */
        $resources = ['' => $resource];

        // цикл — ошибка, только если все связи путей существуют: неизвестная связь важнее
        $cycle = null;
        foreach ($query_request->include as $path) {
            $node = &$tree;
            $current = '';
            /** @var array<class-string, true> $on_path ресурсы от корня до узла: класс не может повториться */
            $on_path = [$resource => true];
            foreach (explode('.', $path) as $name) {
                $current = $current === '' ? $name : "{$current}.{$name}";
                // связь описывает ресурс родителя; подключить можно любую его связь
                $relationship = $node['resource']::getRelationship($name);
                if ($relationship === null) {
                    throw new InvalidQueryException("Relationship {$current} can not be included", 'include');
                }
                if ($cycle === null && isset($on_path[$relationship->resource])) {
                    $cycle = "Include path {$current} contains a cycle: {$relationship->resource::getType()} is already on the path";
                }
                $on_path[$relationship->resource] = true;
                if (!isset($node['includes'][$name])) {
                    $node['includes'][$name] = [
                        'type' => $this->getRelationshipType($relationship),
                        'relation' => [$relationship->relation[0], $relationship->relation[1]],
                        'resource' => self::resource($relationship->resource),
                    ];
                    $resources[$current] = $relationship->resource;
                }
                $node = &$node['includes'][$name]['resource'];
            }
            unset($node);
        }
        if ($cycle !== null) {
            throw new InvalidQueryException($cycle, 'include');
        }

        $this->applyFields($tree, $query_request->fields);
        $this->applyFilters($tree, $resources, $query_request->filter);
        $this->applySort($tree, $resources, $query_request->sort);

        return $tree;
    }

    /**
     * Вид связи в дереве: `OneToOne` — `one-to-one`, `ManyToOne` — `many-to-one`, `OneToMany` — `one-to-many`.
     * По виду планировщик выбирает, как выполнить связь (см. `Resource\Relationship`).
     *
     * @return self::ONE_TO_ONE|self::MANY_TO_ONE|self::ONE_TO_MANY
     */
    private function getRelationshipType(Relationship $relationship): string
    {
        return match (true) {
            $relationship instanceof OneToOne => self::ONE_TO_ONE,
            $relationship instanceof ManyToOne => self::MANY_TO_ONE,
            $relationship instanceof OneToMany => self::ONE_TO_MANY,
            default => throw new \LogicException('Unknown relationship kind ' . $relationship::class),
        };
    }

    /**
     * Узел ресурса до разбора `fields`, `filter` и `sort`: все публичные атрибуты ресурса.
     *
     * @param class-string<AbstractResource> $resource
     * @return TreeResource
     */
    private static function resource(string $resource): array
    {
        return [
            'resource' => $resource,
            'fields' => $resource::getDefaultAttributes(),
            'filters' => [],
            'sort' => [],
            'includes' => [],
        ];
    }

    /**
     * `fields[<тип>]=<атрибуты>` — атрибуты каждого узла этого типа; разрешены публичные атрибуты ресурса.
     *
     * @param TreeResource                   $tree
     * @param array<array-key, list<string>> $fields тип ресурса → имена атрибутов
     */
    private function applyFields(array &$tree, array $fields): void
    {
        foreach ($fields as $type => $names) {
            $parameter = "fields[{$type}]";

            $found = false;
            $this->walk($tree, '', function (array &$node) use ($type, $names, $parameter, &$found): void {
                if ($node['resource']::getType() !== (string) $type) {
                    return;
                }
                $found = true;
                $allowed = $node['resource']::getPublicAttributes();
                foreach ($names as $name) {
                    if (!\in_array($name, $allowed, true)) {
                        throw new InvalidQueryException("Field {$name} is not available for {$type}", $parameter);
                    }
                }
                $node['fields'] = $names;
            });
            if (!$found) {
                throw new InvalidQueryException("Resource {$type} is not included", $parameter);
            }
        }
    }

    /**
     * `filter[<фильтр>]` — фильтр корня, `filter[<путь>.<фильтр>]` — фильтр подключённого ресурса.
     * Разрешены атрибуты, у которых ресурс объявил `filter`, и только объявленные операторы. Имя связи вместо
     * атрибута — фильтр по наличию связи (`applyExistsFilter()`).
     *
     * @param TreeResource                          $tree
     * @param array<string, class-string<AbstractResource>> $resources путь узла → его ресурс
     * @param array<array-key, array<array-key, mixed>>     $filters   фильтр → оператор → значение
     */
    private function applyFilters(array &$tree, array $resources, array $filters): void
    {
        foreach ($filters as $key => $conditions) {
            $key = (string) $key;
            $parameter = "filter[{$key}]";
            [$path, $name] = self::split($key);

            $resource = $resources[$path]
                ?? throw new InvalidQueryException("Resource {$path} is not included", $parameter);
            if (!$resource::hasAttribute($name) && $resource::getRelationship($name) !== null) {
                $this->applyExistsFilter($tree, $resources, $key, $conditions);
                continue;
            }
            $operators = $resource::hasAttribute($name) ? $resource::getFilterOperators($name) : [];
            if ($operators === []) {
                throw new InvalidQueryException("Unknown filter {$name}", $parameter);
            }

            $type = $resource::getAttributeType($name);

            $node = &self::at($tree, $path);
            foreach ($conditions as $operator => $operand) {
                $operator = (string) $operator;
                $allowed = Operator::tryFrom($operator);
                if ($allowed === null || !\in_array($allowed, $operators, true)) {
                    throw new InvalidQueryException("Operator {$operator} is not allowed for filter {$name}", $parameter);
                }
                $node['filters'][] = [
                    'type' => self::FILTER_COMPARISON,
                    'attribute' => $name,
                    'operator' => $operator,
                    'value' => $this->operand($operator, $operand, $type, "{$parameter}[{$operator}]"),
                ];
            }
            unset($node);
        }
    }

    /**
     * `filter[<путь>.<связь>][exists]=true` — фильтр по наличию связи: запись `FILTER_EXISTS` в узле ресурса-владельца.
     * Проверяется всё, что планировщик не умеет: оператор только `exists`, значение только `true`, связь подключена,
     * она и весь путь до неё — «один к одному», обе стороны связи — сущности.
     *
     * @param TreeResource                                  $tree
     * @param array<string, class-string<AbstractResource>> $resources  путь узла → его ресурс
     * @param string                                        $key        имя фильтра: `driver`, `vehicle.registration`
     * @param array<array-key, mixed>                       $conditions оператор → значение
     */
    private function applyExistsFilter(array &$tree, array $resources, string $key, array $conditions): void
    {
        $parameter = "filter[{$key}]";
        [$path, $name] = self::split($key);
        foreach ($conditions as $operator => $operand) {
            $operator = (string) $operator;
            if ($operator !== self::FILTER_EXISTS) {
                throw new InvalidQueryException("Operator {$operator} is not allowed for relationship {$name}", $parameter);
            }
            if ($this->value($operand, AbstractResource::BOOL, "{$parameter}[{$operator}]") !== true) {
                throw new InvalidQueryException("{$parameter}[{$operator}] expects true", "{$parameter}[{$operator}]");
            }
        }
        if (!isset($resources[$key])) {
            throw new InvalidQueryException("Relationship {$key} is not included", $parameter);
        }

        // Весь путь от корня до связи включительно — связи 1-1 в одной строке запроса: только так «связь есть»
        // становится соединением JOIN и отбирает ресурсы корня
        $node = $tree;
        $current = '';
        foreach (explode('.', $key) as $step) {
            $current = $current === '' ? $step : "{$current}.{$step}";
            $include = $node['includes'][$step];
            if ($include['type'] !== self::ONE_TO_ONE) {
                throw new InvalidQueryException("Relationship {$current} is not one-to-one: filter {$key} is not supported", $parameter);
            }
            if (ModelTree::of($node['resource'])->isForeignData() || ModelTree::of($include['resource']['resource'])->isForeignData()) {
                throw new InvalidQueryException("Relationship {$current} can not be filtered", $parameter);
            }
            $node = $include['resource'];
        }

        $owner = &self::at($tree, $path);
        $owner['filters'][] = ['type' => self::FILTER_EXISTS, 'relationship' => $name, 'value' => true];
        unset($owner);
    }

    /**
     * `sort=-expires_at,domains.name`: поля через запятую, `-` — по убыванию, `<путь>.<атрибут>` — атрибут
     * подключённого ресурса. Разрешены атрибуты с `sort` в ресурсе. Поле попадает в `sort` своего ресурса;
     * `position` — его место в параметре запроса, общий порядок полей разных ресурсов.
     *
     * @param TreeResource                          $tree
     * @param array<string, class-string<AbstractResource>> $resources путь узла → его ресурс
     * @param list<string>                                  $sort      поля сортировки, `-` — по убыванию
     */
    private function applySort(array &$tree, array $resources, array $sort): void
    {
        $seen = [];
        foreach ($sort as $position => $field) {
            $descending = str_starts_with($field, '-');
            $name = $descending ? substr($field, 1) : $field;
            if ($name === '') {
                throw new InvalidQueryException('sort contains an empty field', 'sort');
            }
            [$path, $attribute] = self::split($name);

            $resource = $resources[$path]
                ?? throw new InvalidQueryException("Resource {$path} is not included", 'sort');
            if (!$resource::hasAttribute($attribute) || !$resource::isSortable($attribute)) {
                throw new InvalidQueryException("Sorting by {$name} is not allowed", 'sort');
            }
            if (isset($seen[$name])) {
                throw new InvalidQueryException("sort contains {$name} more than once", 'sort');
            }
            $seen[$name] = true;

            $node = &self::at($tree, $path);
            $node['sort'][] = [
                'attribute' => $attribute,
                'descending' => $descending,
                'position' => $position,
            ];
            unset($node);
        }
    }

    /**
     * `domains.validation.status` → `['domains.validation', 'status']`, `status` → `['', 'status']`.
     *
     * @return array{string, string}
     */
    private static function split(string $name): array
    {
        $last_dot_position = strrpos($name, '.');

        return $last_dot_position === false ? ['', $name] : [substr($name, 0, $last_dot_position), substr($name, $last_dot_position + 1)];
    }

    /**
     * Узел ресурса по пути от корня (`domains.validation`); путь уже проверен по подключённым связям.
     *
     * @param TreeResource $tree
     * @return TreeResource
     */
    private static function &at(array &$tree, string $path): array
    {
        $node = &$tree;
        if ($path !== '') {
            foreach (explode('.', $path) as $name) {
                $node = &$node['includes'][$name]['resource'];
            }
        }

        return $node;
    }

    private function operand(string $operator, mixed $operand, ?string $type, string $parameter): mixed
    {
        // Оператор null спрашивает, пуста ли колонка: его значение — да/нет, а не значение типа атрибута
        if ($operator === Operator::IsNull->value) {
            return $this->value($operand, AbstractResource::BOOL, $parameter);
        }
        if ($operator === 'in') {
            $values = \is_string($operand) ? explode(',', $operand) : $operand;
            if (!\is_array($values) || !array_is_list($values) || $values === []) {
                throw new InvalidQueryException("{$parameter} expects a non-empty list of values", $parameter);
            }

            return array_map(fn (mixed $single_value): mixed => $this->value($single_value, $type, $parameter), $values);
        }

        return $this->value($operand, $type, $parameter);
    }

    private function value(mixed $value, ?string $type, string $parameter): mixed
    {
        if (!\is_string($value)) {
            throw new InvalidQueryException("{$parameter} expects a single value", $parameter);
        }
        // libpq обрезает параметр на нулевом байте: "active\0..." превратилось бы в "active"
        if (str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            throw new InvalidQueryException("{$parameter}: value must be a valid UTF-8 string without NUL bytes", $parameter);
        }

        $converted = match ($type) {
            AbstractResource::INT => preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : null,
            AbstractResource::FLOAT => is_numeric($value) ? (float) $value : null,
            AbstractResource::BOOL => match ($value) {
                'true', '1' => true,
                'false', '0' => false,
                default => null,
            },
            AbstractResource::STRING => $value,
            AbstractResource::DATE => $this->date($value),
            AbstractResource::DATETIME => $this->dateTime($value),
        };
        if ($converted === null) {
            throw new InvalidQueryException("{$parameter}: value {$value} is not a valid {$type}", $parameter);
        }

        return $converted;
    }

    private function date(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private function dateTime(string $value): ?\DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Обходит узлы ресурсов сверху вниз.
     *
     * @param TreeResource $node
     * @param \Closure $callback получает узел ресурса по ссылке и его путь
     */
    private function walk(array &$node, string $path, \Closure $callback): void
    {
        $callback($node, $path);
        foreach (array_keys($node['includes']) as $name) {
            $this->walk($node['includes'][$name]['resource'], $path === '' ? $name : "{$path}.{$name}", $callback);
        }
    }
}
