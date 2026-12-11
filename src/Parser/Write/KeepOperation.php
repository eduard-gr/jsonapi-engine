<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Оставить ребёнка как есть: идентификатор `{type, id}` без ресурса в `included`. Данных нет — только проверка, что
 * ребёнок существует и принадлежит этому родителю. Исполняет ветвь `keep` места (`Plan\Write\KeepEntityNode`):
 * запрос библиотеки, метод ресурса не вызывается; оставленных детей списка «один ко многим» проверяет сам узел
 * связи.
 */
final readonly class KeepOperation extends WriteOperation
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
