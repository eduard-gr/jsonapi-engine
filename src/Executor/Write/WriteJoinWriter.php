<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\PushExecutorInterface;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use LogicException;

/**
 * Связь по владению при записи, которая только передаёт детей (связь «к одному»; связь «один ко многим» у новых
 * владельцев — у существующих её выполняет `AbstractEntityReplaceJoinWriter`): родитель (`parent`), затем его дети из
 * `getRelationship(name)->children` в `child` с `link = [relation[1] => keys[relation[0]]]`. Строит `WriterBuilder` по
 * `WriteJoinNode`. To-one приходит от парсера тем же списком (один ребёнок). Сам в базу не пишет.
 *
 * Поток: операция с поддеревом → `parent` → ключи → каждый ребёнок в `child` по порядку (парсер уже упорядочил:
 * удаления, оставленные и изменённые, вставки) → ключи родителя наверх. Связи у операции нет — дети не трогаются.
 * Замену связи «к одному» выполняет `EntityReplaceWriter` (или `EntityManualReplaceWriter`) внутри `parent`, то есть
 * до детей.
 *
 * Ключи владельца — то, что вернул его исполнитель: у ресурса, который пишет себя сам (`Manual…ResourceWriter`), —
 * то, что вернул метод ресурса. Нет в них колонки `relation[0]` — `LogicException` здесь, у первого же ребёнка.
 */
final readonly class WriteJoinWriter implements PushExecutorInterface
{
    /**
     * @param array{0: string, 1: string} $relation [колонка родителя, колонка ребёнка]
     */
    public function __construct(
        private string $name,
        private array $relation,
        private PushExecutorInterface $parent,
        private PushExecutorInterface $child,
    ) {}

    #[\Override]
    public function push(WriteOperation $operation, array $link = []): array
    {
        $keys = $this->parent->push($operation, $link);
        $relationship = $operation->getRelationship(name: $this->name);
        if ($relationship === null) {
            return $keys;
        }
        $parent_key = $keys[$this->relation[0]]
            ?? throw new LogicException("No key {$this->relation[0]} for {$this->name}");
        foreach ($relationship->children as $child) {
            $this->child->push($child, [$this->relation[1] => $parent_key]);
        }

        return $keys;
    }

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'name' => $this->name,
            'relation' => $this->relation,
            'parent' => $this->parent->explain(),
            'child' => $this->child->explain(),
        ];
    }
}
