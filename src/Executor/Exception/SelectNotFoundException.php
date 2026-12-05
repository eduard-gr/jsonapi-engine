<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Exception;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;

/**
 * Ресурс, названный в адресе, не найден при чтении: нет самого ресурса (`GET /assets/{id}`, `ThrowIfNotFoundReader`)
 * или предков коллекции во вложенном маршруте (`GET /assets/{id}/tags`, `EntityThrowIfRouteNotFoundReader`).
 * Превращается в ошибку JSON:API со статусом 404. Невидимый пользователю ресурс (view, RLS, постоянная колонка
 * сущности) от несуществующего не отличается.
 *
 * Бросается при выполнении, то есть внутри `json_encode()` документа: до этого запросов нет. Пара при записи —
 * `Executor\Exception\WriteNotFoundException`.
 */
final class SelectNotFoundException extends \RuntimeException implements JsonApiExceptionInterface
{
    public function __construct(
        public readonly string $type,
        public readonly int $id,
    ) {
        parent::__construct("{$type} {$id} not found");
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
        return null;
    }

    /**
     * @return array{status: string, title: string, detail: string, meta: array{type: string, id: string}}
     */
    #[\Override]
    public function toError(): array
    {
        return [
            'status' => '404',
            'title' => 'Resource not found',
            'detail' => $this->getMessage(),
            'meta' => ['type' => $this->type, 'id' => (string) $this->id],
        ];
    }
}
