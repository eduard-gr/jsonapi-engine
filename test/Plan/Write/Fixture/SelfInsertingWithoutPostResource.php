<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Test\Model\Fixture\Source\RatingsSource;

/**
 * Ошибка описания для ManualInsertTest: ресурс реализует `InsertInterface`, но `INSERT` в `getMethods()` не разрешает —
 * метод есть, а вызвать его нельзя. `AbstractResource::validate()` и планировщик записи обязаны это заметить.
 */
#[ResourceAttribute('id', column: RatingsSource::CERTIFICATE_ID)]
#[ResourceAttribute('score', column: RatingsSource::SCORE)]
final class SelfInsertingWithoutPostResource extends AbstractResource implements InsertInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'score';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return RatingsSource::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        return [RatingsSource::CERTIFICATE_ID => 1];
    }
}
