<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Entity\DomainLogsEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `log`: таблица `domain_logs` (QUERY3).
 */
#[ResourceAttribute('id', column: DomainLogsEntity::ID)]
#[ResourceAttribute('log_level', column: DomainLogsEntity::LOG_LEVEL)]
#[ResourceAttribute('message', column: DomainLogsEntity::MESSAGE)]
#[ResourceAttribute('created_at', column: DomainLogsEntity::CREATED_AT)]
final class LogResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'log';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): string
    {
        return DomainLogsEntity::class;
    }
}
