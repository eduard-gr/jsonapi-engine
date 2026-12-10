<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Parser\Write;

use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\KeepOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use PHPUnit\Framework\TestCase;

/**
 * `WriteOperation::hasChildren(name)`: есть ли у операции операции связанных ресурсов в названной связи.
 */
final class WriteOperationTest extends TestCase
{
    public function testRelationshipWithChildOperationsHasChildren(): void
    {
        $child = new KeepOperation(
            resource: DomainResource::class,
            identity: new PersistentIdentity(
                id: 2,
            ),
        );
        $relationships = [
            'delivery' => self::getRelationship(children: []),
            'domains' => self::getRelationship(children: [$child]),
        ];

        self::assertTrue(self::getInsert(relationships: $relationships)->hasChildren(name: 'domains'));
        self::assertTrue(self::getUpdate(relationships: $relationships)->hasChildren(name: 'domains'));
    }

    /**
     * Ответ — про названную связь: дети другой связи не считаются.
     */
    public function testRelationshipWithoutChildOperationsHasNone(): void
    {
        $child = new KeepOperation(
            resource: DomainResource::class,
            identity: new PersistentIdentity(
                id: 2,
            ),
        );
        $operation = self::getUpdate(relationships: [
            'delivery' => self::getRelationship(children: []),
            'domains' => self::getRelationship(children: [$child]),
        ]);

        // Связь прислана пустой: детей в документе нет
        self::assertFalse($operation->hasChildren(name: 'delivery'));
        // Связи нет в документе
        self::assertFalse($operation->hasChildren(name: 'detail'));
        self::assertFalse(self::getInsert(relationships: [])->hasChildren(name: 'domains'));
    }

    /**
     * Ссылка на существующий ресурс — не ребёнок.
     */
    public function testReferenceIsNotAChild(): void
    {
        $operation = new InsertOperation(
            resource: CertificateResource::class,
            identity: null,
            attributes: new AttributeValues(),
            references: new ReferenceValues(
                values: [
                    'provider' => new PersistentIdentity(
                        id: 3,
                    ),
                ],
            ),
            relationships: [],
        );

        self::assertFalse($operation->hasChildren(name: 'provider'));
    }

    public function testKeepAndDeleteHaveNoChildren(): void
    {
        $identity = new PersistentIdentity(
            id: 1,
        );

        self::assertFalse(new KeepOperation(resource: CertificateResource::class, identity: $identity)->hasChildren(name: 'domains'));
        self::assertFalse(new DeleteOperation(resource: CertificateResource::class, identity: $identity)->hasChildren(name: 'domains'));
    }

    /**
     * @param array<string, RelationshipOperation> $relationships
     */
    private static function getInsert(array $relationships): InsertOperation
    {
        return new InsertOperation(
            resource: CertificateResource::class,
            identity: null,
            attributes: new AttributeValues(),
            references: new ReferenceValues(),
            relationships: $relationships,
        );
    }

    /**
     * @param array<string, RelationshipOperation> $relationships
     */
    private static function getUpdate(array $relationships): UpdateOperation
    {
        return new UpdateOperation(
            resource: CertificateResource::class,
            identity: new PersistentIdentity(
                id: 1,
            ),
            attributes: new AttributeValues(),
            references: new ReferenceValues(),
            relationships: $relationships,
        );
    }

    /**
     * @param list<KeepOperation> $children
     */
    private static function getRelationship(array $children): RelationshipOperation
    {
        return new RelationshipOperation(
            replace: false,
            children: $children,
        );
    }
}
