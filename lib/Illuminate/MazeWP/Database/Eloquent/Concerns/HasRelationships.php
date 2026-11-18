<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Eloquent\Concerns;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Relations\BelongsTo;
use Illuminate\MazeSmtp\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\MazeSmtp\Database\Eloquent\Relations\HasMany;
use Illuminate\MazeSmtp\Database\Eloquent\Relations\HasOne;
use Illuminate\MazeSmtp\Support\Str;

// Laravel 13.x: Illuminate\Database\Eloquent\Concerns\HasRelationships
/**
 * Declares a model's relations: hasOne, hasMany, belongsTo and belongsToMany.
 */
trait HasRelationships
{
    /**
     * Define a one-to-many relationship.
     *
     * @param string $related The related model class
     * @param string|null $foreignKey The foreign key on the related model
     * @param string|null $localKey The local key on this model
     */
    protected function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): HasMany
    {
        $foreignKey = $foreignKey ?? $this->getForeignKey();
        $localKey = $localKey ?? $this->getKeyName();

        return new HasMany($this, $related, $foreignKey, $localKey);
    }

    /**
     * Define a one-to-one relationship.
     *
     * @param string $related The related model class
     * @param string|null $foreignKey The foreign key on the related model
     * @param string|null $localKey The local key on this model
     */
    protected function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): HasOne
    {
        $foreignKey = $foreignKey ?? $this->getForeignKey();
        $localKey = $localKey ?? $this->getKeyName();

        return new HasOne($this, $related, $foreignKey, $localKey);
    }

    /**
     * Define an inverse one-to-one or one-to-many relationship.
     *
     * @param string $related The related model class
     * @param string|null $foreignKey The foreign key on this model
     * @param string|null $ownerKey The primary key on the related model
     */
    protected function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null): BelongsTo
    {
        // Guess foreign key from the related model name
        if ($foreignKey === null) {
            $relatedBasename = basename(str_replace('\\', '/', $related));
            $foreignKey = Str::snake($relatedBasename) . '_id';
        }

        $ownerKey = $ownerKey ?? 'id';

        return new BelongsTo($this, $related, $foreignKey, $ownerKey);
    }

    /** A pivot table is explicit so plugins never accidentally write to a guessed shared table. */
    protected function belongsToMany(string $related, string $table, ?string $foreignPivotKey = null, ?string $relatedPivotKey = null, ?string $parentKey = null, ?string $relatedKey = null): BelongsToMany
    {
        /** @var \Illuminate\MazeSmtp\Database\Eloquent\Model $instance */
        $instance = new $related();
        return new BelongsToMany($this, $related, $table, $foreignPivotKey ?? $this->getForeignKey(), $relatedPivotKey ?? $instance->getForeignKey(), $parentKey ?? $this->getKeyName(), $relatedKey ?? $instance->getKeyName());
    }

    /**
     * Get the default foreign key name for this model.
     *
     * Example: For model "User", returns "user_id".
     */
    protected function getForeignKey(): string
    {
        return Str::snake((new \ReflectionClass($this))->getShortName()) . '_id';
    }

    /**
     * Get the relation value from the model.
     * Caches the result for repeated access.
     *
     * @param string $method The relationship method name
     */
    protected function getRelationValue(string $method): mixed
    {
        // Check if already loaded
        if (array_key_exists($method, $this->relations)) {
            return $this->relations[$method];
        }

        // Load and cache the relationship
        if ($this->isRelationMethod($method)) {
            $relation = $this->$method();

            if ($relation instanceof HasMany || $relation instanceof BelongsToMany) {
                $this->relations[$method] = $relation->get();
            } elseif ($relation instanceof HasOne || $relation instanceof BelongsTo) {
                $this->relations[$method] = $relation->get();
            } else {
                return null;
            }

            return $this->relations[$method];
        }

        return null;
    }
    /** Only public, parameterless methods explicitly returning a relationship are lazy-loaded. */
    protected function isRelationMethod(string $name): bool
    {
        if (!method_exists($this, $name)) {
            return false;
        }
        $method = new \ReflectionMethod($this, $name);
        $type = $method->getReturnType();
        return $method->isPublic() && !$method->isStatic() && $method->getNumberOfRequiredParameters() === 0
            && $type instanceof \ReflectionNamedType
            && in_array($type->getName(), [HasMany::class, HasOne::class, BelongsTo::class, BelongsToMany::class], true);
    }

}
