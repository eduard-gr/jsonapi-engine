<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Select;

/**
 * Место значения из адреса в плане: имя аргумента маршрута вместо самого значения.
 *
 * Планировщик ставит условие по id ресурса пути (`SelectPlanner::plan()` с `path`), когда значения ещё нет: в
 * фильтре узла ресурса и в параметрах запроса (`EntityScanNode::$parameters`) на его месте лежит этот объект.
 * Значение даёт сборщик при каждом выполнении (`ReaderBuilder::build()`/`execute()` с `arguments`) — поэтому план
 * не зависит от значений адреса: один план на маршрут.
 *
 * Значение — id ресурса, целое: что строка из адреса — число, проверяет вызывающий (маршрутизатор). Нет значения с
 * таким именем или оно не целое — `LogicException`: ошибка вызывающего кода, не клиента.
 *
 * В JSON (вывод `SelectPlanPrinter`) — имя в фигурных скобках: `{certificate_id}`. Иммутабелен.
 */
final readonly class RouteArgument implements \JsonSerializable
{
    /**
     * @param string $name имя аргумента маршрута — ключ в `arguments` сборщика
     */
    public function __construct(
        public string $name,
    ) {}

    /**
     * Значение аргумента из значений одного выполнения.
     *
     * @param array<string, mixed> $arguments аргументы маршрута: имя → значение
     * @throws \LogicException если значения нет или оно не целое
     */
    public function getValue(array $arguments): int
    {
        if (!\array_key_exists($this->name, $arguments)) {
            throw new \LogicException("Route argument {$this->name} is required by the plan and was not given");
        }
        $value = $arguments[$this->name];
        if (!\is_int($value)) {
            throw new \LogicException("Route argument {$this->name} must be int, got " . get_debug_type($value));
        }

        return $value;
    }

    #[\Override]
    public function jsonSerialize(): string
    {
        return "{{$this->name}}";
    }
}
