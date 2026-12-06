<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Write;

use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;
use Ggs\JsonApiEngine\AbstractResource;

/**
 * Узел плана записи: полная замена связи по владению `name` — удаление детей владельца, не названных в документе.
 * Исполнитель — `Executor\Write\EntityReplaceWriter`. Один вход — владелец (`input`); стоит под `WriteJoinNode` той
 * же связи как его `parent`, а при замене пустым списком (`[]`, `null` у to-one) — без узла связи над собой.
 *
 * Узел есть, если связь заменяет хотя бы один владелец этого места; какой именно — говорит
 * `RelationshipOperation::$replace` в дереве операций (как класс операции для ветвей `WriteOperationNode`). У POST
 * его не бывает.
 *
 * Если ресурс ребёнка удаляет себя сам (`Resource\DeleteInterface`), планировщик ставит наследника
 * `EntityManualReplaceNode`: место и смысл те же, удаление — методом ресурса.
 *
 * Неизменяемый, без состояния.
 */
readonly class EntityReplaceNode
{
    /**
     * @param array{0: string, 1: string} $relation       [колонка владельца, колонка ребёнка]
     * @param class-string<AbstractResource>      $child_resource
     */
    public function __construct(
        public string $name,
        public array $relation,
        public string $child_resource,
        public WriteJoinNode|EntityReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode $input,
    ) {}
}
