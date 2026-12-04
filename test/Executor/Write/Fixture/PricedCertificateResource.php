<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write\Fixture;

use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\Exception\InvalidAttributeException;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\SerializeInterface;

/**
 * Ресурс для ResourceDeserializerTest: сертификат с составным атрибутом `price` из двух колонок таблицы
 * `certificates` — `{"amount": "10.00", "currency": "RUB"}` ↔ `nominal`, `currency`. По описанию составной атрибут
 * не читается и не пишется, поэтому ресурс реализует оба интерфейса ручной обработки: `SerializeInterface` собирает
 * `price` из строки, `DeserializeInterface` раскладывает его обратно по колонкам.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
#[ResourceAttribute('price', column: [CertificatesEntity::NOMINAL, CertificatesEntity::CURRENCY])]
final class PricedCertificateResource extends AbstractResource implements SerializeInterface, DeserializeInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'priced-certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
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

    #[\Override]
    public function serialize(array $tuple, array $fields): ResourceRecord
    {
        $attributes = [];
        foreach ($fields as $name) {
            if ($name === 'price') {
                $attributes['price'] = [
                    'amount' => number_format((float) $tuple[CertificatesEntity::NOMINAL], 2, '.', ''),
                    'currency' => $tuple[CertificatesEntity::CURRENCY],
                ];
                continue;
            }
            $attributes[$name] = $tuple[self::getAttributeColumns($name)[0]];
        }

        return new ResourceRecord(
            id: (int) $tuple[CertificatesEntity::ID],
            type: self::getType(),
            attributes: $attributes,
            relationships: [],
        );
    }

    /**
     * В строку идёт только присланное: `code` — в свою колонку, `price` — в две. Контекст операции: при создании
     * без `price` валюта получает значение по умолчанию — правило, которое действует только для вставки (вставку
     * метод узнаёт по `$id === null`).
     */
    #[\Override]
    public function deserialize(AttributeValues $attributes, ReferenceValues $references, array $link, ?int $id): array
    {
        $row = [];
        if ($id === null && !$attributes->has('price')) {
            // валюта нового сертификата, если цена не прислана (строковая константа класса считалась бы именем атрибута)
            $row[CertificatesEntity::CURRENCY] = 'RUB';
        }
        if ($attributes->has('code')) {
            $row[CertificatesEntity::CODE] = $attributes->getValue('code');
        }
        if ($attributes->has('price')) {
            $price = $attributes->getValue('price');
            // Форму значения парсер не проверяет: плохое значение — ошибка клиента, а не ресурса
            if (!\is_array($price) || !isset($price['amount'], $price['currency'])) {
                throw new InvalidAttributeException(
                    attribute: 'price',
                    detail: 'price must be an object with amount and currency',
                );
            }
            $row[CertificatesEntity::NOMINAL] = $price['amount'];
            $row[CertificatesEntity::CURRENCY] = $price['currency'];
        }

        return $row;
    }
}
