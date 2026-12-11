<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Resource\Fixture;

use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Устройство с атрибутом «только запись»: `password` клиент присылает (обязателен при создании), но не получает.
 * Строку пишет себя через помощник фикстур `MainTableWriter`.
 */
#[ResourceAttribute('id', column: DevicesEntity::ID, filter: [Operator::Eq])]
#[ResourceAttribute('name', column: DevicesEntity::NAME)]
#[ResourceAttribute('username', column: DevicesEntity::USERNAME)]
#[ResourceAttribute('password', column: DevicesEntity::PASSWORD, mode: self::WRITE, required: self::INSERT)]
final class DeviceResource extends AbstractResource implements InsertInterface, UpdateInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'device';
    }

    public static function getModel(): string
    {
        return DevicesEntity::class;
    }
}
