<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Delete;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Route\RoutePath;
use LogicException;

/**
 * Парсер DELETE: путь маршрута → statement (`DeleteOperation`). Документа у DELETE нет (JSON:API тела не передаёт),
 * поэтому разбирать нечего: класс стоит в одном ряду с `InsertDocumentParser` и `UpdateDocumentParser`, чтобы у
 * трёх запросов записи был один и тот же первый шаг — `parse()`.
 *
 * Поток: путь маршрута к ресурсу (`RoutePath::ofResource()`) → корень дерева операций.
 *
 * Ресурс и его id — последнее звено пути. У ресурса нет `DELETE` в `AbstractResource::getMethods()` — 403 без
 * указателя (документа нет). Что удаляется вместе с ресурсом, решает база (каскад, см. `DeleteEntityWriter`);
 * `getMethods()` потомков не проверяется.
 *
 * Ответ (дело вызывающего): `204`; ресурса нет — 404 при выполнении (`WriteNotFoundException`).
 */
final class DeleteDocumentParser extends WriteDocumentParser
{
    /**
     * @param RoutePath $route путь к ресурсу (`RoutePath::ofResource()`); тот же объект получает планировщик
     * @throws InvalidDocumentException
     * @throws LogicException если путь ведёт к коллекции
     */
    public function parse(RoutePath $route): DeleteOperation
    {
        $resource = $route->getResource();
        $id = self::getRouteId(route: $route);
        if (!$resource::isMethodAllowed(AbstractResource::DELETE)) {
            throw new InvalidDocumentException(
                detail: "resource {$resource::getType()} can not be deleted",
                pointer: null,
                status: '403',
            );
        }

        return new DeleteOperation(
            resource: $resource,
            identity: new PersistentIdentity(
                id: $id,
            ),
        );
    }
}
