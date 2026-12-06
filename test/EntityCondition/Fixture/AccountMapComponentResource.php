<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Настройки карты аккаунта: `id` ресурса — id аккаунта, `settings` — колонка `json` целиком. Своего кода у ресурса нет.
 */
#[ResourceAttribute('id', column: AccountMapComponentEntity::ACCOUNT_ID)]
#[ResourceAttribute('settings', column: AccountMapComponentEntity::DATA)]
final class AccountMapComponentResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'map-component';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return AccountMapComponentEntity::class;
    }
}
