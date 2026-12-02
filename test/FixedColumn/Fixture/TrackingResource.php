<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\FixedColumn\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `tracking` над сущностью с постоянной колонкой `TrackingComponentEntity`: id — id профиля, `kind` — вид компонента, только чтение.
 */
#[ResourceAttribute('id', column: TrackingComponentEntity::USER_PROFILE_ID)]
#[ResourceAttribute('data', column: TrackingComponentEntity::DATA)]
#[ResourceAttribute('kind', column: TrackingComponentEntity::COMPONENT_ID, mode: self::READ)]
final class TrackingResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'tracking';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return TrackingComponentEntity::class;
    }
}
