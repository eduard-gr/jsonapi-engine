<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Delete;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Schema\Schema;
use LogicException;

/**
 * Парсер DELETE: схема адреса → statement (`DeleteOperation`). Документа у DELETE нет (JSON:API тела не передаёт),
 * поэтому разбирать нечего: класс стоит в одном ряду с `InsertDocumentParser` и `UpdateDocumentParser`, чтобы у
 * трёх запросов записи был один и тот же первый шаг — `parse()`.
 *
 * Поток: схема адреса → корень дерева операций. Удаляется ресурс последнего узла схемы с `id`
 * (`Schema::getResourceNode()`).
 *
 * Ресурс и его id — запрошенный узел схемы. Ресурс не реализует `Resource\DeleteInterface` — 403 без указателя
 * (документа нет). Что удаляется вместе с ресурсом, решают его метод `delete()` и база (каскад); можно ли удалять
 * потомков (их `DeleteInterface`), не проверяется.
 *
 * Ответ (дело вызывающего): `204`; ресурса нет — 404 при выполнении (`WriteNotFoundException`).
 */
final class DeleteDocumentParser extends WriteDocumentParser
{
    /**
     * @param Schema $schema схема адреса; тот же объект получает планировщик
     * @throws InvalidDocumentException
     * @throws LogicException если у корня схемы нет `id` — она ведёт к коллекции
     */
    public function parse(Schema $schema): DeleteOperation
    {
        $node = $schema->getResourceNode();
        $resource = $node->resource;
        $id = (int) $node->id;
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
