<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Resource;

use Attribute;
use Ggs\JsonApiEngine\Model\MetadataInterface;
use Ggs\JsonApiEngine\Operator;

/**
 * Описание одного атрибута ресурса. Записывается одним из двух способов.
 *
 * PHP-атрибутом над классом ресурса — по строке на атрибут ресурса, первым идёт его имя в API:
 *
 *     #[ResourceAttribute('status', column: CertificatesEntity::STATUS, filter: [Operator::Eq, Operator::Ne])]
 *     final class CertificateResource extends AbstractResource
 *
 * Такие строки читает `AbstractResource::getAttributes()` по умолчанию и дополняет тем, что уже сказано у колонки
 * сущности: `type` и `nullable` (если свои не заданы) и `PRIMARY` первичного ключа модели здесь не повторяются.
 *
 * Или значением элемента своего `getAttributes()` (ключ элемента — имя атрибута, `name` не задаётся); тогда
 * описание берётся как записано, из сущности ничего не дополняется:
 *
 *     'status' => new ResourceAttribute(
 *         column: CertificatesEntity::STATUS,
 *         type: self::STRING,
 *         filter: [Operator::Eq, Operator::Ne],
 *     ),
 *
 * Только данные: объект неизменяемый и ничего не проверяет. Вид каждого свойства (строка,
 * маска, список) задаёт тип параметра конструктора — опечатку в имени параметра или значение не того вида PHP
 * отклонит сам при первом обращении к атрибутам ресурса. Согласованность описания (известный тип, режим, колонка
 * есть в модели, составной атрибут не фильтруется…) проверяет `AbstractResource::validate()` — в тестах, не в
 * запросах.
 *
 * Колонка задаётся одним параметром `column`, у него три вида:
 *  - строка — колонка модели, в которой лежит значение;
 *  - `null` (параметр опущен) — колонка называется так же, как атрибут;
 *  - список — составной атрибут из этих колонок (даже если колонка в списке одна): по описанию движок его не
 *    читает, это делает ресурс (`SerializeInterface`); пишет его, как любой атрибут, метод записи ресурса.
 *
 * Объекты создаёт `getAttributes()` ресурса; движок читает их через `AbstractResource::getAttribute()`, который
 * хранит карту атрибутов класса на время процесса.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class ResourceAttribute
{
    /** Колонка модели обычного атрибута; null — названа как атрибут, либо атрибут составной (см. `isComposite()`) */
    public ?string $column;

    /** @var list<string> колонки составного атрибута; у обычного — пусто */
    public array $columns;

    /**
     * @param string|null              $name       имя атрибута в API: обязательно в записи PHP-атрибутом над
     *                                             классом; в `getAttributes()` не задаётся — имя там ключ элемента
     * @param string|list<string>|null $column     колонка модели; список — составной атрибут; null — как имя атрибута
     * @param string|null              $type       тип значения (`AbstractResource::INT`, `STRING`…); у составного
     *                                             можно не задавать
     * @param string|null              $constraint `AbstractResource::PRIMARY` у первичного ключа
     * @param bool|null                $nullable   клиент может прислать `null`; не задано (`null`) — в записи
     *                                             PHP-атрибутом «как у колонки сущности», в `getAttributes()` — нет
     * @param int                      $mode       маска `READ`, `WRITE`, `OPTIONAL`; `WRITE` без `READ` — атрибут
     *                                             «только запись» (см. `isReadable()`)
     * @param int                      $required   маска операций (`INSERT`, `UPDATE`), в которых клиент обязан
     *                                             прислать атрибут; 0 — необязательный
     * @param list<Operator>           $filter     операторы фильтра, разрешённые клиенту; пусто — фильтровать нельзя
     * @param bool                     $sort       по атрибуту можно сортировать
     * @param class-string|null        $class      класс значения атрибута — код приложения с правилом в
     *                                             конструкторе (или перечисление со значениями): при записи движок
     *                                             строит объект из присланного значения, отказ конструктора — 400
     *                                             (`AttributeObjectBuilder`). У составного атрибута — один класс
     *                                             на все его колонки. Только у атрибута с `WRITE`
     */
    public function __construct(
        public ?string $name = null,
        string|array|null $column = null,
        public ?string $type = null,
        public ?string $constraint = null,
        public ?bool $nullable = null,
        public int $mode = MetadataInterface::READ_WRITE,
        public int $required = 0,
        public array $filter = [],
        public bool $sort = false,
        public ?string $class = null,
    ) {
        $this->column = \is_array($column) ? null : $column;
        $this->columns = \is_array($column) ? $column : [];
    }

    /**
     * Атрибут составной: задан списком колонок.
     */
    public function isComposite(): bool
    {
        return $this->columns !== [];
    }

    /**
     * Атрибут читается клиентом: в `mode` есть `READ`. Без него атрибут — «только запись» (пароль): клиент его
     * присылает, но не получает — его нет в ответе и в SQL чтения, его нельзя назвать в `fields`, по нему нельзя
     * фильтровать и сортировать.
     */
    public function isReadable(): bool
    {
        return ($this->mode & MetadataInterface::READ) !== 0;
    }

    /**
     * Колонки атрибута с именем `$name`: одна у обычного (своя или одноимённая атрибуту), все — у составного.
     *
     * @return list<string>
     */
    public function getColumns(string $name): array
    {
        return $this->isComposite() ? $this->columns : [$this->column ?? $name];
    }
}
