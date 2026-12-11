<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Insert;

use Ggs\JsonApiEngine\Plan\Update\EntityThrowIfNotRelatedNode;
use Ggs\JsonApiEngine\Plan\Write\AbstractEntityReplaceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\EntityManualReplaceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;

/**
 * Создание ресурса места вместе с НОВОЙ целью его связи-ссылки в плане записи: сначала `target` (место цели со всем,
 * что под ним, — её дети по владению), затем `owner` (ресурс места со всем, что уже собрано под ним). Ключ связи
 * лежит на стороне ресурса места, поэтому цель должна существовать раньше него:
 *
 *     POST /accounts: аккаунт с новым сотрудником и его водителем
 *
 *     InsertReferenceJoinNode employee [employee_id ← id]
 *       1. target: WriteJoinNode driver    сотрудник → водитель
 *       2. owner:  WriteOperationNode account
 *
 * Отличие от `Plan\Write\WriteJoinNode`: там владелец пишется первым и даёт ключ ребёнку привязкой; здесь первой
 * пишется цель и даёт ключ ресурсу места — не привязкой, а обычной ссылкой в его операции (`references`), так что
 * ресурсу места всё равно, создана цель этим же запросом или клиент прислал идентификатор существующей. Зеркало
 * `Plan\Update\UpdateReferenceJoinNode` (изменение цели ссылки через её владельца), только между сторонами есть ключ.
 *
 * Ставит `Plan\Write\WritePlanner`, когда среди операций места у связи по внешнему ключу есть вставка цели: парсер
 * кладёт её туда только у нового ресурса и только для связи `OneToOne` (`{type, lid}` + ресурс в `included`).
 * Исполнитель — `Executor\Insert\InsertReferenceJoinWriter`. Только форма, значений нет.
 *
 * Неизменяемый, без состояния.
 */
final readonly class InsertReferenceJoinNode
{
    /**
     * @param string                      $name     имя связи у ресурса места (`employee`)
     * @param array{0: string, 1: string} $relation [колонка ссылки у ресурса места, первичный ключ цели]
     */
    public function __construct(
        public string $name,
        public array $relation,
        public WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $owner,
        public WriteJoinNode|EntityManualReplaceNode|WriteOperationNode|EntityThrowIfNotRelatedNode|AbstractEntityReplaceJoinNode|InsertReferenceJoinNode $target,
    ) {}
}
