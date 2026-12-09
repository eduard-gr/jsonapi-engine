<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Звонок с телефона: удаляет библиотека.
 */
#[ResourceAttribute('id', column: StoreCallsEntity::ID)]
#[ResourceAttribute('note', column: StoreCallsEntity::NOTE)]
final class StoreCallResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'store-call';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return StoreCallsEntity::class;
    }
}
