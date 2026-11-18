<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\WordPress\Exceptions;

defined('ABSPATH') || exit;

// Maze-native: queue job failure carrying the job
/**
 * A queued job or its handler failed; carries the job for the report.
 */
class HandlerException extends MazeException
{
    /**
     * The job that failed.
     */
    protected ?object $job = null;

    /**
     * Set the failed job.
     */
    public function setJob(object $job): static
    {
        $this->job = $job;
        return $this;
    }

    /**
     * Get the failed job.
     */
    public function getJob(): ?object
    {
        return $this->job;
    }
}
