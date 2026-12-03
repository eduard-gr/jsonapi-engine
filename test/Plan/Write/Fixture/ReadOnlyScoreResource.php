<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Test\Model\Fixture\Source\RatingsSource;

/**
 * Ошибка описания для ForeignDataWriteTest: ресурс разрешает `INSERT` (`getMethods()`), а его чужой источник
 * (`RatingsSource`) вставку не реализует. Планировщик записи обязан отказать при построении плана.
 */
#[ResourceAttribute('id', column: RatingsSource::CERTIFICATE_ID)]
#[ResourceAttribute('score', column: RatingsSource::SCORE)]
final class ReadOnlyScoreResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'score';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT;
    }

    public static function getModel(): string
    {
        return RatingsSource::class;
    }
}
