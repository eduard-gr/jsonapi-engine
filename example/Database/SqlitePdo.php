<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Database;

use PDO;
use PDOStatement;

/**
 * Подключение к SQLite для локальных тестов и примеров: вырезает из запроса блокировку строк, которую SQLite не
 * понимает (`FOR UPDATE`, `FOR NO KEY UPDATE`, `FOR SHARE`, `FOR KEY SHARE`, с `OF …`, `NOWAIT`, `SKIP LOCKED`).
 * Остальной текст запроса не меняется.
 *
 * Зачем: целевая база библиотеки — PostgreSQL, и её запросы блокируют строки без оглядки на SQLite. Чтобы ради
 * тестовой базы не держать в коде библиотеки параметры «выключить блокировку», разницу скрывает это подключение:
 * тест создаёт `new SqlitePdo('sqlite::memory:')` вместо `new PDO(...)`.
 *
 * Ограничения: блокировка вырезается только в КОНЦЕ запроса (так её пишет pg_builder) — в подзапросе она останется,
 * и SQLite ответит ошибкой. Вырезанная блокировка ничего не проверяет: поведение при одновременных запросах на
 * SQLite не тестируется вовсе. Перехватываются `prepare()`, `query()` и `exec()`.
 */
final class SqlitePdo extends PDO
{
    private const string LOCKING = '/(\s+for\s+(no\s+key\s+update|key\s+share|update|share)'
        . '(\s+of\s+[\w".,\s]+?)?(\s+nowait|\s+skip\s+locked)?)+\s*;?\s*$/i';

    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::getUnlockedQuery(query: $query), $options);
    }

    #[\Override]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($fetchMode === null) {
            return parent::query(self::getUnlockedQuery(query: $query));
        }

        return parent::query(self::getUnlockedQuery(query: $query), $fetchMode, ...$fetchModeArgs);
    }

    #[\Override]
    public function exec(string $statement): int|false
    {
        return parent::exec(self::getUnlockedQuery(query: $statement));
    }

    /**
     * Запрос без блокировки строк в конце.
     */
    private static function getUnlockedQuery(string $query): string
    {
        return preg_replace(self::LOCKING, '', $query) ?? $query;
    }
}
