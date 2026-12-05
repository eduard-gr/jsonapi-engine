<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Корень плана чтения коллекции под предками маршрута (`GET /assets/{asset_id}/tags`): пустой список отвечает 404,
 * если самих предков нет. 2 входа — запрос цепочки и план детей.
 *
 * Ставит `SelectPlanner::plan()` над готовым планом, когда в пути есть предки, а у ресурса точки входа аргумента
 * нет. Сам узел детей не ограничивает — это делает цепочка предков: запросы предков по id стали дальними предками
 * корневой строки (CTE и `IN`, см. `EntityScanNodeDraft::withSelect()`), и все запросы под корнем повторяют их
 * условия. Узел отвечает только за ответ на пустой результат: пустой список законен (у родителя может не быть
 * детей), поэтому «нет детей» от «нет родителя» отличает отдельный запрос.
 *
 * `chain` — запрос строки ближайшего предка со всеми его предками в CTE: модели предков с их постоянными колонками,
 * view, RLS — невидимый пользователю предок не найдётся так же, как несуществующий. Исполнитель —
 * `Executor\Select\EntityThrowIfRouteNotFoundReader`: запрос `chain` выполняется, только если план детей не дал ни
 * одного ресурса; нет строки — `Executor\Exception\SelectNotFoundException` (404).
 *
 * Значения id в плане нет: `argument` — имя аргумента ближайшего предка, значение даёт сборщик; какое именно звено
 * длинной цепочки не сошлось, не выясняется — ошибка называет ближайшего предка.
 *
 * Только сущности: предок или ребёнок над чужим источником (`Model\ForeignDataSource`) — `LogicException`
 * планировщика. Пара для одного ресурса — `ThrowIfNotFoundNode` (там проверки цепочки нет: пустой результат — сразу
 * 404). При записи тот же путь даёт `Plan\Write\EntityRouteParentNode` (родитель проверяется до первой записи). Иммутабелен.
 */
final readonly class EntityThrowIfRouteNotFoundNode
{
    /**
     * @param class-string<AbstractResource> $resource ближайший предок — для текста ошибки
     * @param string                         $argument имя аргумента с его id — для текста ошибки
     * @param EntityScanNode                 $chain    запрос строки ближайшего предка с его предками
     * @param EntityScanNode|JoinNode        $input    план детей
     */
    public function __construct(
        public string $resource,
        public string $argument,
        public EntityScanNode $chain,
        public EntityScanNode|JoinNode $input,
    ) {}
}
