<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Корень плана чтения одного ресурса по адресу (`GET /assets/{id}`): в документе `data` — объект, а не список; нет
 * ресурса — 404. 1 вход — план ресурса.
 *
 * Ставит `SelectPlanner::plan()` над готовым планом, когда ему назван `id`. Сам узел строки не ограничивает: условие
 * `<первичный ключ> = id` планировщик добавил корневому ресурсу как фильтр — оно стоит в его запросе и в цепочке
 * предков запросов детей. Объявлять фильтр по `id` у ресурса для этого не нужно. Узел отвечает за форму ответа:
 * исполнитель `Executor\Select\SingleResourceReader` отдаёт ровно один ресурс или бросает
 * `Executor\Exception\SelectNotFoundException` (404), а `ReaderBuilder::getDocument()` по этому узлу создаёт документ с
 * `data`-объектом.
 *
 * Источник любой: у ресурса над чужим источником условие приходит в `select()` обычным условием `eq`.
 * Под родителем маршрута (`/assets/{id}/tags/{id}`) вход — `EntityRouteParentCheckNode`: родитель проверяется первым.
 * Иммутабелен.
 */
final readonly class SingleResourceNode
{
    /**
     * @param class-string<AbstractResource> $resource корневой ресурс — для текста ошибки
     * @param int                            $id       id из маршрута
     */
    public function __construct(
        public string $resource,
        public int $id,
        public EntityRouteParentCheckNode|EntityScanNode|ForeignDataScanNode|JoinNode $input,
    ) {}
}
