<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\EntityCondition\Fixture;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * Действующие учётные данные (`ActiveCredentialsEntity`), только чтение.
 */
#[ResourceAttribute('id', column: ActiveCredentialsEntity::ID)]
#[ResourceAttribute('name', column: ActiveCredentialsEntity::NAME)]
final class CredentialResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'credential';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return ActiveCredentialsEntity::class;
    }
}
