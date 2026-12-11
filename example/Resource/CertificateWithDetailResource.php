<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Resource;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\MainTableWriter;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use LogicException;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Example\Entity\CertificateDetailsEntity;
use Ggs\JsonApiEngine\Example\Entity\CertificatesEntity;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `certificate` из двух таблиц: `LeftJoin(certificates, certificate_details, [id, certificate_id])`; атрибуты деталей
 * (`buyer_email`, …) — атрибуты сертификата, а не отдельный ресурс `detail`. Связи — как у `CertificateResource`,
 * без `detail` (детали внутри модели).
 *
 * Пример ресурса из нескольких таблиц, который пишет себя сам (`InsertInterface`, `UpdateInterface`,
 * `DeleteInterface`): `insert()` вставляет строку сертификата и, если прислана хоть одна колонка деталей, строку
 * деталей; `update()` изменяет присланные колонки обеих таблиц, а строку деталей, которой ещё нет, вставляет;
 * удаление — строка сертификата, детали убирает каскад базы. Сценарии записи — example/patch-document.php. В
 * деревьях SELECT примера не используется.
 *
 * Атрибуты сертификата перечислены здесь заново (те же, что у `CertificateResource`): строки `#[ResourceAttribute]`
 * другого класса сюда не подставить.
 */
#[ResourceAttribute('id', column: CertificatesEntity::ID)]
#[ResourceAttribute('code', column: CertificatesEntity::CODE)]
#[ResourceAttribute('nominal', column: CertificatesEntity::NOMINAL)]
#[ResourceAttribute('currency', column: CertificatesEntity::CURRENCY)]
#[ResourceAttribute('status', column: CertificatesEntity::STATUS, filter: [Operator::Eq, Operator::Ne])]
#[ResourceAttribute('created_at', column: CertificatesEntity::CREATED_AT, filter: [Operator::Gte, Operator::Lt])]
// детали сертификата
#[ResourceAttribute('buyer_email', column: CertificateDetailsEntity::BUYER_EMAIL)]
#[ResourceAttribute('recipient_name', column: CertificateDetailsEntity::RECIPIENT_NAME)]
#[ResourceAttribute('recipient_email', column: CertificateDetailsEntity::RECIPIENT_EMAIL)]
#[ResourceAttribute('greeting_text', column: CertificateDetailsEntity::GREETING_TEXT)]
#[ResourceAttribute('design_template_id', column: CertificateDetailsEntity::DESIGN_TEMPLATE_ID)]
final class CertificateWithDetailResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return CertificateResource::getType();
    }

    #[\Override]
    public static function getRelationships(): array
    {
        $relationships = CertificateResource::getRelationships();
        unset($relationships['detail']);

        return $relationships;
    }

    public static function getModel(): LeftJoin
    {
        return new LeftJoin(
            left: CertificatesEntity::class,
            right: CertificateDetailsEntity::class,
            relation: [CertificatesEntity::ID, CertificateDetailsEntity::CERTIFICATE_ID],
        );
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $pdo = $this->pdo ?? throw new LogicException(self::class . ' is created without a connection');
        [$certificate, $details] = self::getRows(row: MainTableWriter::getRow(resource: $this, attributes: $operation->attributes, references: $operation->references));
        $id = MainTableWriter::insertRow(pdo: $pdo, entity: CertificatesEntity::class, row: [...$certificate, ...$link]);
        // Строка деталей необязательная: без единой её колонки она не создаётся
        if ($details !== []) {
            MainTableWriter::insertRow(pdo: $pdo, entity: CertificateDetailsEntity::class, row: [...$details, CertificateDetailsEntity::CERTIFICATE_ID => $id]);
        }

        return [CertificatesEntity::ID => $id];
    }

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $pdo = $this->pdo ?? throw new LogicException(self::class . ' is created without a connection');
        $id = $operation->identity->id;
        $key = [CertificatesEntity::ID => $id, ...$link];
        if (!MainTableWriter::isFound(pdo: $pdo, entity: CertificatesEntity::class, key: $key)) {
            return [];
        }
        [$certificate, $details] = self::getRows(row: MainTableWriter::getRow(resource: $this, attributes: $operation->attributes, references: $operation->references));
        MainTableWriter::updateRow(pdo: $pdo, entity: CertificatesEntity::class, key: $key, row: $certificate);
        $details_key = [CertificateDetailsEntity::CERTIFICATE_ID => $id];
        $is_missing = $details !== []
            && MainTableWriter::updateRow(pdo: $pdo, entity: CertificateDetailsEntity::class, key: $details_key, row: $details) === 0;
        // Строки деталей ещё нет — она вставляется с присланными значениями; одни `null` — вставлять нечего
        if ($is_missing && array_filter($details, static fn(mixed $value): bool => $value !== null) !== []) {
            MainTableWriter::insertRow(pdo: $pdo, entity: CertificateDetailsEntity::class, row: [...$details, ...$details_key]);
        }

        return [CertificatesEntity::ID => $id];
    }

    /**
     * Строка модели по таблицам: колонки сертификата и колонки деталей.
     *
     * @param array<string, mixed> $row
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function getRows(array $row): array
    {
        $certificate = array_intersect_key($row, CertificatesEntity::getColumns());

        return [$certificate, array_diff_key($row, $certificate)];
    }
}
