<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Select;

use Ggs\JsonApiEngine\Executor\Exception\SelectNotFoundException;
use Generator;
use Ggs\JsonApiEngine\Executor\PullExecutorInterface;

/**
 * Ошибка 404, если поток пуст: один ресурс по адресу (`GET /assets/{id}`) обязан найтись. Строит `ReaderBuilder` по
 * `Plan\Select\ThrowIfNotFoundNode`.
 *
 * Поток: вход — $source, поток корневых ресурсов → выход — те же ресурсы, без изменений. В потоке нет ни одного
 * элемента — `SelectNotFoundException` (404).
 *
 * Своего запроса у узла нет: он только смотрит, пришло ли что-нибудь. Условие по id (и условия маршрута) стоят в
 * запросах под ним, поэтому пустой поток и значит «по этому адресу ничего нет»; почему — узел не знает.
 *
 * Потоковый: пустоту он узнаёт по первому элементу — до того, как что-либо отдано наверх, так что документ узнаёт
 * о 404 раньше, чем начнёт собираться, — и дальше отдаёт вход как есть. Сколько элементов прошло, не проверяет:
 * что строка одна, обеспечивает условие по первичному ключу в запросе; документ одного ресурса берёт первый.
 *
 * Генератор входа берётся один раз: читатели одноразовые, второй `getIterator()` того же входа начал бы чтение
 * заново (или не дал бы ничего).
 *
 * Одноразовый, как всё дерево читателей.
 */
final readonly class ThrowIfNotFoundReader implements PullExecutorInterface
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
     * @throws SelectNotFoundException если поток пуст
     */
    #[\Override]
    public function getIterator(): Generator
    {
        // Один генератор на всё чтение: valid() доводит вход до первого элемента, yield from продолжает с него же
        $source = $this->source->getIterator();
        if (!$source->valid()) {
            throw new SelectNotFoundException(
                type: $this->type,
                id: $this->id,
            );
        }

        yield from $source;
    }
}
