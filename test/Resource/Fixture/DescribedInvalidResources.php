<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ошибки записи PHP-атрибутами: подключается через `require_once`, классы — только для `ResourceAttributeTest`.
 */
abstract class DescribedInvalidResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'certificate';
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

/** У PHP-атрибута нет имени. */
#[ResourceAttribute(column: CertificatesEntity::ID)]
final class DescribedNamelessResource extends DescribedInvalidResource
{
}

/** Имя атрибута повторяется. */
#[ResourceAttribute('id')]
#[ResourceAttribute('id', column: CertificatesEntity::CODE)]
final class DescribedTwiceResource extends DescribedInvalidResource
{
}

/** Колонки атрибута нет в модели. */
#[ResourceAttribute('missing')]
final class DescribedMissingColumnResource extends DescribedInvalidResource
{
}
