<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Parser\Write\DeleteOperation;
use Ggs\JsonApiEngine\Parser\Write\InsertOperation;
use Ggs\JsonApiEngine\Parser\Write\UpdateOperation;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\DeleteInterface;
use Ggs\JsonApiEngine\Resource\InsertInterface;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;
use Ggs\JsonApiEngine\Resource\UpdateInterface;

/**
 * `note` для ManualWriteTest: ресурс пишет себя сам во всех трёх операциях (`InsertInterface`, `UpdateInterface`,
 * `DeleteInterface`). Строки лежат в памяти фикстуры (`$rows`: id → строка), вызовы запоминаются в `$calls` — только
 * ради проверок теста; настоящий ресурс состояния между вызовами не хранит. Источник модели (`WritableNotesSource`)
 * при записи не вызывается.
 *
 * Принадлежность родителю проверяют сами методы: строка должна совпасть по всем колонкам `$link`, иначе её «нет».
 */
#[ResourceAttribute('id', column: WritableNotesSource::ID)]
#[ResourceAttribute('text', column: WritableNotesSource::TEXT)]
final class SelfWritingNoteResource extends AbstractResource implements InsertInterface, UpdateInterface, DeleteInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [
        1 => [WritableNotesSource::ID => 1, WritableNotesSource::CERTIFICATE_ID => 1, WritableNotesSource::TEXT => 'first'],
        2 => [WritableNotesSource::ID => 2, WritableNotesSource::CERTIFICATE_ID => 2, WritableNotesSource::TEXT => 'second'],
    ];

    /** @var list<array{method: string, link: array<string, mixed>}> */
    public array $calls = [];

    #[\Override]
    public static function getType(): string
    {
        return 'note';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return self::INSERT | self::UPDATE | self::DELETE;
    }

    public static function getModel(): string
    {
        return WritableNotesSource::class;
    }

    #[\Override]
    public function insert(InsertOperation $operation, array $link): array
    {
        $this->calls[] = ['method' => 'insert', 'link' => $link];
        $id = max(array_keys($this->rows)) + 1;
        $this->rows[$id] = [
            WritableNotesSource::ID => $id,
            WritableNotesSource::CERTIFICATE_ID => $link[WritableNotesSource::CERTIFICATE_ID] ?? null,
            WritableNotesSource::TEXT => $operation->attributes->has('text') ? $operation->attributes->getValue('text') : '',
        ];

        return [WritableNotesSource::ID => $id];
    }

    #[\Override]
    public function update(UpdateOperation $operation, array $link): array
    {
        $this->calls[] = ['method' => 'update', 'link' => $link];
        $id = $operation->identity->id;
        if (!$this->isOwned(id: $id, link: $link)) {
            return [];
        }
        if ($operation->attributes->has('text')) {
            $this->rows[$id][WritableNotesSource::TEXT] = $operation->attributes->getValue('text');
        }

        return [WritableNotesSource::ID => $id];
    }

    #[\Override]
    public function delete(DeleteOperation $operation, array $link): array
    {
        $this->calls[] = ['method' => 'delete', 'link' => $link];
        $id = $operation->identity->id;
        if (!$this->isOwned(id: $id, link: $link)) {
            return [];
        }
        unset($this->rows[$id]);

        return [WritableNotesSource::ID => $id];
    }

    /**
     * @param array<string, mixed> $link
     */
    private function isOwned(int $id, array $link): bool
    {
        if (!isset($this->rows[$id])) {
            return false;
        }

        return array_all($link, fn(mixed $value, string $column): bool => $this->rows[$id][$column] === $value);
    }
}
