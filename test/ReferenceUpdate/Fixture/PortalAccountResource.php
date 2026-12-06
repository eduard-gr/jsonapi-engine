<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Аккаунт над `portal_accounts LEFT JOIN portal_credentials`; пишет движок. Связь `employee` — 1:1 по ссылке: её ключ лежит в колонке таблицы-посредника, а не в первичном ключе аккаунта.
 */
#[ResourceAttribute('id', column: PortalAccountsEntity::ID)]
#[ResourceAttribute('week_start', column: PortalAccountsEntity::WEEK_START)]
final class PortalAccountResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'portal-account';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::UPDATE;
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
}
