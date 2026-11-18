<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Query\Grammars;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\Arr;

// Laravel 13.x: Illuminate\Database\Query\Grammars\MySqlGrammar
/**
 * The MySQL dialect, with `%s` placeholders for `$wpdb->prepare()`.
 */
class MySqlGrammar extends Grammar
{
    /**
     * {@inheritdoc}
     */
    public function compileSelect(
        string $table,
        array $wheres,
        string|array|null $orderBy,
        string $orderDirection,
        ?int $limit,
        ?int $offset,
        array &$bindings,
        array $selects = [],
        array $raws = [],
        bool $distinct = false,
        array $joins = [],
        array $groups = [],
        array $havings = []
    ): string {
        $sql = 'SELECT ';

        if ($distinct) {
            $sql .= 'DISTINCT ';
        }

        $sql .= $this->compileColumns($selects, $raws, $bindings);
        $sql .= ' FROM ' . $this->quoteTableRef($table);
        $sql .= $this->compileJoins($joins);
        $sql .= $this->compileWheres($wheres, $bindings);
        $sql .= $this->compileGroupBy($groups);
        $sql .= $this->compileHavings($havings, $bindings);
        $sql .= $this->compileOrderBy($orderBy, $orderDirection);
        $sql .= $this->compileLimit($limit ?? ($offset !== null ? PHP_INT_MAX : null));
        $sql .= $this->compileOffset($offset);

        return $sql;
    }

    /**
     * {@inheritdoc}
     */
    public function compileCount(
        string $table,
        array $wheres,
        array &$bindings,
        array $joins = []
    ): string {
        $sql = 'SELECT COUNT(*) FROM ' . $this->quoteTableRef($table);
        $sql .= $this->compileJoins($joins);
        $sql .= $this->compileWheres($wheres, $bindings);

        return $sql;
    }

    /**
     * {@inheritDoc}
     */
    public function compileDelete(
        string $table,
        array $wheres,
        array &$bindings
    ): string {
        return 'DELETE FROM ' . $this->quoteTableRef($table) . $this->compileWheres($wheres, $bindings);
    }

    /**
     * Compile the SELECT columns portion.
     *
     * @param array<string> $selects
     * @param array<array{expression: string, bindings: array}> $raws
     * @param array<int, mixed> $bindings
     */
    public function compileColumns(array $selects, array $raws, array &$bindings): string
    {
        $parts = [];

        foreach ($selects as $column) {
            $parts[] = $this->quoteColumnRef($column);
        }

        foreach ($raws as $raw) {
            $parts[] = $raw['expression'];
            foreach ($raw['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        if (empty($parts)) {
            return '*';
        }

        return implode(', ', $parts);
    }

    /**
     * Compile JOIN clauses into SQL.
     *
     * @since 0.2.0 A table may carry an alias (`wp_orders as o`).
     *
     * @param array<array{table: string, first: string, operator: string, second: string, type: string}> $joins
     */
    public function compileJoins(array $joins): string
    {
        if (empty($joins)) {
            return '';
        }

        $sql = '';

        foreach ($joins as $join) {
            $type = strtoupper($join['type']) === 'LEFT' ? 'LEFT' : 'INNER';

            $sql .= sprintf(
                ' %s JOIN %s ON %s %s %s',
                $type,
                $this->quoteTableRef($join['table']),
                $this->quoteColumnRef($join['first']),
                $this->validateOperator($join['operator']),
                $this->quoteColumnRef($join['second'])
            );
        }

        return $sql;
    }

    /**
     * Compile WHERE clauses into SQL.
     *
     * @param array<array{column?: string, operator?: string, value?: mixed, boolean?: string, type?: string, values?: array}> $wheres
     * @param array<int, mixed> $bindings
     */
    public function compileWheres(array $wheres, array &$bindings): string
    {
        if (empty($wheres)) {
            return '';
        }

        return ' WHERE ' . $this->compileWhereParts($wheres, $bindings);
    }

    /**
     * Compile where clauses into their joined SQL, without the `WHERE` keyword, so a nested
     * group can wrap the same output in parentheses.
     *
     * @since 0.2.0
     *
     * @param array<int, array<string, mixed>> $wheres
     * @param array<int, mixed> $bindings
     */
    protected function compileWhereParts(array $wheres, array &$bindings): string
    {
        $whereParts = [];

        foreach (array_values($wheres) as $index => $where) {
            $type = $where['type'] ?? 'basic';
            $boolean = strtoupper($where['boolean'] ?? 'and');
            $part = '';

            switch ($type) {
                case 'nested':
                    $inner = is_array($where['wheres'] ?? null) ? $where['wheres'] : [];
                    if ($inner === []) {
                        continue 2;
                    }
                    $part = '(' . $this->compileWhereParts($inner, $bindings) . ')';
                    break;

                case 'like':
                    $part = sprintf("%s LIKE %%s ESCAPE '%s'", $this->quoteColumnRef($where['column']), self::LIKE_ESCAPE);
                    $bindings[] = '%' . self::escapeLike((string) $where['value']) . '%';
                    break;

                case 'null':
                    $part = $this->quoteColumnRef($where['column']) . ' IS NULL';
                    break;

                case 'not_null':
                    $part = $this->quoteColumnRef($where['column']) . ' IS NOT NULL';
                    break;

                case 'between':
                    $part = $this->quoteColumnRef($where['column']) . ' BETWEEN %s AND %s';
                    $bindings[] = $where['values'][0];
                    $bindings[] = $where['values'][1];
                    break;

                default:
                    $column = $this->quoteColumnRef($where['column']);
                    $operator = $this->validateOperator($where['operator']);

                    if ($operator === 'IN' || $operator === 'NOT IN') {
                        $inValues = is_array($where['value']) ? $where['value'] : [];

                        if (empty($inValues)) {
                            $part = $operator === 'IN' ? '1 = 0' : '1 = 1';
                            break;
                        }

                        $placeholders = implode(',', array_fill(0, count($inValues), '%s'));
                        $part = sprintf('%s %s (%s)', $column, $operator, $placeholders);

                        foreach ($inValues as $value) {
                            $bindings[] = $value;
                        }

                        break;
                    }

                    $part = sprintf('%s %s %%s', $column, $operator);
                    $bindings[] = $where['value'];
                    break;
            }

            // First clause never gets a boolean connector
            if ($whereParts === []) {
                $whereParts[] = $part;
            } else {
                $whereParts[] = $boolean . ' ' . $part;
            }
        }

        return implode(' ', $whereParts);
    }

    /**
     * Compile GROUP BY clause.
     *
     * @param array<string> $groups
     */
    public function compileGroupBy(array $groups): string
    {
        if (empty($groups)) {
            return '';
        }

        return ' GROUP BY ' . implode(', ', array_map(fn (string $column): string => $this->quoteColumnRef($column), $groups));
    }

    /**
     * Compile HAVING clauses into SQL.
     *
     * @param array<array{column: string, operator: string, value: mixed}> $havings
     * @param array<int, mixed> $bindings
     */
    public function compileHavings(array $havings, array &$bindings): string
    {
        if (empty($havings)) {
            return '';
        }

        $parts = [];

        foreach ($havings as $having) {
            $parts[] = sprintf('%s %s %%s', $this->quoteColumnRef($having['column']), $this->validateOperator($having['operator']));
            $bindings[] = $having['value'];
        }

        return ' HAVING ' . implode(' AND ', $parts);
    }

    /**
     * Compile ORDER BY clause.
     *
     * @since 0.2.0 Accepts the parsed expression `Eloquent\Builder::orderByRaw()` produces.
     * @since 0.2.0 Accepts a list of orders, compiled in order; columns may be qualified.
     *
     * @param string|array<mixed>|null $orderBy A list of `['column' => …, 'direction' => …]` entries,
     *        or one column or parsed expression.
     * @param string $orderDirection The direction of a single column or expression.
     */
    public function compileOrderBy(string|array|null $orderBy, string $orderDirection = 'ASC'): string
    {
        if ($orderBy === null || $orderBy === []) {
            return '';
        }

        $orders = is_array($orderBy) && Arr::isList($orderBy)
            ? $orderBy
            : [['column' => $orderBy, 'direction' => $orderDirection]];

        $parts = [];
        foreach ($orders as $order) {
            if (!is_array($order) || !array_key_exists('column', $order)) {
                throw new \InvalidArgumentException('Each order needs a column.');
            }
            $direction = strtoupper((string) ($order['direction'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            $parts[]   = $this->compileOrderColumn($order['column']) . ' ' . $direction;
        }

        return ' ORDER BY ' . implode(', ', $parts);
    }

    /**
     * Compile one order column: a column name or a parsed `orderByRaw()` expression.
     *
     * @since 0.2.0
     *
     * @param mixed $column A column, or `['function' => …, 'columns' => […]]`.
     * @return string
     */
    protected function compileOrderColumn(mixed $column): string
    {
        if (is_string($column)) {
            return $this->quoteColumnRef($column);
        }

        if (!is_array($column) || !isset($column['function'], $column['columns']) || !is_array($column['columns'])) {
            throw new \InvalidArgumentException('Unsupported order.');
        }

        $function = strtoupper((string) $column['function']);
        if (!in_array($function, self::ORDER_FUNCTIONS, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported order function: %s', $function)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $columns = array_map(fn (mixed $name): string => $this->quoteColumnRef((string) $name), $column['columns']);
        if ($columns === []) {
            throw new \InvalidArgumentException('An order expression needs at least one column.');
        }

        return sprintf('%s(%s)', $function, implode(', ', $columns));
    }

    /**
     * Compile LIMIT clause.
     */
    public function compileLimit(?int $limit): string
    {
        if ($limit === null) {
            return '';
        }

        return sprintf(" LIMIT %d", $limit);
    }

    /**
     * Compile OFFSET clause.
     */
    public function compileOffset(?int $offset): string
    {
        if ($offset === null) {
            return '';
        }

        return sprintf(" OFFSET %d", $offset);
    }
}
