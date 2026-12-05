<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Select;

use Generator;
use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Ggs\JsonApiEngine\Executor\PullExecutorInterface;

/**
 * Ошибка 404, если коллекция под цепочкой предков пуста и самой цепочки нет (`GET /certificates/999/domains`).
 * Строит `ReaderBuilder` по `Plan\Select\EntityThrowIfRouteNotFoundNode`.
 *
 * Поток: ресурсы `source` → те же ресурсы, без изменений.
 *
 * Потоковый: пустоту входа узнаёт по первому элементу — до того, как что-либо отдано наверх:
 *  - элемент есть — цепочка существует (строки прошли её условия): вход отдаётся как есть, `chain` не выполняется;
 *  - входа нет — выполняется `chain`: есть строка — пустой результат законен (у родителя нет детей); нет —
 *    `SelectNotFoundException` (404).
 * Пара для одного ресурса — `ThrowIfNotFoundReader`: там пустой вход — сразу 404, своего запроса нет.
 *
 * Генераторы входа и цепочки берутся по одному разу: читатели одноразовые.
 *
 * Между чтением детей и проверкой цепочки предка могут удалить — тогда пустой список станет 404; блокировки при
 * чтении нет. Только сущности: `chain` — SQL-запрос. Одноразовый, как всё дерево читателей.
 */
final readonly class EntityThrowIfRouteNotFoundReader implements PullExecutorInterface
{
    /**
     * @param PullExecutorInterface $chain  запрос цепочки: хотя бы одна строка — цепочка существует
     * @param PullExecutorInterface $source поток ресурсов коллекции
     * @param string                $type   тип ближайшего предка — для ошибки
     * @param int                   $id     его id из адреса — для ошибки
     */
    public function __construct(
        private PullExecutorInterface $chain,
        private PullExecutorInterface $source,
        private string $type,
        private int $id,
    ) {}

    #[\Override]
    public function explain(): array
    {
        return [
            'node' => self::class,
            'type' => $this->type,
            'id' => $this->id,
            'chain' => $this->chain->explain(),
            'source' => $this->source->explain(),
        ];
    }

    /**
     * @throws SelectNotFoundException если ресурсов нет и цепочки тоже нет
     */
    #[\Override]
    public function getIterator(): Generator
    {
        // Один генератор на всё чтение: valid() доводит вход до первого элемента, yield from продолжает с него же
        $source = $this->source->getIterator();
        if ($source->valid()) {
            yield from $source;

            return;
        }

        if (!$this->chain->getIterator()->valid()) {
            throw new SelectNotFoundException(
                type: $this->type,
                id: $this->id,
            );
        }
    }
}
