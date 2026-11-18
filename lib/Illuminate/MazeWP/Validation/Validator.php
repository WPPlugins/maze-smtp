<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Validation;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Support\Arr;
use Illuminate\MazeSmtp\Support\Str;
use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Validation\Validator
/**
 * Checks an array of input against Laravel-style rules (`required|email|max:255`), including dotted keys
 * for nested values, and returns the validated subset or the errors per field.
 */
class Validator
{
    protected array $data;
    protected array $rules;
    protected array $errors = [];

    /**
     * Rules of the field currently being validated (lets min/max know about integer/numeric).
     *
     * @var array<int, string>
     */
    protected array $currentRules = [];

    public function __construct(array $data, array $rules)
    {
        $this->data = $data;
        $this->rules = $rules;
    }

    public static function make(array $data, array $rules): static
    {
        return new static($data, $rules);
    }

    public function fails(): bool
    {
        $this->validate();
        return !empty($this->errors);
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * The input that passed validation: only the fields the rules name (wildcards expanded), dotted keys nested.
     *
     * A parent with rules of its own children (`items` and `items.*.name`) contributes only those children, so
     * keys no rule looked at never come back. Throws when the input is invalid.
     *
     * @since 0.2.0 Throws for invalid input; nested parents no longer return unvalidated keys; wildcard fields are included.
     *
     * @return array<string, mixed>
     * @throws ValidationException When a rule fails.
     */
    public function validated(): array
    {
        if ($this->fails()) {
            throw new ValidationException($this); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        $paths = [];
        foreach (array_keys($this->rules) as $field) {
            foreach ($this->expand((string) $field) as $path) {
                $paths[$path] = true;
            }
        }

        $validated = [];
        foreach (array_keys($paths) as $path) {
            $path = (string) $path;
            if (!Arr::has($this->data, $path) || $this->hasRuledDescendant($path, $paths)) {
                continue;
            }
            Arr::set($validated, $path, Arr::get($this->data, $path));
        }

        return $validated;
    }

    /**
     * Whether another validated path lies below this one.
     *
     * @param array<string, true> $paths
     */
    protected function hasRuledDescendant(string $path, array $paths): bool
    {
        foreach (array_keys($paths) as $other) {
            if (str_starts_with((string) $other, $path . '.')) {
                return true;
            }
        }

        return false;
    }

    protected function addError(string $field, string $rule, array $params): void
    {
        $message = $this->getErrorMessage($field, $rule, $params);
        $this->errors[$field][] = $message;
    }

    // Rules

    protected function validateRequired(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return false;
        }
        if (is_string($value) && trim($value) === '') {
            return false;
        }
        if (is_array($value) && count($value) === 0) {
            return false;
        }
        return true;
    }

    protected function validateString(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true; // generic "nullable" behavior if not required
        }
        return is_string($value);
    }

    protected function validateInteger(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        return filter_var($value, FILTER_VALIDATE_INT) !== false;
    }

    protected function validateBoolean(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        return in_array($value, [true, false, 0, 1, '0', '1'], true);
    }

    protected function validateArray(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        return is_array($value);
    }

    protected function validateEmail(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    protected function validateMin(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        $min = (int) ($params[0] ?? 0);

        // Under an integer/numeric rule a numeric string is compared as a number, not by length.
        if ($this->isNumericField() && is_numeric($value)) {
            return (float) $value >= $min;
        }

        if (is_string($value)) {
            return mb_strlen($value) >= $min;
        }
        if (is_int($value) || is_float($value)) {
            return $value >= $min;
        }
        if (is_array($value)) {
            return count($value) >= $min;
        }
        return true;
    }

    protected function validateMax(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        $max = (int) ($params[0] ?? 0);

        if ($this->isNumericField() && is_numeric($value)) {
            return (float) $value <= $max;
        }

        if (is_string($value)) {
            return mb_strlen($value) <= $max;
        }
        if (is_int($value) || is_float($value)) {
            return $value <= $max;
        }
        if (is_array($value)) {
            return count($value) <= $max;
        }
        return true;
    }

    protected function validateIn(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        return in_array((string)$value, $params, false);
    }

    // ============= NEW VALIDATION RULES =============

    /**
     * Validate unique value in database.
     * Usage: unique:table,column,except_id
     */
    protected function validateUnique(string $field, mixed $value, array $params): bool
    {
        if (is_null($value) || $value === '') {
            return true;
        }

        $tableName = $this->identifier($params[0] ?? $field);
        $column    = $this->identifier($params[1] ?? $field);
        $driver    = Application::getInstance()->make(\Illuminate\MazeSmtp\Database\ConnectionInterface::class);
        $table     = $driver->getTable($tableName);
        $exceptId = $params[2] ?? null;

        $sql = "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = %s";
        $bindings = [$value];

        if ($exceptId !== null && $exceptId !== '') {
            $sql .= " AND `id` != %d";
            $bindings[] = (int) $exceptId;
        }

        return $this->countOrFail($driver->selectVar($sql, $bindings), 'unique') === 0;
    }

    /**
     * Validate value exists in database.
     * Usage: exists:table,column
     */
    protected function validateExists(string $field, mixed $value, array $params): bool
    {
        if (is_null($value) || $value === '') {
            return true;
        }

        $tableName = $this->identifier($params[0] ?? $field);
        $column    = $this->identifier($params[1] ?? 'id');
        $driver    = Application::getInstance()->make(\Illuminate\MazeSmtp\Database\ConnectionInterface::class);
        $table     = $driver->getTable($tableName);

        $sql = "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = %s";

        return $this->countOrFail($driver->selectVar($sql, [$value]), 'exists') > 0;
    }

    /**
     * Validate value matches a regular expression.
     * Usage: regex:/pattern/
     */
    protected function validateRegex(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }

        $pattern = $params[0] ?? '';

        return preg_match($pattern, (string) $value) === 1;
    }

    /**
     * Validate value is a valid date.
     */
    protected function validateDate(string $field, mixed $value, array $params): bool
    {
        if (is_null($value) || $value === '') {
            return true;
        }

        return strtotime((string) $value) !== false;
    }

    /**
     * Validate value matches another field (e.g., password_confirmation).
     * Usage: confirmed
     */
    protected function validateConfirmed(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }

        $confirmationValue = Arr::get($this->data, $field . '_confirmation');

        return $value === $confirmationValue;
    }

    /**
     * Validate value is numeric.
     */
    protected function validateNumeric(string $field, mixed $value, array $params): bool
    {
        if (is_null($value)) {
            return true;
        }
        return is_numeric($value);
    }

    /**
     * Validate value is a URL.
     */
    protected function validateUrl(string $field, mixed $value, array $params): bool
    {
        if (is_null($value) || $value === '') {
            return true;
        }
        return filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Whether the field being validated also carries an integer or numeric rule.
     */
    /**
     * A table or column name from a rule, refused unless it is a plain identifier.
     *
     * @since 0.2.0
     */
    protected function identifier(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid table or column name in a validation rule: %s', $name)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return $name;
    }

    /**
     * A COUNT(*) result; a failed query (no row at all) is an error, never "none found".
     *
     * @since 0.2.0
     */
    protected function countOrFail(mixed $count, string $rule): int
    {
        if ($count === null || $count === false || !is_numeric($count)) {
            throw new \RuntimeException(sprintf('The %s rule could not query the database.', $rule)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
        }

        return (int) $count;
    }

    protected function isNumericField(): bool
    {
        foreach ($this->currentRules as $rule) {
            if ($rule === 'integer' || $rule === 'numeric') {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate value is nullable (allows null).
     */
    protected function validateNullable(string $field, mixed $value, array $params): bool
    {
        return true; // Always passes, just indicates null is allowed
    }

    /**
     * Validate value matches date format.
     * Usage: date_format:Y-m-d
     */
    protected function validateDateFormat(string $field, mixed $value, array $params): bool
    {
        if (is_null($value) || $value === '') {
            return true;
        }

        $format = $params[0] ?? 'Y-m-d';
        $date = \DateTime::createFromFormat($format, (string) $value);

        return $date && $date->format($format) === $value;
    }

    /**
     * Get enhanced error messages including new rules.
     */
    protected function getErrorMessage(string $field, string $rule, array $params): string
    {
        $messages = [
            'required' => ':field is required.',
            'string' => ':field must be a string.',
            'integer' => ':field must be an integer.',
            'boolean' => ':field must be a boolean.',
            'array' => ':field must be an array.',
            'email' => ':field must be a valid email address.',
            'min' => ':field must be at least :min.',
            'max' => ':field must not be greater than :max.',
            'in' => ':field must be one of: :values.',
            'unique' => ':field has already been taken.',
            'exists' => ':field does not exist.',
            'regex' => ':field format is invalid.',
            'date' => ':field must be a valid date.',
            'confirmed' => ':field confirmation does not match.',
            'numeric' => ':field must be a number.',
            'url' => ':field must be a valid URL.',
            'date_format' => ':field does not match the format :format.',
        ];

        $message = $messages[$rule] ?? ":field has an invalid value.";
        $message = str_replace(':field', str_replace('_', ' ', $field), $message);

        if ($rule === 'min' || $rule === 'max') {
            $message = str_replace(":$rule", $params[0] ?? '', $message);
        }

        if ($rule === 'in') {
            $message = str_replace(":values", implode(', ', $params), $message);
        }

        if ($rule === 'date_format') {
            $message = str_replace(":format", $params[0] ?? '', $message);
        }

        return $message;
    }

    // ============= BATCH VALIDATION =============

    /**
     * Validate uniqueness for multiple values in a single query.
     *
     * Instead of running one query per row (N+1), this uses a single
     * WHERE IN query to check all values at once.
     *
     * @param string $table  Table name (without prefix)
     * @param string $column Column to check uniqueness on
     * @param array<int, mixed> $values Values to check
     * @param int|string|null $exceptId Optional ID to exclude (for updates)
     * @return array<int, mixed> Values that already exist in the database
     */
    public static function validateUniqueBatch(
        string $table,
        string $column,
        array $values,
        int|string|null $exceptId = null
    ): array {
        if (empty($values)) {
            return [];
        }

        // Remove nulls and empty strings
        $values = array_filter($values, fn (mixed $v): bool => $v !== null && $v !== '');
        $values = array_values($values);

        if (empty($values)) {
            return [];
        }

        $driver = Application::getInstance()->make(\Illuminate\MazeSmtp\Database\ConnectionInterface::class);
        $fullTable = $driver->getTable($table);

        // Validate column name to prevent SQL injection
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column)) {
            throw new \InvalidArgumentException(
                sprintf('Invalid column name: %s', $column) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            );
        }

        $placeholders = implode(',', array_fill(0, count($values), '%s'));
        $sql = sprintf(
            "SELECT `%s` FROM `%s` WHERE `%s` IN (%s)",
            $column,
            $fullTable,
            $column,
            $placeholders
        );
        $bindings = $values;

        if ($exceptId !== null) {
            $sql .= " AND id != %s";
            $bindings[] = $exceptId;
        }

        $rows = $driver->select($sql, $bindings);

        return array_map(
            fn (array $row): mixed => $row[$column] ?? null,
            $rows
        );
    }

    // ============= ARRAY VALIDATION SUPPORT =============

    /**
     * Validate with array notation support (e.g., items.*.name).
     */
    /**
     * Run every rule against the input.
     *
     * Per field: `required` (and `bail`) are checked first; a missing, null or empty value that is not required
     * passes without the other rules, as does any value of a `nullable` field that is null or empty. `bail`
     * stops at the field's first failure. Wildcards (`items.*.name`, `a.*.b.*`) expand over the input.
     *
     * @since 0.2.0 `required` wins over `nullable`; `bail` is control flow; wildcards nest and get the same handling;
     *              a `regex:` pattern keeps its commas.
     */
    protected function validate(): void
    {
        $this->errors = [];

        foreach ($this->rules as $field => $rules) {
            $rules = $this->parseRules($rules);

            foreach ($this->expand((string) $field) as $path) {
                $this->validateField($path, $rules);
            }
        }
    }

    /**
     * Validate one concrete field path.
     *
     * @param list<array{0: string, 1: list<string>}> $rules Parsed rules.
     */
    protected function validateField(string $path, array $rules): void
    {
        $names = array_column($rules, 0);
        $value = Arr::get($this->data, $path);
        $empty = $value === null || (is_string($value) && trim($value) === '') || $value === [];
        $bail  = in_array('bail', $names, true);

        if (in_array('required', $names, true)) {
            if (!$this->validateRequired($path, $value, [])) {
                $this->addError($path, 'required', []);
                return;
            }
        } elseif ($empty) {
            // Optional and not given (or explicitly empty): nothing else to check.
            return;
        }

        if ($empty && in_array('nullable', $names, true)) {
            return;
        }

        $this->currentRules = $names;

        foreach ($rules as [$rule, $params]) {
            if (in_array($rule, ['required', 'nullable', 'bail'], true)) {
                continue;
            }

            $method = 'validate' . Str::studly($rule);

            if (!method_exists($this, $method)) {
                throw new \InvalidArgumentException("Validation rule '{$rule}' is not defined."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
            }

            if (!$this->$method($path, $value, $params)) {
                $this->addError($path, $rule, $params);
                if ($bail) {
                    return;
                }
            }
        }
    }

    /**
     * Split a rule list into [name, params] pairs.
     *
     * A string list splits on `|`; use the array form for a regex containing `|`. A `regex:` parameter is kept
     * whole; other parameters split on commas.
     *
     * @param string|array<int, string> $rules
     * @return list<array{0: string, 1: list<string>}>
     */
    protected function parseRules(string|array $rules): array
    {
        $parsed = [];

        foreach (is_string($rules) ? explode('|', $rules) : $rules as $rule) {
            $rule = trim((string) $rule);
            if ($rule === '') {
                continue;
            }

            $params = [];
            if (str_contains($rule, ':')) {
                [$rule, $paramStr] = explode(':', $rule, 2);
                $params = in_array($rule, ['regex', 'not_regex'], true) ? [$paramStr] : explode(',', $paramStr);
            }

            $parsed[] = [$rule, $params];
        }

        return $parsed;
    }

    /**
     * The concrete paths a field pattern names in the input: itself, or every match of its wildcards.
     *
     * @return list<string>
     */
    protected function expand(string $field): array
    {
        if (!str_contains($field, '*')) {
            return [$field];
        }

        $paths = [''];
        foreach (explode('.', $field) as $segment) {
            $next = [];
            foreach ($paths as $prefix) {
                if ($segment !== '*') {
                    $next[] = $prefix === '' ? $segment : $prefix . '.' . $segment;
                    continue;
                }

                $node = $prefix === '' ? $this->data : Arr::get($this->data, $prefix);
                if (is_array($node)) {
                    foreach (array_keys($node) as $key) {
                        $next[] = $prefix === '' ? (string) $key : $prefix . '.' . $key;
                    }
                }
            }
            $paths = $next;
        }

        return $paths;
    }
}
