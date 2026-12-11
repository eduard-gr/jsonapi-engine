<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;

/**
 * Связь по владению «один ко многим», детей которой можно удалять (их ресурс реализует `Resource\DeleteInterface`).
 * Наследник `AbstractEntityReplaceJoinWriter`: поток, проверка списка и обход детей — как у предка; свой шаг — на
 * каждого ребёнка владельца, которого клиент не назвал, узел создаёт `DeleteOperation` и отправляет её в место
 * ребёнка. Строит `WriterBuilder` по `EntityManualReplaceJoinNode`.
 *
 * Шаг замены: дети владельца читаются (`getOwnedChildIds()`), названные сверяются (`throwIfNotOwned()`), затем
 * неназванные по возрастанию первичного ключа уходят в `child` операциями удаления — с той же привязкой к владельцу,
 * что и дети из документа. Пустой список — неназванные все.
 *
 * Сам узел ресурс не вызывает и SQL удаления не строит: в месте ребёнка операцию ведёт ветвь `remove`
 * (`ManualDeleteResourceWriter`) — тот же вызов `delete()`, что при `DELETE /…/{id}`. Поэтому место ребёнка этому
 * узлу нужно всегда, даже когда в документе нет ни одного ребёнка: план ставит его с ветвью `remove`.
 *
 * Пустые ключи от `delete()` — ошибка, как при любом удалении: развилка места ребёнка (`WriteOperationWriter`)
 * отвечает `WriteNotFoundException` (404). Узел сам прочитал этого ребёнка и заблокировал его строку (если
 * сущность детей не отказалась от блокировки, `RowLock::None`: тогда строку мог удалить другой запрос), так что метод,
 * написанный по контракту `Resource\DeleteInterface`, вернёт её первичный ключ. «Мягкое» удаление — дело правил
 * базы, библиотека о нём не знает.
 *
 * Запросов узла — один `SELECT`; удаление — по вызову метода ресурса на ребёнка. Мимо метода ребёнок удаляется только
 * каскадом базы — как потомок удаляемого ресурса.
 */
final readonly class EntityManualReplaceJoinWriter extends AbstractEntityReplaceJoinWriter
{
    #[\Override]
    protected function replace(int $parent_key, array $listed, array $link): void
    {
        $owned = $this->getOwnedChildIds(parent_key: $parent_key);
        $this->throwIfNotOwned(listed: $listed, owned: $owned);
        foreach (array_diff($owned, $listed) as $id) {
            $this->getChildPlace()->push(
                new DeleteOperation(
                    resource: $this->resource,
                    identity: new PersistentIdentity(
                        id: $id,
                    ),
                ),
                $link,
            );
        }
    }
}
