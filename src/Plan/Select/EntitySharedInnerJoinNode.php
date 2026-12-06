<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

/**
 * ONE_TO_ONE, обязательная связь: ресурс inner живёт в той же SQL-строке, что и outer, и строка без него в
 * результат не попадает.
 *
 * Появляется из фильтра наличия связи (`filter[driver][exists]=true`, запись `QueryParser::FILTER_EXISTS` в дереве
 * запроса): `SelectPlanner::fromTree()` ставит его вместо `EntitySharedJoinNode` для названной связи и для всех
 * связей 1-1 на пути к ней от корня строки. В SQL строки это `JOIN` вместо `LEFT JOIN`
 * (`EntityScanNodeDraft::getFrom()`), `ON` — то же условие связи. Условие стоит в соединении, а не в `WHERE`,
 * поэтому вместе с `FROM` строки попадает в тело CTE предка: подключённые ресурсы читаются только для отобранных
 * родителей.
 *
 * Пустой наследник: во всём остальном (место в строке, ключи, читатель `EntitySharedJoinReader`) это то же
 * соединение, и выбор сделан планом, а не условием внутри построения SQL. Фильтры по атрибутам ресурса inner
 * остаются группой `(ключ пуст или условие)` — при `JOIN` ключ не бывает пуст, и группа равна самому условию.
 *
 * Ограничения: только сущности — связь 1-1 с чужим источником соединяет PHP (`HashOneJoinNode`), сделать её
 * обязательной нельзя (`SeparateForeignDataRule` бросает `LogicException`; парсер такой запрос отклоняет раньше).
 * Отрицания («связи нет») нет.
 */
final class EntitySharedInnerJoinNode extends EntitySharedJoinNode {}
