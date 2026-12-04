<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Select;

use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Generator;
use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Executor\PullExecutorInterface;
use LogicException;

/**
 * Один ресурс по адресу (`GET /assets/{id}`): поток корня должен дать ровно один ресурс. Строит `ReaderBuilder` по
 * `Plan\Select\SingleResourceNode`.
 *
 * Поток: вход — $source, поток корневых ресурсов (?ResourceRecord) → выход — один ResourceRecord. Ресурса нет —
 * `SelectNotFoundException` (404). Больше одного — `LogicException`: условие по первичному ключу поставил план,
 * две строки с одним ключом значат, что описание ресурса расходится с таблицей.
 *
 * Блокирующий: вход читается до конца до того, как ресурс уйдёт наверх, — справочники (`PreloadReader`) и связи
 * дочитываются в конце потока, а документ должен узнать о 404 раньше, чем начнёт собираться.
 *
 * Одноразовый, как всё дерево читателей.
 */
final readonly class SingleResourceReader implements PullExecutorInterface
{
    /**
     * @param PullExecutorInterface $source Поток корневых ресурсов
     * @param string                $type   Тип ресурса — для ошибки
     * @param int                   $id     id из маршрута — для ошибки
     */
    public function __construct(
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
            'source' => $this->source->explain(),
        ];
    }

    /**
     * @return Generator<int, ResourceRecord>
     * @throws SelectNotFoundException если ресурса нет
     * @throws LogicException          если ресурсов больше одного
     */
    #[\Override]
    public function getIterator(): Generator
    {
        $found = null;
        foreach ($this->source as $record) {
            if (!$record instanceof ResourceRecord) {
                continue;
            }
            if ($found !== null) {
                throw new LogicException("{$this->type} {$this->id}: more than one resource with this id");
            }
            $found = $record;
        }
        if ($found === null) {
            throw new SelectNotFoundException(
                type: $this->type,
                id: $this->id,
            );
        }

        yield $found;
    }
}
