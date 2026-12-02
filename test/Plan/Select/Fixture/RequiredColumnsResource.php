<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select\Fixture;

use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Test\Model\Fixture\CertificateModel;
use Ggs\JsonApiEngine\Test\Model\Fixture\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\Model\KeyAlgorithmsEntity;
use Ggs\JsonApiEngine\Test\Model\Fixture\Model\KeysEntity;

/**
 * Ресурс над `CertificateModel` для SelectColumnsTest: сам просит колонки модели, которых нет у его атрибутов
 * (`getRequiredColumns()`): `status` — всегда, `key_algorithm` из внутренней LEFT-таблицы — только когда запрошен
 * атрибут `key_size`.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('key_size', column: KeysEntity::KEY_SIZE)]
final class RequiredColumnsResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'required_columns';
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

    #[\Override]
    public static function getRequiredColumns(array $fields): array
    {
        $columns = [CertificatesEntity::STATUS];
        if (\in_array('key_size', $fields, true)) {
            $columns[] = KeyAlgorithmsEntity::KEY_ALGORITHM;
        }

        return $columns;
    }
}
