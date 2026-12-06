<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Model\Join;
use Ggs\JsonApiEngine\Model\LeftJoin;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Resource\OneToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Тот же аккаунт, но изменяет себя сам (`UpdateInterface`): `update()` только записывает вызов в журнал и возвращает первичный ключ — о сотруднике он ничего не знает.
 */
#[ResourceAttribute('id', column: PortalAccountsEntity::ID)]
#[ResourceAttribute('week_start', column: PortalAccountsEntity::WEEK_START)]
final class SelfUpdatingAccountResource extends AbstractResource implements UpdateInterface
{
    /**
     * @param \ArrayObject<int, string> $calls журнал вызовов `update()`: `<тип>:<id>`
     */
    public function __construct(
        private readonly \ArrayObject $calls,
    ) {}

    #[\Override]
    public static function getType(): string
    {
        return 'self-account';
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
                resource: SelfUpdatingEmployeeResource::class,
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
        $this->calls->append('self-account:' . $operation->identity->id . ':' . json_encode($link));

        return [PortalAccountsEntity::ID => $operation->identity->id];
    }
}
