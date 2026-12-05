<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

/**
 * Корень плана записи: дерево ресурсов (`input`), привязка к родителю из пути вложенного маршрута (`route`, null —
 * маршрут не вложенный) и имя аргумента с id самого ресурса (`argument`, null — путь его не называет: сам id лежит в
 * операции, аргумент нужен только для сверки с ней, см. `WriterBuilder::getRoot()`). Строит `WritePlanner::plan()`. Исполнитель — `Executor\Write\WriteRootWriter`: сначала проверки
 * по всему запросу, потом корни дерева операций по очереди.
 *
 * Сюда же лягут проверки целей связей по внешнему ключу (пока не делаются: несуществующая цель — ошибка внешнего
 * ключа базы): им тоже нужны id всех элементов места до первой записи.
 *
 * Транзакции в плане нет: весь вызов — разбор, план, сборка, выполнение — оборачивает вызывающий (см.
 * `Executor\Write\WriteRootWriter`).
 *
 * Неизменяемый, без состояния.
 */
final readonly class WriteRootNode
{
    public function __construct(
        public WriteJoinNode|EntityReplaceNode|WriteOperationNode $input,
        public ?EntityRouteParentNode $route,
        public ?string $argument = null,
    ) {}
}
