<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Database;

use PDO;

/**
 * Подключение к базе для фикстуры, которая пишет себя через `MainTableWriter`: объект ресурса создаётся с ним
 * (`new XResource(pdo: $pdo)`). Ресурс, который только читают, можно создать без подключения — запись тогда
 * `LogicException`.
 */
trait WithConnection
{
    public function __construct(
        private ?PDO $pdo = null,
    ) {}
}
