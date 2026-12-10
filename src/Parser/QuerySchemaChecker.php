<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser;

use Ggs\JsonApiEngine\Parser\Exception\InvalidQueryException;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Schema\Schema;

/**
 * Разрешённые `include` адреса: каждый путь запроса обязан идти по связям, названным в схеме от запрошенного узла
 * вниз. Связи, не названной в схеме, на этом адресе не существует, хотя ресурс её и объявляет.
 *
 * Поток: параметры запроса (`QueryRequest`) + запрошенный ресурс + схема адреса (`Schema\Schema`) → ничего либо
 * `InvalidQueryException` (400, параметр `include`). Запрошенный узел схемы — узел адреса с этим ресурсом
 * (`Schema::getNode()`), тот же, что выберет планировщик.
 *
 * Отдельный шаг ДО `QueryParser`: парсер берёт связи из ресурса и о схеме не знает. Вызывать его или нет, решает
 * приложение: без этого шага доступно всё, что объявил ресурс, как раньше. Связь, которой у ресурса нет вовсе,
 * здесь не ошибка — её своим текстом отклонит `QueryParser`.
 *
 * Что схема при чтении НЕ закрывает: связь-ссылка по внешнему ключу, не названная в схеме, остаётся в `fields` и
 * выводится в `relationships` ресурса (идентификатор цели клиент получает); фильтр по наличию связи
 * (`filter[rel][exists]`) со схемой не сверяется.
 */
final class QuerySchemaChecker
{
    /**
     * @param class-string<AbstractResource> $resource запрошенный ресурс — тот же, что получает `QueryParser::parse()`
     * @throws InvalidQueryException путь `include` выходит за схему адреса
     */
    public function check(QueryRequest $query_request, string $resource, Schema $schema): void
    {
        $requested = $schema->getNode(resource: $resource);
        foreach ($query_request->include as $path) {
            $node = $requested;
            foreach (explode('.', $path) as $name) {
                if ($node->resource::getRelationship($name) === null) {
                    break;
                }
                $next = $node->relationships[$name] ?? null;
                if ($next === null) {
                    throw new InvalidQueryException(
                        detail: "include {$path}: relationship {$name} of {$node->resource::getType()} is not in the schema of this address",
                        parameter: 'include',
                    );
                }
                $node = $next;
            }
        }
    }
}
