<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Eloquent\Relations;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Builder;
use Illuminate\MazeSmtp\Database\Eloquent\Model;
use Illuminate\MazeSmtp\Support\Collection;

// Laravel 13.x: Illuminate\Database\Eloquent\Relations\HasOne
/**
 * One-to-one: the child holds the parent's key (a User has one Profile).
 */
class HasOne
{
    protected Model $parent;
    protected string $related;
    protected string $foreignKey;
    protected string $localKey;

    public function __construct(Model $parent, string $related, string $foreignKey, string $localKey = 'id')
    {
        $this->parent = $parent;
        $this->related = $related;
        $this->foreignKey = $foreignKey;
        $this->localKey = $localKey;
    }

    /**
     * Get a query builder for the relationship, allowing further chaining.
     */
    public function getQuery(): Builder
    {
        $parentKey = $this->parent->{$this->localKey};

        $query = (new $this->related())::query();

        if ($parentKey !== null) {
            $query->where($this->foreignKey, '=', $parentKey);
        } else {
            $query->whereIn($this->foreignKey, []);
        }

        return $query;
    }

    /**
     * Get the result of the relationship.
     */
    public function get(): ?Model
    {
        $parentKey = $this->parent->{$this->localKey};

        if ($parentKey === null) {
            return null;
        }

        return $this->getQuery()->first();
    }

    /**
     * Alias for get().
     */
    public function first(): ?Model
    {
        return $this->get();
    }

    /**
     * Add a where clause to the relationship query.
     */
    public function where(string $column, mixed $operator, mixed $value = null): Builder
    {
        return func_num_args() === 2 ? $this->getQuery()->where($column, $operator) : $this->getQuery()->where($column, $operator, $value);
    }

    /**
     * Eager load the relationship for a collection of models.
     *
     * @param Collection<int, Model> $models
     * @param string $relation
     */
    public function eagerLoad(Collection $models, string $relation): void
    {
        $keys = $models->pluck($this->localKey)->unique()->filter(static fn (mixed $key): bool => $key !== null)->all();

        if (empty($keys)) {
            foreach ($models as $model) {
                $model->setRelation($relation, null);
            }
            return;
        }

        /** @var Model $relatedInstance */
        $relatedInstance = new $this->related();

        $results = $relatedInstance::query()
            ->whereIn($this->foreignKey, $keys)
            ->get();

        $dictionary = $results->keyBy($this->foreignKey);

        foreach ($models as $model) {
            $model->setRelation($relation, $dictionary->get($model->{$this->localKey}));
        }
    }
}
