<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Executor\Select\Fixture;

use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс для SerializeReaderTest без модели: атрибуты с приведением по type, связь по внешнему ключу `issuer`
 * (ManyToOne) и составной атрибут `validity` (две колонки) без своего `serialize()` — по описанию его не собрать,
 * запросить его в `fields` — LogicException узла.
 */
#[ResourceAttribute('id', column: 'id', type: self::INT, constraint: self::PRIMARY)]
#[ResourceAttribute('amount', column: 'amount', type: self::INT)]
#[ResourceAttribute('active', column: 'active', type: self::BOOL)]
#[ResourceAttribute('validity', column: ['valid_from', 'valid_to'])]
final class VoucherResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'voucher';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getRelationships(): array
    {
        return [
            'issuer' => new ManyToOne(resource: ProviderResource::class, relation: ['issuer_id', 'id']),
        ];
    }
}
