<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Test\ReplaceJoin\Fixture;

use PDOStatement;

/**
 * Запрос, который записывает свой текст при выполнении: тест считает, какие запросы ушли в базу и сколько их.
 * Подключается через `PDO::ATTR_STATEMENT_CLASS`.
 */
final class RecordedStatement extends PDOStatement
{
    /** @var list<string> тексты выполненных запросов по порядку */
    public static array $queries = [];

    protected function __construct() {}

    #[\Override]
    public function execute(?array $params = null): bool
    {
        self::$queries[] = $this->queryString;

        return parent::execute($params);
    }
}
