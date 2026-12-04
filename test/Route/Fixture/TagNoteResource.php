<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Route\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Заметка к метке: второй уровень под родителем маршрута (`/assets/{id}/tags?include=notes`).
 */
#[ResourceAttribute('id', column: TagNotesEntity::ID)]
#[ResourceAttribute('text', column: TagNotesEntity::TEXT)]
final class TagNoteResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'tag-note';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return TagNotesEntity::class;
    }
}
