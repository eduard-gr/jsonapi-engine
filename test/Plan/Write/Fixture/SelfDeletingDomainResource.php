<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use PDO;

/**
 * `domain` из таблицы примера, который удаляет себя сам (`DeleteInterface`): метод `delete()` удаляет строку своим
 * запросом и запоминает вызов в `$calls` — только ради проверок теста. Домен из `$absent` метод считает уже
 * удалённым: строку не трогает и возвращает пустые ключи.
 */
#[ResourceAttribute('id', column: DomainsEntity::ID)]
#[ResourceAttribute('domain_name', column: DomainsEntity::DOMAIN_NAME)]
final class SelfDeletingDomainResource extends AbstractResource implements DeleteInterface
{
    /** @var list<array{id: int, link: array<string, mixed>}> */
    public array $calls = [];

    #[\Override]
    public static function getType(): string
    {
        return 'domain';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::DELETE;
    }

    /**
     * @param list<int> $absent id доменов, которые метод считает уже удалёнными
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $absent = [],
    ) {}

    public static function getModel(): string
    {
        return DomainsEntity::class;
    }

    #[\Override]
    public function delete(DeleteOperation $operation, array $link): array
    {
        $id = $operation->identity->id;
        $this->calls[] = ['id' => $id, 'link' => $link];
        if (\in_array($id, $this->absent, true)) {
            return [];
        }

        $delete = $this->pdo->prepare('delete from domains where id = :id and certificate_id = :certificate_id');
        $delete->execute(['id' => $id, 'certificate_id' => $link[DomainsEntity::CERTIFICATE_ID]]);

        return $delete->rowCount() > 0 ? [DomainsEntity::ID => $id] : [];
    }
}
