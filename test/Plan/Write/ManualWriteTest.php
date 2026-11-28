<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write;

use Ggs\JsonApiEngine\Example\Container\ArrayContainer;
use Ggs\JsonApiEngine\Executor\Delete\ManualDeleteResourceWriter;
use Ggs\JsonApiEngine\Executor\Update\ManualUpdateResourceWriter;
use Ggs\JsonApiEngine\Executor\Write\WriteNotFoundException;
use Ggs\JsonApiEngine\Executor\Write\WriteRootWriter;
use Ggs\JsonApiEngine\Executor\Write\WriterBuilder;
use Ggs\JsonApiEngine\Parser\Write\WriteDocumentParser;
use Ggs\JsonApiEngine\Parser\Write\WriteOperation;
use Ggs\JsonApiEngine\Plan\Delete\ManualDeleteResourceNode;
use Ggs\JsonApiEngine\Plan\Insert\ManualInsertResourceNode;
use Ggs\JsonApiEngine\Plan\Update\ManualUpdateResourceNode;
use Ggs\JsonApiEngine\Plan\Write\WriteJoinNode;
use Ggs\JsonApiEngine\Plan\Write\WriteOperationNode;
use Ggs\JsonApiEngine\Plan\Write\WritePlanner;
use Ggs\JsonApiEngine\Resource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfDeletingWithoutDeleteResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfNotedCertificateResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfUpdatingWithoutPatchResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\SelfWritingNoteResource;
use Ggs\JsonApiEngine\Test\Plan\Write\Fixture\WritableNotesSource;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../example/db/connection.php';

/**
 * Изменение и удаление методом ресурса (`Resource\UpdateInterface`, `Resource\DeleteInterface`) через весь конвейер:
 * `WritePlanner` ставит в ветви `update` и `remove` листы `ManualUpdateResourceNode` и `ManualDeleteResourceNode`,
 * `WriterBuilder` отображает их в исполнителей с объектом ресурса из контейнера; пустые ключи метода — 404; дети
 * под обычным родителем получают колонку связи; полная замена связи на ресурс с `DeleteInterface` не планируется;
 * интерфейс без своего бита в `METHODS` — ошибка `Resource::validate()`.
 * Вставка методом ресурса — `ManualInsertTest`.
 */
final class ManualWriteTest extends TestCase
{
    public function testPlannerPutsManualNodes(): void
    {
        $update = self::getPlace(roots: [self::getUpdate(id: '1')])->update;
        self::assertInstanceOf(ManualUpdateResourceNode::class, $update);
        self::assertSame(SelfWritingNoteResource::class, $update->resource);

        $remove = self::getPlace(roots: [self::getDelete(id: '1')])->remove;
        self::assertInstanceOf(ManualDeleteResourceNode::class, $remove);
        self::assertSame(SelfWritingNoteResource::class, $remove->resource);
    }

    public function testBuilderRunsUpdateAndDeleteOfTheResource(): void
    {
        $note = new SelfWritingNoteResource();

        $writer = self::getWriter(note: $note, resource: SelfWritingNoteResource::class, roots: [self::getUpdate(id: '1')]);
        self::assertStringContainsString(
            (string) json_encode(ManualUpdateResourceWriter::class),
            (string) json_encode($writer->explain()),
        );
        self::assertSame([[WritableNotesSource::ID => 1]], $writer->execute());
        self::assertSame('changed', $note->rows[1][WritableNotesSource::TEXT]);

        $writer = self::getWriter(note: $note, resource: SelfWritingNoteResource::class, roots: [self::getDelete(id: '2')]);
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
            roots: [self::getUpdate(id: '99')],
        );

        $this->expectException(WriteNotFoundException::class);
        $writer->execute();
    }

    public function testChildrenUnderEntityParentGetTheLink(): void
    {
        // Родителя (сертификат 1) ищет движок и пишет запрос в error_log(): PHPUnit перехватывает его и не печатает
        $this->expectErrorLog();
        $note = new SelfWritingNoteResource();
        $roots = [self::getParentUpdate(notes: [
            ['type' => 'note', 'id' => '1', 'meta' => ['op' => 'update']],
            ['type' => 'note', 'lid' => 'n1', 'meta' => ['op' => 'add']],
        ], included: [
            ['type' => 'note', 'id' => '1', 'attributes' => ['text' => 'changed']],
            ['type' => 'note', 'lid' => 'n1', 'attributes' => ['text' => 'new']],
        ])];

        $plan = new WritePlanner()->plan(resource: SelfNotedCertificateResource::class, roots: $roots);
        self::assertInstanceOf(WriteJoinNode::class, $plan->input);
        self::assertInstanceOf(WriteOperationNode::class, $plan->input->child);
        self::assertInstanceOf(ManualInsertResourceNode::class, $plan->input->child->add);
        self::assertInstanceOf(ManualUpdateResourceNode::class, $plan->input->child->update);

        self::getWriter(note: $note, resource: SelfNotedCertificateResource::class, roots: $roots)->execute();

        $link = [WritableNotesSource::CERTIFICATE_ID => 1];
        self::assertSame(
            [['method' => 'update', 'link' => $link], ['method' => 'insert', 'link' => $link]],
            $note->calls,
        );
        self::assertSame('changed', $note->rows[1][WritableNotesSource::TEXT]);
        self::assertSame(
            [WritableNotesSource::ID => 3, WritableNotesSource::CERTIFICATE_ID => 1, WritableNotesSource::TEXT => 'new'],
            $note->rows[3],
        );
    }

    public function testChildOfAnotherParentIsNotFound(): void
    {
        // Родителя (сертификат 1) ищет движок и пишет запрос в error_log(): PHPUnit перехватывает его и не печатает
        $this->expectErrorLog();
        // Заметка 2 принадлежит сертификату 2: метод ресурса сам сверяет колонку связи и возвращает пусто
        $roots = [self::getParentUpdate(notes: [
            ['type' => 'note', 'id' => '2', 'meta' => ['op' => 'remove']],
        ], included: [])];
        $note = new SelfWritingNoteResource();
        $writer = self::getWriter(note: $note, resource: SelfNotedCertificateResource::class, roots: $roots);

        try {
            $writer->execute();
            self::fail('a child of another parent must not be found');
        } catch (WriteNotFoundException) {
            self::assertArrayHasKey(2, $note->rows);
        }
    }

    public function testFullReplacementOfSelfDeletingChildrenIsRejected(): void
    {
        $roots = [self::getParentUpdate(notes: [['type' => 'note', 'id' => '1']], included: [])];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('full replacement of children that delete themselves');
        new WritePlanner()->plan(resource: SelfNotedCertificateResource::class, roots: $roots);
    }

    public function testFixturesAreValid(): void
    {
        SelfWritingNoteResource::validate();
        SelfNotedCertificateResource::validate();
        $this->addToAssertionCount(1);
    }

    /**
     * Интерфейс своей записи без разрешённого метода: метод ресурса есть, а парсер до него не допустит.
     *
     * @param class-string<Resource> $resource
     */
    #[DataProvider('getResourcesWithoutMethodBit')]
    public function testInterfaceRequiresItsMethodBit(string $resource, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $resource::validate();
    }

    /**
     * @return array<string, array{class-string<Resource>, string}>
     */
    public static function getResourcesWithoutMethodBit(): array
    {
        return [
            'UpdateInterface without PATCH' => [
                SelfUpdatingWithoutPatchResource::class,
                'UpdateInterface requires PATCH in METHODS',
            ],
            'DeleteInterface without DELETE' => [
                SelfDeletingWithoutDeleteResource::class,
                'DeleteInterface requires DELETE in METHODS',
            ],
        ];
    }

    private static function getUpdate(string $id): WriteOperation
    {
        return new WriteDocumentParser()->update(
            resource: SelfWritingNoteResource::class,
            id: $id,
            document: ['data' => ['type' => 'note', 'id' => $id, 'attributes' => ['text' => 'changed']]],
        );
    }

    private static function getDelete(string $id): WriteOperation
    {
        return new WriteDocumentParser()->delete(resource: SelfWritingNoteResource::class, id: $id);
    }

    /**
     * PATCH /certificates/1 со связью `notes`.
     *
     * @param list<array<string, mixed>> $notes
     * @param list<array<string, mixed>> $included
     */
    private static function getParentUpdate(array $notes, array $included): WriteOperation
    {
        return new WriteDocumentParser()->update(
            resource: SelfNotedCertificateResource::class,
            id: '1',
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
     * @param list<WriteOperation> $roots
     */
    private static function getPlace(array $roots): WriteOperationNode
    {
        $place = new WritePlanner()->plan(resource: SelfWritingNoteResource::class, roots: $roots)->input;
        self::assertInstanceOf(WriteOperationNode::class, $place);

        return $place;
    }

    /**
     * @param class-string<Resource> $resource
     * @param list<WriteOperation>   $roots
     */
    private static function getWriter(SelfWritingNoteResource $note, string $resource, array $roots): WriteRootWriter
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
            plan: new WritePlanner()->plan(resource: $resource, roots: $roots),
            data: $roots,
        );
    }
}
