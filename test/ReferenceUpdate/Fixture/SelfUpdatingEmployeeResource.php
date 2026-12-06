<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReferenceUpdate\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\Resource\ManyToOne;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Тот же сотрудник, но изменяет себя сам (`UpdateInterface`): `update()` записывает вызов в журнал.
 */
#[ResourceAttribute('id', column: PortalEmployeesEntity::ID)]
#[ResourceAttribute('first_name', column: PortalEmployeesEntity::FIRST_NAME)]
final class SelfUpdatingEmployeeResource extends AbstractResource implements UpdateInterface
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
        return 'self-employee';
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
            'department' => new ManyToOne(
                resource: PortalDepartmentResource::class,
                relation: [PortalEmployeesEntity::DEPARTMENT_ID, PortalDepartmentsEntity::ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return PortalEmployeesEntity::class;
    }

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $this->calls->append('self-employee:' . $operation->identity->id . ':' . json_encode($link));

        return [PortalEmployeesEntity::ID => $operation->identity->id];
    }
}
