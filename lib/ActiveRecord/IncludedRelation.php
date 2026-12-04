<?php

namespace ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord;

/**
 * A relation named in {@see Query::includes()}, with the relations to preload on the records it loads.
 *
 * @internal
 */
final class IncludedRelation
{
    /**
     * @var array<string, IncludedRelation>
     */
    public array $children = [];

    public function __construct(
        public readonly Relation $relation,
    ) {
    }

    public function __clone(): void
    {
        foreach ($this->children as $name => $child) {
            $this->children[$name] = clone $child;
        }
    }

    /**
     * Preloads the relation on the owners, then its children on the records that were loaded:
     * one query per relation of the tree, whatever the number of records.
     *
     * @param ActiveRecord[] $owners
     */
    public function preload(array $owners): void
    {
        $related = $this->relation->preload($owners);

        if (!$related) {
            return;
        }

        foreach ($this->children as $child) {
            $child->preload($related);
        }
    }
}
