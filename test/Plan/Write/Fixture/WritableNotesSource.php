<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\Plan\Write\Fixture;

use Ggs\JsonApiEngine\Model\EntityAttribute;
use Ggs\JsonApiEngine\Model\ForeignDataSource;

/**
 * Чужой источник заметок (описание колонок) для тестов записи ресурса над чужим источником: сам источник ничего не
 * пишет — ресурс над ним (`SelfWritingNoteResource`) пишет себя своими методами.
 */
final class WritableNotesSource extends ForeignDataSource
{
    #[EntityAttribute(type: self::INT, constraint: self::PRIMARY)]
    public const string ID = 'id';

    #[EntityAttribute(type: self::INT, nullable: true)]
    public const string CERTIFICATE_ID = 'certificate_id';

    #[EntityAttribute(type: self::STRING)]
    public const string TEXT = 'text';
}
