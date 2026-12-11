<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\Example\Database\DeletesMainTable;
use Ggs\JsonApiEngine\Example\Database\InsertsMainTable;
use Ggs\JsonApiEngine\Example\Database\UpdatesMainTable;
use Ggs\JsonApiEngine\Example\Database\WithConnection;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\UpdateInterface;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Телефон аккаунта: удаляет библиотека. Своя связь «один ко многим» — звонки.
 */
#[ResourceAttribute('id', column: StorePhonesEntity::ID)]
#[ResourceAttribute('number', column: StorePhonesEntity::NUMBER)]
final class StorePhoneResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    use WithConnection;
    use InsertsMainTable;
    use UpdatesMainTable;
    use DeletesMainTable;

    #[\Override]
    public static function getType(): string
    {
        return 'store-phone';
    }

    #[\Override]
    public static function getRelationships(): array
    {
        return [
            'calls' => new OneToMany(
                resource: StoreCallResource::class,
                relation: [StorePhonesEntity::ID, StoreCallsEntity::PHONE_ID],
            ),
        ];
    }

    public static function getModel(): string
    {
        return StorePhonesEntity::class;
    }
}
