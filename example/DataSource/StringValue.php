<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

/** Отдаёт текст. */
interface StringValue extends SingleValue
{
    public string $value { get; }
}
