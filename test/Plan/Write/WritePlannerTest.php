<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write;

use Ggs\JsonApiEngine\Example\Resource\CertificateResource;
use Ggs\JsonApiEngine\Example\Resource\CertificateWithDetailResource;
use Ggs\JsonApiEngine\Example\Resource\DeliveryResource;
use Ggs\JsonApiEngine\Example\Resource\DomainResource;
use Ggs\JsonApiEngine\Example\Resource\LogResource;
use Ggs\JsonApiEngine\Example\Resource\ProviderResource;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\AttributeValues;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\KeepOperation;
use Ggs\JsonApiEngine\Parser\Write\PersistentIdentity;
use Ggs\JsonApiEngine\Parser\Write\ReferenceValues;
use Ggs\JsonApiEngine\Parser\Write\RelationshipOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\Plan\Delete\DeleteEntityNode;
use Ggs\JsonApiEngine\Plan\Insert\InsertPlanner;
use Ggs\JsonApiEngine\Plan\Insert\InsertResourceNode;
use Ggs\JsonApiEngine\Plan\Update\UpdatePlanner;
use Ggs\JsonApiEngine\Plan\Update\UpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Write\EntityReplaceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\EntityReplaceNode;
use Ggs\JsonApiEngine\Plan\Write\EntityRouteParentNode;
use Ggs\JsonApiEngine\Plan\Write\KeepEntityNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteLinkedKeyNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Route\RouteLink;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\BrokenLinkResource;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * WritePlanner: план по форме дерева операций — ветви места только для встреченных операций, связи в порядке
 * объявления, узел замены под узлом связи или без него, объединение по корням, родитель вложенного маршрута.
 */
final class WritePlannerTest extends TestCase
{
    private const array RELATION = ['id', 'certificate_id'];

    public function testPatchPlanFollowsOperationTree(): void
    {
        $plan = self::patch(data: [
            'attributes' => ['nominal' => '1.00'],
            'relationships' => [
                // в документе domains раньше delivery: порядок в плане — порядок объявления связей
                'domains' => ['data' => [
                    ['type' => 'domain', 'id' => '3'],
                    ['type' => 'domain', 'id' => '2'],
                    ['type' => 'domain', 'lid' => 'd1'],
                ]],
                'delivery' => ['data' => ['type' => 'delivery', 'lid' => 'del1']],
            ],
        ], included: [
            ['type' => 'domain', 'id' => '3', 'attributes' => ['is_primary' => true]],
            ['type' => 'domain', 'lid' => 'd1', 'attributes' => ['domain_name' => 'n.test']],
            ['type' => 'delivery', 'lid' => 'del1', 'attributes' => ['delivery_channel' => 'SMS']],
        ]);

        self::assertEquals(new WriteRootNode(
            // список to-many у существующего владельца: один узел связи, он же проверяет список и удаляет неназванных
            input: new EntityReplaceJoinNode(
                name: 'domains',
                relation: self::RELATION,
                resource: DomainResource::class,
                parent: new WriteJoinNode(
                    name: 'delivery',
                    relation: self::RELATION,
                    // замена to-one через lid: узел замены под узлом связи
                    parent: new EntityReplaceNode(
                        name: 'delivery',
                        relation: self::RELATION,
                        child_resource: DeliveryResource::class,
                        input: self::getPlace(CertificateWithDetailResource::class, update: true),
                    ),
                    child: self::getPlace(DeliveryResource::class, add: true),
                ),
                // место детей — только изменяемые и новые: оставленный домен 2 в него не уходит (ветви keep нет),
                // удаляет узел связи сам (ветви remove нет)
                child: self::getPlace(DomainResource::class, add: true, update: true),
            ),
            route: null,
        ), $plan);
    }

    public function testListOfKeptChildrenHasNoChildPlace(): void
    {
        $plan = self::patch(data: ['relationships' => ['domains' => ['data' => [['type' => 'domain', 'id' => '1']]]]]);

        // KeepOperation в место детей не уходит: принадлежность проверяет узел связи. Отправлять нечего — места нет
        self::assertEquals(new EntityReplaceJoinNode(
            name: 'domains',
            relation: self::RELATION,
            resource: DomainResource::class,
            parent: self::getPlace(CertificateWithDetailResource::class, update: true),
            child: null,
        ), $plan->input);
    }

    /**
     * У доставки первичный ключ — сама колонка связи (`certificate_id`): ветви с id ресурса стоят под сторожем,
     * который сверяет id с ключом родителя. У доменов первичный ключ свой — сторожа нет.
     */
    public function testBranchesOfLinkedKeyResourceAreGuarded(): void
    {
        $plan = self::patch(data: ['relationships' => [
            'delivery' => ['data' => ['type' => 'delivery', 'id' => '1']],
            'domains' => ['data' => [['type' => 'domain', 'id' => '1']]],
        ]], included: [
            ['type' => 'delivery', 'id' => '1', 'attributes' => ['delivery_channel' => 'SMS']],
            ['type' => 'domain', 'id' => '1', 'attributes' => ['is_primary' => true]],
        ]);

        self::assertInstanceOf(EntityReplaceJoinNode::class, $plan->input);
        self::assertInstanceOf(WriteJoinNode::class, $plan->input->parent);
        $delivery = $plan->input->parent->child;
        self::assertInstanceOf(WriteOperationNode::class, $delivery);
        self::assertEquals(
            new WriteLinkedKeyNode(
                key: 'certificate_id',
                input: new UpdateResourceNode(
                    resource: DeliveryResource::class,
                    input: new UpdatePlanner()->getEntities(resource: DeliveryResource::class),
                ),
            ),
            $delivery->update,
        );
        self::assertEquals(self::getPlace(DomainResource::class, update: true), $plan->input->child);
    }

    /**
     * Колонки связи места проверяет планировщик: ребёнка, которого по колонке связи не найти в его главной
     * таблице, нельзя ни искать, ни удалять — ошибка описания при построении плана, до первого запроса.
     */
    public function testLinkColumnOutsideOfChildTableFails(): void
    {
        $statement = new UpdateOperation(
            resource: BrokenLinkResource::class,
            identity: new PersistentIdentity(id: 1),
            attributes: new AttributeValues(
                values: [],
            ),
            references: new ReferenceValues(
                values: [],
            ),
            relationships: [
                'logs' => new RelationshipOperation(
                    replace: false,
                    children: [new KeepOperation(resource: LogResource::class, identity: new PersistentIdentity(id: 1))],
                ),
            ],
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('link column certificate_id is not in the main table of ' . LogResource::class);
        new WritePlanner()->plan(resource: BrokenLinkResource::class, statements: [$statement]);
    }

    public function testReplacementByEmptyHasNoChildPlace(): void
    {
        $plan = self::patch(data: ['relationships' => ['delivery' => ['data' => null], 'domains' => ['data' => []]]]);

        // to-many: тот же узел связи без места детей; to-one: узел замены без узла связи, как раньше
        self::assertEquals(new EntityReplaceJoinNode(
            name: 'domains',
            relation: self::RELATION,
            resource: DomainResource::class,
            parent: new EntityReplaceNode(
                name: 'delivery',
                relation: self::RELATION,
                child_resource: DeliveryResource::class,
                input: self::getPlace(CertificateWithDetailResource::class, update: true),
            ),
            child: null,
        ), $plan->input);
    }

    public function testRelationshipsAreUnitedOverRoots(): void
    {
        $statements = new InsertDocumentParser()->parse(route: RoutePath::ofCollection(segments: [new RouteSegment(resource: CertificateWithDetailResource::class)]), document: [
            'data' => [
                ['type' => 'certificate', 'attributes' => ['code' => 'A']],
                [
                    'type' => 'certificate',
                    'attributes' => ['code' => 'B'],
                    'relationships' => ['delivery' => ['data' => ['type' => 'delivery', 'lid' => 'del1']]],
                ],
            ],
            'included' => [['type' => 'delivery', 'lid' => 'del1', 'attributes' => ['delivery_channel' => 'SMS']]],
        ]);
        $plan = new WritePlanner()->plan(resource: CertificateWithDetailResource::class, statements: $statements);

        // у POST узла замены не бывает
        self::assertEquals(new WriteJoinNode(
            name: 'delivery',
            relation: self::RELATION,
            parent: self::getPlace(CertificateWithDetailResource::class, add: true),
            child: self::getPlace(DeliveryResource::class, add: true),
        ), $plan->input);
    }

    public function testDeletePlanHasOnlyRemoveBranch(): void
    {
        $statement = new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: DomainResource::class, id: '1')]));
        $plan = new WritePlanner()->plan(resource: DomainResource::class, statements: [$statement]);

        self::assertEquals(self::getPlace(DomainResource::class, remove: true), $plan->input);
    }

    public function testNestedRouteGivesRouteParentNode(): void
    {
        $statements = new InsertDocumentParser()->parse(route: RoutePath::ofCollection(segments: [new RouteSegment(resource: DomainResource::class)]), document: [
            'data' => ['type' => 'domain', 'attributes' => ['domain_name' => 'r.test']],
        ]);
        $plan = new WritePlanner()->plan(
            resource: DomainResource::class,
            statements: $statements,
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: CertificateResource::class,
                        id: 7,
                    ),
                    new RouteSegment(
                        resource: DomainResource::class,
                    ),
                ],
            ),
        );

        // Родитель с его id из адреса и колонки связи
        self::assertEquals(
            new EntityRouteParentNode(
                links: [
                    new RouteLink(
                        resource: CertificateResource::class,
                        id: 7,
                        key: self::RELATION[0],
                        column: self::RELATION[1],
                    ),
                ],
            ),
            $plan->route,
        );
    }

    public function testNestedRouteNeedsOwnerSideRelationship(): void
    {
        $this->expectException(LogicException::class);
        new WritePlanner()->plan(
            resource: ProviderResource::class,
            statements: [],
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: CertificateResource::class,
                        id: 7,
                    ),
                    new RouteSegment(
                        resource: ProviderResource::class,
                    ),
                ],
            ),
        );
    }

    public function testInsertOfNotInsertableResourceFails(): void
    {
        $this->expectException(LogicException::class);
        new WritePlanner()->plan(resource: ProviderResource::class, statements: [
            new InsertOperation(
                resource: ProviderResource::class,
                identity: null,
                attributes: new AttributeValues(
                    values: [],
                ),
                references: new ReferenceValues(
                    values: [],
                ),
                relationships: [],
            ),
        ]);
    }

    /**
     * План `PATCH /certificates/1` над `CertificateWithDetailResource`.
     */
    private static function patch(array $data, array $included = []): WriteRootNode
    {
        $statement = new UpdateDocumentParser()->parse(
            document: ['data' => ['type' => 'certificate', 'id' => '1', ...$data], 'included' => $included],
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: CertificateWithDetailResource::class, id: '1')]),
        );

        return new WritePlanner()->plan(resource: CertificateWithDetailResource::class, statements: [$statement]);
    }

    /**
     * Место ресурса с ветвями названных операций.
     *
     * @param class-string<\Ggs\JsonApiEngine\AbstractResource> $resource
     */
    private static function getPlace(
        string $resource,
        bool $add = false,
        bool $update = false,
        bool $keep = false,
        bool $remove = false,
    ): WriteOperationNode {
        return new WriteOperationNode(
            resource: $resource,
            add: $add
                ? new InsertResourceNode(resource: $resource, input: new InsertPlanner()->getEntities(resource: $resource))
                : null,
            update: $update
                ? new UpdateResourceNode(resource: $resource, input: new UpdatePlanner()->getEntities(resource: $resource))
                : null,
            keep: $keep ? new KeepEntityNode(resource: $resource) : null,
            remove: $remove ? new DeleteEntityNode(resource: $resource) : null,
        );
    }
}
