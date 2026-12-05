<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Insert;

use Ggs\JsonApiEngine\Parser\Exception\InvalidDocumentException;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Route\RoutePath;
use LogicException;

/**
 * Парсер POST: документ → список statement (`InsertOperation`), по одному на каждый новый ресурс `data`. Формат
 * документа, общие проверки и строгость — в докблоке `WriteDocumentParser`; здесь только то, что отличает POST.
 *
 * Поток: документ + путь маршрута к коллекции (`RoutePath::ofCollection()`) → корни дерева операций в порядке
 * `data`.
 *
 * `data` — ресурс или непустой список ресурсов, каждый — новый корень (метод `INSERT` в
 * `AbstractResource::getMethods()`, иначе 403): `type` — ресурс точки входа, то есть последнее звено пути (иначе
 * 409), `id` нет (клиентский id не поддерживается — 403), `lid` не обязателен. POST — частный случай PATCH: у
 * потомков нового корня только `lid` (существующих детей у нового ресурса нет), пометок `meta.op` нет, полной
 * замены нет.
 *
 * Из пути берётся только ресурс последнего звена. Предков вложенного маршрута (`POST /certificates/1/domains`)
 * парсер не трогает: колонку связи с родителем берёт из того же пути планировщик (`EntityRouteParentNode`),
 * существование родителя проверяет исполнитель (`EntityRouteParentWriter`).
 *
 * Ответ (дело вызывающего): один ресурс — `201` + `Location` + `{data: {type, id}}`; список — `201` без
 * `Location`, `data` — идентификаторы в порядке запроса.
 */
final class InsertDocumentParser extends WriteDocumentParser
{
    /**
     * @param mixed     $document тело запроса после `json_decode(…, true)`; не объект — 400
     * @param RoutePath $route    путь к коллекции (`RoutePath::ofCollection()`; `POST /certificates` → коллекция
     *                            сертификатов); тот же объект получает планировщик
     * @return list<InsertOperation> корни дерева операций в порядке `data`
     * @throws InvalidDocumentException
     * @throws LogicException если путь ведёт к одному ресурсу, а не к коллекции
     */
    public function parse(mixed $document, RoutePath $route): array
    {
        $resource = $route->getResource();
        if ($route->getId() !== null) {
            throw new LogicException("Route path to the resource {$resource} {$route->getId()} names no collection to insert into");
        }
        self::checkDocument(document: $document);
        $data = $document['data'] ?? null;
        if (!is_array($data) || $data === []) {
            throw new InvalidDocumentException(
                detail: 'data must be a resource or a non-empty list of resources',
                pointer: '/data',
                status: '400',
            );
        }
        $items = array_is_list($data) ? $data : [$data];
        $pointers = ['/data'];
        if (array_is_list($data)) {
            $pointers = array_map(static fn(int $index): string => "/data/{$index}", array_keys($data));
        }

        $root_keys = [];
        foreach ($items as $index => $item) {
            $pointer = $pointers[$index];
            self::rootType(item: $item, resource: $resource, pointer: $pointer);
            if (isset($item['id'])) {
                throw new InvalidDocumentException(
                    detail: 'client-generated ids are not supported',
                    pointer: "{$pointer}/id",
                    status: '403',
                );
            }
            if (!isset($item['lid'])) {
                continue;
            }
            if (!is_string($item['lid']) || $item['lid'] === '') {
                throw new InvalidDocumentException(
                    detail: 'lid must be a non-empty string',
                    pointer: "{$pointer}/lid",
                    status: '400',
                );
            }
            $key = "{$resource::getType()}:lid:{$item['lid']}";
            if (isset($root_keys[$key])) {
                throw new InvalidDocumentException(
                    detail: "duplicate resource {$key}",
                    pointer: $pointer,
                    status: '400',
                );
            }
            $root_keys[$key] = true;
        }
        $this->index(document: $document, root_keys: $root_keys);

        $statements = array_map(
            fn(int $index): InsertOperation => $this->getInsertOperation(
                item: $items[$index],
                class: $resource,
                pointer: $pointers[$index],
            ),
            array_keys($items),
        );
        $this->checkUsed();

        return $statements;
    }
}
