<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use DateTimeImmutable;
use DateTimeZone;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use LogicException;

/**
 * Присланные атрибуты одного ресурса документа: имя в API → значение. Лежит в операции (`InsertOperation::$attributes`,
 * `UpdateOperation::$attributes`) и приходит в код ресурса: в `deserialize()` (`Resource\DeserializeInterface`)
 * аргументом, в `insert()`/`update()` (`Resource\InsertInterface`, `Resource\UpdateInterface`) — в операции. Пара —
 * `ReferenceValues` (связи по внешнему ключу).
 *
 * Зачем класс, а не массив: значение атрибута парсер не проверяет (только имя, право записи и `null` без
 * `nullable`), его тип — дело ресурса. Методы `getString()`, `getInt()`… проверяют тип и сами бросают
 * `Resource\Exception\InvalidAttributeException` с именем атрибута — клиент получает 400. «Не прислан» и «прислан `null`» не
 * путаются: первое — `has()`, второе — значение метода `getNullable…()`.
 *
 * Здесь только присланное: присутствие имени, а не значение, решает, что атрибут трогать. Спросить значение
 * неприсланного атрибута — ошибка кода ресурса, `LogicException`: сначала `has()`. Так опечатка в имени не
 * превращается молча в `null`.
 *
 * Типы — как в JSON, без приведения: строка `"5"` — не целое, `1` — не `true`. Одно исключение: `getFloat()` принимает
 * целое (`1000` и `1000.0` в JSON — одно число). Описание ресурса класс не знает: что тип совпадает с `type` атрибута,
 * он не проверяет.
 *
 * Дата и время в JSON — строки, их разбирают `getDate()` (`2026-12-03`) и `getDateTime()` (RFC 3339:
 * `2026-12-03T16:56:16+02:00`) — те же форматы, в которых движок отдаёт `date` и `datetime` при чтении. Формат
 * строгий: другая запись, несуществующая дата или время без смещения — `InvalidAttributeException`. Теми же методами
 * `Executor\Write\ResourceDeserializer` проверяет атрибуты типов `date` и `datetime`, которые пишет сам движок.
 *
 * Атрибут, у колонки которого объявлен класс значения (`class` в `#[EntityAttribute]`), ресурс получает готовым
 * объектом — `getObject()`, `getObjects()`: объект построен и проверен ещё при разборе документа
 * (`Resource\AttributeObjectBuilder`), плохое значение до ресурса не доходит.
 *
 * Движок значения не читает по одному: `Executor\Write\ResourceDeserializer` перебирает `toArray()`.
 */
final readonly class AttributeValues
{
    /**
     * @param array<string, mixed>  $values  имя атрибута в API → присланное значение
     * @param array<string, object> $objects имя атрибута → объект его значения по классу колонки (`class` в
     *                                       `#[EntityAttribute]`); только у присланных не-`null` атрибутов с классом.
     *                                       Строит `WriteDocumentParser` (`Resource\AttributeObjectBuilder`)
     */
    public function __construct(
        private array $values = [],
        private array $objects = [],
    ) {}

    /**
     * Атрибут прислан — хотя бы и со значением `null`.
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /**
     * Не прислано ни одного атрибута.
     */
    public function isEmpty(): bool
    {
        return $this->values === [];
    }

    /**
     * @return list<string> имена присланных атрибутов в порядке документа
     */
    public function getNames(): array
    {
        return array_keys($this->values);
    }

    /**
     * @return array<string, mixed> имя → значение, как прислано
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * Объект значения атрибута, построенный по классу его колонки: правило значения уже проверено конструктором
     * класса при разборе документа. У составного атрибута — один объект на все его колонки.
     *
     * @throws InvalidAttributeException если прислан `null` (для него объекта нет: см. `getNullableObject()`)
     * @throws LogicException            если атрибут не прислан или у его колонки нет класса
     */
    public function getObject(string $name): object
    {
        if ($this->getValue($name) === null) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} can not be null",
            );
        }

        return $this->objects[$name] ?? throw new LogicException("attribute {$name} has no class: declare class in #[EntityAttribute]");
    }

    /**
     * @throws LogicException если атрибут не прислан или у его колонки нет класса
     */
    public function getNullableObject(string $name): ?object
    {
        return $this->getValue($name) === null ? null : $this->getObject($name);
    }

    /**
     * Объекты значений всех присланных атрибутов с классом, в порядке документа: готовый набор для записи
     * (`$repository->update($id, ...$attributes->getObjects())`). Атрибутов, присланных `null`, и атрибутов без
     * класса здесь нет.
     *
     * @return list<object>
     */
    public function getObjects(): array
    {
        return array_values($this->objects);
    }

    /**
     * Имена атрибутов, присланных со значением `null`: их надо стереть. Пустого состояния у класса значения нет —
     * стирание видно здесь, а не по объекту.
     *
     * @return list<string>
     */
    public function getNullNames(): array
    {
        return array_keys(array_filter($this->values, static fn(mixed $value): bool => $value === null));
    }

    /**
     * Значение как прислано, без проверки типа.
     *
     * @throws LogicException если атрибут не прислан
     */
    public function getValue(string $name): mixed
    {
        if (!array_key_exists($name, $this->values)) {
            throw new LogicException("attribute {$name} is not sent: check has() first");
        }

        return $this->values[$name];
    }

    /**
     * @throws InvalidAttributeException если значение — не строка (в том числе `null`)
     * @throws LogicException            если атрибут не прислан
     */
    public function getString(string $name): string
    {
        $value = $this->getValue($name);
        if (!is_string($value)) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} must be a string",
            );
        }

        return $value;
    }

    /**
     * @throws InvalidAttributeException если значение — не целое (в том числе `null`)
     * @throws LogicException            если атрибут не прислан
     */
    public function getInt(string $name): int
    {
        $value = $this->getValue($name);
        if (!is_int($value)) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} must be an integer",
            );
        }

        return $value;
    }

    /**
     * Целое тоже принимается: `1000` и `1000.0` в JSON — одно число.
     *
     * @throws InvalidAttributeException если значение — не число (в том числе `null`)
     * @throws LogicException            если атрибут не прислан
     */
    public function getFloat(string $name): float
    {
        $value = $this->getValue($name);
        if (!is_int($value) && !is_float($value)) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} must be a number",
            );
        }

        return (float) $value;
    }

    /**
     * @throws InvalidAttributeException если значение — не `true`/`false` (в том числе `null`)
     * @throws LogicException            если атрибут не прислан
     */
    public function getBool(string $name): bool
    {
        $value = $this->getValue($name);
        if (!is_bool($value)) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} must be a boolean",
            );
        }

        return $value;
    }

    /**
     * Значение составного атрибута: объект или список JSON. Что внутри, разбирает ресурс.
     *
     * @throws InvalidAttributeException если значение — не объект и не список (в том числе `null`)
     * @throws LogicException            если атрибут не прислан
     */
    public function getArray(string $name): array
    {
        $value = $this->getValue($name);
        if (!is_array($value)) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} must be an object or a list",
            );
        }

        return $value;
    }

    /**
     * Календарная дата `ГГГГ-ММ-ДД` (атрибут типа `date`) — полночь UTC этого дня.
     *
     * @throws InvalidAttributeException если значение — не строка такого вида или такой даты нет (`2026-02-30`)
     * @throws LogicException            если атрибут не прислан
     */
    public function getDate(string $name): DateTimeImmutable
    {
        $value = $this->getValue($name);
        $date = is_string($value)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'))
            : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} must be a calendar date: YYYY-MM-DD",
            );
        }

        return $date;
    }

    /**
     * Момент времени по RFC 3339 (атрибут типа `datetime`): `2026-12-03T16:56:16+02:00`, доли секунды допустимы,
     * смещение обязательно (`Z` или `±чч:мм`). Объект хранит присланное смещение.
     *
     * @throws InvalidAttributeException если значение — не строка такого вида или такого момента нет
     * @throws LogicException            если атрибут не прислан
     */
    public function getDateTime(string $name): DateTimeImmutable
    {
        $value = $this->getValue($name);
        $date_time = false;
        if (is_string($value)
                && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1) {
            try {
                $date_time = new DateTimeImmutable($value);
            } catch (\Exception) {
                $date_time = false;
            }
        }
        // Несуществующие дату и время PHP молча переносит (30 февраля → 2 марта): сверяем с присланным
        if ($date_time === false || !is_string($value) || $date_time->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: "{$name} must be a date and time in RFC 3339: YYYY-MM-DDTHH:MM:SS+HH:MM",
            );
        }

        return $date_time;
    }

    /**
     * @throws InvalidAttributeException если значение — не строка и не `null`
     * @throws LogicException            если атрибут не прислан
     */
    public function getNullableString(string $name): ?string
    {
        return $this->getValue($name) === null ? null : $this->getString($name);
    }

    /**
     * @throws InvalidAttributeException если значение — не целое и не `null`
     * @throws LogicException            если атрибут не прислан
     */
    public function getNullableInt(string $name): ?int
    {
        return $this->getValue($name) === null ? null : $this->getInt($name);
    }

    /**
     * @throws InvalidAttributeException если значение — не число и не `null`
     * @throws LogicException            если атрибут не прислан
     */
    public function getNullableFloat(string $name): ?float
    {
        return $this->getValue($name) === null ? null : $this->getFloat($name);
    }

    /**
     * @throws InvalidAttributeException если значение — не `true`/`false` и не `null`
     * @throws LogicException            если атрибут не прислан
     */
    public function getNullableBool(string $name): ?bool
    {
        return $this->getValue($name) === null ? null : $this->getBool($name);
    }

    /**
     * @throws InvalidAttributeException если значение — не дата `ГГГГ-ММ-ДД` и не `null`
     * @throws LogicException            если атрибут не прислан
     */
    public function getNullableDate(string $name): ?DateTimeImmutable
    {
        return $this->getValue($name) === null ? null : $this->getDate($name);
    }

    /**
     * @throws InvalidAttributeException если значение — не дата и время RFC 3339 и не `null`
     * @throws LogicException            если атрибут не прислан
     */
    public function getNullableDateTime(string $name): ?DateTimeImmutable
    {
        return $this->getValue($name) === null ? null : $this->getDateTime($name);
    }

    /**
     * @throws InvalidAttributeException если значение — не объект, не список и не `null`
     * @throws LogicException            если атрибут не прислан
     */
    public function getNullableArray(string $name): ?array
    {
        return $this->getValue($name) === null ? null : $this->getArray($name);
    }
}
