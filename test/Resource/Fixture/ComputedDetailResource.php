<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Entity\CertificateDetailsEntity;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс со своим `getAttributes()` (вторая запись): описание собирается кодом — атрибуты `DescribedDetailResource`
 * плюс свой. Свой атрибут берётся как записан: из сущности ничего не дополняется, поэтому `type` задан, а
 * `nullable` не задан — значит, `null` клиенту запрещён, хотя колонка его допускает.
 */
final class ComputedDetailResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'computed-detail';
    }

    #[\Override]
    public static function getAttributes(): array
    {
        return [
            ...DescribedDetailResource::getAttributes(),
            'recipient_email' => new ResourceAttribute(
                column: CertificateDetailsEntity::RECIPIENT_EMAIL,
                type: self::STRING,
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificateDetailsEntity::class;
    }
}
