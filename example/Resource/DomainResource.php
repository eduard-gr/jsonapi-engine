<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Example\Entity\DomainLogsEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `domain`: таблица `domains` (QUERY2). Связь `logs` (1:N).
 *
 * Можно создавать, изменять и удалять (`InsertInterface`, `UpdateInterface`, `DeleteInterface`): пишет себя через помощник примеров `Example\Database\MainTableWriter`.
 */
#[ResourceAttribute('id', column: DomainsEntity::ID)]
#[ResourceAttribute('domain_name', column: DomainsEntity::DOMAIN_NAME)]
#[ResourceAttribute('is_primary', column: DomainsEntity::IS_PRIMARY)]
#[ResourceAttribute('created_at', column: DomainsEntity::CREATED_AT)]
final class DomainResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'domain';
    }

    public static function getRelationships(): array
    {
        return [
            // QUERY3: MergeNestJoinReader `logs`
            'logs' => new OneToMany(
                resource: LogResource::class,
                relation: [DomainsEntity::ID, DomainLogsEntity::DOMAIN_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }
}
