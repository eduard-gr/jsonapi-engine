<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;

/**
 * Ручная десериализация: ресурс сам превращает данные операции записи в строку «колонка модели → значение».
 * Реализуют наследники `AbstractResource`; пара — `SerializeInterface` (чтение).
 *
 * Интерфейс и есть признак: ресурс его реализует — значит, поддерживает операцию. `Executor\Write\WriterBuilder`
 * смотрит на класс ресурса из плана и даёт писателям такого ресурса (`InsertResourceWriter`, `UpdateResourceWriter`)
 * `ManualResourceDeserializer` вместо `ResourceDeserializer`. Метод `deserialize()` без интерфейса никто не вызовет
 * (`AbstractResource::validate()` считает это ошибкой).
 *
 * Зачем: составной атрибут (список колонок в `column`) — по описанию `getAttributes()` его значение по нескольким колонкам не разложить;
 * свой разбор значения перед записью. Разрешений интерфейс не даёт: можно ли ресурс создавать и менять, говорит
 * маска `AbstractResource::getMethods()` (`INSERT`, `UPDATE`), а какие атрибуты присылать нельзя (`mode` READ) — проверяет парсер до вызова.
 *
 * Метод вызывается на экземпляре ресурса из контейнера зависимостей: ему доступны зависимости конструктора. Один
 * объект служит всем операциям — состояние между вызовами хранить нельзя.
 */
interface DeserializeInterface
{
    /**
     * Строка ресурса из данных операции. Контракт вызова — в описании
     * `Executor\Write\ManualResourceDeserializer`.
     *
     * На методе целиком: все присланные атрибуты и связи по внешнему ключу — общая раскладка по `getAttributes()` для
     * этого ресурса не выполняется. В строку кладётся только присланное (`$attributes->has()`,
     * `$references->has()`): присутствие колонки, а не значение, решает, что её трогать (`null` — это NULL в колонку). Первичный ключ и колонки связи с родителем метод не
     * пишет: их добавляют писатели; `$link` и `$id` даны только для чтения.
     *
     * Вставка или изменение — по `$id`: у создаваемого ресурса (`InsertOperation`) id ещё нет, `$id === null`; у
     * изменяемого (`UpdateOperation`) он есть всегда. Отдельного признака операции нет.
     *
     * Контекст вызова передаётся отдельными аргументами (решение 2026-11-20: без объекта контекста, пока не станет
     * видно, насколько это удобно). То, что относится к запросу или приложению (пользователь, локаль, сервисы),
     * ресурс получает через конструктор из контейнера зависимостей.
     *
     * @param AttributeValues      $attributes присланные атрибуты: имя в API → значение; типизированные методы
     *                                         (`getString()`, `getInt()`…) сами бросают `InvalidAttributeException`
     * @param ReferenceValues      $references присланные связи по внешнему ключу: имя → цель, null — связь очищается
     * @param array<string, mixed> $link       колонки связи с родителем → значение (`['certificate_id' => 1]`);
     *                                         пусто — родителя нет
     * @param int|null             $id         id изменяемого ресурса; null — ресурс создаётся (id даст база)
     * @return array<string, mixed> колонка модели → значение; колонка не из модели ресурса — LogicException
     * @throws InvalidAttributeException если присланное значение атрибута разобрать нельзя: клиент получит 400
     *                                   с именем атрибута. Форму значения парсер не проверяет — это делает метод
     */
    public function deserialize(AttributeValues $attributes, ReferenceValues $references, array $link, ?int $id): array;
}
