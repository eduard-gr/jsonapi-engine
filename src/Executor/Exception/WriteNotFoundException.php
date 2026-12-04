<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Exception;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;

/**
 * Ресурс, который запрос на запись изменяет, проверяет или удаляет, не найден при выполнении: его нет, он принадлежит
 * другому родителю (колонка связи — условие поиска) или не найден родитель из вложенного маршрута. Бросают
 * `WriteOperationWriter` и `EntityRouteParentWriter`. Превращается в ошибку JSON:API со статусом 404.
 *
 * Текст ошибки — только тип и `id` ресурса: родителя, под которым его искали (имя колонки связи, id родителя), в нём
 * нет — чужой ребёнок и несуществующий ресурс для клиента неотличимы.
 *
 * Места в документе у ошибки нет: у операций указателя нет (а родителя маршрута нет в документе). Ресурс назван типом
 * и `id` в `meta` ошибки. Часть запроса к этому моменту могла выполниться (родитель пишется раньше детей) — откатить
 * её должна транзакция вызывающего.
 */
final class WriteNotFoundException extends \RuntimeException implements JsonApiExceptionInterface
{
    public function __construct(
        public readonly string $type,
        public readonly int $id,
        string $detail,
    ) {
        parent::__construct($detail);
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
