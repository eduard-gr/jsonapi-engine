<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Exception;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;
use Ggs\JsonApiEngine\Resource\Exception\InvalidOperationException;

/**
 * Запись: операцию над ресурсом отклонил сам ресурс — его `insert()`, `update()` или `delete()` бросил
 * `Resource\Exception\InvalidOperationException` (правило ресурса, обычно над несколькими ресурсами документа).
 * Бросает `Executor\Write\WriteOperationWriter`: ресурс знает только причину, место — какой это ресурс документа.
 *
 * Ошибка клиента 400 с `meta: {type, id | lid}`. Указателя нет: отказ относится к операции целиком, а не к одному
 * члену документа. Возникает при выполнении, как 404: уже сделанную часть запроса отменяет откат транзакции
 * вызывающего.
 */
final class WriteInvalidOperationException extends \RuntimeException implements JsonApiExceptionInterface
{
    /**
     * @param string                $type     тип ресурса JSON:API
     * @param array<string, string> $identity имя ресурса в документе: `id` существующего или `lid` нового; пусто у
     *                                        корня POST без `lid`
     * @param string                $detail   причина для клиента — текст исключения ресурса
     */
    public function __construct(
        public readonly string $type,
        public readonly array $identity,
        string $detail,
        InvalidOperationException $previous,
    ) {
        parent::__construct($detail, 0, $previous);
    }

    #[\Override]
    public function getStatus(): int
    {
        return 400;
    }

    #[\Override]
    public function getReason(): ErrorReason
    {
        return ErrorReason::InvalidDocument;
    }

    #[\Override]
    public function getPointer(): ?string
    {
        return null;
    }

    #[\Override]
    public function toError(): array
    {
        return [
            'status' => '400',
            'title' => 'Invalid operation',
            'detail' => $this->getMessage(),
            'meta' => ['type' => $this->type, ...$this->identity],
        ];
    }
}
