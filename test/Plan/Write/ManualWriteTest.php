<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Example\Entity\DomainsEntity;
use Ggs\JsonApiEngine\Executor\Delete\ManualDeleteResourceWriter;
use Ggs\JsonApiEngine\Executor\Exception\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Update\ManualUpdateResourceWriter;
use Ggs\JsonApiEngine\Executor\Write\EntityManualReplaceJoinWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Parser\Delete\DeleteDocumentParser;
use Ggs\JsonApiEngine\Parser\Insert\InsertDocumentParser;
use Ggs\JsonApiEngine\Parser\Update\UpdateDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Delete\ManualDeleteResourceNode;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Write\EntityManualReplaceJoinNode;
use Ggs\JsonApiEngine\Plan\Write\EntityRouteParentNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Plan\Write\WriteRootNode;
use Ggs\JsonApiEngine\Route\RoutePath;
use Ggs\JsonApiEngine\Route\RouteSegment;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfDeletingDomainResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfDeletingWithoutDeleteResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfDomainedCertificateResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfNotedCertificateResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfRoutedCertificateResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfUpdatingWithoutPatchResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfWritingDomainResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfWritingNoteResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\WritableNotesSource;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../example/db/connection.php';

/**
 * Изменение и удаление методом ресурса (`Resource\UpdateInterface`, `Resource\DeleteInterface`) через весь конвейер:
 * `WritePlanner` ставит в ветви `update` и `remove` листы `ManualUpdateResourceNode` и `ManualDeleteResourceNode`,
 * `WriterBuilder` отображает их в исполнителей с объектом ресурса из контейнера; пустые ключи метода — 404; дети
 * под обычным родителем получают колонку связи; полная замена связи на ресурс с `DeleteInterface` — узел
 * `EntityManualReplaceNode`: неназванных детей удаляет метод ресурса, по одному (над чужим источником — отказ);
 * вложенный маршрут — колонка связи с id родителя доходит до методов, а без родителя метод не вызывается;
 * интерфейс без своего бита в `getMethods()` — ошибка `AbstractResource::validate()`.
 * Вставка методом ресурса — `ManualInsertTest`.
 */
final class ManualWriteTest extends TestCase
{
    public function testPlannerPutsManualNodes(): void
    {
        $update = self::getPlace(statements: [self::getUpdate(id: '1')])->update;
        self::assertInstanceOf(ManualUpdateResourceNode::class, $update);
        self::assertSame(SelfWritingNoteResource::class, $update->resource);

        $remove = self::getPlace(statements: [self::getDelete(id: '1')])->remove;
        self::assertInstanceOf(ManualDeleteResourceNode::class, $remove);
        self::assertSame(SelfWritingNoteResource::class, $remove->resource);
    }

    public function testBuilderRunsUpdateAndDeleteOfTheResource(): void
    {
        $note = new SelfWritingNoteResource();

        $writer = self::getWriter(note: $note, resource: SelfWritingNoteResource::class, statements: [self::getUpdate(id: '1')]);
        self::assertStringContainsString(
            (string) json_encode(ManualUpdateResourceWriter::class),
            (string) json_encode($writer->explain()),
        );
        self::assertSame([[WritableNotesSource::ID => 1]], $writer->execute());
        self::assertSame('changed', $note->rows[1][WritableNotesSource::TEXT]);

        $writer = self::getWriter(note: $note, resource: SelfWritingNoteResource::class, statements: [self::getDelete(id: '2')]);
        self::assertStringContainsString(
            (string) json_encode(ManualDeleteResourceWriter::class),
            (string) json_encode($writer->explain()),
        );
        self::assertSame([[WritableNotesSource::ID => 2]], $writer->execute());
        self::assertArrayNotHasKey(2, $note->rows);

        self::assertSame(
            [['method' => 'update', 'link' => []], ['method' => 'delete', 'link' => []]],
            $note->calls,
        );
    }

    public function testEmptyKeysOfTheMethodAreNotFound(): void
    {
        $writer = self::getWriter(
            note: new SelfWritingNoteResource(),
            resource: SelfWritingNoteResource::class,
            statements: [self::getUpdate(id: '99')],
        );

        $this->expectException(WriteNotFoundException::class);
        $writer->execute();
    }

    public function testFullReplacementDeletesUnnamedChildrenWithTheMethod(): void
    {
        $pdo = getPDO();
        // Домены сертификата 1 — 1, 2, 3, …; назван только первый
        $ids = self::getDomainIds(pdo: $pdo);
        self::assertGreaterThanOrEqual(3, \count($ids));
        $domain = new SelfDeletingDomainResource(
            pdo: $pdo,
        );
        $statements = [self::getDomainsReplacement(domains: [['type' => 'domain', 'id' => (string) $ids[0]]])];

        // Один узел связи; названный домен только оставлен, но место детей есть: в него уйдут операции удаления,
        // которые создаёт исполнитель, — у места одна ветвь remove с методом ресурса
        $plan = new WritePlanner()->plan(resource: SelfDomainedCertificateResource::class, statements: $statements);
        self::assertInstanceOf(EntityManualReplaceJoinNode::class, $plan->input);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input->child);
        self::assertInstanceOf(ManualDeleteResourceNode::class, $plan->input->child->remove);
        self::assertNull($plan->input->child->keep);

        $writer = self::getDomainsWriter(pdo: $pdo, domain: $domain, plan: $plan, statements: $statements);
        self::assertStringContainsString(
            (string) json_encode(EntityManualReplaceJoinWriter::class),
            (string) json_encode($writer->explain()),
        );

        $pdo->beginTransaction();
        try {
            $writer->execute();
            // Метод вызван на каждого неназванного ребёнка, по возрастанию id, с колонкой связи владельца
            self::assertSame(
                array_map(
                    static fn(int $id): array => ['id' => $id, 'link' => [DomainsEntity::CERTIFICATE_ID => 1]],
                    \array_slice($ids, 1),
                ),
                $domain->calls,
            );
            // Остался только названный домен
            self::assertSame([$ids[0]], self::getDomainIds(pdo: $pdo));
        } finally {
            $pdo->rollBack();
        }
    }

    /**
     * Пустые ключи от `delete()` при замене связи — ошибка, как при любом удалении: ребёнка прочитал и заблокировал
     * сам узел связи, метод по контракту обязан вернуть его первичный ключ.
     */
    public function testEmptyKeysOfDeleteDuringReplacementAreNotFound(): void
    {
        $pdo = getPDO();
        $ids = self::getDomainIds(pdo: $pdo);
        // Третий домен метод считает уже удалённым и возвращает пусто
        $domain = new SelfDeletingDomainResource(
            pdo: $pdo,
            absent: [$ids[2]],
        );
        $statements = [self::getDomainsReplacement(domains: [['type' => 'domain', 'id' => (string) $ids[0]]])];
        $plan = new WritePlanner()->plan(resource: SelfDomainedCertificateResource::class, statements: $statements);

        $pdo->beginTransaction();
        try {
            self::getDomainsWriter(pdo: $pdo, domain: $domain, plan: $plan, statements: $statements)->execute();
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame(['type' => 'domain', 'id' => (string) $ids[2]], $exception->toError()['meta']);
        } finally {
            $pdo->rollBack();
        }
    }

    /**
     * Названный ребёнок, которого нет среди детей владельца, — 404 до первого вызова метода ресурса.
     */
    public function testForeignListedChildIsRejectedBeforeAnyDelete(): void
    {
        $pdo = getPDO();
        $domain = new SelfDeletingDomainResource(
            pdo: $pdo,
        );
        // Домен 4 принадлежит сертификату 2
        $statements = [self::getDomainsReplacement(domains: [['type' => 'domain', 'id' => '4']])];
        $plan = new WritePlanner()->plan(resource: SelfDomainedCertificateResource::class, statements: $statements);

        $pdo->beginTransaction();
        try {
            self::getDomainsWriter(pdo: $pdo, domain: $domain, plan: $plan, statements: $statements)->execute();
            self::fail('WriteNotFoundException expected');
        } catch (WriteNotFoundException $exception) {
            self::assertSame(['type' => 'domain', 'id' => '4'], $exception->toError()['meta']);
            self::assertSame([], $domain->calls);
        } finally {
            $pdo->rollBack();
        }
    }

    public function testReplacementByEmptyDeletesAllChildrenWithTheMethod(): void
    {
        $pdo = getPDO();
        $ids = self::getDomainIds(pdo: $pdo);
        $domain = new SelfDeletingDomainResource(
            pdo: $pdo,
        );
        $statements = [self::getDomainsReplacement(domains: [])];

        // Пустой список: детей в документе нет, но место детей с ветвью remove есть — удаляет метод ресурса
        $plan = new WritePlanner()->plan(resource: SelfDomainedCertificateResource::class, statements: $statements);
        self::assertInstanceOf(EntityManualReplaceJoinNode::class, $plan->input);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input->child);
        self::assertInstanceOf(ManualDeleteResourceNode::class, $plan->input->child->remove);

        $pdo->beginTransaction();
        try {
            self::getDomainsWriter(pdo: $pdo, domain: $domain, plan: $plan, statements: $statements)->execute();
            self::assertSame($ids, array_column($domain->calls, 'id'));
            self::assertSame([], self::getDomainIds(pdo: $pdo));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testFullReplacementOfChildrenInForeignDataIsStillRejected(): void
    {
        // Детей владельца находит SQL по таблице: у ребёнка над чужим источником это невозможно и со своим delete().
        // Список связи у существующего владельца — всегда её полный состав, поэтому детей над чужим источником через
        // владельца, который уже есть в базе, записать нельзя вовсе (ни добавить, ни изменить, ни удалить)
        $statements = [self::getParentUpdate(notes: [['type' => 'note', 'id' => '1']], included: [])];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('full replacement of children kept in a foreign data source');
        new WritePlanner()->plan(resource: SelfNotedCertificateResource::class, statements: $statements);
    }

    public function testNestedRouteGivesTheLinkToTheMethods(): void
    {
        $domain = new SelfWritingDomainResource();

        // POST /certificates/1/domains
        $statements = new InsertDocumentParser()->parse(
            route: RoutePath::ofCollection(segments: [new RouteSegment(resource: SelfWritingDomainResource::class)]),
            document: ['data' => ['type' => 'domain', 'attributes' => ['domain_name' => 'new.example.org']]],
        );
        $plan = self::getRoutePlan(statements: $statements, certificate_id: 1);
        self::assertInstanceOf(EntityRouteParentNode::class, $plan->route);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input);
        self::assertInstanceOf(ManualInsertResourceNode::class, $plan->input->add);
        self::assertSame(
            [[DomainsEntity::ID => SelfWritingDomainResource::NEW_ID]],
            self::getRouteWriter(domain: $domain, plan: $plan, statements: $statements)->execute(),
        );

        // PATCH /certificates/1/domains/5
        $statements = [new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfWritingDomainResource::class, id: '5')]),
            document: ['data' => ['type' => 'domain', 'id' => '5', 'attributes' => ['domain_name' => 'renamed.example.org']]],
        )];
        $plan = self::getRoutePlan(statements: $statements, certificate_id: 1);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input);
        self::assertInstanceOf(ManualUpdateResourceNode::class, $plan->input->update);
        self::assertSame(
            [[DomainsEntity::ID => 5]],
            self::getRouteWriter(domain: $domain, plan: $plan, statements: $statements)->execute(),
        );

        // DELETE /certificates/1/domains/5
        $statements = [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfWritingDomainResource::class, id: '5')]))];
        $plan = self::getRoutePlan(statements: $statements, certificate_id: 1);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input);
        self::assertInstanceOf(ManualDeleteResourceNode::class, $plan->input->remove);
        self::assertSame(
            [[DomainsEntity::ID => 5]],
            self::getRouteWriter(domain: $domain, plan: $plan, statements: $statements)->execute(),
        );

        // Каждый метод получил колонку связи с id родителя из маршрута
        $link = [DomainsEntity::CERTIFICATE_ID => 1];
        self::assertSame(
            [
                ['method' => 'insert', 'link' => $link],
                ['method' => 'update', 'link' => $link],
                ['method' => 'delete', 'link' => $link],
            ],
            $domain->calls,
        );
    }

    public function testMissingRouteParentIsNotFoundBeforeTheMethod(): void
    {
        $domain = new SelfWritingDomainResource();
        $statements = [new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfWritingDomainResource::class, id: '5')]))];
        $writer = self::getRouteWriter(
            domain: $domain,
            plan: self::getRoutePlan(statements: $statements, certificate_id: 999_999),
            statements: $statements,
        );

        try {
            $writer->execute();
            self::fail('a missing route parent must be a 404');
        } catch (WriteNotFoundException) {
            // Сертификата нет: до метода ресурса дело не дошло
            self::assertSame([], $domain->calls);
        }
    }

    public function testFixturesAreValid(): void
    {
        SelfWritingNoteResource::validate();
        SelfNotedCertificateResource::validate();
        SelfDeletingDomainResource::validate();
        SelfDomainedCertificateResource::validate();
        SelfWritingDomainResource::validate();
        SelfRoutedCertificateResource::validate();
        $this->addToAssertionCount(1);
    }

    /**
     * Интерфейс своей записи без разрешённого метода: метод ресурса есть, а парсер до него не допустит.
     *
     * @param class-string<AbstractResource> $resource
     */
    #[DataProvider('getResourcesWithoutMethodBit')]
    public function testInterfaceRequiresItsMethodBit(string $resource, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $resource::validate();
    }

    /**
     * @return array<string, array{class-string<AbstractResource>, string}>
     */
    public static function getResourcesWithoutMethodBit(): array
    {
        return [
            'UpdateInterface without PATCH' => [
                SelfUpdatingWithoutPatchResource::class,
                'UpdateInterface requires UPDATE in getMethods()',
            ],
            'DeleteInterface without DELETE' => [
                SelfDeletingWithoutDeleteResource::class,
                'DeleteInterface requires DELETE in getMethods()',
            ],
        ];
    }

    private static function getUpdate(string $id): WriteOperation
    {
        return new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfWritingNoteResource::class, id: $id)]),
            document: ['data' => ['type' => 'note', 'id' => $id, 'attributes' => ['text' => 'changed']]],
        );
    }

    private static function getDelete(string $id): WriteOperation
    {
        return new DeleteDocumentParser()->parse(route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfWritingNoteResource::class, id: $id)]));
    }

    /**
     * PATCH /certificates/1 со связью `notes`.
     *
     * @param list<array<string, mixed>> $notes
     * @param list<array<string, mixed>> $included
     */
    private static function getParentUpdate(array $notes, array $included): WriteOperation
    {
        return new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfNotedCertificateResource::class, id: '1')]),
            document: [
                'data' => [
                    'type' => 'certificate',
                    'id' => '1',
                    'relationships' => ['notes' => ['data' => $notes]],
                ],
                'included' => $included,
            ],
        );
    }

    /**
     * План вложенного маршрута `/certificates/{id}/domains…`.
     *
     * @param list<WriteOperation> $statements
     */
    private static function getRoutePlan(array $statements, int $certificate_id): WriteRootNode
    {
        return new WritePlanner()->plan(
            resource: SelfWritingDomainResource::class,
            statements: $statements,
            route: RoutePath::ofCollection(
                segments: [
                    new RouteSegment(
                        resource: SelfRoutedCertificateResource::class,
                        id: $certificate_id,
                    ),
                    new RouteSegment(
                        resource: SelfWritingDomainResource::class,
                    ),
                ],
            ),
        );
    }

    /**
     * @param list<WriteOperation> $statements
     */
    private static function getRouteWriter(
        SelfWritingDomainResource $domain,
        WriteRootNode $plan,
        array $statements,
    ): WriteRootWriter {
        return new WriterBuilder(
            pdo: getPDO(),
            lock: false,
            container: new ArrayContainer(
                services: [$domain],
            ),
        )->getRoot(plan: $plan, statements: $statements);
    }

    /**
     * PATCH /certificates/1 со списком связи `domains` — её полным составом.
     *
     * @param list<array<string, mixed>> $domains
     */
    private static function getDomainsReplacement(array $domains): WriteOperation
    {
        return new UpdateDocumentParser()->parse(
            route: RoutePath::ofResource(segments: [RouteSegment::ofAddress(resource: SelfDomainedCertificateResource::class, id: '1')]),
            document: [
                'data' => [
                    'type' => 'certificate',
                    'id' => '1',
                    'relationships' => ['domains' => ['data' => $domains]],
                ],
            ],
        );
    }

    /**
     * @param list<WriteOperation> $statements
     */
    private static function getDomainsWriter(
        PDO $pdo,
        SelfDeletingDomainResource $domain,
        WriteRootNode $plan,
        array $statements,
    ): WriteRootWriter {
        return new WriterBuilder(
            pdo: $pdo,
            lock: false,
            container: new ArrayContainer(
                services: [
                    $domain,
                    new SelfDomainedCertificateResource(),
                ],
            ),
        )->getRoot(plan: $plan, statements: $statements);
    }

    /**
     * id доменов сертификата 1 в базе примера, по возрастанию.
     *
     * @return list<int>
     */
    private static function getDomainIds(PDO $pdo): array
    {
        return array_map(
            intval(...),
            $pdo->query('select id from domains where certificate_id = 1 order by id')->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    /**
     * @param list<WriteOperation> $statements
     */
    private static function getPlace(array $statements): WriteOperationNode
    {
        $place = new WritePlanner()->plan(resource: SelfWritingNoteResource::class, statements: $statements)->input;
        self::assertInstanceOf(WriteOperationNode::class, $place);

        return $place;
    }

    /**
     * @param class-string<AbstractResource> $resource
     * @param list<WriteOperation>   $statements
     */
    private static function getWriter(SelfWritingNoteResource $note, string $resource, array $statements): WriteRootWriter
    {
        return new WriterBuilder(
            pdo: getPDO(),
            lock: false,
            container: new ArrayContainer(
                services: [
                    $note,
                    new SelfNotedCertificateResource(),
                ],
            ),
        )->getRoot(
            plan: new WritePlanner()->plan(resource: $resource, statements: $statements),
            statements: $statements,
        );
    }
}
