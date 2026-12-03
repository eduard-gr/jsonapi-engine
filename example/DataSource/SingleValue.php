<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

/**
 * Объект поля, из которого можно взять одно значение. По образцу Stringable: интерфейс
 * говорит только «значение можно прочитать»; какого оно вида, уточняют StringValue и NumberValue.
 * Составной объект поля (LocationAttribute) его не реализует: одного значения у него нет.
 */
interface SingleValue
{
    public mixed $value { get; }
}
