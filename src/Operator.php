<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine;

/**
 * Оператор фильтра: `filter[<имя>][<оператор>]=<значение>`. Значение case — имя оператора в запросе.
 */
enum Operator: string
{
    case Eq = 'eq';
    case Ne = 'ne';
    case Lt = 'lt';
    case Gt = 'gt';
    case Lte = 'lte';
    case Gte = 'gte';
    /**
     * Список значений через запятую: `filter[id][in]=12,15,48` — `<колонка> IN (…)`, по параметру на значение.
     * Пустой список — 400. В дереве запроса значение — список, каждое приведено по типу атрибута.
     */
    case In = 'in';
    /**
     * Пуста ли колонка: `filter[deleted_at][null]=true` — `IS NULL`, `=false` — `IS NOT NULL`. Значение — всегда
     * `true`/`false` (или `1`/`0`), каков бы ни был тип атрибута; в дереве запроса — bool. Условие без параметра.
     */
    case IsNull = 'null';
}
