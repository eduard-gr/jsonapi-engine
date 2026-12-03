<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write\Fixture;

use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс для ResourceDeserializerTest: объявил `serialize()`, но не реализует `SerializeInterface` — такой метод никто
 * не вызовет, `AbstractResource::validate()` обязан это заметить.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
final class SerializeWithoutInterfaceResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'forgotten-certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }

    /**
     * @param array<string, mixed> $tuple
     */
    public function serialize(array $tuple): ResourceRecord
    {
        return new ResourceRecord(
            id: (int) $tuple[CertificatesEntity::ID],
            type: self::getType(),
            attributes: [],
            relationships: [],
        );
    }
}
