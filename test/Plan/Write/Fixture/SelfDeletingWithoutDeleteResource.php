<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибка описания для ManualWriteTest: ресурс реализует `DeleteInterface`, но `DELETE` в `getMethods()` не разрешает —
 * метод есть, а вызвать его нельзя. `AbstractResource::validate()` обязан это заметить.
 */
#[ResourceAttribute('id', column: WritableNotesSource::ID)]
#[ResourceAttribute('text', column: WritableNotesSource::TEXT)]
final class SelfDeletingWithoutDeleteResource extends AbstractResource implements DeleteInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'note';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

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
