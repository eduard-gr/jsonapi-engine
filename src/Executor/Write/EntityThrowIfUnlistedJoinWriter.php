<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\Exception\WriteForbiddenException;

/**
 * Связь по владению «один ко многим» над детьми, которых удалять нельзя (ресурс детей не реализует
 * `Resource\DeleteInterface`). Наследник
 * `AbstractEntityReplaceJoinWriter`: поток, проверка списка и обход детей — как у предка; свой шаг — удаления нет
 * вообще, а ребёнок владельца, которого клиент не назвал, — отказ. Строит `WriterBuilder` по
 * `EntityThrowIfUnlistedJoinNode`.
 *
 * Шаг замены: дети владельца читаются (`getOwnedChildIds()`), названные сверяются (`throwIfNotOwned()`, 404), затем
 * тем же сравнением, без запроса: у владельца есть неназванный ребёнок — `WriteForbiddenException` (403). Замена
 * удалила бы его, а удалять детей этого ресурса нельзя. Порядок отказов: сначала 404 за чужого названного, потом 403.
 *
 * Список обязан назвать всех детей владельца — тогда он проходит, и изменяемые дети получают свои изменения. Пустой
 * список проходит, только если детей у владельца нет. Новый ребёнок (`InsertOperation`) списку не мешает: добавлять
 * детей узел не запрещает, это решает парсер — по `Resource\InsertInterface` ресурса.
 *
 * Отказ зависит от данных базы, поэтому приходит при выполнении, а не из парсера: по документу не видно, полон ли
 * список. К этому моменту выполнено изменение владельца — откатить его должна транзакция вызывающего.
 */
final readonly class EntityThrowIfUnlistedJoinWriter extends AbstractEntityReplaceJoinWriter
{
    #[\Override]
    protected function replace(int $parent_key, array $listed, array $link): void
    {
        $owned = $this->getOwnedChildIds(parent_key: $parent_key);
        $this->throwIfNotOwned(listed: $listed, owned: $owned);
        if (array_diff($owned, $listed) !== []) {
            $type = $this->resource::getType();
            throw new WriteForbiddenException(
                type: $type,
                detail: "the list replaces {$this->name} and leaves out {$type} that can not be deleted",
            );
        }
    }
}
