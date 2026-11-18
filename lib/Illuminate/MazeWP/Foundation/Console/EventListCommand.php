<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Foundation\Console;

defined('ABSPATH') || exit;

use Illuminate\MazeSmtp\Console\Command;
use Illuminate\MazeSmtp\WordPress\Hooks\HookRegistry;

// Laravel 13.x: Illuminate\Foundation\Console\EventListCommand
/**
 * Lists the action and filter hooks recorded in the HookRegistry, optionally for one plugin or of one type.
 *
 * Usage:
 *   wp <plugin-slug> hooks:list              List all hooks
 *   wp <plugin-slug> hooks:list --plugin=x   List hooks for a specific plugin
 *   wp <plugin-slug> hooks:list --type=filter List only filters
 */
class EventListCommand extends Command
{
    protected string $name = 'hooks:list';
    protected string $description = 'List all registered Illuminate Maze hooks';

    /**
     * Execute the command.
     *
     * @param array<string> $args
     * @param array<string, string> $assocArgs
     */
    public function handle(array $args = [], array $assocArgs = []): void
    {
        $registry = $this->getApp()->make(HookRegistry::class);

        $hooks = $registry->all();

        // Filter by plugin
        if (isset($assocArgs['plugin'])) {
            $hooks = $registry->forPlugin($assocArgs['plugin']);
        }

        // Filter by type
        if (isset($assocArgs['type'])) {
            $type = $assocArgs['type'];
            $hooks = array_filter($hooks, fn($h) => $h->type === $type);
        }

        if (empty($hooks)) {
            $this->info('No hooks registered.');
            return;
        }

        $headers = ['Hook Name', 'Type', 'Plugin', 'Since', 'Description'];
        $rows = [];

        foreach ($hooks as $hook) {
            $rows[] = [
                $hook->name,
                $hook->type,
                $hook->plugin,
                $hook->since,
                mb_substr($hook->description, 0, 60),
            ];
        }

        $this->table($headers, $rows);
        $this->info(count($hooks) . ' hook(s) registered.');
    }
}
