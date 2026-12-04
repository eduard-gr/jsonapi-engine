<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Компонент с атрибутом-объектом `settings` над одной колонкой типа `json`: без `SerializeInterface` и
 * `DeserializeInterface`, читает и пишет движок.
 */
#[ResourceAttribute('id', column: ComponentsEntity::ID)]
#[ResourceAttribute('name', column: ComponentsEntity::NAME)]
#[ResourceAttribute('settings', column: ComponentsEntity::DATA)]
final class ComponentResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'component';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }

    public static function getModel(): string
    {
        return ComponentsEntity::class;
    }
}
