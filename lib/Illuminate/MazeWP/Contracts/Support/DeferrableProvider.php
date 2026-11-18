<?php

declare(strict_types=1);

namespace Illuminate\MazeSmtp\Contracts\Support;

defined('ABSPATH') || exit;

// Laravel 13.x: Illuminate\Contracts\Support\DeferrableProvider
/**
 * Marks a service provider whose registration waits until one of the services its `provides()` lists is
 * first resolved. Its `register()` and `boot()` then run on that first resolution, once.
 *
 * Only for providers that bind services: hooks, routes and admin pages a provider adds in `boot()` would not
 * exist until something resolves one of its services, so such a provider must not be deferred.
 *
 * @since 0.2.0
 */
interface DeferrableProvider
{
    /**
     * The service names (abstracts or aliases) this provider binds.
     *
     * @return list<string>
     */
    public function provides(): array;
}
