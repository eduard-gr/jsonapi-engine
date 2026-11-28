<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Executor\Write;

use PDOException;

/**
 * Запрос на запись нарушил внешний ключ базы. Пара к `WriteNotFoundException`: тоже ошибка выполнения, а не разбора —
 * существование цели связи парсер не проверяет, это знает только база. Превращается в ошибку JSON:API:
 *  - 404 — вставка или изменение сослались на ресурс, которого нет (связь по внешнему ключу `{type, id}` с
 *    несуществующим `id`); JSON:API требует 404 для запроса, который называет несуществующий связанный ресурс;
 *  - 409 — удаление (в том числе удаление неназванных детей при полной замене) упёрлось в строку, которая ещё
 *    ссылается на удаляемую, а каскада у этого ключа нет.
 *
 * Статус выбирается по виду запроса, а не по тексту ошибки базы: `DELETE` — 409, `INSERT` и `UPDATE` — 404 (движок
 * первичный ключ не меняет, так что `UPDATE` может нарушить только свою ссылку).
 *
 * Бросают `StatementRunner` и `InsertEntityWriter` — без ресурса: запрос знает только таблицу. `WriteOperationWriter`
 * добавляет тип и имя ресурса операции (`id` или `lid`) в `meta`; у удаления детей при полной замене
 * (`EntityReplaceWriter`) операции нет, и `meta` пуста. Какая именно связь нарушена, ошибка не говорит: SQLite имени
 * ключа не сообщает, а текст ошибки базы (имена таблиц и ключей) клиенту не отдаётся — он в `getPrevious()`.
 *
 * Узнаётся нарушение по SQLSTATE: `23503` (PostgreSQL, `foreign_key_violation`) и `23001` (`restrict_violation`); у
 * SQLite примера — `23000` с кодом 19 и текстом `FOREIGN KEY constraint failed`. Остальные ошибки базы
 * (`NOT NULL`, уникальность, тип значения) — по-прежнему исключения PDO как есть.
 *
 * Не покрывает: отложенный ключ (`DEFERRABLE INITIALLY DEFERRED`) — он срабатывает на `COMMIT` у вызывающего; запросы,
 * которые ресурс выполняет своим кодом (`InsertInterface`, `UpdateInterface`, `DeleteInterface`, чужой источник
 * данных). Часть запроса к моменту ошибки могла выполниться — откатить её должна транзакция вызывающего (в PostgreSQL
 * транзакция после ошибки и так прервана).
 */
final class WriteForeignKeyException extends \RuntimeException
{
    /**
     * @param string                $status   `404` — цели ссылки нет, `409` — на удаляемое ещё ссылаются
     * @param string|null           $type     JSON:API type ресурса операции; null — ресурс неизвестен
     * @param array<string, string> $identity имя ресурса для `meta`: `['id' => …]`, `['lid' => …]` или пусто
     */
    public function __construct(
        public readonly string $status,
        \Throwable $previous,
        public readonly ?string $type = null,
        public readonly array $identity = [],
    ) {
        parent::__construct(
            $status === '409'
                ? 'the resource is still referenced by another resource'
                : 'a related resource does not exist',
            0,
            $previous,
        );
    }

    /**
     * Ошибка базы → исключение записи; null — это не нарушение внешнего ключа (вызывающий бросает исходное).
     *
     * @param bool $is_delete запрос — `DELETE` (409), иначе `INSERT` или `UPDATE` (404)
     */
    public static function of(PDOException $exception, bool $is_delete): ?self
    {
        $state = (string) $exception->getCode();
        $is_sqlite_violation = $state === '23000'
            && ($exception->errorInfo[1] ?? null) === 19
            && str_contains($exception->getMessage(), 'FOREIGN KEY constraint failed');
        if ($state !== '23503' && $state !== '23001' && !$is_sqlite_violation) {
            return null;
        }

        return new self(
            status: $is_delete ? '409' : '404',
            previous: $exception,
        );
    }

    /**
     * Та же ошибка с ресурсом операции (`WriteOperationWriter`).
     *
     * @param array<string, string> $identity
     */
    public function withResource(string $type, array $identity): self
    {
        return new self(
            status: $this->status,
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
        $error = [
            'status' => $this->status,
            'title' => $this->status === '409' ? 'Conflict' : 'Related resource not found',
            'detail' => $this->getMessage(),
        ];
        if ($this->type !== null) {
            $error['meta'] = ['type' => $this->type, ...$this->identity];
        }

        return $error;
    }
}
