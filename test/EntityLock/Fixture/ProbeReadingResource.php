<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityLock\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Показание зонда: удаляет библиотека.
 */
#[ResourceAttribute('id', column: ProbeReadingsEntity::ID)]
#[ResourceAttribute('value', column: ProbeReadingsEntity::VALUE)]
final class ProbeReadingResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'probe-reading';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return ProbeReadingsEntity::class;
    }
}
