<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `map` над сущностью с постоянной колонкой `MapComponentEntity`: id — id профиля, `kind` — вид компонента, только чтение.
 */
#[ResourceAttribute('id', column: MapComponentEntity::USER_PROFILE_ID)]
#[ResourceAttribute('data', column: MapComponentEntity::DATA)]
#[ResourceAttribute('kind', column: MapComponentEntity::COMPONENT_ID, mode: self::READ)]
final class MapResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'map';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return MapComponentEntity::class;
    }
}
