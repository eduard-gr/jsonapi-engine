<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `note` над чужим источником `WritableNotesSource`: вставка, изменение и удаление.
 */
#[ResourceAttribute('id', column: WritableNotesSource::ID)]
#[ResourceAttribute('text', column: WritableNotesSource::TEXT)]
final class WritableNoteResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'note';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return WritableNotesSource::class;
    }
}
