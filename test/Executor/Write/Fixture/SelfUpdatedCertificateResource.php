<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\SerializeInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * Ресурс для ResourceDeserializerTest: сертификат с составным атрибутом `price`, который ресурс пишет сам —
 * методом `update()` (`UpdateInterface`), без `DeserializeInterface`. Разрешено только изменение, и для него свой код
 * есть: `validate()` проходит, парсер записи принимает объект в `price`.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('price', column: [CertificatesEntity::NOMINAL, CertificatesEntity::CURRENCY])]
class SelfUpdatedCertificateResource extends AbstractResource implements SerializeInterface, UpdateInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'self-updated-certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }

    #[\Override]
    public function serialize(array $tuple, array $fields): ResourceRecord
    {
        return new ResourceRecord(
            id: (int) $tuple[CertificatesEntity::ID],
            type: static::getType(),
            attributes: [],
            relationships: [],
        );
    }

    /**
     * Ничего не пишет: тесту нужен только разбор документа, значение `price` остаётся в операции
     */
    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        return [CertificatesEntity::ID => $operation->identity->id];
    }
}
