<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибка описания: первичный ключ объявлен `OPTIONAL`, хотя `id` отдаётся всегда.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID, mode: self::READ | self::OPTIONAL)]
final class OptionalPrimaryResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'optional-primary';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
