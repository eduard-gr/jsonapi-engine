<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Entity\CertificateDetailsEntity;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Детали сертификата, описанные PHP-атрибутами над классом: своего `getAttributes()` нет, `type`, `nullable` и
 * `PRIMARY` дополняются из `CertificateDetailsEntity`. У `template` тип задан свой — он не заменяется; у `greeting`
 * колонка допускает NULL, но клиенту `null` запрещён (`nullable: false`). Не `final`: от него наследуется
 * `InheritedDetailResource`.
 */
#[ResourceAttribute('id', column: CertificateDetailsEntity::CERTIFICATE_ID)]
#[ResourceAttribute('buyer_email', filter: [Operator::Eq], sort: true)]
#[ResourceAttribute('recipient', column: CertificateDetailsEntity::RECIPIENT_NAME, required: self::UPDATE)]
#[ResourceAttribute('template', column: CertificateDetailsEntity::DESIGN_TEMPLATE_ID, type: self::STRING, mode: self::READ)]
#[ResourceAttribute('greeting', column: CertificateDetailsEntity::GREETING_TEXT, nullable: false)]
class DescribedDetailResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'detail';
    }

    public static function getModel(): string
    {
        return CertificateDetailsEntity::class;
    }
}
