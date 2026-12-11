<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Update;

use Ggs\JsonApiEngine\Plan\Insert\InsertReferenceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\AbstractEntityReplaceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\EntityManualReplaceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;

/**
 * Изменение ресурса места и цели его связи-ссылки в плане записи: сначала `owner` (ресурс места со всем, что уже
 * собрано под ним), затем `target` (место цели ссылки). Привязки между ними нет: стороны не передают друг другу
 * ключей — что цель принадлежит ресурсу места, проверил узел над ними (`EntityThrowIfNotRelatedNode`, только под ним
 * этот узел и стоит).
 *
 * Отличие от `Plan\Write\WriteJoinNode`: там ребёнок получает ключ родителя привязкой и ищет себя по ней; здесь ключ
 * связи лежит у ресурса места, и требовать его от ресурса значило бы заставить его `update()` знать о связи.
 * Порядок сторон на данные не влияет (разные строки); он один и тот же во всех запросах, чтобы блокировки строк
 * брались одинаково. Исполнитель — `Executor\Update\UpdateReferenceJoinWriter`. Только форма, значений нет.
 */
final readonly class UpdateReferenceJoinNode
{
    /**
     * @param string $name имя связи у ресурса места (`employee`)
     */
    public function __construct(
        public string $name,
        public WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $owner,
        public WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $target,
    ) {}
}
