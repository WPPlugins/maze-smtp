<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Eloquent\Relations;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Database\Eloquent\Model;
use Illuminate\MazeSmtp\Support\Collection;
use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Database\Eloquent\Relations\BelongsToMany
/**
 * Many-to-many through a pivot table (users and roles via `user_roles`), with attach, detach, sync and
 * toggle.
 */
class BelongsToMany
{
    protected Model $parent;
    protected string $related;
    protected string $table;
    protected string $foreignPivotKey;
    protected string $relatedPivotKey;
    protected string $parentKey;
    protected string $relatedKey;

    /**
     * @var array<string> Pivot columns to retrieve
     */
    protected array $pivotColumns = [];

    public function __construct(
        Model $parent,
        string $related,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey = 'id',
        string $relatedKey = 'id'
    ) {
        $this->validateColumnName($foreignPivotKey);
        $this->validateColumnName($relatedPivotKey);
        $this->validateColumnName($parentKey);
        $this->validateColumnName($relatedKey);

        $this->parent = $parent;
        $this->related = $related;
        $this->validateColumnName($table);
        $this->table = $table;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->parentKey = $parentKey;
        $this->relatedKey = $relatedKey;
    }

    /**
     * Get the database driver.
     */
    protected function driver(): \Illuminate\MazeSmtp\Database\ConnectionInterface
    {
        return Application::getInstance()->make(\Illuminate\MazeSmtp\Database\ConnectionInterface::class);
    }

    /**
     * Get all related models.
     *
     * @return Collection<int, Model>
     */
    public function get(): Collection
    {
        $parentKey = $this->parent->{$this->parentKey};

        if ($parentKey === null) {
            return new Collection([]);
        }

        $relatedInstance = new $this->related();
        $relatedTable = $relatedInstance->getTable();

        // Build pivot select columns
        $pivotSelect = '';
        foreach ($this->pivotColumns as $column) {
            $pivotSelect .= ", pivot.`{$column}` as pivot_{$column}";
        }

        $sql = sprintf(
            "SELECT related.*, pivot.`{$this->foreignPivotKey}`, pivot.`{$this->relatedPivotKey}`{$pivotSelect}
             FROM `{$this->getTable()}` AS pivot
             INNER JOIN `{$relatedTable}` AS related ON related.`{$this->relatedKey}` = pivot.`{$this->relatedPivotKey}`
             WHERE pivot.`{$this->foreignPivotKey}` = %%s",
        );

        $rows = $this->driver()->select($sql, [$parentKey]);

        return $this->hydrate($rows);
    }

    /**
     * Get the pivot table name with prefix.
     */
    public function getTable(): string
    {
        return $this->driver()->getTable($this->table);
    }

    /**
     * Specify which pivot columns to retrieve.
     *
     * @param array<string> $columns
     */
    public function withPivot(array $columns): static
    {
        foreach ($columns as $column) {
            $this->validateColumnName($column);
        }

        $this->pivotColumns = array_merge($this->pivotColumns, $columns);
        return $this;
    }

    /**
     * Validate that a column name is safe for use in SQL queries.
     *
     * @throws \InvalidArgumentException
     */
    private function validateColumnName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException(
                "Invalid column name: '{$name}'. Column names must match [a-zA-Z_][a-zA-Z0-9_]*." // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }
    }

    /**
     * Attach models to the parent.
     *
     * @param int|array<int>|array<int, array<string, mixed>> $ids
     * @param array<string, mixed> $attributes Additional pivot attributes
     */
    public function attach(int|array $ids, array $attributes = []): void
    {
        $parentKey = $this->parent->{$this->parentKey};
        if ($parentKey === null) {
            throw new \LogicException('Save the parent before attaching related rows.');
        }

        if (!is_array($ids)) {
            $ids = [$ids => $attributes];
        }

        foreach ($ids as $id => $pivotAttributes) {
            if (is_numeric($id)) {
                $relatedId = is_array($pivotAttributes) ? $id : $pivotAttributes;
                $pivotData = is_array($pivotAttributes) ? $pivotAttributes : $attributes;
            } else {
                $relatedId = $id;
                $pivotData = $pivotAttributes;
            }

            if (!is_array($pivotData)) {
                throw new \InvalidArgumentException('Pivot attributes must be an array.');
            }
            foreach (array_keys($pivotData) as $column) {
                $this->validateColumnName((string) $column);
            }
            $data = array_merge($pivotData, [
                $this->foreignPivotKey => $parentKey,
                $this->relatedPivotKey => $relatedId,
            ]);
            if ($this->driver()->insert($this->table, $data) === false) {
                throw new \Illuminate\MazeSmtp\Database\QueryException('Could not attach the related row.');
            }
        }
    }

    /**
     * Detach models from the parent.
     *
     * @param int|array<int>|null $ids Null to detach all
     */
    public function detach(int|array|null $ids = null): int
    {
        $parentKey = $this->parent->{$this->parentKey};

        if ($ids === null) {
            // Detach all
            $result = $this->driver()->delete($this->table, [
                $this->foreignPivotKey => $parentKey,
            ]);
            return $result === false ? 0 : $result;
        }

        if (!is_array($ids)) {
            $ids = [$ids];
        }

        $count = 0;
        foreach ($ids as $id) {
            $result = $this->driver()->delete($this->table, [
                $this->foreignPivotKey => $parentKey,
                $this->relatedPivotKey => $id,
            ]);
            if ($result) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Sync the relationship by attaching/detaching as needed.
     *
     * @param array<int>|array<int, array<string, mixed>> $ids
     * @return array<string, array<int>>
     */
    public function sync(array $ids): array
    {
        $current = $this->get()->pluck($this->relatedKey)->all();

        $records = [];
        foreach ($ids as $key => $value) {
            $records[is_array($value) ? $key : $value] = is_array($value) ? $value : [];
        }
        $detach = array_values(array_diff($current, array_keys($records)));
        $attach = array_values(array_diff(array_keys($records), $current));

        if (!empty($detach)) {
            $this->detach($detach);
        }

        foreach ($attach as $id) {
            $attributes = $records[$id] ?? [];
            $this->attach($id, $attributes);
        }

        return [
            'attached' => $attach,
            'detached' => $detach,
        ];
    }

    /**
     * Toggle the attachment of related models.
     *
     * @param array<int> $ids
     * @return array<string, array<int>>
     */
    public function toggle(array $ids): array
    {
        $current = $this->get()->pluck($this->relatedKey)->all();

        $detach = array_intersect($current, $ids);
        $attach = array_diff($ids, $current);

        $this->detach($detach);

        foreach ($attach as $id) {
            $this->attach($id);
        }

        return [
            'attached' => $attach,
            'detached' => $detach,
        ];
    }

    /**
     * Get count of related models.
     */
    public function count(): int
    {
        $parentKey = $this->parent->{$this->parentKey};

        return $parentKey === null ? 0 : $this->get()->count();
    }

    /**
     * Eager load the relationship for a collection of models.
     *
     * @param Collection<int, Model> $models
     * @param string $relation
     * @return void
     */
    public function eagerLoad(Collection $models, string $relation): void
    {
        $keys = $models->pluck($this->parentKey)->unique()->filter(static fn (mixed $key): bool => $key !== null)->all();

        if (empty($keys)) {
            foreach ($models as $model) {
                $model->setRelation($relation, new Collection([]));
            }
            return;
        }

        /** @var Model $relatedInstance */
        $relatedInstance = new $this->related();
        $relatedTable = $relatedInstance->getTable();

        // Build pivot select columns
        $pivotSelect = '';
        foreach ($this->pivotColumns as $column) {
            $pivotSelect .= ", pivot.`{$column}` as pivot_{$column}";
        }

        $placeholders = implode(',', array_fill(0, count($keys), '%s'));

        $sql = sprintf(
            "SELECT related.*, pivot.`{$this->foreignPivotKey}`, pivot.`{$this->relatedPivotKey}`{$pivotSelect}
             FROM `{$this->getTable()}` AS pivot
             INNER JOIN `{$relatedTable}` AS related ON related.`{$this->relatedKey}` = pivot.`{$this->relatedPivotKey}`
             WHERE pivot.`{$this->foreignPivotKey}` IN (%s)",
            $placeholders
        );

        $rows = $this->driver()->select($sql, $keys);

        $results = $this->hydrate($rows);

        $grouped = $results->groupBy($this->foreignPivotKey);

        foreach ($models as $model) {
            $model->setRelation($relation, $grouped->get($model->{$this->parentKey}, new Collection([])));
        }
    }

    /**
     * Hydrate models from rows.
     *
     * @param array<array<string, mixed>> $rows
     * @return Collection<int, Model>
     */
    protected function hydrate(array $rows): Collection
    {
        if ($rows === []) {
            return new Collection([]);
        }
        $allowed = ($this->related)::query()->whereIn($this->relatedKey, array_column($rows, $this->relatedKey))->get()->keyBy($this->relatedKey);
        $models = [];
        foreach ($rows as $row) {
            $source = $allowed->get($row[$this->relatedKey]);
            if (!$source instanceof Model) {
                continue;
            }
            // Hydrate fetched data without the write-side mass-assignment guard.
            $model = $source->newFromRow(array_merge($row, $source->getAttributes()));
            $models[] = $model;
        }

        return new Collection($models);
    }
}
