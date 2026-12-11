<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Заметка зонда: удаляет библиотека.
 */
#[ResourceAttribute('id', column: ProbeNotesEntity::ID)]
#[ResourceAttribute('text', column: ProbeNotesEntity::TEXT)]
final class ProbeNoteResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'probe-note';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return ProbeNotesEntity::class;
    }
}
