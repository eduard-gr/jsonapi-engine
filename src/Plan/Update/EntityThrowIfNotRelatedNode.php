<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Plan\Update;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Проверка связи-ссылки в плане записи: ресурс места `resource` (аккаунт) с id из операции обязан ссылаться колонкой
 * `relation[0]` на цель `target` (сотрудника) с id из той же операции — из её связи `name`. Стоит НАД изменениями
 * (`UpdateReferenceJoinNode`): пока проверка не прошла, ни ресурс места, ни цель не изменены.
 *
 * Появляется там, где документ изменяет цель связи по внешнему ключу класса `OneToOne` через её владельца
 * (`PATCH /accounts/{id}` с сотрудником в `included`; связь `account.employee` =
 * `[account_credential.employee_id, employee.id]`): ключ такой связи лежит у ресурса места, а не у цели, поэтому
 * привязкой «ключ родителя → ребёнок» (`WriteJoinNode`) принадлежность цели не проверить. Ставит
 * `Plan\Write\WritePlanner::getPlace()`, исполнитель — `Executor\Update\EntityThrowIfNotRelatedWriter`.
 *
 * `Entity…`: проверку выполняет SQL по модели ресурса места, поэтому он должен быть над сущностями; у ресурса над
 * чужим источником план не строится (`LogicException`). Только форма, значений нет: id — в операциях.
 */
final readonly class EntityThrowIfNotRelatedNode
{
    /**
     * @param class-string<AbstractResource> $resource ресурс места — тот, у кого колонка ссылки
     * @param class-string<AbstractResource> $target   цель ссылки
     * @param string                         $name     имя связи у ресурса места (`employee`)
     * @param array{0: string, 1: string}    $relation [колонка ссылки у ресурса места, первичный ключ цели]
     */
    public function __construct(
        public string $resource,
        public string $target,
        public string $name,
        public array $relation,
        public UpdateReferenceJoinNode $input,
    ) {}
}
