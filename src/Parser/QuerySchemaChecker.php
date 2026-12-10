<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\Schema\Schema;

/**
 * Параметры запроса в границах схемы адреса. Из ресурса схема берёт только описание названной связи; куда идти
 * дальше, решают её узлы. Связи, не названной в схеме, на этом адресе не существует, хотя ресурс её и объявляет, —
 * клиент не может ни подключить её, ни отобрать по ней, ни запросить как поле.
 *
 * Поток: параметры запроса (`QueryRequest`) + запрошенный ресурс + схема адреса (`Schema\Schema`) → ничего либо
 * `InvalidQueryException` (400 с именем параметра). Запрошенный узел схемы — узел адреса с этим ресурсом
 * (`Schema::getNode()`), тот же, что выберет планировщик.
 *
 * Что проверяется:
 *  - `include` — каждый путь идёт по узлам схемы от запрошенного вниз;
 *  - `filter[путь][exists]` — путь связи тоже идёт по узлам схемы;
 *  - `fields[тип]` — связь-ссылка по внешнему ключу (она запрашивается как поле) названа в узле схемы этого
 *    ресурса; узлы — запрошенный и все, что лежат на путях `include`.
 *
 * Отдельный шаг ДО `QueryParser`: парсер берёт связи из ресурса и о схеме не знает. Связь, которой у ресурса нет
 * вовсе, здесь не ошибка — её своим текстом отклонит `QueryParser`. Если шаг пропущен, планировщик глубже схемы всё
 * равно не уйдёт (`Plan\Select\SelectPlanner::plan()`), но ответит на лишний `include` ошибкой программы, а не 400.
 */
final class QuerySchemaChecker
{
    /**
     * @param class-string<AbstractResource> $resource запрошенный ресурс — тот же, что получает `QueryParser::parse()`
     * @throws InvalidQueryException параметр запроса выходит за схему адреса
     */
    public function check(QueryRequest $query_request, string $resource, Schema $schema): void
    {
        $requested = $schema->getNode(resource: $resource);
        // Узлы схемы, ресурсы которых попадут в ответ: запрошенный и все на путях include
        $nodes = [$requested];
        foreach ($query_request->include as $path) {
            array_push($nodes, ...self::getPathNodes(node: $requested, path: $path, parameter: 'include', title: "include {$path}"));
        }
        foreach ($query_request->filter as $name => $operators) {
            if (\is_array($operators) && isset($operators[QueryParser::FILTER_EXISTS])) {
                self::getPathNodes(node: $requested, path: (string) $name, parameter: "filter[{$name}]", title: "filter {$name}");
            }
        }
        foreach ($nodes as $node) {
            $type = $node->resource::getType();
            foreach ($query_request->fields[$type] ?? [] as $field) {
                if ($node->resource::getForeignRelationship($field) !== null && !isset($node->relationships[$field])) {
                    throw new InvalidQueryException(
                        detail: "fields {$field}: relationship {$field} of {$type} is not in the schema of this address",
                        parameter: "fields[{$type}]",
                    );
                }
            }
        }
    }

    /**
     * Узлы схемы вдоль пути связей от узла `node`.
     *
     * @return list<Schema>
     * @throws InvalidQueryException шаг пути — связь ресурса, не названная в схеме
     */
    private static function getPathNodes(Schema $node, string $path, string $parameter, string $title): array
    {
        $nodes = [];
        foreach (explode('.', $path) as $name) {
            // Связи нет у ресурса вовсе — это скажет QueryParser своим текстом
            if ($node->resource::getRelationship($name) === null) {
                break;
            }
            $next = $node->relationships[$name] ?? null;
            if ($next === null) {
                throw new InvalidQueryException(
                    detail: "{$title}: relationship {$name} of {$node->resource::getType()} is not in the schema of this address",
                    parameter: $parameter,
                );
            }
            $nodes[] = $next;
            $node = $next;
        }

        return $nodes;
    }
}
