<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Select\Fixture;

use Ggs\JsonApiEngine\Operator;
use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Resource\ResourceAttribute;

/**
 * `note` над чужим источником `ForeignNotesSource`.
 */
#[ResourceAttribute('id', column: ForeignNotesSource::ID)]
#[ResourceAttribute('text', column: ForeignNotesSource::TEXT, filter: [Operator::Eq], sort: true)]
final class ForeignNoteResource extends AbstractResource
{
    #[\Override]
    public static function getType(): string
    {
        return 'note';
    }

    #[\Override]
    public static function getMethods(): int
    {
        return 0;
    }

    public static function getModel(): string
    {
        return ForeignNotesSource::class;
    }
}
