<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Exception;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;

/**
 * Запрос клиента не прошёл валидацию по ресурсу endpoint'а. Превращается в документ ошибки JSON:API со статусом 400.
 */
final class InvalidQueryException extends \RuntimeException implements JsonApiExceptionInterface
{
    /**
     * @param string $parameter параметр запроса, в котором ошибка: `include`, `fields[domains]`, `filter[status]`
     */
    public function __construct(string $detail, public readonly string $parameter)
    {
        parent::__construct($detail);
    }

    #[\Override]
    public function getStatus(): int
    {
        return 400;
    }

    #[\Override]
    public function getReason(): ErrorReason
    {
        return ErrorReason::InvalidQuery;
    }

    #[\Override]
    public function getPointer(): ?string
    {
        return $this->parameter;
    }

    /**
     * @return array{status: string, title: string, detail: string, source: array{parameter: string}}
     */
    #[\Override]
    public function toError(): array
    {
        return [
            'status' => '400',
            'title' => 'Invalid query parameter',
            'detail' => $this->getMessage(),
            'source' => ['parameter' => $this->parameter],
        ];
    }
}
