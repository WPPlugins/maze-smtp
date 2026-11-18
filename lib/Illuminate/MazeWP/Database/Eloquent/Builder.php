<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Eloquent;

defined('ABSPATH') || exit;

use Closure;
use Generator;
use Illuminate\MazeSmtp\Database\MySqlConnection;
use Illuminate\MazeSmtp\Database\Query\Grammars\Grammar;
use Illuminate\MazeSmtp\Database\Query\Grammars\MySqlGrammar;
use Illuminate\MazeSmtp\Pagination\LengthAwarePaginator;
use Illuminate\MazeSmtp\Support\Collection;
use Illuminate\MazeSmtp\WordPress\Database\Query\Filter;
use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Database\Eloquent\Builder
/**
 * Builds a model query fluently (wheres, joins, orders, groups, eager loading, scopes, filters, chunking)
 * and compiles it through the dialect's Grammar into a prepared statement.
 */
class Builder
{
    protected string $modelClass;
    protected Model $model;
    protected Grammar $grammar;

    /**
     * @var array<array<string, mixed>>
     */
    protected array $wheres = [];

    /**
     * @var array<string>
     */
    protected array $eagerLoad = [];

    /**
     * @var array<string>
     */
    protected array $selects = [];

    /**
     * @var array<array{expression: string, bindings: array<int, mixed>}>
     */
    protected array $raws = [];

    protected bool $distinct = false;

    /**
     * @var array<string>
     */
    protected array $groups = [];

    /**
     * @var array<array{column: string, operator: string, value: mixed}>
     */
    protected array $havings = [];

    /**
     * @var array<array{table: string, first: string, operator: string, second: string, type: string}>
     */
    protected array $joins = [];

    protected ?int $limit            = null;
    protected ?int $offset           = null;

    /**
     * The orders, applied in turn: each a column name or a whitelisted expression parsed by
     * {@see orderByRaw()} (`['function' => 'COALESCE', 'columns' => [...]]`), with its direction.
     *
     * @since 0.2.0
     *
     * @var list<array{column: string|array{function: string, columns: list<string>}, direction: string}>
     */
    protected array $orders = [];

    /**
     * The alias of the model's table in this query, set with {@see as()}.
     *
     * @since 0.2.0
     */
    protected ?string $alias = null;

    /**
     * Whether the rows read are locked until the transaction ends ({@see lockForUpdate()}).
     *
     * @since 0.2.0
     */
    protected bool $lockForUpdate = false;

    /**
     * Global scopes left out of this query ({@see withoutGlobalScope()}); `*` leaves out all of them.
     *
     * @since 0.2.0
     * @var array<string, true>
     */
    protected array $removedScopes = [];

    /**
     * Whether this builder already carries its model's global scopes (the copy {@see withGlobalScopes()} makes).
     *
     * @since 0.2.0
     */
    protected bool $scopesApplied = false;

    public function __construct(string $modelClass, ?Grammar $grammar = null)
    {
        $this->modelClass = $modelClass;
        $this->model      = new $modelClass();
        $this->grammar    = $grammar ?? new MySqlGrammar();
    }

    /**
     * Get the grammar instance.
     */
    public function getGrammar(): Grammar
    {
        return $this->grammar;
    }

    /**
     * Apply filters to the query using the model's Filterable trait or a Filter class.
     *
     * @param array<string, mixed> $filters Key-value pairs from request input
     * @param string|null $filterClass Optional Filter class override
     */
    public function filter(array $filters, ?string $filterClass = null): static
    {
        if ($filterClass !== null && is_subclass_of($filterClass, Filter::class)) {
            $filter = new $filterClass($this, $filters);
            $filter->apply();
            return $this;
        }

        // Delegate to the model's scopeFilter if available (via Filterable trait)
        if (method_exists($this->model, 'scopeFilter')) {
            $this->model->scopeFilter($this, $filters);
            return $this;
        }

        // Fallback: where-equals for each scalar value on an attribute the model allows to be filtered
        // (its `$filterable`, else its fillable non-hidden ones); every other request key is ignored.
        foreach ($filters as $key => $value) {
            if ($value === null || $value === '' || !is_scalar($value) || !is_string($key) || !$this->model->isFilterable($key)) {
                continue;
            }
            $this->where($key, $value);
        }

        return $this;
    }

    /**
     * Add relationships to eager load.
     *
     * @param string|array<string> $relations
     */
    public function with(string|array $relations): static
    {
        if (is_string($relations)) {
            $relations = func_get_args();
        }

        $this->eagerLoad = array_merge($this->eagerLoad, $relations);

        return $this;
    }

    /**
     * Set the columns to select.
     *
     * @param string|array<string> ...$columns
     */
    public function select(string|array ...$columns): static
    {
        $this->selects = [];

        foreach ($columns as $column) {
            if (is_array($column)) {
                $this->selects = array_merge($this->selects, $column);
            } else {
                $this->selects[] = $column;
            }
        }

        return $this;
    }

    /**
     * Add a raw select expression.
     *
     * @param array<int, mixed> $bindings
     */
    public function selectRaw(string $expression, array $bindings = []): static
    {
        $this->raws[] = [
            'expression' => $expression,
            'bindings' => $bindings,
        ];

        return $this;
    }

    /**
     * Force the query to return distinct results.
     */
    public function distinct(): static
    {
        $this->distinct = true;
        return $this;
    }

    /**
     * Add a "where in" clause to the query.
     */
    public function whereIn(string $column, array $values): static
    {
        $this->wheres[] = [
            'column'   => $column,
            'operator' => 'IN',
            'value'    => $values,
            'boolean'  => 'and',
            'type'     => 'basic',
        ];

        return $this;
    }

    /**
     * Add a where clause to the query.
     *
     * A Closure receives a fresh builder for the same model; the clauses it adds are wrapped in
     * parentheses and joined to the query with AND — `WHERE a = ? AND (b = ? OR c = ?)`.
     *
     * @since 0.2.0 Accepts a Closure for a nested group.
     *
     * @param string|Closure $column Column name, or a Closure that builds a nested group.
     * @param mixed          $operator Operator, or the value when only two arguments are given.
     * @param mixed          $value    Value to compare with.
     */
    public function where(string|Closure $column, mixed $operator = null, mixed $value = null): static
    {
        if ($column instanceof Closure) {
            return $this->addNestedWhere($column, 'and');
        }

        if (func_num_args() === 2) {
            $value    = $operator;
            $operator = '=';
        }

        // `where('col', null)` means IS NULL, as in Laravel; `= NULL` never matches.
        if ($value === null && is_string($operator) && in_array(strtoupper(trim($operator)), ['=', '!=', '<>', 'IS', 'IS NOT'], true)) {
            return in_array(strtoupper(trim($operator)), ['=', 'IS'], true) ? $this->whereNull($column) : $this->whereNotNull($column);
        }

        $this->wheres[] = [
            'column'   => $column,
            'operator' => $operator,
            'value'    => $value,
            'boolean'  => 'and',
            'type'     => 'basic',
        ];

        return $this;
    }

    /**
     * Leave one of the model's global scopes out of this query (`soft_deletes` to see trashed rows).
     *
     * @since 0.2.0
     */
    public function withoutGlobalScope(string $name): static
    {
        $this->removedScopes[$name] = true;

        return $this;
    }

    /**
     * Leave the named global scopes, or all of them, out of this query.
     *
     * @since 0.2.0
     *
     * @param list<string>|null $names Scope names; null for every scope.
     */
    public function withoutGlobalScopes(?array $names = null): static
    {
        foreach ($names ?? ['*'] as $name) {
            $this->removedScopes[$name] = true;
        }

        return $this;
    }

    /**
     * A copy of this query with the model's global scopes added (the query itself is left as it is, so it can
     * run again). Existing conditions joined with OR are grouped first, so a scope always constrains all of them.
     *
     * @since 0.2.0
     */
    protected function withGlobalScopes(): static
    {
        if ($this->scopesApplied) {
            return $this;
        }

        $query = clone $this;
        $query->scopesApplied = true;

        $scopes = isset($this->removedScopes['*']) ? [] : array_diff_key(($this->modelClass)::getGlobalScopes(), $this->removedScopes);
        if ($scopes === []) {
            return $query;
        }

        foreach ($query->wheres as $where) {
            if (($where['boolean'] ?? 'and') === 'or') {
                $query->wheres = [['type' => 'nested', 'wheres' => $query->wheres, 'boolean' => 'and']];
                break;
            }
        }

        foreach ($scopes as $scope) {
            $scope($query);
        }

        return $query;
    }

    /**
     * Add an "or where" clause to the query.
     *
     * A Closure builds a nested group joined with OR, as in {@see where()}.
     *
     * @since 0.2.0 Accepts a Closure for a nested group.
     *
     * @param string|Closure $column Column name, or a Closure that builds a nested group.
     * @param mixed          $operator Operator, or the value when only two arguments are given.
     * @param mixed          $value    Value to compare with.
     */
    public function orWhere(string|Closure $column, mixed $operator = null, mixed $value = null): static
    {
        if ($column instanceof Closure) {
            return $this->addNestedWhere($column, 'or');
        }

        if (func_num_args() === 2) {
            $value    = $operator;
            $operator = '=';
        }

        if ($value === null && is_string($operator) && in_array(strtoupper(trim($operator)), ['=', '!=', '<>', 'IS', 'IS NOT'], true)) {
            $this->wheres[] = ['column' => $column, 'type' => in_array(strtoupper(trim($operator)), ['=', 'IS'], true) ? 'null' : 'not_null', 'boolean' => 'or'];
            return $this;
        }
        $this->wheres[] = [
            'column'   => $column,
            'operator' => $operator,
            'value'    => $value,
            'boolean'  => 'or',
            'type'     => 'basic',
        ];

        return $this;
    }

    /**
     * Add a "contains" clause: `column LIKE %term%` with the term treated as data.
     *
     * The grammar escapes the characters LIKE would read as wildcards (`%`, `_`) so a search for
     * `100%` or `a_b` matches those characters literally, and declares the escape character
     * explicitly because SQLite has none by default.
     *
     * @since 0.2.0
     *
     * @param string $column  Column to search.
     * @param string $term    The text to look for, as typed.
     * @param string $boolean `and` or `or`.
     */
    public function whereLike(string $column, string $term, string $boolean = 'and'): static
    {
        $this->wheres[] = [
            'column'  => $column,
            'value'   => $term,
            'boolean' => strtolower($boolean) === 'or' ? 'or' : 'and',
            'type'    => 'like',
        ];

        return $this;
    }

    /**
     * Add a "contains" clause joined with OR — see {@see whereLike()}.
     *
     * @since 0.2.0
     *
     * @param string $column Column to search.
     * @param string $term   The text to look for, as typed.
     */
    public function orWhereLike(string $column, string $term): static
    {
        return $this->whereLike($column, $term, 'or');
    }

    /**
     * Build a nested where group from a Closure and append it with the given boolean.
     *
     * @param Closure $callback Receives a fresh builder for the same model.
     * @param string  $boolean  `and` or `or`.
     */
    protected function addNestedWhere(Closure $callback, string $boolean): static
    {
        $nested = new self($this->modelClass, $this->grammar);
        $callback($nested);

        if ($nested->wheres !== []) {
            $this->wheres[] = [
                'type'    => 'nested',
                'wheres'  => $nested->wheres,
                'boolean' => $boolean,
            ];
        }

        return $this;
    }

    /**
     * Add a "where null" clause to the query.
     */
    public function whereNull(string $column): static
    {
        $this->wheres[] = [
            'column'  => $column,
            'type'    => 'null',
            'boolean' => 'and',
        ];

        return $this;
    }

    /**
     * Add a "where not null" clause to the query.
     */
    public function whereNotNull(string $column): static
    {
        $this->wheres[] = [
            'column'  => $column,
            'type'    => 'not_null',
            'boolean' => 'and',
        ];

        return $this;
    }

    /**
     * Add a "where between" clause to the query.
     *
     * @param array{0: mixed, 1: mixed} $values
     */
    public function whereBetween(string $column, array $values): static
    {
        $this->wheres[] = [
            'column'  => $column,
            'type'    => 'between',
            'values'  => $values,
            'boolean' => 'and',
        ];

        return $this;
    }

    /**
     * Add a "group by" clause to the query.
     *
     * @param string|array<string> ...$columns
     */
    public function groupBy(string|array ...$columns): static
    {
        foreach ($columns as $column) {
            if (is_array($column)) {
                $this->groups = array_merge($this->groups, $column);
            } else {
                $this->groups[] = $column;
            }
        }

        return $this;
    }

    /**
     * Add a "having" clause to the query.
     */
    public function having(string $column, string $operator, mixed $value): static
    {
        $this->havings[] = [
            'column'   => $column,
            'operator' => $operator,
            'value'    => $value,
        ];

        return $this;
    }

    /**
     * Name the model's table in this query, so columns can be qualified with the alias
     * (`->as('c')->join(Order::class . ' as o', 'o.customer_id', '=', 'c.id')`).
     *
     * @since 0.2.0
     *
     * @param string $alias A plain identifier.
     */
    public function as(string $alias): static
    {
        $this->alias = $this->grammar->validateTableName($alias);

        return $this;
    }

    /**
     * Add a join clause to the query.
     *
     * The table is a model class (its prefixed table is used), or a table name used as given
     * (pass the prefixed name, `$wpdb->prefix . 'orders'`); either may end with ` as <alias>`.
     *
     * @since 0.2.0 Accepts a model class and an alias.
     */
    public function join(string $table, string $first, string $operator, string $second): static
    {
        $this->joins[] = [
            'table'    => $this->joinTable($table),
            'first'    => $first,
            'operator' => $operator,
            'second'   => $second,
            'type'     => 'inner',
        ];

        return $this;
    }

    /**
     * Add a left join clause to the query. The table is given as for {@see join()}.
     *
     * @since 0.2.0 Accepts a model class and an alias.
     */
    public function leftJoin(string $table, string $first, string $operator, string $second): static
    {
        $this->joins[] = [
            'table'    => $this->joinTable($table),
            'first'    => $first,
            'operator' => $operator,
            'second'   => $second,
            'type'     => 'left',
        ];

        return $this;
    }

    /**
     * Resolve a join's table: a model class becomes its prefixed table, a name is validated, and an
     * ` as <alias>` suffix is kept.
     *
     * @since 0.2.0
     *
     * @param string $table The table as given to {@see join()}.
     * @return string The table, with ` as <alias>` when one was given.
     */
    protected function joinTable(string $table): string
    {
        $alias = null;
        if (preg_match('/^\s*(\S+)\s+as\s+(\S+)\s*$/i', $table, $m) === 1) {
            [$table, $alias] = [$m[1], $this->grammar->validateTableName($m[2])];
        }

        if (str_contains($table, '\\') && is_subclass_of($table, Model::class)) {
            $table = (new $table())->getTable();
        }

        $table = $this->grammar->validateTableName(trim($table));

        return $alias === null ? $table : $table . ' as ' . $alias;
    }

    /**
     * Set the limit for the query.
     */
    public function limit(int $limit): static
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('Limit cannot be negative.');
        }
        $this->limit = $limit;
        return $this;
    }

    /**
     * Alias for limit.
     */
    public function take(int $count): static
    {
        return $this->limit($count);
    }

    /**
     * Set the offset for the query.
     */
    public function offset(int $offset): static
    {
        if ($offset < 0) {
            throw new \InvalidArgumentException('Offset cannot be negative.');
        }
        $this->offset = $offset;
        return $this;
    }

    /**
     * Alias for offset.
     */
    public function skip(int $count): static
    {
        return $this->offset($count);
    }

    /**
     * Add an order. Orders apply in the order they were added: `->orderBy('last_name')->orderBy('id')`
     * sorts by last name, then by ID. {@see reorder()} starts again.
     *
     * @since 0.2.0 Adds to the previous orders instead of replacing them.
     *
     * @param string $column    The column, optionally qualified (`o.created_at`).
     * @param string $direction `ASC` or `DESC`.
     */
    public function orderBy(string $column, string $direction = 'ASC'): static
    {
        $this->orders[] = [
            'column'    => $this->grammar->validateColumnName($column),
            'direction' => strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC',
        ];

        return $this;
    }

    /**
     * Remove every order, then optionally add one.
     *
     * @since 0.2.0
     *
     * @param string|null $column    The new order's column, or null for none.
     * @param string      $direction `ASC` or `DESC`.
     */
    public function reorder(?string $column = null, string $direction = 'ASC'): static
    {
        $this->orders = [];

        return $column === null ? $this : $this->orderBy($column, $direction);
    }

    /**
     * Lock the rows this query reads until the transaction ends (`SELECT … FOR UPDATE` on MySQL),
     * so a decision made on them cannot be undercut by another request. Inside a MySQL
     * transaction it also reads the latest committed rows, where a plain read sees the data as it
     * was when the transaction first read anything. SQLite lets one writer in at a time, so there
     * the query runs unchanged. Outside a transaction the lock ends with the statement.
     *
     * @since 0.2.0
     */
    public function lockForUpdate(): static
    {
        $this->lockForUpdate = true;

        return $this;
    }

    /**
     * Order by a whitelisted expression over validated columns.
     *
     * Accepts `FUNCTION(column[, column…]) [ASC|DESC]` where the function is one of COALESCE,
     * IFNULL, LOWER or UPPER and every column passes the grammar's identifier check — for example
     * `COALESCE(last_attempted_at, created_at) DESC`. The expression is parsed here and rebuilt by
     * the grammar from its parts; the text itself never reaches the SQL.
     *
     * @since 0.2.0
     * @since 0.2.0 Adds to the previous orders instead of replacing them.
     *
     * @param string $expression The expression, as described above.
     *
     * @throws \InvalidArgumentException When the expression is not of that shape or names an invalid column.
     */
    public function orderByRaw(string $expression): static
    {
        $pattern = '/^\s*(COALESCE|IFNULL|LOWER|UPPER)\s*\(\s*([A-Za-z_][A-Za-z0-9_.]*(?:\s*,\s*[A-Za-z_][A-Za-z0-9_.]*)*)\s*\)\s*(ASC|DESC)?\s*$/i';

        if (preg_match($pattern, $expression, $m) !== 1) {
            throw new \InvalidArgumentException(sprintf('Unsupported order expression: %s', $expression)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $columns = array_map('trim', explode(',', $m[2]));
        foreach ($columns as $column) {
            $this->grammar->validateColumnName($column);
        }

        $this->orders[] = [
            'column'    => ['function' => strtoupper($m[1]), 'columns' => $columns],
            'direction' => strtoupper($m[3] ?? '') === 'DESC' ? 'DESC' : 'ASC',
        ];

        return $this;
    }

    /**
     * Execute the query and get results.
     *
     * @return Collection<int, Model>
     */
    public function get(): Collection
    {
        $models = $this->executeQuery();

        // Load eager loaded relationships
        if (!empty($this->eagerLoad) && $models->count() > 0) {
            $this->loadRelations($models);
        }

        return $models;
    }

    /**
     * Get the first result.
     */
    public function first(): ?Model
    {
        $this->limit(1);
        $results = $this->get();

        return $results->first();
    }

    /**
     * Get a count of results.
     */
    public function count(): int
    {
        return $this->countTotal();
    }

    /**
     * Delete every row the query matches and return how many were removed.
     *
     * Runs one DELETE statement from the where clauses only — no model events fire and
     * the query's limit, offset and joins are ignored. A query without a where clause is
     * refused, so a forgotten condition cannot empty a table.
     *
     * @since 0.2.0
     *
     * @return int The number of deleted rows.
     *
     * @throws \LogicException When the query has no where clause.
     */
    public function delete(): int
    {
        if ($this->wheres === []) {
            throw new \LogicException('Refusing to delete without a where clause; use a condition that matches every row explicitly.');
        }

        // A bulk delete removes only rows the scopes let the query see.
        if (!$this->scopesApplied) {
            return $this->withGlobalScopes()->delete();
        }

        $bindings = [];
        $sql      = $this->grammar->compileDelete($this->model->getTable(), $this->wheres, $bindings);
        $result   = $this->driver()->statement($sql, $bindings);

        if ($result === false) {
            throw new \RuntimeException('The delete query failed: ' . $this->driver()->lastError()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return (int) $result;
    }

    /**
     * Get the database driver.
     */
    protected function driver(): \Illuminate\MazeSmtp\Database\ConnectionInterface
    {
        return Application::getInstance()->make(\Illuminate\MazeSmtp\Database\ConnectionInterface::class);
    }

    /**
     * Execute the underlying query.
     *
     * @return Collection<int, Model>
     */
    protected function executeQuery(): Collection
    {
        if (!$this->scopesApplied) {
            return $this->withGlobalScopes()->executeQuery();
        }

        $bindings = [];

        $sql = $this->grammar->compileSelect(
            $this->fromTable(),
            $this->wheres,
            $this->orders,
            'ASC',
            $this->limit,
            $this->offset,
            $bindings,
            $this->selects,
            $this->raws,
            $this->distinct,
            $this->joins,
            $this->groups,
            $this->havings
        );

        if ($this->lockForUpdate && $this->driver() instanceof MySqlConnection) {
            $sql .= $this->grammar->compileLock();
        }

        $rows = $this->driver()->select($sql, $bindings);

        return $this->hydrate($rows);
    }

    /**
     * The model's table as this query names it: with ` as <alias>` after {@see as()}.
     *
     * @since 0.2.0
     *
     * @return string
     */
    protected function fromTable(): string
    {
        $table = $this->model->getTable();

        return $this->alias === null ? $table : $table . ' as ' . $this->alias;
    }

    /**
     * Load eager loaded relationships onto models.
     *
     * @param Collection<int, Model> $models
     */
    protected function loadRelations(Collection $models): void
    {
        foreach ($this->eagerLoad as $name) {
            if (!method_exists($this->model, $name)) {
                continue;
            }

            $relation = $this->model->$name();

            if (method_exists($relation, 'eagerLoad')) {
                $relation->eagerLoad($models, $name);
            }
        }
    }

    /**
     * Hydrate models from database rows.
     *
     * @param array<array<string, mixed>> $rows
     * @return Collection<int, Model>
     */
    protected function hydrate(array $rows): Collection
    {
        $models = [];

        foreach ($rows as $row) {
            $models[] = $this->model->newFromRow($row);
        }

        return new Collection($models);
    }

    /**
     * Set the limit and offset for a given page.
     */
    public function forPage(int $page, int $perPage = 15): static
    {
        if ($page < 1 || $perPage < 1) {
            throw new \InvalidArgumentException('Page and page size must be positive.');
        }
        return $this->offset(($page - 1) * $perPage)->limit($perPage);
    }

    /**
     * Process query results in chunks to limit memory usage.
     *
     * The callback receives a Collection of models for each chunk.
     * Return false from the callback to stop processing.
     *
     * @param int $count Number of records per chunk
     * @param callable(Collection<int, Model>, int): mixed $callback
     * @return bool True if all chunks processed, false if stopped early
     */
    public function chunk(int $count, callable $callback): bool
    {
        if ($count <= 0) {
            throw new \InvalidArgumentException('Chunk size must be greater than zero.');
        }

        $page = 1;

        do {
            $clone = clone $this;
            $clone->ensureStableOrder();
            $remaining = $this->limit === null ? $count : min($count, $this->limit - ($page - 1) * $count);
            if ($remaining <= 0) {
                break;
            }
            $results = $clone->offset(($this->offset ?? 0) + ($page - 1) * $count)->limit($remaining)->get();

            $countResults = $results->count();

            if ($countResults === 0) {
                break;
            }

            if ($callback($results, $page) === false) {
                return false;
            }

            unset($results);

            $page++;
        } while ($countResults === $count);

        return true;
    }

    /**
     * Stream results one at a time using a PHP Generator.
     *
     * Keeps memory footprint constant by fetching in pages internally
     * and yielding one model at a time.
     *
     * @param int $chunkSize Number of records to fetch per internal query
     * @return Generator<int, Model>
     */
    public function cursor(int $chunkSize = 100): Generator
    {
        if ($chunkSize <= 0) {
            throw new \InvalidArgumentException('Chunk size must be greater than zero.');
        }

        $page = 1;

        do {
            $clone = clone $this;
            $clone->ensureStableOrder();
            $remaining = $this->limit === null ? $chunkSize : min($chunkSize, $this->limit - ($page - 1) * $chunkSize);
            if ($remaining <= 0) {
                break;
            }
            $results = $clone->offset(($this->offset ?? 0) + ($page - 1) * $chunkSize)->limit($remaining)->get();

            $countResults = $results->count();

            foreach ($results as $model) {
                yield $model;
            }

            unset($results);

            $page++;
        } while ($countResults === $chunkSize);
    }

    protected function ensureStableOrder(): void
    {
        if ($this->groups !== [] || $this->distinct) {
            if ($this->orders === []) {
                throw new \LogicException('Grouped or distinct batch queries require an explicit stable order.');
            }
            return;
        }
        $key = ($this->alias ?? $this->model->getTable()) . '.' . $this->model->getKeyName();
        foreach ($this->orders as $order) {
            if ($order['column'] === $key || $order['column'] === $this->model->getKeyName()) {
                return;
            }
        }
        $this->orderBy($key);
    }

    /** Keyset batches for work that deletes or updates rows while iterating; column must be unique. */
    public function chunkById(int $count, callable $callback, ?string $column = null): bool
    {
        if ($count < 1 || $this->offset !== null || $this->groups !== [] || $this->distinct || $this->joins !== []) {
            throw new \InvalidArgumentException('chunkById needs a positive size and an ungrouped query without joins or offset.');
        }
        $column ??= $this->model->getKeyName();
        $this->grammar->validateColumnName($column);
        $last = null;
        $page = 1;
        $remaining = $this->limit;
        do {
            $size = $remaining === null ? $count : min($count, $remaining);
            if ($size === 0) {
                break;
            }
            $query = clone $this;
            // Group the original conditions so a top-level OR cannot bypass the key boundary.
            if ($query->wheres !== []) {
                $query->wheres = [['type' => 'nested', 'wheres' => $query->wheres, 'boolean' => 'and']];
            }
            if ($last !== null) {
                $query->where($column, '>', $last);
            }
            $results = $query->reorder($column)->limit($size)->get();
            if ($results->isEmpty()) {
                break;
            }
            $next = $results->last()?->getAttribute($column);
            if ($next === null || ($last !== null && $next <= $last)) {
                throw new \LogicException('chunkById requires the unique key in the selected results.');
            }
            $last = $next;
            if ($callback($results, $page++) === false) {
                return false;
            }
            if ($remaining !== null) {
                $remaining -= $results->count();
            }
        } while ($results->count() === $size);
        return true;
    }

    /**
     * Paginate the query results.
     */
    public function paginate(int $perPage = 15, int $page = 1): LengthAwarePaginator
    {
        if ($perPage < 1 || $page < 1) {
            throw new \InvalidArgumentException('Page and page size must be positive.');
        }
        // Get total count (without limit/offset)
        $total = $this->countTotal();

        // Apply pagination
        $this->limit($perPage);
        $this->offset(($page - 1) * $perPage);

        // Get the items
        $items = $this->get();

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    /**
     * Get the total count without limit/offset.
     */
    protected function countTotal(): int
    {
        if (!$this->scopesApplied) {
            return $this->withGlobalScopes()->countTotal();
        }

        $bindings = [];

        if ($this->groups !== [] || $this->havings !== [] || $this->distinct) {
            $inner = $this->grammar->compileSelect($this->fromTable(), $this->wheres, [], 'ASC', null, null, $bindings, $this->selects, $this->raws, $this->distinct, $this->joins, $this->groups, $this->havings);
            $sql = 'SELECT COUNT(*) FROM (' . $inner . ') AS maze_aggregate';
        } else {
            $sql = $this->grammar->compileCount($this->fromTable(), $this->wheres, $bindings, $this->joins);
        }

        return (int) $this->driver()->selectVar($sql, $bindings);
    }
}
