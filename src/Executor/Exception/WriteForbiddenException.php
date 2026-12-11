<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Exception;

use Ggs\JsonApiEngine\Exception\ErrorReason;
use Ggs\JsonApiEngine\Exception\JsonApiExceptionInterface;

/**
 * Запрос на запись требует действия, которое ресурсу запрещено, и это выяснилось только при выполнении: по документу
 * запрет не виден, нужны данные базы. Бросает `Executor\Write\EntityThrowIfUnlistedJoinWriter`: список связи «один ко
 * многим» не называет ребёнка владельца, а удалять детей этого ресурса нельзя. Превращается в ошибку JSON:API со
 * статусом 403 — так JSON:API отвечает на замену связи, которую сервер не разрешает. Запреты, видные по документу
 * (ресурс не реализует интерфейс операции), по-прежнему отклоняет парсер (`InvalidDocumentException` 403).
 *
 * Какой именно ребёнок не назван, в ошибке нет: клиент его не называл. Места в документе у ошибки тоже нет: у
 * операций указателя нет. Ресурс назван типом в `meta` ошибки. Часть запроса к этому моменту выполнена (владелец
 * пишется раньше детей) — откатить её должна транзакция вызывающего.
 */
final class WriteForbiddenException extends \RuntimeException implements JsonApiExceptionInterface
{
    public function __construct(
        public readonly string $type,
        string $detail,
    ) {
        parent::__construct($detail);
    }

    #[\Override]
    public function getStatus(): int
    {
        return 403;
    }

    #[\Override]
    public function getReason(): ErrorReason
    {
        return ErrorReason::Forbidden;
    }

    #[\Override]
    public function getPointer(): ?string
    {
        return null;
    }

    /**
     * @return array{status: string, title: string, detail: string, meta: array{type: string}}
     */
    #[\Override]
    public function toError(): array
    {
        return [
            'status' => '403',
            'title' => 'Forbidden',
            'detail' => $this->getMessage(),
            'meta' => ['type' => $this->type],
        ];
    }
}
