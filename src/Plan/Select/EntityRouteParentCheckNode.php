<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

/**
 * Корень плана чтения под родителем из вложенного маршрута (`GET /assets/{id}/tags`): перед чтением детей
 * проверяется, что родитель есть и виден. 1 вход — план детей.
 *
 * Ставит `SelectPlanner::plan()` над готовым планом (после шага sql), когда ему назван родитель. Сам узел детей не
 * ограничивает — это делает цепочка предков: запрос родителя по id стал дальним предком корневой строки (CTE и
 * `IN`, см. `EntityScanNodeDraft::withSelect()`), и все запросы под корнем повторяют его условие. Узел отвечает
 * только за 404: без него неизвестный родитель дал бы пустой список.
 *
 * `parent` — запрос строки родителя по id: модель родителя (с её постоянными колонками, view, RLS), в списке только
 * первичный ключ. Невидимый пользователю родитель не найдётся так же, как несуществующий. Исполнитель —
 * `Executor\Select\EntityRouteParentCheckReader`: нет строки — `Executor\Exception\SelectNotFoundException` (404).
 *
 * Только сущности: родитель или ребёнок над чужим источником (`Model\ForeignDataSource`) — `LogicException`
 * планировщика, аргументы маршрута такому источнику передаются как есть.
 *
 * Пара при записи — `Plan\Write\EntityRouteParentNode`. Иммутабелен.
 */
final readonly class EntityRouteParentCheckNode
{
    /**
     * @param EntityScanNode                                      $parent запрос строки родителя по id
     * @param int                                                 $id     id родителя из маршрута — для текста ошибки
     * @param string                                              $name   имя связи родителя, под которой читаются дети
     * @param EntityScanNode|JoinNode                             $input  план детей
     */
    public function __construct(
        public EntityScanNode $parent,
        public int $id,
        public string $name,
        public EntityScanNode|JoinNode $input,
    ) {}
}
