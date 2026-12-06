<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;

/**
 * Ручная вставка: ресурс сам создаёт свою модель — метод `insert()` вместо записи движка. Реализуют наследники
 * `AbstractResource`; пара — `UpdateInterface` (изменение) и `DeleteInterface` (удаление).
 *
 * Интерфейс и есть признак (как `SerializeInterface` у чтения): для такого ресурса движок строку не строит и INSERT
 * не выполняет — он передаёт операцию в `insert()`, а метод вызывает код приложения (UseCase), который делает всё
 * сам, включая запись в базу. Обратно движку нужны только ключи созданной строки. Метод `insert()` без интерфейса
 * никто не вызовет (`AbstractResource::validate()` считает это ошибкой).
 *
 * Метод вызывает `Executor\Insert\ManualInsertResourceWriter` — лист в ветви `add` вместо `InsertResourceWriter` с его
 * таблицами. Выбор делает план: `Plan\Write\WritePlanner` смотрит на класс ресурса и ставит для такого ресурса
 * `Plan\Insert\ManualInsertResourceNode`, `Executor\Write\WriterBuilder` строит по нему исполнителя. Вид источника
 * ресурса при этом не важен: у ресурса над чужим источником `InsertForeignDataInterface` от источника не требуется.
 * Интерфейс заменяет только вставку: изменение и удаление такого ресурса выполняет движок, пока ресурс не
 * реализует `UpdateInterface` и `DeleteInterface`; поиск (`KeepOperation`) — всегда движок.
 *
 * Разрешений интерфейс не даёт: можно ли ресурс создавать, говорит бит `INSERT` в `AbstractResource::getMethods()` — парсер
 * проверяет его до вызова. Интерфейс без этого бита — ошибка `AbstractResource::validate()`: метод есть, а вызвать его нельзя.
 *
 * Что берёт на себя ресурс, когда пишет сам (движок этого не делает и не проверяет):
 *  - все таблицы модели и условие сущности (`getCondition()`);
 *  - привязку к родителю: значение из `$link` надо записать самому;
 *  - ключи в ответе: первичный ключ и колонки, по которым привязываются дети ресурса.
 * Чужой источник (`Model\ForeignDataSource`) тоже пишет сам, но на уровне модели и получает строку в колонках; здесь —
 * уровень ресурса и операция JSON:API.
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
     * @param array<string, mixed> $link      колонки связи с родителем (`certificate_id => 1`), у корня — пусто;
     *                                        записать их — дело метода
     * @return array<string, mixed> ключи созданной строки, колонка модели → значение: первичный ключ и колонки, по
     *                              которым привязываются дети ресурса
     * @throws InvalidAttributeException значение атрибута не принято — 400 с именем атрибута
     */
    public function insert(InsertOperation $operation, array $link): array;
}
