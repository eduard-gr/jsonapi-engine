<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Schema;

use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\Parser\Exception\ResourceNotFoundException;
use Ggs\JsonApiEngine\Schema\Schema;
use Ggs\JsonApiEngine\Schema\SchemaLink;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfNotedCertificateResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfWritingNoteResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\AssetTagResource;
use Ggs\JsonApiEngine\Test\Route\Fixture\TagNoteResource;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Адрес в схеме (`Schema`): запрошенный узел — последний с id (ресурс), первый без id (коллекция) либо узел
 * запрошенного ресурса; предки со связями от ближайшего; ошибки схемы — где не хватает id, где у предка не одна
 * связь, где связь не объявлена, ведёт не к тому ресурсу или не по владению; идентификатор из адреса.
 */
final class SchemaTest extends TestCase
{
    public function testResourceNodeIsTheLastNodeWithId(): void
    {
        $schema = self::getSchema(ids: [1, 10, 100]);
        $node = $schema->getResourceNode();

        self::assertSame(TagNoteResource::class, $node->resource);
        self::assertSame(100, $node->id);
        // Предки от ближайшего: ключ — у предка, колонка связи — у его ребёнка по адресу
        self::assertEquals(
            [
                new SchemaLink(
                    resource: AssetTagResource::class,
                    id: 10,
                    name: 'notes',
                    key: 'id',
                    column: 'asset_tag_id',
                ),
                new SchemaLink(
                    resource: AssetResource::class,
                    id: 1,
                    name: 'tags',
                    key: 'id',
                    column: 'asset_id',
                ),
            ],
            $schema->getLinks(node: $node),
        );
    }

    public function testCollectionNodeIsTheFirstNodeWithoutId(): void
    {
        $schema = self::getSchema(ids: [1, 10, null]);
        $node = $schema->getCollectionNode();

        self::assertSame(TagNoteResource::class, $node->resource);
        self::assertNull($node->id);
        self::assertCount(2, $schema->getLinks(node: $node));
    }

    /**
     * Одна схема «объект 1 → tags»: как ресурс — объект 1 с разрешённым путём `tags`, как коллекция — метки объекта
     * 1. Тот, кто знает только запрошенный ресурс, находит узел по нему.
     */
    public function testOneSchemaIsTwoAddresses(): void
    {
        $schema = self::getSchema(ids: [1, null]);

        $resource = $schema->getResourceNode();
        self::assertSame($schema, $resource);
        self::assertSame([], $schema->getLinks(node: $resource));
        self::assertSame(['tags'], array_keys($resource->relationships));

        $collection = $schema->getCollectionNode();
        self::assertSame(AssetTagResource::class, $collection->resource);
        self::assertCount(1, $schema->getLinks(node: $collection));

        self::assertSame($resource, $schema->getNode(resource: AssetResource::class));
        self::assertSame($collection, $schema->getNode(resource: AssetTagResource::class));
    }

    public function testRootWithoutIdIsACollectionWithoutAncestors(): void
    {
        $schema = self::getSchema(ids: [null]);

        self::assertSame($schema, $schema->getCollectionNode());
        self::assertSame($schema, $schema->getNode(resource: AssetResource::class));
        self::assertSame([], $schema->getLinks(node: $schema));
    }

    public function testNodeOfAnotherResourceIsNotOnTheAddress(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('not to ' . TagNoteResource::class);
        self::getSchema(ids: [1, null])->getNode(resource: TagNoteResource::class);
    }

    /**
     * @return iterable<string, array{string, Schema, string}>
     */
    public static function getInvalidSchemas(): iterable
    {
        yield 'resource without the root id' => ['getResourceNode', self::getSchema(ids: [null, 10]), 'needs the id'];
        yield 'collection that ends with an id' => ['getCollectionNode', self::getSchema(ids: [1, 10, 100]), 'needs a node without id'];
        yield 'ancestor with two relationships' => [
            'getCollectionNode',
            new Schema(
                resource: CertificateResource::class,
                relationships: [
                    'domains' => new Schema(
                        resource: DomainResource::class,
                    ),
                    'provider' => new Schema(
                        resource: ProviderResource::class,
                    ),
                ],
                id: 1,
            ),
            'exactly one relationship',
        ];
        yield 'relationship is not declared' => [
            'getCollectionNode',
            new Schema(
                resource: AssetResource::class,
                relationships: [
                    'notes' => new Schema(
                        resource: TagNoteResource::class,
                    ),
                ],
                id: 1,
            ),
            'does not declare it',
        ];
        yield 'node of another resource' => [
            'getCollectionNode',
            new Schema(
                resource: AssetResource::class,
                relationships: [
                    'tags' => new Schema(
                        resource: TagNoteResource::class,
                    ),
                ],
                id: 1,
            ),
            'must describe ' . AssetTagResource::class,
        ];
        // Ошибка в глубине схемы, не на адресе, тоже ошибка: схема проверяется вся
        yield 'unknown relationship below the address' => [
            'getResourceNode',
            new Schema(
                resource: AssetResource::class,
                relationships: [
                    'tags' => new Schema(
                        resource: AssetTagResource::class,
                        relationships: [
                            'unknown' => new Schema(
                                resource: TagNoteResource::class,
                            ),
                        ],
                    ),
                ],
                id: 1,
            ),
            'does not declare it',
        ];
    }

    #[DataProvider('getInvalidSchemas')]
    public function testSchemaMustFitTheAddress(string $method, Schema $schema, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $schema->$method();
    }

    /**
     * @return iterable<string, array{Schema, string}>
     */
    public static function getInvalidSteps(): iterable
    {
        // Ссылка по внешнему ключу — не связь по владению: шагом адреса быть не может
        yield 'not an owner-side relationship' => [
            new Schema(
                resource: CertificateResource::class,
                relationships: [
                    'provider' => new Schema(
                        resource: ProviderResource::class,
                    ),
                ],
                id: 1,
            ),
            'not an owner-side relationship',
        ];
        yield 'foreign data source' => [
            new Schema(
                resource: SelfNotedCertificateResource::class,
                relationships: [
                    'notes' => new Schema(
                        resource: SelfWritingNoteResource::class,
                    ),
                ],
                id: 3,
            ),
            'foreign data source',
        ];
    }

    #[DataProvider('getInvalidSteps')]
    public function testStepOfTheAddressMustBeOwned(Schema $schema, string $message): void
    {
        $node = $schema->getCollectionNode();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $schema->getLinks(node: $node);
    }

    public function testCanonicalIdBecomesInt(): void
    {
        self::assertSame(17, Schema::getCanonicalId(resource: AssetResource::class, id: '17'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function getHostileIds(): iterable
    {
        yield 'leading zero' => ['017'];
        yield 'not a number' => ['abc'];
        yield 'space' => [' 1'];
        yield 'float' => ['1.0'];
        yield 'empty' => [''];
        yield 'longer than 64 bits' => ['99999999999999999999'];
    }

    #[DataProvider('getHostileIds')]
    public function testNonCanonicalIdIsNotFound(string $id): void
    {
        $this->expectException(ResourceNotFoundException::class);
        Schema::getCanonicalId(resource: AssetResource::class, id: $id);
    }

    /**
     * Цепочка `asset → tags → notes` с данными id; узлов столько, сколько id.
     *
     * @param non-empty-list<?int> $ids
     */
    private static function getSchema(array $ids): Schema
    {
        $resources = [AssetResource::class, AssetTagResource::class, TagNoteResource::class];
        $names = ['tags', 'notes'];
        $schema = null;
        foreach (array_reverse(array_keys($ids)) as $position) {
            $schema = new Schema(
                resource: $resources[$position],
                relationships: $schema === null ? [] : [$names[$position] => $schema],
                id: $ids[$position],
            );
        }

        return $schema;
    }
}
