<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select\Fixture;

use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Test\Model\Fixture\CertificateModel;
use Ggs\JsonApiEngine\Test\Model\Fixture\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\Model\KeyAlgorithmsEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\Model\KeysEntity;

/**
 * Ресурс над многотабличной моделью `CertificateModel` (certificates LEFT JOIN csr, keys, key_algorithms) для
 * SelectWhereTest: атрибуты из внутренних LEFT-таблиц модели с filter и sort.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS)]
#[ResourceAttribute('key_size', column: KeysEntity::KEY_SIZE, sort: true)]
#[ResourceAttribute('key_algorithm', column: KeyAlgorithmsEntity::KEY_ALGORITHM, filter: [Operator::Eq, Operator::In])]
final class KeyedCertificateResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'keyed_certificate';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): Join
    {
        return CertificateModel::getModel();
    }
}
