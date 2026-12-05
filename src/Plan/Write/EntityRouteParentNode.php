<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Route\RouteLink;

/**
 * Узел плана записи: предки ресурса точки входа из пути вложенного маршрута (`POST /certificates/1/domains`), от
 * ближайшего (родителя) к дальнему. Строит `WritePlanner::plan()` из `Route\RoutePath::getLinks()`.
 *
 * У каждого звена — ресурс-предок, его id из адреса и колонки связи с его ребёнком по пути. Исполнитель —
 * `Executor\Write\EntityRouteParentWriter`: проверка, что родитель есть под всеми своими предками, и колонка связи
 * для корней (`links[0]->column` со значением `links[0]->id`).
 *
 * Связь звена — по владению (это проверил `RoutePath`); колонка связи предка с его собственным предком лежит в его
 * главной таблице (это проверяет `WritePlanner`, иначе LogicException). Пара при чтении — предки корневой строки в
 * `Plan\Select\SelectPlanner::plan()`. Неизменяемый, без состояния.
 */
final readonly class EntityRouteParentNode
{
    /**
     * @param non-empty-list<RouteLink> $links предки от ближайшего: первый — родитель ресурса точки входа
     */
    public function __construct(
        public array $links,
    ) {}
}
