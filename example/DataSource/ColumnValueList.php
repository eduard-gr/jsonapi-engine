<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

use BackedEnum;
use Countable;
use DateTimeInterface;

/**
 * Перечень «колонка => значение» для запроса записи: накапливает пары (поле целиком - через
 * addField(), произвольные пары - через add()) и отдаёт их параметры. Общая часть перечней
 * SetClauseList (UPDATE) и InsertValueList (INSERT): как пары становятся узлами запроса, знает
 * наследник. О таблице, ключе и условиях ничего не знает, запрос целиком строит репозиторий.
 */
abstract class ColumnValueList implements Countable
{
    /** Префикс параметра: отделяет значения перечня от параметров условий (`:ID`) */
    protected const PREFIX = '';

    /** Моменты времени передаются в базу со смещением и микросекундами */
    private const TIMESTAMP_FORMAT = 'Y-m-d\\TH:i:s.uP';

    /** @var array<string, string|int|float|bool|null> колонка => значение */
    protected array $values = [];

    /**
     * Значение колонки, названной повторно, заменяет прежнее. Момент времени и enum
     * переводятся в то, что пишется в базу.
     *
     * @param array<string, mixed> $columnValues колонка => значение
     */
    public function add(array $columnValues): void
    {
        foreach ($columnValues as $column => $value) {
            if ($value instanceof DateTimeInterface) {
                $value = $value->format(self::TIMESTAMP_FORMAT);
            } elseif ($value instanceof BackedEnum) {
                $value = $value->value;
            }

            $this->values[$column] = $value;
        }
    }

    /**
     * Добавляет поле целиком: колонки берутся из атрибутов Column его класса, значения - из
     * самого объекта. У Nullify класс поля известен, а значения нет: во все колонки поля
     * пишется null.
     */
    public function addField(object $field): void
    {
        [$class, $value] = $field instanceof Nullify ? [$field->field, null] : [$field::class, $field];

        $columnValues = [];

        foreach (Columns::of($class) as $property => $column) {
            $columnValues[$column] = $value?->$property;
        }

        $this->add($columnValues);
    }

    public function count(): int
    {
        return count($this->values);
    }

    /**
     * @return array<string, string|int|float|bool|null> параметр => значение
     */
    public function parameters(): array
    {
        $parameters = [];

        foreach ($this->values as $column => $value) {
            $parameters[':' . static::parameter($column)] = $value;
        }

        return $parameters;
    }

    protected static function parameter(string $column): string
    {
        return static::PREFIX . strtoupper($column);
    }
}
