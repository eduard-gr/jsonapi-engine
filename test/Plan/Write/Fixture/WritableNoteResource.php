<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Resource;

/**
 * `note` над чужим источником `WritableNotesSource`: вставка, изменение и удаление.
 */
final class WritableNoteResource extends Resource
{
    public const string TYPE = 'note';

    public const int METHODS = self::INSERT | self::UPDATE | self::DELETE;
    public const string ID = 'id';
    public const string TEXT = 'text';

    public const array ATTRIBUTES = [
        self::ID => ['column' => WritableNotesSource::ID, 'type' => self::INT, 'constraint' => self::PRIMARY],
        self::TEXT => ['column' => WritableNotesSource::TEXT, 'type' => self::STRING],
    ];

    public static function getModel(): string
    {
        return WritableNotesSource::class;
    }
}
