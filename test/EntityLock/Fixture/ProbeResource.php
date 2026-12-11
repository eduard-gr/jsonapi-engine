<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Зонд с двумя связями «один ко многим»: заметки и показания.
 */
#[ResourceAttribute('id', column: ProbesEntity::ID)]
#[ResourceAttribute('name', column: ProbesEntity::NAME)]
final class ProbeResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'probe';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'notes' => new OneToMany(
                resource: ProbeNoteResource::class,
                relation: [ProbesEntity::ID, ProbeNotesEntity::PROBE_ID],
            ),
            'readings' => new OneToMany(
                resource: ProbeReadingResource::class,
                relation: [ProbesEntity::ID, ProbeReadingsEntity::PROBE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return ProbesEntity::class;
    }
}
