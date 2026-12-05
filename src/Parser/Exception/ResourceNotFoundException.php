<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Exception;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;

/**
 * Ресурс, заданный параметрами маршрута, не найден: решение принято при разборе, без запроса в базу. Превращается
 * в документ ошибки JSON:API со статусом 404. Бросает `Route\RouteSegment::ofAddress()`, когда id из адреса не в
 * канонической записи (такого ресурса быть не может).
 *
 * Ресурс, которого не оказалось в базе при записи, — другое исключение: `Executor\Exception\WriteNotFoundException`.
 */
final class ResourceNotFoundException extends \RuntimeException implements JsonApiExceptionInterface
{
    /**
     * @param string $parameter параметр маршрута: `id`, `provider_id`
     */
    public function __construct(
        public readonly string $type,
        public readonly string $parameter,
        public readonly string $value,
    ) {
        parent::__construct("Resource {$type} with {$parameter} {$value} not found");
    }

    #[\Override]
    public function getStatus(): int
    {
        return 404;
    }

    #[\Override]
    public function getReason(): ErrorReason
    {
        return ErrorReason::NotFound;
    }

    #[\Override]
    public function getPointer(): ?string
    {
        return $this->parameter;
    }

    /**
     * @return array{status: string, title: string, detail: string}
     */
    #[\Override]
    public function toError(): array
    {
        return [
            'status' => '404',
            'title' => 'Resource not found',
            'detail' => $this->getMessage(),
        ];
    }
}
