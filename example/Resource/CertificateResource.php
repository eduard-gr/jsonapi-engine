<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Document\DateTimeFormat;
use Ggs\JsonApiEngine\Document\ResourceRecord;
use Ggs\JsonApiEngine\Example\Entity\CertificateDeliveryMetaEntity;
use Ggs\JsonApiEngine\Example\Entity\CertificateDetailsEntity;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Example\Entity\ProvidersEntity;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\SerializeInterface;

/**
 * `certificate`: таблица `certificates`. Связи: `provider` (внешний ключ), `detail` и `delivery` (1:1, обратная
 * сторона), `domains` (1:N).
 *
 * Свой `serialize()` (ручная сериализация, интерфейс `SerializeInterface`) — ради формата `nominal`.
 *
 * Можно создавать (`InsertInterface`): пишет себя через помощник примеров `Example\Database\MainTableWriter`.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
#[ResourceAttribute('nominal', column: CertificatesEntity::NOMINAL)]
#[ResourceAttribute('currency', column: CertificatesEntity::CURRENCY)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, filter: [Operator::Eq, Operator::Ne])]
#[ResourceAttribute('created_at', column: CertificatesEntity::CREATED_AT, filter: [Operator::Gte, Operator::Lt])]
final class CertificateResource extends AbstractResource implements SerializeInterface, InsertInterface
{
    use WithConnection;
    use InsertsMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'certificate';
    }

    public static function getRelationships(): array
    {
        return [
            // внешний ключ: certificates.provider_id → providers.id, пишется из строки сертификата
            'provider' => new ManyToOne(
                resource: ProviderResource::class,
                relation: [CertificatesEntity::PROVIDER_ID, ProvidersEntity::ID],
            ),
            // из той же строки QUERY1: EntitySharedJoinReader `detail`
            'detail' => new OneToOne(
                resource: DetailResource::class,
                relation: [CertificatesEntity::ID, CertificateDetailsEntity::CERTIFICATE_ID],
            ),
            // из той же строки QUERY1 (LEFT JOIN): EntitySharedJoinReader `delivery`, без доставки — null
            'delivery' => new OneToOne(
                resource: DeliveryResource::class,
                relation: [CertificatesEntity::ID, CertificateDeliveryMetaEntity::CERTIFICATE_ID],
            ),
            // QUERY2: HashNestJoinReader `domains`
            'domains' => new OneToMany(
                resource: DomainResource::class,
                relation: [CertificatesEntity::ID, DomainsEntity::CERTIFICATE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }

    /**
     * Ручная сериализация: `nominal` выводится с двумя знаками после точки (`1000.00`), а своего формата у
     * отдельного атрибута нет — ресурс собирает себя целиком. Метод на каждой строке вызывает
     * `ManualSerializeReader` (его вместо `SerializeReader` ставит `ReaderBuilder`); `$tuple` — «колонка
     * модели → значение».
     *
     * Выводится только запрошенное — `$fields`, в его порядке: атрибуты и связь `provider` (по внешнему ключу).
     * Наличие колонки в `$tuple` запросом не считается: `provider_id` бывает в строке и как ключ соединения.
     * Значения — как пришли из базы, без приведения по `type`; кроме `nominal` (`1000.00`) и атрибутов типа
     * `datetime` — они в формате документа (`Document\DateTimeFormat::Rfc3339`).
     */
    #[\Override]
    public function serialize(array $tuple, array $fields): ResourceRecord
    {
        $attributes = [];
        $relationships = [];
        foreach ($fields as $name) {
            if ($name === 'provider') {
                $provider_id = $tuple[CertificatesEntity::PROVIDER_ID];
                $relationships['provider'] = [
                    'data' => $provider_id === null ? null : ['id' => (string) (int) $provider_id, 'type' => ProviderResource::getType()],
                ];
                continue;
            }
            $value = $tuple[self::getAttributeColumns($name)[0]];
            if ($name === 'nominal') {
                $value = number_format((float) $value, 2, '.', '');
            } elseif (self::getAttributeType($name) === self::DATETIME && \is_string($value)) {
                // Строка приходит как есть: формат времени документа ресурс со своим serialize() применяет сам
                $value = DateTimeFormat::Rfc3339->format($value);
            }
            $attributes[$name] = $value;
        }

        return new ResourceRecord(
            id: (int) $tuple[CertificatesEntity::ID],
            type: self::getType(),
            attributes: $attributes,
            relationships: $relationships,
        );
    }
}
