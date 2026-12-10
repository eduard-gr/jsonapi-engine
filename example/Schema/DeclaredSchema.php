<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Example\Schema;

use Ggs\JsonApiEngine\AbstractResource;
use Ggs\JsonApiEngine\Schema\Schema;
use LogicException;

/**
 * Схема адреса «всё, что объявил ресурс» — для примеров и тестов, которым не важно, что именно адрес разрешает:
 * дерево из всех связей `getRelationships()` ресурса и ресурсов ниже. В библиотеке такой схемы нет намеренно:
 * приложение называет пути каждого адреса само, неназванной связи на адресе не существует.
 *
 * Дерево обрывается на ресурсе, который уже есть на пути от корня (связь обратно к владельцу не называется), —
 * иначе у ресурсов, объявивших связи друг с другом, оно было бы бесконечным.
 */
final class DeclaredSchema
{
    /**
     * @param class-string<AbstractResource> $resource
     * @param int|null                       $id идентификатор ресурса из адреса; null — адрес коллекции
     */
    public static function of(string $resource, ?int $id = null): Schema
    {
        return new Schema(
            resource: $resource,
            relationships: self::getRelationships(resource: $resource, path: [$resource]),
            id: $id,
        );
    }

    /**
     * То же для адреса ресурса с идентификатором строкой, как в URL: неканоническая запись — 404
     * (`Schema::getCanonicalId()`).
     *
     * @param class-string<AbstractResource> $resource
     */
    public static function ofAddress(string $resource, string $id): Schema
    {
        return self::of(resource: $resource, id: Schema::getCanonicalId(resource: $resource, id: $id));
    }

    /**
     * Вложенный адрес по шагам, как его раньше описывал путь маршрута: ресурсы от дальнего предка до запрошенного,
     * у каждого предка — id. Связь между соседними шагами метод находит сам: единственная связь по владению от
     * родителя к ребёнку. Запрошенный ресурс (последний шаг) получает всё, что он объявил.
     *
     * @param non-empty-list<array{0: class-string<AbstractResource>, 1: int|null}> $steps [ресурс, id | null]
     */
    public static function ofPath(array $steps): Schema
    {
        [$resource, $id] = array_pop($steps);
        $schema = self::of(resource: $resource, id: $id);
        foreach (array_reverse($steps) as [$parent, $parent_id]) {
            $schema = new Schema(
                resource: $parent,
                relationships: [self::getOwnedName(parent: $parent, child: $schema->resource) => $schema],
                id: $parent_id,
            );
        }

        return $schema;
    }

    /**
     * @param class-string<AbstractResource> $parent
     * @param class-string<AbstractResource> $child
     */
    private static function getOwnedName(string $parent, string $child): string
    {
        $found = [];
        foreach ($parent::getRelationships() as $name => $relationship) {
            if ($relationship->resource === $child && $relationship->relation[0] === $parent::getPrimaryKeyColumnName()) {
                $found[] = (string) $name;
            }
        }
        if (\count($found) !== 1) {
            throw new LogicException(
                "Path {$parent} → {$child}: "
                . ($found === [] ? 'no owner-side relationship' : 'the relationship is ambiguous: ' . implode(', ', $found)),
            );
        }

        return $found[0];
    }

    /**
     * @param class-string<AbstractResource>       $resource
     * @param list<class-string<AbstractResource>> $path ресурсы от корня до этого узла
     * @return array<string, Schema>
     */
    private static function getRelationships(string $resource, array $path): array
    {
        $relationships = [];
        foreach ($resource::getRelationships() as $name => $relationship) {
            if (\in_array($relationship->resource, $path, true)) {
                continue;
            }
            $relationships[(string) $name] = new Schema(
                resource: $relationship->resource,
                relationships: self::getRelationships(resource: $relationship->resource, path: [...$path, $relationship->resource]),
            );
        }

        return $relationships;
    }
}
