<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Validation;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\WordPress\Exceptions\MazeException;

// Laravel 13.x: Illuminate\Validation\ValidationException
/**
 * Input failed validation; carries the errors per field and is rendered as 422.
 */
class ValidationException extends MazeException
{
    /**
     * The validator that failed, when the exception came from one.
     */
    public ?Validator $validator = null;

    /**
     * The validation errors.
     *
     * @var array<string, array<string>>
     */
    protected array $errors = [];

    /**
     * Create a new validation exception from a failed validator or from the errors per field.
     *
     * @param Validator|array<string, array<string>> $validator
     */
    public function __construct(Validator|array $validator = [], string $message = 'The given data was invalid.')
    {
        parent::__construct($message, 422);

        if ($validator instanceof Validator) {
            $this->validator = $validator;
            $validator       = $validator->errors();
        }

        $this->errors = $validator;
    }

    /**
     * Get the validation errors.
     *
     * @return array<string, array<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Convert the exception to a response-friendly array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => false,
            'message' => $this->getMessage(),
            'errors' => $this->errors,
        ];
    }
}
