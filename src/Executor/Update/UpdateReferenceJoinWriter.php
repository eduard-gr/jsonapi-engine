<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Update;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;

/**
 * Изменение ресурса места и цели его связи-ссылки: операция ресурса места → `owner`, операция цели из связи `name` →
 * `target`. Строит `WriterBuilder` по `Plan\Update\UpdateReferenceJoinNode`. Сам в базу не пишет.
 *
 * Поток: операция ресурса места с операцией цели в связи `name` → `owner` (с привязкой `$link` места) → `target`
 * (без привязки: `$link` пуст) → ключи ресурса места наверх. Связи у операции нет — пишется только ресурс места.
 *
 * В отличие от `Executor\Write\WriteJoinWriter` ключей от `owner` не требует и цели их не передаёт: что цель
 * принадлежит ресурсу места, до вызова проверил `EntityThrowIfNotRelatedWriter`. Ненайденная сторона — 404 её
 * развилки (`WriteOperationWriter`); изменение другой стороны к этому моменту могло быть сделано, его отменяет
 * откат транзакции вызывающего.
 */
final readonly class UpdateReferenceJoinWriter implements PushExecutorInterface
{
    /**
     * @param string $name имя связи у ресурса места
     */
    public function __construct(
        private string $name,
        private PushExecutorInterface $owner,
        private PushExecutorInterface $target,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $keys = $this->owner->push($operation, $link);
        foreach ($operation->getRelationship(name: $this->name)?->children ?? [] as $child) {
            $this->target->push($child, []);
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'name' => $this->name,
            'owner' => $this->owner->explain(),
            'target' => $this->target->explain(),
        ];
    }
}
