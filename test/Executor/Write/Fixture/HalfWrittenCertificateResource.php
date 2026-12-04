<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс для ResourceDeserializerTest с ошибкой описания: тот же сертификат с составным `price`, но разрешена ещё и
 * вставка, а своего кода для неё нет (`InsertInterface` не реализован, `DeserializeInterface` тоже) — при вставке
 * составной атрибут записать некому, `validate()` называет недостающий интерфейс.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('price', column: [CertificatesEntity::NOMINAL, CertificatesEntity::CURRENCY])]
final class HalfWrittenCertificateResource extends SelfUpdatedCertificateResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'half-written-certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE;
    }
}
