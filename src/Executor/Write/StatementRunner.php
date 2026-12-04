<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use Ggs\JsonApiEngine\Executor\Exception\WriteConstraintException;
use PDO;
use PDOException;
use sad_spirit\pg_builder\Delete;
use sad_spirit\pg_builder\SqlBuilderWalker;
use sad_spirit\pg_builder\Statement;

/**
 * Выполнение запроса pg_builder для исполнителей записи: общий шаг `UpdateEntityWriter`, `DeleteEntityWriter`,
 * `EntityReplaceWriter` и `EntityRouteParentWriter`.
 *
 * Поток: запрос pg_builder + именованные параметры → текст SQL → `prepare()`, `bindValue()` с типом по PHP (как в
 * `EntityScanReader`: `execute($array)` отправил бы `false` как `''`) → строки результата. Выполненный запрос с
 * результатом (или кодом SQLSTATE ошибки базы) пишется в `error_log()` (отладка). Значения параметров в лог не
 * попадают: это данные клиента (пароли, персональные данные), в тексте запроса от них только имена `:параметров`;
 * по той же причине у ошибки пишется код, а не текст — PostgreSQL повторяет в нём значения. Результат — строки
 * запроса: исполнители записи возвращают в них только ключи.
 *
 * Значения параметров — скаляры и `null`. Сам исполнитель тип не проверяет: массив `bindValue()` привёл бы к строке
 * `Array` с предупреждением PHP «Array to string conversion». Из документа клиента массив сюда не доходит —
 * нескалярное значение атрибута отклоняет `Parser\Write\WriteDocumentParser`; дойти он может из `deserialize()`
 * ресурса или из дерева, собранного руками. Строка в числовой колонке — ошибка PostgreSQL (SQLite примера запишет
 * её как есть).
 *
 * Нарушение ограничения базы — `WriteConstraintException`: внешний ключ — 409 у `DELETE` (на удаляемую строку ещё
 * ссылаются) и 404 у остальных запросов (цели ссылки нет), уникальность — 409, `NOT NULL` — 400. Остальные ошибки
 * базы (`CHECK`, тип значения) — исключения PDO как есть. TODO: `prepare()` на каждый вызов,
 * кеша подготовленных запросов нет.
 */
final class StatementRunner
{
    /**
     * @param array<string, mixed> $parameters имя параметра без двоеточия → значение
     * @return list<array<string, mixed>> строки результата (у DELETE/UPDATE без RETURNING — пусто)
     * @throws WriteConstraintException
     * @throws PDOException
     */
    public static function run(PDO $pdo, Statement $statement, array $parameters): array
    {
        $sql = (string) preg_replace(
            pattern: '/\s+/',
            replacement: ' ',
            subject: $statement->dispatch(new SqlBuilderWalker()),
        );
        $prepared = $pdo->prepare($sql);
        foreach ($parameters as $name => $value) {
            $type = PDO::PARAM_STR;
            if (is_int($value)) {
                $type = PDO::PARAM_INT;
            }
            if (is_bool($value)) {
                $type = PDO::PARAM_BOOL;
            }
            if ($value === null) {
                $type = PDO::PARAM_NULL;
            }
            $prepared->bindValue(':' . $name, $value, $type);
        }
        try {
            $prepared->execute();
        } catch (PDOException $exception) {
            // SQLSTATE, а не текст ошибки: PostgreSQL повторяет в тексте значения (`Key (name)=(…) already exists`)
            error_log("{$sql}\n    → SQLSTATE {$exception->getCode()}");

            throw WriteConstraintException::of(exception: $exception, is_delete: $statement instanceof Delete)
                ?? $exception;
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $prepared->columnCount() > 0 ? $prepared->fetchAll(PDO::FETCH_ASSOC) : [];
        $result = $prepared->columnCount() > 0 ? (string) json_encode($rows) : "{$prepared->rowCount()} rows";
        error_log("{$sql}\n    → {$result}");

        return $rows;
    }
}
