<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use BackedEnum;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\MetadataInterface;
use Ggs\JsonApiEngine\Model\ModelTree;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use LogicException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Объект значения атрибута по классу колонки: `#[EntityAttribute(type: …, class: VinAttribute::class)]`. Класс —
 * код приложения: правило значения записано в его конструкторе один раз, а движок при записи строит объект из
 * присланного значения и отдаёт ресурсу готовым (`Parser\Write\AttributeValues::getObject()`).
 *
 * Поток: присланное значение атрибута (не `null`) → приведение по типу колонки → объект класса. Вызывает
 * `Parser\Write\WriteDocumentParser` для каждого присланного атрибута, у колонки которого объявлен `class`; отказ —
 * `InvalidAttributeException`, парсер превращает его в 400 с указателем на атрибут — до первого запроса в базу.
 *
 * Виды класса:
 *  - перечисление со значениями (`enum DistanceUnit: string`) — `tryFrom()`; неизвестное значение — отказ;
 *  - класс с конструктором над одной колонкой — значение идёт единственным аргументом;
 *  - класс над несколькими колонками (составной атрибут: широта и долгота) — значение обязано быть объектом JSON,
 *    его члены передаются в конструктор по именам параметров (`{"latitude": …, "longitude": …}` →
 *    `new LocationAttribute(latitude: …, longitude: …)`), порядок членов не важен; лишний член и нехватка
 *    обязательного — отказ. Так неполное значение («широта без долготы») не собрать. n-й параметр конструктора
 *    соответствует n-й колонке атрибута (`column: [A, B]`): по ней берётся тип значения.
 *
 * Приведение по типу колонки — до конструктора, типы как в JSON, без приведения (см. `AttributeValues`): `int` —
 * целое, `float` — число (целое становится вещественным), `string` — строка, `bool` — `true`/`false`, `date` и
 * `datetime` — строка в формате `AttributeValues::getDate()`/`getDateTime()`, в конструктор приходит
 * `DateTimeImmutable`; `json` — как прислано. Объект создаётся вызовом из этого файла (строгие типы), а не
 * рефлексией: `ReflectionClass::newInstanceArgs()` привёл бы `"29"` к `29` молча.
 *
 * Отказ клиенту — любое исключение (`\Exception`) из конструктора: его текст становится текстом ошибки, имя
 * атрибута добавляет движок. Ошибка PHP (`\Error`: класс не принимает значение типа колонки, не хватает
 * параметров) — ошибка описания, `LogicException`; такие расхождения называет `AbstractResource::validate()`
 * (`getDescriptionErrors()`).
 *
 * Пустого состояния у класса нет: для `null` объект не строится — стирание видно по самому значению
 * (`AttributeValues::getNullNames()`).
 *
 * Только запись: при чтении классы не применяются, сохранённое значение не перепроверяется. Что делать с объектом
 * дальше, движок не знает: строку, которую он пишет сам (`ResourceDeserializer`), он строит из присланного значения,
 * а не из объекта, — правило класса при этом проверено, но преобразование значения в конструкторе (обрезка
 * пробелов) в колонку не попадёт.
 */
final class AttributeObjectBuilder
{
    /** @var array<class-string, list<ReflectionParameter>> класс → параметры конструктора */
    private static array $parameters = [];

    /**
     * Класс значения атрибута: `class` колонки сущности (у составного — общий для всех колонок); null — класса нет,
     * у ресурса нет модели или это не атрибут.
     *
     * @param class-string<AbstractResource> $resource
     * @return class-string|null
     * @throws LogicException если у колонок составного атрибута разные классы
     */
    public static function getClass(string $resource, string $name): ?string
    {
        $classes = self::getColumnClasses(resource: $resource, name: $name);
        if ($classes === [] || array_unique($classes) === [null]) {
            return null;
        }
        if (\count(array_unique($classes)) !== 1) {
            throw new LogicException("{$resource}: columns of attribute {$name} must share one class");
        }

        /** @var class-string */
        return $classes[0];
    }

    /**
     * Объект значения атрибута; null — у атрибута нет класса.
     *
     * @param class-string<AbstractResource> $resource
     * @param mixed                          $value    присланное значение, не `null`
     * @throws InvalidAttributeException значение не того вида или его не принял класс
     * @throws LogicException            описание класса расходится с описанием атрибута
     */
    public static function build(string $resource, string $name, mixed $value): ?object
    {
        $class = self::getClass(resource: $resource, name: $name);
        if ($class === null) {
            return null;
        }
        if (enum_exists($class)) {
            return self::getEnumCase(class: $class, name: $name, value: $value);
        }

        $attribute = $resource::getAttribute($name)
            ?? throw new LogicException("{$resource}: unknown attribute {$name}");
        $columns = $attribute->getColumns($name);
        $parameters = self::getParameters(class: $class);
        if (\count($parameters) !== \count($columns)) {
            throw new LogicException(
                "{$resource}: constructor of {$class} takes " . \count($parameters) . " parameters, attribute {$name} has "
                . \count($columns) . ' columns',
            );
        }
        $tree = ModelTree::of($resource);

        $arguments = [];
        if (!$attribute->isComposite()) {
            $arguments[$parameters[0]->getName()] = self::cast(value: $value, type: $tree->getColumnType($columns[0]), name: $name);
        } else {
            if (!\is_array($value) || ($value !== [] && array_is_list($value))) {
                throw new InvalidAttributeException(
                    attribute: $name,
                    detail: "{$name} must be an object",
                );
            }
            foreach ($parameters as $position => $parameter) {
                $member = $parameter->getName();
                if (!\array_key_exists($member, $value)) {
                    if ($parameter->isDefaultValueAvailable()) {
                        continue;
                    }
                    throw new InvalidAttributeException(
                        attribute: $name,
                        detail: "{$name}.{$member} is required",
                    );
                }
                $arguments[$member] = self::cast(
                    value: $value[$member],
                    type: $tree->getColumnType($columns[$position]),
                    name: "{$name}.{$member}",
                    attribute: $name,
                );
            }
            foreach (array_keys($value) as $member) {
                if (!\array_key_exists((string) $member, $arguments)) {
                    throw new InvalidAttributeException(
                        attribute: $name,
                        detail: "{$name}.{$member} is not a member of {$name}",
                    );
                }
            }
        }

        try {
            // Вызов из файла со строгими типами: значение не того типа — ошибка, а не молчаливое приведение
            return new $class(...$arguments);
        } catch (InvalidAttributeException $exception) {
            // Имя атрибута в API знает движок, а не класс значения
            throw new InvalidAttributeException(
                attribute: $name,
                detail: $exception->getMessage(),
            );
        } catch (\Exception $exception) {
            throw new InvalidAttributeException(
                attribute: $name,
                detail: $exception->getMessage(),
            );
        } catch (\Error $error) {
            throw new LogicException(
                "{$resource}: {$class} can not be built for attribute {$name}: {$error->getMessage()}",
                0,
                $error,
            );
        }
    }

    /**
     * Ошибки описания класса значения для `AbstractResource::validate()`: класс один на все колонки атрибута,
     * перечисление — со значениями и над одной колонкой подходящего типа, у класса открытый конструктор с числом
     * параметров, равным числу колонок, и типами параметров, которые принимают значение типа колонки.
     *
     * @param class-string<AbstractResource> $resource ресурс с корректной моделью
     * @return list<string>
     */
    public static function getDescriptionErrors(string $resource, string $name): array
    {
        $classes = self::getColumnClasses(resource: $resource, name: $name);
        if ($classes === [] || array_unique($classes) === [null]) {
            return [];
        }
        if (\count(array_unique($classes)) !== 1) {
            return ['columns of a composite attribute must share one class'];
        }
        /** @var class-string $class */
        $class = $classes[0];
        $attribute = $resource::getAttribute($name);
        if ($attribute === null || !class_exists($class)) {
            return [];
        }
        $columns = $attribute->getColumns($name);
        $tree = ModelTree::of($resource);

        if (enum_exists($class)) {
            $backing = (string) new ReflectionEnum($class)->getBackingType();
            if ($backing === '') {
                return ["class {$class} must be a backed enum"];
            }
            if (\count($columns) !== 1) {
                return ["enum {$class} can not span several columns"];
            }
            $expected = $backing === 'int' ? MetadataInterface::INT : MetadataInterface::STRING;

            return $tree->getColumnType($columns[0]) === $expected
                ? []
                : ["enum {$class} is backed by {$backing}, column {$columns[0]} must be {$expected}"];
        }

        $constructor = new ReflectionClass($class)->getConstructor();
        if ($constructor === null || !$constructor->isPublic()) {
            return ["class {$class} must have a public constructor"];
        }
        $parameters = $constructor->getParameters();
        if (\count($parameters) !== \count($columns)) {
            return ["constructor of {$class} takes " . \count($parameters) . ' parameters, the attribute has ' . \count($columns) . ' columns'];
        }
        $errors = [];
        foreach ($parameters as $position => $parameter) {
            if ($parameter->isVariadic()) {
                $errors[] = "constructor of {$class}: parameter {$parameter->getName()} can not be variadic";
                continue;
            }
            $type = $tree->getColumnType($columns[$position]);
            if (!self::isAccepted(parameter: $parameter, type: $type)) {
                $errors[] = "constructor of {$class}: parameter {$parameter->getName()} does not accept a value of "
                    . "column {$columns[$position]} ({$type})";
            }
        }

        return $errors;
    }

    /**
     * Классы колонок атрибута по порядку колонок (null — у колонки класса нет); пусто — не атрибут или у ресурса
     * нет модели.
     *
     * @param class-string<AbstractResource> $resource
     * @return list<string|null>
     */
    private static function getColumnClasses(string $resource, string $name): array
    {
        $attribute = $resource::getAttribute($name);
        if ($attribute === null || $resource::getKnownColumns() === null) {
            return [];
        }
        $tree = ModelTree::of($resource);
        $classes = [];
        foreach ($attribute->getColumns($name) as $column) {
            $class = $tree->getColumnDescription($column)['class'] ?? null;
            $classes[] = \is_string($class) ? $class : null;
        }

        return $classes;
    }

    /**
     * @param class-string $class
     * @throws InvalidAttributeException если такого значения у перечисления нет
     * @throws LogicException            если перечисление без значений
     */
    private static function getEnumCase(string $class, string $name, mixed $value): object
    {
        if (!is_subclass_of($class, BackedEnum::class)) {
            throw new LogicException("{$class} must be a backed enum");
        }
        $is_integer = (string) new ReflectionEnum($class)->getBackingType() === 'int';
        // Тип значения — как у перечисления, без приведения: "1" — не 1
        $case = ($is_integer ? \is_int($value) : \is_string($value)) ? $class::tryFrom($value) : null;

        return $case ?? throw new InvalidAttributeException(
            attribute: $name,
            detail: "{$name} has an unknown value",
        );
    }

    /**
     * Параметры конструктора класса; рефлексия — один раз на класс за процесс.
     *
     * @param class-string $class
     * @return list<ReflectionParameter>
     */
    private static function getParameters(string $class): array
    {
        return self::$parameters[$class] ??= new ReflectionClass($class)->getConstructor()?->getParameters() ?? [];
    }

    /**
     * Присланное значение в типе колонки (см. описание класса).
     *
     * @param string      $name      что называть в отказе: атрибут или его член (`location.latitude`)
     * @param string|null $attribute имя атрибута для отказа, если `$name` — член
     * @throws InvalidAttributeException если вид значения колонке не подходит
     */
    private static function cast(mixed $value, ?string $type, string $name, ?string $attribute = null): mixed
    {
        $values = new AttributeValues(
            values: [$name => $value],
        );
        try {
            return match ($type) {
                MetadataInterface::INT => $values->getInt($name),
                MetadataInterface::FLOAT => $values->getFloat($name),
                MetadataInterface::STRING => $values->getString($name),
                MetadataInterface::BOOL => $values->getBool($name),
                MetadataInterface::DATE => $values->getDate($name),
                MetadataInterface::DATETIME => $values->getDateTime($name),
                default => $value,
            };
        } catch (InvalidAttributeException $exception) {
            throw new InvalidAttributeException(
                attribute: $attribute ?? $name,
                detail: $exception->getMessage(),
            );
        }
    }

    /**
     * Принимает ли параметр конструктора значение типа колонки. Параметр без типа, `mixed` и составной тип
     * (объединение) считаются принимающими: их движок не разбирает.
     */
    private static function isAccepted(ReflectionParameter $parameter, ?string $type): bool
    {
        $declared = $parameter->getType();
        if (!$declared instanceof ReflectionNamedType || $declared->getName() === 'mixed') {
            return true;
        }
        $accepted = match ($type) {
            MetadataInterface::INT => ['int'],
            MetadataInterface::FLOAT => ['float'],
            MetadataInterface::STRING => ['string'],
            MetadataInterface::BOOL => ['bool'],
            MetadataInterface::DATE, MetadataInterface::DATETIME => [\DateTimeImmutable::class, \DateTimeInterface::class],
            default => null,
        };

        return $accepted === null || \in_array($declared->getName(), $accepted, true);
    }
}
