<?php

declare(strict_types=1);

namespace Ggs\JsonApiEngine\Parser\Write;

use Ggs\JsonApiEngine\AbstractResource;

/**
 * Вставить ресурс: корень POST или идентификатор `{type, lid}` с ресурсом в `included`.
 *
 * Своего id нет: его даст база. Имя — только `lid` (у корня POST его может не быть): вставить ресурс с `id` нельзя
 * по построению. Атрибуты — только присланные: что записать в остальные колонки, решает метод `insert()` ресурса
 * (или `DEFAULT` базы). У нового ресурса все дети тоже новые, а полной замены в связях не бывает: удалять нечего.
 */
final readonly class InsertOperation extends WriteOperation
{
    /**
     * @param class-string<AbstractResource>                 $resource      описание ресурса (по `type` документа)
     * @param LocalIdentity|null                     $identity      `lid`; null — корень POST без `lid`
     * @param AttributeValues                        $attributes    присланные атрибуты: имя → значение
     * @param ReferenceValues                        $references    связи по внешнему ключу: имя → цель (только
     *                                                              существующий ресурс), null — без связи
     * @param array<string, RelationshipOperation>   $relationships связи по владению: имя → операции над детьми
     */
    public function __construct(
        string $resource,
        public ?LocalIdentity $identity,
        public AttributeValues $attributes,
        public ReferenceValues $references,
        public array $relationships,
    ) {
        parent::__construct(
            resource: $resource,
        );
    }

    #[\Override]
    public function getRelationship(string $name): ?RelationshipOperation
    {
        return $this->relationships[$name] ?? null;
    }
}
