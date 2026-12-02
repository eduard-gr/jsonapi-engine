<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

/**
 * Наследник ресурса без своих строк `#[ResourceAttribute]`: PHP не наследует атрибуты класса, их находит
 * `AbstractResource::getAttributes()` у ближайшего предка.
 */
final class InheritedDetailResource extends DescribedDetailResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'inherited-detail';
    }
}
