<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation\Bootstrap;

defined('ABSPATH') || exit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

// Laravel 13.x: Illuminate\Foundation\Bootstrap\LoadConfiguration
/**
 * Reads every PHP file under a plugin's `config/` into one array keyed by its path: `config/app.php` is
 * `app`, `config/mail/smtp.php` is `mail.smtp`.
 */
class LoadConfiguration
{
    /**
     * All of the loaded configuration files.
     *
     * @var array
     */
    protected $files = [];

    /**
     * The default configuration path.
     *
     * @var string
     */
    protected $defaultPath;

    /**
     * Create a new file loader instance.
     *
     * @param  string  $defaultPath
     * @return void
     */
    public function __construct(string $defaultPath)
    {
        $this->defaultPath = $defaultPath;
    }

    /**
     * Load the given configuration group.
     *
     * @return array
     */
    public function load()
    {
        $items = [];

        if (!is_dir($this->defaultPath)) {
            return $items;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->defaultPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $files = iterator_to_array($iterator);
        ksort($files);
        foreach ($files as $file) {
            /** @var SplFileInfo $file */
            if ($file->getExtension() === 'php') {
                $key = $this->getNestedKey($file);
                $values = require $file->getPathname();
                if (!is_array($values)) {
                    throw new \UnexpectedValueException('Configuration files must return an array: ' . $file->getPathname()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception text stays context-neutral; renderers escape or encode at the output boundary.
                }
                \Illuminate\MazeSmtp\Support\Arr::set($items, $key, $values);
            }
        }

        return $items;
    }

    /**
     * Get the nested key for a given file.
     *
     * @param  SplFileInfo  $file
     * @return string
     */
    protected function getNestedKey(SplFileInfo $file)
    {
        $directory = $file->getPath();

        if ($nested = trim(str_replace($this->defaultPath, '', $directory), DIRECTORY_SEPARATOR)) {
            $nested = str_replace(DIRECTORY_SEPARATOR, '.', $nested) . '.';
        }

        return $nested . $file->getBasename('.php');
    }
}
