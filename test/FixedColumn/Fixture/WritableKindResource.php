<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибка описания: атрибут над постоянной колонкой объявлен записываемым (режим по умолчанию — `READ | WRITE`).
 */
#[ResourceAttribute('id', column: MapComponentEntity::USER_PROFILE_ID)]
#[ResourceAttribute('kind', column: MapComponentEntity::COMPONENT_ID)]
final class WritableKindResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'writable-kind';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return MapComponentEntity::class;
    }
}
