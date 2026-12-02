<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

use LogicException;
use ReflectionClass;

/**
 * Колонки класса поля по его атрибутам Column: отсюда их берёт запись (SetClauseList).
 */
final class Columns
{
    /**
     * @param class-string $class класс поля
     * @return non-empty-array<string, string> свойство => колонка; у enum свойство одно, `value`
     * @throws LogicException у класса нет ни одного атрибута Column
     */
    public static function of(string $class): array
    {
        // атрибуты класса не меняются: читаем их один раз на процесс
        static $known = [];

        return $known[$class] ??= self::read($class);
    }

    /**
     * @param class-string $class
     * @return non-empty-array<string, string>
     */
    private static function read(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $columns = [];

        // атрибут на самом классе (enum): колонка для встроенного свойства value
        foreach ($reflection->getAttributes(Column::class) as $attribute) {
            $columns['value'] = $attribute->newInstance()->name;
        }

        foreach ($reflection->getProperties() as $property) {
            foreach ($property->getAttributes(Column::class) as $attribute) {
                $columns[$property->getName()] = $attribute->newInstance()->name;
            }
        }

        if ($columns === []) {
            throw new LogicException(sprintf('No columns declared for the field %s', $class));
        }

        return $columns;
    }
}
