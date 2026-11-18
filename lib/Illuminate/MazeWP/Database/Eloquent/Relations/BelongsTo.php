<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Eloquent\Relations;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Model;

// Laravel 13.x: Illuminate\Database\Eloquent\Relations\BelongsTo
/**
 * The inverse of hasOne or hasMany: the child holds the parent's key (a Task belongs to a User).
 */
class BelongsTo
{
    protected Model $child;
    protected string $related;
    protected string $foreignKey;
    protected string $ownerKey;

    public function __construct(Model $child, string $related, string $foreignKey, string $ownerKey = 'id')
    {
        $this->child = $child;
        $this->related = $related;
        $this->foreignKey = $foreignKey;
        $this->ownerKey = $ownerKey;
    }

    /**
     * Get the result of the relationship.
     */
    public function get(): ?Model
    {
        $foreignKeyValue = $this->child->{$this->foreignKey};

        if ($foreignKeyValue === null) {
            return null;
        }

        /** @var Model $relatedInstance */
        $relatedInstance = new $this->related();

        return $relatedInstance::query()->where($this->ownerKey, $foreignKeyValue)->first();
    }

    /**
     * Alias for get().
     */
    public function first(): ?Model
    {
        return $this->get();
    }

    /**
     * Eager load the relationship for a collection of models.
     *
     * @param \Illuminate\MazeSmtp\Support\Collection $models
     * @param string $relation
     * @return void
     */
    public function eagerLoad(\Illuminate\MazeSmtp\Support\Collection $models, string $relation): void
    {
        $keys = $models->pluck($this->foreignKey)->unique()->filter()->all();

        if (empty($keys)) {
            foreach ($models as $model) {
                $model->setRelation($relation, null);
            }
            return;
        }

        /** @var Model $relatedInstance */
        $relatedInstance = new $this->related();

        $results = $relatedInstance::query()
            ->whereIn($this->ownerKey, $keys)
            ->get();

        $dictionary = $results->keyBy($this->ownerKey);

        foreach ($models as $model) {
            $model->setRelation($relation, $dictionary->get($model->{$this->foreignKey}));
        }
    }
}
