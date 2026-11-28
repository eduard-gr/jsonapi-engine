<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;

/**
 * Ошибка описания для ManualWriteTest: ресурс реализует `DeleteInterface`, но `DELETE` в `METHODS` не разрешает —
 * метод есть, а вызвать его нельзя. `Resource::validate()` обязан это заметить.
 */
final class SelfDeletingWithoutDeleteResource extends Resource implements DeleteInterface
{
    public const string TYPE = 'note';

    public const int METHODS = self::INSERT | self::UPDATE;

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
    public function delete(DeleteOperation $operation, array $link): array
    {
        return [WritableNotesSource::ID => $operation->identity->id];
    }
}
