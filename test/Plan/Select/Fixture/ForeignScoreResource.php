<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `score` над чужим источником `ForeignScoresSource`, id — id сертификата.
 */
#[ResourceAttribute('id', column: ForeignScoresSource::CERTIFICATE_ID)]
#[ResourceAttribute('score', column: ForeignScoresSource::SCORE)]
final class ForeignScoreResource extends AbstractResource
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
        return ForeignScoresSource::class;
    }
}
