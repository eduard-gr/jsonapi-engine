<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\Exception\InvalidOperationException;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;

/**
 * Вставка: ресурс сам создаёт свою модель — методом `insert()`. Реализуют наследники `AbstractResource`; пара —
 * `UpdateInterface` (изменение) и `DeleteInterface` (удаление).
 *
 * Интерфейс — и разрешение, и способ: ресурс, который его реализует, можно создавать
 * (`AbstractResource::isMethodAllowed(AbstractResource::INSERT)`; парсер отвечает 403 ресурсу без интерфейса, до
 * вызова), и создаёт его только этот метод — движок строку не строит и `INSERT` не выполняет. Он передаёт операцию в
 * `insert()`, а метод вызывает код приложения (UseCase), который делает всё сам, включая запись в базу. Обратно
 * движку нужны только ключи созданной строки. Отдельной маски разрешённых методов у ресурса нет. Метод `insert()`
 * без интерфейса никто не вызовет (`AbstractResource::validate()` считает это ошибкой).
 *
 * Метод вызывает `Executor\Insert\ManualInsertResourceWriter` — единственный лист ветви `add`:
 * `Plan\Write\WritePlanner` ставит в план `Plan\Insert\ManualInsertResourceNode`, `Executor\Write\WriterBuilder`
 * строит по нему исполнителя. Вид источника ресурса при этом не важен: ресурс над чужим источником
 * (`Model\ForeignDataSource`) пишется так же. Интерфейс разрешает только вставку: изменять и удалять ресурс можно,
 * если он реализует `UpdateInterface` и `DeleteInterface`; поиск оставленного ребёнка (`KeepOperation`) — всегда
 * запрос движка.
 *
 * Что берёт на себя метод (движок этого не делает и не проверяет):
 *  - все таблицы модели и условие сущности (`getCondition()`);
 *  - значения: атрибуты читаются из операции методами `AttributeValues` (`getString()`, `getInt()`…) — они проверяют
 *    тип и бросают `Exception\InvalidAttributeException` (400); форму значения парсер не проверяет;
 *  - привязку к родителю: значение из `$link` надо записать самому;
 *  - ключи в ответе: первичный ключ и колонки, по которым привязываются дети ресурса.
 * Нарушение ограничения базы (`PDOException` из метода: внешний ключ, уникальность, `NOT NULL`, `CHECK`) движок
 * переводит в `Executor\Exception\WriteConstraintException` (`Executor\Write\WriteOperationWriter`).
 *
 * Правило над несколькими ресурсами документа живёт здесь же: метод получает операцию со всем поддеревом — дети
 * лежат в её связях (`WriteOperation::hasChildren()`, `getRelationship()`) — и выполняется раньше записи детей.
 * Нарушено правило («у объекта ровно один вид») — метод бросает `Exception\InvalidOperationException`: клиент получает
 * 400, ни один ребёнок не записан. Так правило проходит любой адрес, который пишет этот ресурс. Полиморфный ресурс —
 * тот, чей вид определяется тем, какая из его частей пришла (объект — машина либо станция; аккаунт — с логином либо
 * временный), — проверяет состав при создании именно здесь.
 *
 * Метод вызывается на каждую вставку ресурса — корневую, вложенную в документ родителя и на вложенном маршруте — на
 * экземпляре ресурса из контейнера зависимостей: ему доступны зависимости конструктора. Один объект служит всем
 * операциям — состояние между вызовами хранить нельзя.
 */
interface InsertInterface
{
    /**
     * @param InsertOperation      $operation операция в терминах ресурса: `attributes` (`AttributeValues`),
     *                                        `references` (`ReferenceValues`)
     *                                        — и существующего ресурса, и цели, созданной этим же
     *                                        запросом раньше ресурса (новая цель ссылки `OneToOne`):
     *                                        метод их не различает
     * @param array<string, mixed> $link      колонки связи с родителем (`certificate_id => 1`), у корня — пусто;
     *                                        записать их — дело метода
     * @return array<string, mixed> ключи созданной строки, колонка модели → значение: первичный ключ и колонки, по
     *                              которым привязываются дети ресурса
     * @throws InvalidAttributeException значение атрибута не принято — 400 с именем атрибута
     * @throws InvalidOperationException операция нарушает правило ресурса — 400
     */
    public function insert(InsertOperation $operation, array $link): array;
}
