<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Resource\DeserializeInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс для ResourceDeserializerTest: его `deserialize()` отдаёт колонку, которой нет в модели, — ошибка ресурса,
 * которую `ManualResourceDeserializer` обязан заметить.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
final class BrokenDeserializeResource extends AbstractResource implements DeserializeInterface
{
    #[\Override]
    public static function getType(): string
    {
        return 'broken-certificate';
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

    #[\Override]
    public function deserialize(AttributeValues $attributes, ReferenceValues $references, array $link, ?int $id): array
    {
        return ['no_such_column' => 1];
    }
}
