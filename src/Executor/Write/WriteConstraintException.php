<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use PDOException;

/**
 * Запрос на запись нарушил ограничение базы: внешний ключ, уникальность или `NOT NULL`. Пара к
 * `WriteNotFoundException`: тоже ошибка выполнения, а не разбора — существование цели связи и занятость уникального
 * значения знает только база. Превращается в ошибку JSON:API; вид ограничения — в `$constraint`:
 *  - `FOREIGN_KEY`, 404 — вставка или изменение сослались на ресурс, которого нет (связь по внешнему ключу
 *    `{type, id}` с несуществующим `id`); JSON:API требует 404 для запроса, который называет несуществующий
 *    связанный ресурс;
 *  - `FOREIGN_KEY`, 409 — удаление (в том числе удаление неназванных детей при полной замене) упёрлось в строку,
 *    которая ещё ссылается на удаляемую, а каскада у этого ключа нет;
 *  - `UNIQUE`, 409 — значение, уникальное в таблице, уже занято другой строкой (`domain_name` домена);
 *  - `NOT_NULL`, 400 — колонка без значения по умолчанию осталась без значения: клиент не прислал атрибут, который
 *    описание не объявило обязательным (`required`), или описание разрешило `null` (`nullable`), а колонка — нет.
 *
 * Статус внешнего ключа выбирается по виду запроса, а не по тексту ошибки базы: `DELETE` — 409, `INSERT` и `UPDATE` —
 * 404 (движок первичный ключ не меняет, так что `UPDATE` может нарушить только свою ссылку).
 *
 * Бросают `StatementRunner` и `InsertEntityWriter` — без ресурса: запрос знает только таблицу. `WriteOperationWriter`
 * добавляет тип и имя ресурса операции (`id` или `lid`) в `meta`; у удаления детей при полной замене
 * (`EntityReplaceWriter`) операции нет, и `meta` пуста. Какая именно связь или какой атрибут нарушили ограничение,
 * ошибка не говорит: SQLite имени ключа не сообщает, а текст ошибки базы (имена таблиц, колонок и ключей) клиенту не
 * отдаётся — он в `getPrevious()`.
 *
 * Узнаётся нарушение по SQLSTATE PostgreSQL: `23503` (`foreign_key_violation`) и `23001` (`restrict_violation`),
 * `23505` (`unique_violation`), `23502` (`not_null_violation`); у SQLite примера — `23000` с кодом 19 и началом
 * текста (`FOREIGN KEY constraint failed`, `UNIQUE constraint failed`, `NOT NULL constraint failed`). Остальные ошибки
 * базы (`CHECK`, тип или длина значения, взаимная блокировка) — по-прежнему исключения PDO как есть.
 *
 * Не покрывает: отложенное ограничение (`DEFERRABLE INITIALLY DEFERRED`) — оно срабатывает на `COMMIT` у вызывающего;
 * запросы, которые ресурс выполняет своим кодом (`InsertInterface`, `UpdateInterface`, `DeleteInterface`, чужой
 * источник данных). Часть запроса к моменту ошибки могла выполниться — откатить её должна транзакция вызывающего (в
 * PostgreSQL транзакция после ошибки и так прервана).
 */
final class WriteConstraintException extends \RuntimeException
{
    public const string FOREIGN_KEY = 'foreign-key';
    public const string UNIQUE = 'unique';
    public const string NOT_NULL = 'not-null';

    /**
     * @param string                $constraint вид ограничения: `FOREIGN_KEY`, `UNIQUE` или `NOT_NULL`
     * @param string                $status     `404`, `409` или `400` (см. докблок класса)
     * @param string|null           $type       JSON:API type ресурса операции; null — ресурс неизвестен
     * @param array<string, string> $identity   имя ресурса для `meta`: `['id' => …]`, `['lid' => …]` или пусто
     */
    public function __construct(
        public readonly string $constraint,
        public readonly string $status,
        string $detail,
        \Throwable $previous,
        public readonly ?string $type = null,
        public readonly array $identity = [],
    ) {
        parent::__construct($detail, 0, $previous);
    }

    /**
     * Ошибка базы → исключение записи; null — это не нарушение известного ограничения (вызывающий бросает исходное).
     *
     * @param bool $is_delete запрос — `DELETE`: нарушение внешнего ключа — 409, иначе (`INSERT`, `UPDATE`) — 404
     */
    public static function of(PDOException $exception, bool $is_delete): ?self
    {
        $constraint = self::getConstraint(exception: $exception);
        if ($constraint === null) {
            return null;
        }
        if ($constraint === self::UNIQUE) {
            return new self(
                constraint: $constraint,
                status: '409',
                detail: 'a resource with the same unique value already exists',
                previous: $exception,
            );
        }
        if ($constraint === self::NOT_NULL) {
            return new self(
                constraint: $constraint,
                status: '400',
                detail: 'a value that the resource can not be stored without is missing',
                previous: $exception,
            );
        }
        if ($is_delete) {
            return new self(
                constraint: $constraint,
                status: '409',
                detail: 'the resource is still referenced by another resource',
                previous: $exception,
            );
        }

        return new self(
            constraint: $constraint,
            status: '404',
            detail: 'a related resource does not exist',
            previous: $exception,
        );
    }

    /**
     * Вид нарушенного ограничения по ошибке базы; null — ошибка другая.
     */
    private static function getConstraint(PDOException $exception): ?string
    {
        $state = (string) $exception->getCode();
        if ($state === '23503' || $state === '23001') {
            return self::FOREIGN_KEY;
        }
        if ($state === '23505') {
            return self::UNIQUE;
        }
        if ($state === '23502') {
            return self::NOT_NULL;
        }
        // SQLite: один SQLSTATE и один код на все ограничения, вид — только в тексте
        if ($state !== '23000' || ($exception->errorInfo[1] ?? null) !== 19) {
            return null;
        }
        $message = $exception->getMessage();
        if (str_contains($message, 'FOREIGN KEY constraint failed')) {
            return self::FOREIGN_KEY;
        }
        if (str_contains($message, 'UNIQUE constraint failed')) {
            return self::UNIQUE;
        }
        if (str_contains($message, 'NOT NULL constraint failed')) {
            return self::NOT_NULL;
        }

        return null;
    }

    /**
     * Та же ошибка с ресурсом операции (`WriteOperationWriter`).
     *
     * @param array<string, string> $identity
     */
    public function withResource(string $type, array $identity): self
    {
        return new self(
            constraint: $this->constraint,
            status: $this->status,
            detail: $this->getMessage(),
            previous: $this->getPrevious() ?? $this,
            type: $type,
            identity: $identity,
        );
    }

    /**
     * @return array{status: string, title: string, detail: string, meta?: array<string, string>}
     */
    public function toError(): array
    {
        $title = 'Conflict';
        if ($this->status === '404') {
            $title = 'Related resource not found';
        }
        if ($this->status === '400') {
            $title = 'Missing value';
        }
        $error = ['status' => $this->status, 'title' => $title, 'detail' => $this->getMessage()];
        if ($this->type !== null) {
            $error['meta'] = ['type' => $this->type, ...$this->identity];
        }

        return $error;
    }
}
