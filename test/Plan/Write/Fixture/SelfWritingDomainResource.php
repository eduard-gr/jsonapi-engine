<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * `domain` над таблицей примера, который пишет себя сам во всех трёх операциях, — для теста вложенного маршрута
 * (маршрут планируется только между ресурсами над таблицами). В базу методы не пишут: каждый запоминает вызов в
 * `$calls` (только ради проверок теста) и возвращает ключи — у вставки id `NEW_ID`, у остальных id операции.
 */
#[ResourceAttribute('id', column: DomainsEntity::ID)]
#[ResourceAttribute('domain_name', column: DomainsEntity::DOMAIN_NAME)]
final class SelfWritingDomainResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    /** id, который возвращает `insert()` */
    public const int NEW_ID = 900;

    /** @var list<array{method: string, link: array<string, mixed>}> */
    public array $calls = [];

    #[\Override]
    public static function getType(): string
    {
        return 'domain';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $this->calls[] = ['method' => 'insert', 'link' => $link];

        return [DomainsEntity::ID => self::NEW_ID];
    }

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $this->calls[] = ['method' => 'update', 'link' => $link];

        return [DomainsEntity::ID => $operation->identity->id];
    }

    #[\Override]
    public function delete(DeleteOperation $operation, array $link): array
    {
        $this->calls[] = ['method' => 'delete', 'link' => $link];

        return [DomainsEntity::ID => $operation->identity->id];
    }
}
