<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use LogicException;

/**
 * Данные операции → строка ресурса «колонка модели → значение» по описанию ресурса: общий шаг границы уровней
 * у вставки (`InsertResourceWriter`) и изменения (`UpdateResourceWriter`). Зеркало `SerializeReader`: тот собирает
 * ресурс из строки (сериализация), этот — строку из ресурса (десериализация).
 *
 * Документ JSON:API класс не разбирает: это делает `Parser\Write\WriteDocumentParser`, а сюда приходят уже данные
 * операции (`Parser\Write\AttributeValues`, `Parser\Write\ReferenceValues`). Десериализация здесь — вторая половина пути «документ → строка»: имена
 * API → колонки модели.
 *
 * Поток: присланные атрибуты (по колонке из описания атрибута, `getAttribute()->column`) и связи по внешнему ключу (`provider` → `provider_id`:
 * id цели, `null` → NULL) → строка. В строке только присланное: присутствие ключа, а не значение, решает, что колонку
 * трогать. Значение атрибута идёт в его колонку как есть. Перед этим проверяется значение атрибута типа `date`
 * (`ГГГГ-ММ-ДД`) и `datetime` (RFC 3339 со смещением) — теми же правилами, что `AttributeValues::getDate()` и
 * `getDateTime()`; не подошло — `Resource\Exception\InvalidAttributeException` (наверху 400 с именем атрибута), а не ошибка
 * базы. В колонку идёт присланная строка, не объект. Значение атрибута типа `json` (объект, список или скаляр
 * документа) идёт в колонку текстом JSON (`json_encode`), целиком: колонка заменяется, ключи не сливаются; `null` —
 * NULL колонки, а не JSON `null`. Остальные типы не проверяются. Остальные аргументы `getRow()` (колонки связи с
 * родителем, id — у создаваемого ресурса `null`) — контекст для ручной десериализации; раскладке по описанию они
 * не нужны.
 *
 * Объект создаётся на ресурс: его строит `WriterBuilder` и отдаёт писателям ресурса. С ресурса читается только
 * описание, методов экземпляра этот класс не вызывает.
 *
 * Ручная десериализация — наследник `ManualResourceDeserializer`: ресурс, реализующий `Resource\DeserializeInterface`,
 * строит строку сам. Какой из двух классов дать писателю, решает тот, кто строит дерево (`WriterBuilder` — по классу
 * ресурса из плана). Сам этот класс метод не вызывает и такой ресурс не принимает: получив его в дереве, собранном
 * руками, он бросает `LogicException` в конструкторе — разложить по описанию ресурс, который строит строку сам,
 * значило бы молча записать не то.
 *
 * Составной атрибут (список колонок в `column`) по описанию не разложить — `LogicException`: такому ресурсу нужен
 * `DeserializeInterface` (или `mode` READ у атрибута, тогда его отклонит парсер). Вход проверен парсером; неизвестный
 * атрибут или связь не по внешнему ключу — `LogicException`.
 */
readonly class ResourceDeserializer
{
    /**
     * @throws LogicException если ресурс не подходит этому классу (см. `prepare()`)
     */
    public function __construct(
        protected AbstractResource $resource,
    ) {
        $this->prepare();
    }

    /**
     * Проверка ресурса при создании; наследник заменяет её своей.
     *
     * @throws LogicException если ресурс реализует `DeserializeInterface`: его строку строит
     *                        `ManualResourceDeserializer`
     */
    protected function prepare(): void
    {
        if ($this->resource instanceof DeserializeInterface) {
            throw new LogicException(
                $this->resource::class . ' implements ' . DeserializeInterface::class . ': use '
                . ManualResourceDeserializer::class,
            );
        }
    }

    /**
     * @param AttributeValues      $attributes присланные атрибуты: имя в API → значение
     * @param ReferenceValues      $references связи по внешнему ключу: имя → цель
     * @param array<string, mixed> $link       колонки связи с родителем → значение
     * @param int|null             $id         id изменяемого ресурса; null — ресурс создаётся
     * @return array<string, mixed> колонка модели → значение
     * @throws LogicException            если атрибут неизвестен или составной, связь — не по внешнему ключу
     * @throws InvalidAttributeException если значение атрибута типа `date` или `datetime` не в своём формате
     */
    public function getRow(AttributeValues $attributes, ReferenceValues $references, array $link, ?int $id): array
    {
        $resource = $this->resource;
        $class = $resource::class;
        $row = [];
        foreach ($attributes->toArray() as $name => $value) {
            $attribute = $resource::getAttribute($name)
                ?? throw new LogicException("{$class}: unknown attribute {$name}");
            if ($attribute->isComposite()) {
                throw new LogicException(
                    "{$class}: composite attribute {$name} can not be written without " . DeserializeInterface::class,
                );
            }
            if ($value !== null) {
                // Дата и время приходят строкой: формат проверяется здесь, иначе плохое значение — ошибка базы
                $type = $resource::getAttributeType($name);
                if ($type === AbstractResource::DATE) {
                    $attributes->getDate($name);
                } elseif ($type === AbstractResource::DATETIME) {
                    $attributes->getDateTime($name);
                } elseif ($type === AbstractResource::JSON) {
                    // Колонка json: значение документа (объект, список, скаляр) пишется текстом JSON, целиком
                    $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            $row[$attribute->column ?? $name] = $value;
        }
        foreach ($references->toArray() as $name => $target) {
            $foreign = $resource::getForeignRelationship($name)
                ?? throw new LogicException("{$class}: {$name} is not a foreign-key relationship");
            $row[(string) $foreign->relation[0]] = $target?->id;
        }

        return $row;
    }
}
