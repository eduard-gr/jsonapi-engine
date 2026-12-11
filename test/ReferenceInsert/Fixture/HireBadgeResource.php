<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceInsert\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Пропуск: только чтение.
 */
#[ResourceAttribute('id', column: HireBadgesEntity::ID)]
#[ResourceAttribute('code', column: HireBadgesEntity::CODE)]
final class HireBadgeResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'hire-badge';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return HireBadgesEntity::class;
    }
}
