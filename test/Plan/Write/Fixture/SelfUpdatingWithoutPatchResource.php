<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * Ошибка описания для ManualWriteTest: ресурс реализует `UpdateInterface`, но `UPDATE` в `METHODS` не разрешает —
 * метод есть, а вызвать его нельзя. `Resource::validate()` обязан это заметить.
 */
final class SelfUpdatingWithoutPatchResource extends Resource implements UpdateInterface
{
    public const string TYPE = 'note';

    public const int METHODS = self::INSERT | self::DELETE;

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

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        return [WritableNotesSource::ID => $operation->identity->id];
    }
}
