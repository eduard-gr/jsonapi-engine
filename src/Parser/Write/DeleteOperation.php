<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Удалить ресурс: корень DELETE или ребёнок владельца, которого нет в списке связи (операцию создаёт исполнитель
 * `Executor\Write\EntityManualReplaceJoinWriter`, в документе её нет). Данных нет. Имя — только `id`:
 * удалить ресурс с `lid` нельзя по построению (как и оставить — `KeepOperation`).
 */
final readonly class DeleteOperation extends WriteOperation
{
    /**
     * @param class-string<AbstractResource> $resource
     */
    public function __construct(
        string $resource,
        public PersistentIdentity $identity,
    ) {
        parent::__construct(
            resource: $resource,
        );
    }
}
