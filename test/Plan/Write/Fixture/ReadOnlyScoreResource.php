<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Test\Model\Fixture\Source\RatingsSource;

/**
 * Ресурс «только чтение» над чужим источником (`RatingsSource`): интерфейсов записи у него нет, и планировщик записи
 * обязан отказать — записать такой ресурс нечем.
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

    public static function getModel(): string
    {
        return RatingsSource::class;
    }
}
