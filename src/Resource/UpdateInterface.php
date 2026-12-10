<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\Exception\InvalidOperationException;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;

/**
 * Ручное изменение: ресурс сам изменяет свою модель — метод `update()` вместо записи движка. Реализуют наследники
 * `AbstractResource`; пара к `InsertInterface` (вставка) и `DeleteInterface` (удаление).
 *
 * Интерфейс и есть признак: для такого ресурса движок строку не строит и UPDATE не выполняет — он передаёт операцию
 * в `update()`, а метод вызывает код приложения (UseCase), который делает всё сам. Выбор делает план:
 * `Plan\Write\WritePlanner` смотрит на класс ресурса и ставит в ветвь `update` места
 * `Plan\Update\ManualUpdateResourceNode` вместо `UpdateResourceNode` с его таблицами,
 * `Executor\Write\WriterBuilder` строит по нему `Executor\Update\ManualUpdateResourceWriter`. Вид источника ресурса
 * не важен: у ресурса над чужим источником `UpdateForeignDataInterface` для изменения не требуется. Метод
 * `update()` без интерфейса никто не вызовет (`AbstractResource::validate()` считает это ошибкой).
 *
 * Разрешений интерфейс не даёт: можно ли ресурс изменять, говорит бит `UPDATE` в `AbstractResource::getMethods()` — парсер
 * проверяет его до вызова. Интерфейс без этого бита — ошибка `AbstractResource::validate()`.
 *
 * Что берёт на себя ресурс, когда изменяет себя сам (движок этого не делает и не проверяет):
 *  - все таблицы модели и условие сущности (`getCondition()`);
 *  - принадлежность родителю: строку надо искать по id операции И колонкам `$link`; чужая строка — «не найдено»;
 *  - «не изменилось» против «нет строки»: если строка есть, ключи возвращаются и тогда, когда менять было нечего;
 *  - ключи в ответе: первичный ключ и колонки, по которым привязываются дети ресурса.
 * `DeserializeInterface` того же ресурса при изменении не вызывается: метод получает операцию как есть.
 *
 * Метод вызывается только для `UpdateOperation` — корень PATCH и ребёнок `{id}` с ресурсом в `included`, — в том
 * числе когда в документе нет ни атрибутов, ни связей по внешнему ключу (меняются только связи по владению): тогда
 * ресурс надо просто найти и вернуть ключи, дети привяжутся по ним. Ребёнка, который только назван (`{id}` без
 * `included`, `KeepOperation`), ищет движок — ветвь `keep`, метод не вызывается.
 *
 * Метод вызывается на экземпляре ресурса из контейнера зависимостей: ему доступны зависимости конструктора. Один
 * объект служит всем операциям — состояние между вызовами хранить нельзя.
 */
interface UpdateInterface
{
    /**
     * @param UpdateOperation      $operation операция в терминах ресурса: `identity->id`, `attributes`
     *                                        (`AttributeValues`), `references` (`ReferenceValues`)
     *                                        (только присланное; `null` — записать NULL или снять связь)
     * @param array<string, mixed> $link      колонки связи с родителем (`certificate_id => 1`), у корня — пусто;
     *                                        это условие принадлежности, проверить его — дело метода
     * @return array<string, mixed> ключи строки, колонка модели → значение: первичный ключ и колонки, по которым
     *                              привязываются дети ресурса; пусто — ресурса нет или он принадлежит другому
     *                              родителю (наверху это 404)
     * @throws InvalidAttributeException значение атрибута не принято — 400 с именем атрибута
     * @throws InvalidOperationException операция нарушает правило ресурса — 400. Метод видит документ (операцию с её
     *                                   поддеревом), а не базу: что уже записано у ресурса, он узнаёт своим запросом
     */
    public function update(UpdateOperation $operation, array $link): array;
}
