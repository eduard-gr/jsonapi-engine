<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\OneToMany;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Телефон аккаунта: удаляет библиотека. Своя связь «один ко многим» — звонки.
 */
#[ResourceAttribute('id', column: StorePhonesEntity::ID)]
#[ResourceAttribute('number', column: StorePhonesEntity::NUMBER)]
final class StorePhoneResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'store-phone';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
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
