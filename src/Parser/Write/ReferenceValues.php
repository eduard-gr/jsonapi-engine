<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use LogicException;

/**
 * Присланные связи по внешнему ключу одного ресурса документа: имя связи → цель. Лежит в операции
 * (`InsertOperation::$references`, `UpdateOperation::$references`) и приходит в код ресурса так же, как
 * `AttributeValues` (атрибуты), — его пара.
 *
 * Цель — существующий ресурс (`PersistentIdentity`) или `null`: связь очищается. Существующей для кода ресурса
 * является и цель, созданная этим же запросом раньше него (новая цель ссылки `OneToOne`, см.
 * `Executor\Insert\InsertReferenceJoinWriter`): она приходит тем же идентификатором. Проверять здесь нечего: тип цели и
 * id проверил парсер, поэтому, в отличие от `AttributeValues`, ошибку клиента методы не бросают.
 *
 * Здесь только присланное: присутствие имени, а не значение, решает, что колонку внешнего ключа трогать. Спросить
 * цель неприсланной связи — ошибка кода ресурса, `LogicException`: сначала `has()`.
 *
 * Связей по владению (`domains`, `delivery`) здесь нет: они в `relationships` операции (`RelationshipOperation`).
 *
 * Движок цели в базу не пишет: колонку внешнего ключа записывает метод ресурса (`getId()`, `getIdentity()`;
 * `toArray()` — все присланные цели разом).
 */
final readonly class ReferenceValues
{
    /**
     * @param array<string, PersistentIdentity|null> $values имя связи → цель; null — связь очищается
     */
    public function __construct(
        private array $values = [],
    ) {}

    /**
     * Связь прислана — хотя бы и с целью `null`.
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /**
     * Не прислано ни одной связи.
     */
    public function isEmpty(): bool
    {
        return $this->values === [];
    }

    /**
     * @return list<string> имена присланных связей в порядке документа
     */
    public function getNames(): array
    {
        return array_keys($this->values);
    }

    /**
     * @return array<string, PersistentIdentity|null> имя → цель, как прислано
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * @return PersistentIdentity|null цель связи; null — связь очищается
     * @throws LogicException если связь не прислана
     */
    public function getIdentity(string $name): ?PersistentIdentity
    {
        if (!array_key_exists($name, $this->values)) {
            throw new LogicException("reference {$name} is not sent: check has() first");
        }

        return $this->values[$name];
    }

    /**
     * id цели — значение для колонки внешнего ключа.
     *
     * @return int|null null — связь очищается (NULL в колонку)
     * @throws LogicException если связь не прислана
     */
    public function getId(string $name): ?int
    {
        return $this->getIdentity($name)?->id;
    }
}
