<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Select;

use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Generator;
use Ggs\JsonApiEngine\Executor\PullExecutorInterface;

/**
 * Проверка родителя вложенного маршрута перед чтением детей (`GET /assets/{id}/tags`). Строит `ReaderBuilder` по
 * `Plan\Select\EntityRouteParentCheckNode`.
 *
 * Поток: вход — $source, поток детей (любые элементы) → выход — те же элементы без изменений. До первого элемента
 * выполняется $parent — запрос строки родителя по id: строки нет — `SelectNotFoundException` (404), запрос детей при
 * этом не выполняется.
 *
 * Детей узел не отбирает: их ограничивает сам запрос детей (цепочка предков плана). Между проверкой и чтением
 * детей родителя могут удалить — тогда дети просто не найдутся; блокировки при чтении нет.
 *
 * Одноразовый, как всё дерево читателей.
 */
final readonly class EntityRouteParentCheckReader implements PullExecutorInterface
{
    /**
     * @param PullExecutorInterface $parent Запрос строки родителя: хотя бы одна строка — родитель есть
     * @param PullExecutorInterface $source Поток детей
     * @param string                $type   Тип родителя — для ошибки
     * @param int                   $id     id родителя из маршрута — для ошибки
     */
    public function __construct(
        private PullExecutorInterface $parent,
        private PullExecutorInterface $source,
        private string $type,
        private int $id,
    ) {}

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => static::class,
            'type' => $this->type,
            'id' => $this->id,
            'parent' => $this->parent->explain(),
            'source' => $this->source->explain(),
        ];
    }

    /**
     * @throws SelectNotFoundException если родителя нет
     */
    #[\Override]
    public function getIterator(): Generator
    {
        $is_found = false;
        foreach ($this->parent as $row) {
            $is_found = true;
        }
        if (!$is_found) {
            throw new SelectNotFoundException(
                type: $this->type,
                id: $this->id,
            );
        }

        foreach ($this->source as $element) {
            yield $element;
        }
    }
}
