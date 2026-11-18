<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Validation;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Foundation\Application;

// Laravel 13.x: Illuminate\Validation\Factory
/**
 * Creates validators (`validator`), so code that validates can be given a factory instead of building
 * Validator instances itself.
 */
class Factory
{
    protected Application $app;

    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    public function make(array $data, array $rules): Validator
    {
        return new Validator($data, $rules);
    }
}
