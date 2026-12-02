<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Сертификат из таблицы примера с атрибутом «только по запросу»: `nominal` объявлен `OPTIONAL` — без `fields` его в
 * ответе нет, по имени в `fields` он отдаётся.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS)]
#[ResourceAttribute('nominal', column: CertificatesEntity::NOMINAL, mode: self::READ | self::WRITE | self::OPTIONAL)]
final class OptionalNominalResource extends AbstractResource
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
