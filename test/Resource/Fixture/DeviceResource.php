<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Устройство с атрибутом «только запись»: `password` клиент присылает (обязателен при создании), но не получает.
 * Строку пишет движок.
 */
#[ResourceAttribute('id', column: DevicesEntity::ID, filter: [Operator::Eq])]
#[ResourceAttribute('name', column: DevicesEntity::NAME)]
#[ResourceAttribute('username', column: DevicesEntity::USERNAME)]
#[ResourceAttribute('password', column: DevicesEntity::PASSWORD, mode: self::WRITE, required: self::INSERT)]
final class DeviceResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'device';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    public static function getModel(): string
    {
        return DevicesEntity::class;
    }
}
