<?php declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\DataSource;

use DateTimeImmutable;

/**
 * Просьба стереть поле: клиент прислал его со значением null. Значения нет, известно только,
 * какое это поле. Не объект поля: это часть запроса на изменение, а не данных.
 *
 * Отдельной отметки «поле можно стереть» у классов полей нет: null в запросе означает
 * «стереть». Какие поля принимают null, решает запрос: метод стираемого поля читает значение
 * через Nullify::whenEmpty(), метод обязательного отвечает на null отказом.
 */
final readonly class Nullify
{
    /**
     * @param class-string $field класс стираемого поля; Nullify общий для
     *                            всех таблиц (машина и другие), поэтому класс любой
     */
    public function __construct(
        public string $field,
    ) {
    }

    /**
     * Значение стираемого поля, прочитанное из тела: пустое превращается в просьбу стереть,
     * непустое - в объект поля. Что считать пустым - правило чтения запроса, а не самого
     * поля, поэтому оно здесь, а не в классах полей: null стирает поле, для текста стирает и
     * пустая строка. Само значение проверяет конструктор класса поля.
     *
     * Годится для поля с одним значением; составное (LocationAttribute) запрос разбирает сам.
     *
     * @template T of object
     * @param class-string<T> $class класс поля
     * @return T|self
     */
    public static function whenEmpty(
        string $class,
        string|int|float|DateTimeImmutable|null $value
    ): object
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return new self($class);
        }

        return new $class($value);
    }
}
