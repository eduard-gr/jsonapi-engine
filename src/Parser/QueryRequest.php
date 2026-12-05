<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser;

use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;

/**
 * Параметры запроса чтения JSON:API: только то, что обрабатывает библиотека, уже разобранное по полям.
 * Вход `QueryParser::parse()`.
 *
 * Поток: сырые значения параметров адреса (`$_GET`) → конструктор → объект → `QueryParser::parse()`.
 *
 * Конструктор получает четыре значения в том виде, в котором их разобрал PHP, и сам проверяет и разбирает запись:
 * режет списки через запятую (пробелы вокруг имён отбрасываются, пустые элементы `include` и `fields`
 * пропускаются), приводит короткую запись фильтра к оператору `eq`, отвергает значение не той формы
 * (`InvalidQueryException` с именем параметра, 400). Это единственное место, которое знает запись параметров в
 * адресе. Ресурса объект не знает: смысл — есть ли у ресурса такая связь, атрибут, фильтр, сортировка, подходит
 * ли значение типу атрибута — проверяет `QueryParser`. Поэтому значения фильтров здесь строки, как в адресе.
 *
 * Свойства после разбора:
 *  - `include` — пути связей: `include=provider,domains.logs` → `['provider', 'domains.logs']`. Путь — строка с
 *    точками; промежуточную связь (`domains`) отдельно называть не надо;
 *  - `fields` — тип ресурса → имена атрибутов: `fields[domain]=name,status` → `['domain' => ['name', 'status']]`.
 *    Пустой список — «ни одного атрибута», отсутствие типа — набор по умолчанию;
 *  - `filter` — фильтр → оператор → значение: `filter[status]=ACTIVE&filter[id][in]=12,15` →
 *    `['status' => ['eq' => 'ACTIVE'], 'id' => ['in' => ['12', '15']]]`. Имя фильтра подключённого ресурса — с
 *    путём (`domains.status`). Значение оператора остаётся как пришло, кроме списка `in` строкой: одно ли оно и
 *    подходит ли типу атрибута, проверяет `QueryParser`;
 *  - `sort` — поля в порядке сортировки, `-` впереди — по убыванию: `sort=-created_at,domains.name` →
 *    `['-created_at', 'domains.name']`. Пустое поле остаётся в списке: его отвергает `QueryParser`.
 *
 * Объект неизменяемый, только данные. Значение по умолчанию сервер подставляет сам, передавая его вместо
 * отсутствующего параметра (`sort: $_GET['sort'] ?? '-created_at'`): оно действует, только если клиент параметр
 * не прислал, как требует JSON:API, и проходит ту же проверку по ресурсу, что и клиентское. Условий сервера
 * (ограничение выборки по адресу) здесь нет намеренно: фильтр из этого объекта проходит ту же проверку, что и
 * клиентский (ресурс обязан объявить `filter`), а параметры маршрута получает планировщик
 * (`SelectPlanner::plan()`).
 *
 * Чего нет: остальных параметров адреса объект не видит — вызывающий передаёт только эти четыре, поэтому
 * параметр приложения (`token`) ему не мешает, но и неизвестный параметр клиента не отвергается; пагинации
 * (`page`); записи списков массивом (`include[]=provider`) — JSON:API задаёт список через запятую, массивом
 * принимается только значение оператора `in`.
 */
final readonly class QueryRequest
{
    /** @var list<string> пути связей */
    public array $include;

    /** @var array<array-key, list<string>> тип ресурса → имена атрибутов */
    public array $fields;

    /** @var array<array-key, array<array-key, mixed>> фильтр → оператор → значение */
    public array $filter;

    /** @var list<string> поля сортировки, `-` — по убыванию */
    public array $sort;

    /**
     * @param mixed $include значение параметра `include`: строка через запятую или null
     * @param mixed $fields  значение параметра `fields`: тип ресурса → строка имён через запятую
     * @param mixed $filter  значение параметра `filter`: фильтр → значение либо оператор → значение
     * @param mixed $sort    значение параметра `sort`: строка через запятую или null
     *
     * @throws InvalidQueryException значение не той формы (400), с именем параметра
     */
    public function __construct(mixed $include = null, mixed $fields = [], mixed $filter = [], mixed $sort = null)
    {
        if ($include !== null && !\is_string($include)) {
            throw new InvalidQueryException('include must be a comma-separated list of relationship paths', 'include');
        }
        $paths = [];
        foreach (explode(',', $include ?? '') as $path) {
            $path = trim($path);
            if ($path === '') {
                continue;
            }
            if (\in_array('', explode('.', $path), true)) {
                throw new InvalidQueryException("Invalid relationship path {$path}", 'include');
            }
            $paths[] = $path;
        }
        $this->include = $paths;

        if (!\is_array($fields)) {
            throw new InvalidQueryException('fields must be given per type: fields[<type>]=<names>', 'fields');
        }
        $names = [];
        foreach ($fields as $type => $list) {
            if (!\is_string($list)) {
                throw new InvalidQueryException("fields[{$type}] must be a comma-separated list", "fields[{$type}]");
            }
            $names[$type] = array_values(array_filter(
                array_map(trim(...), explode(',', $list)),
                fn (string $candidate_name): bool => $candidate_name !== '',
            ));
        }
        $this->fields = $names;

        if (!\is_array($filter)) {
            throw new InvalidQueryException('filter must be given per name: filter[<name>]=<value>', 'filter');
        }
        $filters = [];
        foreach ($filter as $name => $value) {
            $parameter = "filter[{$name}]";
            $conditions = \is_array($value) ? $value : [Operator::Eq->value => $value];
            if ($conditions === [] || array_is_list($conditions)) {
                throw new InvalidQueryException(
                    "{$parameter} expects a value or operators: {$parameter}[<operator>]=<value>",
                    $parameter,
                );
            }
            if (\is_string($conditions[Operator::In->value] ?? null)) {
                $conditions[Operator::In->value] = explode(',', $conditions[Operator::In->value]);
            }
            $filters[$name] = $conditions;
        }
        $this->filter = $filters;

        if ($sort !== null && !\is_string($sort)) {
            throw new InvalidQueryException('sort must be a comma-separated list of fields', 'sort');
        }
        $this->sort = $sort === null ? [] : array_map(trim(...), explode(',', $sort));
    }
}
