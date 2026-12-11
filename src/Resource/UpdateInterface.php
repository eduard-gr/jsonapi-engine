<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\Exception\InvalidOperationException;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;

/**
 * Изменение: ресурс сам изменяет свою модель — методом `update()`. Реализуют наследники `AbstractResource`; пара к
 * `InsertInterface` (вставка) и `DeleteInterface` (удаление).
 *
 * Интерфейс — и разрешение, и способ: ресурс, который его реализует, можно изменять
 * (`AbstractResource::isMethodAllowed(AbstractResource::UPDATE)`; парсер отвечает 403 ресурсу без интерфейса, до
 * вызова), и изменяет его только этот метод — движок строку не строит и `UPDATE` не выполняет. Он передаёт операцию
 * в `update()`, а метод вызывает код приложения (UseCase), который делает всё сам. `Plan\Write\WritePlanner` ставит
 * в ветвь `update` места единственный её лист `Plan\Update\ManualUpdateResourceNode`,
 * `Executor\Write\WriterBuilder` строит по нему `Executor\Update\ManualUpdateResourceWriter`. Вид источника ресурса
 * не важен: ресурс над чужим источником (`Model\ForeignDataSource`) пишется так же. Отдельной маски разрешённых
 * методов у ресурса нет. Метод `update()` без интерфейса никто не вызовет (`AbstractResource::validate()` считает
 * это ошибкой).
 *
 * Что берёт на себя метод (движок этого не делает и не проверяет):
 *  - все таблицы модели и условие сущности (`getCondition()`);
 *  - значения: атрибуты читаются из операции методами `AttributeValues` (`getString()`, `getInt()`…) — они проверяют
 *    тип и бросают `Exception\InvalidAttributeException` (400); форму значения парсер не проверяет;
 *  - принадлежность родителю: строку надо искать по id операции И колонкам `$link`; чужая строка — «не найдено»;
 *  - «не изменилось» против «нет строки»: если строка есть, ключи возвращаются и тогда, когда менять было нечего;
 *  - ключи в ответе: первичный ключ и колонки, по которым привязываются дети ресурса.
 * Нарушение ограничения базы (`PDOException` из метода) движок переводит в
 * `Executor\Exception\WriteConstraintException` (`Executor\Write\WriteOperationWriter`).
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
