<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\Example\Database\MainTableWriter;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use LogicException;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт над `portal_accounts LEFT JOIN portal_credentials`; изменяет себя сам: строку аккаунта и, если
 * прислана ссылка на сотрудника, строку посредника. Связь `employee` — 1:1 по ссылке: её ключ лежит в колонке таблицы-посредника, а не в первичном ключе аккаунта.
 */
#[ResourceAttribute('id', column: PortalAccountsEntity::ID)]
#[ResourceAttribute('week_start', column: PortalAccountsEntity::WEEK_START)]
final class PortalAccountResource extends AbstractResource implements UpdateInterface
{
    use WithConnection;

    #[\Override]
    public static function getType(): string
    {
        return 'portal-account';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'employee' => new OneToOne(
                resource: PortalEmployeeResource::class,
                relation: [PortalCredentialsEntity::EMPLOYEE_ID, PortalEmployeesEntity::ID],
            ),
        ];
    }

    public static function getModel(): Join
    {
        return new LeftJoin(
            left: PortalAccountsEntity::class,
            right: PortalCredentialsEntity::class,
            relation: [PortalAccountsEntity::ID, PortalCredentialsEntity::ACCOUNT_ID],
        );
    }

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $pdo = $this->pdo ?? throw new LogicException(self::class . ' is created without a connection');
        $id = $operation->identity->id;
        $key = [PortalAccountsEntity::ID => $id, ...$link];
        if (!MainTableWriter::isFound(pdo: $pdo, entity: PortalAccountsEntity::class, key: $key)) {
            return [];
        }
        $row = MainTableWriter::getRow(resource: $this, attributes: $operation->attributes, references: $operation->references);
        $credentials = array_intersect_key($row, [PortalCredentialsEntity::EMPLOYEE_ID => true]);
        MainTableWriter::updateRow(pdo: $pdo, entity: PortalAccountsEntity::class, key: $key, row: array_diff_key($row, $credentials));
        MainTableWriter::updateRow(pdo: $pdo, entity: PortalCredentialsEntity::class, key: [PortalCredentialsEntity::ACCOUNT_ID => $id], row: $credentials);

        return [PortalAccountsEntity::ID => $id];
    }
}
