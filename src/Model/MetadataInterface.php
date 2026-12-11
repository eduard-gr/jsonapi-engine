<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Model;

/**
 * Значения метаданных, общие для источников и описаний поверх них: типы, ограничения и режимы.
 *
 * `DataSource` реализует интерфейс (с ним — `DatabaseEntitySource`; и `AbstractResource`), поэтому в наследниках значения доступны как
 * `self::INT`.
 */
interface MetadataInterface
{
    public const string INT = 'int';
    public const string FLOAT = 'float';
    public const string STRING = 'string';
    public const string BOOL = 'bool';
    public const string DATE = 'date';
    public const string DATETIME = 'datetime';

    /**
     * Колонка `json`/`jsonb` (или текст с JSON): значение — любой JSON, обычно объект или список. При чтении движок
     * разбирает текст колонки (`json_decode`) и отдаёт значение целиком, ключи внутри он не знает; при записи
     * присланное значение приходит методу ресурса как есть, в колонку его кладёт он. Фильтровать и сортировать по такой колонке нельзя, ключом (первичным,
     * внешним, связи) она быть не может.
     */
    public const string JSON = 'json';

    public const string PRIMARY = 'primary';
    public const string FOREIGN = 'foreign';

    /**
     * Режим колонки или атрибута — битовая маска (`mode: self::READ | self::WRITE` в `#[EntityAttribute]` колонки и в `#[ResourceAttribute]` атрибута), чтобы режимы можно было
     * сочетать и добавлять новые. Без ключа `mode` — `READ | WRITE`.
     *  - `READ` — значение отдаётся клиенту;
     *  - `WRITE` — клиент может прислать значение при вставке и изменении;
     *  - `OPTIONAL` — атрибут ресурса отдаётся только по запросу: клиент получает его, если назвал в `fields`, а
     *    без `fields` атрибута в ответе нет. Только у атрибута ресурса; у колонки источника не объявляется.
     */
    public const int READ = 1;
    public const int WRITE = 2;
    public const int OPTIONAL = 8;

    /** `READ | WRITE` — режим по умолчанию */
    public const int READ_WRITE = self::READ | self::WRITE;

    /** все известные биты режима колонки источника */
    public const int MODES = self::READ | self::WRITE;

    /** все известные биты режима атрибута ресурса */
    public const int ATTRIBUTE_MODES = self::READ | self::WRITE | self::OPTIONAL;

    public const array TYPES = [self::INT, self::FLOAT, self::STRING, self::BOOL, self::DATE, self::DATETIME, self::JSON];
}
