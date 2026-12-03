<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

/** Отдаёт число: класс сужает тип до int либо до float. */
interface NumberValue extends SingleValue
{
    public int|float $value { get; }
}
