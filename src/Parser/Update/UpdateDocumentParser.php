<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Update;

use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Schema\Schema;
use LogicException;

/**
 * Парсер PATCH: документ → statement (`UpdateOperation`) — изменение одного существующего ресурса и всего, что
 * документ просит сделать с его потомками (вставки по `lid`, изменения, проверки, удаления, полная замена). Формат
 * документа, общие проверки и строгость — в докблоке `WriteDocumentParser`; здесь только то, что отличает PATCH.
 *
 * Поток: документ + схема адреса → корень дерева операций. Изменяется ресурс последнего узла схемы с `id`
 * (`Schema::getResourceNode()`): узлы с `id` над ним — предки, узлы без `id` под ним — связи документа.
 *
 * Ресурс и его id — запрошенный узел схемы: отдельно парсеру они не передаются, поэтому id операции и id адреса
 * разойтись не могут. `data` — один ресурс, его `type` и `id` совпадают с адресом (иначе 409). У ресурса нужен
 * метод `UPDATE` в `AbstractResource::getMethods()` (иначе 403). Связи документа — только названные в запрошенном
 * узле схемы. Предков вложенного адреса (`PATCH /certificates/1/domains/2`) парсер не трогает: их берёт из того же
 * адреса планировщик.
 *
 * Ответ (дело вызывающего): `204`; ресурса нет — 404 при выполнении (`WriteNotFoundException`).
 */
final class UpdateDocumentParser extends WriteDocumentParser
{
    /**
     * @param mixed  $document тело запроса после `json_decode(…, true)`; не объект — 400
     * @param Schema $schema   схема адреса (`PATCH /certificates/1` — корень с `id` 1); тот же объект получает
     *                         планировщик
     * @throws InvalidDocumentException
     * @throws LogicException если у корня схемы нет `id` — она ведёт к коллекции
     */
    public function parse(mixed $document, Schema $schema): UpdateOperation
    {
        self::checkDocument(document: $document);
        $node = $schema->getResourceNode();
        $resource = $node->resource;
        $id = (string) $node->id;
        $data = $document['data'] ?? null;
        if (!is_array($data) || $data === [] || array_is_list($data)) {
            throw new InvalidDocumentException(
                detail: 'data must be a single resource object',
                pointer: '/data',
                status: '400',
            );
        }
        self::rootType(item: $data, resource: $resource, pointer: '/data');
        if (($data['id'] ?? null) !== $id) {
            throw new InvalidDocumentException(
                detail: "id must be {$id}, as in the URL",
                pointer: '/data/id',
                status: '409',
            );
        }
        $this->index(document: $document, root_keys: ["{$resource::getType()}:id:{$id}" => true]);

        $statement = $this->getUpdateOperation(item: $data, schema: $node, pointer: '/data');
        $this->checkUsed();

        return $statement;
    }
}
