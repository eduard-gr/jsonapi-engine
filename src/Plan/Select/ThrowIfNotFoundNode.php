<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Корень плана чтения одного ресурса по адресу (`GET /assets/{asset_id}`, `GET /assets/{asset_id}/tags/{tag_id}`): в
 * документе `data` — объект, а не список; нет ресурса — 404. 1 вход — план ресурса.
 *
 * Ставит `SelectPlanner::plan()` над готовым планом, когда последнее звено пути называет аргумент. Сам узел строки
 * не ограничивает: условие `<первичный ключ> = <аргумент>` планировщик добавил корневому ресурсу как фильтр — оно
 * стоит в его запросе и в цепочке предков запросов детей, а предки пути стоят предками корневой строки. Объявлять
 * фильтр по `id` у ресурса для этого не нужно. Поэтому пустой результат и значит «по этому адресу ничего нет»:
 * отдельной проверки предков нет, какое звено не сошлось — не выясняется.
 *
 * Узел отвечает за форму ответа: исполнитель `Executor\Select\ThrowIfNotFoundReader` пропускает поток как есть и на
 * пустом потоке бросает `Executor\Exception\SelectNotFoundException` (404), а `ReaderBuilder::execute()` по этому
 * узлу создаёт документ с `data`-объектом.
 *
 * Значения id в плане нет: `argument` — имя аргумента маршрута, значение даёт сборщик.
 *
 * Источник любой: у ресурса над чужим источником условие приходит в `select()` обычным условием `eq` (значение
 * подставляет сборщик). Пара для коллекции под предками — `EntityThrowIfRouteNotFoundNode`. Иммутабелен.
 */
final readonly class ThrowIfNotFoundNode
{
    /**
     * @param class-string<AbstractResource>            $resource корневой ресурс — для текста ошибки
     * @param string                                    $argument имя аргумента с его id — для текста ошибки
     * @param EntityScanNode|ForeignDataScanNode|JoinNode $input    план ресурса
     */
    public function __construct(
        public string $resource,
        public string $argument,
        public EntityScanNode|ForeignDataScanNode|JoinNode $input,
    ) {}
}
