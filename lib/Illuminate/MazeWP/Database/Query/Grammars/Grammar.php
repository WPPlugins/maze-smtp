<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Database\Query\Grammars;

defined('ABSPATH') || exit;

// Laravel 13.x: Illuminate\Database\Query\Grammars\Grammar
/**
 * Compiles query builder state into SQL for one dialect, validating and quoting every identifier it
 * writes.
 */
abstract class Grammar
{
    /**
     * Functions `Eloquent\Builder::orderByRaw()` may order by.
     *
     * @since 0.2.0
     * @var array<string>
     */
    public const ORDER_FUNCTIONS = ['COALESCE', 'IFNULL', 'LOWER', 'UPPER'];

    /**
     * The escape character every `LIKE` the grammar compiles declares. Neither MySQL nor SQLite
     * interprets it inside a string literal, unlike the backslash.
     *
     * @since 0.2.0
     * @var string
     */
    public const LIKE_ESCAPE = '!';

    /**
     * Escape the characters `LIKE` reads as wildcards so a term matches literally.
     *
     * @since 0.2.0
     *
     * @param string $term The text as typed.
     * @return string The text with `!`, `%` and `_` prefixed by the escape character.
     */
    public static function escapeLike(string $term): string
    {
        return str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [self::LIKE_ESCAPE . self::LIKE_ESCAPE, self::LIKE_ESCAPE . '%', self::LIKE_ESCAPE . '_'],
            $term
        );
    }

    /**
     * Allowed SQL operators.
     *
     * @var array<string>
     */
    protected array $operators = [
        '=', '!=', '<>', '<', '>', '<=', '>=',
        'LIKE', 'NOT LIKE', 'IN', 'NOT IN',
        'IS', 'IS NOT',
    ];

    /**
     * Compile a SELECT query.
     *
     * @param string $table The full table name (with prefix), optionally followed by ` as <alias>`
     * @param array<array<string, mixed>> $wheres
     * @param string|array<mixed>|null $orderBy The order: a list of `['column' => …, 'direction' => …]`
     *        entries (what `Eloquent\Builder` passes, in order), or a single column or parsed
     *        `Eloquent\Builder::orderByRaw()` expression ordered by `$orderDirection`
     * @param string $orderDirection The direction of a single column or expression
     * @param int|null $limit
     * @param int|null $offset
     * @param array<int, mixed> $bindings Populated by reference with binding values
     * @param array<string> $selects Columns to select
     * @param array<array{expression: string, bindings: array}> $raws Raw select expressions
     * @param bool $distinct Whether to use DISTINCT
     * @param array<array{table: string, first: string, operator: string, second: string, type: string}> $joins
     *        Each table optionally followed by ` as <alias>`
     * @param array<string> $groups GROUP BY columns
     * @param array<array{column: string, operator: string, value: mixed}> $havings
     * @return string The compiled SQL
     */
    abstract public function compileSelect(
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
    ): string;

    /**
     * Compile a COUNT query.
     *
     * @param string $table
     * @param array<array<string, mixed>> $wheres
     * @param array<int, mixed> $bindings
     * @param array<array{table: string, first: string, operator: string, second: string, type: string}> $joins
     * @return string
     */
    abstract public function compileCount(
        string $table,
        array $wheres,
        array &$bindings,
        array $joins = []
    ): string;

    /**
     * Compile a DELETE statement for every row the where clauses match.
     *
     * @since 0.2.0
     *
     * @param string $table
     * @param array<array<string, mixed>> $wheres
     * @param array<int, mixed> $bindings
     * @return string
     */
    abstract public function compileDelete(
        string $table,
        array $wheres,
        array &$bindings
    ): string;

    /**
     * The clause that makes a SELECT lock the rows it reads until the transaction ends.
     *
     * @since 0.2.0
     *
     * @return string
     */
    public function compileLock(): string
    {
        return ' FOR UPDATE';
    }

    /**
     * Quote a column reference, `column` or `table.column`, after validating it.
     *
     * @since 0.2.0 Moved up from `MySqlGrammar`, public, and validates.
     *
     * @param string $column The column, optionally qualified by its table or alias.
     * @return string
     */
    public function quoteColumnRef(string $column): string
    {
        $column = $this->validateColumnName($column);

        if (str_contains($column, '.')) {
            [$table, $name] = explode('.', $column, 2);

            return sprintf('`%s`.`%s`', $table, $name);
        }

        return sprintf('`%s`', $column);
    }

    /**
     * Quote a table reference, `table` or `table as alias`. The table name is quoted as it is (a
     * backtick inside it is doubled); the alias must be a plain identifier.
     *
     * @since 0.2.0
     *
     * @param string $table The table, optionally followed by ` as <alias>`.
     * @return string
     */
    public function quoteTableRef(string $table): string
    {
        if (preg_match('/^\s*(\S+)\s+as\s+(\S+)\s*$/i', $table, $m) === 1) {
            return sprintf('`%s` AS `%s`', str_replace('`', '``', $m[1]), $this->validateTableName($m[2]));
        }

        return sprintf('`%s`', str_replace('`', '``', trim($table)));
    }

    /**
     * Validate a column name to prevent SQL injection.
     */
    public function validateColumnName(string $column): string
    {
        // Allow table.column notation
        if (str_contains($column, '.')) {
            $parts = explode('.', $column, 2);
            $this->validateIdentifier($parts[0]);
            $this->validateIdentifier($parts[1]);
            return $column;
        }

        $this->validateIdentifier($column);
        return $column;
    }

    /**
     * Validate a simple identifier (table or column name).
     */
    protected function validateIdentifier(string $identifier): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $identifier)) {
            throw new \InvalidArgumentException(
                sprintf('Invalid identifier: %s', $identifier) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }
    }

    /**
     * Validate a table name to prevent SQL injection.
     */
    public function validateTableName(string $table): string
    {
        $this->validateIdentifier($table);
        return $table;
    }

    /**
     * Validate an operator to prevent SQL injection.
     */
    public function validateOperator(string $operator): string
    {
        $operator = strtoupper(trim($operator));

        if (!in_array($operator, $this->operators, true)) {
            throw new \InvalidArgumentException(
                sprintf('Invalid SQL operator: %s', $operator) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }
        return $operator;
    }
}
