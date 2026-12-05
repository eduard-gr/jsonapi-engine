<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана записи: предок из пути вложенного маршрута (`POST /certificates/{certificate_id}/domains`). Ближайший
 * предок — родитель ресурса точки входа — стоит в `WriteRootNode::$route`, его собственный предок — в `ancestor`,
 * и так до дальнего: путь — односвязный список от ближайшего.
 *
 * Форма — какой ресурс предок, имя его аргумента и колонки связи с ребёнком; id — значение из адреса, в плане его
 * нет (его получает `WriterBuilder::getRoot()` в `arguments`). Исполнитель — `Executor\Write\EntityRouteParentWriter`:
 * проверка, что родитель есть под всеми своими предками, и колонка связи для корней.
 *
 * Связь звена — по владению (первичный ключ на стороне предка) и ведёт к следующему ресурсу пути; колонка связи
 * предка с его собственным предком лежит в его главной таблице: это проверяет `WritePlanner` (иначе LogicException).
 * Пара при чтении — предки корневой строки в `Plan\Select\SelectPlanner::plan()`. Неизменяемый, без состояния.
 */
final readonly class EntityRouteParentNode
{
    /**
     * @param class-string<AbstractResource> $parent
     * @param string                         $argument имя аргумента маршрута с id этого ресурса
     * @param array{0: string, 1: string}    $relation [первичный ключ этого ресурса, колонка связи его ребёнка]
     * @param self|null                      $ancestor предок этого ресурса по пути; null — он дальний
     */
    public function __construct(
        public string $parent,
        public string $argument,
        public array $relation,
        public ?self $ancestor = null,
    ) {}
}
