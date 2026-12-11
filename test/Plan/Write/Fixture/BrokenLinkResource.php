<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Example\Resource\LogResource;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Ресурс для WritePlannerTest с ошибкой в описании связи: дети `logs` привязаны колонкой `certificate_id`, которой
 * в модели `LogResource` (таблица `domain_logs`) нет. Проверить по ней, что лог принадлежит сертификату, нельзя —
 * планировщик записи обязан отказать при построении плана.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
final class BrokenLinkResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'broken-link';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'logs' => new OneToMany(
                resource: LogResource::class,
                relation: [CertificatesEntity::ID, 'certificate_id'],
            ),
        ];
    }

    public static function getModel(): string
    {
        return CertificatesEntity::class;
    }
}
