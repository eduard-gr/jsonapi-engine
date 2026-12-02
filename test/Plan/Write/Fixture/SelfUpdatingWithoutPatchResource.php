<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * Ошибка описания для ManualWriteTest: ресурс реализует `UpdateInterface`, но `UPDATE` в `getMethods()` не разрешает —
 * метод есть, а вызвать его нельзя. `AbstractResource::validate()` обязан это заметить.
 */
#[ResourceAttribute('id', column: WritableNotesSource::ID)]
#[ResourceAttribute('text', column: WritableNotesSource::TEXT)]
final class SelfUpdatingWithoutPatchResource extends AbstractResource implements UpdateInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'note';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::DELETE;
    }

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
