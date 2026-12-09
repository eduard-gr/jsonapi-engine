<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Настройка аккаунта: `DELETE` нет — список связи обязан назвать все настройки владельца.
 */
#[ResourceAttribute('id', column: StoreComponentsEntity::ID)]
#[ResourceAttribute('data', column: StoreComponentsEntity::DATA)]
final class StoreComponentResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'store-component';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    public static function getModel(): string
    {
        return StoreComponentsEntity::class;
    }
}
